# Mobile Three Marketplace Variant Editor Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Tambahkan form mobile untuk membuat atau mengedit satu varian Agni sekaligus memproses Shopee Agni, Shopee Gita, dan TikTok Agni dengan hasil yang dapat dipulihkan per toko.

**Architecture:** Form menyimpan gambar sementara dan input sebagai run idempoten. Orkestrator Laravel menyiapkan identitas segar, mencatat stok awal varian baru di Stock Master, mengirim Agni lebih dulu, lalu memproses Gita dan TikTok melalui adapter terpisah. Setiap mutasi memiliki attempt marker sebelum HTTP dan diverifikasi lewat pembacaan ulang.

**Tech Stack:** Laravel 11, PHP 8.2, PostgreSQL/SQLite tests, Vue 3, Vite, PHPUnit 10, Node test runner.

## Global Constraints

- Spesifikasi acuan: `docs/superpowers/specs/2026-11-30-mobile-three-marketplace-variant-editor-design.md`.
- Produk induk tidak diedit; field berat/dimensi hanya pada tingkat SKU bila kontrak toko mewajibkannya.
- SKU dan nilai pilihan varian sama di tiga toko; harga dan foto boleh berbeda dengan nilai awal dari Agni.
- Stok awal varian baru dicatat tepat sekali di Stock Master sebelum mutasi marketplace; stok varian lama hanya berubah melalui alur penyesuaian Stock Master.
- Produk induk tujuan yang tidak ada dilewati. Varian tujuan yang tidak ada ditambahkan. Identitas ambigu atau struktur tidak cocok berhenti pada toko terkait.
- Jangan mengulang mutasi yang hasilnya belum pasti. GET status tidak boleh membuat panggilan mutasi marketplace.
- Pengujian otomatis memakai HTTP tiruan dan tidak mengubah toko nyata.

---

## File Map

| File | Tanggung jawab |
| --- | --- |
| `backend/database/migrations/2026_11_30_000001_create_mobile_variant_editor_tables.php` | Run, guard, attempt, dan aset sementara. |
| `backend/app/Http/Controllers/MobileVariantController.php` | Validasi HTTP, unggah aset, start, koreksi, GET status, dan step. |
| `backend/app/Services/MobileVariantInput.php` | Normalisasi nilai bersama dan harga per akun. |
| `backend/app/Services/MobileVariantIdentity.php` | Bukti produk/varian per akun serta deteksi SKU/kombinasi bentrok. |
| `backend/app/Services/MobileVariantStockMaster.php` | Saldo awal tepat sekali, perubahan SKU tanpa menghilangkan ledger. |
| `backend/app/Services/MobileVariantImages.php` | Penyimpanan sementara dan validasi berkas yang terikat run. |
| `backend/app/Services/MobileVariantShopeeGateway.php` | Pembacaan, validasi, payload, unggah, mutasi, dan verifikasi Shopee per akun. |
| `backend/app/Services/MobileVariantTiktokGateway.php` | Pembacaan live/review, payload, unggah, mutasi, dan verifikasi TikTok. |
| `backend/app/Services/MarketplaceStockMirrorTransport.php` | Closure mutasi Shopee yang membekukan konteks akun sebelum attempt marker. |
| `backend/app/Services/MobileVariantRunService.php` | State machine, koordinasi, attempt permanen, hasil per toko, pemulihan. |
| `backend/routes/api.php` | Rute editor mobile tanpa kewajiban login. |
| `frontend/src/pages/mobileVariantEditorState.js` | Model form dan pengendali request serial yang dapat dipulihkan. |
| `frontend/src/components/MobileVariantEditor.vue` | Form, koreksi, progres, dan hasil per toko. |
| `frontend/src/pages/MobileProductManagement.vue` | Tombol tambah/edit dan integrasi editor di detail Agni. |
| `frontend/src/services/index.js` | Klien API editor. |

### Task 1: Kontrak input, tabel proses, dan API draft

**Files:** Create migration, `MobileVariantInput.php`, `MobileVariantRunService.php`, `MobileVariantController.php`, `backend/tests/Feature/MobileVariantDraftTest.php`; modify `backend/routes/api.php`.

**Interfaces:** `MobileVariantRunService::start(array $input): array`, `show(string $runId): array`, `source(string $productId): ?array`; `MobileVariantInput::normalize(array $input): array`. Rute: `POST /api/mobile/variant-runs`, `GET /api/mobile/variant-runs/{runId}`, dan `GET /api/mobile/variant-runs/source/{productId}`. Start hanya menyimpan run; belum mengirim marketplace.

- [ ] **Step 1: Write the failing test.** Uji request key sama mengembalikan run yang sama, request key sama dengan body berbeda memberi 409, GET tidak mengirim HTTP, dan akun tujuan tidak diterima dari browser. Contoh asersi:

```php
$first = $this->actingAs($user)->postJson('/api/mobile/variant-runs', $valid)->assertOk()->json('data.run_id');
$this->actingAs($user)->postJson('/api/mobile/variant-runs', $valid)->assertJsonPath('data.run_id', $first);
$this->actingAs($user)->postJson('/api/mobile/variant-runs', [...$valid, 'seller_sku' => 'OTHER'])->assertStatus(409);
$this->actingAs($user)->getJson('/api/mobile/variant-runs/'.$first)->assertOk();
Http::assertNothingSent();
```

- [ ] **Step 2: Run RED.** `cd backend; php vendor/bin/phpunit tests/Feature/MobileVariantDraftTest.php` harus gagal karena rute/tabel belum ada.
- [ ] **Step 3: Implement.** Buat `mobile_variant_runs` dengan UUID id, unique request_key, request_hash, source_product_id, nullable source_variant_id, nullable stock_master_id, operation, status, phase, JSON state, timestamps; `mobile_variant_guards` unique source_product_id dan active run_id; `mobile_variant_attempts` berisi UUID, `(run_id, account_key, mutation_kind, sequence)` unik, attempted_at, outcome, dan result JSON; `mobile_variant_assets` berisi UUID, request_key, disk_path, MIME, dimensi, byte count, dan expires_at. Gunakan hash dari input kanonis. Berdasarkan pembaruan akses 2026-12-07, rute GET/POST halaman mobile tidak memerlukan login; akun marketplace tetap ditetapkan server. Implementasi idempoten memakai transaksi dan lock guard:

```php
if ($existing = DB::table('mobile_variant_runs')->where('request_key', $input['request_key'])->first()) {
    abort_unless(hash_equals($existing->request_hash, $hash), 409, 'Kunci permintaan dipakai untuk input berbeda.');
    return $this->snapshot($existing);
}
```

- [ ] **Step 4: Run GREEN.** Jalankan test file tersebut dan `php artisan route:list --path=mobile/variant-runs`; GET status harus membaca database saja.
- [ ] **Step 5: Commit.** `git add backend/database/migrations backend/app/Http/Controllers/MobileVariantController.php backend/app/Services/MobileVariantInput.php backend/app/Services/MobileVariantRunService.php backend/routes/api.php backend/tests/Feature/MobileVariantDraftTest.php` lalu `git commit -m "feat: persist mobile variant drafts"`.

### Task 2: Identitas segar dan Stock Master

**Files:** Create `MobileVariantIdentity.php`, `MobileVariantStockMaster.php`, `backend/tests/Feature/MobileVariantIdentityTest.php`, `backend/tests/Feature/MobileVariantStockMasterTest.php`; modify run service.

**Interfaces:** `MobileVariantIdentity::prepare(array $draft, array $snapshots): array` menghasilkan `source`, `accounts[account_key]` dengan `action` (`add`, `edit`, `skip`, `blocked`), remote product/variant IDs dan alasan. Setiap snapshot akun ialah `{shop_id, product_id|null, variants:[{id,seller_sku,variation_values}], sku_owners:[{product_id,variant_id,seller_sku}]}` dan berasal dari pembacaan segar gateway pada Task 4–6; test Task 2 memasok fixture struktur ini. `MobileVariantStockMaster::assertReady(array $plan): void`; `recordInitialStock(string $runId, array $plan): int` menghasilkan stock_master_id sebelum mutasi; `linkVerifiedAgni(string $runId, array $plan, array $verified): int` menautkan ID Agni setelah verifikasi.

- [ ] **Step 1: Write failing tests.** Fixture Agni/Gita/TikTok dengan SKU sama tetapi ID berbeda harus menghasilkan edit berdasarkan ID; target tanpa varian menghasilkan add; target tanpa produk menghasilkan skip. Duplikasi SKU, relasi remote silang, dan SKU baru milik produk lain harus blocked. Varian baru membuat satu baris Stock Master dan saldo awal termasuk nol sebelum marketplace dipanggil; pemanggilan ulang `recordInitialStock` tidak membuat baris/adjustment kedua. Penolakan Agni meninggalkan baris tanpa mapping. Edit SKU mempertahankan ID dan `stock_adjustments`.
- [ ] **Step 2: Run RED.** `cd backend; php vendor/bin/phpunit tests/Feature/MobileVariantIdentityTest.php tests/Feature/MobileVariantStockMasterTest.php`.
- [ ] **Step 3: Implement.** Klasifikasikan snapshot segar yang diberikan caller dengan `marketplace_listings` berakun tepat seperti `MobileAgniCatalogService`; jangan menyimpulkan identitas dari judul atau SKU yang ambigu. Task 2 tidak memanggil HTTP; Task 6 menyusun snapshot segar melalui gateway sebelum memanggil `prepare`. Kunci baris Stock Master pada transaksi. Untuk stok awal, simpan referensi run pada tabel run dan periksa `stock_master_id` sebelum insert kedua; catat `stock_adjustments` reason `receiving` hanya bila saldo awal positif. Biarkan baris baru tanpa mapping sampai hasil Agni terbukti. Perubahan SKU lama mengubah `internal_sku` pada baris yang sama setelah verifikasi Agni.

```php
$row = DB::table('mobile_variant_runs')->where('id', $runId)->lockForUpdate()->first();
if ($row->stock_master_id !== null) return (int) $row->stock_master_id;
$id = DB::table('stock_master')->insertGetId([
    'internal_sku' => $plan['seller_sku'],
    'product_name' => $plan['product_name'],
    'variant_name' => $plan['variant_name'],
    'stock_qty' => $plan['initial_stock'],
    'created_at' => now(), 'updated_at' => now(),
]);
DB::table('mobile_variant_runs')->where('id', $runId)->update(['stock_master_id' => $id]);
return $id;
```

  Tambahkan adjustment awal bernilai positif dalam transaksi yang sama; saldo nol cukup diwakili baris Stock Master. `linkVerifiedAgni` mengisi relasi Agni setelah pembacaan ulang sukses. Pada edit, update `internal_sku` dan `shopee_seller_sku` pada ID lama tanpa mengganti saldo atau riwayat.
- [ ] **Step 4: Run GREEN.** Jalankan dua test file dan regresi `MobileStockMasterApiTest.php`.
- [ ] **Step 5: Commit.** `git add backend/app/Services/MobileVariantIdentity.php backend/app/Services/MobileVariantStockMaster.php backend/app/Services/MobileVariantRunService.php backend/database/migrations backend/tests/Feature/MobileVariantIdentityTest.php backend/tests/Feature/MobileVariantStockMasterTest.php` lalu commit `feat: resolve mobile variant identity and stock owner`.

### Task 3: Gambar sementara dan field wajib SKU

**Files:** Create `MobileVariantImages.php`, `backend/tests/Feature/MobileVariantImagesTest.php`; modify controller, input, routes. Tabel aset sudah dibuat pada Task 1.

**Interfaces:** `MobileVariantImages::store(UploadedFile $file, string $requestKey): array` mengembalikan `{asset_id, mime, width, height}`; `read(string $assetId, string $requestKey): string` hanya untuk run pemilik. `MobileVariantInput::normalize` menyimpan ID aset, bukan URL lokal.

- [ ] **Step 1: Write failing tests.** Terima gambar JPEG/PNG valid dan tolak file yang MIME, ukuran byte, dimensi, atau request key-nya tidak cocok; GET run tidak memuat path file. Buat satu kasus gambar Agni yang dipakai Gita/TikTok dan dua override gambar target.
- [ ] **Step 2: Run RED.** `cd backend; php vendor/bin/phpunit tests/Feature/MobileVariantImagesTest.php`.
- [ ] **Step 3: Implement.** Upload melalui `POST /api/mobile/variant-assets`, validasi MIME dari isi berkas, batasi ukuran/dimensi sesuai kontrak adapter paling ketat saat persiapan, dan simpan pada disk privat. Aset dipakai ulang hanya dalam run pemilik; hapus aset kedaluwarsa saat upload berikutnya atau setelah run terminal.

```php
$image = @getimagesize($file->getRealPath());
abort_unless($image !== false && in_array($image['mime'], ['image/jpeg', 'image/png'], true), 422, 'Gambar varian harus JPEG atau PNG.');
abort_unless($file->getSize() <= 5 * 1024 * 1024, 422, 'Ukuran gambar varian terlalu besar.');
```

- [ ] **Step 4: Run GREEN.** Jalankan test gambar; pastikan file berbahaya dan path privat tidak masuk respons JSON.
- [ ] **Step 5: Commit.** Commit aset, controller, migrasi, route, dan test sebagai `feat: stage mobile variant images safely`.

### Task 4: Adapter Shopee Agni dan Gita

**Files:** Create `MobileVariantShopeeGateway.php`, `backend/tests/Feature/MobileVariantShopeeGatewayTest.php`; modify `MarketplaceStockMirrorTransport.php` untuk closure akun yang dibekukan.

**Interfaces:** `snapshot(string $accountKey, array $draft): array` menghasilkan bentuk snapshot Task 2 dari pembacaan akun segar; `prepare(string $accountKey, array $draft, array $identity): array`, `upload(string $accountKey, array $asset): string`, `submit(string $accountKey, array $plan): array`, `verify(string $accountKey, array $plan): array`. Account key dibatasi pada dua akun Shopee.

- [ ] **Step 1: Write failing tests.** Intercept signed Shopee HTTP for both shop IDs. Cover add option plus model, edit existing model with ID pin, SKU rename, image ID, price, stock, supported weight/dimensions, API rejection, timeout after attempt, and readback mismatch. Assert no Gita request uses Agni token/shop ID. Validate item lists including inactive products before declaring Gita parent missing. Untuk edit nilai opsi bersama, pastikan opsi yang dipakai varian lain tidak ikut berubah tanpa izin. Existing-model price and stock edits use separate `update_price` and `update_stock` requests with independent attempt kinds.
- [ ] **Step 2: Run RED.** `cd backend; php vendor/bin/phpunit tests/Feature/MobileVariantShopeeGatewayTest.php`.
- [ ] **Step 3: Implement.** Reuse account-aware signing and Shopee tier/model conventions from `OmnichannelController::shopeeAddVariant`, but move the minimum payload logic into the new gateway. Tambah `MarketplaceStockMirrorTransport::prepareShopeeVariantMutation(string $accountKey, string $expectedShopId, string $path): Closure`, yang membekukan konteks akun dan mengizinkan hanya `update_tier_variation`, `add_model`, `update_model`, `update_price`, dan `update_stock`. Closure menerima body dan melakukan satu signed POST tanpa retry. `submit` memanggil closure untuk tepat satu mutasi yang dipilih; opsi tier baru, pembuatan model, SKU/metadata, harga, dan stok adalah mutation kind berbeda sehingga masing-masing mendapat attempt row permanen. Jangan panggil endpoint controller lama. `verify` memerlukan `get_item_base_info`/`get_model_list` segar dan identitas model serta nilai yang tepat.

```php
abort_unless(in_array($accountKey, ['shopee-agnishopbjm', 'shopee-gitacollectionbjm'], true), 422);
$path = '/api/v2/product/update_model';
$send = $transport->prepareShopeeVariantMutation($accountKey, $plan['shop_id'], $path);
$body = ['item_id' => (int) $plan['product_id'], 'model' => [$plan['model_payload']]];
return $send($body);
```

- [ ] **Step 4: Run GREEN.** Jalankan gateway test serta regresi Shopee variant/stock API yang terdampak.
- [ ] **Step 5: Commit.** Commit gateway dan test sebagai `feat: add account-bound Shopee variant adapter`.

### Task 5: Adapter TikTok

**Files:** Create `MobileVariantTiktokGateway.php`, `backend/tests/Feature/MobileVariantTiktokGatewayTest.php`; modify `StockHubTiktokVariantPayload.php` only for pure reusable building rules with old tests retained.

**Interfaces:** `snapshot(array $draft): array` menghasilkan bentuk snapshot Task 2 dari pembacaan live/review segar; `prepare(array $draft, array $identity): array`, `upload(array $asset): string`, `submit(array $plan): array`, `verify(array $plan): array`. Hasil verify ialah `verified`, `under_review`, `blocked`, atau `unverified` beserta ID SKU yang terbukti.

- [ ] **Step 1: Write failing tests.** Produk TikTok yang ada tetapi SKU hilang menghasilkan add; SKU yang ada dan ID cocok menghasilkan edit; SKU baru milik produk TikTok lain blocked. Uji gambar `ATTRIBUTE_IMAGE`, ID atribut, gudang, harga IDR, stok nol, berat/dimensi per SKU, status review, beda snapshot live/review, dan respons hilang tanpa submit kedua.
- [ ] **Step 2: Run RED.** `cd backend; php vendor/bin/phpunit tests/Feature/MobileVariantTiktokGatewayTest.php`.
- [ ] **Step 3: Implement.** Pakai `StockHubTiktokProductGateway` untuk pembacaan/upload dan kontrak `StockHubTiktokVariantPayload` untuk skema/retained SKU. Buat edit sebagian yang mempertahankan seluruh SKU lain, ID, harga, dan stoknya; hanya SKU terpilih berubah atau bertambah. Verifikasi di snapshot live/review yang didukung dan sebut under_review bila audit belum approved.

```php
$retained = $payload->retained($target);
$changed = array_map(fn (array $row) => (string) $row['id'] === $plan['sku_id'] ? $plan['edited_row'] : $row, $retained);
return ['save_mode' => 'LISTING', 'skus' => $plan['action'] === 'add' ? [...$retained, $plan['new_row']] : $changed];
```

- [ ] **Step 4: Run GREEN.** Jalankan test adapter dan regresi `StockHubTiktokVariantTest.php`, `StockHubTiktokVariantGatewayTest.php`, serta `StockHubTiktokVariantRepairTest.php`.
- [ ] **Step 5: Commit.** Commit adapter, pure payload changes, dan test sebagai `feat: add TikTok mobile variant adapter`.

### Task 6: Orkestrasi, percobaan permanen, dan pemulihan

**Files:** Modify `MobileVariantRunService.php`, controller, routes; create `backend/tests/Feature/MobileVariantRunTest.php`.

**Interfaces:** `step(string $runId): array`, `correct(string $runId, array $input): array`; rute `POST /api/mobile/variant-runs/{runId}/step` dan `POST /api/mobile/variant-runs/{runId}/correct`. Snapshot memuat `run_id`, `status`, `phase`, `required_fields`, `accounts`, `message`. Tidak ada step yang melakukan lebih dari satu mutasi marketplace.

- [ ] **Step 1: Write failing tests.** Uji Stock Master → Agni → Gita → TikTok, parent target hilang, target SKU hilang, penolakan Agni dengan stok tetap tercatat tanpa mapping, kegagalan satu target dan keberhasilan lainnya, request sama setelah reload, timeout tepat sesudah attempt, koreksi sebelum attempt, mutasi katalog lain aktif, serta sanitasi pesan. GET dan koreksi tidak boleh mengirim mutasi. Uji preflight TikTok gagal sebelum POST: attempt tidak boleh berstatus hasil tak pasti dan operator boleh melanjutkan setelah koreksi; setelah POST timeout, tidak boleh ada pengiriman kedua.
- [ ] **Step 2: Run RED.** `cd backend; php vendor/bin/phpunit tests/Feature/MobileVariantRunTest.php`.
- [ ] **Step 3: Implement.** Buat state machine langkah terukur. Ambil guard produk dan `MarketplaceStockMirrorLease` sebelum pekerjaan yang membaca/menulis marketplace. Simpan snapshot/fingerprint, phase, dan hasil toko; setelah preflight berhasil, panggil `recordInitialStock` untuk varian baru sebelum mutasi Agni. Siapkan closure transport dengan akun terverifikasi. TikTok gateway saat ini melakukan GET preflight di dalam closure; pindahkan pemeriksaan fallible itu sebelum marker atau gunakan exception bertipe yang membuktikan belum ada POST, lalu catat outcome `not_sent` yang boleh dikoreksi. Insert attempt permanen dalam transaksi tepat sebelum HTTP. Jika request timeout atau respons tak diketahui setelah kemungkinan POST, status menjadi `submitted_unverified` dan step berikutnya hanya readback. Setelah Agni terverifikasi, panggil `linkVerifiedAgni`; bila gagal, berhenti tanpa mengulang Shopee. Penyimpanan mapping ke `marketplace_listings` hanya setelah ID tepat terbukti. Guard dilepas hanya saat seluruh hasil terminal dan tidak ada percobaan yang hasilnya belum pasti; status review/tidak pasti tetap memegang guard sampai rekonsiliasi eksplisit.

```php
DB::transaction(function () use ($runId, $accountKey, $kind, $sequence): void {
    DB::table('mobile_variant_attempts')->insert([
        'run_id' => $runId, 'account_key' => $accountKey,
        'mutation_kind' => $kind, 'sequence' => $sequence,
        'outcome' => 'attempted', 'attempted_at' => now(),
    ]);
});
```

  Sebelum tahap baru, periksa attempt yang ada dan jangan melakukan insert atau HTTP kedua untuk sequence yang sama. Sequence baru hanya boleh dibuat setelah penolakan pasti atau kegagalan sebelum HTTP, koreksi operator, dan validasi segar; hasil tidak pasti tidak boleh memperoleh sequence baru. Lanjutkan target lain hanya bila Agni dan Stock Master telah terverifikasi.
- [ ] **Step 4: Run GREEN.** Jalankan run test dan seluruh test Task 1–5; uji migrasi pada SQLite serta PostgreSQL lokal bila tersedia untuk tipe boolean/JSON dan lock.
- [ ] **Step 5: Commit.** Commit service, controller, route, dan test sebagai `feat: orchestrate recoverable mobile variant writes`.

### Task 7: Model form dan klien API frontend

**Files:** Create `frontend/src/pages/mobileVariantEditorState.js`, `frontend/tests/mobileVariantEditorState.test.js`; modify `frontend/src/services/index.js`.

**Interfaces:** `createVariantDraft(product, variant)` menghasilkan nilai Agni dan harga/foto default target; `createVariantRunner(api, storage)` menyediakan `start`, `resume`, `step`, `correct`, `upload` dan state run. Browser menyimpan hanya run ID/request key.

- [ ] **Step 1: Write failing tests.** Periksa default harga Agni untuk Gita/TikTok, override harga/foto yang tidak berubah saat nilai Agni diedit ulang, stok awal nol, SKU lama saat edit, satu request step pada satu waktu, GET-first recovery, dan larangan otomatis mengulang setelah hasil tak pasti.
- [ ] **Step 2: Run RED.** `cd frontend; node --test tests/mobileVariantEditorState.test.js`.
- [ ] **Step 3: Implement.** Tambah metode API untuk upload/start/show/source/step/correct. Controller state memakai satu promise in-flight dan `localStorage` berisi identitas saja. Contoh default:

```js
export function createVariantDraft(product, variant = null) {
  const price = Number(variant?.price ?? product?.price ?? product?.price_min ?? 0)
  return { operation: variant ? 'edit' : 'add', productId: product.product_id,
    variantId: variant?.variant_id ?? null, sellerSku: variant?.seller_sku ?? '',
    prices: { agni: price, gita: price, tiktok: price }, initialStock: variant ? null : 0 }
}
```

- [ ] **Step 4: Run GREEN.** Jalankan test state dan `npm run build`.
- [ ] **Step 5: Commit.** Commit state, API, dan test sebagai `feat: model mobile variant editor state`.

### Task 8: Form mobile, koreksi, dan hasil tiga toko

**Files:** Create `frontend/src/components/MobileVariantEditor.vue`, `frontend/tests/mobileVariantEditor.test.js`; modify `frontend/src/pages/MobileProductManagement.vue`.

**Interfaces:** Komponen menerima `product`, nullable `variant`, dan `onClose`; memakai state Task 7. Halaman memuat satu editor aktif dan menonaktifkan aksi produk lain selama proses aktif/tak pasti.

- [ ] **Step 1: Write failing tests.** Render tombol tambah pada detail Agni dan tombol edit per varian; isi dua tingkat pilihan, SKU, upload, harga per toko, stok awal hanya saat tambah, berat/dimensi SKU bila backend meminta; tampilkan hasil per akun dan aksi periksa status sesudah reload. Uji akses keyboard dan layar sempit.
- [ ] **Step 2: Run RED.** `cd frontend; node --test tests/mobileVariantEditor.test.js`.
- [ ] **Step 3: Implement.** Buat panel form dan progres yang memakai `required_fields` backend; jangan menampilkan input kategori/deskripsi/galeri induk. Tombol simpan meminta satu start lalu step serial. Tampilkan `blocked`, `skipped`, `verified`, `under_review`, `submitted_unverified` sesuai label Indonesia. Contoh pemanggilan:

```vue
<MobileVariantEditor v-if="editorOpen" :product="selectedProductData" :variant="editingVariant" @close="closeEditor" />
```

- [ ] **Step 4: Run GREEN.** Jalankan test komponen, seluruh `npm test`, dan `npm run build`; periksa form di rute mobile melalui browser lokal.
- [ ] **Step 5: Commit.** Commit komponen, halaman, dan test sebagai `feat: add mobile three-store variant form`.

### Task 9: Regresi lintas alur dan publikasi lokal

**Files:** Modify interlock pada `OmnichannelController::shopeeAddVariant`, `StockHubTiktokVariantController`/service, dan `StockHubTiktokVariantRepairController`/service; update test terkait; publish build `frontend/dist` ke `backend/public` mengikuti prosedur repo. Tidak membuat migrasi baru jika Task 1–3 sudah lengkap.

**Interfaces:** Run baru dan alur lama yang menyentuh produk yang sama memakai guard/lease bersama atau menolak konflik dengan pesan tetap; GET status tetap read-only.

- [ ] **Step 1: Write failing regression tests.** Saat run mobile aktif/tak pasti, endpoint tambah varian Shopee/TikTok lama tidak boleh menulis produk yang sama. Saat tidak ada run, perilaku lama tetap berjalan. Pastikan mobile comparison dan penyesuaian Stock Master masih berfungsi.
- [ ] **Step 2: Run RED.** Jalankan test konflik spesifik pada backend.
- [ ] **Step 3: Implement.** Tambahkan pemeriksaan guard server-side pada batas mutasi lama yang relevan, bukan hanya tombol UI. Jangan mengunci GET katalog/status. Pastikan semua hasil per akun aman dikirim ke UI. Contoh query pada batas mutasi lama:

```php
$busy = DB::table('mobile_variant_guards')->where('source_product_id', $sourceProductId)->whereNotNull('run_id')->exists();
abort_if($busy, 409, 'Proses varian mobile masih aktif; periksa statusnya terlebih dahulu.');
```
- [ ] **Step 4: Run full verification.** `cd backend; php vendor/bin/phpunit`; `cd frontend; npm test; npm run build`; `git diff --check`. Terapkan migrasi lokal dan salin aset build sesuai alur deploy lokal yang sudah ada, lalu periksa HTTP 200 `/mobile/kelola-produk` dan aset yang dirujuk. Tidak menjalankan POST mutasi marketplace nyata selama verifikasi.
- [ ] **Step 5: Commit.** Commit interlock, test, dan aset publik yang memang dilacak sebagai `feat: finish mobile variant workflow integration`.

## Plan Self-Review Checklist

- Cakupan spesifikasi: form dan field SKU (Tasks 3, 7–8); identitas dan stok (Task 2); Shopee (Task 4); TikTok (Task 5); attempt/recovery (Tasks 1, 6); interlock dan verifikasi (Task 9).
- Semua mutasi marketplace terjadi melalui adapter setelah attempt marker; GET hanya membaca run tersimpan.
- Akun Shopee Agni/Gita dan TikTok Agni ditetapkan server; tidak menerima account key arbitrer dari browser.
