<?php

namespace App\Http\Controllers\Concerns;

trait RefreshesMobileVariantTokens
{
    private function refreshMobileVariantTokens(): void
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
}
