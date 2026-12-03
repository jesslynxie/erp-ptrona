# Catatan Audit dan Patch Verifikasi KTP Kontak — Rona Kopi

## Basis audit
- Acuan: `Prompt Verifikasi KTP Kontak (Rona Kopi).pdf`, 16 halaman.
- Source: `RonaKopi_CRM_API_Patch.zip` yang dilampirkan.
- Fokus patch: koreksi backend/API, validasi upload, data masking, filter kontak, dokumentasi setup.

## Perubahan yang diterapkan pada paket ini

1. `api.php`
   - Menambahkan kode provinsi `93` ke daftar kode NIK yang diterima sesuai daftar PDF.
   - Menormalkan spasi ganda nama sesuai KTP.
   - Memvalidasi file berdasarkan MIME `finfo`, memeriksa struktur JPEG dengan `getimagesize`, dan memeriksa signature `%PDF-` untuk PDF.
   - Nama file simpan dibuat acak dan ekstensi ditentukan dari MIME, bukan nama unggahan.
   - Nama asli file dibersihkan dari path dan karakter kontrol sebelum disimpan sebagai metadata tampilan.
   - Memastikan `.htaccess` dan `index.html` dibuat di folder penyimpanan; gagal membuat proteksi sekarang menggagalkan proses.
   - Pengecekan NIK ganda hanya menghitung status `PENDING` dan `APPROVED`, menggunakan `FOR UPDATE`, serta tidak lagi membocorkan identitas kontak lain dalam respons `DUPLICATE_NIK`.
   - Detail reviewer tidak lagi mengirim nama file internal atau hash SHA-256 file.
   - Pengecekan keberadaan file dilakukan sebelum menulis log pembukaan file.
   - ACC tidak mewajibkan alasan; DEC mewajibkan alasan 5–500 karakter sesuai PDF.
   - Menambahkan rate limit berbasis sesi untuk endpoint detail NIK dan pembukaan file (30 permintaan/user/5 menit).
   - Menambahkan pencarian nama/ID, jenis entitas, role pengaju, lama menunggu, dan NIK termasking pada data antrean.
   - Menambahkan data NIK termasking dan metadata pengajuan/keputusan pada respons daftar/detail kontak. NIK utuh hanya didekripsi sementara di backend.
   - `get_contacts` mendukung filter `kyc_status`; pemanggilan dropdown bertipe hanya memuat `LEGACY`/`APPROVED`, kecuali `include_unverified=1` oleh Finance/Master.
   - `get_contact_kyc_history` mengembalikan nama pengaju, role, keputusan, pemutus, waktu, dan alasan tanpa NIK/file.
2. `index.html`
   - Input NIK dibatasi digit dan 16 karakter, input mode numeric, penghitung digit.
   - Validasi struktur NIK browser mencakup provinsi, tanggal, bulan, dan digit berulang.
   - Pemeriksaan awal file JPG/PDF dan ukuran 10 MB; pratinjau JPG dan nama/ukuran file.
   - Ketika paket KYC disentuh, data identitas dan file diwajibkan sebelum submit.
   - Nilai NIK, nama/alamat KTP, file, dan object URL pratinjau dibersihkan saat modal ditutup.
   - Antrean mendukung pencarian nama/ID, menampilkan NIK termasking/role pengaju/jenis entitas, memakai Blob URL untuk preview dan me-revoke saat modal ditutup, serta menonaktifkan ACC/DEC untuk maker sendiri.
   - Polling badge/antrean dijalankan tiap 60 detik saat tab terlihat dan dihentikan ketika tab tersembunyi.
   - Alasan ACC menjadi opsional; DEC tetap wajib 5–500 karakter.
3. `README_SETUP.txt`
   - Menambahkan langkah konfigurasi `ERP_KYC_KEY` dan `ERP_KYC_PEPPER`, folder privat, batas upload PHP, backup, dan urutan migration 014.
4. `database/README_DATABASE_IMPORT.md`
   - Menambahkan langkah impor migration 014 dan skrip verifikasinya.

## Pemeriksaan yang dijalankan di lingkungan ini

| Pemeriksaan | Status | Bukti |
|---|---|---|
| `php -l api.php` | DIJALANKAN-LULUS | Tidak ada syntax errors |
| `php -l api_functions.php` | DIJALANKAN-LULUS | Tidak ada syntax errors |
| `node --check` pada inline JavaScript `index.html` | DIJALANKAN-LULUS | Tidak ada syntax errors |
| 12 kasus validasi struktur NIK | DIJALANKAN-LULUS | 12/12 kasus PASS (valid laki-laki/perempuan, provinsi, panjang, huruf, nol awal, digit berulang, bulan/tanggal, spasi) |
| Migration 014 pada MySQL/MariaDB | TIDAK DIJALANKAN | Tidak tersedia client/server MySQL/MariaDB pada lingkungan ini |
| Integrasi HTTP + upload aktual | TIDAK DIJALANKAN | Tidak tersedia server PHP/database aplikasi yang berjalan |
| Uji konkurensi ACC/DEC dan pengajuan ulang | TIDAK DIJALANKAN | Memerlukan database InnoDB aktif |
| Uji visual browser/headless | TIDAK DIJALANKAN | Tidak tersedia browser headless dalam lingkungan ini |

## Temuan yang masih perlu diselesaikan sebelum dinyatakan sesuai penuh

1. **Kontradiksi status versi KTP di PDF:** prompt migration menyatakan status final `APPROVED` immutable dan tidak boleh berubah, sedangkan prompt backend meminta versi APPROVED lama diubah menjadi `SUPERSEDED` saat versi baru disetujui. Kedua aturan tidak dapat dipenuhi bersamaan tanpa mengubah definisi immutable. Paket ini mempertahankan immutable; penandaan versi APPROVED lama sebagai SUPERSEDED belum diterapkan. Perlu keputusan eksplisit.
2. **Antrean frontend belum lengkap terhadap PDF:** layar saat ini masih berupa modal sederhana. Tab status sudah tersedia sebagai filter, tetapi belum menampilkan jumlah tiap status; detail perbandingan belum menampilkan seluruh field pembanding yang diminta PDF.
3. **Detail reviewer frontend:** preview file sudah memakai Blob URL dan revoke saat modal ditutup; kontrol zoom/putar JPG dan seluruh detail pembanding (NPWP, kota, perbedaan data) masih belum lengkap.
4. **Form edit frontend belum lengkap:** banner khusus LEGACY/REJECTED, tampilan KTP termasking dan riwayat timeline pada detail kontak, label dinamis Pemilik/PIC, serta filter status KYC pada tabel Contacts belum lengkap.
5. **Pencatatan keputusan:** backend dan frontend kini membolehkan alasan ACC kosong dan mewajibkan alasan DEC 5–500 karakter.
6. **Pengujian SQL dan trigger:** migration menggabungkan ulang trigger invoice, vendor bill, dan CRM lead. Wajib diuji di salinan database setelah urutan 001–014 sebelum produksi. Jangan menjalankan migration pertama kali langsung pada database produksi.

## Catatan keputusan desain
- Data lama tetap `LEGACY` dan tidak dibuatkan arsip KTP palsu.
- Status `PENDING`/`REJECTED` tetap diblokir untuk transaksi.
- NIK tidak dikembalikan utuh oleh endpoint daftar.
- Kunci enkripsi dan pepper harus disimpan permanen/aman; kehilangan atau penggantian tanpa migrasi akan mengganggu dekripsi/pencocokan NIK.
- Validasi NIK hanya memeriksa struktur, bukan membuktikan keaslian KTP. Pencocokan visual tetap tanggung jawab Finance/Master.
