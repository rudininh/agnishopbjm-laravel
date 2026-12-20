<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RefreshesMobileVariantTokens;
use App\Services\MobileVariantDeletionRunService;
use App\Services\MarketplaceTokenRefreshService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MobileVariantDeletionController extends Controller
{
    use RefreshesMobileVariantTokens;

    public function __construct(
        private MobileVariantDeletionRunService $runs,
        private MarketplaceTokenRefreshService $tokens,
    ) {}

    public function start(Request $request): JsonResponse
    {
        $input = $request->validate([
            'request_key' => ['required', 'uuid'],
            'source_product_id' => ['required', 'regex:/^[0-9]{1,19}$/D'],
            'source_variant_id' => ['required', 'regex:/^[0-9]{1,19}$/D'],
            'local_preview' => ['sometimes', 'boolean'],
            'seller_sku' => ['nullable', 'string', 'max:255'],
        ]);
        return response()->json(['data' => $this->runs->start($input)]);
    }

    public function prepare(string $runId): JsonResponse
    {
        $this->refreshMobileVariantTokens();
        return response()->json(['data' => $this->runs->prepare($runId)]);
    }

    public function confirm(Request $request, string $runId): JsonResponse
    {
        $input = $request->validate(['revision' => ['required', 'regex:/^[a-f0-9]{64}$/D']]);
        abort_unless($request->input('confirm_delete') === true, 422, 'Konfirmasi penghapusan diperlukan.');
        return response()->json(['data' => $this->runs->confirm($runId, $input['revision'], $request->boolean('enqueue'))]);
    }

    public function step(string $runId): JsonResponse
    {
        $this->refreshMobileVariantTokens();
        return response()->json(['data' => $this->runs->step($runId)]);
    }

    public function cancel(string $runId): JsonResponse
    {
        return response()->json(['data' => $this->runs->cancel($runId)]);
    }

    public function show(string $runId): JsonResponse
    {
        return response()->json(['data' => $this->runs->show($runId)], headers: ['Cache-Control' => 'no-store']);
    }

    public function source(string $productId): JsonResponse
    {
        return response()->json(['data' => $this->runs->source($productId)]);
    }
}
