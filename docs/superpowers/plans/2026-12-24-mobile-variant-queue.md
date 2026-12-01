# Antrean varian mobile

Tujuan pengguna adalah langsung melanjutkan input setelah server menyimpan varian dan foto. Laravel menyimpan pekerjaan di database yang sama dengan proses varian. Vue membaca status tanpa menjalankan langkah marketplace. PC Laragon menjalankan antrean setiap menit.

1. [x] Uji penerimaan di backend/tests/Feature/MobileVariantRunApiTest.php dengan SQLite dan HTTP palsu. POST /api/mobile/variant-queue harus mengembalikan 202, mengembalikan ID yang sama untuk pengiriman ulang dan menerima dua varian satu produk. Uji GET berdasarkan request_key, koreksi dan urutan pekerjaan.
2. [x] Buat tabel mobile_variant_queue dengan nomor urut dan run_id unik. Di MobileVariantRunService pertahankan satu pemilik produk dan serahkan kunci ke antrean berikutnya di transaksi yang sama. Lindungi foto di MobileVariantImages. Pertahankan draf manual.
3. [x] Jalankan MobileVariantAutoAdvanceService khusus antrean lewat Artisan. Uji kondisi akun tidak siap, proses terputus, hasil belum pasti, dan koreksi dengan 13 tes antrean dan worker terarah.
4. [x] Hubungkan MobileProductManagement.vue, MobileVariantEditor.vue dan mobileVariantEditorState.js ke API. Uji kunci baru, pemulihan respons hilang, input berikutnya dan pemantauan per toko dengan npm test.
5. [x] Terapkan migrasi khusus antrean, pasang tugas Windows untuk antrean saja, bangun aset dengan npm run build dan periksa halaman mobile dengan Playwright tanpa pengiriman ke toko asli.
