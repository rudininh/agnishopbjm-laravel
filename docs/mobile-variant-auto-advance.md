# Antrean tambah, edit, dan hapus varian mobile

Di **Kelola Produk**, simpan varian dan tunggu konfirmasi masuk antrean. Setelah itu HP boleh ditutup atau langsung dipakai untuk input berikutnya, termasuk pada produk yang sama. Foto tetap harus selesai diunggah. Saat menambah berturut-turut, formulir memakai kembali pilihan dan saran harga serta berat dari produk yang sedang dibuka selama maksimal satu menit. Server memeriksa ulang katalog sebelum mengirim perubahan.

**Antrean Proses** menampilkan pekerjaan aktif dan 30 entri terbaru. Pilih **Lihat detail** untuk memeriksa hasil per toko dan mengisi koreksi yang diminta. Pekerjaan berikutnya untuk produk yang sama menunggu giliran selama proses sebelumnya masih memegang kunci, termasuk saat menunggu koreksi atau peninjauan. Jika satu toko dilewati atau gagal setelah toko lain berhasil, hasilnya **Selesai sebagian**. Untuk hasil yang belum pasti, sistem memeriksa kembali percobaan yang tercatat tanpa mengulang pengiriman. Kasus yang tidak dapat diverifikasi otomatis tetap perlu diperiksa operator.

Pemeriksaan katalog Gita dan TikTok dapat berlangsung beberapa menit karena server juga mencari SKU ganda. Jika koneksi terputus saat membaca detail produk, server mencoba lagi hingga tiga kali termasuk permintaan awal. Saat menyiapkan varian, worker dapat mengulang pemeriksaan katalog yang terputus hingga dua kali per toko pada siklus berikutnya. Foto yang sudah terkonfirmasi tetap dipakai. Jika muncul permintaan koreksi, buka **Lihat detail** tanpa memasukkan ulang varian.

Untuk menghapus, pilih **Hapus Varian** lalu periksa nama, SKU, dan stok dari data lokal. **Konfirmasi Hapus Varian** memasukkan permintaan ke Antrean Proses. HP boleh ditutup setelah antrean menerima permintaan. Worker mencocokkan data dengan katalog, lalu memproses Shopee Gita, TikTok, dan Shopee Agni secara berurutan. Jika hasil pengiriman belum pasti, worker membaca ulang hasilnya tanpa mengirim ulang penghapusan. Saldo dan riwayat Stock Master tetap tersimpan.

Selama penghapusan aktif, perubahan lain pada produk yang sama dikunci. Draf tambah manual yang belum dikirim dapat dijeda dan dikembalikan setelah penghapusan berakhir. Buka **Lihat detail** untuk membatalkan sebelum ada percobaan pengiriman. Jika worker sedang memeriksa katalog, tunggu sampai pemeriksaan selesai. Pratinjau yang belum dikonfirmasi tidak diproses otomatis.

## PC Laragon

Di PC server, buka `http://agnishopbjm-laravel.test/mobile/kelola-produk`. Tombol **Nonaktifkan worker** di **Antrean Proses** menghentikan jadwal berikutnya tanpa mematikan siklus yang sudah berjalan. Tombol **Aktifkan worker** mengembalikan jadwal satu menit. Tekan **Perbarui** untuk membaca ulang status Windows. Kontrol jadwal hanya tersedia lewat koneksi lokal PC server. HP tetap dapat memasukkan dan memantau antrean.

Saat menjalankan `mobile-variants:process-queue` di Windows, berkas `backend/artisan` menetapkan dimensi terminal agar Symfony tidak membuka CMD untuk menjalankan `stty` dan `mode CON`.

PC perlu menyala, terhubung internet dan masuk ke akun Windows yang memasang tugas. Worker harus memakai database dan penyimpanan foto privat yang sama dengan server web. Saat PC mati, pekerjaan tersimpan menunggu sampai tugas aktif lagi.

1. Terapkan migrasi di folder backend dengan `php artisan migrate --path=database/migrations/2026_12_24_000001_create_mobile_variant_queue.php` lalu `php artisan migrate --path=database/migrations/2026_12_25_000001_queue_mobile_variant_deletions.php`.
2. Dari akar proyek, jalankan `.\tools\install-mobile-variant-queue.ps1` dengan PHP Laragon di PATH. Tugas **AgniShop Mobile Variant Queue** menjalankan `php artisan mobile-variants:process-queue` tiap menit dan mencegah dua eksekusi bersamaan. Perintah ini mengirim perubahan ke toko jika ada pekerjaan.
3. Periksa `Get-ScheduledTaskInfo -TaskName 'AgniShop Mobile Variant Queue'`. Hasil 0 berarti eksekusi selesai tanpa galat worker. Periksa juga status per toko di halaman mobile.

Biarkan tugas lama **AgniShop Mobile Variant Advance** nonaktif. Draf manual yang dibuat sebelum antrean tetap memakai tombol **Jalankan proses sekarang**. Perintah lama `mobile-variants:advance` mengabaikan antrean baru. Penghapusan lama yang sudah dikonfirmasi secara manual tetap memakai alur semula. Penyesuaian Stock Master tetap menggunakan alur terpisah.
