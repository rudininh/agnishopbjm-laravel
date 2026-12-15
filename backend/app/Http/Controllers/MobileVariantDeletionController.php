<?php

namespace App\Http\Controllers;

use App\Services\MobileVariantDeletionRunService;
use App\Services\MarketplaceTokenRefreshService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MobileVariantDeletionController extends Controller
{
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
        ]);
        return response()->json(['data' => $this->runs->start($input)]);
    }

    public function prepare(string $runId): JsonResponse
    {
        $this->refreshTokens();
        return response()->json(['data' => $this->runs->prepare($runId)]);
    }

    private function refreshTokens(): void
    {
        try {
            $refresh = $this->tokens->refreshDueTokens();
        } catch (\Throwable) {
            abort(422, 'Penyegaran token marketplace gagal. Periksa koneksi akun marketplace.');
        }
        $accounts = [
            'shopee-agnishopbjm' => 'Shopee AgniShopBJM',
            'shopee-gitacollectionbjm' => 'Shopee GitaCollectionBJM',
            'tiktok-agnishopbjm' => 'TikTok AgniShopBJM',
        ];
        $items = collect($refresh['items'] ?? [])->keyBy('account_key');
        foreach ($accounts as $key => $name) {
            if (($items->get($key)['status'] ?? null) !== 'ok') {
                abort(422, "Penyegaran token {$name} gagal. Periksa koneksi akun marketplace.");
            }
        }
    }

    public function confirm(Request $request, string $runId): JsonResponse
    {
        $input = $request->validate(['revision' => ['required', 'regex:/^[a-f0-9]{64}$/D']]);
        abort_unless($request->input('confirm_delete') === true, 422, 'Konfirmasi penghapusan diperlukan.');
        return response()->json(['data' => $this->runs->confirm($runId, $input['revision'])]);
    }

    public function step(string $runId): JsonResponse
    {
        $this->refreshTokens();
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
