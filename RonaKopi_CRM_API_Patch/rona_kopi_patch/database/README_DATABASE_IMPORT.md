# Petunjuk Import Skema Database (MariaDB / phpMyAdmin)
**Proyek:** ERP PT Rona Kopi Riau  
**Engine:** MariaDB 10.4+ / MySQL 8.0+  
**Format Skrip:** 100% Native MySQL/MariaDB & phpMyAdmin Compatible

---

## Urutan Eksekusi / Import File di phpMyAdmin:

Buka phpMyAdmin di browser Anda, lalu lakukan import file secara berurutan:

1. **`001_schema_core.sql`**
   - Membuat basis data `rona_kopi_erp` (jika belum ada).
   - Membuat generator nomor urut dokumen otomatis & atomik (`document_sequences` & fungsi `next_doc_number`).
   - Membuat Master Registri SR yang dinamis (`sr_categories`, `sr_types`).
   - Membuat sistem pelacakan tiket keluhan/pelanggaran SR (`issues_tickets`, `issue_logs_audit`, `issue_attachments`).

2. **`002_schema_erp_tables.sql`**
   - Membuat seluruh tabel operasional ERP: Master Data (`users`, `chart_of_accounts`, `contacts`, `warehouses`, `products`, `bom_headers`, `bom_lines`).
   - Membuat tabel transaksi & pergerakan stok: `inventory_stock`, `stock_moves`, `sales_orders`, `purchase_orders`, `manufacturing_orders`, `invoices`, `vendor_bills`, `credit_notes`, `internal_transfers`.
   - Membuat tabel akuntansi buku besar ganda (`journal_entries`, `journal_lines`) dan log audit global (`audit_trail`).

3. **`003_functions_triggers.sql`**
   - Memasang Triggers pengawasan integritas database (SR-04 pencegahan stok fisik negatif, SR-12 pencegahan duplikasi produksi MO, SR-13 pembatasan batas retur).
   - Memasang Stored Procedures bisnis lengkap (`sp_confirm_sales_order`, `sp_deliver_sales_order`, `sp_create_invoice`, `sp_register_payment`, `sp_execute_manufacturing_order`, `sp_validate_return`, `sp_internal_transfer`, `sp_receive_purchase_order`, `sp_create_issue`, `sp_validate_custom_fields`).
   - Memasang Views analitik real-time (`v_inventory_available`, `v_trial_balance`, `v_dashboard_kpi`, `v_sales_analysis`).

4. **`004_seed_data.sql`**
   - Memasukkan master urutan dokumen (`SO`, `PO`, `INV`, `MO`, `BILL`, `MJE`, `CN`, `TRF`, `JE`, `TKT`).
   - Memasukkan metadata lengkap kode SR (SR-04, SR-09, SR-12, SR-13, SR-15, SR-16, SR-17, SR-21).
   - Memasukkan data awal pengguna (RBAC), akun akuntansi COA, mitra kontak, varian SKU kopi & bahan baku, formula resep BOM.
   - Memasukkan Jurnal Saldo Awal (seimbang Debit Rp40.196.000 = Kredit Rp40.196.000) dan sampel tiket insiden terhubung.

---

## Ringkasan Konversi Arsitektur (PostgreSQL ke MariaDB):

| Aspek / Fitur | PostgreSQL 15 | MariaDB / phpMyAdmin |
|---|---|---|
| **Penyimpanan JSON Dinamis** | `jsonb` / GIN Index | `JSON` (Native JSON dengan validasi `JSON_VALID`) |
| **Tipe Data Array** | `TEXT[]` | Kolom `JSON` (Format JSON Array, misal: `["Sales", "Inventory"]`) |
| **Identitas Auto-Increment** | `SERIAL` / `BIGSERIAL` | `INT AUTO_INCREMENT` / `BIGINT AUTO_INCREMENT` |
| **UUID Primary Key** | `uuid-ossp` (`uuid_generate_v4()`) | `VARCHAR(36)` (`UUID()`) |
| **Kolom Terhitung (Generated)** | `GENERATED ALWAYS AS (...) STORED` | `GENERATED ALWAYS AS (...) STORED` (Kompatibel MariaDB 10.2+) |
| **Audit & Log Perubahan** | Trigger Generic PL/pgSQL | Trigger Dedicated per Tabel (`BEFORE`/`AFTER INSERT/UPDATE`) |
| **Error Handling Prosedur** | `RAISE EXCEPTION` | `SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '...'` |
| **Delimiter Prosedur** | `$$ ... $$` | `DELIMITER // ... DELIMITER ;` |
| **Struktur Schema** | `erp.` / `audit.` (`search_path`) | Satu database terpadu `rona_kopi_erp` dengan Foreign Key terindeks |



## Tambahan migration Verifikasi KTP Kontak (014)

Setelah seluruh migration lama selesai (termasuk `012_crm_lead_standards.sql` dan `013_login_security.sql`) dan sebelum aplikasi digunakan, jalankan:

14. **`014_contact_kyc.sql`**
    - Menambah `contacts.kyc_status` (default `LEGACY`) dan `kyc_entity_type`.
    - Membuat arsip versi KTP, keputusan ACC/DEC, serta log pembukaan file.
    - Memasang trigger immutable SR-16 dan gerbang transaksi KYC.
    - Mencatat daftar ID kontak lama sebagai `LEGACY` tanpa membuat arsip KTP palsu.

`014_contact_kyc_verify.sql` adalah skrip pemeriksaan pascamigrasi; jalankan setelah `014_contact_kyc.sql`. Skrip verifikasi tidak menggantikan migration.

**Sebelum menjalankan:** backup database penuh. Pastikan engine InnoDB dan versi MariaDB/MySQL sesuai header migration. Migration mengganti trigger `trg_invoices_bi`, `trg_vendor_bills_bi`, dan `trg_crm_leads_bi_contact_required` dengan versi gabungan; jangan jalankan di database produksi sebelum meninjau dan menguji hasil preflight.
