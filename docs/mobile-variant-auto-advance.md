# Kelanjutan otomatis varian mobile

Perintah `php artisan mobile-variants:advance` memproses run tambah dan edit varian yang masih memiliki guard aktif. Perintah ini menyegarkan token tiga akun sebelum langkah marketplace, memakai lock dan catatan percobaan yang sama dengan tombol di editor, dan berhenti pada koreksi wajib, penolakan, atau hasil yang masih perlu dibaca ulang. Putaran berikutnya memeriksa ulang hasil tersebut. Editor membaca status terbaru setiap lima detik selama terbuka.

Jadwal Laravel menjalankan perintah ini setiap menit. Di STB, cron `schedule:run` yang sudah terpasang menjalankan jadwal tersebut. Di Laragon Windows, daftarkan tugas **AgniShop Mobile Variant Advance** yang menjalankan PHP dengan argumen `"C:\laragon\www\agnishopbjm-laravel\backend\artisan" mobile-variants:advance`, direktori kerja `C:\laragon\www\agnishopbjm-laravel\backend`, pengulangan satu menit, dan aturan agar instance baru tidak dimulai saat instance lama masih berjalan. Tugas yang memakai logon interaktif berjalan selama pengguna Windows masih login, meskipun halaman browser ditutup.

Periksa dengan `php artisan schedule:list`, `Get-ScheduledTaskInfo -TaskName 'AgniShop Mobile Variant Advance'`, dan status run pada editor. Jika token atau koreksi belum siap, perintah menunggu tanpa mengirim ulang percobaan marketplace yang telah tercatat.
