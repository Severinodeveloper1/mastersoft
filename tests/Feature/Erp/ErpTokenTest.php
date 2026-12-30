<?php

namespace Tests\Feature\Erp;

use App\Services\Erp\ErpClient;
use App\Services\Erp\ErpException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ErpTokenTest extends TestCase
{
    private const BASE = 'https://erp.test/api/v1';

    private int $logins = 0;

    /** @var list<string> tokens the ERP currently rejects */
    private array $rejected = [];

    private int $rejectStatus = 401;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.erp' => [
            'base_url' => self::BASE, 'tenant' => 'delta', 'username' => 'web-reader', 'password' => 'secret',
            'application' => 'W', 'device' => 'Mastersoft sync', 'per_page' => 2, 'timeout' => 5,
        ]]);

        Http::preventStrayRequests();
        Http::fake([
            self::BASE.'/auth/login' => fn () => Http::response([
                'status' => 'success', 'token' => 'token-'.++$this->logins, 'expira' => now()->addHours(12)->toIso8601String(),
            ]),
            self::BASE.'/c*' => fn (Request $request) => in_array(substr($request->header('Authorization')[0], 7), $this->rejected, true)
                ? Http::response(['status' => 'error'], $this->rejectStatus)
                : Http::response(['status' => 'success', 'data' => [['id' => 1]]]),
        ]);
    }

    public function test_the_token_is_reused_until_it_expires(): void
    {
        $this->read();
        $this->travel(11)->hours();
        $this->read();
        $this->assertSame(1, $this->logins);

        $this->travel(1)->hours();
        $this->read();
        $this->assertSame(2, $this->logins);
    }

    #[DataProvider('failures')]
    public function test_a_read_that_fails_with_a_reused_token_logs_in_again_and_is_repeated(int $status): void
    {
        $this->read();
        $this->rejected = ['token-1'];
        $this->rejectStatus = $status;

        $this->assertSame([['id' => 1]], $this->read());
        $this->read();

        $this->assertSame(2, $this->logins);
    }

    public static function failures(): array
    {
        return ['expired' => [401], 'permission lost' => [403], 'server error' => [500]];
    }

    public function test_a_read_that_also_fails_with_a_new_token_stops_after_one_new_login(): void
    {
        $this->read();
        $this->rejected = ['token-1', 'token-2'];
        $this->rejectStatus = 403;

        try {
            $this->read();
            $this->fail('The read should have failed.');
        } catch (ErpException $exception) {
            $this->assertStringContainsString('HTTP 403', $exception->getMessage());
        }

        $this->assertSame(2, $this->logins);

        // The failing token is not kept: the next read starts with a new one.
        $this->read();
        $this->assertSame(3, $this->logins);
    }

    public function test_a_quotation_rejected_for_its_token_is_sent_again_with_a_new_one(): void
    {
        $this->read();
        $this->rejected = ['token-1'];

        $this->assertSame([['id' => 1]], $this->create());

        $this->assertSame(2, $this->logins);
        $this->assertSame(2, $this->quotationRequests());
    }

    public function test_a_quotation_that_fails_with_a_server_error_is_never_sent_twice(): void
    {
        $this->read();
        $this->rejected = ['token-1'];
        $this->rejectStatus = 500;

        try {
            $this->create();
            $this->fail('The quotation should have failed.');
        } catch (ErpException) {
        }

        $this->assertSame(1, $this->quotationRequests());
        $this->assertSame(1, $this->logins);

        // The next send does start with a new token.
        $this->create();
        $this->assertSame(2, $this->logins);
    }

    public function test_an_error_inside_a_200_answer_renews_the_token_without_resending_a_quotation(): void
    {
        $this->read();
        $this->rejected = ['token-1'];
        $this->rejectStatus = 200;

        try {
            $this->create();
            $this->fail('The quotation should have failed.');
        } catch (ErpException) {
        }
        $this->assertSame(1, $this->quotationRequests());

        $this->create();
        $this->assertSame(2, $this->logins);
    }

    public function test_the_token_is_not_stored_in_plain_text(): void
    {
        $cache = Cache::spy();
        $this->read();

        $cache->shouldHaveReceived('put')->withArgs(fn (string $key, string $value) => ! str_contains($value, 'token-1'))->once();
    }

    public function test_a_broken_cache_only_costs_an_extra_login(): void
    {
        Cache::shouldReceive('get', 'put', 'forget')->andThrow(new \RuntimeException('cache down'));

        $this->assertSame([['id' => 1]], $this->read());
        $this->assertSame([['id' => 1]], $this->read());
        $this->assertSame(2, $this->logins);
    }

    private function read(): array
    {
        $client = new ErpClient;
        $client->login();

        return $client->list('/categorias');
    }

    private function create(): array
    {
        $client = new ErpClient;
        $client->login();

        return $client->create('/cotizaciones', ['items' => []]);
    }

    private function quotationRequests(): int
    {
        return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/cotizaciones'))->count();
    }
}
