<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MobileVariantImages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class MobileVariantImagesTest extends TestCase
{
    use RefreshDatabase;

    private const ASSETS = '/api/mobile/variant-assets';
    private const RUNS = '/api/mobile/variant-runs';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Http::preventStrayRequests();
    }

    public function test_upload_is_available_without_login_but_requires_a_valid_image(): void
    {
        $this->post(self::ASSETS, [], ['Accept' => 'application/json'])->assertUnprocessable();
    }

    public function test_jpeg_and_png_are_stored_privately_and_return_only_public_metadata(): void
    {
        $key = (string) Str::uuid();

        foreach (['jpg' => 'image/jpeg', 'png' => 'image/png'] as $extension => $mime) {
            $file = UploadedFile::fake()->image('variant.'.$extension, 400, 500);
            $bytes = file_get_contents($file->getRealPath());
            $response = $this->upload($key, $file)->assertCreated();
            $assetId = $response->json('data.asset_id');
            $this->assertTrue(Str::isUuid($assetId));
            $response->assertExactJson(['data' => [
                'asset_id' => $assetId,
                'mime' => $mime,
                'width' => 400,
                'height' => 500,
            ]]);

            $row = DB::table('mobile_variant_assets')->find($assetId);
            Storage::disk('local')->assertExists($row->disk_path);
            if (DIRECTORY_SEPARATOR === '/') {
                $this->assertSame('private', Storage::disk('local')->getVisibility($row->disk_path));
            }
            Storage::disk('public')->assertMissing($row->disk_path);
            $this->assertSame($bytes, app(MobileVariantImages::class)->read($assetId, $key));
        }
    }

    public static function invalidUploads(): array
    {
        return [
            'spoofed JPEG MIME' => ['mime'],
            'over five MiB' => ['bytes'],
            'width below minimum' => ['small'],
            'height above maximum' => ['large'],
            'malformed request key' => ['key'],
        ];
    }

    #[DataProvider('invalidUploads')]
    public function test_invalid_upload_is_rejected(string $case): void
    {
        $this->actingAs(User::factory()->create());
        $key = $case === 'key' ? 'invalid' : (string) Str::uuid();
        $file = match ($case) {
            'mime' => UploadedFile::fake()->createWithContent('variant.jpg', '<?php echo "not an image";'),
            'small' => UploadedFile::fake()->image('variant.png', 299, 500),
            'large' => UploadedFile::fake()->image('variant.png', 400, 4001),
            default => UploadedFile::fake()->image('variant.png', 400, 500),
        };
        if ($case === 'bytes') {
            file_put_contents($file->getRealPath(), str_repeat('x', 5 * 1024 * 1024), FILE_APPEND);
        }

        $this->upload($key, $file)->assertUnprocessable();
        $this->assertDatabaseCount('mobile_variant_assets', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_foreign_asset_cannot_be_read_or_used_in_a_draft(): void
    {
        $this->actingAs(User::factory()->create());
        $owner = (string) Str::uuid();
        $foreign = (string) Str::uuid();
        $asset = $this->stage($owner, 'agni.png');

        $this->postJson(self::RUNS, $this->draft($foreign, ['agni' => $asset]))->assertUnprocessable();
        $this->assertDatabaseCount('mobile_variant_runs', 0);
        $this->assertUnavailable($asset, $foreign);
    }

    public function test_expired_asset_cannot_be_used_and_next_upload_removes_it(): void
    {
        $this->actingAs(User::factory()->create());
        $key = (string) Str::uuid();
        $asset = $this->stage($key, 'agni.png');
        $row = DB::table('mobile_variant_assets')->find($asset);
        DB::table('mobile_variant_assets')->where('id', $asset)->update(['expires_at' => now()->subSecond()]);

        $this->assertUnavailable($asset, $key);
        $this->postJson(self::RUNS, $this->draft($key, ['agni' => $asset]))->assertUnprocessable();
        $this->stage($key, 'replacement.png');
        $this->assertDatabaseMissing('mobile_variant_assets', ['id' => $asset]);
        Storage::disk('local')->assertMissing($row->disk_path);
        $this->assertDatabaseCount('mobile_variant_assets', 1);
    }

    public function test_expired_asset_referenced_by_active_draft_survives_cleanup_and_replay(): void
    {
        $this->actingAs(User::factory()->create());
        $key = (string) Str::uuid();
        $asset = $this->stage($key, 'agni.png');
        $unused = $this->stage($key, 'unused.png');
        $input = $this->draft($key, ['agni' => $asset]);
        $run = $this->postJson(self::RUNS, $input)->assertOk()->json();

        $this->travel(25)->hours();
        $replacement = $this->stage($key, 'replacement.png');

        $this->assertDatabaseMissing('mobile_variant_assets', ['id' => $unused]);
        $this->assertDatabaseHas('mobile_variant_assets', ['id' => $asset]);
        $this->assertDatabaseHas('mobile_variant_assets', ['id' => $replacement]);
        $this->assertNotEmpty(app(MobileVariantImages::class)->read($asset, $key));
        $this->postJson(self::RUNS, $input)->assertOk()->assertExactJson($run);

        DB::table('mobile_variant_guards')->where('run_id', $run['data']['run_id'])->update(['run_id' => null]);
        $this->stage($key, 'after-terminal.png');
        $this->assertDatabaseMissing('mobile_variant_assets', ['id' => $asset]);
    }

    public function test_draft_shares_agni_asset_with_both_targets_and_does_not_expose_private_path(): void
    {
        $this->actingAs(User::factory()->create());
        $key = (string) Str::uuid();
        $asset = $this->stage($key, 'agni.png');
        $run = $this->postJson(self::RUNS, $this->draft($key, ['agni' => $asset]))->assertOk();
        $runId = $run->json('data.run_id');

        $this->assertSame(array_fill_keys(['agni', 'gita', 'tiktok'], $asset), $this->savedImages($runId));
        $path = DB::table('mobile_variant_assets')->find($asset)->disk_path;
        $this->getJson(self::RUNS.'/'.$runId)->assertOk()->assertExactJson($run->json())
            ->assertDontSee($path, false);
    }

    public function test_draft_keeps_both_target_image_overrides(): void
    {
        $this->actingAs(User::factory()->create());
        $key = (string) Str::uuid();
        $images = [
            'agni' => $this->stage($key, 'agni.png'),
            'gita' => $this->stage($key, 'gita.png'),
            'tiktok' => $this->stage($key, 'tiktok.jpg'),
        ];

        $runId = $this->postJson(self::RUNS, $this->draft($key, $images))->assertOk()->json('data.run_id');
        $this->assertSame($images, $this->savedImages($runId));
    }

    public function test_waiting_queue_photo_survives_cleanup_and_is_usable_after_a_day(): void
    {
        $this->postJson('/api/mobile/variant-queue', $this->draft((string) Str::uuid(), []))->assertStatus(202);
        $key = (string) Str::uuid();
        $asset = $this->stage($key, 'waiting.png');
        $this->postJson('/api/mobile/variant-queue', $this->draft($key, ['agni' => $asset]))->assertStatus(202);
        $this->travel(2)->days();
        $this->stage((string) Str::uuid(), 'other.png');
        $this->assertNotEmpty(app(MobileVariantImages::class)->readForUpload($asset, $key));
    }

    private function upload(string $key, UploadedFile $file): \Illuminate\Testing\TestResponse
    {
        return $this->post(self::ASSETS, ['request_key' => $key, 'image' => $file], ['Accept' => 'application/json']);
    }

    private function stage(string $key, string $name): string
    {
        return $this->upload($key, UploadedFile::fake()->image($name, 400, 500))
            ->assertCreated()->json('data.asset_id');
    }

    private function draft(string $key, array $images): array
    {
        return [
            'request_key' => $key,
            'operation' => 'add',
            'source_product_id' => '123',
            'seller_sku' => 'RED-S',
            'variation_values' => [['name' => 'Color', 'value' => 'Red']],
            'prices' => ['agni' => 10000],
            'initial_stock' => 0,
            'images' => $images,
        ];
    }

    private function savedImages(string $runId): array
    {
        return json_decode(DB::table('mobile_variant_runs')->find($runId)->state, true)['input']['images'];
    }

    private function assertUnavailable(string $assetId, string $key): void
    {
        try {
            app(MobileVariantImages::class)->read($assetId, $key);
            $this->fail('The asset was readable.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }
}
