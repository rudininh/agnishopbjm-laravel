<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/** Fresh account-scoped signed transport. Contexts are revalidated for every request. */
class MarketplaceStockMirrorTransport
{
    private array $contexts = [];

    public function __construct(private MarketplaceAccountRegistry $accounts)
    {
    }

    public function context(string $accountKey, bool $requireWarehouse = true, int $timeout = 30): array
    {
        $account = $this->accounts->account($accountKey);
        if (! ($account['enabled'] ?? false)) {
            throw new \RuntimeException('Akun marketplace tidak aktif.');
        }
        $shopee = str_starts_with($accountKey, 'shopee-');
        $table = $shopee ? 'shopee_tokens' : 'tiktok_tokens';
        if (! Schema::hasColumn($table, 'account_key')) {
            throw new \RuntimeException('Identitas akun token belum tersedia.');
        }
        $tokens = DB::table($table)->where('account_key', $accountKey)->whereRaw('COALESCE(is_active, true) = true')->orderByDesc('id')->get();
        $token = $tokens->first();
        if (! $token || '' === trim((string) ($token->access_token ?? ''))) {
            throw new \RuntimeException('Token akun belum tersedia.');
        }
        $expiry = $token->access_token_expire_at ?? $token->expire_at ?? null;
        if (! $expiry || Carbon::parse($expiry)->lessThanOrEqualTo(now()->addMinutes(2))) {
            throw new MarketplaceTokenExpired();
        }
        if ($shopee) {
            if (1 !== $tokens->pluck('shop_id')->unique()->count() || ! ($token->shop_id ?? null)) {
                throw new \RuntimeException('Identitas toko Shopee ambigu.');
            }

            return $this->contexts[$accountKey] = ['config' => $this->accounts->shopeeContext($accountKey), 'token' => $token->access_token, 'shop_id' => (string) $token->shop_id];
        }
        $tokenShopId = trim((string) ($token->shop_id ?? ''));
        $config = $this->accounts->tiktokContext($accountKey, $requireWarehouse);
        if ($tokens->pluck('shop_id')->filter()->unique()->count() > 1) {
            throw new \RuntimeException('Identitas toko pada token TikTok belum jelas.');
        }
        if ('' === $tokenShopId) {
            // Legacy token rows omit shop_id: prove ownership with the token's authorized-shop API.
            $authorized = $this->request(
                ['config' => $config, 'token' => $token->access_token, 'cipher' => ''],
                false,
                'GET',
                '/authorization/202309/shops', [], null, false, $timeout
            );
            $authorizedShops = $authorized['shops'] ?? [];
            if (! is_array($authorizedShops) || 1 !== count($authorizedShops) || ! is_array($authorizedShops[0] ?? null)) {
                throw new \RuntimeException('Otorisasi toko TikTok ambigu.');
            }
            $tokenShopId = (string) ($authorizedShops[0]['id'] ?? '');
            $authorizedCipher = (string) ($authorizedShops[0]['cipher'] ?? '');
            if ('' === $tokenShopId || '' === $authorizedCipher) {
                throw new \RuntimeException('Identitas toko TikTok tidak lengkap.');
            }
        }
        $query = DB::table('tiktok_shops')->where('shop_id', $tokenShopId);
        if (Schema::hasColumn('tiktok_shops', 'account_key')) {
            $query->where('account_key', $accountKey);
        }
        $shops = $query->get();
        if (1 !== $shops->count()) {
            throw new \RuntimeException('Identitas toko TikTok ambigu.');
        }
        $shop = $shops->first();
        $id = (string) ($shop->shop_id ?? $shop->id ?? '');
        $cipher = (string) ($shop->cipher ?? $shop->shop_cipher ?? '');
        if (isset($authorizedCipher) && ! hash_equals($authorizedCipher, $cipher)) {
            throw new \RuntimeException('Identitas toko TikTok tidak cocok dengan otorisasi.');
        }
        if ('' === $id || '' === $cipher) {
            throw new \RuntimeException('Identitas toko TikTok belum lengkap.');
        }

        return $this->contexts[$accountKey] = ['config' => $config, 'token' => $token->access_token, 'shop_id' => $id, 'cipher' => $cipher];
    }

    public function call(string $accountKey, string $method, string $path, array $query = [], ?array $body = null,
        int $timeout = 30, bool $requireWarehouse = true, ?string $expectedShopId = null): array
    {
        $context = $this->context($accountKey, $requireWarehouse, $timeout);
        if ($expectedShopId !== null && $context['shop_id'] !== $expectedShopId) {
            throw new \DomainException('Akun toko TikTok berubah selama proses. Periksa akun dan coba kembali.');
        }

        return $this->request($context, str_starts_with($accountKey, 'shopee-'), $method, $path, $query, $body, false, $timeout);
    }

    public function createTiktokProduct(array $body): array
    {
        return $this->request($this->context('tiktok-agnishopbjm', false, 6), false, 'POST', '/product/202309/products', [], $body, true, 8);
    }

    public function prepareShopeeVariantMutation(string $accountKey, string $expectedShopId, string $path): \Closure
    {
        $paths = array_map(fn (string $kind): string => '/api/v2/product/'.$kind, [
            'update_tier_variation', 'add_model', 'update_model', 'update_price', 'update_stock',
        ]);
        if (! in_array($accountKey, ['shopee-agnishopbjm', 'shopee-gitacollectionbjm'], true)
            || ! in_array($path, $paths, true)) {
            throw new \DomainException('Operasi varian Shopee tidak valid.');
        }
        $context = $this->context($accountKey, false, 6);
        if ($context['shop_id'] !== $expectedShopId) {
            throw new \DomainException('Identitas toko Shopee berubah.');
        }

        return fn (array $body): array => $this->request($context, true, 'POST', $path, [], $body, false, 8, true);
    }

    public function prepareShopeeVariantRead(string $accountKey, string $expectedShopId): \Closure
    {
        $context = $this->context($accountKey, false, 8);
        if ($context['shop_id'] !== $expectedShopId) {
            throw new \DomainException('Identitas toko Shopee berubah.');
        }

        return fn (string $path, array $query): array => $this->request($context, true, 'GET', $path, $query, null, false, 8, true);
    }

    public function uploadShopeeVariantImage(string $accountKey, string $bytes): string
    {
        return ($this->prepareShopeeVariantImageUpload($accountKey, $bytes, null))();
    }

    public function prepareShopeeVariantImageUpload(string $accountKey, string $bytes, ?string $expectedShopId): \Closure
    {
        $context = $this->context($accountKey, false, 8);
        if ($expectedShopId !== null && $context['shop_id'] !== $expectedShopId) {
            throw new \DomainException('Identitas toko Shopee berubah.');
        }
        $config = $context['config'];
        $path = '/api/v2/media_space/upload_image';
        $timestamp = time();
        $query = ['partner_id' => $config['partner_id'], 'timestamp' => $timestamp,
            'sign' => hash_hmac('sha256', $config['partner_id'].$path.$timestamp, $config['partner_key'])];
        $type = @getimagesizefromstring($bytes)['mime'] ?? '';
        $extension = match ($type) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new \DomainException('Format gambar tidak valid.'),
        };
        $request = Http::timeout(12)->withoutRedirecting()
            ->attach('image', $bytes, 'variant.'.$extension, ['Content-Type' => $type]);
        $url = rtrim($config['host'], '/').$path.'?'.http_build_query($query);

        return function () use ($request, $url): string {
            try {
                $response = $request->post($url, ['scene' => 'normal']);
                $json = $response->json();
                $image = $json['response']['image_info']['image_id'] ?? null;
                $list = $json['response']['image_info_list'] ?? null;
                if ($image === null && is_array($list) && count($list) === 1
                    && in_array($list[0]['id'] ?? null, [0, '0'], true) && ($list[0]['error'] ?? null) === '') {
                    $image = $list[0]['image_info']['image_id'] ?? null;
                }
                if ($response->successful() && ($json['error'] ?? null) === '' && is_string($image) && $image !== '') {
                    return $image;
                }
            } catch (\Throwable) {
                // Client exceptions can contain signed URLs.
            }
            throw new \DomainException('Unggah gambar varian Shopee gagal.');
        };
    }

    public function prepareShopeeModelSkuUpdate(string $sourceId, string $expectedShopId): \Closure
    {
        if (!ctype_digit($sourceId)) { throw new \DomainException('Identitas produk Agni tidak valid.'); }
        $context = $this->context('shopee-agnishopbjm', false, 6);
        if ($context['shop_id'] !== $expectedShopId) { throw new \DomainException('Akun sumber Agni berubah sebelum pengiriman.'); }
        // Freeze the account before the durable marker. One HTTP request, no retry or redirect.
        return function (string $modelId, string $sku) use ($context, $sourceId): array {
            $body = ['item_id'=>(int)$sourceId, 'model'=>[['model_id'=>(int)$modelId, 'model_sku'=>$sku]]];
            $data = $this->request($context, true, 'POST', '/api/v2/product/update_model', [], $body, false, 8, true);
            $models = $data['model'] ?? null;
            if (!is_array($models) || !array_is_list($models) || count($models)!==1
                || (string)($models[0]['model_id']??'')!==$modelId || ($models[0]['model_sku']??null)!==$sku) {
                throw new \RuntimeException('Hasil update SKU Agni belum pasti. Periksa Status tanpa mengirim ulang.');
            }
            return $data;
        };
    }

    public function prepareTiktokProductCreation(string $expectedShopId): \Closure
    {
        $context = $this->context('tiktok-agnishopbjm', false, 6);
        if ($context['shop_id'] !== $expectedShopId) {
            throw new \DomainException('Akun toko TikTok berubah sebelum pengiriman. Periksa akun dan coba kembali.');
        }

        // Keep validated signing credentials only in memory; do not resolve another shop after the attempt marker.
        return fn (array $body): array => $this->request($context, false, 'POST', '/product/202309/products', [], $body, true, 8);
    }

    public function prepareTiktokProductVariantEdit(string $targetId, string $expectedShopId): \Closure
    {
        if (! ctype_digit($targetId)) {
            throw new \DomainException('Identitas produk TikTok tidak valid.');
        }
        $context = $this->context('tiktok-agnishopbjm', false, 6);
        if ($context['shop_id'] !== $expectedShopId) {
            throw new \DomainException('Akun toko TikTok berubah sebelum pengiriman. Periksa akun dan coba kembali.');
        }

        // Resolve account context before the durable attempt marker; the mutation itself never retries.
        return fn (array $body): array => $this->request($context, false, 'POST', '/product/202509/products/'.$targetId.'/partial_edit', [], $body, true, 8, true);
    }

    public function uploadTiktokImage(string $bytes, string $useCase, bool $retry = true, ?string $expectedShopId = null): string
    {
        return ($this->prepareTiktokImageUpload($bytes, $useCase, $retry, $expectedShopId))();
    }

    public function prepareTiktokImageUpload(string $bytes, string $useCase, bool $retry, ?string $expectedShopId): \Closure
    {
        try {
            $context = $this->context('tiktok-agnishopbjm', false, 6);
        } catch (\Throwable) {
            throw new \DomainException('Otorisasi akun TikTok untuk gambar gagal. Periksa akun dan token lalu coba kembali.');
        }
        if ($expectedShopId !== null && $context['shop_id'] !== $expectedShopId) {
            throw new \DomainException('Akun toko TikTok untuk gambar berubah.');
        }
        try {
            $config = $context['config'];
            $path = '/product/202309/images/upload';
            $query = ['app_key' => $config['app_key'], 'timestamp' => time()];
            ksort($query);
            $base = $config['app_secret'].$path;
            foreach ($query as $key => $value) { $base .= $key.$value; }
            // TikTok multipart signatures exclude the multipart body.
            $query['sign'] = hash_hmac('sha256', $base.$config['app_secret'], $config['app_secret']);
            $request = Http::timeout(12)->withHeaders(['x-tts-access-token' => $context['token']]);
            if ($retry) {
                $request->retry(3, 250, fn ($e) => $e instanceof ConnectionException || ($e instanceof RequestException
                    && (in_array($e->response->status(), [408, 429], true) || $e->response->serverError())), throw: false);
            } else {
                $request->withoutRedirecting();
            }
            $request->attach('data', $bytes, 'product.jpg');
            $url = rtrim($config['api_host'], '/').$path.'?'.http_build_query($query);
        } catch (\Throwable) {
            throw new \DomainException('Upload gambar TikTok gagal. Periksa koneksi lalu coba kembali.');
        }
        return function () use ($request, $url, $useCase, $retry): string {
            try {
                $response = $request->post($url, ['use_case' => $useCase]);
                $json = $response->json();
            } catch (\Throwable) {
                throw new \DomainException('Upload gambar TikTok gagal. Periksa koneksi lalu coba kembali.');
            }
            if ($response->successful() && in_array($json['code'] ?? null, [0, '0'], true)
                && is_string($json['data']['uri'] ?? null) && $json['data']['uri'] !== '') {
                return $json['data']['uri'];
            }
            $code = $json['code'] ?? null;
            $code = is_int($code) || (is_string($code) && ctype_digit($code)) ? filter_var($code, FILTER_VALIDATE_INT) : false;
            $message = 'Upload gambar TikTok gagal (HTTP '.$response->status().($code === false ? '' : ', kode '.$code).'). Periksa gambar dan akun lalu coba kembali.';
            if (! $retry && ($response->successful() || $response->clientError()) && $code !== false && $code > 0
                && (! isset($json['data']) || $json['data'] === [])) {
                throw new StockHubTiktokProductRejected($message);
            }
            throw new \DomainException($message);
        };
    }

    private function request(array $context, bool $shopee, string $method, string $path, array $query = [], ?array $body = null, bool $creation = false, int $timeout = 30, bool $variantEdit = false): array
    {
        $config = $context['config'];
        $timestamp = time();
        if ($shopee) {
            $query = [...$query, 'partner_id' => $config['partner_id'], 'timestamp' => $timestamp, 'access_token' => $context['token'], 'shop_id' => $context['shop_id']];
            $query['sign'] = hash_hmac('sha256', $config['partner_id'].$path.$timestamp.$context['token'].$context['shop_id'], $config['partner_key']);
            $host = $config['host'];
        } else {
            $query = [...$query, 'app_key' => $config['app_key'], 'timestamp' => $timestamp];
            if ('' !== $context['cipher']) {
                $query['shop_cipher'] = $context['cipher'];
            }
            ksort($query);
            $base = $config['app_secret'].$path;
            foreach ($query as $key => $value) {
                $base .= $key.$value;
            }
            $base .= null === $body ? '' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $query['sign'] = hash_hmac('sha256', $base.$config['app_secret'], $config['app_secret']);
            $host = $config['api_host'];
        }
        try {
            $request = Http::timeout($timeout)->acceptJson();
            // A single transient detail failure would discard a scan of the entire catalog.
            // Restrict retries to product reads. Writes still use the attempt journal.
            if ($method === 'GET' && (str_starts_with($path, '/api/v2/product/')
                || str_starts_with($path, '/product/202309/products/'))) {
                $request->retry(3, 400, static fn (\Throwable $e) =>
                    $e instanceof \Illuminate\Http\Client\ConnectionException
                    || ($e instanceof \Illuminate\Http\Client\RequestException
                        && in_array($e->response->status(), [408, 429, 500, 502, 503, 504], true)), throw: false);
            }
            if ($variantEdit) { $request = $request->withOptions(['allow_redirects' => false]); }
            if (! $shopee) {
                $request = $request->withHeaders(['x-tts-access-token' => $context['token']]);
            }
            $url = rtrim($host, '/').$path.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            $response = 'GET' === $method ? $request->get($url) : $request->withBody(json_encode($body ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'application/json')->post($url);
            $json = json_decode($response->body(), true, 512, JSON_BIGINT_AS_STRING);
            if($shopee&&$variantEdit&&$method==='POST'&&($response->successful()||($response->status()>=400&&$response->status()<500))
                &&is_array($json)&&is_string($json['error']??null)&&trim($json['error'])!==''
                &&(!array_key_exists('response',$json)||$json['response']===[])) {
                $error = trim($json['error']);
                $safeCode = preg_match('/^[a-z][a-z0-9_-]{1,31}\.[a-z0-9_.-]{1,79}$/D', $error) ? $error : null;
                $kind = basename($path);
                throw new StockHubAgniSkuRejected('Shopee menolak '.$kind
                    .($safeCode === null ? '' : ' (kode '.$safeCode.', HTTP '.$response->status().')').'.');
            }
            $errorCode = is_array($json) ? filter_var($json['code'] ?? null, FILTER_VALIDATE_INT) : false;
            $returnedIdentity = is_array($json) && (! empty($json['data']['product_id']) || ! empty($json['data']['id']));
            if ($variantEdit && !$shopee) {
                $rawCode = is_array($json) ? ($json['code'] ?? null) : null;
                $errorCode = (is_int($rawCode) || (is_string($rawCode) && ctype_digit($rawCode))) ? filter_var($rawCode, FILTER_VALIDATE_INT) : false;
                // Any nonempty result may contain acceptance evidence: it cannot establish a safe rejection.
                $returnedIdentity = is_array($json) && isset($json['data']) && $json['data'] !== [];
            }
            if (! $shopee && ! $creation && $response->successful() && $method === 'GET'
                && preg_match('~^/product/202309/products/[0-9]+$~D', $path)
                && ($query['return_under_review_version'] ?? null) === 'true'
                && is_array($json) && in_array($json['code'] ?? null, [12052547, '12052547'], true)
                && (! isset($json['data']) || $json['data'] === [])) {
                throw new StockHubTiktokReviewVersionUnavailable();
            }
            if ($creation && $response->status() < 500 && (! $variantEdit || ($response->status() >= 200 && $response->status() < 300 || $response->status() >= 400)) && $errorCode !== false && $errorCode !== 0 && ! $returnedIdentity) {
                $message = $errorCode === 12052217
                    ? 'TikTok mewajibkan kategori V2 (kode 12052217). Coba Lagi untuk memuat dan memvalidasi kategori V2.'
                    : 'TikTok menolak produk (kode '.(int) $json['code'].'). Periksa kategori, atribut, dan data produk.';
                throw new StockHubTiktokProductRejected($message);
            }
            $ok = $response->successful() && is_array($json) && ($shopee
                ? array_key_exists('error', $json) && '' === $json['error']
                : isset($json['code']) && '0' === (string) $json['code']);
            if (! $ok || ! is_array($json[$shopee ? 'response' : 'data'] ?? null)) {
                throw new \RuntimeException('invalid_response');
            }

            return $json[$shopee ? 'response' : 'data'];
        } catch (StockHubTiktokProductRejected|StockHubTiktokReviewVersionUnavailable|StockHubAgniSkuRejected $e) {
            throw $e;
        } catch (\Throwable) {
            // Never expose a client exception: its URL contains signed credentials.
            throw new \RuntimeException('Marketplace gagal atau respons tidak lengkap. Segarkan token/katalog dan periksa kembali.');
        }
    }
}
