# Perbandingan Katalog Agni pada Kelola Produk Mobile

## Tujuan

Halaman `/mobile/kelola-produk` menampilkan hanya produk dari katalog Shopee AgniShopBJM sebagai daftar utama. Tiap produk memperlihatkan keberadaan produk dan varian di TikTok AgniShopBJM serta Shopee GitaCollectionBJM, lalu membandingkan stok setiap varian tujuan dengan varian Shopee AgniShopBJM yang ber-SKU sama.

## Sumber dan batas data

- Semua informasi berasal dari tabel katalog lokal; membuka halaman tidak memanggil API marketplace atau mengubah data.
- Identitas toko Shopee ditentukan dari token aktif dengan `account_key` yang tepat. Jika identitas Shopee Agni tidak dapat dipastikan, daftar gagal dengan pesan yang jelas, bukan mencampurkan produk dari toko lain.
- Daftar mencakup produk Shopee Agni yang tersimpan dan belum berstatus `DELETED`. Status aktif atau nonaktif ditampilkan sebagai label. Pencarian dan paginasi bekerja hanya pada daftar ini.
- Relasi produk dan varian memanfaatkan bukti `marketplace_listings`, pemetaan yang sudah ada, dan SKU katalog. SKU ambigu, duplikat, kosong, atau katalog tujuan yang tidak tersedia menghasilkan status `unknown` (`Perlu diperiksa`). Tidak adanya pasangan yang terbukti dalam katalog tujuan yang tersedia menghasilkan `missing` (`Belum ditemukan`).
- Perbandingan stok dilakukan per SKU varian. `same` hanya jika kedua stok numerik tersedia dan sama; `different` jika keduanya tersedia dan berbeda; selain itu `unknown` atau `missing_variant`. Nilai nol sah dan tidak boleh dianggap sebagai data kosong.
- Total stok Shopee Agni pada kartu dihitung dari varian yang dibandingkan saat data stok semua variannya tersedia. Total pada baris produk di cache tidak dipakai untuk menyimpulkan kecocokan stok varian.
- Label halaman menyatakan bahwa hasil berasal dari katalog tersimpan dan menampilkan waktu pembaruan data yang tersedia.

## Tampilan

- Panduan membuka halaman di HP diringkas dalam bagian yang dapat dibuka. Panel Stock Master tetap tersedia.
- Pada rute ini, sidebar menjadi menu drawer dan bilah Order Sync disembunyikan agar daftar dapat terlihat pada layar HP. Halaman lain mempertahankan shell masing-masing.
- Tab marketplace gabungan dihapus. Kartu daftar menampilkan nama, foto, status Shopee Agni, serta ringkasan terpisah TikTok dan Gita: produk, cakupan varian, dan stok sama/beda/belum dapat dibandingkan.
- Saat kartu dibuka, detail memakai varian Shopee Agni sebagai baris acuan. Setiap baris menunjukkan SKU, stok Shopee Agni, lalu status keberadaan dan stok TikTok serta Gita. Jumlah stok yang berbeda ditampilkan agar selisih mudah dilihat.
- Tindakan pengubahan harga memerlukan login, hanya berlaku pada varian Shopee Agni, dan tidak menulis stok walaupun stok katalog belum diketahui. Penyesuaian stok tetap melalui Stock Master.
- Pesan kosong, kesalahan, dan status `Perlu diperiksa` dibedakan. Hasil perbandingan tidak menyatakan data lokal sebagai stok real time.

## Implementasi dan verifikasi

- API mobile menyediakan ringkasan paginasi dan detail per produk dari layanan perbandingan katalog yang terpisah dari controller. Pengambilan data untuk satu halaman dibatasi pada produk terkait; pencocokan tidak dilakukan lewat permintaan per kartu.
- Pengujian backend mencakup penyaringan toko, produk dan varian yang tidak ditemukan, SKU ambigu, stok sama/beda/nol, katalog kosong, skema tanpa harga modal, dan batas penyimpanan harga. Pengujian frontend mencakup pemetaan label dan perhitungan ringkasan; build frontend memverifikasi integrasi Vue.
