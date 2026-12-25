<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefreshesMobileVariantTokens;
use App\Services\MarketplaceTokenRefreshService;
use App\Services\MobileVariantImages;
use App\Services\MobileVariantRunService;
use App\Services\MobileVariantShopeeGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class MobileVariantController extends Controller
{
    use RefreshesMobileVariantTokens;

    public function __construct(
        private MobileVariantRunService $service,
        private MarketplaceTokenRefreshService $tokens,
    ) {}

    public function start(Request $request): JsonResponse
    {
        return $this->saveDraft($request, false);
    }

    public function enqueue(Request $request): JsonResponse
    {
        return $this->saveDraft($request, true);
    }

    public function queue(\App\Services\MobileVariantDeletionRunService $deletions): JsonResponse
    {
        $rows = collect($this->service->queue())->concat($deletions->queue())->sortByDesc('queued_at')->values()
            ->filter(fn ($row, $i) => $i < 30 || !in_array($row['status'], ['completed', 'partial', 'cancelled', 'blocked'], true)
                || !empty($row['required_fields']))->values();
        return response()->json(['data' => $rows])->header('Cache-Control', 'no-store');
    }

    public function worker(Request $request): JsonResponse
    {
        $local = in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            && in_array($request->getHost(), ['agnishopbjm-laravel.test', 'localhost', '127.0.0.1', '[::1]'], true)
            && ! $request->hasHeader('X-Forwarded-For') && ! $request->hasHeader('Forwarded');
        if (! $local || PHP_OS_FAMILY !== 'Windows') {
            abort_if($request->isMethod('post'), 403);
            return response()->json(['data' => null])->header('Cache-Control', 'no-store');
        }
        $task = 'AgniShop Mobile Variant Queue';
        $exe = getenv('SystemRoot').'\\System32\\schtasks.exe';
        $read = static function () use ($exe, $task): bool {
            $result = Process::timeout(10)->run([$exe, '/Query', '/TN', $task, '/XML']);
            $xml = str_replace("\0", '', $result->output());
            abort_unless($result->successful() && str_contains($xml, 'mobile-variants:process-queue')
                && preg_match('~<Settings>(.*?)</Settings>~s', $xml, $settings), 503, 'Jadwal worker tidak dapat dibaca.');
            return ! str_contains($settings[1], '<Enabled>false</Enabled>');
        };
        if ($request->isMethod('post')) {
            abort_unless($request->isJson() && $request->header('Origin', $request->getSchemeAndHttpHost()) === $request->getSchemeAndHttpHost(), 403);
            $enabled = $request->json('enabled');
            abort_unless(is_bool($enabled), 422, 'Pilih status aktif atau nonaktif.');
            if ($read() !== $enabled) {
                $result = Process::timeout(10)->run([$exe, '/Change', '/TN', $task, $enabled ? '/ENABLE' : '/DISABLE']);
                abort_unless($result->successful(), 503, 'Windows gagal mengubah jadwal worker.');
            }
        }
        return response()->json(['data' => ['enabled' => $read()]])->header('Cache-Control', 'no-store');
    }

    public function queuedRequest(string $key): JsonResponse
    {
        return response()->json(['data' => $this->service->queuedRequest($key)])->header('Cache-Control', 'no-store');
    }

    private function saveDraft(Request $request, bool $enqueue): JsonResponse
    {
        try {
            return response()->json(['data' => $this->service->start($request->all(), $enqueue)], $enqueue ? 202 : 200);
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => 'Input varian tidak valid.',
                'errors' => $exception->errors(),
            ], 422);
        }
    }

    public function uploadAsset(Request $request, MobileVariantImages $images): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'request_key' => ['required', 'uuid'],
            'image' => ['required', 'file'],
        ]);
        if ($validator->fails()) {
            return response()->json([
                'message' => 'Unggahan gambar varian tidak valid.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $input = $validator->validated();

        return response()->json(['data' => $images->store($input['image'], $input['request_key'])], 201);
    }

    public function show(string $runId): JsonResponse
    {
        return response()->json(['data' => $this->service->show($runId)]);
    }

    public function replacementAsset(Request $request, string $runId): JsonResponse
    {
        abort_unless(array_keys($request->all()) === ['image'], 422, 'Unggahan hanya menerima satu gambar.');
        $input = $request->validate(['image' => ['required', 'file']]);
        return response()->json(['data' => $this->service->replacementAsset($runId, $input['image'])], 201);
    }

    public function cancelDraft(Request $request, string $runId): JsonResponse
    {
        abort_unless($request->input('confirm_cancel') === true, 422, 'Konfirmasi pembatalan draf diperlukan.');
        return response()->json(['data' => $this->service->cancelDraft($runId)]);
    }

    public function step(Request $request, string $runId): JsonResponse
    {
        abort_if($request->all() !== [], 422, 'Langkah varian tidak menerima parameter.');
        abort_if(! empty($this->service->show($runId)['queued_by_server']), 409, 'Antrean diproses otomatis oleh server.');
        $this->refreshMobileVariantTokens();
        try {
            return response()->json(['data' => $this->service->step($runId)]);
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException|\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);
            return response()->json(['message' => 'Langkah varian belum selesai. Periksa status proses.'], 503);
        }
    }

    public function correct(Request $request, string $runId): JsonResponse
    {
        try {
            return response()->json(['data' => $this->service->correct($runId, $request->all())]);
        } catch (ValidationException) {
            return response()->json(['message' => 'Nilai koreksi varian tidak valid.'], 422);
        }
    }

    public function repairAgni(Request $request, string $runId): JsonResponse
    {
        try {
            return response()->json(['data' => $this->service->repairAgniModel($runId, $request->all())]);
        } catch (ValidationException) {
            return response()->json(['message' => 'Harga atau berat koreksi Agni tidak valid.'], 422);
        }
    }

    public function source(string $productId): JsonResponse
    {
        return response()->json(['data' => $this->service->source($productId)]);
    }

    public function tiers(string $productId, MobileVariantShopeeGateway $gateway): JsonResponse
    {
        $this->refreshMobileVariantTokens();
        return response()->json(['data' => $gateway->tierDefinitions($productId)]);
    }

    public function retryAgni(string $runId): JsonResponse
    {
        return response()->json(['data' => $this->service->retryAgni($runId)]);
    }

    public function retryGita(Request $request, string $runId): JsonResponse
    {
        abort_if($request->all() !== [], 422, 'Coba ulang Gita tidak menerima parameter.');
        return response()->json(['data' => $this->service->retryGita($runId)]);
    }

    public function retryTiktok(Request $request, string $runId): JsonResponse
    {
        abort_if($request->all() !== [], 422, 'Coba ulang TikTok tidak menerima parameter.');
        return response()->json(['data' => $this->service->retryTiktok($runId)]);
    }
}
