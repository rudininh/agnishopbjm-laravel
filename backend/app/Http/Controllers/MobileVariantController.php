<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefreshesMobileVariantTokens;
use App\Services\MarketplaceTokenRefreshService;
use App\Services\MobileVariantImages;
use App\Services\MobileVariantRunService;
use App\Services\MobileVariantShopeeGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
        try {
            return response()->json(['data' => $this->service->start($request->all())]);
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

    public function step(Request $request, string $runId): JsonResponse
    {
        abort_if($request->all() !== [], 422, 'Langkah varian tidak menerima parameter.');
        $this->service->show($runId);
        $this->refreshMobileVariantTokens();
        try {
            return response()->json(['data' => $this->service->step($runId)]);
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $exception) {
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
