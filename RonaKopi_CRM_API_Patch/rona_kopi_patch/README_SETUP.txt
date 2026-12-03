# Rona Kopi ERP — CRM & API Integration Patch

## Included
- `index.html`: updated frontend based on the uploaded `index(3).html`, with a separate CRM app tile and CRM Pipeline view.
- `api.php`: updated backend based on the previously supplied `api.php`, with CRM list/create/convert endpoints.
- `RonaKopi_CRM_Contacts_Migration.sql`: creates CRM tables and seeds the six customers, four vendors, and `LEAD-0001` from the assignment PDF.
- `README_SETUP.txt`: setup and verification instructions.

## Important: this is not a complete database installation
The full core database schema / seed dump was not included in the available files. The existing API expects the core tables (`users`, `contacts`, `products`, `inventory_stock`, `sales_orders`, `purchase_orders`, `invoices`, `audit_trail`, and others) to exist already. The migration in this package adds only CRM tables and the fixed contacts/lead seed. It does not recreate the missing core ERP schema.

## Setup
1. Put `index.html`, `api.php`, and your existing `db.php` in the same folder under the PHP web root (for XAMPP: `htdocs/rona-kopi/`).
2. Configure `db.php` with the actual MySQL/MariaDB host, database, username, and password.
3. Import the original/core ERP database schema and seed data first. The database must be named `db_erp_rona` unless you change `db.php`.
4. Run `RonaKopi_CRM_Contacts_Migration.sql` in phpMyAdmin against that database.
5. Run the existing `setup_auth.php` once if the six login credentials have not been initialized. Ensure the users table has the six role records first.
6. Start Apache and MySQL, then open `http://localhost/rona-kopi/index.html`. Do not open the HTML using Finder / `file://`.
7. Sign in. Use the Apps menu; CRM appears as a separate app for Master and Sales. CRM actions are authorized through the Sales permission on the server.

## CRM behavior added
- List CRM leads with linked customer, expected revenue, assigned user, and linked Opportunity.
- Create a Lead.
- Convert a Lead to an Opportunity.
- The database enforces one Opportunity per Lead (`UNIQUE(lead_id)`), so a second conversion is rejected.
- Seed `LEAD-0001` is linked to `C001`, expected revenue Rp444,000, assigned to Dina Putri when that Sales user exists.

## Why `Failed to fetch` can still happen
This patch gives the frontend a clearer explanation, but it cannot make a browser reach a PHP endpoint that is not running. Check:
- Apache/PHP is running.
- `api.php` and `index.html` are served from the same origin/folder.
- `db.php` credentials point to the imported database.
- PHP has PDO MySQL enabled.
- The browser URL starts with `http://` or `https://`, not `file://`.

If the API responds with a JSON error (for example HTTP 401/403/500), that is different from a network-level `Failed to fetch`; read the API message and fix the relevant session, permission, schema, or database issue.

## Checks performed here
- JavaScript syntax check: PASS (`node --check`).
- PHP syntax check: PASS (`php -l`).
- Live database integration test: NOT RUN (no core database dump or running MySQL service was provided).
- End-to-end tests T-01–T-36: NOT RUN. Do not mark them PASS until executed against the imported database and recorded with evidence.

## Update: Standar Nama Lead, anti-duplikat, Contact wajib (migration 012)
Urutan: jalankan `database/012_crm_lead_standards.sql` di phpMyAdmin (database db_erp_rona) SETELAH
`RonaKopi_CRM_Contacts_Migration.sql`, lalu ganti `api.php` dan `index.html`. BACKUP database dulu.

Aturan yang berlaku:
- Nama Lead diketik bebas, dirapikan otomatis: spasi ganda dihapus, Title Case. PT/CV/UD/PD/TB/KUD/
  KPRI/UMKM/BUMN/BUMD/CO/LTD/INC/RM/RS/HQ tetap kapital, "Tbk" khusus, kata sambung (dan, di, ke, dari,
  untuk, yang, and, of, the) kecil kecuali kata pertama. Daftar ini ada di 3 tempat yang HARUS sama:
  api.php (CRM_NAME_*), index.html (CRM_NAME_*), dan fn_crm_title_case() di migration 012.
- Contact WAJIB dipilih dari Contacts (aktif, tipe Customer/Both) untuk Lead baru. Dijaga di api.php
  (HTTP 422) dan oleh trigger trg_crm_leads_bi_contact_required. Lead lama dengan contact NULL dibiarkan.
- Nama sama persis (setelah dirapikan, tidak peka huruf besar/kecil) -> DIBLOKIR (HTTP 409, code
  DUPLICATE_LEAD), dijaga juga oleh UNIQUE INDEX uq_crm_leads_name.
- Nama mirip (sama setelah buang PT/CV/tanda baca/urutan kata, atau selisih ejaan kecil) -> peringatan +
  konfirmasi (HTTP 409, code SIMILAR_LEAD); kirim ulang dengan confirm_similar=true untuk tetap menyimpan.
- Data lama: nama dirapikan dan dicatat di audit_trail (lama -> baru). Bila setelah dirapikan ada nama
  kembar, Lead tertua dipertahankan dan sisanya diberi akhiran " (Duplikat LEAD-xxxx)"; daftarnya
  ditampilkan di hasil migration agar bisa Anda ganti manual.
- Catatan: database/009_crm_pipeline.sql memakai skema lain (customer_id/description) yang TIDAK dipakai
  api.php saat ini; skema aktif adalah crm_leads(lead_id, lead_name, contact_id, ...) dari
  RonaKopi_CRM_Contacts_Migration.sql.

Status pengujian (jujur):
- Logika rapikan nama: diuji 18 kasus tetap + 4.000 input acak; versi JS dan simulasi fungsi SQL identik.
- Form Lead (index.html): diuji di browser dengan API dimock (contact wajib, pratinjau, konfirmasi mirip, blokir duplikat).
- api.php dan migration 012: TIDAK dijalankan (tidak ada PHP/MySQL di lingkungan penyusunan). Hanya cek
  keseimbangan tanda kurung. Jalankan `php -l api.php`, lalu uji di database salinan sebelum produksi.


## Setup Verifikasi KTP Kontak (Migration 014)

1. Buat backup database penuh sebelum migrasi.
2. Pastikan seluruh migration `001` sampai `013` telah dijalankan pada database yang benar.
3. Atur dua secret environment terpisah pada konfigurasi PHP/web server (jangan commit ke repository):
   - `ERP_KYC_KEY`: 32 byte untuk AES-256-GCM, contoh pembangkitan: `openssl rand -base64 32`.
   - `ERP_KYC_PEPPER`: secret acak minimal 32 byte untuk HMAC-SHA256, contoh: `openssl rand -hex 32`; simpan terpisah dan jangan menggantinya setelah NIK mulai disimpan karena pencocokan duplikat akan berubah.
4. Berikan hak tulis PHP pada `private_uploads/contact_kyc`; aplikasi membuat folder, `.htaccess` (`Require all denied`), dan `index.html` kosong. Pastikan Apache mengizinkan `.htaccess` (`AllowOverride`) atau simpan folder di luar document root.
5. Atur `upload_max_filesize` sekurang-kurangnya `12M` dan `post_max_size` sekurang-kurangnya `12M`.
6. Jalankan `database/014_contact_kyc.sql` melalui phpMyAdmin, kemudian `database/014_contact_kyc_verify.sql`.
7. Uji pada database salinan: upload KTP, ACC/DEC, penolakan transaksi untuk PENDING, serta pembukaan file dan pencatatan akses.

**Catatan penting:** jangan menghapus atau mengganti `ERP_KYC_KEY` / `ERP_KYC_PEPPER` tanpa prosedur rotasi kunci dan migrasi data. File KTP dan NIK adalah data pribadi; batasi akses server, enkripsi backup, dan tetapkan kebijakan retensi sebelum produksi.


## Setup permanen KYC khusus XAMPP Windows

Lihat `XAMPP_KYC_SETUP.txt` pada folder patch untuk langkah rinci membuat secret, mengatur `SetEnv` pada `httpd.conf`, dan me-restart Apache. Jangan masukkan nilai secret ke dalam paket patch.
