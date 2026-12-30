<?php

namespace App\Services\Erp;

use App\Models\Product;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Keeps a copy of every ERP product image on this server.
 *
 * The ERP host refuses images requested from other websites (hotlink protection), so the store only
 * shows these copies. Runs apart from the catalog sync: a slow or blocked image never affects it.
 */
class ImageMirror
{
    public const DISK = 'public';

    public const DIRECTORY = 'erp-images';

    /** This many failures in a row means the host is blocking us, not that single images are broken. */
    public const MAX_CONSECUTIVE_FAILURES = 10;

    private const MAX_BYTES = 10 * 1024 * 1024;

    /** SVG is left out on purpose: it can carry scripts and would be served from the store's domain. */
    private const EXTENSIONS = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_WEBP => 'webp',
        IMAGETYPE_GIF => 'gif',
    ];

    /**
     * Identifies an image by its ERP file path when the URL has one, so a new signature on the same
     * file does not count as a new image.
     */
    public static function key(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $file = $query['ruta'] ?? null;

        return sha1(is_string($file) && $file !== '' ? $file : $url);
    }

    /**
     * @return array{downloaded: int, kept: int, failed: int, stopped: bool}
     */
    public function run(): array
    {
        $stats = ['downloaded' => 0, 'kept' => 0, 'failed' => 0, 'stopped' => false];
        $consecutiveFailures = 0;

        foreach (Product::query()->whereNotNull('external_image_urls')->lazyById(100) as $product) {
            $paths = [];

            foreach ($product->external_image_urls as $url) {
                $key = self::key($url);
                $current = $product->erp_image_paths[$key] ?? null;

                if ($current !== null && Storage::disk(self::DISK)->exists($current)) {
                    $paths[$key] = $current;
                    $stats['kept']++;

                    continue;
                }

                if ($stats['stopped']) {
                    continue;
                }

                try {
                    $paths[$key] = $this->download($url, $key);
                    $stats['downloaded']++;
                    $consecutiveFailures = 0;
                } catch (Throwable $exception) {
                    Log::warning('ERP image not stored.', ['product_id' => $product->id, 'error' => $exception->getMessage()]);
                    $stats['failed']++;
                    $stats['stopped'] = ++$consecutiveFailures >= self::MAX_CONSECUTIVE_FAILURES;
                }
            }

            if ($paths !== ($product->erp_image_paths ?? [])) {
                // Technical data: no audit entry. Only this column is written, so a catalog sync
                // running at the same time is not overwritten.
                $product->forceFill(['erp_image_paths' => $paths])->saveQuietly();
            }

            if ($stats['stopped']) {
                break;
            }
        }

        Log::log($stats['failed'] > 0 ? 'warning' : 'info', 'ERP image download finished.', $stats);

        return $stats;
    }

    private function download(string $url, string $key): string
    {
        $response = Http::timeout(config('services.erp.timeout', 30))->get($url);

        if ($response->failed()) {
            throw new ErpException("ERP image request failed with HTTP {$response->status()}.");
        }

        $content = $response->body();
        if (strlen($content) > self::MAX_BYTES) {
            throw new ErpException('ERP image is larger than 10 MB.');
        }

        // The content decides, not the headers: a block page can arrive as a 200 "image".
        $extension = self::EXTENSIONS[@getimagesizefromstring($content)[2] ?? null] ?? null;
        if ($extension === null) {
            throw new ErpException('ERP image answer is not a JPEG, PNG, WebP or GIF image.');
        }

        $path = self::DIRECTORY."/{$key}.{$extension}";
        if (! Storage::disk(self::DISK)->put($path, $content)) {
            throw new ErpException("ERP image could not be written to {$path}.");
        }

        return $path;
    }
}
