# Tambah dan Edit Varian Tiga Marketplace dari Halaman Mobile

Status: rancangan disetujui operator pada 2026-11-30. Dokumen ini menunggu tinjauan operator sebelum rencana implementasi dibuat.

Pembaruan akses 2026-12-07: operator meminta semua fitur pada `/mobile/kelola-produk` berjalan tanpa login admin. Form tambah/edit varian, pemulihan proses, unggah gambar, penyesuaian Stock Master, dan perubahan harga dari halaman ini terbuka bagi pengguna lokal. Validasi input, guard produk, attempt marker, dan verifikasi marketplace tetap berlaku.

## Tujuan dan cakupan

Di `/mobile/kelola-produk`, operator dapat menambah satu varian pada produk Shopee AgniShopBJM atau mengedit satu varian Agni yang sudah ada. Satu penyimpanan memproses Shopee AgniShopBJM, Shopee GitaCollectionBJM, dan TikTok AgniShopBJM dengan hasil terpisah per toko. Produk Agni tetap menjadi daftar dan acuan identitas. SKU serta nilai pilihan varian harus sama di ketiga toko. Harga boleh berbeda: harga Agni menjadi nilai awal harga Gita dan TikTok, lalu keduanya dapat diedit.

Tahap ini hanya mengubah data tingkat varian/SKU. Nama, deskripsi, kategori, merek, galeri utama, pengiriman, dan metadata produk induk tidak diedit. Berat dan dimensi ditampilkan sebagai field varian hanya jika kontrak produk/marketplace memerlukannya pada tingkat SKU. Sistem tidak mengklaim bisa memenuhi field wajib produk induk melalui form varian.

Toko tujuan yang belum memiliki produk induk dilewati dengan alasan yang jelas. Jika produk tujuan ada tetapi varian terkait belum ada, operasi edit maupun tambah akan menambahkan varian tersebut. Jika struktur pilihan atau field wajib toko tujuan tidak dapat dipenuhi tanpa mengubah produk induk, toko itu berstatus perlu tindakan; toko lain tetap diproses.

## Pendekatan yang dipilih

Gunakan satu form dan satu proses tersimpan yang mengirim perubahan per toko serta memeriksa hasilnya. Alternatif pengiriman langsung dari browser lebih sulit dipulihkan setelah respons hilang; form terpisah per toko membuat pengisian berulang dan identitas SKU lebih mudah menyimpang. Alur tersimpan mengikuti pola run, guard, attempt marker, dan pembacaan ulang yang sudah dipakai pada fitur stock hub.

## Form dan persiapan

- Tombol **Tambah Varian** berada pada detail produk Agni; **Edit Varian** berada pada baris varian Agni. Satu form mengerjakan satu varian per proses.
- Form menampilkan nilai pilihan sesuai satu atau dua tingkat variasi produk yang sudah ada, SKU, SKU lama saat edit, unggah foto varian, harga jual per toko, serta berat/dimensi SKU jika diwajibkan. Foto Agni menjadi isian awal toko lain dan bisa diganti per toko. Form menunjukkan aturan format, ukuran, dan jumlah gambar menurut toko sebelum menerima berkas.
- Tambah varian meminta stok awal sekali. Setelah pemeriksaan awal lolos dan operator menyimpan, stok awal dicatat tepat sekali sebagai saldo Stock Master sebelum mutasi marketplace. Nol adalah stok yang sah. Bila marketplace menolak varian, baris Stock Master tetap mewakili barang fisik dan ditampilkan sebagai belum terhubung ke toko. Edit varian lama memakai saldo Stock Master yang ada; perubahan jumlah stok tetap melalui penyesuaian Stock Master beserta riwayatnya, bukan penggantian langsung pada form editor.
- Form dibuka dari katalog lokal tersimpan agar halaman mobile tidak membuat panggilan marketplace setiap kali dibuka. Persiapan penyimpanan membaca data segar Agni, Gita, TikTok, identitas akun, kontrak variasi, serta syarat field yang tersedia. Field koreksi khusus toko ditampilkan jika kontrak segar memerlukannya. Sistem tidak mengarang kategori, atribut, gudang, paket, atau pilihan variasi.
- Data gambar yang diunggah divalidasi sebelum disimpan sementara. Setiap adapter mengunggah aset ke akun marketplace yang benar sebelum mutasi varian. Berkas lokal sementara memiliki masa simpan terbatas dan tidak diekspos melalui hasil proses.

## Identitas dan validasi

- Tambah varian memerlukan produk Agni yang unik, kombinasi pilihan baru, SKU baru yang tidak dimiliki varian lain, dan identitas Stock Master yang belum bertentangan. Operasi edit memerlukan baris Agni dan Stock Master yang unik dan tersambung.
- Untuk edit, termasuk penggantian SKU, sistem mengenali varian lama memakai ID model/SKU remote yang telah dibuktikan oleh relasi akun dan pembacaan segar. SKU lama sendiri tidak cukup untuk menebak identitas. SKU baru diperiksa terhadap semua varian relevan, termasuk produk lain dalam akun tujuan, sebelum mutasi. Relasi Stock Master dan marketplace diperbarui hanya setelah hasil yang tepat terverifikasi; riwayat stok tetap pada baris Stock Master yang sama.
- Setiap toko memvalidasi produk induk, skema pilihan, aturan gambar, harga, berat/dimensi SKU, dan field wajib aktual menurut API toko. Struktur yang tidak didukung, relasi ambigu, SKU bentrok, atau data marketplace yang belum lengkap memblokir toko tersebut sebelum mutasi. Produk tanpa struktur variasi yang dapat ditambah tidak dikonversi otomatis menjadi produk bervarian pada tahap ini.
- Stok yang dikirim berasal dari Stock Master. Edit varian tidak memakai stok katalog tersimpan sebagai saldo baru. Sebelum tiap mutasi, sistem membandingkan identitas dan perubahan relevan dengan snapshot persiapan agar perubahan di luar proses tidak tertimpa.

## Urutan dan hasil per toko

1. Simpan draft input dan identitas permintaan; validasi lokal serta persiapan toko dilakukan lewat langkah terukur. Browser menyimpan hanya ID proses dan mengambil kembali status lewat GET setelah muat ulang.
2. Untuk varian baru, sistem mencatat saldo awal Stock Master secara idempoten sebelum mengirim perubahan ke Shopee Agni. Baris baru belum diberi mapping marketplace sampai hasil Agni terbukti. Shopee Agni diproses lebih dulu memakai saldo tersebut. Jika penambahan atau edit Agni ditolak secara pasti, toko tujuan belum diproses dan saldo Stock Master baru tetap tersedia. Jika responsnya belum pasti, proses berhenti pada pemeriksaan status tanpa mengirim ulang permintaan. Setelah hasil Agni terverifikasi, sistem menautkan baris Stock Master baru atau memperbarui identitas SKU pada baris lama tanpa mengubah saldo maupun ledger.
3. Gita lalu TikTok diproses secara terpisah. Jika produk induk belum ada, hasilnya **dilewati: produk belum ada**. Jika varian belum ada pada produk yang benar, tambahkan; jika ada dan identitasnya terbukti, edit. Tiap toko memakai harga dan foto yang dipilih pada form serta saldo Stock Master yang sama.
4. Setiap permintaan perubahan mendapat attempt marker permanen sebelum HTTP. Penerimaan API belum berarti berhasil: baca ulang produk/varian dan cocokkan ID, SKU, pilihan, harga, gambar, serta field SKU yang diminta. TikTok dapat berstatus **menunggu peninjauan** dan tidak ditampilkan sebagai sudah aktif. Hasil yang belum dapat dipastikan tidak dicoba ulang otomatis.
5. UI menampilkan progres dan hasil per toko: berhasil terverifikasi, menunggu peninjauan, gagal/ditolak, dilewati, perlu tindakan, atau hasil belum pasti. Koreksi atau kelanjutan hanya membuka langkah yang terbukti aman; keberhasilan toko lain tidak dibatalkan dan tidak dikirim ulang.

Proses yang aktif atau belum pasti memegang guard untuk produk/varian terkait dan mengikuti koordinasi mutasi katalog yang sudah ada. Aksi lama yang dapat menyentuh produk yang sama harus menghormati guard ini atau dinonaktifkan pada UI. Hasil dan pesan yang dikirim ke browser dibatasi agar tidak berisi token, respons mentah, atau URL gambar bertanda tangan.

## Komponen implementasi

- API dan layanan proses baru menyimpan draft, langkah, guard, attempt marker, hasil, serta pemulihan GET. Layanan ini mengatur urutan; ia tidak membangun payload API marketplace sendiri.
- Adapter Shopee per akun menangani pembacaan, validasi, unggah gambar, `update_model`/`add_model` atau endpoint edit model yang sesuai, dan verifikasi. Alur Shopee lama boleh dipakai sebagai rujukan payload tetapi tidak dipanggil langsung bila tidak memenuhi syarat pemulihan.
- Adapter TikTok menggunakan aturan payload, identitas, aset, dan pembacaan live/review yang telah ada, dengan perluasan khusus untuk input varian dan edit field yang disetujui. Perubahan SKU lama tidak boleh bergantung pada pencocokan teks semata.
- Lapisan Stock Master menyiapkan identitas sebelum mutasi, mencatat saldo awal varian baru tepat sekali sebelum Agni dikirim, menautkan mapping hanya setelah verifikasi, dan mempertahankan ledger saat SKU lama diganti.
- Komponen form dan panel hasil pada halaman mobile menangani input, koreksi per toko, langkah serial, serta pemulihan dari ID proses. Daftar dan perbandingan katalog tersimpan yang sudah ada tetap menjadi tampilan utama.

## Verifikasi dan batas operasi

Pengujian backend memakai batas HTTP marketplace tiruan untuk tambah/edit Agni, Gita, dan TikTok; SKU berganti; SKU/kombinasi bentrok; identitas ambigu; produk tujuan tidak ada; varian tujuan hilang; field wajib dan gambar berbeda; stok awal nol; pencatatan Stock Master tepat sekali; saldo/ledger edit yang tetap; perubahan data segar; respons ditolak atau hilang; hasil parsial; serta peninjauan TikTok. Pengujian frontend mencakup isian awal harga/foto, field koreksi, hasil per toko, penguncian aksi bertabrakan, dan pemulihan setelah muat ulang. Jalankan suite relevan dan build, lalu periksa halaman lokal yang disajikan.

Pengujian otomatis tidak mengunggah aset atau mengubah produk marketplace sungguhan. Mutasi nyata hanya terjadi saat operator memakai tombol simpan setelah fitur selesai. Penyelesaian implementasi dilaporkan berdasarkan pemeriksaan kode, pengujian, dan halaman lokal; keberhasilan mutasi nyata tiap toko baru dapat diklaim sesudah operator menjalankan proses dan hasilnya terbaca ulang.
