# Hapus Varian Tiga Marketplace dari Halaman Mobile

Status: rancangan disetujui operator pada 2026-12-13. Dokumen ini menunggu tinjauan operator sebelum rencana implementasi dibuat.

## Tujuan dan batas

Pada `/mobile/kelola-produk`, operator dapat menghapus satu varian yang dipilih dari Shopee AgniShopBJM, Shopee GitaCollectionBJM, dan TikTok AgniShopBJM melalui satu proses. Identitas awal berasal dari baris varian Shopee Agni yang tampil di halaman. Hasil setiap toko harus terlihat; sukses di satu toko tidak boleh dilaporkan sebagai sukses di semua toko.

Proses ini hanya menghapus varian/SKU. Produk induk, varian lain, saldo dan riwayat Stock Master tidak dihapus. Jika varian tersebut adalah varian terakhir pada produk yang masih ada di salah satu toko, proses diblokir sebelum pengiriman pertama. Penghapusan produk induk memerlukan fitur terpisah. Penghapusan nyata baru terjadi saat operator menekan konfirmasi pada fitur yang sudah selesai; pengujian dan penerbitan tidak menghapus varian PELANGI atau varian nyata lain.

## Pendekatan

Gunakan satu run persisten dengan guard produk sumber, identitas per toko, attempt marker sebelum setiap permintaan mutasi, dan verifikasi baca ulang. Pola ini sudah dipakai editor varian mobile. Alternatif panggilan langsung dari browser lebih singkat, tetapi tidak dapat membedakan respons hilang dari permintaan yang belum terkirim. Tiga aksi hapus terpisah menambah pekerjaan operator dan mudah meninggalkan hasil parsial tanpa jejak bersama.

## Antarmuka

- Tambahkan **Hapus Varian** di tiap baris varian Agni, berdekatan dengan **Edit Varian**. Tombol tidak tersedia selama proses tambah, edit, atau hapus pada produk itu aktif.
- Dialog pratinjau menampilkan nama varian, SKU, stok Stock Master, dan status identitas di tiga toko. Jika relasi suatu toko tidak jelas, jelaskan alasan dan blokir konfirmasi. Produk tujuan yang terbukti tidak ada atau varian yang terbukti sudah tidak ada ditandai **sudah tidak ada**.
- Konfirmasi menyebut tiga toko dan bahwa penghapusan marketplace tidak dapat dibatalkan dari dialog ini. Tidak ada syarat login admin khusus pada halaman mobile ini; validasi server dan guard tetap berlaku.
- Panel proses menampilkan langkah dan hasil per toko: menunggu, sudah tidak ada, terhapus terverifikasi, ditolak/diblokir, atau belum pasti. Simpan hanya ID run di browser dan pulihkan status dengan GET setelah halaman dimuat ulang. Tombol lanjut hanya menjalankan langkah yang belum dikirim dan terbukti aman.
- Setelah tiga toko terverifikasi tidak memiliki varian, muat ulang detail produk dan daftar katalog tersimpan agar baris varian hilang. Stock Master tetap dapat dicari sebagai catatan stok tanpa tautan marketplace aktif.

## Persiapan dan identitas

Pratinjau membaca data marketplace terbaru, bukan hanya katalog tersimpan. Server memastikan akun tepat, produk Agni dan ID model sumber, satu pemilik Stock Master, serta relasi produk dan varian Gita/TikTok yang unik melalui listing dan bukti remote. SKU atau nama saja tidak cukup untuk memilih target penghapusan. Katalog atau detail yang tidak lengkap, identitas ganda, token salah, perubahan varian, serta kontrak SKU TikTok yang tidak dapat mempertahankan varian lain memblokir mutasi.

Run menyimpan snapshot/fingerprint relevan dan ID remote setiap toko. Sebelum setiap pengiriman, baca ulang toko terkait dan cek bahwa target, varian yang tetap ada, serta field yang diperlukan payload masih sesuai. Perubahan stok atau harga varian lain yang akan ikut terkirim dalam payload TikTok membuat snapshot usang dan meminta pratinjau baru; jangan menimpa perubahan tersebut. Semua akun harus lolos persiapan dan aturan varian terakhir sebelum satu pun permintaan hapus dikirim.

## Urutan, verifikasi, dan hasil parsial

1. Setelah konfirmasi, proses Gita lalu TikTok. Untuk Gita gunakan `delete_model` dengan akun Gita yang dipastikan. Untuk TikTok gunakan edit parsial yang mempertahankan semua SKU selain target beserta field wajibnya. Keduanya memakai ID remote yang sudah dibuktikan.
2. Sebelum setiap HTTP mutasi, simpan attempt marker permanen. Respons sukses baru berarti diterima; baca ulang detail remote dan pastikan ID target hilang sementara seluruh ID varian lain tetap ada. Hasil TikTok yang masih ditinjau tidak dianggap terhapus sampai bacaan remote membuktikan target hilang.
3. Jika suatu tujuan ditolak, belum pasti, atau berubah, hentikan proses sebelum Agni. Hasil terverifikasi pada toko sebelumnya tetap tercatat. Pengulangan status hanya memakai GET; permintaan hapus dengan hasil belum pasti tidak dikirim ulang. Hasil belum pasti menahan guard sampai baca ulang membuktikan statusnya atau operator menyelesaikannya secara manual. Setelah penolakan yang pasti, kelanjutan dengan konfirmasi baru hanya boleh memproses toko yang masih terbukti memiliki target, dengan pemeriksaan identitas segar.
4. Hapus model Shopee Agni hanya setelah Gita dan TikTok terverifikasi tidak memiliki varian atau terbukti sudah tidak memilikinya sejak persiapan. Verifikasi Agni dengan baca ulang yang sama. Jika Agni gagal, hasil kedua tujuan tetap tercatat dan Agni dapat diproses melalui kelanjutan aman setelah pemeriksaan segar.

Guard proses harus berkoordinasi dengan editor varian mobile, penghapusan yatim, penyesuaian katalog lain, dan mutasi lama yang menyentuh produk sama. Jangan memulai proses lain yang dapat mengubah identitas atau daftar varian selama hasil hapus belum pasti. Kegagalan pembacaan bukan bukti bahwa target sudah hilang.

## Data lokal

Setelah masing-masing penghapusan terverifikasi, nonaktifkan relasi `marketplace_listings` akun tersebut dan rekonsiliasi cache produk/SKU milik akun tersebut. Jika proses terputus setelah verifikasi remote tetapi sebelum rekonsiliasi lokal, pemulihan mengulang baca dan rekonsiliasi lokal saja. Setelah Agni terverifikasi, pastikan baris model Agni tidak tampil di katalog aktif. Bersihkan atau abaikan referensi mapping aktif lama yang dapat membuat sinkronisasi stok mengirim ke SKU yang sudah hilang. Jangan mengubah `stock_master.stock_qty` atau ledger `stock_adjustments`; SKU dan riwayat Stock Master tetap tersedia sebagai arsip stok. Penambahan ulang SKU yang diarsipkan berada di luar cakupan fitur ini dan tidak boleh diam-diam membuat pemilik stok kedua.

Audit run menyimpan ID akun, produk, varian, waktu percobaan, status dan alasan yang aman ditampilkan. Jangan menyimpan token, header autentikasi, respons mentah marketplace, atau URL bertanda tangan di hasil publik.

## Verifikasi implementasi

Gunakan HTTP marketplace tiruan untuk menguji penghapusan tiga toko, target yang sudah tidak ada, varian terakhir, relasi ambigu, katalog tidak lengkap, perubahan snapshot, penolakan, respons hilang, pemulihan GET, duplikasi klik, dan keberhasilan parsial. Pastikan varian lain dan field TikTok yang ikut terkirim tetap sama, Agni tidak dihapus sebelum kedua tujuan terverifikasi, serta saldo dan ledger Stock Master tidak berubah. Uji UI konfirmasi, status per toko, pemulihan setelah reload, dan penyegaran daftar. Jalankan tes backend/frontend relevan, build, lalu periksa halaman lokal tanpa mutasi marketplace sungguhan.
