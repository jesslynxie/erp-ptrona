RONAKOPI - FILE TAMBAHAN UNTUK RENDER DOCKER

Tambahkan file-file ini di ROOT repository GitHub yang berisi folder:
RonaKopi_CRM_API_Patch/

Struktur yang diharapkan:

erp-ptrona/
├── Dockerfile
├── php.ini
└── RonaKopi_CRM_API_Patch/
    ├── api_accounting.php
    └── rona_kopi_patch/
        ├── index.html
        ├── api.php
        ├── db.php
        └── ...

PENTING:
1. Ganti db.php lama dengan db.php dari paket ini.
2. Render Environment/Runtime harus Docker.
3. Jangan isi Start Command dengan npm atau php -S.
4. Render akan menjalankan Apache dari Dockerfile.
5. Database MySQL/MariaDB tetap harus tersedia sebagai database online.
6. Di Render, isi Environment Variables:
   DB_HOST = host MySQL
   DB_PORT = 3306
   DB_NAME = db_erp_rona
   DB_USER = username MySQL
   DB_PASS = password MySQL
7. Untuk fitur KYC, tambahkan juga:
   ERP_KYC_KEY
   ERP_KYC_PEPPER
   sesuai secret yang digunakan aplikasi.
