# Kelanjutan varian mobile sesuai permintaan

Jadwal otomatis varian mobile dinonaktifkan. Setelah menyimpan draf atau koreksi, gunakan tombol **Jalankan proses sekarang** di editor produk untuk memproses varian tiga marketplace. Tombol ini memakai lock dan catatan percobaan yang tersimpan, lalu berhenti jika perlu koreksi, ada penolakan, atau hasil marketplace belum pasti. Editor membaca status terbaru setiap lima detik selama terbuka, tanpa mengirim langkah marketplace lewat pemeriksaan status rutin.

Perintah `php artisan mobile-variants:advance` tetap tersedia untuk pemulihan manual melalui terminal, tetapi tidak didaftarkan di Laravel Scheduler. Tugas Windows **AgniShop Mobile Variant Advance** di Laragon juga dinonaktifkan. Jangan mengaktifkan tugas tersebut jika ingin setiap langkah hanya dimulai melalui tombol editor.

Periksa dengan `php artisan schedule:list`, `Get-ScheduledTask -TaskName 'AgniShop Mobile Variant Advance'`, dan status run pada editor. Jika token atau koreksi belum siap, tombol berhenti dengan pesan tindakan tanpa mengirim ulang percobaan marketplace yang telah tercatat.
