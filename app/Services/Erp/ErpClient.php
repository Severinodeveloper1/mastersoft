<?php

namespace App\Services\Erp;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/**
 * Client for the Vesertech ERP API: catalog reads and quotation creation.
 *
 * The token is kept, encrypted, until shortly before it expires and shared by every run. When a request
 * fails with a reused token, the token is dropped and one new login is tried.
 */
class ErpClient
{
    public const CATALOG_CHANGED = 'The ERP catalog changed while it was being read; nothing was written. Try again.';

    /** The token is renewed this long before it expires, so it does not run out halfway through a run. */
    private const TOKEN_MARGIN_MINUTES = 10;

    private ?string $token = null;

    /** Whether the token comes from an earlier login, so a failure may only mean it stopped working. */
    private bool $tokenReused = false;

    /**
     * Makes a token available: the kept one while it lasts, a new one otherwise.
     */
    public function login(): void
    {
        // Losing the kept token only costs a login, so a cache problem never stops the ERP work.
        $this->token = rescue(function (): ?string {
            $kept = Cache::get($this->tokenKey());

            return is_string($kept) ? Crypt::decryptString($kept) : null;
        }, report: false);
        $this->tokenReused = $this->token !== null;

        if ($this->token === null) {
            $this->requestToken();
        }
    }

    private function requestToken(): void
    {
        $config = config('services.erp');

        if (blank($config['tenant'] ?? null) || blank($config['username'] ?? null) || blank($config['password'] ?? null)) {
            throw new ErpException('ERP credentials are not configured (ERP_TENANT, ERP_USERNAME, ERP_PASSWORD).');
        }

        $response = $this->send(fn () => $this->request()->post('/auth/login', [
            'usuario' => $config['username'],
            'clave' => $config['password'],
            'aplicacion' => $config['application'],
            'dispositivo' => $config['device'],
        ]), 'login');

        $token = $response->json('token');
        if ($response->json('status') !== 'success' || ! is_string($token) || $token === '') {
            throw new ErpException('ERP login did not return a token.');
        }

        $this->token = $token;
        $this->tokenReused = false;

        // Without a valid expiry date the token is used for this run only.
        $expires = rescue(fn () => Carbon::parse($response->json('expira') ?? 'now'), now(), report: false)
            ->subMinutes(self::TOKEN_MARGIN_MINUTES);
        if ($expires->isFuture()) {
            rescue(fn () => Cache::put($this->tokenKey(), Crypt::encryptString($token), $expires), report: false);
        }
    }

    /**
     * Drops a token that no longer works and, when it came from an earlier login, gets a new one.
     *
     * @return bool whether there is a new token to repeat the request with
     */
    private function renewToken(): bool
    {
        rescue(fn () => Cache::forget($this->tokenKey()), report: false);

        if (! $this->tokenReused) {
            return false;
        }

        $this->requestToken();

        return true;
    }

    /** Changes with the credentials; keyed with the app secret, so it reveals nothing about the password. */
    private function tokenKey(): string
    {
        $config = config('services.erp');

        return 'erp-token-'.hash_hmac('sha256', implode('|', [$config['base_url'] ?? '', $config['tenant'] ?? '', $config['username'] ?? '', $config['password'] ?? '', $config['application'] ?? '']), (string) config('app.key'));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function list(string $path, array $query = []): array
    {
        $response = $this->get($path, $query);

        return $this->ensureList($response->json('data'), $path);
    }

    /**
     * Reads every page of a Laravel-paginated endpoint; any failed page aborts the whole read.
     *
     * @return array<int, array<string, mixed>>
     */
    public function all(string $path, array $query = []): array
    {
        $items = [];
        $page = 1;
        $firstTotal = null;

        do {
            $response = $this->get($path, [...$query, 'page' => $page, 'per_page' => config('services.erp.per_page')]);
            $items = [...$items, ...$this->ensureList($response->json('data.data'), "{$path} page {$page}")];
            $lastPage = (int) $response->json('data.last_page', 1);

            // A different total means records were added or removed between pages, so offsets shifted.
            // Page 1 sets the baseline (even when it has no total); "4" and 4 count as the same total.
            $total = is_numeric($response->json('data.total')) ? (int) $response->json('data.total') : null;
            if ($page === 1) {
                $firstTotal = $total;
            } elseif ($total !== $firstTotal) {
                throw new ErpException(self::CATALOG_CHANGED);
            }
            $page++;
        } while ($page <= $lastPage);

        return $items;
    }

    /**
     * Creates a record. Never repeated after a timeout or 5xx: it may come after the ERP already saved
     * the record, and resending would duplicate it. Only a 401 or 403 with a reused token is sent again,
     * because the ERP refused it before doing any work.
     *
     * @return array<string, mixed> the response `data`
     */
    public function create(string $path, array $payload): array
    {
        if ($this->token === null) {
            throw new ErpException('ERP client is not logged in.');
        }

        $post = fn () => $this->send(fn () => $this->request(retry: false)->withToken($this->token)->post($path, $payload), $path);

        try {
            $response = $post();
        } catch (ErpException $exception) {
            if (! in_array($exception->getCode(), [401, 403], true)) {
                // The next run starts with a new token, but this request is not repeated.
                rescue(fn () => Cache::forget($this->tokenKey()), report: false);

                throw $exception;
            }
            if (! $this->renewToken()) {
                throw $exception;
            }
            $response = $post();
        }

        $data = $response->json('data');

        if ($response->json('status') !== 'success' || ! is_array($data)) {
            // An error can also arrive as a 200; the token is dropped, but the record is not sent again.
            rescue(fn () => Cache::forget($this->tokenKey()), report: false);

            throw new ErpException("ERP request {$path} did not succeed.");
        }

        return $data;
    }

    private function get(string $path, array $query): Response
    {
        if ($this->token === null) {
            throw new ErpException('ERP client is not logged in.');
        }

        try {
            return $this->read($path, $query);
        } catch (ErpException $exception) {
            // No code means the ERP never answered, which says nothing about the token.
            if ($exception->getCode() === 0 || ! $this->renewToken()) {
                throw $exception;
            }

            return $this->read($path, $query);
        }
    }

    private function read(string $path, array $query): Response
    {
        $response = $this->send(fn () => $this->request()->withToken($this->token)->get($path, $query), $path);

        if ($response->json('status') !== 'success') {
            throw new ErpException("ERP request {$path} did not succeed.", $response->status());
        }

        return $response;
    }

    private function ensureList(mixed $data, string $what): array
    {
        if (! is_array($data) || ! array_is_list($data)) {
            throw new ErpException("ERP response for {$what} has no data list.");
        }

        return $data;
    }

    /**
     * @param  callable(): Response  $call
     *
     * @throws ErpException with the HTTP status as its code, or 0 when there was no answer
     */
    private function send(callable $call, string $what): Response
    {
        try {
            $response = $call();
        } catch (ConnectionException $exception) {
            throw new ErpException("ERP request {$what} could not connect: {$exception->getMessage()}", previous: $exception);
        }

        if ($response->failed()) {
            throw new ErpException("ERP request {$what} failed with HTTP {$response->status()}.", $response->status());
        }

        return $response;
    }

    private function request(bool $retry = true): PendingRequest
    {
        $request = Http::baseUrl(rtrim((string) config('services.erp.base_url'), '/'))
            ->withHeaders(['X-Tenant-Id' => config('services.erp.tenant')])
            ->acceptJson()
            ->timeout(config('services.erp.timeout'));

        return $retry
            ? $request->retry(2, 1000, fn ($exception) => $exception instanceof ConnectionException
                || ($exception instanceof RequestException && $exception->response->serverError()), throw: false)
            : $request;
    }
}
