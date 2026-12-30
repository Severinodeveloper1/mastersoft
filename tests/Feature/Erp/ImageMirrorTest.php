<?php

namespace Tests\Feature\Erp;

use App\Models\Product;
use App\Services\Erp\ImageMirror;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImageMirrorTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://erp.test/api/v1/archivos/publico?ruta=productos%2Fa.png&signature=one';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Http::preventStrayRequests();
    }

    public function test_erp_images_are_stored_and_served_from_this_server(): void
    {
        Http::fake(['erp.test/*' => Http::response($this->png())]);
        $product = $this->productWithImages([self::URL]);

        $this->artisan('erp:sync-images')->expectsOutputToContain('Images downloaded: 1')->assertSuccessful();

        $files = Storage::disk('public')->files('erp-images');
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('.png', $files[0]);
        $url = Storage::disk('public')->url($files[0]);
        $this->assertSame([$url], $product->fresh()->imageUrls());
        $this->get(route('products.show', $product))->assertOk()->assertSee($url, false)->assertDontSee('erp.test', false);
        $this->get(route('store.index'))->assertOk()->assertSee($url, false)->assertDontSee('erp.test', false);
        Http::assertSent(fn (Request $request) => ! $request->hasHeader('Referer'));
    }

    public function test_an_image_not_stored_yet_is_never_linked_from_the_erp(): void
    {
        $product = $this->productWithImages([self::URL]);
        $this->assertNull($product->primaryImageUrl());

        $product->addMedia(UploadedFile::fake()->image('manual.jpg'))->toMediaCollection('images', 'public');

        $this->assertStringContainsString('manual.jpg', $product->fresh()->primaryImageUrl());
    }

    public function test_a_stored_image_is_not_downloaded_again_even_when_its_signature_changes(): void
    {
        Http::fake(['erp.test/*' => Http::response($this->png())]);
        $product = $this->productWithImages([self::URL]);
        $this->artisan('erp:sync-images')->assertSuccessful();
        $stored = $product->fresh()->imageUrls();

        $product->fresh()->update(['external_image_urls' => [str_replace('one', 'two', self::URL)]]);
        $this->assertSame($stored, $product->fresh()->imageUrls());
        $this->artisan('erp:sync-images')->assertSuccessful();

        Http::assertSentCount(1);
        $this->assertSame($stored, $product->fresh()->imageUrls());
    }

    public function test_a_lost_file_is_downloaded_again(): void
    {
        Http::fake(['erp.test/*' => Http::response($this->png())]);
        $this->productWithImages([self::URL]);
        $this->artisan('erp:sync-images')->assertSuccessful();
        Storage::disk('public')->deleteDirectory('erp-images');

        $this->artisan('erp:sync-images')->assertSuccessful();

        $this->assertCount(1, Storage::disk('public')->files('erp-images'));
    }

    public function test_a_removed_or_reordered_erp_image_is_reflected_in_the_store(): void
    {
        Http::fake(['erp.test/*' => Http::response($this->png())]);
        $second = str_replace('a.png', 'b.png', self::URL);
        $product = $this->productWithImages([self::URL, $second]);
        $this->artisan('erp:sync-images')->assertSuccessful();
        [$a, $b] = $product->fresh()->imageUrls();
        $this->assertNotSame($a, $b);

        $product->fresh()->update(['external_image_urls' => [$second, self::URL]]);
        $this->assertSame([$b, $a], $product->fresh()->imageUrls());

        $product->fresh()->update(['external_image_urls' => [$second]]);
        $this->assertSame([$b], $product->fresh()->imageUrls());
    }

    public function test_a_failed_or_non_image_answer_is_skipped_and_the_rest_continues(): void
    {
        Http::fake([
            '*a.png*' => Http::response('Attention Required!', 403),
            '*b.png*' => Http::response('<html>challenge</html>', 200, ['Content-Type' => 'image/png']),
            '*c.png*' => Http::response($this->png()),
        ]);
        $blocked = $this->productWithImages([self::URL]);
        $html = $this->productWithImages([str_replace('a.png', 'b.png', self::URL)]);
        $good = $this->productWithImages([str_replace('a.png', 'c.png', self::URL)]);

        $this->artisan('erp:sync-images')->expectsOutputToContain('failed: 2')->assertFailed();

        $this->assertSame([], $blocked->fresh()->imageUrls());
        $this->assertSame([], $html->fresh()->imageUrls());
        $this->assertCount(1, $good->fresh()->imageUrls());
        $this->assertCount(1, Storage::disk('public')->files('erp-images'));
    }

    public function test_the_run_stops_when_the_erp_blocks_every_image(): void
    {
        Http::fake(['erp.test/*' => Http::response('Attention Required!', 403)]);
        foreach (range(1, 15) as $number) {
            $this->productWithImages([str_replace('a.png', "{$number}.png", self::URL)]);
        }

        $this->artisan('erp:sync-images')->expectsOutputToContain('stopped')->assertFailed();

        Http::assertSentCount(10);
    }

    public function test_broken_images_never_keep_later_products_from_getting_theirs(): void
    {
        Http::fake(['*good*' => Http::response($this->png()), '*svg*' => Http::response('<svg/>'), '*' => Http::response('', 404)]);
        foreach (range(1, 12) as $number) {
            $this->productWithImages([str_replace('a.png', ($number % 2 ? 'gone' : 'svg').$number, self::URL)]);
        }
        $new = $this->productWithImages([str_replace('a.png', 'good.png', self::URL)]);

        $this->artisan('erp:sync-images')->doesntExpectOutputToContain('stopped')->assertFailed();

        $this->assertCount(1, $new->fresh()->imageUrls());
    }

    public function test_a_stopped_run_is_resumed_after_the_product_where_it_stopped(): void
    {
        Http::fake(['*good*' => Http::response($this->png()), '*' => Http::response('', 403)]);
        $first = $this->productWithImages([str_replace('a.png', 'good0.png', self::URL)]);
        foreach (range(1, 10) as $number) {
            $this->productWithImages([str_replace('a.png', "blocked{$number}", self::URL)]);
        }
        $new = $this->productWithImages([str_replace('a.png', 'good.png', self::URL)]);

        $this->artisan('erp:sync-images')->expectsOutputToContain('stopped')->assertFailed();
        $this->assertSame([], $new->fresh()->imageUrls());
        Storage::disk('public')->deleteDirectory('erp-images');

        $this->artisan('erp:sync-images')->assertFailed();

        $this->assertCount(1, $new->fresh()->imageUrls());
        // The resumed run also wraps around to the products before the stop.
        $this->assertTrue(Storage::disk('public')->exists($first->fresh()->erp_image_paths[ImageMirror::key($first->external_image_urls[0])]));
    }

    public function test_images_are_scheduled_hourly_without_overlapping(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains($event->command ?? '', 'erp:sync-images'));

        $this->assertNotNull($event);
        $this->assertSame('30 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    private function productWithImages(array $urls): Product
    {
        return Product::factory()->create(['external_image_urls' => $urls, 'is_active' => true, 'stock' => 5]);
    }

    private function png(): string
    {
        return UploadedFile::fake()->image('a.png', 20, 20)->getContent();
    }
}
