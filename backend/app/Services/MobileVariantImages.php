<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;
use Throwable;

class MobileVariantImages
{
    private const DISK = 'local';

    private const MAX_BYTES = 5 * 1024 * 1024;

    private const MIN_DIMENSION = 300;

    private const MAX_DIMENSION = 4000;

    public function store(UploadedFile $file, string $requestKey): array
    {
        abort_unless(Str::isUuid($requestKey), 422, 'Kunci permintaan tidak valid.');
        abort_unless($file->isValid(), 422, 'Unggahan gambar varian tidak valid.');

        $path = $file->getRealPath();
        $size = filesize($path);
        abort_unless($size !== false && $size <= self::MAX_BYTES, 422, 'Ukuran gambar varian maksimal 5 MiB.');

        $image = @getimagesize($path);
        abort_unless(
            $image !== false && in_array($image['mime'], ['image/jpeg', 'image/png'], true)
                && $file->getMimeType() === $image['mime'],
            422,
            'Gambar varian harus JPEG atau PNG.',
        );
        [$width, $height] = $image;
        abort_unless(
            min($width, $height) >= self::MIN_DIMENSION && max($width, $height) <= self::MAX_DIMENSION,
            422,
            'Lebar dan tinggi gambar varian harus antara 300 dan 4000 piksel.',
        );
        abort_unless(function_exists('imagecreatefromstring'), 503, 'Pemeriksaan gambar varian belum tersedia.');
        $bytes = file_get_contents($path);
        abort_unless($bytes !== false && @imagecreatefromstring($bytes) !== false, 422, 'Gambar varian tidak dapat dibaca.');

        $this->purgeExpired();

        $id = (string) Str::uuid();
        $diskPath = 'mobile-variant-assets/'.$id;
        $disk = Storage::disk(self::DISK);
        abort_unless($disk->put($diskPath, $bytes, 'private'), 500, 'Gambar varian tidak dapat disimpan.');
        try {
            DB::table('mobile_variant_assets')->insert([
                'id' => $id,
                'request_key' => strtolower($requestKey),
                'disk_path' => $diskPath,
                'mime' => $image['mime'],
                'width' => $width,
                'height' => $height,
                'byte_count' => $size,
                'expires_at' => now()->addDay(),
            ]);
        } catch (Throwable $exception) {
            $disk->delete($diskPath);
            throw $exception;
        }

        return ['asset_id' => $id, 'mime' => $image['mime'], 'width' => $width, 'height' => $height];
    }

    public function read(string $assetId, string $requestKey): string
    {
        return $this->readAsset($assetId, $requestKey, allowActiveRecovery: true);
    }

    public function readForUpload(string $assetId, string $requestKey): string
    {
        return $this->readAsset($assetId, $requestKey, allowActiveRecovery: false);
    }

    private function readAsset(string $assetId, string $requestKey, bool $allowActiveRecovery): string
    {
        abort_unless(Str::isUuid($assetId) && Str::isUuid($requestKey), 404);
        $asset = DB::table('mobile_variant_assets')
            ->where('request_key', strtolower($requestKey))
            ->find(strtolower($assetId));

        abort_if($asset === null, 404);
        abort_unless(now()->lt($asset->expires_at) || $this->isReferencedByActiveRun($asset, ! $allowActiveRecovery), 404);
        $bytes = Storage::disk(self::DISK)->get($asset->disk_path);
        abort_if($bytes === null, 404);
        if (! $allowActiveRecovery) {
            $image = @getimagesizefromstring($bytes);
            abort_unless(strlen($bytes) === (int) $asset->byte_count && ($image['mime'] ?? null) === $asset->mime
                && $image[0] === (int) $asset->width && $image[1] === (int) $asset->height
                && @imagecreatefromstring($bytes) !== false, 404);
        }

        return $bytes;
    }

    // The caller holds its source guard in the draft transaction.
    public function validateForDraft(array $images, string $requestKey): void
    {
        $assetIds = array_values(array_unique(array_filter($images)));
        if ($assetIds === []) {
            return;
        }

        $assets = DB::table('mobile_variant_assets')
            ->where('request_key', $requestKey)
            ->where('expires_at', '>', now())
            ->whereIn('id', $assetIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($assets->count() !== count($assetIds)) {
            throw ValidationException::withMessages(['images' => 'Gambar varian tidak tersedia untuk draf ini.']);
        }
    }

    private function purgeExpired(): void
    {
        $cutoff = now();
        DB::table('mobile_variant_assets')->where('expires_at', '<=', $cutoff)
            ->select('id')->chunkById(100, function ($expired) use ($cutoff): void {
                foreach ($expired as $candidate) {
                    DB::transaction(function () use ($candidate, $cutoff): void {
                        $assets = DB::table('mobile_variant_assets')->where('expires_at', '<=', $cutoff);
                        $asset = $assets->lockForUpdate()->find($candidate->id);
                        if ($asset !== null && ! $this->isReferencedByActiveRun($asset)
                            && Storage::disk(self::DISK)->delete($asset->disk_path)) {
                            $assets->where('id', $asset->id)->delete();
                        }
                    }, 3);
                }
            });
    }

    private function isReferencedByActiveRun(stdClass $asset, bool $queuedOnly = false): bool
    {
        $state = DB::table('mobile_variant_runs as runs')
            ->leftJoin('mobile_variant_guards as guards', 'runs.id', '=', 'guards.run_id')
            ->where('runs.request_key', $asset->request_key)
            ->where(fn ($query) => $query->whereNotNull('guards.run_id')->orWhere('runs.status', 'queued')
                ->orWhere(fn ($draft) => $draft->where('runs.status', 'blocked')
                    ->where('runs.state->correction->field', 'seller_sku')->whereNull('runs.stock_master_id')))
            ->value('runs.state');

        $data = json_decode($state ?? '{}', true);
        return (! $queuedOnly || ! empty($data['queued_by_server']))
            && in_array($asset->id, $data['input']['images'] ?? [], true);
    }
}
