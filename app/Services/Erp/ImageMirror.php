<?php

namespace App\Services\Erp;

use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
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

    /** Id of the product where a run stopped, so the next one starts after it. */
    private const RESUME_AFTER = 'erp-image-mirror-resume-after';

    /** Exception code for one unusable image; the host did answer, so it is no sign of a block. */
    private const BROKEN_IMAGE = 1;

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

        foreach ($this->products() as $product) {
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
                    $consecutiveFailures = $exception->getCode() === self::BROKEN_IMAGE ? 0 : $consecutiveFailures + 1;
                    $stats['stopped'] = $consecutiveFailures >= self::MAX_CONSECUTIVE_FAILURES;
                }
            }

            if ($paths !== ($product->erp_image_paths ?? [])) {
                // Technical data: no audit entry. Only this column is written, so a catalog sync
                // running at the same time is not overwritten.
                $product->forceFill(['erp_image_paths' => $paths])->saveQuietly();
            }

            if ($stats['stopped']) {
                Cache::forever(self::RESUME_AFTER, $product->id);

                break;
            }
        }

        Log::log($stats['failed'] > 0 ? 'warning' : 'info', 'ERP image download finished.', $stats);

        return $stats;
    }

    /**
     * Every product with ERP images, starting after the one where the last run stopped and wrapping
     * around, so the same failing images can never keep the rest of the catalog waiting.
     *
     * @return LazyCollection<int, Product>
     */
    private function products(): LazyCollection
    {
        $resumeAfter = (int) Cache::pull(self::RESUME_AFTER, 0);
        $query = Product::query()->whereNotNull('external_image_urls');

        return (clone $query)->where('id', '>', $resumeAfter)->lazyById(100)
            ->concat((clone $query)->where('id', '<=', $resumeAfter)->lazyById(100));
    }

    private function download(string $url, string $key): string
    {
        $response = Http::timeout(config('services.erp.timeout', 30))->get($url);

        if ($response->failed()) {
            throw new ErpException("ERP image request failed with HTTP {$response->status()}.", in_array($response->status(), [404, 410]) ? self::BROKEN_IMAGE : 0);
        }

        $content = $response->body();
        if (strlen($content) > self::MAX_BYTES) {
            throw new ErpException('ERP image is larger than 10 MB.', self::BROKEN_IMAGE);
        }

        // The content decides, not the headers: a block page can arrive as a 200 "image".
        $extension = self::EXTENSIONS[@getimagesizefromstring($content)[2] ?? null] ?? null;
        if ($extension === null) {
            // An HTML page instead of an image is how a block or challenge looks.
            $isPage = str_contains(strtolower($response->header('Content-Type')), 'text/html');

            throw new ErpException('ERP image answer is not a JPEG, PNG, WebP or GIF image.', $isPage ? 0 : self::BROKEN_IMAGE);
        }

        $path = self::DIRECTORY."/{$key}.{$extension}";
        if (! Storage::disk(self::DISK)->put($path, $content)) {
            throw new ErpException("ERP image could not be written to {$path}.");
        }

        return $path;
    }
}
