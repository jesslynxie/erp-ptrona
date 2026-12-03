<?php
/**
 * PT Rona Kopi Riau - Centralized ERP Backend API
 * File: api.php
 * Target: MariaDB 10.4+ / MySQL 8.0+ / phpMyAdmin (db_erp_rona)
 * Purpose: Centralized RESTful API Router serving all ERP departments:
 *   - Sales & Invoicing (Sales Orders, Invoices, Delivery, Payments)
 *   - Inventory & Warehousing (Stock balance, SKU products, Locations)
 *   - Purchasing & QC (Purchase Orders, Receiving, Quality inspection)
 *   - Manufacturing (BOM recipe execution, finished goods output)
 *   - Accounting & Ledger (COA, Journal Entries, Trial Balance, KPIs)
 *   - Audit & Compliance (System audit trail, SR violation tickets)
 */

declare(strict_types=1);

// 1. CORS Headers & Response Content Type
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Content-Type: application/json; charset=UTF-8');

// Handle preflight OPTIONS request
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// 2. Load Central Database Connection
require_once __DIR__ . '/db.php';

// Accounting extension: customer payment is routed to the V2 payment procedure.
require_once __DIR__ . '/../api_accounting.php';

// 2b. Server-side session authentication. Same-origin frontend requests carry this cookie.
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'lifetime' => 0, 'path' => '/', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true, 'samesite' => 'Lax'
    ]);
    session_start();
}


// 3. Standard JSON Response Helper
function send_json(bool $success, $data = null, string $message = '', int $statusCode = 200): void {
    http_response_code($statusCode);
    echo json_encode([
        'success'   => $success,
        'message'   => $message,
        'data'      => $data,
        'timestamp' => date('Y-m-d H:i:s')
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// 4. Request Data Extractor (Supports GET, POST Form, & Raw JSON Body)
function get_request_data(): array {
    $data = array_merge($_GET, $_POST);
    $rawInput = file_get_contents('php://input');
    if (!empty($rawInput)) {
        $jsonData = json_decode($rawInput, true);
        if (is_array($jsonData)) {
            $data = array_merge($data, $jsonData);
        }
    }
    return $data;
}

// 4b. Journal Posting Helper (SR-17 & SR-21)
//     Flow wajib sesuai trigger DB: INSERT entry (is_posted = 0) -> INSERT lines -> UPDATE is_posted = 1.
//     $lines = [[account_code, debit, credit, label], ...]; baris bernilai 0 dilewati (chk_jl_debit_xor_credit).
function post_journal_entry(PDO $pdo, string $source, string $sourceDoc, string $description, string $idemKey, ?string $actorId, array $lines): string {
    $lines = array_values(array_filter($lines, function ($l) {
        return round((float)$l[1], 2) > 0 || round((float)$l[2], 2) > 0;
    }));

    $totalDebit = 0.0;
    $totalCredit = 0.0;
    foreach ($lines as $l) {
        $totalDebit  += round((float)$l[1], 2);
        $totalCredit += round((float)$l[2], 2);
    }
    if (count($lines) < 2 || abs($totalDebit - $totalCredit) > 0.001) {
        throw new Exception("SR-17 VIOLATION: Jurnal {$sourceDoc} tidak seimbang (Debit {$totalDebit} <> Kredit {$totalCredit}).");
    }

    $jeNum = $pdo->query("SELECT next_doc_number('JE') AS n")->fetch()['n'];

    $pdo->prepare("
        INSERT INTO journal_entries
            (entry_number, source, source_document, description, idempotency_key, is_posted, actor_id)
        VALUES (?, ?, ?, ?, ?, 0, ?)
    ")->execute([$jeNum, $source, $sourceDoc, $description, $idemKey, $actorId]);
    $jeId = (int)$pdo->lastInsertId();

    $jl = $pdo->prepare("INSERT INTO journal_lines (entry_id, account_code, debit, credit, label) VALUES (?, ?, ?, ?, ?)");
    foreach ($lines as $l) {
        $jl->execute([$jeId, $l[0], round((float)$l[1], 2), round((float)$l[2], 2), $l[3]]);
    }

    $pdo->prepare("UPDATE journal_entries SET is_posted = 1 WHERE id = ?")->execute([$jeId]);
    return $jeNum;
}

// 4c. MASTER DATA HELPERS (Contacts / Products / Warehouses)
//     - Validasi input terpusat (pesan per-field dikirim ke modal frontend)
//     - Otorisasi sisi server berbasis users.allowed_modules (peran Master = akses penuh)
//     - Audit trail (SR-16) ditulis DI DALAM transaksi yang sama dengan perubahan datanya
//     - Aturan integritas: master data yang sudah dipakai transaksi tidak boleh diubah
//       tipe/satuannya atau diarsipkan secara sembarangan.
class ApiException extends Exception
{
    /** @var int */
    public $status;
    /** @var array */
    public $errors;

    public function __construct(string $message, int $status = 422, array $errors = [])
    {
        parent::__construct($message);
        $this->status = $status;
        $this->errors = $errors;
    }
}

// ============================================================================
// CRM LEAD NAMING STANDARD (Title Case + anti-duplikat)
// Aturan HARUS sama dengan fn_crm_title_case() di database/012_crm_lead_standards.sql
// dan crmNormalizeLeadName() di index.html (pratinjau saja; server = sumber kebenaran).
// ============================================================================
const CRM_NAME_ACRONYMS    = ['PT','CV','UD','PD','TB','KUD','KPRI','UMKM','BUMN','BUMD','CO','LTD','INC','RM','RS','HQ'];
const CRM_NAME_SMALL_WORDS = ['dan','di','ke','dari','untuk','yang','and','of','the'];
const CRM_NAME_LEGAL_WORDS = ['pt','cv','ud','pd','tb','kud','kpri','co','ltd','inc','tbk'];

/** Rapikan nama Lead: hapus spasi ganda/karakter kontrol, samakan tanda kutip & strip, lalu Title Case. */
function crm_normalize_lead_name(string $raw): string
{
    if (class_exists('Normalizer')) {
        $n = Normalizer::normalize($raw, Normalizer::FORM_C);
        if ($n !== false) { $raw = $n; }
    }
    $s = str_replace(["\u{2019}", "\u{2018}", "\u{2013}", "\u{2014}"], ["'", "'", '-', '-'], $raw);
    $s = preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $s) ?? $s;
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    if ($s === '') { return ''; }

    $first = true;
    $s = preg_replace_callback(
        '/[\p{L}\p{N}]+(?:\x27[\p{L}\p{N}]+)*/u',
        function (array $m) use (&$first): string {
            $w       = $m[0];
            $lower   = mb_strtolower($w, 'UTF-8');
            $upper   = mb_strtoupper($w, 'UTF-8');
            $isFirst = $first;
            $first   = false;

            if (in_array($upper, CRM_NAME_ACRONYMS, true)) { return $upper; }
            if ($lower === 'tbk') { return 'Tbk'; }
            if (!$isFirst && in_array($lower, CRM_NAME_SMALL_WORDS, true)) { return $lower; }

            $out = mb_strtoupper(mb_substr($lower, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($lower, 1, null, 'UTF-8');
            // Awalan 1 huruf + apostrof (D'Kopi, L'Amour): huruf setelah apostrof ikut kapital.
            if (preg_match('/^([\p{L}\p{N}])\x27([\p{L}\p{N}])/u', $out, $mm)) {
                $out = $mm[1] . "'" . mb_strtoupper($mm[2], 'UTF-8') . mb_substr($out, 3, null, 'UTF-8');
            }
            return $out;
        },
        $s
    ) ?? $s;
    return $s;
}

/** Kunci pembanding untuk deteksi nama mirip: huruf kecil, tanpa tanda baca & bentuk badan usaha (PT/CV/...), kata diurutkan. */
function crm_lead_name_key(string $name): string
{
    $s = mb_strtolower($name, 'UTF-8');
    $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? $s;
    $all = array_values(array_filter(explode(' ', trim($s)), static function ($t) { return $t !== ''; }));
    $tokens = array_values(array_filter($all, static function ($t) { return !in_array($t, CRM_NAME_LEGAL_WORDS, true); }));
    if (!$tokens) { $tokens = $all; }
    sort($tokens, SORT_STRING);
    return implode(' ', $tokens);
}

/** Cari Lead yang namanya mirip (kunci sama, urutan kata beda, atau selisih ejaan kecil). Maks. $limit hasil. */
function crm_find_similar_leads(PDO $pdo, string $name, int $limit = 5): array
{
    $key = crm_lead_name_key($name);
    if ($key === '') { return []; }
    $rows = $pdo->query(
        "SELECT l.lead_id, l.lead_name, l.stage, c.name AS contact_name
           FROM crm_leads l
           LEFT JOIN contacts c ON c.id = l.contact_id"
    )->fetchAll();

    $hits = [];
    foreach ($rows as $r) {
        $k2 = crm_lead_name_key((string)$r['lead_name']);
        if ($k2 === '') { continue; }
        $dist = null;
        if ($k2 === $key) {
            $dist = 0;
        } else {
            $maxLen = max(strlen($key), strlen($k2));
            $minLen = min(strlen($key), strlen($k2));
            if ($minLen >= 4 && $maxLen <= 255) {
                $threshold = $maxLen >= 20 ? 3 : ($maxLen >= 10 ? 2 : 1);
                $d = levenshtein($key, $k2);
                if ($d <= $threshold) { $dist = $d; }
            }
        }
        if ($dist !== null) {
            $r['distance'] = $dist;
            $hits[] = $r;
        }
    }
    usort($hits, static function ($a, $b) {
        return [$a['distance'], $a['lead_id']] <=> [$b['distance'], $b['lead_id']];
    });
    return array_slice($hits, 0, $limit);
}

const MD_CONTACT_FIELDS   = ['name', 'contact_type', 'city', 'address', 'phone', 'email', 'credit_limit', 'payment_terms', 'tax_id', 'is_active'];
const MD_PRODUCT_FIELDS   = ['name', 'product_type', 'uom', 'standard_cost', 'sales_price', 'is_active'];
const MD_WAREHOUSE_FIELDS = ['name', 'location_type', 'city', 'is_active'];
const MD_PAYMENT_TERMS    = ['COD', 'NET 7', 'NET 14', 'NET 30', 'NET 45', 'NET 60'];
const MD_PRODUCT_TYPES    = ['Finished Good', 'Raw Material', 'Packaging', 'Service'];
const MD_LOCATION_TYPES   = ['Internal', 'Customer', 'Vendor', 'Transit', 'Scrap'];
// Status dokumen yang dianggap "masih berjalan" (dipakai untuk menolak pengarsipan)
const MD_OPEN_SO   = "('Draft','Confirmed','Sales Order','Partially Delivered')";
const MD_OPEN_PO   = "('Draft','Purchase Order','Partially Received')";
const MD_OPEN_WORK = "('Draft','In Progress')";

/** Validasi pengguna pelaksana + hak akses modul. Mengembalikan ['id','role','name']. */
function md_actor(PDO $pdo, array $req, string $module, array $roles = []): array
{
    $actorId = trim((string)($req['actor_id'] ?? ''));
    if ($actorId === '') {
        throw new ApiException('actor_id wajib disertakan untuk perubahan master data.', 403);
    }
    $stmt = $pdo->prepare("SELECT id, name, role, allowed_modules, is_active FROM users WHERE id = ?");
    $stmt->execute([$actorId]);
    $u = $stmt->fetch();
    if (!$u || !(int)$u['is_active']) {
        throw new ApiException("Pengguna '{$actorId}' tidak ditemukan atau nonaktif.", 403);
    }
    if ($u['role'] !== 'Master') {
        $mods = json_decode((string)($u['allowed_modules'] ?? '[]'), true);
        if (!is_array($mods) || !in_array($module, $mods, true)) {
            throw new ApiException("Akses ditolak: peran {$u['role']} tidak memiliki akses modul '{$module}'.", 403);
        }
        if (!empty($roles) && !in_array($u['role'], $roles, true)) {
            throw new ApiException('Akses ditolak: tindakan ini hanya untuk peran ' . implode(' / ', $roles) . '.', 403);
        }
    }
    return ['id' => (string)$u['id'], 'role' => (string)$u['role'], 'name' => (string)$u['name']];
}

/** Bersihkan teks: trim + buang karakter kontrol (newline dipertahankan bila $multiline). */
function md_clean($v, bool $multiline = false): string
{
    $v = trim((string)$v);
    if (!mb_check_encoding($v, 'UTF-8')) {
        throw new ApiException('Teks mengandung karakter yang tidak valid (harus UTF-8).', 400);
    }
    $clean = preg_replace($multiline ? '/[^\P{C}\n]/u' : '/\p{C}/u', '', $v);
    return trim($clean === null ? $v : $clean);
}

function md_text(array $d, string $key, string $label, int $max, array &$errors, bool $required = false, bool $multiline = false): ?string
{
    $raw = $d[$key] ?? null;
    if (is_array($raw) || is_object($raw)) {
        $errors[$key] = "{$label} tidak valid.";
        return null;
    }
    $v = ($raw === null) ? '' : md_clean($raw, $multiline);
    if ($v === '') {
        if ($required) {
            $errors[$key] = "{$label} wajib diisi.";
        }
        return null;
    }
    if (mb_strlen($v, 'UTF-8') > $max) {
        $errors[$key] = "{$label} maksimal {$max} karakter.";
        return null;
    }
    return $v;
}

function md_enum(array $d, string $key, string $label, array $allowed, array &$errors, bool $required = false): ?string
{
    $v = md_text($d, $key, $label, 50, $errors, $required);
    if ($v === null) {
        return null;
    }
    foreach ($allowed as $a) {
        if (strcasecmp($a, $v) === 0) {
            return $a;
        }
    }
    $errors[$key] = "{$label} harus salah satu dari: " . implode(', ', $allowed) . '.';
    return null;
}

/** Angka rupiah >= 0 (2 desimal). Mengembalikan null bila kosong/tidak dikirim. */
function md_money(array $d, string $key, string $label, array &$errors, float $max = 999999999999.99): ?float
{
    if (!array_key_exists($key, $d) || $d[$key] === null || $d[$key] === '') {
        return null;
    }
    $raw = $d[$key];
    if (is_bool($raw) || !is_numeric($raw)) {
        $errors[$key] = "{$label} harus berupa angka.";
        return null;
    }
    $n = round((float)$raw, 2);
    if ($n < 0) {
        $errors[$key] = "{$label} tidak boleh negatif.";
        return null;
    }
    if ($n > $max) {
        $errors[$key] = "{$label} melebihi batas maksimum yang diizinkan.";
        return null;
    }
    return $n;
}

function md_bool(array $d, string $key, string $label, array &$errors): ?int
{
    $v = filter_var($d[$key] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($v === null) {
        $errors[$key] = "{$label} harus bernilai 0/1 (true/false).";
        return null;
    }
    return $v ? 1 : 0;
}

function md_fail_if(array $errors): void
{
    if (empty($errors)) {
        return;
    }
    $msg = count($errors) === 1
        ? (string)reset($errors)
        : 'Terdapat ' . count($errors) . ' isian yang tidak valid. Periksa kolom yang ditandai.';
    throw new ApiException($msg, 422, $errors);
}

/** Nama field yang nilainya berubah ($numeric = field yang dibandingkan sebagai angka). */
function md_changed(array $old, array $new, array $numeric = []): array
{
    $changed = [];
    foreach ($new as $k => $v) {
        $o = $old[$k] ?? null;
        if (in_array($k, $numeric, true)) {
            if (abs((float)$o - (float)$v) > 0.00001) {
                $changed[] = $k;
            }
        } elseif ((string)($o ?? '') !== (string)($v ?? '')) {
            $changed[] = $k;
        }
    }
    return $changed;
}

function md_pick(array $row, array $fields): array
{
    return array_intersect_key($row, array_flip($fields));
}

/** UPDATE dinamis. Nama kolom HANYA berasal dari whitelist internal, tidak pernah dari kunci request. */
function md_update_row(PDO $pdo, string $table, string $pk, string $pkValue, array $changes): void
{
    $sets = [];
    $params = [];
    foreach ($changes as $col => $val) {
        $sets[] = "`{$col}` = ?";
        $params[] = $val;
    }
    $params[] = $pkValue;
    $pdo->prepare("UPDATE `{$table}` SET " . implode(', ', $sets) . " WHERE `{$pk}` = ?")->execute($params);
}

function md_count(PDO $pdo, string $sql, array $params): int
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

function md_lock_row(PDO $pdo, string $table, string $pk, string $value): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM `{$table}` WHERE `{$pk}` = ? FOR UPDATE");
    $stmt->execute([$value]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Audit trail SR-16 (harus dipanggil di dalam transaksi yang sama dengan perubahan datanya). */
function md_audit(PDO $pdo, string $table, string $recordId, string $action, ?array $old, ?array $new, array $changed, array $actor): void
{
    $enc = function ($v) {
        return $v === null ? null : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    };
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $pdo->prepare("
        INSERT INTO audit_trail
            (table_name, record_id, action, old_state, new_state, changed_fields, actor_id, actor_role, ip_address, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ")->execute([
        $table, $recordId, $action,
        $enc($old), $enc($new), $enc(array_values($changed)),
        $actor['id'], $actor['role'], ($ip === '' ? null : $ip)
    ]);
}

// ============================================================================
// FINANCE DYNAMIC OTP - persetujuan penjualan di bawah HPP (transaction-bound)
// Tabel: finance_approvals (database/008_finance_approvals.sql)
// Kunci enkripsi OTP: env ERP_OTP_KEY = base64 dari 32 byte acak.
//   Buat   : php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
//   Apache : SetEnv ERP_OTP_KEY "<hasil>"   (httpd-xampp.conf / .htaccess)
// ============================================================================
const FA_TTL_SECONDS  = 900;   // masa berlaku OTP: 15 menit
const FA_MAX_ATTEMPTS = 3;     // OTP salah ke-3 => status LOCKED
const FA_LOCKOUT_MIN  = 15;    // pemohon yang terkunci tidak bisa meminta OTP baru selama 15 menit

/** reason: issue_needed | issued | wrong | expired | locked | mismatch | used | not_found | forbidden */
class FinanceOtpException extends ApiException
{
    /** @var string */
    public $reason;
    /** @var array */
    public $ctx;

    public function __construct(string $message, string $reason, array $ctx = [], int $status = 400)
    {
        parent::__construct($message, $status);
        $this->reason = $reason;
        $this->ctx    = $ctx;
    }
}

function fa_key(): string
{
    $raw = getenv('ERP_OTP_KEY');
    if ($raw === false || $raw === '') {
        $raw = (string)($_SERVER['ERP_OTP_KEY'] ?? '');
    }
    $key = base64_decode($raw, true);
    if ($key === false || strlen($key) !== 32) {
        error_log('[finance_otp] ERP_OTP_KEY belum diset atau bukan base64 dari 32 byte.');
        throw new ApiException('Konfigurasi keamanan OTP belum lengkap (ERP_OTP_KEY). Hubungi administrator sistem.', 500);
    }
    return $key;
}

/** AES-256-GCM; AAD = token_id sehingga ciphertext tidak bisa dipindahkan ke baris lain. */
function fa_encrypt(string $plain, string $tokenId): string
{
    $iv  = random_bytes(12);
    $tag = '';
    $enc = openssl_encrypt($plain, 'aes-256-gcm', fa_key(), OPENSSL_RAW_DATA, $iv, $tag, $tokenId, 16);
    if ($enc === false) {
        throw new ApiException('Gagal mengamankan OTP.', 500);
    }
    return base64_encode($iv . $tag . $enc);
}

function fa_decrypt(string $blob, string $tokenId): ?string
{
    $raw = base64_decode($blob, true);
    if ($raw === false || strlen($raw) < 29) {
        return null;
    }
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', fa_key(), OPENSSL_RAW_DATA,
        substr($raw, 0, 12), substr($raw, 12, 16), $tokenId);
    return $plain === false ? null : $plain;
}

function fa_generate_otp(): string
{
    return str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);   // CSPRNG, 000000-999999
}

/** Hash isi order (pemohon + pelanggan + gudang + item sku/qty/diskon). Urutan baris tidak berpengaruh. */
function fa_payload_hash(string $actorId, string $customerId, string $warehouse, array $items): string
{
    $norm = [];
    foreach ($items as $it) {
        if (!is_array($it)) {
            $it = [];
        }
        $norm[] = [
            trim((string)($it['sku'] ?? '')),
            number_format((float)($it['qty'] ?? 0), 2, '.', ''),
            number_format((float)($it['discount_pct'] ?? 0), 2, '.', ''),
        ];
    }
    sort($norm);
    return hash('sha256', json_encode(
        ['v' => 1, 'admin' => $actorId, 'customer' => $customerId, 'wh' => $warehouse, 'items' => $norm],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ));
}

/** Tanda tangan harga: berubah bila harga jual / HPP / qty baris below-cost berubah setelah OTP terbit. */
function fa_lines_signature(array $lines): string
{
    $sig = [];
    foreach ($lines as $l) {
        $sig[] = [$l['sku'], number_format((float)$l['qty'], 2, '.', ''),
                  number_format((float)$l['net_unit_price'], 2, '.', ''), number_format((float)$l['standard_cost'], 2, '.', '')];
    }
    sort($sig);
    return hash('sha256', json_encode($sig));
}

/** Konteks yang aman dikirim ke browser pemohon (TANPA OTP). Baris harus memuat kolom `ttl` (detik tersisa dari DB). */
function fa_ctx(array $row): array
{
    $d = json_decode((string)$row['details_json'], true);
    $d = is_array($d) ? $d : [];
    return [
        'approval_id'        => (string)$row['token_id'],
        'doc_type'           => (string)($d['doc_type'] ?? 'SO'),
        'expires_in'         => max(0, (int)($row['ttl'] ?? 0)),
        'ttl_total'          => FA_TTL_SECONDS,
        'admin_name'         => (string)($d['admin_name'] ?? ''),
        'customer_name'      => (string)($d['customer_name'] ?? ''),
        'lines'              => $d['below_cost_lines'] ?? [],
        'total_loss'         => (float)($d['total_margin_loss'] ?? 0),
        'remaining_attempts' => max(0, FA_MAX_ATTEMPTS - (int)($row['attempts'] ?? 0)),
    ];
}

function fa_expire_stale(PDO $pdo): void
{
    $pdo->exec("UPDATE finance_approvals SET status = 'EXPIRED' WHERE status = 'PENDING' AND expires_at < NOW()");
}

/**
 * Terbitkan OTP baru (atau pakai ulang OTP PENDING untuk payload & harga yang sama).
 * WAJIB dipanggil di luar transaksi order: baris approval harus ter-commit walau order di-rollback.
 * $d: actor{id,name}, customer{id,name}, warehouse, hash, items[], lines[], signature, total_loss, net_total
 */
function fa_issue(PDO $pdo, array $d): array
{
    fa_expire_stale($pdo);

    $lock = $pdo->prepare("SELECT COUNT(*) FROM finance_approvals
        WHERE admin_id = ? AND status = 'LOCKED' AND created_at >= DATE_SUB(NOW(), INTERVAL " . FA_LOCKOUT_MIN . " MINUTE)");
    $lock->execute([$d['actor']['id']]);
    if ((int)$lock->fetchColumn() > 0) {
        throw new FinanceOtpException('Terlalu banyak OTP salah. Permintaan OTP baru diblokir ' . FA_LOCKOUT_MIN
            . ' menit; hubungi Finance/Master.', 'locked', [], 423);
    }

    $sel = $pdo->prepare("SELECT *, GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), expires_at)) AS ttl
        FROM finance_approvals WHERE admin_id = ? AND status = 'PENDING' AND expires_at >= NOW()");
    $sel->execute([$d['actor']['id']]);
    foreach ($sel->fetchAll() as $row) {
        $rd = json_decode((string)$row['details_json'], true);
        if ($row['so_payload_hash'] === $d['hash'] && is_array($rd) && ($rd['signature'] ?? '') === $d['signature']) {
            return fa_ctx($row);   // payload sama: pakai ulang (tidak menumpuk OTP)
        }
        // pemohon mengubah order -> OTP lama tidak berlaku lagi
        $pdo->prepare("UPDATE finance_approvals SET status = 'EXPIRED' WHERE token_id = ? AND status = 'PENDING'")
            ->execute([$row['token_id']]);
    }

    $tokenId = bin2hex(random_bytes(16));
    $details = [
        'admin_id'          => $d['actor']['id'],
        'admin_name'        => $d['actor']['name'],
        'customer_id'       => $d['customer']['id'],
        'customer_name'     => $d['customer']['name'],
        'warehouse_code'    => $d['warehouse'],
        'items'             => $d['items'],
        'below_cost_lines'  => $d['lines'],
        'total_margin_loss' => $d['total_loss'],
        'order_net_total'   => $d['net_total'],
        'signature'         => $d['signature'],
        'doc_type'          => $d['doc_type'] ?? 'SO',
    ];
    $pdo->prepare("INSERT INTO finance_approvals
            (token_id, so_payload_hash, admin_id, customer_id, details_json, otp_code, expires_at, status)
        VALUES (?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL " . FA_TTL_SECONDS . " SECOND), 'PENDING')")
        ->execute([
            $tokenId, $d['hash'], $d['actor']['id'], $d['customer']['id'],
            json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            fa_encrypt(fa_generate_otp(), $tokenId),
        ]);

    $row = $pdo->prepare("SELECT *, GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), expires_at)) AS ttl FROM finance_approvals WHERE token_id = ?");
    $row->execute([$tokenId]);
    return fa_ctx($row->fetch());
}

/**
 * Langkah 2a: cek OTP. Berjalan di transaksi KECIL tersendiri supaya penambahan `attempts` / status LOCKED
 * tetap tersimpan walau order akhirnya ditolak. Tidak mengubah status menjadi APPROVED (itu di fa_consume).
 */
function fa_verify_otp(PDO $pdo, string $approvalId, string $otp, string $actorId, string $payloadHash): array
{
    $out = null;   // [pesan, reason, status, ctx]
    $row = null;
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT *, GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), expires_at)) AS ttl,
                (expires_at < NOW()) AS is_expired FROM finance_approvals WHERE token_id = ? FOR UPDATE");
        $st->execute([$approvalId]);
        $row = $st->fetch();

        if (!$row) {
            $out = ['Persetujuan tidak ditemukan. Minta OTP baru.', 'not_found', 400, []];
        } elseif ((string)$row['admin_id'] !== $actorId) {
            $out = ['OTP ini diterbitkan untuk pemohon lain.', 'forbidden', 403, []];
        } elseif ($row['status'] === 'APPROVED') {
            $out = ['OTP ini sudah pernah dipakai (sekali pakai). Minta OTP baru.', 'used', 400, []];
        } elseif ($row['status'] === 'LOCKED') {
            $out = ['OTP terkunci karena terlalu banyak percobaan salah. Hubungi Finance/Master.', 'locked', 423, []];
        } elseif ($row['status'] === 'EXPIRED' || (int)$row['is_expired'] === 1) {
            if ($row['status'] === 'PENDING') {
                $pdo->prepare("UPDATE finance_approvals SET status = 'EXPIRED' WHERE token_id = ? AND status = 'PENDING'")->execute([$approvalId]);
            }
            $out = ['OTP sudah kedaluwarsa (masa berlaku 15 menit). Minta OTP baru.', 'expired', 400, []];
        } elseif (!hash_equals((string)$row['so_payload_hash'], $payloadHash)) {
            $pdo->prepare("UPDATE finance_approvals SET status = 'EXPIRED' WHERE token_id = ? AND status = 'PENDING'")->execute([$approvalId]);
            $out = ['Isi pesanan berubah sejak OTP diterbitkan. Minta OTP baru untuk pesanan ini.', 'mismatch', 400, []];
        } else {
            $plain = fa_decrypt((string)$row['otp_code'], $approvalId);
            $ok    = $plain !== null && preg_match('/^\d{6}$/', $otp) === 1 && hash_equals($plain, $otp);
            if (!$ok) {
                $attempts = (int)$row['attempts'] + 1;
                $locked   = $attempts >= FA_MAX_ATTEMPTS;
                $pdo->prepare("UPDATE finance_approvals SET attempts = ?, status = ? WHERE token_id = ? AND status = 'PENDING'")
                    ->execute([$attempts, $locked ? 'LOCKED' : 'PENDING', $approvalId]);
                if ($locked) {
                    $out = ['OTP salah ' . FA_MAX_ATTEMPTS . 'x - persetujuan dikunci. Hubungi Finance/Master.', 'locked', 423, []];
                } else {
                    $row['attempts'] = $attempts;
                    $out = ['OTP salah. Sisa percobaan: ' . (FA_MAX_ATTEMPTS - $attempts) . '.', 'wrong', 400, fa_ctx($row)];
                }
            }
        }
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    if ($out !== null) {
        throw new FinanceOtpException($out[0], $out[1], $out[3], $out[2]);
    }
    return $row;
}

/**
 * Langkah 2b: di dalam transaksi order. Kunci baris, cek ulang (status, TTL, payload, harga), lalu tandai APPROVED
 * dan tautkan ke SO. Bila order gagal setelah ini, rollback otomatis mengembalikan ke PENDING (OTP tidak hangus).
 */
function fa_consume(PDO $pdo, string $approvalId, string $actorId, string $payloadHash, string $signature, string $soId): array
{
    $st = $pdo->prepare("SELECT *, (expires_at < NOW()) AS is_expired FROM finance_approvals WHERE token_id = ? FOR UPDATE");
    $st->execute([$approvalId]);
    $row = $st->fetch();

    if (!$row || $row['status'] !== 'PENDING') {
        throw new FinanceOtpException('OTP tidak lagi berlaku (sudah dipakai oleh proses lain). Minta OTP baru.', 'used');
    }
    if ((int)$row['is_expired'] === 1) {
        throw new FinanceOtpException('OTP sudah kedaluwarsa. Minta OTP baru.', 'expired');
    }
    $rd = json_decode((string)$row['details_json'], true);
    if ((string)$row['admin_id'] !== $actorId || !hash_equals((string)$row['so_payload_hash'], $payloadHash)
        || !is_array($rd) || !hash_equals((string)($rd['signature'] ?? ''), $signature)) {
        throw new FinanceOtpException('Harga/HPP atau isi pesanan berubah sejak OTP diterbitkan. Minta OTP baru.', 'mismatch');
    }
    $upd = $pdo->prepare("UPDATE finance_approvals SET status = 'APPROVED', approved_at = NOW(), so_id = ? WHERE token_id = ? AND status = 'PENDING'");
    $upd->execute([$soId, $approvalId]);
    if ($upd->rowCount() !== 1) {
        throw new FinanceOtpException('OTP tidak lagi berlaku. Minta OTP baru.', 'used');
    }
    return $row;
}

/** Audit trail persetujuan: konteks pemohon, approver (penerima OTP), pelanggan, dan selisih margin per baris. */
function fa_audit_approval(PDO $pdo, array $approval, array $requester, string $soId, array $customer, array $lines, float $totalLoss, float $netTotal): void
{
    $releasedTo = null;
    if (!empty($approval['released_to'])) {
        $u = $pdo->prepare("SELECT id, name, role FROM users WHERE id = ?");
        $u->execute([$approval['released_to']]);
        $releasedTo = $u->fetch() ?: ['id' => $approval['released_to']];
    }
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $new = [
        'status'              => 'APPROVED',
        'so_id'               => $soId,
        'approval_id'         => $approval['token_id'],
        'requester'           => ['id' => $requester['id'], 'name' => $requester['name'], 'role' => $requester['role']],
        'otp_released_to'     => $releasedTo,   // Finance/Master yang membuka OTP; null = OTP disampaikan di luar sistem
        'customer'            => ['id' => $customer['id'], 'name' => $customer['name']],
        'below_cost_lines'    => $lines,
        'total_margin_variance' => -round($totalLoss, 2),   // negatif = rugi terhadap HPP
        'order_net_total'     => round($netTotal, 2),
        'payload_hash'        => $approval['so_payload_hash'],
        'otp_issued_at'       => $approval['created_at'],
        'otp_expires_at'      => $approval['expires_at'],
        'otp_failed_attempts' => (int)$approval['attempts'],
        'request_ip'          => $ip === '' ? null : $ip,
    ];
    $pdo->prepare("INSERT INTO audit_trail
            (table_name, record_id, action, old_state, new_state, changed_fields, actor_id, actor_role, ip_address, source_document, created_at)
        VALUES ('finance_approvals', ?, 'APPROVE', ?, ?, ?, ?, ?, ?, ?, NOW())")
        ->execute([
            $approval['token_id'],
            json_encode(['status' => 'PENDING']),
            json_encode($new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            json_encode(['status', 'so_id', 'approved_at']),
            $requester['id'], $requester['role'], ($ip === '' ? null : $ip), $soId,
        ]);
}

// ----------------------------------------------------------------------------
// Guard harga beli PO vs Biaya Standar produk. Di luar +/-25% => alasan wajib + OTP Finance (tabel finance_approvals).
// Dokumen PO memakai kolom yang sama dengan SO: customer_id = vendor_id, so_id = PO id.
// ----------------------------------------------------------------------------
const PO_PRICE_TOLERANCE = 0.25;   // harus sama dengan PO_PRICE_TOLERANCE di index.html

function po_price_deviation(float $price, float $std): array
{
    $diff = $price - $std;
    return [
        'diff' => round($diff, 2),
        'pct'  => $std > 0 ? round($diff / $std * 100, 2) : 0.0,
        'out'  => $std > 0 && abs($diff) > $std * PO_PRICE_TOLERANCE + 0.005,
    ];
}

/** Hash isi PO (termasuk alasan) - mengikat OTP ke PO ini. Tidak akan pernah sama dengan hash SO. */
function fa_po_payload_hash(string $actorId, string $vendorId, string $warehouse, string $sku, float $qty, float $price, string $reason): string
{
    return hash('sha256', json_encode(
        ['v' => 1, 'doc' => 'PO', 'admin' => $actorId, 'vendor' => $vendorId, 'wh' => $warehouse, 'sku' => $sku,
         'qty' => number_format($qty, 2, '.', ''), 'price' => number_format($price, 2, '.', ''), 'reason' => $reason],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ));
}

/** Tanda tangan harga: berubah bila qty / harga PO / Biaya Standar berubah setelah OTP terbit. */
function fa_po_signature(string $sku, float $qty, float $price, float $std): string
{
    return hash('sha256', json_encode([$sku, number_format($qty, 2, '.', ''), number_format($price, 2, '.', ''), number_format($std, 2, '.', '')]));
}

/** Audit trail persetujuan OTP untuk PO (satu transaksi dengan INSERT PO). */
function fa_audit_po_approval(PDO $pdo, array $approval, array $requester, string $poId, array $vendor, array $line, string $reason): void
{
    $releasedTo = null;
    if (!empty($approval['released_to'])) {
        $u = $pdo->prepare("SELECT id, name, role FROM users WHERE id = ?");
        $u->execute([$approval['released_to']]);
        $releasedTo = $u->fetch() ?: ['id' => $approval['released_to']];
    }
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $new = [
        'status'              => 'APPROVED',
        'doc_type'            => 'PO',
        'po_id'               => $poId,
        'approval_id'         => $approval['token_id'],
        'requester'           => ['id' => $requester['id'], 'name' => $requester['name'], 'role' => $requester['role']],
        'otp_released_to'     => $releasedTo,
        'vendor'              => ['id' => $vendor['id'], 'name' => $vendor['name']],
        'sku'                 => $line['sku'],
        'qty'                 => $line['qty'],
        'po_unit_price'       => $line['net_unit_price'],
        'standard_cost'       => $line['standard_cost'],
        'deviation_pct'       => $line['dev_pct'],
        'deviation_total'     => $line['loss_total'],
        'price_reason'        => $reason,
        'payload_hash'        => $approval['so_payload_hash'],
        'otp_issued_at'       => $approval['created_at'],
        'otp_expires_at'      => $approval['expires_at'],
        'otp_failed_attempts' => (int)$approval['attempts'],
        'request_ip'          => $ip === '' ? null : $ip,
    ];
    $pdo->prepare("INSERT INTO audit_trail
            (table_name, record_id, action, old_state, new_state, changed_fields, actor_id, actor_role, ip_address, source_document, created_at)
        VALUES ('finance_approvals', ?, 'APPROVE', ?, ?, ?, ?, ?, ?, ?, NOW())")
        ->execute([
            $approval['token_id'],
            json_encode(['status' => 'PENDING']),
            json_encode($new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            json_encode(['status', 'so_id', 'approved_at']),
            $requester['id'], $requester['role'], ($ip === '' ? null : $ip), $poId,
        ]);
}

/** Respons JSON: field di level atas (sesuai kontrak) + salinan di `data` (kompatibel dengan apiCall() frontend). */
function fa_send_otp_response(FinanceOtpException $e): void
{
    $payload = array_merge(['requires_finance_pin' => $e->reason !== 'forbidden', 'reason' => $e->reason], $e->ctx);
    http_response_code($e->status);
    echo json_encode(array_merge(
        ['success' => false, 'message' => $e->getMessage()],
        $payload,
        ['data' => $payload, 'timestamp' => date('Y-m-d H:i:s')]
    ), JSON_UNESCAPED_UNICODE);
    exit;
}

// ----------------------------------------------------------------------------
// Fetcher satu baris (bentuk sama dengan endpoint get_* agar frontend bisa langsung memakainya)
// ----------------------------------------------------------------------------
function md_fetch_contact(PDO $pdo, string $id): ?array
{
    $stmt = $pdo->prepare("
        SELECT c.id, c.name, c.contact_type, c.city, c.address, c.phone, c.email,
               c.credit_limit, c.payment_terms, c.tax_id, c.is_active, c.updated_at, c.kyc_status, c.kyc_entity_type,
               COALESCE((
                   SELECT SUM(i.gross_amount - i.amount_paid)
                   FROM invoices i
                   WHERE i.customer_id = c.id AND i.status NOT IN ('Paid', 'Cancelled')
               ), 0) AS unpaid_ar
        FROM contacts c
        WHERE c.id = ?
    ");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $rows = kyc_enrich_contact_rows($pdo, [$row]);
    return $rows[0];
}

function md_fetch_product(PDO $pdo, string $sku): ?array
{
    $stmt = $pdo->prepare("
        SELECT p.sku, p.name, p.product_type, p.uom, p.standard_cost, p.sales_price,
               p.is_saleable, p.is_active, p.updated_at,
               COALESCE((SELECT SUM(s.on_hand)  FROM inventory_stock s WHERE s.sku = p.sku), 0) AS total_on_hand,
               COALESCE((SELECT SUM(s.reserved) FROM inventory_stock s WHERE s.sku = p.sku), 0) AS total_reserved
        FROM products p
        WHERE p.sku = ?
    ");
    $stmt->execute([$sku]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function md_fetch_warehouse(PDO $pdo, string $code): ?array
{
    $stmt = $pdo->prepare("
        SELECT w.code, w.name, w.location_type, w.city, w.is_active,
               COALESCE((SELECT SUM(s.on_hand) FROM inventory_stock s WHERE s.warehouse_code = w.code), 0) AS total_on_hand
        FROM warehouses w
        WHERE w.code = ?
    ");
    $stmt->execute([$code]);
    $row = $stmt->fetch();
    return $row ?: null;
}

// ----------------------------------------------------------------------------
// CONTACTS  (create_contact / update_contact)
// ----------------------------------------------------------------------------
function md_insert_contact(PDO $pdo, array $in): string
{
    // ID mengikuti konvensi data awal: C001.. (Customer/Both) dan V01.. (Vendor).
    // Nomor dasar dihitung sekali; bila bentrok PK (request paralel) coba nomor berikutnya.
    $prefix = ($in['contact_type'] === 'Vendor') ? 'V' : 'C';
    $pad    = ($prefix === 'V') ? 2 : 3;

    $stmt = $pdo->prepare("SELECT id FROM contacts WHERE id LIKE ?");
    $stmt->execute([$prefix . '%']);
    $max = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $existingId) {
        if (preg_match('/^' . $prefix . '(\d+)$/', (string)$existingId, $m)) {
            $max = max($max, (int)$m[1]);
        }
    }

    $ins = $pdo->prepare("
        INSERT INTO contacts
            (id, name, contact_type, city, address, phone, email, credit_limit, payment_terms, tax_id, is_active)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
    ");
    for ($attempt = 1; $attempt <= 20; $attempt++) {
        $newId = $prefix . str_pad((string)($max + $attempt), $pad, '0', STR_PAD_LEFT);
        try {
            $ins->execute([
                $newId, $in['name'], $in['contact_type'], $in['city'], $in['address'],
                $in['phone'], $in['email'], $in['credit_limit'], $in['payment_terms'], $in['tax_id']
            ]);
            return $newId;
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                continue; // ID sudah dipakai request lain -> coba nomor berikutnya
            }
            throw $e;
        }
    }
    throw new ApiException('Gagal membuat ID kontak yang unik. Silakan coba lagi.', 409);
}


// ============================================================================
// CONTACT KYC SECURITY LAYER (Migration 014)
// Required environment secrets: ERP_KYC_KEY (32-byte base64 or 64-char hex), ERP_KYC_PEPPER.
// ============================================================================
function kyc_secret(string $name): string {
    $v = getenv($name);
    if (!$v) throw new ApiException("Konfigurasi {$name} belum tersedia.", 500);
    if ($name === 'ERP_KYC_PEPPER' && strlen($v) < 32) throw new ApiException('ERP_KYC_PEPPER minimal 32 byte.', 500);
    if ($name === 'ERP_KYC_KEY') {
        if (preg_match('/^[a-f0-9]{64}$/i', $v)) $v = hex2bin($v);
        else { $d = base64_decode($v, true); if ($d !== false && strlen($d) === 32) $v = $d; }
        if (strlen($v) !== 32) throw new ApiException('ERP_KYC_KEY harus 32 byte (hex 64 karakter atau base64).', 500);
    }
    return $v;
}
function kyc_encrypt_nik(string $nik, string $contactId, int $version): string {
    $iv = random_bytes(12); $tag = '';
    $cipher = openssl_encrypt($nik, 'aes-256-gcm', kyc_secret('ERP_KYC_KEY'), OPENSSL_RAW_DATA, $iv, $tag, $contactId.'|'.$version, 16);
    if ($cipher === false) throw new ApiException('Enkripsi NIK gagal.', 500);
    return base64_encode($iv.$tag.$cipher);
}
function kyc_decrypt_nik(string $enc, string $contactId, int $version): string {
    $raw = base64_decode($enc, true);
    if ($raw === false || strlen($raw) < 29) throw new ApiException('Data NIK terenkripsi tidak valid.', 500);
    $v = openssl_decrypt(substr($raw,28), 'aes-256-gcm', kyc_secret('ERP_KYC_KEY'), OPENSSL_RAW_DATA, substr($raw,0,12), substr($raw,12,16), $contactId.'|'.$version);
    if ($v === false) throw new ApiException('Dekripsi NIK gagal: kunci/AAD tidak cocok.', 500);
    return $v;
}
function kyc_application_uuid(): string {
    $b = random_bytes(16); $b[6] = chr((ord($b[6]) & 0x0f) | 0x40); $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $h = bin2hex($b); return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20,12);
}
function kyc_encrypt_application_nik(string $nik, string $applicationId): string {
    $iv=random_bytes(12); $tag='';
    $cipher=openssl_encrypt($nik,'aes-256-gcm',kyc_secret('ERP_KYC_KEY'),OPENSSL_RAW_DATA,$iv,$tag,'APP|'.$applicationId.'|1',16);
    if($cipher===false) throw new ApiException('Enkripsi NIK pengajuan gagal.',500);
    return base64_encode($iv.$tag.$cipher);
}
function kyc_decrypt_application_nik(string $enc, string $applicationId): string {
    $raw=base64_decode($enc,true);
    if($raw===false || strlen($raw)<29) throw new ApiException('Data NIK pengajuan terenkripsi tidak valid.',500);
    $v=openssl_decrypt(substr($raw,28),'aes-256-gcm',kyc_secret('ERP_KYC_KEY'),OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),'APP|'.$applicationId.'|1');
    if($v===false) throw new ApiException('Dekripsi NIK pengajuan gagal: kunci/AAD tidak cocok.',500);
    return $v;
}
function kyc_store_application(PDO $pdo, array $in, array $req, array $files, string $actorId): string {
    [$type,$nik,$ktpName,$ktpAddress,$f,$mime]=kyc_validate_payload($req,$files);
    $hash=hash_hmac('sha256',$nik,kyc_secret('ERP_KYC_PEPPER'));
    // Serialisasi pemeriksaan NIK agar dua pengajuan paralel tidak sama-sama lolos saat belum ada baris.
    $lockName='kycnik_'.substr($hash,0,56); $lock=$pdo->prepare('SELECT GET_LOCK(?,5)');$lock->execute([$lockName]);
    if((int)$lock->fetchColumn()!==1)throw new ApiException('Pemeriksaan duplikasi NIK sedang sibuk. Silakan coba kembali.',503);
    try {
        $dup=$pdo->prepare("SELECT 1 FROM contact_kyc WHERE nik_hash=? AND status IN ('PENDING','APPROVED') UNION ALL SELECT 1 FROM contact_kyc_applications WHERE nik_hash=? AND status IN ('PENDING','APPROVED') LIMIT 1");
        $dup->execute([$hash,$hash]);
        if($dup->fetchColumn()) {
            if($type==='PERORANGAN')throw new ApiException('NIK sudah digunakan oleh pengajuan/kontak lain.',409,['code'=>'DUPLICATE_NIK']);
            if(empty($req['confirm_duplicate_nik']))throw new ApiException('NIK terdeteksi sama dengan pengajuan/kontak lain. Konfirmasi untuk melanjutkan pengajuan Badan Usaha.',409,['code'=>'DUPLICATE_NIK']);
        }
        $applicationId=kyc_application_uuid();$dir=__DIR__.'/private_uploads/contact_kyc';
        if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new ApiException('Direktori penyimpanan KTP tidak dapat dibuat.',500);
        foreach([$dir.'/.htaccess',$dir.'/index.html'] as $guardFile)if(!is_file($guardFile)){
            $content=str_ends_with($guardFile,'.htaccess')?"Require all denied\n":'';
            if(file_put_contents($guardFile,$content,LOCK_EX)===false)throw new ApiException('Proteksi direktori file KTP gagal dibuat.',500);@chmod($guardFile,0600);
        }
        $extension=$mime==='image/jpeg'?'.jpg':'.pdf';$fileName=bin2hex(random_bytes(20)).$extension;$dest=$dir.'/'.$fileName;
        if(!move_uploaded_file($f['tmp_name'],$dest))throw new ApiException('Gagal menyimpan file KTP.',500);
        @chmod($dest,0600);$GLOBALS['KYC_STAGED_FILES'][]=$dest;
        $original=basename(str_replace('\\','/',(string)($f['name']??'dokumen')));$original=preg_replace('/[\x00-\x1F\x7F]/u','',$original)?:'dokumen';$original=mb_substr($original,0,200,'UTF-8');
        try {
            $sql="INSERT INTO contact_kyc_applications (application_id,name,contact_type,city,address,phone,email,credit_limit_requested,payment_terms_requested,tax_id,kyc_entity_type,nik_enc,nik_hash,nik_last4,ktp_name,ktp_address,ktp_file,ktp_filename,ktp_mime,ktp_size,ktp_sha256,submitted_by,status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'PENDING')";
            $pdo->prepare($sql)->execute([$applicationId,$in['name'],$in['contact_type'],$in['city']??null,$in['address']??null,$in['phone']??null,$in['email']??null,0.00,$in['payment_terms']??'NET 14',$in['tax_id']??null,$type,kyc_encrypt_application_nik($nik,$applicationId),$hash,substr($nik,-4),$ktpName,$ktpAddress,$fileName,$original,$mime,(int)$f['size'],hash_file('sha256',$dest),$actorId]);
            return $applicationId;
        } catch(Throwable $e){@unlink($dest);throw $e;}
    } finally { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]); }
}

function kyc_mask_nik(string $nik): string {
    return strlen($nik) === 16 ? substr($nik,0,4).'********'.substr($nik,-4) : '';
}
function kyc_enrich_contact_rows(PDO $pdo, array $rows): array {
    if (!$rows) return $rows;
    $latest = $pdo->prepare("SELECT k.contact_id,k.version_no,k.nik_enc,k.submitted_at,s.name AS submitted_by_name,d.decision,d.reason,d.decided_at,d.decided_role,du.name AS decided_by_name FROM contact_kyc k LEFT JOIN users s ON s.id=k.submitted_by LEFT JOIN contact_kyc_decisions d ON d.kyc_id=k.id LEFT JOIN users du ON du.id=d.decided_by WHERE k.contact_id=? ORDER BY k.version_no DESC,d.decided_at DESC LIMIT 1");
    foreach ($rows as &$row) {
        $row += ['kyc_version'=>null,'kyc_submitted_by_name'=>null,'kyc_submitted_at'=>null,'kyc_decided_by_name'=>null,'kyc_decided_role'=>null,'kyc_decided_at'=>null,'kyc_last_reason'=>null,'nik_masked'=>null];
        $latest->execute([(string)$row['id']]); $k=$latest->fetch(PDO::FETCH_ASSOC);
        if ($k) {
            $nik=kyc_decrypt_nik((string)$k['nik_enc'],(string)$k['contact_id'],(int)$k['version_no']);
            $row['nik_masked']=kyc_mask_nik($nik);
            $row['kyc_version']=(int)$k['version_no'];
            $row['kyc_submitted_by_name']=$k['submitted_by_name'];
            $row['kyc_submitted_at']=$k['submitted_at'];
            $row['kyc_decided_by_name']=$k['decided_by_name'];
            $row['kyc_decided_role']=$k['decided_role'];
            $row['kyc_decided_at']=$k['decided_at'];
            $row['kyc_last_reason']=$k['decision']==='DEC' ? $k['reason'] : null;
        }
    }
    unset($row);
    return $rows;
}
function kyc_rate_limit(string $action, string $userId, int $limit=30, int $window=300): void {
    $now=time(); $key='kyc_rate_'.hash('sha256',$action.'|'.$userId);
    $events=$_SESSION[$key]??[]; if(!is_array($events)) $events=[];
    $events=array_values(array_filter($events,static fn($t)=>is_int($t)&&$t>$now-$window));
    if(count($events)>=$limit) throw new ApiException('Terlalu banyak permintaan verifikasi. Coba kembali beberapa menit lagi.',429);
    $events[]=$now; $_SESSION[$key]=$events;
}

function kyc_validate_nik(string $nik): ?string {
    if (!preg_match('/^[1-9][0-9]{15}$/', $nik)) return 'NIK harus tepat 16 digit dan tidak diawali angka 0.';
    if (preg_match('/^([0-9])\1{15}$/', $nik)) return 'NIK tidak boleh terdiri dari digit berulang.';
    // Kode provinsi NIK (37 provinsi Indonesia, dua digit awal).
    $provinces = ['11','12','13','14','15','16','17','18','19','21','31','32','33','34','35','36','51','52','53','61','62','63','64','65','71','72','73','74','75','76','81','82','91','92','93','94','95','96'];
    if (!in_array(substr($nik,0,2), $provinces, true)) return 'Kode provinsi pada NIK tidak valid.';
    $day = (int)substr($nik,6,2); if ($day > 40) $day -= 40;
    $month = (int)substr($nik,8,2);
    if ($day < 1 || $day > 31) return 'Digit tanggal lahir pada NIK tidak valid.';
    if ($month < 1 || $month > 12) return 'Digit bulan lahir pada NIK tidak valid.';
    return null;
}
function kyc_validate_payload(array $req, array $files): array {
    $e=[];
    $type=strtoupper(trim((string)($req['kyc_entity_type']??'')));
    if (!in_array($type,['PERORANGAN','BADAN_USAHA'],true)) $e['kyc_entity_type']='Pilih Perorangan atau Badan Usaha.';
    $nik=trim((string)($req['nik']??'')); if ($m=kyc_validate_nik($nik)) $e['nik']=$m;
    $name=trim((string)($req['ktp_name']??''));
    $name=preg_replace('/\s+/u',' ',$name) ?? $name;
    if (mb_strlen($name)<2 || mb_strlen($name)>200 || !preg_match("/^[\p{L}][\p{L} .'-]{1,199}$/u",$name)) $e['ktp_name']='Nama KTP 2-200 karakter; hanya huruf, spasi, titik, apostrof, dan tanda hubung.';
    $address=trim((string)($req['ktp_address']??''));
    if (mb_strlen($address)<10) $e['ktp_address']='Alamat KTP minimal 10 karakter.';
    $f=$files['ktp_file']??null;
    $mime = null;
    if (!$f || ($f['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || empty($f['tmp_name']) || !is_uploaded_file($f['tmp_name'])) {
        $e['ktp_file']='File KTP wajib diunggah.';
    } elseif (($f['size']??0)<1 || $f['size']>10485760) {
        $e['ktp_file']='Ukuran file harus 1 byte sampai 10 MB.';
    } else {
        $fi=new finfo(FILEINFO_MIME_TYPE); $mime=$fi->file($f['tmp_name']);
        if (!in_array($mime,['image/jpeg','application/pdf'],true)) {
            $e['ktp_file']='File KTP hanya boleh JPG/JPEG atau PDF.';
        } elseif ($mime === 'image/jpeg') {
            $img = @getimagesize($f['tmp_name']);
            if (!$img || ($img['mime'] ?? '') !== 'image/jpeg') $e['ktp_file']='Isi file JPG tidak valid.';
        } else {
            $head = file_get_contents($f['tmp_name'], false, null, 0, 5);
            if ($head !== '%PDF-') $e['ktp_file']='Isi file PDF tidak valid.';
        }
    }
    if ($e) throw new ApiException('Validasi KYC gagal.',422,$e);
    return [$type,$nik,$name,$address,$f,$mime];
}
function kyc_cleanup_staged_files(): void {
    foreach (($GLOBALS['KYC_STAGED_FILES'] ?? []) as $path) if (is_file($path)) @unlink($path);
    $GLOBALS['KYC_STAGED_FILES'] = [];
}
function kyc_store_submission(PDO $pdo, string $contactId, array $req, array $files, string $actorId, bool $isNew=false): int {
    [$type,$nik,$name,$address,$f,$mime]=kyc_validate_payload($req,$files);
    $hash=hash_hmac('sha256',$nik,kyc_secret('ERP_KYC_PEPPER'));
    $dup=$pdo->prepare("SELECT c.id,c.name,c.kyc_entity_type FROM contact_kyc k JOIN contacts c ON c.id=k.contact_id WHERE k.nik_hash=? AND c.id<>? AND k.status IN ('PENDING','APPROVED') LIMIT 1 FOR UPDATE");
    $dup->execute([$hash,$contactId]); $duplicate=$dup->fetch(PDO::FETCH_ASSOC);
    if ($duplicate && $type==='PERORANGAN') throw new ApiException('NIK sudah digunakan oleh kontak lain.',409,['code'=>'DUPLICATE_NIK']);
    if ($duplicate && $type==='BADAN_USAHA' && empty($req['confirm_duplicate_nik'])) throw new ApiException('NIK terdeteksi sama dengan kontak lain. Konfirmasi untuk melanjutkan.',409,['code'=>'DUPLICATE_NIK']);
    $q=$pdo->prepare("SELECT COALESCE(MAX(version_no),0)+1 FROM contact_kyc WHERE contact_id=?"); $q->execute([$contactId]); $ver=(int)$q->fetchColumn();
    $dir=__DIR__.'/private_uploads/contact_kyc';
    if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) throw new ApiException('Direktori penyimpanan KTP tidak dapat dibuat.',500);
    $extension = ($mime === 'image/jpeg') ? '.jpg' : '.pdf';
    $filename=bin2hex(random_bytes(20)).$extension; $dest=$dir.'/'.$filename;
    if (!move_uploaded_file($f['tmp_name'],$dest)) throw new ApiException('Gagal menyimpan file KTP.',500);
    @chmod($dest,0600);
    // Nama asli hanya untuk tampilan; buang path, kontrol, dan karakter header berbahaya.
    $originalName = basename(str_replace('\\', '/', (string)($f['name'] ?? 'dokumen')));
    $originalName = preg_replace('/[\x00-\x1F\x7F]/u', '', $originalName) ?: 'dokumen';
    $originalName = mb_substr($originalName, 0, 200, 'UTF-8');
    $GLOBALS['KYC_STAGED_FILES'][] = $dest;
    foreach ([$dir.'/.htaccess', $dir.'/index.html'] as $guardFile) {
        if (!is_file($guardFile)) {
            $guardContent = str_ends_with($guardFile, '.htaccess') ? "Require all denied\n" : '';
            if (file_put_contents($guardFile, $guardContent, LOCK_EX) === false) {
                throw new ApiException('Proteksi direktori file KTP gagal dibuat. Pindahkan penyimpanan ke luar document root atau periksa izin folder.',500);
            }
            @chmod($guardFile, 0600);
        }
    }
    try {
        // Tutup pengajuan PENDING sebelumnya sebagai SUPERSEDED; versi final terdahulu tetap immutable.
        $pdo->prepare("UPDATE contact_kyc SET status='SUPERSEDED' WHERE contact_id=? AND status='PENDING'")->execute([$contactId]);
        $enc=kyc_encrypt_nik($nik,$contactId,$ver);
        $ins=$pdo->prepare("INSERT INTO contact_kyc(contact_id,version_no,nik_enc,nik_hash,nik_last4,ktp_name,ktp_address,ktp_file,ktp_filename,ktp_mime,ktp_size,ktp_sha256,submitted_by,status) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,'PENDING')");
        $ins->execute([$contactId,$ver,$enc,$hash,substr($nik,-4),$name,$address,$filename,$originalName,$mime,(int)$f['size'],hash_file('sha256',$dest),$actorId]);
        $pdo->prepare("UPDATE contacts SET kyc_status='PENDING',kyc_entity_type=?,credit_limit=0 WHERE id=?")->execute([$type,$contactId]);
        return (int)$pdo->lastInsertId();
    } catch(Throwable $e) { @unlink($dest); throw $e; }
}
function kyc_assert_contact_approved(PDO $pdo, string $contactId, string $documentType): void {
    if ($contactId === '') return;
    $s=$pdo->prepare("SELECT kyc_status FROM contacts WHERE id=?"); $s->execute([$contactId]); $status=$s->fetchColumn();
    if ($status === false) throw new ApiException("Kontak {$contactId} tidak ditemukan.",404);
    if (in_array((string)$status,['PENDING','REJECTED'],true)) {
        throw new ApiException("KYC_NOT_APPROVED: kontak {$contactId} berstatus {$status}; {$documentType} ditolak.",422,
            ['code'=>'KYC_NOT_APPROVED','contact_id'=>$contactId,'kyc_status'=>$status]);
    }
}
function kyc_require_finance(PDO $pdo,array $req): array {
    $a=md_actor($pdo,$req,'contacts',['Master','Finance']); return $a;
}
function kyc_audit_nik(PDO $pdo,int $kycId,array $actor): void {
    $pdo->prepare("INSERT INTO audit_trail(table_name,record_id,action,new_state,source_document) VALUES('contact_kyc',?,'KYC_VIEW_NIK',?,'KYC')")->execute([(string)$kycId,json_encode(['user_id'=>$actor['id'],'role'=>$actor['role']])]);
}
function kyc_queue(PDO $pdo,array $req): void {
    kyc_require_finance($pdo,$req); $status=strtoupper((string)($req['status']??'PENDING'));
    $allowed=['PENDING','APPROVED','REJECTED','SUPERSEDED','ALL']; if(!in_array($status,$allowed,true)) throw new ApiException('Filter status tidak valid.',422);
    $search=trim((string)($req['search']??''));
    $sql="SELECT * FROM (
      SELECT 'LEGACY' AS source_type,CONCAT('KYC:',k.id) AS review_key,k.id AS kyc_id,NULL AS application_id,k.contact_id,k.version_no,k.nik_enc,k.ktp_name,k.nik_last4,k.ktp_filename,k.ktp_mime,k.ktp_size,k.submitted_at,k.status,c.name AS contact_name,c.contact_type,c.kyc_entity_type,u.name AS submitted_by_name,u.role AS submitted_by_role,u.id AS submitted_by,TIMESTAMPDIFF(MINUTE,k.submitted_at,NOW()) AS waiting_minutes
      FROM contact_kyc k JOIN contacts c ON c.id=k.contact_id LEFT JOIN users u ON u.id=k.submitted_by
      UNION ALL
      SELECT 'STAGING' AS source_type,CONCAT('APP:',a.application_id) AS review_key,NULL AS kyc_id,a.application_id,a.converted_contact_id AS contact_id,1 AS version_no,a.nik_enc,a.ktp_name,a.nik_last4,a.ktp_filename,a.ktp_mime,a.ktp_size,a.submitted_at,a.status,a.name AS contact_name,a.contact_type,a.kyc_entity_type,u.name AS submitted_by_name,u.role AS submitted_by_role,u.id AS submitted_by,TIMESTAMPDIFF(MINUTE,a.submitted_at,NOW()) AS waiting_minutes
      FROM contact_kyc_applications a LEFT JOIN users u ON u.id=a.submitted_by
    ) q";
    $where=[];$params=[]; if($status!=='ALL'){$where[]='q.status=?';$params[]=$status;}
    if($status==='SUPERSEDED') $where[]="q.source_type='LEGACY'";
    if($search!==''){$where[]='(q.contact_name LIKE ? OR q.contact_id LIKE ? OR q.application_id LIKE ?)';$params[]='%'.$search.'%';$params[]='%'.$search.'%';$params[]='%'.$search.'%';}
    if($where)$sql.=' WHERE '.implode(' AND ',$where); $sql.=" ORDER BY CASE WHEN q.status='PENDING' THEN 0 ELSE 1 END,q.submitted_at ASC";
    $st=$pdo->prepare($sql);$st->execute($params);$rows=$st->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as &$row){$plain=$row['source_type']==='STAGING'?kyc_decrypt_application_nik((string)$row['nik_enc'],(string)$row['application_id']):kyc_decrypt_nik((string)$row['nik_enc'],(string)$row['contact_id'],(int)$row['version_no']);$row['nik_masked']=kyc_mask_nik($plain);unset($row['nik_enc']);}unset($row);
    send_json(true,$rows);
}
function kyc_detail(PDO $pdo,array $req): void {
    $a=kyc_require_finance($pdo,$req);kyc_rate_limit('detail',$a['id']);
    if(!empty($req['application_id'])) {
        $id=(string)$req['application_id'];$s=$pdo->prepare("SELECT a.*,a.converted_contact_id AS contact_id,a.name AS contact_name,a.contact_type,a.status AS kyc_status,a.address AS contact_address,a.city AS contact_city,a.phone AS contact_phone,a.email AS contact_email,u.name AS submitted_by_name,u.role AS submitted_by_role FROM contact_kyc_applications a LEFT JOIN users u ON u.id=a.submitted_by WHERE a.application_id=?");$s->execute([$id]);$r=$s->fetch(PDO::FETCH_ASSOC);
        if(!$r)throw new ApiException('Pengajuan staging tidak ditemukan.',404);
        $pdo->prepare("INSERT INTO audit_trail(table_name,record_id,action,new_state,source_document) VALUES('contact_kyc_applications',?,'KYC_VIEW_NIK',?,'KYC')")->execute([$id,json_encode(['user_id'=>$a['id'],'role'=>$a['role']])]);
        $r['nik']=kyc_decrypt_application_nik((string)$r['nik_enc'],$id);unset($r['nik_enc'],$r['nik_hash'],$r['ktp_file'],$r['ktp_sha256']);
        $r['history']=[['version_no'=>1,'status'=>$r['status'],'submitted_at'=>$r['submitted_at'],'ktp_name'=>$r['ktp_name'],'nik_last4'=>$r['nik_last4']]];
        $d=$pdo->prepare("SELECT d.decision,d.reason,d.decided_at,d.decided_role,u.name AS decided_by_name FROM contact_kyc_application_decisions d JOIN users u ON u.id=d.decided_by WHERE d.application_id=? ORDER BY d.decided_at DESC");$d->execute([$id]);$r['decisions']=$d->fetchAll(PDO::FETCH_ASSOC);$r['submitted_by']=(string)$r['submitted_by'];
        send_json(true,$r);
    }
    $id=(int)($req['kyc_id']??0);$s=$pdo->prepare("SELECT k.*,c.name AS contact_name,c.contact_type,c.kyc_status,c.address AS contact_address,c.city AS contact_city,c.phone AS contact_phone,c.email AS contact_email,u.name AS submitted_by_name,u.role AS submitted_by_role FROM contact_kyc k JOIN contacts c ON c.id=k.contact_id LEFT JOIN users u ON u.id=k.submitted_by WHERE k.id=?");$s->execute([$id]);$r=$s->fetch(PDO::FETCH_ASSOC);
    if(!$r)throw new ApiException('Pengajuan KYC tidak ditemukan.',404);
    kyc_audit_nik($pdo,$id,$a);$r['nik']=kyc_decrypt_nik($r['nik_enc'],$r['contact_id'],(int)$r['version_no']);unset($r['nik_enc'],$r['nik_hash'],$r['ktp_file'],$r['ktp_sha256']);
    $h=$pdo->prepare("SELECT id,version_no,status,submitted_at,ktp_name,nik_last4 FROM contact_kyc WHERE contact_id=? ORDER BY version_no DESC");$h->execute([$r['contact_id']]);$r['history']=$h->fetchAll(PDO::FETCH_ASSOC);
    $dec=$pdo->prepare("SELECT d.decision,d.reason,d.decided_at,d.decided_role,u.name AS decided_by_name FROM contact_kyc_decisions d JOIN users u ON u.id=d.decided_by JOIN contact_kyc k ON k.id=d.kyc_id WHERE k.contact_id=? ORDER BY d.decided_at DESC");$dec->execute([$r['contact_id']]);$r['decisions']=$dec->fetchAll(PDO::FETCH_ASSOC);$r['submitted_by']=(string)$r['submitted_by'];
    send_json(true,$r);
}
function kyc_file(PDO $pdo,array $req): void {
    $a=kyc_require_finance($pdo,$req);kyc_rate_limit('file',$a['id']);
    if(!empty($req['application_id'])) {
        $id=(string)$req['application_id'];$s=$pdo->prepare("SELECT ktp_file,ktp_mime,ktp_filename FROM contact_kyc_applications WHERE application_id=?");$s->execute([$id]);$r=$s->fetch(PDO::FETCH_ASSOC);
        if(!$r)throw new ApiException('File KTP pengajuan tidak ditemukan.',404);
        $path=__DIR__.'/private_uploads/contact_kyc/'.$r['ktp_file'];if(!is_file($path))throw new ApiException('File privat tidak ditemukan.',404);
        $pdo->prepare("INSERT INTO contact_kyc_application_file_access(application_id,user_id,user_role,ip_address) VALUES(?,?,?,?)")->execute([$id,$a['id'],$a['role'],$_SERVER['REMOTE_ADDR']??null]);
    } else {
        $id=(int)($req['kyc_id']??0);$s=$pdo->prepare("SELECT ktp_file,ktp_mime,ktp_filename FROM contact_kyc WHERE id=?");$s->execute([$id]);$r=$s->fetch(PDO::FETCH_ASSOC);
        if(!$r)throw new ApiException('File KTP tidak ditemukan.',404);$path=__DIR__.'/private_uploads/contact_kyc/'.$r['ktp_file'];if(!is_file($path))throw new ApiException('File privat tidak ditemukan.',404);
        $pdo->prepare("INSERT INTO contact_kyc_file_access(kyc_id,user_id,user_role,ip_address) VALUES(?,?,?,?)")->execute([$id,$a['id'],$a['role'],$_SERVER['REMOTE_ADDR']??null]);
    }
    header_remove('Content-Type');header('Content-Type: '.$r['ktp_mime']);header('X-Content-Type-Options: nosniff');header('Cache-Control: no-store, private');header('Pragma: no-cache');header('Content-Disposition: inline; filename="'.rawurlencode($r['ktp_filename']).'"');header('Content-Length: '.filesize($path));readfile($path);exit;
}
function kyc_decide(PDO $pdo,array $req,string $decision): void {
    $a=kyc_require_finance($pdo,$req);$reason=trim((string)($req['reason']??''));
    if($decision==='DEC' && mb_strlen($reason)<5)throw new ApiException('Alasan penolakan wajib 5-500 karakter.',422,['reason'=>'Alasan DEC wajib 5-500 karakter.']);
    if(mb_strlen($reason)>500)throw new ApiException('Alasan maksimal 500 karakter.',422,['reason'=>'Maksimal 500 karakter.']);
    $pdo->beginTransaction();
    try {
        if(!empty($req['application_id'])) {
            $appId=(string)$req['application_id'];$s=$pdo->prepare("SELECT * FROM contact_kyc_applications WHERE application_id=? FOR UPDATE");$s->execute([$appId]);$app=$s->fetch(PDO::FETCH_ASSOC);
            if(!$app)throw new ApiException('Pengajuan staging tidak ditemukan.',404);
            if($app['status']!=='PENDING')throw new ApiException('Pengajuan sudah diputuskan sebelumnya.',409);
            if((string)$app['submitted_by']===(string)$a['id'])throw new ApiException('Maker tidak boleh menyetujui/menolak pengajuan sendiri.',403);
            $pdo->prepare("INSERT INTO contact_kyc_application_decisions(application_id,decision,decided_by,decided_role,reason,ip_address) VALUES(?,?,?,?,?,?)")->execute([$appId,$decision,$a['id'],$a['role'],$reason,$_SERVER['REMOTE_ADDR']??null]);
            if($decision==='ACC') {
                $contact=['name'=>$app['name'],'contact_type'=>$app['contact_type'],'city'=>$app['city'],'address'=>$app['address'],'phone'=>$app['phone'],'email'=>$app['email'],'credit_limit'=>0.00,'payment_terms'=>$app['payment_terms_requested'],'tax_id'=>$app['tax_id']];
                $contactId=md_insert_contact($pdo,$contact);
                $nik=kyc_decrypt_application_nik((string)$app['nik_enc'],$appId);$enc=kyc_encrypt_nik($nik,$contactId,1);
                $pdo->prepare("INSERT INTO contact_kyc(contact_id,version_no,nik_enc,nik_hash,nik_last4,ktp_name,ktp_address,ktp_file,ktp_filename,ktp_mime,ktp_size,ktp_sha256,submitted_by,status) VALUES(?,1,?,?,?,?,?,?,?,?,?,?,?,'APPROVED')")->execute([$contactId,$enc,$app['nik_hash'],$app['nik_last4'],$app['ktp_name'],$app['ktp_address'],$app['ktp_file'],$app['ktp_filename'],$app['ktp_mime'],$app['ktp_size'],$app['ktp_sha256'],$app['submitted_by']]);
                $kycId=(int)$pdo->lastInsertId();
                $pdo->prepare("INSERT INTO contact_kyc_decisions(kyc_id,decision,decided_by,decided_role,reason,ip_address) VALUES(?,?,?,?,?,?)")->execute([$kycId,'ACC',$a['id'],$a['role'],$reason,$_SERVER['REMOTE_ADDR']??null]);
                $pdo->prepare("UPDATE contacts SET kyc_status='APPROVED',kyc_entity_type=?,credit_limit=0 WHERE id=?")->execute([$app['kyc_entity_type'],$contactId]);
                $pdo->prepare("UPDATE contact_kyc_applications SET status='APPROVED',converted_contact_id=? WHERE application_id=?")->execute([$contactId,$appId]);
                $snap=md_pick(array_merge($contact,['id'=>$contactId,'is_active'=>1,'kyc_status'=>'APPROVED','kyc_entity_type'=>$app['kyc_entity_type']]),MD_CONTACT_FIELDS);
                md_audit($pdo,'contacts',$contactId,'INSERT',null,$snap,array_keys($snap),$a);
                md_audit($pdo,'contact_kyc_applications',$appId,'UPDATE',['status'=>'PENDING','converted_contact_id'=>null],['status'=>'APPROVED','converted_contact_id'=>$contactId],['status','converted_contact_id'],$a);
                $pdo->commit();send_json(true,['application_id'=>$appId,'contact_id'=>$contactId,'status'=>'APPROVED'],"Pengajuan disetujui. Contact ID {$contactId} berhasil dibuat.");
            }
            $pdo->prepare("UPDATE contact_kyc_applications SET status='REJECTED' WHERE application_id=?")->execute([$appId]);
            md_audit($pdo,'contact_kyc_applications',$appId,'UPDATE',['status'=>'PENDING'],['status'=>'REJECTED'],['status'],$a);
            $pdo->commit();send_json(true,['application_id'=>$appId,'contact_id'=>null,'status'=>'REJECTED'],'Pengajuan ditolak. Contact ID tidak dibuat.');
        }
        $id=(int)($req['kyc_id']??0);$s=$pdo->prepare("SELECT k.*,c.kyc_status FROM contact_kyc k JOIN contacts c ON c.id=k.contact_id WHERE k.id=? FOR UPDATE");$s->execute([$id]);$k=$s->fetch(PDO::FETCH_ASSOC);
        if(!$k)throw new ApiException('Pengajuan tidak ditemukan.',404);
        if($k['status']!=='PENDING'||$k['kyc_status']!=='PENDING')throw new ApiException('Pengajuan bukan versi PENDING terbaru.',409);
        if($k['submitted_by']===$a['id'])throw new ApiException('Maker tidak boleh menyetujui/menolak pengajuan sendiri.',403);
        $latest=$pdo->prepare("SELECT MAX(version_no) FROM contact_kyc WHERE contact_id=?");$latest->execute([$k['contact_id']]);if((int)$latest->fetchColumn()!==(int)$k['version_no'])throw new ApiException('Versi pengajuan sudah bukan yang terbaru.',409);
        $pdo->prepare("INSERT INTO contact_kyc_decisions(kyc_id,decision,decided_by,decided_role,reason,ip_address) VALUES(?,?,?,?,?,?)")->execute([$id,$decision,$a['id'],$a['role'],$reason,$_SERVER['REMOTE_ADDR']??null]);
        $st=$decision==='ACC'?'APPROVED':'REJECTED';$pdo->prepare("UPDATE contact_kyc SET status=? WHERE id=?")->execute([$st,$id]);$pdo->prepare("UPDATE contacts SET kyc_status=? WHERE id=?")->execute([$st,$k['contact_id']]);
        $pdo->commit();send_json(true,['kyc_id'=>$id,'status'=>$st],"Pengajuan KYC {$st}.");
    } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function md_save_contact(PDO $pdo, array $req, bool $isCreate): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new ApiException('Endpoint ini hanya mendukung metode POST.', 405);
    }
    $actor      = md_actor($pdo, $req, 'contacts');
    $canFinance = in_array($actor['role'], ['Master', 'Finance'], true); // plafon kredit = kontrol SR-08
    $errors     = [];
    $existing   = [];
    $id         = '';

    $pdo->beginTransaction();

    if (!$isCreate) {
        $id = trim((string)($req['id'] ?? ''));
        if ($id === '') {
            throw new ApiException('ID kontak (id) wajib disertakan.', 400);
        }
        $existing = md_lock_row($pdo, 'contacts', 'id', $id);
        if (!$existing) {
            throw new ApiException("Kontak '{$id}' tidak ditemukan.", 404);
        }
    }

    // $has: pada create semua field dibaca; pada update hanya field yang dikirim (partial update)
    $has = function (string $k) use ($req, $isCreate): bool {
        return $isCreate || array_key_exists($k, $req);
    };

    $in = [];
    if ($has('name')) {
        $in['name'] = md_text($req, 'name', 'Nama kontak', 200, $errors, true);
    }
    if ($has('contact_type')) {
        $in['contact_type'] = md_enum($req, 'contact_type', 'Tipe kontak', ['Customer', 'Vendor', 'Both'], $errors, true);
    }
    if ($has('city')) {
        $in['city'] = md_text($req, 'city', 'Kota', 100, $errors);
    }
    if ($has('address')) {
        $in['address'] = md_text($req, 'address', 'Alamat', 1000, $errors, false, true);
    }
    if ($has('phone')) {
        $in['phone'] = md_text($req, 'phone', 'Telepon', 30, $errors);
        if ($in['phone'] !== null && !preg_match('/^[0-9+()\-\s.]{5,30}$/', $in['phone'])) {
            $errors['phone'] = 'Telepon hanya boleh berisi angka, spasi, +, -, ( ) dan titik (minimal 5 karakter).';
        }
    }
    if ($has('email')) {
        $in['email'] = md_text($req, 'email', 'Email', 150, $errors);
        if ($in['email'] !== null) {
            $in['email'] = mb_strtolower($in['email'], 'UTF-8');
            if (!filter_var($in['email'], FILTER_VALIDATE_EMAIL)) {
                $errors['email'] = 'Format email tidak valid.';
            }
        }
    }
    if ($has('tax_id')) {
        $in['tax_id'] = md_text($req, 'tax_id', 'NPWP', 30, $errors);
        if ($in['tax_id'] !== null) {
            $digits = (string)preg_replace('/\D/', '', $in['tax_id']);
            if (!in_array(strlen($digits), [15, 16], true) || preg_match('/[^0-9.\-\s]/', $in['tax_id'])) {
                $errors['tax_id'] = 'NPWP harus 15 atau 16 digit (titik dan strip diperbolehkan).';
            }
        }
    }
    if ($has('payment_terms')) {
        $terms = md_text($req, 'payment_terms', 'Termin pembayaran', 30, $errors);
        if ($terms === null) {
            $terms = 'NET 14';
        } elseif (!(!$isCreate && strcasecmp($terms, (string)$existing['payment_terms']) === 0)) {
            $match = null; // nilai lama yang tidak baku tetap boleh dipertahankan; nilai baru harus baku
            foreach (MD_PAYMENT_TERMS as $t) {
                if (strcasecmp($t, $terms) === 0) {
                    $match = $t;
                }
            }
            if ($match === null) {
                $errors['payment_terms'] = 'Termin pembayaran harus salah satu dari: ' . implode(', ', MD_PAYMENT_TERMS) . '.';
            } else {
                $terms = $match;
            }
        }
        $in['payment_terms'] = $terms;
    }
    if ($has('credit_limit')) {
        $limit = md_money($req, 'credit_limit', 'Plafon kredit', $errors);
        $in['credit_limit'] = $limit ?? 0.0;
    }
    if (!$isCreate && array_key_exists('is_active', $req)) {
        $in['is_active'] = md_bool($req, 'is_active', 'Status aktif', $errors);
    }
    md_fail_if($errors);

    $changed = $isCreate ? array_keys($in) : md_changed($existing, $in, ['credit_limit']);

    // Duplikat nama + kota (hanya dicek bila nama/kota berubah atau kontak baru)
    if ($isCreate || in_array('name', $changed, true) || in_array('city', $changed, true)) {
        $effName = $in['name'] ?? $existing['name'];
        $effCity = array_key_exists('city', $in) ? $in['city'] : ($existing['city'] ?? null);
        $dup = $pdo->prepare("SELECT id FROM contacts WHERE name = ? AND COALESCE(city, '') = ? AND id <> ? LIMIT 1");
        $dup->execute([$effName, (string)($effCity ?? ''), $id]);
        $dupId = $dup->fetchColumn();
        if ($dupId !== false) {
            $errors['name'] = "Kontak dengan nama dan kota yang sama sudah ada ({$dupId}).";
        }
    }

    // KYC gate: plafon tidak boleh ditetapkan sebelum status APPROVED/LEGACY.
    $effectiveKycStatus = (string)($existing['kyc_status'] ?? 'LEGACY');
    if (!$isCreate && in_array($effectiveKycStatus, ['PENDING','REJECTED'], true)
        && (float)($in['credit_limit'] ?? 0) > 0) {
        throw new ApiException('KYC_NOT_APPROVED: plafon kredit terkunci sampai verifikasi disetujui.', 422,
            ['credit_limit' => 'KYC_NOT_APPROVED: kontak berstatus '.$effectiveKycStatus.'.']);
    }

    // Plafon kredit & termin pembayaran = kontrol SR-08: hanya Master / Finance
    if (!$canFinance) {
        if ($isCreate) {
            if (($in['credit_limit'] ?? 0.0) > 0) {
                $errors['credit_limit'] = 'Hanya peran Master/Finance yang dapat menetapkan plafon kredit (SR-08).';
            }
            if (($in['payment_terms'] ?? 'NET 14') !== 'NET 14') {
                $errors['payment_terms'] = 'Hanya peran Master/Finance yang dapat menetapkan termin pembayaran selain NET 14.';
            }
        } else {
            if (in_array('credit_limit', $changed, true)) {
                $errors['credit_limit'] = 'Hanya peran Master/Finance yang dapat mengubah plafon kredit (SR-08).';
            }
            if (in_array('payment_terms', $changed, true)) {
                $errors['payment_terms'] = 'Hanya peran Master/Finance yang dapat mengubah termin pembayaran.';
            }
        }
    }

    if (!$isCreate) {
        // Tipe kontak tidak boleh menghilangkan peran yang sudah punya transaksi
        if (in_array('contact_type', $changed, true)) {
            $oldType = (string)$existing['contact_type'];
            $newType = (string)$in['contact_type'];
            if (in_array($oldType, ['Customer', 'Both'], true) && $newType === 'Vendor'
                && (md_count($pdo, "SELECT COUNT(*) FROM sales_orders WHERE customer_id = ?", [$id]) > 0
                    || md_count($pdo, "SELECT COUNT(*) FROM invoices WHERE customer_id = ?", [$id]) > 0)) {
                $errors['contact_type'] = 'Tipe tidak dapat diubah: kontak ini sudah memiliki transaksi penjualan (SO/Invoice).';
            }
            if (in_array($oldType, ['Vendor', 'Both'], true) && $newType === 'Customer'
                && (md_count($pdo, "SELECT COUNT(*) FROM purchase_orders WHERE vendor_id = ?", [$id]) > 0
                    || md_count($pdo, "SELECT COUNT(*) FROM vendor_bills WHERE vendor_id = ?", [$id]) > 0)) {
                $errors['contact_type'] = 'Tipe tidak dapat diubah: kontak ini sudah memiliki transaksi pembelian (PO/Vendor Bill).';
            }
        }
        // Pengarsipan ditolak bila masih ada dokumen berjalan / tagihan belum lunas
        if (in_array('is_active', $changed, true) && (int)$in['is_active'] === 0) {
            $why = [];
            if (md_count($pdo, "SELECT COUNT(*) FROM sales_orders WHERE customer_id = ? AND status IN " . MD_OPEN_SO, [$id]) > 0) {
                $why[] = 'masih ada Sales Order berjalan';
            }
            if (md_count($pdo, "SELECT COUNT(*) FROM invoices WHERE customer_id = ? AND status NOT IN ('Paid','Cancelled')", [$id]) > 0) {
                $why[] = 'masih ada invoice belum lunas';
            }
            if (md_count($pdo, "SELECT COUNT(*) FROM purchase_orders WHERE vendor_id = ? AND status IN " . MD_OPEN_PO, [$id]) > 0) {
                $why[] = 'masih ada Purchase Order berjalan';
            }
            if (md_count($pdo, "SELECT COUNT(*) FROM vendor_bills WHERE vendor_id = ? AND status NOT IN ('Paid','Cancelled')", [$id]) > 0) {
                $why[] = 'masih ada vendor bill belum lunas';
            }
            if (!empty($why)) {
                $errors['is_active'] = 'Kontak tidak dapat diarsipkan: ' . implode(', ', $why) . '.';
            }
        }
    }
    md_fail_if($errors);

    // Peringatan non-blokir
    $warnings  = [];
    $effType   = $in['contact_type'] ?? ($existing['contact_type'] ?? '');
    $effLimit  = array_key_exists('credit_limit', $in) ? (float)$in['credit_limit'] : (float)($existing['credit_limit'] ?? 0);
    $effActive = array_key_exists('is_active', $in) ? (int)$in['is_active'] : (int)($existing['is_active'] ?? 1);
    if (!$isCreate && in_array($effType, ['Customer', 'Both'], true) && $effLimit <= 0 && $effActive === 1) {
        $warnings[] = 'Plafon kredit masih Rp0: pelanggan ini belum dapat membuat Sales Order sampai Finance menetapkan plafon (SR-08).';
    }

    if ($isCreate) {
        // Kontak baru wajib mengajukan KYC; plafon selalu Rp0 sampai ACC.
        // Notifikasi plafon yang belum diterapkan sengaja tidak ditampilkan saat pengajuan kontak baru.
        if (empty($_FILES['ktp_file'])) {
            throw new ApiException('Pengajuan KTP wajib untuk kontak baru.', 422, ['ktp_file' => 'File KTP wajib diunggah.']);
        }
        $in['credit_limit'] = 0.0;
        $applicationId = kyc_store_application($pdo, $in, $req, $_FILES, $actor['id']);
        $stageSnap = ['application_id'=>$applicationId,'name'=>$in['name'],'contact_type'=>$in['contact_type'],'status'=>'PENDING'];
        md_audit($pdo, 'contact_kyc_applications', $applicationId, 'INSERT', null, $stageSnap, array_keys($stageSnap), $actor);
        $pdo->commit();
        $GLOBALS['KYC_STAGED_FILES'] = [];
        send_json(true, ['application_id'=>$applicationId,'status'=>'PENDING','contact_id'=>null,'warnings'=>$warnings,'changed'=>array_keys($stageSnap)],
            "Pengajuan kontak berhasil dikirim. Contact ID akan dibuat setelah ACC Finance/Master.", 201);
    }

    // LEGACY wajib mengirim KTP lengkap saat diedit. Perubahan KYC membuat versi baru PENDING.
    $submittedEntityType = strtoupper(trim((string)($req['kyc_entity_type'] ?? '')));
    $hasKycInput = !empty($_FILES['ktp_file'])
        || trim((string)($req['nik'] ?? '')) !== ''
        || trim((string)($req['ktp_name'] ?? '')) !== ''
        || trim((string)($req['ktp_address'] ?? '')) !== ''
        || ($submittedEntityType !== '' && $submittedEntityType !== strtoupper((string)($existing['kyc_entity_type'] ?? '')));
    if (($existing['kyc_status'] ?? 'LEGACY') === 'LEGACY' && !$hasKycInput) {
        throw new ApiException('Kontak LEGACY wajib melampirkan data dan file KTP saat diedit.', 422, ['ktp_file' => 'KYC_REQUIRED: lampirkan KTP lengkap.']);
    }
    if ($hasKycInput) {
        if (empty($_FILES['ktp_file'])) throw new ApiException('Perubahan KYC wajib disertai file KTP baru.', 422, ['ktp_file' => 'File KTP wajib diunggah.']);
        kyc_store_submission($pdo, $id, $req, $_FILES, $actor['id'], false);
        $in['credit_limit'] = 0.0;
        $changed = array_values(array_unique(array_merge($changed, ['credit_limit'])));
    }

    if (empty($changed)) {
        $pdo->rollBack();
        send_json(true, ['record' => md_fetch_contact($pdo, $id), 'warnings' => [], 'changed' => []], 'Tidak ada perubahan data.');
    }

    $changes = array_intersect_key($in, array_flip($changed));
    md_update_row($pdo, 'contacts', 'id', $id, $changes);
    $oldSnap = md_pick($existing, MD_CONTACT_FIELDS);
    md_audit($pdo, 'contacts', $id, 'UPDATE', $oldSnap, array_merge($oldSnap, $changes), $changed, $actor);
    $pdo->commit();
    $GLOBALS['KYC_STAGED_FILES'] = [];
    send_json(true, ['record' => md_fetch_contact($pdo, $id), 'warnings' => $warnings, 'changed' => $changed],
        "Kontak {$id} berhasil diperbarui.");
}

// ----------------------------------------------------------------------------
// PRODUCTS  (create_product / update_product)
// ----------------------------------------------------------------------------
/** Alasan mengapa tipe/satuan SKU tidak boleh diubah lagi (SKU sudah dipakai transaksi/stok). */
function md_product_usage(PDO $pdo, string $sku): array
{
    $checks = [
        ["SELECT COUNT(*) FROM inventory_stock WHERE sku = ? AND (on_hand > 0 OR reserved > 0)", 'stok fisik di gudang'],
        ["SELECT COUNT(*) FROM stock_moves WHERE sku = ?", 'riwayat mutasi stok'],
        ["SELECT COUNT(*) FROM sales_order_lines WHERE sku = ?", 'baris Sales Order'],
        ["SELECT COUNT(*) FROM purchase_orders WHERE sku = ?", 'Purchase Order'],
        ["SELECT COUNT(*) FROM bom_lines WHERE component_sku = ?", 'komponen resep BOM'],
        ["SELECT COUNT(*) FROM bom_headers WHERE finished_sku = ?", 'resep BOM'],
        ["SELECT COUNT(*) FROM manufacturing_orders WHERE finished_sku = ?", 'Manufacturing Order'],
    ];
    $why = [];
    foreach ($checks as $c) {
        if (md_count($pdo, $c[0], [$sku]) > 0) {
            $why[] = $c[1];
        }
    }
    return $why;
}

function md_save_product(PDO $pdo, array $req, bool $isCreate): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new ApiException('Endpoint ini hanya mendukung metode POST.', 405);
    }
    $actor    = md_actor($pdo, $req, 'products');
    $errors   = [];
    $existing = [];

    $sku = strtoupper(trim((string)($req['sku'] ?? '')));
    if ($sku === '') {
        throw new ApiException('SKU wajib diisi.', 422, ['sku' => 'SKU wajib diisi.']);
    }
    if ($isCreate && !preg_match('/^[A-Z0-9][A-Z0-9._-]{1,29}$/', $sku)) {
        throw new ApiException('Format SKU tidak valid.', 422,
            ['sku' => 'SKU 2-30 karakter: huruf kapital, angka, titik, strip atau underscore (contoh: FG-AR-250).']);
    }

    $pdo->beginTransaction();

    if (!$isCreate) {
        $existing = md_lock_row($pdo, 'products', 'sku', $sku);
        if (!$existing) {
            throw new ApiException("Produk '{$sku}' tidak ditemukan.", 404);
        }
    }

    $has = function (string $k) use ($req, $isCreate): bool {
        return $isCreate || array_key_exists($k, $req);
    };

    $in = [];
    if ($has('name')) {
        $in['name'] = md_text($req, 'name', 'Nama produk', 200, $errors, true);
    }
    if ($has('product_type')) {
        $in['product_type'] = md_enum($req, 'product_type', 'Tipe produk', MD_PRODUCT_TYPES, $errors, true);
    }
    if ($has('uom')) {
        $in['uom'] = md_text($req, 'uom', 'Satuan (UoM)', 20, $errors, true);
        if ($in['uom'] !== null && !preg_match('/^[\p{L}0-9 .\/%-]{1,20}$/u', $in['uom'])) {
            $errors['uom'] = 'Satuan hanya boleh berisi huruf, angka, spasi, titik, / atau %.';
        }
    }
    if ($has('standard_cost')) {
        $in['standard_cost'] = md_money($req, 'standard_cost', 'Biaya standar', $errors) ?? 0.0;
    }
    if ($has('sales_price')) {
        $in['sales_price'] = md_money($req, 'sales_price', 'Harga jual', $errors) ?? 0.0;
    }
    if (!$isCreate && array_key_exists('is_active', $req)) {
        $in['is_active'] = md_bool($req, 'is_active', 'Status aktif', $errors);
    }
    md_fail_if($errors);

    $effType  = $in['product_type'] ?? ($existing['product_type'] ?? '');
    $effPrice = array_key_exists('sales_price', $in) ? (float)$in['sales_price'] : (float)($existing['sales_price'] ?? 0);
    $effCost  = array_key_exists('standard_cost', $in) ? (float)$in['standard_cost'] : (float)($existing['standard_cost'] ?? 0);

    // is_saleable adalah kolom VIRTUAL (sales_price > 0): hanya Finished Good yang boleh punya harga jual
    if ($isCreate || array_key_exists('sales_price', $in) || array_key_exists('product_type', $in)) {
        if ($effType !== 'Finished Good' && $effPrice > 0) {
            $errors['sales_price'] = 'Harga jual hanya untuk tipe Finished Good (bahan baku, kemasan dan jasa tidak dijual langsung).';
        }
    }

    $changed = $isCreate ? array_keys($in) : md_changed($existing, $in, ['standard_cost', 'sales_price']);

    if (!$isCreate) {
        foreach (['product_type' => 'Tipe produk', 'uom' => 'Satuan'] as $f => $label) {
            if (in_array($f, $changed, true)) {
                $why = md_product_usage($pdo, $sku);
                if (!empty($why)) {
                    $errors[$f] = "{$label} tidak dapat diubah karena SKU sudah dipakai: " . implode(', ', $why) . '.';
                }
            }
        }
        if (in_array('is_active', $changed, true) && (int)$in['is_active'] === 0) {
            $why = [];
            if (md_count($pdo, "SELECT COUNT(*) FROM inventory_stock WHERE sku = ? AND (on_hand > 0 OR reserved > 0)", [$sku]) > 0) {
                $why[] = 'masih ada stok fisik/reservasi';
            }
            if (md_count($pdo, "SELECT COUNT(*) FROM purchase_orders WHERE sku = ? AND status IN " . MD_OPEN_PO, [$sku]) > 0) {
                $why[] = 'masih ada Purchase Order berjalan';
            }
            if (md_count($pdo, "SELECT COUNT(*) FROM manufacturing_orders WHERE finished_sku = ? AND status IN " . MD_OPEN_WORK, [$sku]) > 0) {
                $why[] = 'masih ada Manufacturing Order berjalan';
            }
            if (md_count($pdo, "SELECT COUNT(*) FROM bom_headers WHERE finished_sku = ? AND is_active = 1", [$sku]) > 0
                || md_count($pdo, "SELECT COUNT(*) FROM bom_lines bl JOIN bom_headers bh ON bh.id = bl.bom_id WHERE bl.component_sku = ? AND bh.is_active = 1", [$sku]) > 0) {
                $why[] = 'masih dipakai resep BOM aktif';
            }
            if (!empty($why)) {
                $errors['is_active'] = 'Produk tidak dapat diarsipkan: ' . implode(', ', $why) . '.';
            }
        }
    }
    md_fail_if($errors);

    // Peringatan non-blokir
    $warnings = [];
    if ($effPrice > 0 && $effPrice < $effCost) {
        $warnings[] = 'Harga jual lebih rendah dari biaya standar (margin negatif).';
    }
    if ($effType === 'Finished Good' && $effPrice <= 0) {
        $warnings[] = 'Harga jual Rp0: SKU ini belum muncul di pilihan produk Sales Order.';
    }
    if (!$isCreate && in_array('standard_cost', $changed, true)
        && md_count($pdo, "SELECT COUNT(*) FROM inventory_stock WHERE sku = ? AND on_hand > 0", [$sku]) > 0) {
        $warnings[] = 'Biaya standar berubah: jurnal persediaan yang sudah diposting tidak ikut berubah.';
    }

    if ($isCreate) {
        try {
            $pdo->prepare("
                INSERT INTO products (sku, name, product_type, uom, standard_cost, sales_price, is_active)
                VALUES (?, ?, ?, ?, ?, ?, 1)
            ")->execute([$sku, $in['name'], $in['product_type'], $in['uom'], $in['standard_cost'], $in['sales_price']]);
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                throw new ApiException("SKU '{$sku}' sudah terdaftar.", 409, ['sku' => "SKU '{$sku}' sudah terdaftar."]);
            }
            throw $e;
        }
        $newSnap = md_pick(array_merge($in, ['is_active' => 1]), MD_PRODUCT_FIELDS);
        md_audit($pdo, 'products', $sku, 'INSERT', null, $newSnap, array_keys($newSnap), $actor);
        $pdo->commit();
        send_json(true, ['record' => md_fetch_product($pdo, $sku), 'warnings' => $warnings, 'changed' => array_keys($newSnap)],
            "Produk {$sku} berhasil dibuat.", 201);
    }

    if (empty($changed)) {
        $pdo->rollBack();
        send_json(true, ['record' => md_fetch_product($pdo, $sku), 'warnings' => [], 'changed' => []], 'Tidak ada perubahan data.');
    }

    $changes = array_intersect_key($in, array_flip($changed));
    md_update_row($pdo, 'products', 'sku', $sku, $changes);
    $oldSnap = md_pick($existing, MD_PRODUCT_FIELDS);
    md_audit($pdo, 'products', $sku, 'UPDATE', $oldSnap, array_merge($oldSnap, $changes), $changed, $actor);
    $pdo->commit();
    send_json(true, ['record' => md_fetch_product($pdo, $sku), 'warnings' => $warnings, 'changed' => $changed],
        "Produk {$sku} berhasil diperbarui.");
}

// ----------------------------------------------------------------------------
// WAREHOUSES  (create_warehouse / update_warehouse)
// ----------------------------------------------------------------------------
function md_save_warehouse(PDO $pdo, array $req, bool $isCreate): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new ApiException('Endpoint ini hanya mendukung metode POST.', 405);
    }
    // Modul 'inventory' + hanya peran Gudang (Master selalu lolos)
    $actor    = md_actor($pdo, $req, 'inventory', ['Warehouse']);
    $errors   = [];
    $existing = [];

    $code = strtoupper(trim((string)($req['code'] ?? '')));
    if ($code === '') {
        throw new ApiException('Kode gudang wajib diisi.', 422, ['code' => 'Kode gudang wajib diisi.']);
    }
    if ($isCreate && (strlen($code) > 20 || !preg_match('/^[A-Z0-9]+(-[A-Z0-9]+)+$/', $code))) {
        throw new ApiException('Format kode gudang tidak valid.', 422,
            ['code' => 'Kode maksimal 20 karakter, huruf kapital/angka dipisah strip (contoh: WH-MDN-FG).']);
    }

    $pdo->beginTransaction();

    if (!$isCreate) {
        $existing = md_lock_row($pdo, 'warehouses', 'code', $code);
        if (!$existing) {
            throw new ApiException("Gudang '{$code}' tidak ditemukan.", 404);
        }
    }

    $has = function (string $k) use ($req, $isCreate): bool {
        return $isCreate || array_key_exists($k, $req);
    };

    $in = [];
    if ($has('name')) {
        $in['name'] = md_text($req, 'name', 'Nama gudang', 100, $errors, true);
    }
    if ($has('location_type')) {
        $in['location_type'] = md_enum($req, 'location_type', 'Tipe lokasi', MD_LOCATION_TYPES, $errors, true);
    }
    if ($has('city')) {
        $in['city'] = md_text($req, 'city', 'Kota', 100, $errors);
    }
    if (!$isCreate && array_key_exists('is_active', $req)) {
        $in['is_active'] = md_bool($req, 'is_active', 'Status aktif', $errors);
    }
    md_fail_if($errors);

    $changed = $isCreate ? array_keys($in) : md_changed($existing, $in);

    if (!$isCreate) {
        $stockQty = md_count($pdo, "SELECT COUNT(*) FROM inventory_stock WHERE warehouse_code = ? AND (on_hand > 0 OR reserved > 0)", [$code]);

        if (in_array('location_type', $changed, true) && $stockQty > 0) {
            $errors['location_type'] = 'Tipe lokasi tidak dapat diubah selama gudang masih menyimpan stok.';
        }
        if (in_array('is_active', $changed, true) && (int)$in['is_active'] === 0) {
            $why = [];
            if ($stockQty > 0) {
                $why[] = 'masih ada stok fisik/reservasi';
            }
            if (md_count($pdo, "SELECT COUNT(*) FROM sales_orders WHERE warehouse_code = ? AND status IN " . MD_OPEN_SO, [$code]) > 0) {
                $why[] = 'masih ada Sales Order berjalan';
            }
            if (md_count($pdo, "SELECT COUNT(*) FROM purchase_orders WHERE warehouse_code = ? AND status IN " . MD_OPEN_PO, [$code]) > 0) {
                $why[] = 'masih ada Purchase Order berjalan';
            }
            if (md_count($pdo, "SELECT COUNT(*) FROM manufacturing_orders WHERE (warehouse_code = ? OR component_warehouse = ?) AND status IN " . MD_OPEN_WORK, [$code, $code]) > 0) {
                $why[] = 'masih ada Manufacturing Order berjalan';
            }
            if (md_count($pdo, "SELECT COUNT(*) FROM internal_transfers WHERE (from_warehouse = ? OR to_warehouse = ?) AND status IN " . MD_OPEN_WORK, [$code, $code]) > 0) {
                $why[] = 'masih ada transfer internal berjalan';
            }
            if (!empty($why)) {
                $errors['is_active'] = 'Gudang tidak dapat diarsipkan: ' . implode(', ', $why) . '.';
            }
        }
    }
    md_fail_if($errors);

    if ($isCreate) {
        try {
            $pdo->prepare("INSERT INTO warehouses (code, name, location_type, city, is_active) VALUES (?, ?, ?, ?, 1)")
                ->execute([$code, $in['name'], $in['location_type'], $in['city']]);
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                throw new ApiException("Kode gudang '{$code}' sudah terdaftar.", 409, ['code' => "Kode gudang '{$code}' sudah terdaftar."]);
            }
            throw $e;
        }
        $newSnap = md_pick(array_merge($in, ['is_active' => 1]), MD_WAREHOUSE_FIELDS);
        md_audit($pdo, 'warehouses', $code, 'INSERT', null, $newSnap, array_keys($newSnap), $actor);
        $pdo->commit();
        send_json(true, ['record' => md_fetch_warehouse($pdo, $code), 'warnings' => [], 'changed' => array_keys($newSnap)],
            "Gudang {$code} berhasil dibuat.", 201);
    }

    if (empty($changed)) {
        $pdo->rollBack();
        send_json(true, ['record' => md_fetch_warehouse($pdo, $code), 'warnings' => [], 'changed' => []], 'Tidak ada perubahan data.');
    }

    $changes = array_intersect_key($in, array_flip($changed));
    md_update_row($pdo, 'warehouses', 'code', $code, $changes);
    $oldSnap = md_pick($existing, MD_WAREHOUSE_FIELDS);
    md_audit($pdo, 'warehouses', $code, 'UPDATE', $oldSnap, array_merge($oldSnap, $changes), $changed, $actor);
    $pdo->commit();
    send_json(true, ['record' => md_fetch_warehouse($pdo, $code), 'warnings' => [], 'changed' => $changed],
        "Gudang {$code} berhasil diperbarui.");
}

// ============================================================================
// EMPLOYEES / ACCESS CONTROL (khusus Master Admin)
// Tabel : users (nama, role, allowed_modules, is_active) + erp_user_credentials (email login, password_hash)
// Aksi  : get_employees | create_employee | update_employee | reset_employee_password | delete_employee
// Aturan: - Semua aksi ini hanya untuk role Master (dicek ulang dari DB, bukan dari kiriman browser).
//         - Modul 'employees' hanya dimiliki Master; role Master selalu mendapat semua modul.
//         - Tidak bisa menonaktifkan / menghapus / menurunkan role akun sendiri dan Master aktif terakhir.
//         - Hapus permanen hanya untuk akun yang belum punya riwayat transaksi/audit; selain itu nonaktifkan.
//         - Perubahan dicatat ke audit_trail (password tidak pernah ditulis ke audit).
// ============================================================================
const EMP_MODULES        = ['crm', 'sales', 'purchase', 'inventory', 'manufacturing', 'accounting', 'dashboard', 'products', 'contacts'];
const EMP_MASTER_MODULES = ['crm', 'sales', 'purchase', 'inventory', 'manufacturing', 'accounting', 'dashboard', 'products', 'contacts', 'employees'];
// [tabel, kolom pengguna] yang dipakai untuk mengecek riwayat sebelum hapus permanen
const EMP_HISTORY_REFS = [
    ['stock_moves', 'actor_id'], ['sales_orders', 'actor_id'], ['purchase_orders', 'actor_id'],
    ['manufacturing_orders', 'actor_id'], ['invoices', 'actor_id'], ['vendor_bills', 'actor_id'],
    ['credit_notes', 'actor_id'], ['internal_transfers', 'actor_id'], ['journal_entries', 'actor_id'],
    ['crm_leads', 'actor_id'], ['crm_opportunities', 'actor_id'], ['crm_quotations', 'actor_id'],
    ['finance_approvals', 'admin_id'], ['audit_trail', 'actor_id'],
];

/** Pelaksana harus Master aktif (dibaca dari DB berdasarkan sesi). */
function emp_actor(PDO $pdo, array $req): array
{
    $st = $pdo->prepare("SELECT id, name, role, is_active FROM users WHERE id = ? LIMIT 1");
    $st->execute([(string)($req['actor_id'] ?? '')]);
    $u = $st->fetch();
    if (!$u || !(int)$u['is_active'] || (string)$u['role'] !== 'Master') {
        throw new ApiException('Akses ditolak: hanya Master Admin yang dapat mengelola karyawan dan hak akses.', 403);
    }
    return ['id' => (string)$u['id'], 'role' => (string)$u['role'], 'name' => (string)$u['name']];
}

function emp_require_post(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new ApiException('Endpoint ini hanya mendukung metode POST.', 405);
    }
}

function emp_select_sql(): string
{
    return "SELECT u.id, u.name, u.role, u.allowed_modules, u.is_active,
                   COALESCE(c.email, u.email) AS email,
                   (c.user_id IS NOT NULL) AS has_login
              FROM users u
              LEFT JOIN erp_user_credentials c ON c.user_id = u.id";
}

function emp_modules_of(array $row): array
{
    if ((string)$row['role'] === 'Master') {
        return EMP_MASTER_MODULES;
    }
    $m = json_decode((string)($row['allowed_modules'] ?? '[]'), true);
    return is_array($m) ? array_values(array_filter($m, 'is_string')) : [];
}

function emp_shape(array $r): array
{
    return [
        'id'              => (string)$r['id'],
        'name'            => (string)$r['name'],
        'email'           => (string)($r['email'] ?? ''),
        'role'            => (string)$r['role'],
        'allowed_modules' => emp_modules_of($r),
        'is_active'       => (int)$r['is_active'],
        'has_login'       => (int)($r['has_login'] ?? 0),
    ];
}

function emp_fetch_one(PDO $pdo, string $id, bool $forUpdate = false): ?array
{
    $st = $pdo->prepare(emp_select_sql() . " WHERE u.id = ?" . ($forUpdate ? " FOR UPDATE" : ""));
    $st->execute([$id]);
    $row = $st->fetch();
    return $row ?: null;
}

function emp_other_active_masters(PDO $pdo, string $excludeId): int
{
    return md_count($pdo, "SELECT COUNT(*) FROM users WHERE role = 'Master' AND is_active = 1 AND id <> ?", [$excludeId]);
}

function emp_email_taken(PDO $pdo, string $email, string $excludeId): bool
{
    return md_count($pdo, "SELECT COUNT(*) FROM erp_user_credentials WHERE email = ? AND user_id <> ?", [$email, $excludeId]) > 0
        || md_count($pdo, "SELECT COUNT(*) FROM users WHERE email = ? AND id <> ?", [$email, $excludeId]) > 0;
}

function emp_next_id(PDO $pdo): string
{
    $max = (int)$pdo->query("SELECT COALESCE(MAX(CAST(SUBSTRING(id, 2) AS UNSIGNED)), 0) FROM users WHERE id REGEXP '^U[0-9]+$'")->fetchColumn();
    return sprintf('U%03d', $max + 1);
}

function emp_check_password(string $pw, string $key, array &$errors): void
{
    if ($pw === '') {
        $errors[$key] = 'Password wajib diisi.';
    } elseif (strlen($pw) < 8) {
        $errors[$key] = 'Password minimal 8 karakter.';
    } elseif (strlen($pw) > 72) {
        $errors[$key] = 'Password maksimal 72 karakter.';
    } elseif (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) {
        $errors[$key] = 'Password harus mengandung huruf dan angka.';
    }
}

/** Validasi daftar modul untuk role non-Master. Mengembalikan daftar kanonik (urutan EMP_MODULES). */
function emp_parse_modules($raw, array &$errors): array
{
    if (!is_array($raw)) {
        $errors['allowed_modules'] = 'Modul akses harus berupa daftar.';
        return [];
    }
    $picked = [];
    foreach ($raw as $m) {
        $m = is_string($m) ? trim($m) : '';
        if (!in_array($m, EMP_MODULES, true)) {
            $errors['allowed_modules'] = "Terdapat modul yang tidak dikenal. Modul 'employees' hanya untuk role Master.";
            return [];
        }
        $picked[$m] = true;
    }
    $out = array_values(array_intersect(EMP_MODULES, array_keys($picked)));
    if (!$out) {
        $errors['allowed_modules'] = 'Pilih minimal satu modul akses.';
    }
    return $out;
}

/** Jumlah data yang masih menunjuk ke pengguna ini (transaksi / persetujuan / audit). */
function emp_history_count(PDO $pdo, string $userId): int
{
    $total = 0;
    foreach (EMP_HISTORY_REFS as [$table, $col]) {
        try {
            $total += md_count($pdo, "SELECT COUNT(*) FROM `{$table}` WHERE `{$col}` = ?", [$userId]);
        } catch (PDOException $e) {
            // tabel opsional (mis. modul CRM belum dimigrasi) dilewati
        }
    }
    return $total;
}

function emp_list(PDO $pdo, array $req): void
{
    emp_actor($pdo, $req);
    $employees = [];
    foreach ($pdo->query(emp_select_sql() . " ORDER BY (u.role = 'Master') DESC, u.id ASC")->fetchAll() as $r) {
        $employees[] = emp_shape($r);
    }
    $roles = [];
    foreach ($pdo->query("SELECT code, name, description, default_modules FROM roles WHERE is_active = 1 ORDER BY (code = 'Master') DESC, code ASC")->fetchAll() as $r) {
        if ($r['code'] === 'Master') {
            $mods = EMP_MASTER_MODULES;
        } else {
            $d = json_decode((string)($r['default_modules'] ?? '[]'), true);
            $mods = array_values(array_intersect(EMP_MODULES, is_array($d) ? $d : []));
            if (in_array('sales', $mods, true) && !in_array('crm', $mods, true)) {
                $mods[] = 'crm'; // konsisten dengan canModule(): izin Sales ikut membuka CRM
                $mods = array_values(array_intersect(EMP_MODULES, $mods));
            }
        }
        $roles[] = ['code' => (string)$r['code'], 'name' => (string)$r['name'],
                    'description' => (string)($r['description'] ?? ''), 'default_modules' => $mods];
    }
    send_json(true, ['employees' => $employees, 'roles' => $roles, 'modules' => EMP_MODULES], 'Data karyawan berhasil dimuat.');
}

function emp_save(PDO $pdo, array $req, bool $isCreate): void
{
    emp_require_post();
    $actor  = emp_actor($pdo, $req);
    $errors = [];
    $id     = '';
    $existing = [];
    $old      = null;

    $pdo->beginTransaction();

    if (!$isCreate) {
        $id = trim((string)($req['id'] ?? ''));
        if ($id === '') {
            throw new ApiException('ID karyawan (id) wajib disertakan.', 400);
        }
        $existing = emp_fetch_one($pdo, $id, true);
        if (!$existing) {
            throw new ApiException("Karyawan '{$id}' tidak ditemukan.", 404);
        }
        $old = emp_shape($existing);
    }

    $has = function (string $k) use ($req, $isCreate): bool {
        return $isCreate || array_key_exists($k, $req);
    };

    $in = [];
    if ($has('name')) {
        $in['name'] = md_text($req, 'name', 'Nama karyawan', 100, $errors, true);
    }
    if ($has('email')) {
        $email = md_text($req, 'email', 'Email', 150, $errors, true);
        if ($email !== null) {
            $email = mb_strtolower($email, 'UTF-8');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors['email'] = 'Format email tidak valid.';
            } elseif (emp_email_taken($pdo, $email, $id)) {
                $errors['email'] = 'Email sudah dipakai karyawan lain.';
            }
        }
        $in['email'] = $email;
    }
    if ($has('role')) {
        $role = md_text($req, 'role', 'Role', 30, $errors, true);
        if ($role !== null && md_count($pdo, "SELECT COUNT(*) FROM roles WHERE code = ? AND is_active = 1", [$role]) === 0) {
            $errors['role'] = 'Role tidak ditemukan atau tidak aktif.';
            $role = null;
        }
        $in['role'] = $role;
    }
    $effRole = (string)($in['role'] ?? ($isCreate ? '' : $existing['role']));

    // Modul akses: Master selalu penuh; role lain dari daftar yang dikirim.
    if ($effRole === 'Master') {
        if ($isCreate || array_key_exists('role', $req) || array_key_exists('allowed_modules', $req)) {
            $in['allowed_modules'] = EMP_MASTER_MODULES;
        }
    } elseif ($effRole !== '') {
        if (array_key_exists('allowed_modules', $req)) {
            $in['allowed_modules'] = emp_parse_modules($req['allowed_modules'], $errors);
        } elseif ($isCreate || (string)$existing['role'] === 'Master') {
            $errors['allowed_modules'] = 'Pilih minimal satu modul akses.';
        }
    }

    if (array_key_exists('is_active', $req)) {
        $in['is_active'] = md_bool($req, 'is_active', 'Status aktif', $errors);
    } elseif ($isCreate) {
        $in['is_active'] = 1;
    }

    $password = '';
    if ($isCreate) {
        $pwRaw    = $req['password'] ?? '';
        $password = is_string($pwRaw) ? $pwRaw : '';
        emp_check_password($password, 'password', $errors);
    } else {
        // Perlindungan agar Master tidak mengunci dirinya / sistem tanpa Master aktif
        $newRole   = (string)($in['role'] ?? $existing['role']);
        $newActive = (int)($in['is_active'] ?? $existing['is_active']);
        if ($id === $actor['id'] && $newRole !== 'Master') {
            $errors['role'] = 'Anda tidak dapat mengubah role akun Anda sendiri dari Master.';
        }
        if ($id === $actor['id'] && $newActive === 0) {
            $errors['is_active'] = 'Anda tidak dapat menonaktifkan akun Anda sendiri.';
        }
        if ((string)$existing['role'] === 'Master' && (int)$existing['is_active'] === 1
            && ($newRole !== 'Master' || $newActive === 0)
            && emp_other_active_masters($pdo, $id) === 0) {
            $errors['role'] = 'Minimal harus ada satu akun Master yang aktif.';
        }
    }
    md_fail_if($errors);

    if ($isCreate) {
        $id = emp_next_id($pdo);
        $pdo->prepare("INSERT INTO users (id, name, role, email, allowed_modules, is_active) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$id, $in['name'], $in['role'], $in['email'], json_encode($in['allowed_modules']), $in['is_active']]);
        $pdo->prepare("INSERT INTO erp_user_credentials (user_id, email, password_hash, is_active) VALUES (?, ?, ?, ?)")
            ->execute([$id, $in['email'], password_hash($password, PASSWORD_DEFAULT), $in['is_active']]);
        $new = emp_shape(emp_fetch_one($pdo, $id));
        md_audit($pdo, 'users', $id, 'INSERT', null, $new, array_keys($new), $actor);
        $pdo->commit();
        send_json(true, ['record' => $new, 'changed' => array_keys($new)], "Karyawan {$new['name']} ({$id}) berhasil ditambahkan.");
    }

    // ---- UPDATE: hanya kolom yang benar-benar berubah ----
    $changed = [];
    foreach ($in as $k => $v) {
        $o = $old[$k] ?? null;
        if ($k === 'allowed_modules') {
            $a = (array)$o;
            $b = (array)$v;
            sort($a);
            sort($b);
            if ($a !== $b) {
                $changed[] = $k;
            }
        } elseif ((string)$o !== (string)$v) {
            $changed[] = $k;
        }
    }
    if (!$changed) {
        $pdo->rollBack();
        send_json(true, ['record' => $old, 'changed' => []], 'Tidak ada perubahan data.');
    }

    $userSet = [];
    foreach (['name', 'role', 'email', 'is_active'] as $col) {
        if (in_array($col, $changed, true)) {
            $userSet[$col] = $in[$col];
        }
    }
    if (in_array('allowed_modules', $changed, true)) {
        $userSet['allowed_modules'] = json_encode($in['allowed_modules']);
    }
    if ($userSet) {
        md_update_row($pdo, 'users', 'id', $id, $userSet);
    }
    $credSet = [];
    foreach (['email', 'is_active'] as $col) {
        if (in_array($col, $changed, true)) {
            $credSet[$col] = $in[$col];
        }
    }
    if ($credSet && (int)$existing['has_login'] === 1) {
        md_update_row($pdo, 'erp_user_credentials', 'user_id', $id, $credSet);
    }

    $new = emp_shape(emp_fetch_one($pdo, $id));
    md_audit($pdo, 'users', $id, 'UPDATE', $old, $new, $changed, $actor);
    $pdo->commit();
    send_json(true, ['record' => $new, 'changed' => $changed], "Karyawan {$new['name']} ({$id}) berhasil diperbarui.");
}

function emp_reset_password(PDO $pdo, array $req): void
{
    emp_require_post();
    $actor = emp_actor($pdo, $req);
    $id = trim((string)($req['id'] ?? ''));
    if ($id === '') {
        throw new ApiException('ID karyawan (id) wajib disertakan.', 400);
    }
    $pwRaw  = $req['new_password'] ?? '';
    $pw     = is_string($pwRaw) ? $pwRaw : '';
    $errors = [];
    emp_check_password($pw, 'new_password', $errors);
    md_fail_if($errors);

    $pdo->beginTransaction();
    $row = emp_fetch_one($pdo, $id, true);
    if (!$row) {
        throw new ApiException("Karyawan '{$id}' tidak ditemukan.", 404);
    }
    $hash = password_hash($pw, PASSWORD_DEFAULT);
    if ((int)$row['has_login'] === 1) {
        md_update_row($pdo, 'erp_user_credentials', 'user_id', $id, ['password_hash' => $hash]);
    } else {
        $email = (string)($row['email'] ?? '');
        if ($email === '') {
            throw new ApiException('Karyawan belum memiliki email login. Isi email lewat Edit terlebih dahulu.', 422, ['email' => 'Email belum diisi.']);
        }
        $pdo->prepare("INSERT INTO erp_user_credentials (user_id, email, password_hash, is_active) VALUES (?, ?, ?, ?)")
            ->execute([$id, $email, $hash, (int)$row['is_active']]);
    }
    // Buka blokir percobaan login gagal untuk email ini (tabel dari migrasi 013)
    if ((string)($row['email'] ?? '') !== '') {
        try {
            $pdo->prepare("DELETE FROM login_attempts WHERE email = ? AND success = 0")->execute([(string)$row['email']]);
        } catch (PDOException $e) {
            // tabel belum ada -> abaikan
        }
    }
    md_audit($pdo, 'users', $id, 'UPDATE', null, ['password' => '(direset oleh Master)'], ['password'], $actor);
    $pdo->commit();
    send_json(true, ['id' => $id], "Password {$row['name']} ({$id}) berhasil direset.");
}

function emp_delete(PDO $pdo, array $req): void
{
    emp_require_post();
    $actor = emp_actor($pdo, $req);
    $id = trim((string)($req['id'] ?? ''));
    if ($id === '') {
        throw new ApiException('ID karyawan (id) wajib disertakan.', 400);
    }

    $pdo->beginTransaction();
    $row = emp_fetch_one($pdo, $id, true);
    if (!$row) {
        throw new ApiException("Karyawan '{$id}' tidak ditemukan.", 404);
    }
    if ($id === $actor['id']) {
        throw new ApiException('Anda tidak dapat menghapus akun Anda sendiri.', 409);
    }
    if ((string)$row['role'] === 'Master' && (int)$row['is_active'] === 1 && emp_other_active_masters($pdo, $id) === 0) {
        throw new ApiException('Master aktif terakhir tidak dapat dihapus.', 409);
    }
    $used = emp_history_count($pdo, $id);
    if ($used > 0) {
        throw new ApiException("Karyawan tidak dapat dihapus karena sudah tercatat pada {$used} data transaksi/audit. Nonaktifkan akun saja agar riwayat tetap utuh.", 409);
    }

    $old = emp_shape($row);
    $pdo->prepare("DELETE FROM erp_user_credentials WHERE user_id = ?")->execute([$id]);
    $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
    md_audit($pdo, 'users', $id, 'DELETE', $old, null, array_keys($old), $actor);
    $pdo->commit();
    send_json(true, ['id' => $id], "Karyawan {$old['name']} ({$id}) berhasil dihapus.");
}

$reqData = get_request_data();
$action  = trim((string)($reqData['action'] ?? $_GET['action'] ?? ''));

// Session identity is authoritative. Never trust a role or actor_id sent by the browser.
function auth_user_response(PDO $pdo, string $userId): array
{
    $st = $pdo->prepare("SELECT id, name, role, allowed_modules, is_active FROM users WHERE id = ? LIMIT 1");
    $st->execute([$userId]);
    $u = $st->fetch();
    if (!$u || !(int)$u['is_active']) {
        $_SESSION = [];
        session_destroy();
        throw new ApiException('Akun tidak ditemukan atau sudah dinonaktifkan.', 401);
    }
    $mods = json_decode((string)($u['allowed_modules'] ?? '[]'), true);
    if (!is_array($mods)) $mods = [];
    if ($u['role'] === 'Master') {
        $mods = ['crm','sales','purchase','inventory','manufacturing','accounting','dashboard','products','contacts','employees'];
    }
    return ['id'=>(string)$u['id'], 'name'=>(string)$u['name'], 'role'=>(string)$u['role'],
            'email'=>(string)($_SESSION['erp_email'] ?? ''), 'allowed_modules'=>array_values($mods)];
}

// ---- Keamanan login: drag captcha + batas percobaan gagal (migrasi 013) ----
const LOGIN_MAX_FAIL_EMAIL = 5;    // maks. gagal per email dalam jendela waktu
const LOGIN_MAX_FAIL_IP    = 20;   // maks. gagal per IP dalam jendela waktu
const LOGIN_WINDOW_MIN     = 15;   // jendela hitung & lama blokir (menit)
const CAPTCHA_TTL_SEC      = 120;  // masa berlaku token captcha
const CAPTCHA_MIN_DRAG_MS  = 350;  // geseran lebih cepat dari ini dianggap bot

function login_client_ip(): string {
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}
function login_failed_count(PDO $pdo, string $column, string $value): int {
    $column = $column === 'ip_address' ? 'ip_address' : 'email';
    $st = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE {$column} = ? AND success = 0
        AND attempted_at >= DATE_SUB(NOW(), INTERVAL " . LOGIN_WINDOW_MIN . " MINUTE)");
    $st->execute([$value]);
    return (int)$st->fetchColumn();
}
function login_log_attempt(PDO $pdo, string $email, bool $ok): void {
    $pdo->prepare("INSERT INTO login_attempts (email, ip_address, success) VALUES (?, ?, ?)")
        ->execute([substr($email, 0, 150), login_client_ip(), $ok ? 1 : 0]);
}

if ($action === 'auth_captcha') {
    $_SESSION['captcha'] = [
        'token' => bin2hex(random_bytes(16)), 'issued_ms' => (int)(microtime(true) * 1000),
        'verified' => false, 'verified_at' => 0,
    ];
    send_json(true, ['token' => $_SESSION['captcha']['token'], 'ttl' => CAPTCHA_TTL_SEC], 'Captcha siap.');
}
if ($action === 'auth_captcha_verify') {
    $c = $_SESSION['captcha'] ?? null;
    $age = (int)(microtime(true) * 1000) - (int)($c['issued_ms'] ?? 0);
    $ok = is_array($c) && empty($c['verified'])
        && hash_equals((string)$c['token'], (string)($reqData['token'] ?? ''))
        && $age <= CAPTCHA_TTL_SEC * 1000 && $age >= CAPTCHA_MIN_DRAG_MS
        && (int)($reqData['duration_ms'] ?? 0) >= CAPTCHA_MIN_DRAG_MS
        && (int)($reqData['moves'] ?? 0) >= 5;
    if (!$ok) {
        unset($_SESSION['captcha']);
        send_json(false, null, 'Verifikasi geser gagal. Silakan coba lagi.', 422);
    }
    $_SESSION['captcha']['verified'] = true;
    $_SESSION['captcha']['verified_at'] = time();
    send_json(true, null, 'Verifikasi berhasil.');
}

// Login/logout/session status are the only public API actions.
if ($action === 'auth_login') {
    $email = strtolower(trim((string)($reqData['email'] ?? '')));
    $password = (string)($reqData['password'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
        send_json(false, null, 'Email atau password tidak sesuai.', 401);
    }
    // Captcha sekali pakai: selalu dibuang setelah dicek, sehingga login gagal => wajib geser ulang.
    $cap = $_SESSION['captcha'] ?? null;
    unset($_SESSION['captcha']);
    $capOk = is_array($cap) && !empty($cap['verified'])
        && hash_equals((string)$cap['token'], (string)($reqData['captcha_token'] ?? ''))
        && (time() - (int)$cap['verified_at']) <= CAPTCHA_TTL_SEC;
    try {
        if (login_failed_count($pdo, 'email', $email) >= LOGIN_MAX_FAIL_EMAIL
            || login_failed_count($pdo, 'ip_address', login_client_ip()) >= LOGIN_MAX_FAIL_IP) {
            send_json(false, null, 'Terlalu banyak percobaan login gagal. Coba lagi dalam ' . LOGIN_WINDOW_MIN . ' menit.', 429);
        }
        if (!$capOk) {
            send_json(false, null, 'Verifikasi geser belum valid. Silakan geser slider terlebih dahulu.', 400);
        }
        $st = $pdo->prepare("SELECT c.user_id, c.password_hash, c.is_active AS credential_active, u.is_active AS user_active
            FROM erp_user_credentials c JOIN users u ON u.id = c.user_id WHERE c.email = ? LIMIT 1");
        $st->execute([$email]);
        $cred = $st->fetch();
        if (!$cred || !(int)$cred['credential_active'] || !(int)$cred['user_active'] || !password_verify($password, $cred['password_hash'])) {
            login_log_attempt($pdo, $email, false);
            usleep(250000);
            send_json(false, null, 'Email atau password tidak sesuai.', 401);
        }
        $pdo->prepare("DELETE FROM login_attempts WHERE (email = ? AND success = 0) OR attempted_at < DATE_SUB(NOW(), INTERVAL 7 DAY)")
            ->execute([$email]);
        login_log_attempt($pdo, $email, true);
        session_regenerate_id(true);
        $_SESSION['erp_user_id'] = (string)$cred['user_id'];
        $_SESSION['erp_email'] = $email;
        $user = auth_user_response($pdo, (string)$cred['user_id']);
        send_json(true, ['user'=>$user], 'Login berhasil.');
    } catch (PDOException $e) {
        send_json(false, null, 'Tabel autentikasi belum disiapkan. Jalankan migration (termasuk 013_login_security.sql) dan setup_auth.php terlebih dahulu.', 500);
    }
}
if ($action === 'auth_logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', $params['secure'], $params['httponly']);
    }
    session_destroy();
    send_json(true, null, 'Logout berhasil.');
}
if ($action === 'auth_me') {
    if (empty($_SESSION['erp_user_id'])) send_json(false, null, 'Sesi login tidak ditemukan.', 401);
    try { send_json(true, ['user'=>auth_user_response($pdo, (string)$_SESSION['erp_user_id'])], 'Sesi aktif.'); }
    catch (ApiException $e) { send_json(false, null, $e->getMessage(), $e->status); }
}
if ($action !== 'auth_login' && empty($_SESSION['erp_user_id'])) {
    send_json(false, null, 'Sesi login berakhir. Silakan login kembali.', 401);
}
if ($action !== 'auth_login' && $action !== 'auth_logout' && $action !== 'auth_me') {
    $reqData['actor_id'] = (string)$_SESSION['erp_user_id'];
    // Server-side module authorization for every API route.
    $moduleByAction = [
        'get_products'=>['products','sales','purchase','manufacturing'],'create_product'=>'products','update_product'=>'products',
        'get_contacts'=>'contacts','create_contact'=>'contacts','update_contact'=>'contacts',
        'get_contact_kyc_queue'=>'contacts','get_contact_kyc_detail'=>'contacts','get_contact_kyc_file'=>'contacts',
        'approve_contact_kyc'=>'contacts','reject_contact_kyc'=>'contacts','get_contact_kyc_history'=>'contacts',
        'get_crm_leads'=>'crm',
        'create_crm_lead'=>'crm',
        'convert_crm_lead'=>'crm',
        'submit_crm_conversion'=>'crm',
        'get_crm_pending_approvals'=>'crm',
        'get_crm_proof'=>'crm',
        'approve_crm_conversion'=>'crm',
        'reject_crm_conversion'=>'crm',
        'get_warehouses'=>['inventory','sales','purchase'],'create_warehouse'=>'inventory','update_warehouse'=>'inventory',
        'get_inventory_stock'=>'inventory','get_product_stock_price'=>'sales',
        'get_sales_orders'=>'sales','get_salesmen'=>'sales','create_sales_order'=>'sales','deliver_sales_order'=>'sales','get_pending_approvals'=>'sales',
        'get_purchase_orders'=>'purchase','create_purchase_order'=>'purchase','receive_po'=>'purchase',
        'execute_mo'=>'manufacturing',
        'get_invoices'=>'accounting','create_invoice'=>'accounting','pay_invoice'=>'accounting','get_payments'=>'accounting',
        'get_payment_accounts'=>'accounting','get_payment_evidence'=>'accounting','request_customer_payment_otp'=>'accounting','get_customer_payment_otps'=>'accounting',
        'get_customer_deposits'=>'accounting','request_payment_reversal_otp'=>'accounting','reverse_customer_payment'=>'accounting',
        'get_coa'=>'accounting','get_journal_entries'=>'accounting','get_trial_balance'=>'accounting',
        'get_invoice_detail'=>'accounting','get_journal_detail'=>'accounting','export_journal'=>'accounting','reverse_journal_entry'=>'accounting',
        'get_dashboard_kpi'=>'dashboard','get_dashboard_analytics'=>'dashboard',
        'get_audit_trail'=>'dashboard','get_issues'=>'dashboard','get_action_items'=>'dashboard',
        'get_finance_pin_status'=>'accounting','update_finance_pin'=>'accounting',
        'get_employees'=>'employees','create_employee'=>'employees','update_employee'=>'employees',
        'reset_employee_password'=>'employees','delete_employee'=>'employees'
    ];
    $st = $pdo->prepare("SELECT role, allowed_modules, is_active FROM users WHERE id = ? LIMIT 1");
    $st->execute([$_SESSION['erp_user_id']]);
    $sessionUser = $st->fetch();
    if (!$sessionUser || !(int)$sessionUser['is_active']) send_json(false, null, 'Akun tidak aktif.', 403);

    // Trial Balance hanya boleh diakses oleh Master dan Finance.
    if ($action === 'get_trial_balance' && !in_array($sessionUser['role'], ['Master', 'Finance'], true)) {
        send_json(false, null, 'Akses ditolak: Trial Balance hanya untuk Master dan Finance.', 403);
    }

        if ($action === 'get_role_dashboard') {
        $allowedDashboardRoles = [
            'Master',
            'Sales',
            'Warehouse',
            'Procurement',
            'Finance',
            'Production'
        ];

        if (!in_array($sessionUser['role'], $allowedDashboardRoles, true)) {
            send_json(false, null, 'Akses dashboard ditolak.', 403);
        }
    }

    $isMasterCRM =
    in_array(
        strtolower(trim((string)$sessionUser['role'])),
        ['master', 'master admin', 'director', 'director / master admin'],
        true
    )
    || strpos(strtolower((string)$sessionUser['role']), 'master') !== false
    || strpos(strtolower((string)$sessionUser['role']), 'director') !== false;

$isFinanceCRM =
    stripos((string)$sessionUser['role'], 'finance') !== false;

$isSalesCRM =
    stripos((string)$sessionUser['role'], 'sales') !== false;

$requiredModule = $moduleByAction[$action] ?? null;

if ($action !== 'get_role_dashboard' && !$isMasterCRM && $requiredModule !== null) {

    $allowed = json_decode(
        (string)($sessionUser['allowed_modules'] ?? '[]'),
        true
    );

    $isCrmAction = in_array($action, [
        'get_crm_leads',
        'create_crm_lead',
        'convert_crm_lead',
        'submit_crm_conversion',
        'get_crm_pending_approvals',
        'get_crm_proof',
        'approve_crm_conversion',
        'reject_crm_conversion'
    ], true);

    $reviewOnlyActions = [
        'get_crm_leads',
        'get_crm_pending_approvals',
        'get_crm_proof',
        'approve_crm_conversion',
        'reject_crm_conversion'
    ];

    // Finance boleh melihat Lead, melihat bukti, dan melakukan review.
    $reviewerAllowed =
        $isCrmAction &&
        $isFinanceCRM &&
        in_array($action, $reviewOnlyActions, true);

    // Finance juga boleh mengajukan konversi.
    $financeSubmitAllowed =
        $action === 'submit_crm_conversion' &&
        $isFinanceCRM;

    // Sales tetap membutuhkan izin CRM atau Sales dari database.
    $crmModuleAllowed =
        $isCrmAction &&
        is_array($allowed) &&
        (
            in_array('crm', $allowed, true) ||
            in_array('sales', $allowed, true)
        );

    $requiredAny = is_array($requiredModule)
        ? $requiredModule
        : [$requiredModule];

    if (
        !$reviewerAllowed &&
        !$financeSubmitAllowed &&
        !$crmModuleAllowed &&
        (
            !is_array($allowed) ||
            count(array_intersect($requiredAny, $allowed)) === 0
        )
    ) {
        send_json(
            false,
            null,
            'Akses ditolak untuk modul ' . implode(' / ', $requiredAny) . '.',
            403
        );
    }

    // Hanya Master Admin dan Finance boleh review serta mengubah keputusan.
    if (
        in_array($action, [
            'approve_crm_conversion',
            'reject_crm_conversion',
            'get_crm_proof',
            'get_crm_pending_approvals'
        ], true) &&
        !$isMasterCRM &&
        !$isFinanceCRM
    ) {
        send_json(
            false,
            null,
            'Aksi ini hanya untuk Master Admin dan Finance.',
            403
        );
    }

    // Pengajuan konversi hanya untuk Master, Finance, atau pengguna
    // yang memang mempunyai izin CRM/Sales.
    if (
        $action === 'submit_crm_conversion' &&
        !$isMasterCRM &&
        !$isFinanceCRM &&
        !$crmModuleAllowed
    ) {
        send_json(
            false,
            null,
            'Akses CRM untuk pengajuan tidak tersedia.',
            403
        );
    }

       if (
        $action === 'create_crm_lead' &&
        !$crmModuleAllowed
    ) {
        send_json(
            false,
            null,
            'Akses CRM untuk membuat Lead tidak tersedia.',
            403
        );
    }
} // Penutup pemeriksaan akses modul CRM
} // Penutup blok autentikasi baris 1275

if (empty($action)) {
    send_json(false, null, 'Parameter "action" wajib disertakan.', 400);
}

// Customer payment workflow: route all payment, OTP, deposit and reversal actions to Accounting V2.
if (in_array($action, ['pay_invoice','get_payments','get_payment_accounts','get_payment_evidence','request_customer_payment_otp','get_customer_payment_otps','get_customer_deposits','request_payment_reversal_otp','reverse_customer_payment','get_invoice_detail','get_journal_detail','export_journal','reverse_journal_entry'], true)) {
    acct_route($pdo, $action, $reqData, $sessionUser ?? null);
}

/** Finance Authorization v2 helpers. Session user is authoritative. */
function fa2_actor(PDO $pdo): array {
    $id=(string)($_SESSION['erp_user_id'] ?? '');
    $st=$pdo->prepare("SELECT id,name,role,is_active FROM users WHERE id=? LIMIT 1"); $st->execute([$id]);
    $u=$st->fetch(PDO::FETCH_ASSOC);
    if(!$u || !(int)$u['is_active']) throw new ApiException('Sesi pengguna tidak valid.',401);
    return ['id'=>(string)$u['id'],'name'=>(string)$u['name'],'role'=>(string)$u['role']];
}
function fa2_require_approver(array $a): void {
    if(!in_array($a['role'],['Finance','Master'],true)) throw new ApiException('Hanya Finance atau Master yang dapat melakukan tindakan ini.',403);
}
function fa2_event(PDO $pdo,int $id,string $type,?string $from,?string $to,array $actor,?string $note=null,array $data=[]): void {
    $pdo->prepare("INSERT INTO fa2_events(request_id,event_type,from_status,to_status,actor_id,event_note,event_data) VALUES(?,?,?,?,?,?,?)")
        ->execute([$id,$type,$from,$to,$actor['id'],$note,$data?json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES):null]);
}
function fa2_request_no(PDO $pdo,int $id): string { return 'FA-'.date('Y').'-'.str_pad((string)$id,6,'0',STR_PAD_LEFT); }
/** Submit a transaction-originated FA2 request without requiring a second manual form. */
function fa2_submit_from_transaction(PDO $pdo, array $actor, string $transactionType, string $documentType, string $partnerId, float $amount, string $reason, array $payload): array {
    if (!in_array($transactionType, ['Sales','Purchase'], true)) throw new ApiException('Tipe transaksi FA2 tidak valid.', 422);
    if (trim($reason)==='') throw new ApiException('Alasan otorisasi wajib diisi.', 422);
    $json=json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if ($json===false) throw new ApiException('Payload transaksi tidak dapat diserialisasi.', 422);
    $hash=hash('sha256',$json);
    // Avoid duplicate pending requests when the client retries the same transaction submission.
    $dupe=$pdo->prepare("SELECT r.id,r.request_no,r.authorization_status,s.processing_status FROM fa2_requests r JOIN fa2_transaction_staging s ON s.request_id=r.id WHERE r.requester_id=? AND r.transaction_type=? AND r.document_type=? AND r.payload_hash=? AND r.authorization_status IN ('Pending','Approved') ORDER BY r.id DESC LIMIT 1");
    $dupe->execute([$actor['id'],$transactionType,$documentType,$hash]);
    $existing=$dupe->fetch(PDO::FETCH_ASSOC);
    if($existing) return ['request_id'=>(int)$existing['id'],'request_no'=>$existing['request_no'],'authorization_status'=>$existing['authorization_status'],'processing_status'=>$existing['processing_status'],'duplicate_submission'=>true];
    $docNo='PENDING-'.strtoupper($documentType).'-'.bin2hex(random_bytes(5));
    $stageType=$transactionType==='Sales'?'SalesOrder':'PurchaseOrder';
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO fa2_requests(request_no,requester_id,transaction_type,document_type,document_no,partner_id,amount,risk_level,request_reason,payload_hash) VALUES(?,?,?,?,?,?,?,?,?,?)")
            ->execute(['TEMP-'.bin2hex(random_bytes(8)),$actor['id'],$transactionType,$documentType,$docNo,$partnerId,$amount,'High',$reason,$hash]);
        $id=(int)$pdo->lastInsertId();
        $requestNo='FA-'.date('Y').'-'.str_pad((string)$id,6,'0',STR_PAD_LEFT);
        $pdo->prepare("UPDATE fa2_requests SET request_no=? WHERE id=?")->execute([$requestNo,$id]);
        $pdo->prepare("INSERT INTO fa2_snapshots(request_id,snapshot_stage,document_type,document_no,created_by,snapshot_json,snapshot_sha256) VALUES(?,'Submission',?,?,?,?,?)")
            ->execute([$id,$documentType,$docNo,$actor['id'],$json,$hash]);
        $snapshotId=(int)$pdo->lastInsertId();
        $pdo->prepare("UPDATE fa2_requests SET submission_snapshot_id=? WHERE id=?")->execute([$snapshotId,$id]);
        $key='FA2-'.$id.'-'.bin2hex(random_bytes(16));
        $pdo->prepare("INSERT INTO fa2_transaction_staging(request_id,transaction_type,idempotency_key,payload_json,payload_sha256,processing_status,created_by) VALUES(?,?,?,?,?,'AwaitingApproval',?)")
            ->execute([$id,$stageType,$key,$json,$hash,$actor['id']]);
        fa2_event($pdo,$id,'Submitted',null,'Pending',$actor,$reason,['origin'=>'transaction_form','staged_transaction_type'=>$stageType]);
        $pdo->commit();
        return ['request_id'=>$id,'request_no'=>$requestNo,'authorization_status'=>'Pending','processing_status'=>'Not Started','staged_transaction_type'=>$stageType];
    } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); throw $e; }
}

function fa2_create(PDO $pdo,array $req): void {
    $a=fa2_actor($pdo);
    $type=trim((string)($req['transaction_type']??'')); $docType=trim((string)($req['document_type']??''));
    $docNo=trim((string)($req['document_no']??'')); $reason=trim((string)($req['request_reason']??''));
    $amount=round((float)($req['amount']??0),2);
    // Security fallback: never trust a client-supplied risk level. Until the Master-managed
    // risk engine is implemented, classify new requests as High (fail-safe, conservative).
    $risk='High';
    $snapshot=$req['snapshot']??null;
    if($type===''||$docType===''||$docNo===''||$reason===''||!is_array($snapshot)) throw new ApiException('Jenis transaksi, jenis dokumen, nomor dokumen, alasan, dan snapshot wajib diisi.',422);
    if(mb_strlen($reason)>1000 || $amount<0) throw new ApiException('Data permintaan tidak valid.',422);
    $json=json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if($json===false) throw new ApiException('Snapshot tidak dapat dibaca.',422);
    $hash=hash('sha256',$json);
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO fa2_requests(request_no,requester_id,transaction_type,document_type,document_no,partner_id,amount,risk_level,request_reason,payload_hash) VALUES(?,?,?,?,?,?,?,?,?,?)")
            ->execute(['TEMP-'.bin2hex(random_bytes(8)),$a['id'],$type,$docType,$docNo,($req['partner_id']??null),$amount,$risk,$reason,$hash]);
        $id=(int)$pdo->lastInsertId(); $no=fa2_request_no($pdo,$id);
        $pdo->prepare("UPDATE fa2_requests SET request_no=? WHERE id=?")->execute([$no,$id]);
        $pdo->prepare("INSERT INTO fa2_snapshots(request_id,snapshot_stage,document_type,document_no,document_created_at,created_by,snapshot_json,snapshot_sha256) VALUES(?,'Submission',?,?,?,?,?,?)")
            ->execute([$id,$docType,$docNo,($req['document_created_at']??null),$a['id'],$json,$hash]);
        $sid=(int)$pdo->lastInsertId();
        $pdo->prepare("UPDATE fa2_requests SET submission_snapshot_id=? WHERE id=?")->execute([$sid,$id]);

        // FA2 SO/PO staging: persist the exact approved payload in migration 018.
        // This deliberately stages only; it does NOT execute business transactions.
        $stageType = null;
        if (in_array(strtolower($type), ['sales','salesorder','sales_order'], true) && in_array(strtolower($docType), ['so','sales order','sales_order'], true)) {
            $stageType = 'SalesOrder';
        } elseif (in_array(strtolower($type), ['purchase','purchaseorder','purchase_order'], true) && in_array(strtolower($docType), ['po','purchase order','purchase_order'], true)) {
            $stageType = 'PurchaseOrder';
        }
        if ($stageType !== null) {
            $idempotencyKey = 'FA2-' . $id . '-' . bin2hex(random_bytes(16));
            $pdo->prepare("INSERT INTO fa2_transaction_staging(request_id,transaction_type,idempotency_key,payload_json,payload_sha256,processing_status,created_by) VALUES(?,?,?,?,?,'AwaitingApproval',?)")
                ->execute([$id,$stageType,$idempotencyKey,$json,$hash,$a['id']]);
        }
        fa2_event($pdo,$id,'Submitted',null,'Pending',$a,$reason,['request_no'=>$no,'risk_level'=>$risk,'staged_transaction_type'=>$stageType]);
        $pdo->commit(); send_json(true,['id'=>$id,'request_no'=>$no,'authorization_status'=>'Pending','risk_level'=>$risk,'staged_transaction_type'=>$stageType],'Permintaan otorisasi berhasil diajukan.');
    } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); throw $e; }
}
function fa2_list(PDO $pdo,array $req): void {
    $a=fa2_actor($pdo); $params=[]; $where='';
    if(!in_array($a['role'],['Finance','Master'],true)) { $where='WHERE r.requester_id=?'; $params[]=$a['id']; }
    if(!empty($req['status'])) { $where.=($where?' AND ':'WHERE ').'r.authorization_status=?'; $params[]=(string)$req['status']; }
    $st=$pdo->prepare("SELECT r.*,u.name AS requester_name,d.decision,d.rejection_reason,au.name AS approver_name,d.decided_at AS decision_time FROM fa2_requests r JOIN users u ON u.id=r.requester_id LEFT JOIN fa2_decisions d ON d.request_id=r.id LEFT JOIN users au ON au.id=d.approver_id $where ORDER BY r.submitted_at DESC LIMIT 500");
    $st->execute($params); send_json(true,$st->fetchAll(PDO::FETCH_ASSOC),'Daftar Finance Authorization berhasil dimuat.');
}
function fa2_detail(PDO $pdo,array $req): void {
    $a=fa2_actor($pdo); $id=(int)($req['request_id']??0);
    $st=$pdo->prepare("SELECT r.*,u.name AS requester_name,d.decision,d.rejection_reason,d.decided_at,au.name AS approver_name FROM fa2_requests r JOIN users u ON u.id=r.requester_id LEFT JOIN fa2_decisions d ON d.request_id=r.id LEFT JOIN users au ON au.id=d.approver_id WHERE r.id=?"); $st->execute([$id]); $r=$st->fetch(PDO::FETCH_ASSOC);
    if(!$r) throw new ApiException('Permintaan tidak ditemukan.',404);
    if(!in_array($a['role'],['Finance','Master'],true) && $r['requester_id']!==$a['id']) throw new ApiException('Akses ditolak.',403);
    $q=$pdo->prepare("SELECT snapshot_stage,document_type,document_no,document_created_at,snapshot_created_at,created_by,snapshot_json,snapshot_sha256 FROM fa2_snapshots WHERE request_id=? ORDER BY id");$q->execute([$id]);$r['snapshots']=$q->fetchAll(PDO::FETCH_ASSOC);
    $q=$pdo->prepare("SELECT e.event_type,e.from_status,e.to_status,e.event_note,e.event_data,e.created_at,u.name AS actor_name FROM fa2_events e LEFT JOIN users u ON u.id=e.actor_id WHERE e.request_id=? ORDER BY e.id");$q->execute([$id]);$r['timeline']=$q->fetchAll(PDO::FETCH_ASSOC);
    send_json(true,$r,'Detail permintaan berhasil dimuat.');
}
function fa2_decide(PDO $pdo,array $req,string $decision): void {
    $a=fa2_actor($pdo); fa2_require_approver($a); $id=(int)($req['request_id']??0); $reason=trim((string)($req['rejection_reason']??''));
    if($decision==='Rejected' && ($reason===''||mb_strlen($reason)>1000)) throw new ApiException('Alasan penolakan wajib diisi (maksimal 1.000 karakter).',422);
    $pdo->beginTransaction();
    try {
        $st=$pdo->prepare("SELECT * FROM fa2_requests WHERE id=? FOR UPDATE");$st->execute([$id]);$r=$st->fetch(PDO::FETCH_ASSOC);
        if(!$r) throw new ApiException('Permintaan tidak ditemukan.',404);
        if($r['requester_id']===$a['id']) throw new ApiException('Requester tidak boleh menyetujui atau menolak permintaannya sendiri.',403);
        if($r['authorization_status']!=='Pending') throw new ApiException('Permintaan bukan berstatus Pending.',409);
        $snap=$pdo->prepare("SELECT snapshot_json FROM fa2_snapshots WHERE request_id=? AND snapshot_stage='Decision'");$snap->execute([$id]);
        if($snap->fetchColumn()!==false) throw new ApiException('Snapshot keputusan sudah tersedia.',409);
        $submission=$pdo->prepare("SELECT snapshot_json,snapshot_sha256 FROM fa2_snapshots WHERE request_id=? AND snapshot_stage='Submission' FOR UPDATE");$submission->execute([$id]);$submissionRow=$submission->fetch(PDO::FETCH_ASSOC);
        if(!$submissionRow) throw new ApiException('Snapshot pengajuan tidak ditemukan.',409);
        $submissionJson=(string)$submissionRow['snapshot_json'];
        $submissionHash=hash('sha256',$submissionJson);
        if(!hash_equals((string)$submissionRow['snapshot_sha256'],$submissionHash) || !hash_equals((string)$r['payload_hash'],$submissionHash)) {
            $pdo->prepare("UPDATE fa2_requests SET authorization_status='Invalidated - Data Changed',invalidated_at=NOW(),invalidated_reason='Hash snapshot pengajuan tidak cocok.' WHERE id=?")
                ->execute([$id]);
            fa2_event($pdo,$id,'Invalidated - Data Changed','Pending','Invalidated - Data Changed',$a,'Hash snapshot pengajuan tidak cocok.');
            $pdo->commit();
            throw new ApiException('Permintaan dibatalkan karena integritas snapshot tidak valid.',409);
        }
        // Decision snapshot records the exact immutable payload plus decision-time metadata.
        // Transaction execution is deliberately not implied here; SO/PO processor integration remains separate.
        $decisionSnapshot=[
            'snapshot_kind'=>'DecisionStage',
            'captured_at'=>date('Y-m-d H:i:s'),
            'request_no'=>$r['request_no'],
            'document_type'=>$r['document_type'],
            'document_no'=>$r['document_no'],
            'decision'=>$decision,
            'approver'=>['id'=>$a['id'],'name'=>$a['name'],'role'=>$a['role']],
            'rejection_reason'=>$decision==='Rejected'?$reason:null,
            'submission_payload'=>$submissionJson
        ];
        $json=json_encode($decisionSnapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        $hash=hash('sha256',$json);
        $pdo->prepare("INSERT INTO fa2_decisions(request_id,approver_id,decision,rejection_reason,payload_hash_at_decision) VALUES(?,?,?,?,?)")
            ->execute([$id,$a['id'],$decision,$decision==='Rejected'?$reason:null,$submissionHash]);
        $pdo->prepare("INSERT INTO fa2_snapshots(request_id,snapshot_stage,document_type,document_no,created_by,snapshot_json,snapshot_sha256) VALUES(?,'Decision',?,?,?,?,?)")
            ->execute([$id,$r['document_type'],$r['document_no'],$a['id'],$json,$hash]);
        $sid=(int)$pdo->lastInsertId();
        $pdo->prepare("UPDATE fa2_requests SET authorization_status=?,decided_at=NOW(),approval_snapshot_id=? WHERE id=? AND authorization_status='Pending'")
            ->execute([$decision,$sid,$id]);
        // Finance approval only authorizes issuance of a one-time transaction token.
        // SO/PO processor MUST NOT run until the requester redeems that token.
        $issuedToken = null;
        if ($decision === 'Approved') {
            $issuedToken = (string)random_int(100000, 999999);
            $tokenHash = password_hash($id . '|' . $issuedToken . '|' . $submissionHash, PASSWORD_DEFAULT);
            $pdo->prepare("UPDATE fa2_transaction_staging SET processing_status='Ready',finance_token_hash=?,finance_token_expires_at=DATE_ADD(NOW(),INTERVAL 15 MINUTE),finance_token_issued_by=?,finance_token_used_at=NULL,finance_token_attempts=0 WHERE request_id=? AND processing_status='AwaitingApproval'")
                ->execute([$tokenHash,$a['id'],$id]);
        } else {
            $pdo->prepare("UPDATE fa2_transaction_staging SET processing_status='Invalidated',finance_token_hash=NULL,finance_token_expires_at=NULL,finance_token_issued_by=NULL WHERE request_id=? AND processing_status='AwaitingApproval'")->execute([$id]);
        }
        fa2_event($pdo,$id,$decision,'Pending',$decision,$a,$decision==='Rejected'?$reason:'Disetujui; token transaksi diterbitkan dan menunggu dimasukkan oleh pemohon.',['approver_role'=>$a['role'],'token_issued'=>$decision==='Approved','token_ttl_minutes'=>$decision==='Approved'?15:null]);
        $pdo->commit();
        if ($decision === 'Approved') {
            send_json(true,['request_id'=>$id,'authorization_status'=>'Approved','approver_name'=>$a['name'],'processing_status'=>'Ready - Waiting Finance Token','finance_token'=>$issuedToken,'token_expires_in'=>900], 'Permintaan disetujui. Sampaikan token 6 digit ini kepada pemohon; transaksi belum dibuat.');
        }
        send_json(true,['request_id'=>$id,'authorization_status'=>'Rejected','approver_name'=>$a['name'],'processing_status'=>'Invalidated'],'Permintaan berhasil ditolak.');
    } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); throw $e; }
}
/** Execute one approved SO/PO staging item. Called after approval commit. */
function fa2_process_approved_request(PDO $pdo, int $requestId, bool $manual=false, bool $requesterToken=false): array {
    $actor=fa2_actor($pdo); if(!$requesterToken) fa2_require_approver($actor);
    $stageId=0; $attemptNo=0; $payloadHash=''; $attemptStarted=false;
    try {
        $pdo->beginTransaction();
        $q=$pdo->prepare("SELECT s.*,r.authorization_status,r.requester_id,r.document_type,r.partner_id,r.amount,r.payload_hash FROM fa2_transaction_staging s JOIN fa2_requests r ON r.id=s.request_id WHERE s.request_id=? FOR UPDATE");
        $q->execute([$requestId]); $st=$q->fetch(PDO::FETCH_ASSOC);
        if(!$st) throw new ApiException('Staging transaksi FA2 tidak ditemukan.',404);
        $stageId=(int)$st['id'];
        if($st['authorization_status']!=='Approved') throw new ApiException('Transaksi belum berstatus Approved.',409);
        if(empty($st['finance_token_used_at'])) throw new ApiException('Token Finance belum digunakan oleh pemohon. Dokumen belum boleh diproses.',409);
        if($requesterToken && (string)$st['requester_id'] !== (string)$actor['id']) throw new ApiException('Hanya pemohon transaksi yang dapat menggunakan token ini.',403);
        $existing=trim((string)($st['result_document_no']??''));
        if($st['processing_status']==='Completed' && $existing!=='') { $pdo->commit(); return ['request_id'=>$requestId,'processing_status'=>'Completed','document_no'=>$existing,'duplicate_execution'=>true]; }
        $payloadHash=(string)$st['payload_sha256'];
        $json=(string)$st['payload_json'];
        $integrityProblem = null;
        if(!hash_equals($payloadHash,hash('sha256',$json)) || !hash_equals((string)$st['payload_hash'],$payloadHash)) {
            $integrityProblem = 'Hash payload staging tidak cocok dengan request FA2.';
        }
        $sub=$pdo->prepare("SELECT snapshot_json,snapshot_sha256 FROM fa2_snapshots WHERE request_id=? AND snapshot_stage='Submission' FOR UPDATE"); $sub->execute([$requestId]); $sr=$sub->fetch(PDO::FETCH_ASSOC);
        if(!$integrityProblem && (!$sr || !hash_equals((string)$sr['snapshot_sha256'],hash('sha256',(string)$sr['snapshot_json'])) || !hash_equals((string)$sr['snapshot_sha256'],$payloadHash))) {
            $integrityProblem = 'Snapshot pengajuan tidak valid atau berbeda dari staging.';
        }
        $dec=$pdo->prepare("SELECT decision,payload_hash_at_decision FROM fa2_decisions WHERE request_id=? FOR UPDATE"); $dec->execute([$requestId]); $dr=$dec->fetch(PDO::FETCH_ASSOC);
        $decisionSnap=$pdo->prepare("SELECT snapshot_json,snapshot_sha256 FROM fa2_snapshots WHERE request_id=? AND snapshot_stage='Decision' FOR UPDATE"); $decisionSnap->execute([$requestId]); $ds=$decisionSnap->fetch(PDO::FETCH_ASSOC);
        if(!$integrityProblem && (!$dr || $dr['decision']!=='Approved' || !hash_equals((string)$dr['payload_hash_at_decision'],$payloadHash))) {
            $integrityProblem = 'Snapshot keputusan tidak cocok dengan payload staging.';
        }
        if(!$integrityProblem && (!$ds || !hash_equals((string)$ds['snapshot_sha256'],hash('sha256',(string)$ds['snapshot_json'])))) {
            $integrityProblem = 'Snapshot keputusan tidak lolos verifikasi integritas.';
        }
        if($integrityProblem !== null) {
            $pdo->prepare("UPDATE fa2_requests SET authorization_status='Invalidated - Data Changed',invalidated_at=NOW(),invalidated_reason=? WHERE id=?")->execute([$integrityProblem,$requestId]);
            $pdo->prepare("UPDATE fa2_transaction_staging SET processing_status='Invalidated',last_error_code='SNAPSHOT_INTEGRITY_FAILED',last_error_message=? WHERE id=?")->execute([$integrityProblem,$stageId]);
            fa2_event($pdo,$requestId,'Invalidated - Data Changed','Approved','Invalidated - Data Changed',$actor,$integrityProblem);
            $pdo->commit();
            throw new ApiException($integrityProblem.' Request diinvalidasi dan tidak akan dicoba ulang.',409);
        }
        if(!in_array($st['processing_status'],['Ready','Processing Failed','Resolved - Ready to Retry','Not Started','Manual Intervention Required'],true)) throw new ApiException('Status staging tidak dapat diproses: '.$st['processing_status'],409);
        $auto=(int)$st['automatic_attempt_count']; $man=(int)$st['manual_attempt_count'];
        if($manual) { if($st['processing_status']!=='Resolved - Ready to Retry') throw new ApiException('Retry manual hanya dapat dilakukan setelah transaksi di-resolve.',409); if($man>=3) { $pdo->prepare("UPDATE fa2_transaction_staging SET processing_status='Manual Intervention Required' WHERE id=?")->execute([$stageId]); $pdo->commit(); throw new ApiException('Batas retry manual (3 kali) telah tercapai; perlu penanganan manual.',409); } $man++; }
        else { if($auto>=3) throw new ApiException('Batas retry otomatis (3 kali) telah tercapai.',409); $auto++; }
        $payload=json_decode($json,true,512,JSON_THROW_ON_ERROR);
        $attemptNo=$auto+$man;
        $pdo->prepare("UPDATE fa2_transaction_staging SET processing_status='Processing',automatic_attempt_count=?,manual_attempt_count=?,last_error_code=NULL,last_error_message=NULL WHERE id=?")->execute([$auto,$man,$stageId]);
        $attemptStarted=true;
        $pdo->prepare("INSERT INTO fa2_transaction_execution_log(staging_id,attempt_no,execution_status,payload_sha256,started_at) VALUES(?,?,'Started',?,NOW())")->execute([$stageId,$attemptNo,$payloadHash]);
        $logId=(int)$pdo->lastInsertId();
        $creator=(string)$st['created_by'];
        if($creator==='') throw new ApiException('Requester staging tidak valid.',409);
        if($st['transaction_type']==='SalesOrder') {
            if(($payload['transaction_type']??'')!=='SalesOrder' || empty($payload['customer_id']) || empty($payload['warehouse_code']) || empty($payload['items']) || !is_array($payload['items'])) throw new ApiException('Payload Sales Order tidak lengkap.',422);
            $customerId=(string)$payload['customer_id']; $wh=(string)$payload['warehouse_code'];
            $salesmanId=trim((string)($payload['salesman_id']??''));
            if($salesmanId!=='') { $sm=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='Sales' AND is_active=1"); $sm->execute([$salesmanId]); if(!$sm->fetchColumn()) throw new ApiException('Salesman pada snapshot FA2 tidak valid atau tidak aktif.',409); }
            if($customerId!==(string)$st['partner_id']) throw new ApiException('Customer pada payload berbeda dari request.',409);
            kyc_assert_contact_approved($pdo,$customerId,'Sales Order');
            $c=$pdo->prepare("SELECT id,name,credit_limit,contact_type,is_active FROM contacts WHERE id=? FOR UPDATE"); $c->execute([$customerId]); $customer=$c->fetch(PDO::FETCH_ASSOC);
            if(!$customer || !(int)$customer['is_active'] || !in_array($customer['contact_type'],['Customer','Both'],true)) throw new ApiException('Customer tidak valid atau tidak aktif.',422);
            $whs=$pdo->prepare("SELECT code FROM warehouses WHERE code=? AND is_active=1"); $whs->execute([$wh]); if(!$whs->fetchColumn()) throw new ApiException('Warehouse tidak ditemukan atau nonaktif.',422);
            $exp=$pdo->prepare("SELECT COALESCE((SELECT SUM(gross_amount-amount_paid) FROM invoices WHERE customer_id=? AND status NOT IN ('Paid','Cancelled')),0)+COALESCE((SELECT SUM(gross_amount) FROM sales_orders WHERE customer_id=? AND status IN ('Confirmed','Sales Order','Partially Delivered')),0) AS exposure"); $exp->execute([$customerId,$customerId]); $exposure=(float)$exp->fetchColumn();
            $net=0.0; $seen=[]; $rows=[]; $prodQ=$pdo->prepare("SELECT sku,name,sales_price,standard_cost,is_saleable,is_active FROM products WHERE sku=? FOR UPDATE"); $stockQ=$pdo->prepare("SELECT on_hand,reserved FROM inventory_stock WHERE sku=? AND warehouse_code=? FOR UPDATE");
            foreach($payload['items'] as $i=>$it) {
                $sku=trim((string)($it['sku']??'')); $qty=(float)($it['qty']??0); $disc=(float)($it['discount_pct']??0); $price=(float)($it['unit_price']??0); $snapCost=(float)($it['standard_cost']??0);
                if($sku==='' || isset($seen[$sku]) || $qty<=0 || $disc<0 || $disc>100 || $price<0) throw new ApiException('Baris SO tidak valid atau SKU duplikat.',422); $seen[$sku]=true;
                $prodQ->execute([$sku]); $prod=$prodQ->fetch(PDO::FETCH_ASSOC); if(!$prod || !(int)$prod['is_active'] || !(int)$prod['is_saleable']) throw new ApiException("Produk {$sku} tidak aktif atau tidak saleable.",422);
                if(abs((float)$prod['sales_price']-$price)>0.005 || abs((float)$prod['standard_cost']-$snapCost)>0.005) throw new ApiException("Harga atau HPP {$sku} berubah sejak approval. Ajukan otorisasi baru.",409);
                $stockQ->execute([$sku,$wh]); $stock=$stockQ->fetch(PDO::FETCH_ASSOC); $available=$stock?(float)$stock['on_hand']-(float)$stock['reserved']:0.0; if($available+0.00001<$qty) throw new ApiException("Stok {$sku} tidak mencukupi saat eksekusi. Tersedia {$available}, diminta {$qty}.",409);
                $netUnit=$price*(1-$disc/100); $below=$snapCost>0 && $netUnit+0.005<$snapCost; if(($disc>10 || $below) && empty($payload['requires_finance_approval'])) throw new ApiException('Pengecualian SR-07 / penjualan di bawah HPP tidak memiliki otorisasi FA2 pada snapshot.',403); $sub=round($qty*$netUnit,2); $net+=$sub;
                $rows[]=['sku'=>$sku,'qty'=>$qty,'discount_pct'=>$disc,'unit_price'=>$price,'standard_cost'=>$snapCost,'subtotal'=>$sub,'below_cost'=>$below];
            }
            $tax=round($net*0.11,2); $gross=$net+$tax; if($exposure+$gross>(float)$customer['credit_limit']) throw new ApiException('Batas kredit pelanggan terlampaui saat eksekusi.',422);
            if(abs($net-(float)($payload['net_total']??-1))>0.02) throw new ApiException('Total SO hasil validasi berbeda dari snapshot.',409);
            $seq=$pdo->query("SELECT next_doc_number('SO') AS n")->fetch(PDO::FETCH_ASSOC); $doc=(string)($seq['n']??''); if($doc==='') throw new ApiException('Nomor Sales Order tidak berhasil dibuat.',500);
            $pdo->prepare("INSERT INTO sales_orders(id,customer_id,warehouse_code,total_amount,tax_amount,gross_amount,status,actor_id,salesman_id,confirmed_at,created_at) VALUES(?,?,?,?,?,?,'Sales Order',?,?,NOW(),NOW())")->execute([$doc,$customerId,$wh,$net,$tax,$gross,$creator,$salesmanId!==''?$salesmanId:null]);
            $line=$pdo->prepare("INSERT INTO sales_order_lines(so_id,sku,qty,qty_delivered,qty_returned,unit_price,discount_pct,subtotal,below_cost_approved,created_at) VALUES(?,?,?,0,0,?,?,?,?,NOW())");
            $reserve=$pdo->prepare("UPDATE inventory_stock SET reserved=reserved+? WHERE sku=? AND warehouse_code=? AND (on_hand-reserved)>=?");
            $move=$pdo->prepare("INSERT INTO stock_moves(move_type,sku,warehouse_code,quantity,unit_cost,source_document,idempotency_key,description,actor_id,created_at) VALUES('Reservation',?,?,?,?,?,?,?,?,NOW())");
            foreach($rows as $r) { $line->execute([$doc,$r['sku'],$r['qty'],$r['unit_price'],$r['discount_pct'],$r['subtotal'],$r['below_cost']?1:0]); $reserve->execute([$r['qty'],$r['sku'],$wh,$r['qty']]); if($reserve->rowCount()!==1) throw new ApiException('Reservasi stok gagal; stok berubah saat proses.',409); $move->execute([$r['sku'],$wh,$r['qty'],$r['standard_cost'],$doc,$doc.':RESERVE:'.$r['sku'],"Reserved {$r['qty']} of {$r['sku']} for {$doc}",$creator]); }
            $pdo->prepare("INSERT INTO audit_trail(table_name,record_id,action,new_state,changed_fields,actor_id,source_document,created_at) VALUES('sales_orders',?,'INSERT',?,?,?, ?,NOW())")->execute([$doc,json_encode(['status'=>'Sales Order','fa2_request_id'=>$requestId,'total_amount'=>$net,'gross_amount'=>$gross,'item_count'=>count($rows)]),json_encode(['status','total_amount','gross_amount','item_count']),$creator,$doc]);
        } elseif($st['transaction_type']==='PurchaseOrder') {
            if(($payload['transaction_type']??'')!=='PurchaseOrder' || empty($payload['vendor_id']) || empty($payload['sku'])) throw new ApiException('Payload Purchase Order tidak lengkap.',422);
            $vendorId=(string)$payload['vendor_id']; $sku=(string)$payload['sku']; $qty=(float)($payload['qty']??0); $price=(float)($payload['unit_price']??0); $wh=(string)($payload['warehouse_code']??'WH-PKU-RAW');
            if($vendorId!==(string)$st['partner_id'] || $qty<=0 || $price<=0) throw new ApiException('Data PO tidak valid atau vendor berbeda dari request.',422);
            kyc_assert_contact_approved($pdo,$vendorId,'Purchase Order');
            $v=$pdo->prepare("SELECT id,contact_type,is_active FROM contacts WHERE id=? FOR UPDATE"); $v->execute([$vendorId]); $vendor=$v->fetch(PDO::FETCH_ASSOC); if(!$vendor || !(int)$vendor['is_active'] || !in_array($vendor['contact_type'],['Vendor','Both'],true)) throw new ApiException('Vendor tidak valid atau tidak aktif.',422);
            $p=$pdo->prepare("SELECT sku,standard_cost,is_active FROM products WHERE sku=? FOR UPDATE"); $p->execute([$sku]); $prod=$p->fetch(PDO::FETCH_ASSOC); if(!$prod || !(int)$prod['is_active'] || (float)$prod['standard_cost']<=0) throw new ApiException('Produk PO tidak aktif atau HPP standar tidak tersedia.',422);
            if(abs((float)$prod['standard_cost']-(float)($payload['standard_cost']??-1))>0.005) throw new ApiException('HPP standar berubah sejak approval. Ajukan otorisasi baru.',409);
            $whs=$pdo->prepare("SELECT code FROM warehouses WHERE code=? AND is_active=1"); $whs->execute([$wh]); if(!$whs->fetchColumn()) throw new ApiException('Warehouse PO tidak ditemukan atau nonaktif.',422);
            $total=round($qty*$price,2); if(abs($total-(float)($payload['net_total']??-1))>0.02) throw new ApiException('Total PO berbeda dari snapshot.',409);
            $seq=$pdo->query("SELECT next_doc_number('PO') AS n")->fetch(PDO::FETCH_ASSOC); $doc=(string)($seq['n']??''); if($doc==='') throw new ApiException('Nomor Purchase Order tidak berhasil dibuat.',500);
            $pdo->prepare("INSERT INTO purchase_orders(id,vendor_id,sku,warehouse_code,qty_ordered,unit_price,status,actor_id,confirmed_at) VALUES(?,?,?,?,?,?,'Purchase Order',?,NOW())")->execute([$doc,$vendorId,$sku,$wh,$qty,$price,$creator]);
            $pdo->prepare("INSERT INTO audit_trail(table_name,record_id,action,new_state,changed_fields,actor_id,source_document,created_at) VALUES('purchase_orders',?,'INSERT',?,?,?, ?,NOW())")->execute([$doc,json_encode(['status'=>'Purchase Order','fa2_request_id'=>$requestId,'qty_ordered'=>$qty,'unit_price'=>$price,'total_amount'=>$total]),json_encode(['status','qty_ordered','unit_price']),$creator,$doc]);
        } else throw new ApiException('Tipe staging tidak didukung.',422);
        $pdo->prepare("UPDATE fa2_transaction_staging SET processing_status='Completed',result_document_no=?,processed_at=NOW(),last_error_code=NULL,last_error_message=NULL WHERE id=?")->execute([$doc,$stageId]);
        $pdo->prepare("INSERT INTO fa2_transaction_execution_log(staging_id,attempt_no,execution_status,payload_sha256,document_no,started_at,finished_at) VALUES(?,?,'Succeeded',?,?,NOW(),NOW())")->execute([$stageId,$attemptNo,$payloadHash,$doc]);
        fa2_event($pdo,$requestId,'Processing Completed','Approved','Approved',$actor,'Dokumen transaksi berhasil dibuat.',['document_no'=>$doc,'manual_retry'=>$manual]);
        $pdo->commit();
        return ['request_id'=>$requestId,'processing_status'=>'Completed','document_no'=>$doc,'attempt_no'=>$attemptNo];
    } catch(Throwable $e) {
        if($pdo->inTransaction()) $pdo->rollBack();
        if($stageId>0 && $attemptStarted) {
            try {
                $pdo->beginTransaction();
                $q=$pdo->prepare("SELECT automatic_attempt_count,manual_attempt_count,processing_status FROM fa2_transaction_staging WHERE id=? FOR UPDATE"); $q->execute([$stageId]); $cur=$q->fetch(PDO::FETCH_ASSOC);
                if($cur && $cur['processing_status']!=='Completed') {
                    // Attempt counters were incremented inside the failed business transaction
                    // and rolled back with it. Increment exactly once here for this failed attempt.
                    $auto=(int)$cur['automatic_attempt_count'] + ($manual ? 0 : 1);
                    $man=(int)$cur['manual_attempt_count'] + ($manual ? 1 : 0);
                    $next=($manual ? 'Manual Intervention Required' : ($auto>=3 ? 'Manual Intervention Required' : 'Processing Failed'));
                    $pdo->prepare("UPDATE fa2_transaction_staging SET automatic_attempt_count=?,manual_attempt_count=?,processing_status=?,last_error_code='PROCESSOR_ERROR',last_error_message=? WHERE id=?")->execute([$auto,$man,$next,mb_substr($e->getMessage(),0,1000),$stageId]);
                    $pdo->prepare("INSERT INTO fa2_transaction_execution_log(staging_id,attempt_no,execution_status,payload_sha256,error_code,error_message,started_at,finished_at) VALUES(?,?,'Failed',?,'PROCESSOR_ERROR',?,NOW(),NOW())")->execute([$stageId,max(1,$attemptNo),$payloadHash,mb_substr($e->getMessage(),0,1000)]);
                    fa2_event($pdo,$requestId,'Processing Failed','Approved',$next,$actor,mb_substr($e->getMessage(),0,1000));
                }
                $pdo->commit();
            } catch(Throwable $logErr) { if($pdo->inTransaction())$pdo->rollBack(); error_log('[FA2 processor log] '.$logErr->getMessage()); }
        }
        throw $e;
    }
}

function fa2_redeem_transaction_token(PDO $pdo,array $req): void {
    $actor=fa2_actor($pdo); $id=(int)($req['request_id']??0); $token=trim((string)($req['finance_token']??''));
    if($id<=0 || preg_match('/^\d{6}$/',$token)!==1) throw new ApiException('Nomor permintaan dan token Finance 6 digit wajib diisi.',422);
    $pdo->beginTransaction();
    try {
        $q=$pdo->prepare("SELECT s.*,r.authorization_status,r.requester_id,r.payload_hash,(s.finance_token_expires_at < NOW()) AS finance_token_expired FROM fa2_transaction_staging s JOIN fa2_requests r ON r.id=s.request_id WHERE r.id=? FOR UPDATE");
        $q->execute([$id]); $st=$q->fetch(PDO::FETCH_ASSOC);
        if(!$st) throw new ApiException('Draft transaksi FA2 tidak ditemukan.',404);
        if((string)$st['requester_id']!==(string)$actor['id']) throw new ApiException('Token hanya dapat digunakan oleh pemohon transaksi.',403);
        if($st['authorization_status']!=='Approved') throw new ApiException('Finance belum menyetujui permintaan ini.',409);
        if(!empty($st['finance_token_used_at'])) throw new ApiException('Token sudah pernah digunakan dan tidak dapat dipakai ulang.',409);
        if(empty($st['finance_token_hash'])) throw new ApiException('Token belum diterbitkan Finance.',409);
        if(empty($st['finance_token_expires_at']) || (int)$st['finance_token_expired']===1) throw new ApiException('Token Finance sudah kedaluwarsa. Hubungi Finance untuk penerbitan ulang.',410);
        if((int)$st['finance_token_attempts']>=5) throw new ApiException('Batas 5 percobaan token tercapai. Hubungi Finance.',429);
        $tokenMatches=password_verify($id.'|'.$token.'|'.(string)$st['payload_hash'],(string)$st['finance_token_hash']);
        if(!$tokenMatches) {
            $pdo->prepare("UPDATE fa2_transaction_staging SET finance_token_attempts=finance_token_attempts+1 WHERE id=?")->execute([(int)$st['id']]);
            fa2_event($pdo,$id,'Finance Token Failed','Approved','Approved',$actor,'Token Finance tidak cocok.');
            $pdo->commit();
            throw new ApiException('Token Finance tidak benar.',422);
        }
        $upd=$pdo->prepare("UPDATE fa2_transaction_staging SET finance_token_used_at=NOW(),finance_token_hash=NULL WHERE id=? AND finance_token_used_at IS NULL");
        $upd->execute([(int)$st['id']]);
        if($upd->rowCount()!==1) throw new ApiException('Token sudah digunakan oleh proses lain.',409);
        fa2_event($pdo,$id,'Finance Token Redeemed','Approved','Approved',$actor,'Token berhasil diverifikasi; transaksi siap diproses.');
        $pdo->commit();
        $result=fa2_process_approved_request($pdo,$id,false,true);
        send_json(true,['request_id'=>$id,'processing'=>$result],'Token valid. Transaksi berhasil diproses.');
    } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); throw $e; }
}

function fa2_resolve_transaction(PDO $pdo,array $req): void {
    $a=fa2_actor($pdo); fa2_require_approver($a); $id=(int)($req['request_id']??0); $notes=trim((string)($req['resolution_notes']??''));
    if($id<=0 || mb_strlen($notes)<20 || mb_strlen($notes)>1000) throw new ApiException('request_id wajib diisi dan catatan penyelesaian harus 20-1.000 karakter.',422);
    $pdo->beginTransaction();
    try {
        $q=$pdo->prepare("SELECT s.id,s.processing_status,r.authorization_status FROM fa2_transaction_staging s JOIN fa2_requests r ON r.id=s.request_id WHERE s.request_id=? FOR UPDATE"); $q->execute([$id]); $r=$q->fetch(PDO::FETCH_ASSOC);
        if(!$r || $r['authorization_status']!=='Approved') throw new ApiException('Request Approved dengan staging tidak ditemukan.',404);
        // Manual resolution is only permitted after the automatic retry budget is exhausted.
        // A transient Processing Failed state during the automatic retry sequence is not resolvable yet.
        $budget=$pdo->prepare("SELECT automatic_attempt_count,manual_attempt_count FROM fa2_transaction_staging WHERE id=? FOR UPDATE");
        $budget->execute([(int)$r['id']]);
        $counts=$budget->fetch(PDO::FETCH_ASSOC) ?: ['automatic_attempt_count'=>0,'manual_attempt_count'=>0];
        if($r['processing_status']!=='Manual Intervention Required' || (int)$counts['automatic_attempt_count']<3) throw new ApiException('Penyelesaian manual hanya tersedia setelah 3 percobaan otomatis gagal.',409);
        if((int)$counts['manual_attempt_count']>=3) throw new ApiException('Batas 3 retry manual telah tercapai; diperlukan penanganan di luar retry.',409);
        $pdo->prepare("UPDATE fa2_transaction_staging SET processing_status='Resolved - Ready to Retry',resolved_by=?,resolved_at=NOW(),resolution_notes=? WHERE id=?")->execute([$a['id'],$notes,(int)$r['id']]);
        fa2_event($pdo,$id,'Resolved - Ready to Retry',$r['processing_status'],'Resolved - Ready to Retry',$a,$notes);
        $pdo->commit(); send_json(true,['request_id'=>$id,'processing_status'=>'Resolved - Ready to Retry','resolved_by'=>$a['name']],'Transaksi berhasil di-resolve dan siap untuk retry manual.');
    } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); throw $e; }
}

function fa2_cancel(PDO $pdo,array $req): void {
    $a=fa2_actor($pdo);$id=(int)($req['request_id']??0);$pdo->beginTransaction();
    try {$st=$pdo->prepare("SELECT * FROM fa2_requests WHERE id=? FOR UPDATE");$st->execute([$id]);$r=$st->fetch(PDO::FETCH_ASSOC);
        if(!$r) throw new ApiException('Permintaan tidak ditemukan.',404);
        if($r['requester_id']!==$a['id']) throw new ApiException('Hanya requester yang dapat membatalkan permintaannya.',403);
        if($r['authorization_status']!=='Pending') throw new ApiException('Hanya permintaan Pending yang dapat dibatalkan.',409);
        $pdo->prepare("UPDATE fa2_requests SET authorization_status='Cancelled',cancelled_at=NOW() WHERE id=?")->execute([$id]);
        fa2_event($pdo,$id,'Cancelled','Pending','Cancelled',$a,'Dibatalkan oleh requester.');$pdo->commit();send_json(true,['request_id'=>$id,'authorization_status'=>'Cancelled'],'Permintaan dibatalkan.');
    } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

try {
    switch ($action) {
        case 'fa2_create_request': fa2_create($pdo,$reqData); break;
        case 'fa2_list_requests': fa2_list($pdo,$reqData); break;
        case 'fa2_get_request': fa2_detail($pdo,$reqData); break;
        case 'fa2_approve_request': fa2_decide($pdo,$reqData,'Approved'); break;
        case 'fa2_reject_request': fa2_decide($pdo,$reqData,'Rejected'); break;
        case 'fa2_redeem_transaction_token': fa2_redeem_transaction_token($pdo,$reqData); break;
        case 'fa2_cancel_request': fa2_cancel($pdo,$reqData); break;
        case 'fa2_retry_transaction':
            $a=fa2_actor($pdo); fa2_require_approver($a);
            $rid=(int)($reqData['request_id']??0); if($rid<=0) throw new ApiException('request_id wajib diisi.',422);
            $result=fa2_process_approved_request($pdo,$rid,true);
            send_json(true,$result,'Retry manual transaksi berhasil.');
            break;
        case 'fa2_resolve_transaction': fa2_resolve_transaction($pdo,$reqData); break;
        case 'get_employees':
            emp_list($pdo, $reqData);
            break;
        case 'create_employee':
            emp_save($pdo, $reqData, true);
            break;
        case 'update_employee':
            emp_save($pdo, $reqData, false);
            break;
        case 'reset_employee_password':
            emp_reset_password($pdo, $reqData);
            break;
        case 'delete_employee':
            emp_delete($pdo, $reqData);
            break;

        // ====================================================================
        // 1. INVENTORY & WAREHOUSE MODULE
        // ====================================================================

        case 'get_products':
            // Mengambil seluruh produk beserta kalkulasi fisik on_hand & reserved
            // include_inactive=1 -> sertakan produk yang diarsipkan (untuk layar Master Data)
            $activeClause = !empty($reqData['include_inactive']) ? '' : 'WHERE p.is_active = 1';
            $sql = "SELECT 
                        p.sku,
                        p.name,
                        p.product_type,
                        p.uom,
                        p.standard_cost,
                        p.sales_price,
                        p.is_saleable,
                        p.is_active,
                        COALESCE(SUM(s.on_hand), 0) AS total_on_hand,
                        COALESCE(SUM(s.reserved), 0) AS total_reserved,
                        COALESCE(SUM(s.on_hand - s.reserved), 0) AS total_available,
                        COALESCE(MAX(s.warehouse_code), 'WH-PKU-FG') AS default_location
                    FROM products p
                    LEFT JOIN inventory_stock s ON s.sku = p.sku
                    {$activeClause}
                    GROUP BY p.sku, p.name, p.product_type, p.uom, p.standard_cost, p.sales_price, p.is_saleable, p.is_active
                    ORDER BY p.product_type DESC, p.sku ASC";
            $stmt = $pdo->query($sql);
            send_json(true, $stmt->fetchAll(), 'Data produk berhasil diambil.');
            break;

        case 'get_bom':
            // Mengambil Master Recipe aktif berdasarkan Finished Good yang dipilih.
            $sku = trim((string)($reqData['sku'] ?? ''));
            if ($sku === '') {
                send_json(false, null, 'SKU Finished Good wajib dipilih.', 400);
            }

            $headerStmt = $pdo->prepare("
                SELECT id, finished_sku, name, output_qty
                FROM bom_headers
                WHERE finished_sku = ? AND is_active = 1
                ORDER BY id DESC
                LIMIT 1
            ");
            $headerStmt->execute([$sku]);
            $header = $headerStmt->fetch(PDO::FETCH_ASSOC);

            if (!$header) {
                send_json(false, null, "Master Recipe aktif untuk SKU {$sku} tidak ditemukan.", 404);
            }

            $lineStmt = $pdo->prepare("
                SELECT
                    bl.component_sku,
                    p.name AS component_name,
                    bl.qty_per_unit,
                    p.uom,
                    p.standard_cost
                FROM bom_lines bl
                INNER JOIN products p ON p.sku = bl.component_sku
                WHERE bl.bom_id = ?
                ORDER BY bl.id ASC
            ");
            $lineStmt->execute([$header['id']]);
            $lines = $lineStmt->fetchAll(PDO::FETCH_ASSOC);

            if (!$lines) {
                send_json(false, null, "Master Recipe untuk SKU {$sku} belum memiliki komponen.", 404);
            }

            send_json(true, [
                'id' => $header['id'],
                'finished_sku' => $header['finished_sku'],
                'name' => $header['name'],
                'output_qty' => (float)$header['output_qty'],
                'lines' => $lines
            ], 'Master Recipe berhasil diambil.');
            break;

        case 'get_inventory_stock':
            // Mengambil ringkasan stok persediaan real-time dari view v_inventory_available
            $sql = "SELECT 
                        id, sku, product_name, warehouse_code, warehouse_name,
                        on_hand, reserved, available, standard_cost, sales_price, stock_value
                    FROM v_inventory_available 
                    ORDER BY sku ASC";
            $stmt = $pdo->query($sql);
            send_json(true, $stmt->fetchAll(), 'Ringkasan stok persediaan berhasil diambil.');
            break;

        case 'get_warehouses':
            // include_inactive=1 -> sertakan gudang yang diarsipkan (untuk layar Master Data)
            $whActive = !empty($reqData['include_inactive']) ? '' : 'WHERE w.is_active = 1';
            $stmt = $pdo->query("SELECT w.code, w.name, w.location_type, w.city, w.is_active,
                                        COALESCE((SELECT SUM(s.on_hand) FROM inventory_stock s WHERE s.warehouse_code = w.code), 0) AS total_on_hand
                                 FROM warehouses w
                                 {$whActive}
                                 ORDER BY w.code ASC");
            send_json(true, $stmt->fetchAll(), 'Data gudang berhasil diambil.');
            break;

        case 'get_product_stock_price':
            // GET ?warehouse_code=WH-PKU-FG
            // Harga jual + stok live per gudang untuk panel Sales Order (SR-04 Negative Stock Guard / SR-09 Available Reduction).
            // Kontrak data (dibaca refreshSOStock() di frontend): satu baris per SKU yang siap jual, dengan
            // sku, name, uom, sales_price, standard_cost, on_hand, reserved, available_stock.
            header('Cache-Control: no-store');
            $whCode = trim((string)($reqData['warehouse_code'] ?? ''));
            if ($whCode === '') {
                send_json(false, null, 'Parameter "warehouse_code" wajib disertakan.', 400);
            }
            $whStmt = $pdo->prepare("SELECT code, name FROM warehouses WHERE code = ? AND is_active = 1");
            $whStmt->execute([$whCode]);
            $wh = $whStmt->fetch();
            if (!$wh) {
                send_json(false, null, "Gudang '{$whCode}' tidak ditemukan atau nonaktif.", 404);
            }

            // LEFT JOIN: SKU siap jual yang belum punya baris stok di gudang ini tetap tampil dengan stok 0
            $stmt = $pdo->prepare("
                SELECT p.sku, p.name, p.product_type, p.uom, p.sales_price, p.standard_cost,
                       COALESCE(s.on_hand, 0)  AS on_hand,
                       COALESCE(s.reserved, 0) AS reserved
                FROM products p
                LEFT JOIN inventory_stock s ON s.sku = p.sku AND s.warehouse_code = ?
                WHERE p.is_active = 1 AND p.is_saleable = 1
                ORDER BY p.sku ASC
            ");
            $stmt->execute([$whCode]);

            $items = [];
            foreach ($stmt->fetchAll() as $r) {
                $onHand   = (float)$r['on_hand'];
                $reserved = (float)$r['reserved'];
                $items[] = [
                    'sku'             => $r['sku'],
                    'name'            => $r['name'],
                    'product_type'    => $r['product_type'],
                    'uom'             => $r['uom'],
                    'sales_price'     => (float)$r['sales_price'],
                    'standard_cost'   => (float)$r['standard_cost'],
                    'on_hand'         => $onHand,
                    'reserved'        => $reserved,
                    'available_stock' => $onHand - $reserved,
                    'warehouse_code'  => $wh['code'],
                    'warehouse_name'  => $wh['name']
                ];
            }
            send_json(true, $items, "Harga & stok live gudang {$wh['code']} berhasil diambil.");
            break;

        // ====================================================================
        // MASTER DATA CRUD (Contacts / Products / Warehouses) - semua POST + JSON body
        // ====================================================================
        case 'create_contact':
            md_save_contact($pdo, $reqData, true);
            break;
        case 'update_contact':
            md_save_contact($pdo, $reqData, false);
            break;
        case 'get_contact_kyc_queue':
            kyc_queue($pdo, $reqData);
            break;
        case 'get_contact_kyc_detail':
            kyc_detail($pdo, $reqData);
            break;
        case 'get_contact_kyc_file':
            kyc_file($pdo, $reqData);
            break;
        case 'approve_contact_kyc':
            kyc_decide($pdo, $reqData, 'ACC');
            break;
        case 'reject_contact_kyc':
            kyc_decide($pdo, $reqData, 'DEC');
            break;
        case 'get_contact_kyc_history':
            $cid = trim((string)($reqData['contact_id'] ?? ''));
            if ($cid === '') throw new ApiException('contact_id wajib.', 400);
            $hs = $pdo->prepare("SELECT k.version_no,k.status,k.submitted_at,k.ktp_name,s.name AS submitted_by_name,s.role AS submitted_by_role,d.decision,d.decided_at,d.decided_role,du.name AS decided_by_name,d.reason FROM contact_kyc k LEFT JOIN users s ON s.id=k.submitted_by LEFT JOIN contact_kyc_decisions d ON d.kyc_id=k.id LEFT JOIN users du ON du.id=d.decided_by WHERE k.contact_id=? ORDER BY k.version_no DESC");
            $hs->execute([$cid]);
            send_json(true, $hs->fetchAll(PDO::FETCH_ASSOC));
            break;
        case 'create_product':
            md_save_product($pdo, $reqData, true);
            break;
        case 'update_product':
            md_save_product($pdo, $reqData, false);
            break;
        case 'create_warehouse':
            md_save_warehouse($pdo, $reqData, true);
            break;
        case 'update_warehouse':
            md_save_warehouse($pdo, $reqData, false);
            break;

        // ====================================================================
        // 2. CONTACTS & MASTER DATA MODULE
        // ====================================================================

        case 'get_contacts':
            // Mengambil kontak; dropdown bertipe hanya memuat LEGACY/APPROVED secara default.
            $typeFilter = $reqData['type'] ?? null;
            $conditions = [];
            $params = [];
            $includeUnverified = false;
            if (($reqData['include_unverified'] ?? '') === '1' || ($reqData['include_unverified'] ?? '') === 1) {
                $reviewActor = md_actor($pdo, $reqData, 'contacts', ['Master','Finance']);
                $includeUnverified = in_array($reviewActor['role'], ['Master','Finance'], true);
            }
            if ($typeFilter) {
                $conditions[] = "(c.contact_type = ? OR c.contact_type = 'Both')";
                $params[] = $typeFilter;
            }
            // Default-deny: semua pemanggil selain Master/Finance yang secara eksplisit
            // meminta include_unverified hanya menerima kontak operasional LEGACY/APPROVED.
            // Master/Finance tetap dapat memakai filter PENDING/REJECTED pada tabel Contacts.
            if (!$includeUnverified) {
                $conditions[] = "c.kyc_status IN ('LEGACY','APPROVED')";
            }
            if (!empty($reqData['kyc_status'])) {
                $allowedKyc = ['LEGACY','PENDING','APPROVED','REJECTED'];
                $requestedKyc = strtoupper(trim((string)$reqData['kyc_status']));
                if (!in_array($requestedKyc, $allowedKyc, true)) throw new ApiException('Filter status verifikasi tidak valid.',422);
                $conditions[] = 'c.kyc_status = ?';
                $params[] = $requestedKyc;
            }
            $whereClause = $conditions ? ('WHERE '.implode(' AND ', $conditions)) : '';

            $sql = "SELECT 
                        c.id,
                        c.name,
                        c.contact_type,
                        c.city,
                        c.credit_limit,
                        c.payment_terms,
                        c.tax_id,
                        c.is_active,
                        c.address,
                        c.phone,
                        c.email,
                        c.updated_at,
                        c.kyc_status,
                        c.kyc_entity_type,
                        COALESCE((SELECT GROUP_CONCAT(CONCAT('v', kh.version_no, ': ', kh.status) ORDER BY kh.version_no DESC SEPARATOR ' | ')
                                  FROM contact_kyc kh WHERE kh.contact_id = c.id), '') AS kyc_history_summary,
                        " . (in_array(($sessionUser['role'] ?? ''), ['Master','Finance'], true)
                            ? "COALESCE((SELECT SUM(cd.amount) FROM customer_deposit_ledger cd WHERE cd.customer_id = c.id), 0)"
                            : "0") . " AS deposit_balance,
                        
                        COALESCE((
                            SELECT SUM(i.gross_amount - i.amount_paid)
                            FROM invoices i
                            WHERE i.customer_id = c.id AND i.status NOT IN ('Paid', 'Cancelled')
                        ), 0) AS unpaid_ar
                    FROM contacts c
                    {$whereClause}
                    ORDER BY c.id ASC";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $contactRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            send_json(true, kyc_enrich_contact_rows($pdo, $contactRows), 'Data kontak berhasil diambil.');
            break;

        // ====================================================================
        // CRM PIPELINE (F-05 / SR-22)
        // ====================================================================
        
        case 'get_crm_leads':
            $stmt = $pdo->query("
                SELECT
                    l.lead_id,
                    l.lead_name,
                    l.contact_id,
                    c.name AS contact_name,
                    l.expected_revenue,
                    l.stage,
                    l.assigned_to,
                    u.name AS assigned_name,
                    o.opportunity_id,
                    a.approval_status,
                    a.proof_filename,
                    a.rejection_reason,
                    a.submitted_by,
                    a.reviewed_by,
                    a.reviewed_at,
                    l.created_at,
                    l.updated_at
                FROM crm_leads l
                LEFT JOIN contacts c ON c.id = l.contact_id
                LEFT JOIN users u ON u.id = l.assigned_to
                LEFT JOIN crm_opportunities o ON o.lead_id = l.lead_id
                LEFT JOIN crm_conversion_approvals a ON a.id = (
                    SELECT MAX(a2.id)
                    FROM crm_conversion_approvals a2
                    WHERE a2.lead_id = l.lead_id
                )
                ORDER BY l.created_at DESC, l.lead_id ASC
            ");

            send_json(true, $stmt->fetchAll(), 'CRM pipeline berhasil diambil.');
            break;


        case 'create_crm_lead':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new ApiException('Endpoint ini hanya mendukung POST.', 405);

            // --- Standar Nama Lead: rapikan otomatis (Title Case, spasi ganda dihapus) ---
            $rawName   = (string)($reqData['lead_name'] ?? '');
            $leadName  = crm_normalize_lead_name($rawName);
            $contactId = trim((string)($reqData['contact_id'] ?? ''));
            kyc_assert_contact_approved($pdo, $contactId, 'Lead/Opportunity');
            $revenue   = (float)($reqData['expected_revenue'] ?? 0);
            $confirmSimilar = filter_var($reqData['confirm_similar'] ?? false, FILTER_VALIDATE_BOOLEAN);

            if ($leadName === '' || !preg_match('/\p{L}/u', $leadName)) {
                throw new ApiException('Nama Lead wajib diisi dan harus mengandung huruf.', 422, ['lead_name' => 'Nama Lead wajib diisi.']);
            }
            if (mb_strlen($leadName, 'UTF-8') < 3 || mb_strlen($leadName, 'UTF-8') > 200) {
                throw new ApiException('Nama Lead harus 3-200 karakter.', 422, ['lead_name' => 'Nama Lead harus 3-200 karakter.']);
            }
            if ($revenue < 0) throw new ApiException('Expected revenue tidak boleh negatif.', 422);

            // --- Lead baru WAJIB terhubung ke Contact (Customer/Both, aktif) ---
            if ($contactId === '') {
                throw new ApiException('Contact wajib dipilih dari daftar Contacts untuk Lead baru.', 422, ['contact_id' => 'Contact wajib dipilih.']);
            }
            $check = $pdo->prepare("SELECT id, name FROM contacts WHERE id = ? AND is_active = 1 AND contact_type IN ('Customer','Both')");
            $check->execute([$contactId]);
            $contactRow = $check->fetch();
            if (!$contactRow) {
                throw new ApiException('Contact pelanggan tidak ditemukan atau tidak aktif.', 422, ['contact_id' => 'Contact tidak valid.']);
            }

            // --- Anti-duplikat 1: nama sama persis (setelah dirapikan) = DIBLOKIR ---
            $dupStmt = $pdo->prepare("SELECT lead_id, lead_name FROM crm_leads WHERE lead_name = CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci LIMIT 1");
            $dupStmt->execute([$leadName]);
            $dup = $dupStmt->fetch();
            if ($dup) {
                throw new ApiException(
                    "Nama Lead \"{$dup['lead_name']}\" sudah dipakai oleh {$dup['lead_id']}. Gunakan nama lain, misalnya tambahkan keterangan seperti \"- Pesanan Event\".",
                    409,
                    ['code' => 'DUPLICATE_LEAD', 'normalized_name' => $leadName, 'existing_lead_id' => $dup['lead_id']]
                );
            }

            // --- Anti-duplikat 2: nama mirip = PERINGATAN, perlu konfirmasi eksplisit ---
            if (!$confirmSimilar) {
                $similar = crm_find_similar_leads($pdo, $leadName);
                if ($similar) {
                    throw new ApiException(
                        'Ditemukan Lead dengan nama yang mirip. Periksa dulu, lalu konfirmasi bila memang ingin tetap menyimpan.',
                        409,
                        ['code' => 'SIMILAR_LEAD', 'normalized_name' => $leadName, 'similar' => $similar]
                    );
                }
            }

            $pdo->beginTransaction();
            try {
                $max = (int)$pdo->query("SELECT COALESCE(MAX(CAST(SUBSTRING(lead_id, 6) AS UNSIGNED)),0) FROM crm_leads WHERE lead_id REGEXP '^LEAD-[0-9]+$'")->fetchColumn();
                $leadId = 'LEAD-' . str_pad((string)($max + 1), 4, '0', STR_PAD_LEFT);
                $ins = $pdo->prepare("INSERT INTO crm_leads (lead_id, lead_name, contact_id, expected_revenue, stage, assigned_to, created_by) VALUES (?,?,?,?, 'New', ?, ?)");
                $actorId = (string)$_SESSION['erp_user_id'];
                try {
                    $ins->execute([$leadId, $leadName, $contactId, $revenue, $actorId, $actorId]);
                } catch (PDOException $e) {
                    // Balapan dua pengguna menyimpan nama yang sama: ditangkap oleh UNIQUE INDEX uq_crm_leads_name.
                    if ((int)($e->errorInfo[1] ?? 0) === 1062 && strpos($e->getMessage(), 'uq_crm_leads_name') !== false) {
                        throw new ApiException(
                            "Nama Lead \"{$leadName}\" baru saja dipakai oleh Lead lain. Gunakan nama lain.",
                            409,
                            ['code' => 'DUPLICATE_LEAD', 'normalized_name' => $leadName]
                        );
                    }
                    throw $e;
                }
                // Audit trail (SR-16): simpan nama asli yang diketik vs nama yang tersimpan.
                $pdo->prepare("INSERT INTO audit_trail (table_name, record_id, action, old_state, new_state, changed_fields, actor_id, source_document, created_at) VALUES ('crm_leads', ?, 'INSERT', NULL, ?, ?, ?, ?, NOW())")
                    ->execute([
                        $leadId,
                        json_encode([
                            'lead_name'         => $leadName,
                            'lead_name_input'   => trim($rawName),
                            'contact_id'        => $contactId,
                            'expected_revenue'  => $revenue,
                            'similar_confirmed' => $confirmSimilar ? 1 : 0,
                        ], JSON_UNESCAPED_UNICODE),
                        json_encode(['lead_name', 'contact_id', 'expected_revenue']),
                        $actorId,
                        $leadId,
                    ]);
                $pdo->commit();
                send_json(true, ['lead_id' => $leadId, 'lead_name' => $leadName, 'contact_id' => $contactId, 'contact_name' => $contactRow['name']], "Lead {$leadId} ({$leadName}) berhasil dibuat.");
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
            break;

        
case 'convert_crm_lead':
    throw new ApiException(
        'Konversi langsung dinonaktifkan. Silakan ajukan konversi dengan bukti pendukung.',
        403
    );
    break;

        case 'submit_crm_conversion': {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new ApiException('Gunakan POST untuk mengajukan konversi.', 405);
            $leadId = trim((string)($_POST['lead_id'] ?? ''));
            if ($leadId === '') throw new ApiException('Lead ID wajib disertakan.', 422);
            if (!isset($_FILES['proof']) || $_FILES['proof']['error'] !== UPLOAD_ERR_OK) throw new ApiException('Pilih file bukti yang valid terlebih dahulu.', 422);
            $file = $_FILES['proof'];
            if ((int)$file['size'] < 1 || (int)$file['size'] > 10 * 1024 * 1024) throw new ApiException('Ukuran file maksimal 10 MB.', 422);
            $finfo = new finfo(FILEINFO_MIME_TYPE); $mime = $finfo->file($file['tmp_name']);
            $extMap = ['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'];
            if (!isset($extMap[$mime])) throw new ApiException('Format bukti harus PDF, JPG, atau PNG.', 422);
            $leadCheck = $pdo->prepare('SELECT lead_id FROM crm_leads WHERE lead_id = ?'); $leadCheck->execute([$leadId]);
            if (!$leadCheck->fetchColumn()) throw new ApiException('Lead tidak ditemukan.', 404);
            $dir = __DIR__ . '/private_uploads/crm_proofs';
            if (!is_dir($dir) && !mkdir($dir, 0750, true)) throw new ApiException('Folder penyimpanan bukti gagal dibuat.', 500);
            $stored = bin2hex(random_bytes(20)) . '.' . $extMap[$mime];
            if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $stored)) throw new ApiException('File bukti gagal disimpan.', 500);
            $pdo->beginTransaction();
            try {
                $q = $pdo->prepare("SELECT id, approval_status FROM crm_conversion_approvals WHERE lead_id = ? ORDER BY id DESC LIMIT 1 FOR UPDATE"); $q->execute([$leadId]); $prev = $q->fetch();
                if ($prev && $prev['approval_status'] === 'approved') throw new ApiException('Lead ini sudah disetujui menjadi Opportunity.', 409);
                $actor = (string)$_SESSION['erp_user_id'];
                $ins = $pdo->prepare("INSERT INTO crm_conversion_approvals (lead_id, proof_file, proof_filename, proof_mime, proof_size, approval_status, submitted_by) VALUES (?,?,?,?,?,'pending',?)");
                $ins->execute([$leadId, $stored, basename((string)$file['name']), $mime, (int)$file['size'], $actor]);
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); @unlink($dir . '/' . $stored); throw $e; }
            send_json(true, ['approval_id'=>(int)$pdo->lastInsertId()], 'Pengajuan konversi berhasil dikirim dan menunggu review.');
            break;
        }

        case 'get_crm_pending_approvals': {
            $st = $pdo->query("SELECT a.id, a.lead_id, l.lead_name, l.expected_revenue, a.proof_filename, a.proof_mime, a.proof_size, a.approval_status, a.submitted_by, a.reviewed_by, a.reviewed_at, a.rejection_reason, a.created_at FROM crm_conversion_approvals a JOIN crm_leads l ON l.lead_id=a.lead_id WHERE a.id=(SELECT MAX(x.id) FROM crm_conversion_approvals x WHERE x.lead_id=a.lead_id) ORDER BY a.created_at DESC");
            send_json(true, $st->fetchAll(), 'Daftar pengajuan konversi berhasil diambil.'); break;
        }

        case 'get_crm_proof': {
            $id = (int)($reqData['approval_id'] ?? 0); if (!$id) throw new ApiException('Approval ID tidak valid.', 422);
            $st = $pdo->prepare('SELECT proof_file, proof_filename, proof_mime FROM crm_conversion_approvals WHERE id=?'); $st->execute([$id]); $r=$st->fetch();
            if (!$r) throw new ApiException('Bukti tidak ditemukan.', 404);
            $path = __DIR__ . '/private_uploads/crm_proofs/' . basename($r['proof_file']);
            if (!is_file($path)) throw new ApiException('File bukti tidak ditemukan di server.', 404);
            send_json(true, ['filename'=>$r['proof_filename'],'mime'=>$r['proof_mime'],'content'=>base64_encode(file_get_contents($path))], 'Bukti berhasil dibuka.'); break;
        }

        case 'approve_crm_conversion':
case 'reject_crm_conversion': {

    $decisionRole = strtolower(
        trim((string)($sessionUser['role'] ?? ''))
    );

    $isDecisionMaster =
        strpos($decisionRole, 'master') !== false ||
        strpos($decisionRole, 'director') !== false;

    $isDecisionFinance =
        strpos($decisionRole, 'finance') !== false;

    if (!$isDecisionMaster && !$isDecisionFinance) {
        throw new ApiException(
            'Hanya Master Admin dan Finance yang dapat memutuskan pengajuan.',
            403
        );
    }
            $id=(int)($reqData['approval_id'] ?? 0); $decision=$action==='approve_crm_conversion'?'approved':'rejected';
            $reason=trim((string)($reqData['reason'] ?? ''));
            if (!$id) throw new ApiException('Approval ID tidak valid.',422);
            if ($decision==='rejected' && $reason==='') throw new ApiException('Alasan Decline wajib diisi.',422);
            $pdo->exec("CREATE TABLE IF NOT EXISTS crm_conversion_approval_history (history_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, approval_id BIGINT UNSIGNED NOT NULL, lead_id VARCHAR(50) NOT NULL, old_status VARCHAR(20) NULL, new_status VARCHAR(20) NOT NULL, reason TEXT NULL, changed_by VARCHAR(100) NOT NULL, changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_crm_hist_approval (approval_id), INDEX idx_crm_hist_lead (lead_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $pdo->beginTransaction();
            try {
                $q=$pdo->prepare('SELECT * FROM crm_conversion_approvals WHERE id=? FOR UPDATE'); $q->execute([$id]); $a=$q->fetch();
                if (!$a) throw new ApiException('Pengajuan tidak ditemukan.',404);
                $lq=$pdo->prepare('SELECT * FROM crm_leads WHERE lead_id=? FOR UPDATE'); $lq->execute([$a['lead_id']]); $lead=$lq->fetch();
                if (!$lead) throw new ApiException('Lead tidak ditemukan.',404);
                $old=$a['approval_status']; $actor=(string)$_SESSION['erp_user_id'];
                $hist=$pdo->prepare('INSERT INTO crm_conversion_approval_history (approval_id,lead_id,old_status,new_status,reason,changed_by) VALUES (?,?,?,?,?,?)');
                $hist->execute([$id,$a['lead_id'],$old,$decision,$reason ?: null,$actor]);
                $up=$pdo->prepare('UPDATE crm_conversion_approvals SET approval_status=?, reviewed_by=?, reviewed_at=NOW(), rejection_reason=? WHERE id=?');
                $up->execute([$decision,$actor,$decision==='rejected'?$reason:null,$id]);
                if ($decision==='approved') {
                    $oq=$pdo->prepare('SELECT opportunity_id FROM crm_opportunities WHERE lead_id=? LIMIT 1 FOR UPDATE'); $oq->execute([$a['lead_id']]); $opp=$oq->fetchColumn();
                    if (!$opp) {
                        $max=(int)$pdo->query("SELECT COALESCE(MAX(CAST(SUBSTRING(opportunity_id,5) AS UNSIGNED)),0) FROM crm_opportunities WHERE opportunity_id REGEXP '^OPP-[0-9]+$'")->fetchColumn();
                        $oppId='OPP-'.str_pad((string)($max+1),4,'0',STR_PAD_LEFT);
                        $ins=$pdo->prepare("INSERT INTO crm_opportunities (opportunity_id,lead_id,contact_id,expected_revenue,stage,created_by) VALUES (?,?,?,?, 'Qualified', ?)");
                        $ins->execute([$oppId,$lead['lead_id'],$lead['contact_id'],$lead['expected_revenue'],$actor]);
                    } else { $pdo->prepare("UPDATE crm_opportunities SET stage='Qualified' WHERE lead_id=?")->execute([$a['lead_id']]); }
                    $pdo->prepare("UPDATE crm_leads SET stage='Qualified' WHERE lead_id=?")->execute([$a['lead_id']]);
                } else {
                    $pdo->prepare("UPDATE crm_opportunities SET stage='Lost' WHERE lead_id=?")->execute([$a['lead_id']]);
                    $pdo->prepare("UPDATE crm_leads SET stage='New' WHERE lead_id=?")->execute([$a['lead_id']]);
                }
                $pdo->commit();
            } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); throw $e; }
            send_json(true, ['status'=>$decision], $decision==='approved'?'Konversi disetujui.':'Konversi ditolak.'); break;
        }


        // ====================================================================
        // 3. SALES & INVOICING MODULE
        // ====================================================================

        case 'get_salesmen':
            // Daftar salesman aktif untuk dropdown Sales Order; hanya role Sales.
            $salesmen = $pdo->query("SELECT id, name FROM users WHERE role = 'Sales' AND is_active = 1 ORDER BY name ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
            send_json(true, ['salesmen' => $salesmen], 'Daftar Salesman aktif berhasil dimuat.');
            break;

        case 'get_sales_orders':
            // Mengambil Sales Orders (Header-Detail) beserta rincian customer & lines
            $sql = "SELECT 
                        so.id,
                        so.customer_id,
                        c.name AS customer_name,
                        c.address AS customer_address,
                        c.city AS customer_city,
                        c.phone AS customer_phone,
                        c.tax_id AS customer_tax_id,
                        c.payment_terms AS customer_payment_terms,
                        so.warehouse_code,
                        COALESCE(w.name, so.warehouse_code) AS warehouse_name,
                        so.total_amount,
                        so.tax_amount,
                        so.gross_amount,
                        so.status,
                        so.actor_id,
                        so.salesman_id,
                        sm.name AS salesman_name,
                        so.confirmed_at,
                        so.created_at,
                        COALESCE((
                            SELECT SUM(i.qty_invoiced)
                            FROM invoices i
                            WHERE i.so_id = so.id AND i.status <> 'Cancelled'
                        ), 0) AS qty_invoiced
                    FROM sales_orders so
                    JOIN contacts c ON c.id = so.customer_id
                    LEFT JOIN warehouses w ON w.code = so.warehouse_code
                    LEFT JOIN users sm ON sm.id = so.salesman_id
                    ORDER BY so.created_at DESC";
            $stmt = $pdo->query($sql);
            $orders = $stmt->fetchAll();

            if (!empty($orders)) {
                $orderIds = array_column($orders, 'id');
                $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
                $linesStmt = $pdo->prepare("
                    SELECT 
                        sol.id,
                        sol.so_id,
                        sol.sku,
                        p.name AS product_name,
                        sol.qty,
                        sol.qty_delivered,
                        sol.qty_returned,
                        sol.unit_price,
                        sol.discount_pct,
                        sol.subtotal
                    FROM sales_order_lines sol
                    JOIN products p ON p.sku = sol.sku
                    WHERE sol.so_id IN ($placeholders)
                    ORDER BY sol.id ASC
                ");
                $linesStmt->execute($orderIds);
                $allLines = $linesStmt->fetchAll();

                $linesByOrder = [];
                foreach ($allLines as $line) {
                    $linesByOrder[$line['so_id']][] = $line;
                }

                foreach ($orders as &$ord) {
                    $lines = $linesByOrder[$ord['id']] ?? [];
                    $ord['lines'] = $lines;
                    $ord['total_items'] = count($lines);
                    $ord['total_qty_ordered'] = (float)array_sum(array_column($lines, 'qty'));
                    $ord['total_qty_delivered'] = (float)array_sum(array_column($lines, 'qty_delivered'));
                    $ord['total_qty_returned'] = (float)array_sum(array_column($lines, 'qty_returned'));

                    if (!empty($lines)) {
                        $summaryParts = array_map(function($l) {
                            return $l['sku'] . ' (' . (float)$l['qty'] . ' pcs)';
                        }, $lines);
                        $ord['items_summary'] = implode(', ', $summaryParts);
                        $ord['sku'] = count($lines) === 1 ? $lines[0]['sku'] : (count($lines) . ' Produk');
                        $ord['product_name'] = count($lines) === 1 ? $lines[0]['product_name'] : (count($lines) . ' Macam Produk');
                        $ord['qty_ordered'] = $ord['total_qty_ordered'];
                        $ord['qty_delivered'] = $ord['total_qty_delivered'];
                    } else {
                        $ord['items_summary'] = '-';
                        $ord['sku'] = '-';
                        $ord['product_name'] = '-';
                        $ord['qty_ordered'] = 0.0;
                        $ord['qty_delivered'] = 0.0;
                    }
                }
                unset($ord);
            }

            send_json(true, $orders, 'Daftar Sales Order berhasil diambil.');
            break;

        case 'create_sales_order':
            // POST: Memvalidasi ketersediaan stok fisik & reservasi multi-item (SR-04 & SR-09)
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                send_json(false, null, 'Endpoint ini hanya mendukung metode POST.', 405);
            }

            $customerId = trim((string)($reqData['customer_id'] ?? ''));
            kyc_assert_contact_approved($pdo, $customerId, 'Sales Order');
            $warehouse  = trim((string)($reqData['warehouse_code'] ?? ''));
            $salesmanId = trim((string)($reqData['salesman_id'] ?? ''));
            if ($customerId === '') {
                send_json(false, null, 'Pelanggan wajib dipilih.', 422);
            }
            if ($warehouse === '') {
                send_json(false, null, 'Lokasi gudang stok wajib dipilih.', 422);
            }
            if ($salesmanId === '') {
                send_json(false, null, 'Salesman wajib dipilih.', 422);
            }
            $salesmanCheck = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'Sales' AND is_active = 1 LIMIT 1");
            $salesmanCheck->execute([$salesmanId]);
            if (!$salesmanCheck->fetchColumn()) {
                send_json(false, null, 'Salesman tidak valid atau akun Sales tidak aktif.', 422);
            }
            $actorId    = trim((string)($reqData['actor_id'] ?? 'U002'));
            $items      = $reqData['items'] ?? [];

            // Dukungan payload string JSON dari multipart form
            if (is_string($items)) {
                $decoded = json_decode($items, true);
                if (is_array($decoded)) {
                    $items = $decoded;
                }
            }

            // Fallback backward-compatibility untuk input item tunggal
            if (empty($items) && !empty($reqData['sku']) && !empty($reqData['qty'])) {
                $items = [[
                    'sku'          => $reqData['sku'],
                    'qty'          => (float)$reqData['qty'],
                    'discount_pct' => (float)($reqData['discount_pct'] ?? 0)
                ]];
            }

            if (empty($customerId)) {
                send_json(false, null, 'Pelanggan (customer_id) wajib dipilih.', 400);
            }

            if (!is_array($items) || count($items) === 0) {
                send_json(false, null, 'Pesanan harus berisi minimal 1 item produk (items array).', 400);
            }

            // Finance PIN/OTP tidak digunakan untuk Sales Order. Otorisasi risiko diproses melalui FA2.
            $requester = null;
            $payloadHash = '';
            $approvalVerified = false;
            $issueData = null;

            // Memulai PDO Atomic Transaction
            $pdo->beginTransaction();
            try {
                // 1. Verifikasi Kontak Pelanggan & Credit Exposure (SR-08)
                $custStmt = $pdo->prepare("SELECT id, name, credit_limit, contact_type, is_active FROM contacts WHERE id = ? FOR UPDATE");
                $custStmt->execute([$customerId]);
                $customer = $custStmt->fetch();

                if (!$customer || !$customer['is_active']) {
                    throw new Exception("Pelanggan '{$customerId}' tidak ditemukan atau nonaktif.");
                }
                if (!in_array($customer['contact_type'], ['Customer', 'Both'])) {
                    throw new Exception("Kontak '{$customerId}' bukan bertipe Pelanggan (Customer).");
                }

                // Kalkulasi exposure kredit saat ini
                $expStmt = $pdo->prepare("
                    SELECT COALESCE((
                        SELECT SUM(gross_amount - amount_paid)
                        FROM invoices
                        WHERE customer_id = ? AND status <> 'Paid' AND status <> 'Cancelled'
                    ), 0) + COALESCE((
                        SELECT SUM(gross_amount)
                        FROM sales_orders
                        WHERE customer_id = ? AND status IN ('Confirmed', 'Sales Order', 'Partially Delivered')
                    ), 0) AS exposure
                ");
                $expStmt->execute([$customerId, $customerId]);
                $currentExposure = (float)($expStmt->fetch()['exposure'] ?? 0.0);

                // 2. Validasi Tiap Baris Item & Cek Ketersediaan Stok Fisik (SR-04 & SR-09)
                $processedItems = [];
                $totalNetAmount = 0.0;
                $usedSkus = [];
                $belowCostLines = [];   // baris dengan harga net < HPP (standard_cost)
                $financeApprovalLines = []; // baris yang memerlukan pengecualian SR-07 dan/atau persetujuan di bawah HPP
                $requiresFinanceApproval = false;

                $prodStmt  = $pdo->prepare("SELECT sku, name, sales_price, standard_cost, is_saleable, is_active FROM products WHERE sku = ?");
                $stockStmt = $pdo->prepare("SELECT on_hand, reserved FROM inventory_stock WHERE sku = ? AND warehouse_code = ? FOR UPDATE");

                foreach ($items as $idx => $item) {
                    $rowNum = $idx + 1;
                    $sku    = trim((string)($item['sku'] ?? ''));
                    $qty    = (float)($item['qty'] ?? 0);
                    $disc   = (float)($item['discount_pct'] ?? 0);

                    if (empty($sku)) {
                        throw new Exception("Baris #{$rowNum}: SKU produk tidak boleh kosong.");
                    }
                    if (in_array($sku, $usedSkus)) {
                        throw new Exception("Baris #{$rowNum}: SKU '{$sku}' dimasukkan lebih dari sekali. Harap gabungkan baris atau pilih produk berbeda.");
                    }
                    $usedSkus[] = $sku;

                    if ($qty <= 0) {
                        throw new Exception("Baris #{$rowNum} ({$sku}): Kuantitas pesanan harus lebih besar dari 0.");
                    }
                    if ($disc < 0 || $disc > 100) {
                        // SR-07 (revisi): diskon bebas 0-100%; harga net di bawah HPP dikendalikan OTP Finance (langkah 3b)
                        throw new Exception("Baris #{$rowNum} ({$sku}): Diskon harus antara 0% dan 100%.");
                    }

                    // Ambil master produk
                    $prodStmt->execute([$sku]);
                    $product = $prodStmt->fetch();
                    if (!$product || !$product['is_active']) {
                        throw new Exception("Baris #{$rowNum}: Produk SKU '{$sku}' tidak ditemukan atau nonaktif.");
                    }
                    if (!$product['is_saleable']) {
                        throw new Exception("Baris #{$rowNum}: SKU '{$sku}' ({$product['name']}) bukan produk barang jadi siap jual (Saleable).");
                    }

                    // Cek ketersediaan stok fisik di gudang (SR-04 & SR-09)
                    $stockStmt->execute([$sku, $warehouse]);
                    $stock = $stockStmt->fetch();
                    $onHand    = $stock ? (float)$stock['on_hand'] : 0.0;
                    $reserved  = $stock ? (float)$stock['reserved'] : 0.0;
                    $available = $onHand - $reserved;

                    if ($available < $qty) {
                        throw new Exception("SR-04 & SR-09 VIOLATION: Stok fisik tidak mencukupi untuk {$sku} ({$product['name']}) di {$warehouse}. Tersedia: {$available} pcs, Diminta: {$qty} pcs.");
                    }

                    $unitPrice    = (float)$product['sales_price'];
                    $standardCost = (float)$product['standard_cost'];
                    $lineSubtotal = round($qty * $unitPrice * (1.0 - ($disc / 100.0)), 2);

                    // Harga net per unit vs HPP (toleransi pembulatan 0,5 sen, sama dengan margin guard di frontend)
                    $netUnit   = $unitPrice * (1.0 - ($disc / 100.0));
                    $belowCost = $standardCost > 0 && ($netUnit + 0.005) < $standardCost;
                    if ($belowCost) {
                        $lossUnit = $standardCost - $netUnit;
                        $belowCostLines[] = [
                            'row'            => $rowNum,
                            'sku'            => $sku,
                            'name'           => $product['name'],
                            'qty'            => $qty,
                            'discount_pct'   => $disc,
                            'unit_price'     => round($unitPrice, 2),
                            'net_unit_price' => round($netUnit, 2),
                            'standard_cost'  => round($standardCost, 2),
                            'loss_per_unit'  => round($lossUnit, 2),
                            'loss_total'     => round($lossUnit * $qty, 2)
                        ];
                    }
                    // SR-07: diskon normal maksimal 10%. Pengecualian di atas 10%
                    // tidak ditolak di frontend/API, tetapi wajib melalui FA2 sebelum SO dibuat.
                    if ($disc > 10 || $belowCost) {
                        $requiresFinanceApproval = true;
                        $financeApprovalLines[] = [
                            'row' => $rowNum, 'sku' => $sku, 'name' => $product['name'],
                            'qty' => $qty, 'discount_pct' => $disc,
                            'unit_price' => round($unitPrice, 2),
                            'net_unit_price' => round($netUnit, 2),
                            'standard_cost' => round($standardCost, 2),
                            'below_cost' => $belowCost,
                            'approval_flags' => array_values(array_filter([
                                $disc > 10 ? 'SR-07_DISCOUNT_EXCEPTION' : null,
                                $belowCost ? 'BELOW_STANDARD_COST' : null
                            ]))
                        ];
                    }

                    $totalNetAmount += $lineSubtotal;
                    $processedItems[] = [
                        'sku'            => $sku,
                        'name'           => $product['name'],
                        'qty'            => $qty,
                        'unit_price'     => $unitPrice,
                        'net_unit_price' => round($netUnit, 2),
                        'standard_cost'  => $standardCost,
                        'discount_pct'   => $disc,
                        'subtotal'       => $lineSubtotal,
                        'below_cost'     => $belowCost
                    ];
                }

                // 3. Kalkulasi Pajak PPN 11% & Validasi Batas Kredit (SR-08 & SR-14)
                $taxAmount   = round($totalNetAmount * 0.11, 2);
                $grossAmount = $totalNetAmount + $taxAmount;
                $creditLimit = (float)$customer['credit_limit'];

                if (($currentExposure + $grossAmount) > $creditLimit) {
                    throw new Exception("SR-08 VIOLATION: Batas kredit pelanggan terlampaui. Limit: Rp " . number_format($creditLimit, 0, ',', '.') . ", Exposure Saat Ini: Rp " . number_format($currentExposure, 0, ',', '.') . ", Order Baru: Rp " . number_format($grossAmount, 0, ',', '.') . ".");
                }

                // 3b. Penjualan di bawah HPP wajib OTP Finance dinamis (terikat ke payload order ini, TTL 15 menit)
                $totalMarginLoss = 0.0;
                foreach ($belowCostLines as $bl) {
                    $totalMarginLoss += $bl['loss_total'];
                }
                $approvalSig = $belowCostLines ? fa_lines_signature($belowCostLines) : '';
                if ($requiresFinanceApproval && !$approvalVerified) {
                    $requester   = $requester ?: md_actor($pdo, $reqData, 'sales');
                    $payloadHash = fa_payload_hash($requester['id'], $customerId, $warehouse, $items);
                    $snapItems = [];
                    foreach ($processedItems as $pi) {
                        $snapItems[] = [
                            'sku' => $pi['sku'], 'name' => $pi['name'], 'qty' => $pi['qty'],
                            'discount_pct' => $pi['discount_pct'], 'unit_price' => round($pi['unit_price'], 2),
                            'net_unit_price' => $pi['net_unit_price'], 'standard_cost' => round($pi['standard_cost'], 2),
                            'below_cost' => $pi['below_cost']
                        ];
                    }
                    $issueData = [
                        'actor'     => ['id' => $requester['id'], 'name' => $requester['name']],
                        'customer'  => ['id' => (string)$customer['id'], 'name' => (string)$customer['name']],
                        'warehouse' => $warehouse,
                        'salesman_id' => $salesmanId,
                        'hash'      => $payloadHash,
                        'items'     => $snapItems,
                        'lines'     => $belowCostLines,
                        'approval_lines' => $financeApprovalLines,
                        'requires_finance_approval' => true,
                        'signature' => $approvalSig,
                        'total_loss' => round($totalMarginLoss, 2),
                        'net_total'  => round($totalNetAmount, 2)
                    ];
                    // OTP diterbitkan SETELAH rollback (di catch) - baris approval harus ter-commit walau order dibatalkan
                    throw new FinanceOtpException('', 'issue_needed');
                }

                // 4. Generate Nomor Dokumen Sales Order Baru (next_doc_number / Fallback)
                $soId = null;
                try {
                    $seqStmt = $pdo->query("SELECT next_doc_number('SO') AS so_id");
                    $soId = $seqStmt->fetch()['so_id'] ?? null;
                } catch (\Throwable $e) {
                    $soId = null;
                }

                if (!$soId) {
                    $fStmt = $pdo->query("SELECT COALESCE(MAX(CAST(SUBSTRING(id, 3) AS UNSIGNED)), 0) + 1 AS next_num FROM sales_orders WHERE id LIKE 'SO%' FOR UPDATE");
                    $nextNum = (int)($fStmt->fetch()['next_num'] ?? 1);
                    $soId = sprintf('SO%05d', $nextNum);
                }

                // 5. Insert Header Dokumen ke sales_orders
                $insHeaderStmt = $pdo->prepare("
                    INSERT INTO sales_orders 
                        (id, customer_id, warehouse_code, total_amount, tax_amount, gross_amount, status, actor_id, salesman_id, confirmed_at, created_at)
                    VALUES 
                        (?, ?, ?, ?, ?, ?, 'Sales Order', ?, ?, NOW(), NOW())
                ");
                $insHeaderStmt->execute([
                    $soId,
                    $customerId,
                    $warehouse,
                    $totalNetAmount,
                    $taxAmount,
                    $grossAmount,
                    $actorId,
                    $salesmanId
                ]);

                // Tidak ada Finance PIN/OTP pada jalur SO; transaksi berisiko sudah dialihkan ke FA2 sebelum pembuatan dokumen.
                $approvalRow = null;

                // 6. Insert Order Lines, Reservasi Stok Fisik, dan Catat Stock Move Per Item
                $insLineStmt = $pdo->prepare("
                    INSERT INTO sales_order_lines 
                        (so_id, sku, qty, qty_delivered, qty_returned, unit_price, discount_pct, subtotal, below_cost_approved, created_at)
                    VALUES 
                        (?, ?, ?, 0.00, 0.00, ?, ?, ?, ?, NOW())
                ");

                $updStockStmt = $pdo->prepare("
                    UPDATE inventory_stock 
                    SET reserved = reserved + ? 
                    WHERE sku = ? AND warehouse_code = ?
                ");

                $insMoveStmt = $pdo->prepare("
                    INSERT INTO stock_moves 
                        (move_type, sku, warehouse_code, quantity, unit_cost, source_document, idempotency_key, description, actor_id, created_at)
                    VALUES 
                        ('Reservation', ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                ");

                foreach ($processedItems as $item) {
                    // Simpan baris rincian (Detail)
                    $insLineStmt->execute([
                        $soId,
                        $item['sku'],
                        $item['qty'],
                        $item['unit_price'],
                        $item['discount_pct'],
                        $item['subtotal'],
                        $item['below_cost'] ? 1 : 0
                    ]);

                    // Reservasi stok di tabel inventory_stock (SR-09)
                    $updStockStmt->execute([
                        $item['qty'],
                        $item['sku'],
                        $warehouse
                    ]);

                    // Buku besar mutasi stok dengan kunci idempoten unik (SR-16 & SR-21)
                    $idemKey = $soId . ':RESERVE:' . $item['sku'];
                    $insMoveStmt->execute([
                        $item['sku'],
                        $warehouse,
                        $item['qty'],
                        $item['standard_cost'],
                        $soId,
                        $idemKey,
                        "Reserved {$item['qty']} of {$item['sku']} for {$soId}",
                        $actorId
                    ]);
                }

                // 7. Catat Audit Trail Sistem (SR-16)
                $auditStmt = $pdo->prepare("
                    INSERT INTO audit_trail 
                        (table_name, record_id, action, old_state, new_state, changed_fields, actor_id, source_document, created_at)
                    VALUES 
                        ('sales_orders', ?, 'INSERT', NULL, ?, ?, ?, ?, NOW())
                ");
                $auditStmt->execute([
                    $soId,
                    json_encode([
                        'status'       => 'Sales Order',
                        'item_count'   => count($processedItems),
                        'total_amount' => $totalNetAmount,
                        'gross_amount' => $grossAmount,
                        'below_cost_lines'    => count($belowCostLines),
                        'finance_approval_id' => $approvalRow ? $approvalRow['token_id'] : null
                    ]),
                    json_encode(['status', 'item_count', 'total_amount', 'gross_amount']),
                    $actorId,
                    $soId
                ]);

                // Audit trail persetujuan OTP Finance (pemohon, penerima OTP, pelanggan, selisih margin) - satu transaksi dengan SO
                if ($approvalRow) {
                    fa_audit_approval($pdo, $approvalRow, $requester, $soId,
                        ['id' => (string)$customer['id'], 'name' => (string)$customer['name']],
                        $belowCostLines, $totalMarginLoss, $totalNetAmount);
                }

                // Commit Transaksi Atomik
                $pdo->commit();

                send_json(true, [
                    'so_id'        => $soId,
                    'item_count'   => count($processedItems),
                    'total_amount' => $totalNetAmount,
                    'tax_amount'   => $taxAmount,
                    'gross_amount' => $grossAmount,
                    'below_cost_lines'    => count($belowCostLines),
                    'finance_approval_id' => $approvalRow ? $approvalRow['token_id'] : null
                ], "Sales Order {$soId} berhasil dibuat dengan " . count($processedItems) . " item produk dan stok telah direservasi (SR-04 & SR-09).", 201);

            } catch (FinanceOtpException $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                if ($e->reason === 'issue_needed' && $issueData !== null) {
                    $actor = fa2_actor($pdo);
                    $requestReason = trim((string)($reqData['authorization_reason'] ?? $reqData['request_reason'] ?? ''));
                    if (mb_strlen($requestReason) < 10 || mb_strlen($requestReason) > 1000) {
                        throw new ApiException('Pengecualian SR-07 / penjualan di bawah HPP memerlukan alasan FA2 minimal 10 dan maksimal 1.000 karakter.', 422);
                    }
                    $payload = [
                        'schema_version'=>1, 'transaction_type'=>'SalesOrder',
                        'customer_id'=>$customerId, 'warehouse_code'=>$warehouse,
                        'salesman_id'=>$issueData['salesman_id'],
                        'items'=>$issueData['items'], 'below_cost_lines'=>$issueData['lines'],
                        'approval_lines'=>$issueData['approval_lines'],
                        'requires_finance_approval'=>true,
                        'net_total'=>$issueData['net_total'], 'total_margin_loss'=>$issueData['total_loss'],
                        'request_reason'=>$requestReason
                    ];
                    $fa = fa2_submit_from_transaction($pdo,$actor,'Sales','SO',(string)$customerId,(float)$issueData['net_total'],$requestReason,$payload);
                    send_json(true,$fa,'Transaksi di bawah HPP ditahan. Permintaan Finance Authorization berhasil diajukan.',202);
                }
                fa_send_otp_response($e);
            } catch (\Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            error_log('[create_sales_order] ' . $e->getMessage() . ' @ line ' . $e->getLine());
            send_json(false, null, $e->getMessage() . ' (api.php:' . $e->getLine() . ')', 400);
}
            break;

        case 'get_pending_approvals':
            // GET: OTP aktif untuk Finance/Master. SATU-SATUNYA endpoint yang menampilkan OTP.
            // Pemohon tidak dapat melihat OTP order miliknya sendiri (segregation of duties).
            $fin = md_actor($pdo, $reqData, 'accounting', ['Finance', 'Master']);
            fa_expire_stale($pdo);
            $apSt = $pdo->prepare("SELECT *, GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), expires_at)) AS ttl
                FROM finance_approvals
                WHERE status = 'PENDING' AND expires_at >= NOW() AND admin_id <> ?
                ORDER BY created_at ASC LIMIT 50");
            $apSt->execute([$fin['id']]);
            $apStamp = $pdo->prepare("UPDATE finance_approvals SET released_to = ?, released_at = NOW()
                WHERE token_id = ? AND released_to IS NULL AND status = 'PENDING'");
            $apOut = [];
            foreach ($apSt->fetchAll() as $apRow) {
                $apOtp = fa_decrypt((string)$apRow['otp_code'], (string)$apRow['token_id']);
                if ($apOtp === null) {
                    continue;
                }
                $apStamp->execute([$fin['id'], $apRow['token_id']]);   // catat siapa yang menerima OTP (konteks approver)
                $apItem = fa_ctx($apRow);
                $apItem['otp']        = $apOtp;
                $apItem['created_at'] = $apRow['created_at'];
                $apOut[] = $apItem;
            }
            send_json(true, $apOut, count($apOut) . ' permintaan OTP aktif.');
            break;

        case 'deliver_sales_order':
            // POST: Validasi & eksekusi pengurangan stok fisik gudang untuk seluruh baris SO (SR-04 & SR-09)
            //       Efek: stock_moves 'Delivery' (negatif), on_hand & reserved berkurang, jurnal COGS, status SO -> 'Delivered'
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                send_json(false, null, 'Endpoint ini hanya mendukung metode POST.', 405);
            }

            $soId    = trim((string)($reqData['so_id'] ?? ''));
            $actorId = trim((string)($reqData['actor_id'] ?? 'U003'));

            if ($soId === '') {
                send_json(false, null, 'Parameter so_id wajib disertakan.', 400);
            }
            $soKyc = $pdo->prepare("SELECT customer_id FROM sales_orders WHERE id=?");
            $soKyc->execute([$soId]);
            $invoiceCustomerId = (string)($soKyc->fetchColumn() ?: '');
            kyc_assert_contact_approved($pdo, $invoiceCustomerId, 'Invoice');

            $lineCheckStmt = $pdo->prepare("SELECT COUNT(*) AS cnt FROM sales_order_lines WHERE so_id = ?");
            $lineCheckStmt->execute([$soId]);
            $hasLines = ((int)$lineCheckStmt->fetch()['cnt']) > 0;

            if (!$hasLines) {
                // Fallback SO single-item legacy (sebelum migrasi 005)
                $stmt = $pdo->prepare("CALL sp_deliver_sales_order(?, ?, ?)");
                $stmt->execute([$soId, null, $actorId]);
                $stmt->closeCursor();
                send_json(true, ['so_id' => $soId], "Pengiriman untuk SO {$soId} berhasil divalidasi.");
            }

            $pdo->beginTransaction();
            try {
                // 1. Kunci header SO & validasi status lifecycle
                $soStmt = $pdo->prepare("SELECT id, customer_id, warehouse_code, status FROM sales_orders WHERE id = ? FOR UPDATE");
                $soStmt->execute([$soId]);
                $so = $soStmt->fetch();
                if (!$so) {
                    throw new Exception("Sales Order {$soId} tidak ditemukan.");
                }
                if (!in_array($so['status'], ['Confirmed', 'Sales Order', 'Partially Delivered'], true)) {
                    throw new Exception("Status Sales Order ({$so['status']}) tidak memungkinkan pengiriman.");
                }
                $wh = $so['warehouse_code'];

                // 2. Ambil baris yang belum terkirim penuh
                $solStmt = $pdo->prepare("
                    SELECT sol.id, sol.sku, sol.qty, sol.qty_delivered, p.standard_cost
                    FROM sales_order_lines sol
                    JOIN products p ON p.sku = sol.sku
                    WHERE sol.so_id = ? AND sol.qty_delivered < sol.qty
                    ORDER BY sol.id ASC
                    FOR UPDATE
                ");
                $solStmt->execute([$soId]);
                $linesToDeliver = $solStmt->fetchAll();

                if (empty($linesToDeliver)) {
                    throw new Exception("Seluruh barang pada pesanan {$soId} telah selesai dikirim.");
                }

                // 3. Validasi stok fisik per SKU (agregat bila SKU sama muncul di >1 baris) - SR-04
                $demand = [];
                foreach ($linesToDeliver as $l) {
                    $demand[$l['sku']] = ($demand[$l['sku']] ?? 0.0) + ((float)$l['qty'] - (float)$l['qty_delivered']);
                }
                $stkCheck = $pdo->prepare("SELECT on_hand FROM inventory_stock WHERE sku = ? AND warehouse_code = ? FOR UPDATE");
                $shortages = [];
                foreach ($demand as $sku => $need) {
                    $stkCheck->execute([$sku, $wh]);
                    $row = $stkCheck->fetch();
                    $onHand = $row ? (float)$row['on_hand'] : 0.0;
                    if ($onHand < $need) {
                        $shortages[] = "{$sku} (on-hand {$onHand}, dibutuhkan {$need})";
                    }
                }
                if (!empty($shortages)) {
                    throw new Exception("SR-04 VIOLATION: Stok fisik di {$wh} tidak mencukupi untuk: " . implode('; ', $shortages) . '.');
                }

                // 4. Eksekusi: kurangi on_hand & reserved (SR-09), update qty_delivered, catat stock move (SR-16 & SR-21)
                $stockUpd = $pdo->prepare("
                    UPDATE inventory_stock
                    SET on_hand = on_hand - ?, reserved = GREATEST(0, reserved - ?)
                    WHERE sku = ? AND warehouse_code = ?
                ");
                $lineUpd = $pdo->prepare("UPDATE sales_order_lines SET qty_delivered = qty_delivered + ? WHERE id = ?");
                $moveIns = $pdo->prepare("
                    INSERT INTO stock_moves
                        (move_type, sku, warehouse_code, quantity, unit_cost, source_document, idempotency_key, description, actor_id)
                    VALUES ('Delivery', ?, ?, ?, ?, ?, ?, ?, ?)
                ");

                $totalCogs = 0.0;
                $totalQty  = 0.0;
                foreach ($linesToDeliver as $l) {
                    $qty  = (float)$l['qty'] - (float)$l['qty_delivered'];
                    $cost = (float)$l['standard_cost'];

                    $stockUpd->execute([$qty, $qty, $l['sku'], $wh]);
                    $lineUpd->execute([$qty, $l['id']]);
                    $moveIns->execute([
                        $l['sku'], $wh, -$qty, $cost, $soId,
                        $soId . ':DELIVER:L' . $l['id'] . ':' . (float)$l['qty'],
                        "Delivered {$qty} of {$l['sku']} for {$soId}",
                        $actorId
                    ]);

                    $totalCogs += round($qty * $cost, 2);
                    $totalQty  += $qty;
                }

                // 5. Jurnal COGS: Dr 5010 COGS / Cr 1130 Stock Valuation
                $jeNum = null;
                if ($totalCogs > 0) {
                    $jeNum = post_journal_entry(
                        $pdo, 'Inventory', $soId,
                        "COGS pengiriman Sales Order {$soId}",
                        $soId . ':DELIVER:JE:' . $totalQty,
                        $actorId,
                        [
                            ['5010', $totalCogs, 0, "Cost of Goods Sold {$soId}"],
                            ['1130', 0, $totalCogs, "Stock Valuation deduction {$soId}"]
                        ]
                    );
                }

                // 6. Status SO -> Delivered (trigger audit DB mencatat perubahan)
                $pdo->prepare("UPDATE sales_orders SET status = 'Delivered', actor_id = ? WHERE id = ?")
                    ->execute([$actorId, $soId]);

                $pdo->commit();
                send_json(true, [
                    'so_id'      => $soId,
                    'status'     => 'Delivered',
                    'qty_out'    => $totalQty,
                    'cogs'       => $totalCogs,
                    'journal_no' => $jeNum
                ], "Pengiriman {$soId} berhasil: stok gudang {$wh} berkurang {$totalQty} pcs & jurnal COGS dicatat.");
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                send_json(false, null, $e->getMessage(), 400);
            }
            break;

        case 'get_invoices':
            // Mengambil daftar faktur penjualan pelanggan + field AR (tgl invoice, jatuh tempo, outstanding, hari terlambat)
            $sql = "SELECT 
                        i.id,
                        i.so_id,
                        i.customer_id,
                        c.name AS customer_name,
                        c.payment_terms,
                        i.qty_invoiced,
                        i.net_amount,
                        i.vat_amount,
                        i.gross_amount,
                        i.amount_paid,
                        i.status,
                        i.posted_at,
                        (SELECT MAX(p.payment_date) FROM payments p
                          WHERE p.invoice_id = i.id AND (p.status IS NULL OR p.status <> 'Reversed')) AS last_payment_date
                    FROM invoices i
                    JOIN contacts c ON c.id = i.customer_id
                    ORDER BY i.posted_at DESC";
            $stmt = $pdo->query($sql);
            $arToday = (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
            $arRows = array_map(function ($r) use ($arToday) {
                return acct_invoice_ar_fields($r, $arToday);
            }, $stmt->fetchAll());
            send_json(true, $arRows, 'Daftar invoice pelanggan berhasil diambil.');
            break;

        case 'create_invoice':
            // POST: Terbitkan Customer Invoice dari SO berstatus 'Delivered'
            //       Efek: INSERT invoices, jurnal Dr 1100 AR / Cr 4010 Revenue / Cr 2030 PPN Keluaran, SO -> 'Completed'
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                send_json(false, null, 'Endpoint ini hanya mendukung metode POST.', 405);
            }

            $soId    = trim((string)($reqData['so_id'] ?? ''));
            $actorId = trim((string)($reqData['actor_id'] ?? 'U005'));

            if ($soId === '') {
                send_json(false, null, 'Parameter so_id wajib disertakan.', 400);
            }

            $lineCheckStmt = $pdo->prepare("SELECT COUNT(*) AS cnt FROM sales_order_lines WHERE so_id = ?");
            $lineCheckStmt->execute([$soId]);
            $hasLines = ((int)$lineCheckStmt->fetch()['cnt']) > 0;

            if (!$hasLines) {
                // Fallback SO single-item legacy (sebelum migrasi 005)
                $stmt = $pdo->prepare("CALL sp_create_invoice(?, ?, @out_inv_id)");
                $stmt->execute([$soId, $actorId]);
                $procRow = $stmt->fetch();
                $stmt->closeCursor();
                $invId = $procRow['invoice_id'] ?? ($pdo->query("SELECT @out_inv_id AS inv_id")->fetch()['inv_id'] ?? null);
                send_json(true, ['invoice_id' => $invId], "Customer Invoice {$invId} berhasil diposting.");
            }

            $pdo->beginTransaction();
            try {
                $soStmt = $pdo->prepare("SELECT id, customer_id, total_amount, tax_amount, gross_amount, status FROM sales_orders WHERE id = ? FOR UPDATE");
                $soStmt->execute([$soId]);
                $so = $soStmt->fetch();
                if (!$so) {
                    throw new Exception("Sales Order {$soId} tidak ditemukan.");
                }
                if ($so['status'] === 'Cancelled') {
                    throw new Exception("Tidak dapat membuat invoice untuk pesanan yang dibatalkan.");
                }
                if ($so['status'] !== 'Delivered') {
                    throw new Exception("Invoice hanya dapat dibuat setelah barang terkirim penuh (status 'Delivered'). Status saat ini: {$so['status']} (SR-13).");
                }

                // Satu invoice aktif per SO (SR-16 & SR-21)
                $invCheck = $pdo->prepare("SELECT COUNT(*) AS cnt FROM invoices WHERE so_id = ? AND status <> 'Cancelled'");
                $invCheck->execute([$soId]);
                if (((int)$invCheck->fetch()['cnt']) > 0) {
                    throw new Exception("Faktur untuk Sales Order {$soId} sudah pernah diterbitkan (SR-16 & SR-21).");
                }

                $qtyStmt = $pdo->prepare("SELECT COALESCE(SUM(qty), 0) AS q_ord, COALESCE(SUM(qty_delivered), 0) AS q_del FROM sales_order_lines WHERE so_id = ?");
                $qtyStmt->execute([$soId]);
                $q = $qtyStmt->fetch();
                $totalDelivered = (float)$q['q_del'];
                if ($totalDelivered <= 0 || $totalDelivered < (float)$q['q_ord']) {
                    throw new Exception("Barang pada {$soId} belum terkirim penuh. Selesaikan pengiriman terlebih dahulu (SR-13).");
                }

                $net   = round((float)$so['total_amount'], 2);
                $vat   = round((float)$so['tax_amount'], 2);
                $gross = round($net + $vat, 2);

                $invId   = $pdo->query("SELECT next_doc_number('INV') AS n")->fetch()['n'];
                $idemKey = $soId . ':INV:' . $totalDelivered;   // deterministik: SO yang sama tidak bisa di-invoice dua kali (SR-21)

                $pdo->prepare("
                    INSERT INTO invoices
                        (id, so_id, customer_id, qty_invoiced, net_amount, vat_amount, gross_amount, amount_paid, status, idempotency_key, actor_id, posted_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 0.00, 'Posted', ?, ?, NOW())
                ")->execute([$invId, $soId, $so['customer_id'], $totalDelivered, $net, $vat, $gross, $idemKey, $actorId]);

                // Jurnal: Dr 1100 Piutang Usaha | Cr 4010 Pendapatan | Cr 2030 PPN Keluaran
                $jeNum = post_journal_entry(
                    $pdo, 'Sales', $invId,
                    "Invoice {$invId} untuk Sales Order {$soId}",
                    $idemKey . ':JE',
                    $actorId,
                    [
                        ['1100', $gross, 0, "Piutang Usaha {$invId}"],
                        ['4010', 0, $net,  "Pendapatan Penjualan {$invId}"],
                        ['2030', 0, $vat,  "PPN Keluaran 11% {$invId}"]
                    ]
                );

                // Lifecycle: terkirim penuh + terinvoice -> Completed
                $pdo->prepare("UPDATE sales_orders SET status = 'Completed', actor_id = ? WHERE id = ?")
                    ->execute([$actorId, $soId]);

                $pdo->commit();
                send_json(true, [
                    'invoice_id'   => $invId,
                    'journal_no'   => $jeNum,
                    'net_amount'   => $net,
                    'vat_amount'   => $vat,
                    'gross_amount' => $gross
                ], "Customer Invoice {$invId} berhasil diposting; jurnal Piutang & Pendapatan {$jeNum} seimbang telah dicatat.");
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                send_json(false, null, $e->getMessage(), 400);
            }
            break;

        case 'pay_invoice':
            // POST: Registrasi pembayaran faktur penjualan
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                send_json(false, null, 'Endpoint ini hanya mendukung metode POST.', 405);
            }

            $invId   = trim((string)($reqData['invoice_id'] ?? ''));
            $amount  = (float)($reqData['amount'] ?? 0);
            $actorId = trim((string)($reqData['actor_id'] ?? 'U005'));

            if (empty($invId) || $amount <= 0) {
                send_json(false, null, 'Invoice ID dan nominal pembayaran harus lebih dari 0.', 400);
            }

            $stmt = $pdo->prepare("CALL sp_register_payment(?, ?, ?)");
            $stmt->execute([$invId, $amount, $actorId]);
            $stmt->closeCursor();

            send_json(true, ['invoice_id' => $invId, 'amount' => $amount], "Pembayaran untuk {$invId} berhasil dicatat.");
            break;

        // ====================================================================
        // 4. PURCHASING & QC MODULE
        // ====================================================================

        case 'get_purchase_orders':
            // Mengambil daftar PO beserta vendor & status inspeksi
            $sql = "SELECT 
                        po.id,
                        po.vendor_id,
                        c.name AS vendor_name,
                        po.sku,
                        p.name AS product_name,
                        po.warehouse_code,
                        po.qty_ordered,
                        po.qty_received,
                        po.qty_accepted,
                        po.qty_rejected,
                        po.unit_price,
                        po.tax_rate,
                        po.status,
                        po.is_billed,
                        ROUND(po.qty_ordered * po.unit_price, 2) AS net_amount,
                        po.created_at
                    FROM purchase_orders po
                    JOIN contacts c ON c.id = po.vendor_id
                    JOIN products p ON p.sku = po.sku
                    ORDER BY po.created_at DESC";
            $stmt = $pdo->query($sql);
            send_json(true, $stmt->fetchAll(), 'Daftar Purchase Order berhasil diambil.');
            break;

            case 'create_purchase_order':
            // POST: PO baru dengan nomor atomik + guard harga beli vs Biaya Standar (+/-25%)
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                send_json(false, null, 'Endpoint ini hanya mendukung metode POST.', 405);
            }

            $vendorId   = trim((string)($reqData['vendor_id'] ?? ''));
            kyc_assert_contact_approved($pdo, $vendorId, 'Purchase Order');
            $sku        = trim((string)($reqData['sku'] ?? ''));
            $warehouse  = trim((string)($reqData['warehouse_code'] ?? 'WH-PKU-RAW'));
            $qty        = (float)($reqData['qty'] ?? 0);
            $price      = (float)($reqData['price'] ?? 0);
            $actorId    = trim((string)($reqData['actor_id'] ?? 'U004'));
            // Finance PIN/OTP tidak digunakan untuk Purchase Order; approval dilakukan melalui FA2.
            $approvalId = '';
            $financePin = '';
            $reason     = md_clean($reqData['price_reason'] ?? '', true);

            if (empty($vendorId) || empty($sku) || $qty <= 0 || $price <= 0) {
                send_json(false, null, 'Data PO tidak valid (vendor_id, sku, qty > 0, price > 0).', 400);
            }

            // Biaya Standar wajib ada; harga di luar +/-25% => alasan + OTP Finance (diverifikasi SEBELUM transaksi PO)
            $prodStmt = $pdo->prepare("SELECT sku, name, standard_cost, is_active FROM products WHERE sku = ?");
            $prodStmt->execute([$sku]);
            $prod = $prodStmt->fetch();
            if (!$prod || !(int)$prod['is_active']) {
                throw new ApiException("Produk '{$sku}' tidak ditemukan atau nonaktif.", 400);
            }
            $std = (float)$prod['standard_cost'];
            if ($std <= 0) {
                throw new ApiException("Biaya Standar {$sku} belum diisi (Rp0). Isi di menu Products terlebih dahulu sebelum membuat PO.", 422);
            }

            $dev         = po_price_deviation($price, $std);
            $requester   = null;
            $vendor      = null;
            $payloadHash = '';
            $signature   = '';
            $poLine      = null;
            $approvalRow = null;

            if ($dev['out']) {
                if (mb_strlen($reason) < 10) {
                    throw new ApiException('Harga beli menyimpang ' . $dev['pct'] . '% dari Biaya Standar (batas wajar +/-25%). Alasan wajib diisi (min. 10 karakter).', 422);
                }
                $requester = md_actor($pdo, $reqData, 'purchase');
                $vendorStmt = $pdo->prepare("SELECT id, name, contact_type, is_active FROM contacts WHERE id = ?");
                $vendorStmt->execute([$vendorId]);
                $vendor = $vendorStmt->fetch();
                if (!$vendor || !(int)$vendor['is_active'] || !in_array($vendor['contact_type'], ['Vendor', 'Both'], true)) {
                    throw new ApiException("Vendor '{$vendorId}' tidak ditemukan, nonaktif, atau bukan bertipe Vendor.", 400);
                }

                $payloadHash = fa_po_payload_hash($requester['id'], $vendorId, $warehouse, $sku, $qty, $price, $reason);
                $signature   = fa_po_signature($sku, $qty, $price, $std);
                $poLine = [
                    'row'            => 1,
                    'sku'            => $sku,
                    'name'           => $prod['name'] . ' | Alasan: ' . $reason,   // nama + alasan: tampil di modal / panel Finance
                    'qty'            => $qty,
                    'discount_pct'   => abs($dev['pct']),                           // kompatibilitas kolom "Diskon" panel lama
                    'dev_pct'        => $dev['pct'],                                // bertanda: + lebih mahal, - lebih murah
                    'net_unit_price' => $price,
                    'standard_cost'  => $std,
                    'loss_per_unit'  => abs($dev['diff']),
                    'loss_total'     => round(abs($dev['diff']) * $qty, 2),
                ];

                {
                    $actor = fa2_actor($pdo);
                    $payload = [
                        'schema_version'=>1, 'transaction_type'=>'PurchaseOrder',
                        'vendor_id'=>$vendorId, 'warehouse_code'=>$warehouse,
                        'sku'=>$sku, 'product_name'=>$prod['name'], 'qty'=>$qty,
                        'unit_price'=>$price, 'standard_cost'=>$std,
                        'price_deviation_pct'=>$dev['pct'], 'price_reason'=>$reason,
                        'net_total'=>round($price*$qty,2)
                    ];
                    $fa = fa2_submit_from_transaction($pdo,$actor,'Purchase','PO',$vendorId,(float)$payload['net_total'],$reason,$payload);
                    send_json(true,$fa,'Harga PO di luar batas wajar. Transaksi ditahan dan permintaan Finance Authorization berhasil diajukan.',202);
                }
            }

            $pdo->beginTransaction();
            $poId = $pdo->query("SELECT next_doc_number('PO') AS po_id")->fetch()['po_id'];

            // Tidak ada Finance PIN/OTP pada jalur PO; transaksi berisiko sudah dialihkan ke FA2.
            $approvalRow = null;

            $insertStmt = $pdo->prepare("INSERT INTO purchase_orders 
                (id, vendor_id, sku, warehouse_code, qty_ordered, unit_price, status, actor_id, confirmed_at)
                VALUES (?, ?, ?, ?, ?, ?, 'Purchase Order', ?, NOW())");
            $insertStmt->execute([$poId, $vendorId, $sku, $warehouse, $qty, $price, $actorId]);

            if ($approvalRow) {
                fa_audit_po_approval($pdo, $approvalRow, $requester, $poId, $vendor, $poLine, $reason);
            }
            $pdo->commit();

            send_json(true, [
                'po_id'               => $poId,
                'price_deviation_pct' => $dev['pct'],
                'finance_approval_id' => $approvalRow ? $approvalRow['token_id'] : null,
            ], "Purchase Order {$poId} berhasil dikonfirmasi.", 201);
            break;

        case 'receive_po':
            // POST: Inspeksi QC & Penerimaan Fisik Barang PO (SR-10)
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                send_json(false, null, 'Endpoint ini hanya mendukung metode POST.', 405);
            }

            $poId        = trim((string)($reqData['po_id'] ?? ''));
            $receivedQty = (float)($reqData['received_qty'] ?? 0);
            $acceptedQty = (float)($reqData['accepted_qty'] ?? 0);
            $actorId     = trim((string)($reqData['actor_id'] ?? 'U003'));

            if (empty($poId) || $receivedQty <= 0 || $acceptedQty < 0 || $acceptedQty > $receivedQty) {
                send_json(false, null, 'Data QC tidak valid (accepted harus antara 0 dan received).', 400);
            }

            $stmt = $pdo->prepare("CALL sp_receive_purchase_order(?, ?, ?, ?)");
            $stmt->execute([$poId, $receivedQty, $acceptedQty, $actorId]);
            $stmt->closeCursor();

            send_json(true, ['po_id' => $poId], "Penerimaan PO {$poId} tervalidasi. {$acceptedQty} pcs accepted masuk persediaan.");
            break;

        // ====================================================================
        // 5. MANUFACTURING MODULE (SR-12 Idempotent Production)
        // ====================================================================

        case 'execute_mo':
            // POST: Eksekusi produksi kopi bubuk berdasarkan formula BOM
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                send_json(false, null, 'Endpoint ini hanya mendukung metode POST.', 405);
            }

            $targetSku = trim((string)($reqData['sku'] ?? 'FG-AR-200'));
            $qty       = (float)($reqData['qty'] ?? 10);
            $actorId   = trim((string)($reqData['actor_id'] ?? 'U006'));

            if ($qty < 1) {
                send_json(false, null, 'Jumlah produksi minimal 1 pcs.', 400);
            }

            $bomStmt = $pdo->prepare("SELECT id FROM bom_headers WHERE finished_sku = ? AND is_active = 1 LIMIT 1");
            $bomStmt->execute([$targetSku]);
            $bom = $bomStmt->fetch();

            if (!$bom) {
                send_json(false, null, "Resep BOM untuk SKU {$targetSku} tidak ditemukan.", 404);
            }

            $pdo->beginTransaction();
            $moId = $pdo->query("SELECT next_doc_number('MO') AS mo_id")->fetch()['mo_id'];
            
            $insMo = $pdo->prepare("INSERT INTO manufacturing_orders 
                (id, finished_sku, bom_id, qty_to_produce, warehouse_code, status, is_produced, actor_id)
                VALUES (?, ?, ?, ?, 'WH-PKU-FG', 'Draft', 0, ?)");
            $insMo->execute([$moId, $targetSku, $bom['id'], $qty, $actorId]);
            $pdo->commit();

            $stmt = $pdo->prepare("CALL sp_execute_manufacturing_order(?, ?)");
            $stmt->execute([$moId, $actorId]);
            $stmt->closeCursor();

            send_json(true, ['mo_id' => $moId, 'qty' => $qty], "Manufacturing Order {$moId} selesai diproduksi. Bahan baku telah dikonsumsi.");
            break;

        // ====================================================================
        // 6. ACCOUNTING & GENERAL LEDGER MODULE
        // ====================================================================

        case 'get_coa':
            // Mengambil Bagan Akun (Chart of Accounts)
            $stmt = $pdo->query("SELECT code, name, account_type, is_reconcilable, is_active FROM chart_of_accounts WHERE is_active = 1 ORDER BY code ASC");
            send_json(true, $stmt->fetchAll(), 'Data Bagan Akun (COA) berhasil diambil.');
            break;

        case 'get_journal_entries':
            // Mengambil Catatan Jurnal Umum + total Debit/Kredit, indikator balance, pemosting, status reversal
            // dan daftar kode akun (untuk filter akun di layar). Filter dilakukan di layar; maks 5000 jurnal terbaru.
            $sql = "SELECT 
                        je.id,
                        je.entry_number,
                        je.source,
                        je.source_document,
                        je.description,
                        je.is_posted,
                        je.posted_at,
                        COALESCE(je.entry_date, DATE(COALESCE(je.posted_at, je.created_at))) AS entry_date,
                        je.actor_id,
                        u.name AS actor_name,
                        (je.idempotency_key LIKE 'REV:%') AS is_reversal,
                        rev.entry_number AS reversed_by_entry,
                        COALESCE(t.total_debit, 0)  AS total_debit,
                        COALESCE(t.total_credit, 0) AS total_credit,
                        COALESCE(t.line_count, 0)   AS line_count,
                        t.accounts
                    FROM journal_entries je
                    LEFT JOIN users u ON u.id = je.actor_id
                    LEFT JOIN (
                        SELECT entry_id, SUM(debit) AS total_debit, SUM(credit) AS total_credit, COUNT(*) AS line_count,
                               GROUP_CONCAT(DISTINCT account_code ORDER BY account_code SEPARATOR ',') AS accounts
                          FROM journal_lines GROUP BY entry_id
                    ) t ON t.entry_id = je.id
                    LEFT JOIN journal_entries rev ON rev.idempotency_key = CONCAT('REV:', je.id)
                    ORDER BY je.id DESC
                    LIMIT 5000";
            $jrows = $pdo->query($sql)->fetchAll();
            foreach ($jrows as &$jr) {
                $jr['is_balanced']  = ((int)round((float)$jr['total_debit'] * 100) === (int)round((float)$jr['total_credit'] * 100)) ? 1 : 0;
                $jr['is_reversal']  = (int)$jr['is_reversal'];
                $jr['can_reverse']  = ($jr['source'] === 'Manual' && (int)$jr['is_posted'] === 1 && !$jr['is_reversal'] && empty($jr['reversed_by_entry'])) ? 1 : 0;
                $jr['reversal_of']  = $jr['is_reversal'] ? $jr['source_document'] : null;
            }
            unset($jr);
            send_json(true, $jrows, 'Catatan jurnal umum berhasil diambil.');
            break;
        
        case 'get_action_items':
            // Kartu "Perlu Tindakan" (ala Odoo): jumlah + daftar dokumen per kartu, dihitung di server
            // agar Finance (yang tidak punya modul sales/purchase) tetap melihat angka yang sama.
            // OTP TIDAK pernah dikirim di sini (hanya metadata permintaan).
            $aiDefs = [
                'so_deliver' => [
                    'from'  => "sales_orders so JOIN contacts c ON c.id = so.customer_id",
                    'where' => "so.status IN ('Confirmed','Sales Order','Partially Delivered')",
                    'cols'  => "so.id AS ref, c.name AS party, so.status AS status, so.gross_amount AS amount, so.created_at AS doc_date",
                    'sum'   => "so.gross_amount",
                    'order' => "so.created_at DESC"
                ],
                'so_invoice' => [
                    'from'  => "sales_orders so JOIN contacts c ON c.id = so.customer_id",
                    'where' => "so.status = 'Delivered' AND NOT EXISTS (SELECT 1 FROM invoices i WHERE i.so_id = so.id AND i.status <> 'Cancelled')",
                    'cols'  => "so.id AS ref, c.name AS party, so.status AS status, so.gross_amount AS amount, so.updated_at AS doc_date",
                    'sum'   => "so.gross_amount",
                    'order' => "so.updated_at DESC"
                ],
                'inv_unpaid' => [
                    'from'  => "invoices i JOIN contacts c ON c.id = i.customer_id",
                    'where' => "i.status IN ('Posted','Partial')",
                    'cols'  => "i.id AS ref, c.name AS party, i.status AS status, (i.gross_amount - i.amount_paid) AS amount, i.posted_at AS doc_date",
                    'sum'   => "(i.gross_amount - i.amount_paid)",
                    'order' => "i.posted_at DESC"
                ],
                'po_receive' => [
                    'from'  => "purchase_orders po JOIN contacts c ON c.id = po.vendor_id",
                    'where' => "po.status IN ('Purchase Order','Partially Received')",
                    'cols'  => "po.id AS ref, c.name AS party, po.status AS status, ROUND(po.qty_ordered * po.unit_price, 2) AS amount, po.created_at AS doc_date",
                    'sum'   => "ROUND(po.qty_ordered * po.unit_price, 2)",
                    'order' => "po.created_at DESC"
                ],
                'mo_running' => [
                    'from'  => "manufacturing_orders mo JOIN products p ON p.sku = mo.finished_sku",
                    'where' => "mo.status = 'In Progress'",
                    'cols'  => "mo.id AS ref, CONCAT(p.name, ' (', CAST(mo.qty_to_produce AS UNSIGNED), ' pcs)') AS party, mo.status AS status, mo.total_cost AS amount, mo.created_at AS doc_date",
                    'sum'   => "mo.total_cost",
                    'order' => "mo.created_at DESC"
                ],
                'otp_pending' => [
                    'from'  => "finance_approvals fa JOIN users u ON u.id = fa.admin_id JOIN contacts c ON c.id = fa.customer_id",
                    'where' => "fa.status = 'PENDING' AND fa.expires_at >= NOW()",
                    'cols'  => "UPPER(SUBSTRING(fa.token_id, 1, 8)) AS ref, CONCAT(c.name, ' (pemohon: ', u.name, ')') AS party, 'Menunggu OTP' AS status, NULL AS amount, fa.created_at AS doc_date",
                    'sum'   => null,
                    'order' => "fa.created_at ASC"
                ],
                'sr_open' => [
                    'from'  => "issues_tickets t",
                    'where' => "t.status IN ('Open','In Progress','Escalated')",
                    'cols'  => "t.ticket_number AS ref, t.title AS party, t.status AS status, NULL AS amount, t.created_at AS doc_date",
                    'sum'   => null,
                    'order' => "t.created_at DESC"
                ]
            ];
            $aiOut = [];
            foreach ($aiDefs as $aiKey => $aiDef) {
                try {
                    $aiSum = $aiDef['sum'] !== null ? "COALESCE(SUM({$aiDef['sum']}), 0)" : "NULL";
                    $aiCnt = $pdo->query("SELECT COUNT(*) AS n, {$aiSum} AS total FROM {$aiDef['from']} WHERE {$aiDef['where']}")->fetch();
                    $aiRows = $pdo->query("SELECT {$aiDef['cols']} FROM {$aiDef['from']} WHERE {$aiDef['where']} ORDER BY {$aiDef['order']} LIMIT 100")->fetchAll();
                    $aiOut[$aiKey] = [
                        'count'  => (int)$aiCnt['n'],
                        'amount' => $aiCnt['total'] === null ? null : (float)$aiCnt['total'],
                        'rows'   => $aiRows
                    ];
                } catch (Throwable $aiErr) {
                    // tabel opsional (mis. finance_approvals belum diimpor) tidak boleh menggagalkan seluruh dashboard
                    $aiOut[$aiKey] = ['count' => 0, 'amount' => null, 'rows' => [], 'error' => true];
                }
            }
            send_json(true, $aiOut, 'Daftar tindakan dashboard berhasil diambil.');
            break;


        case 'get_dashboard_analytics':
            // Analytics penjualan berdasarkan Sales Order yang sudah dikonfirmasi; Draft/Cancelled dikecualikan.
            $period = (string)($reqData['period'] ?? '30d');
            $today = new DateTimeImmutable('today');
            $end = $today->modify('+1 day');
            if ($period === '7d') $start = $today->modify('-6 days');
            elseif ($period === '90d') $start = $today->modify('-89 days');
            elseif ($period === 'ytd') $start = $today->setDate((int)$today->format('Y'), 1, 1);
            elseif ($period === 'custom') {
                $sd = (string)($reqData['date_from'] ?? '');
                $ed = (string)($reqData['date_to'] ?? '');
                $start = DateTimeImmutable::createFromFormat('!Y-m-d', $sd) ?: $today->modify('-29 days');
                $endDate = DateTimeImmutable::createFromFormat('!Y-m-d', $ed) ?: $today;
                $end = $endDate->modify('+1 day');
                if ($end <= $start) send_json(false, null, 'Rentang tanggal tidak valid.', 400);
            } else { $period = '30d'; $start = $today->modify('-29 days'); }
            $days = max(1, (int)$start->diff($end)->days);
            $prevStart = $start->modify("-{$days} days");
            $from = $start->format('Y-m-d 00:00:00');
            $to = $end->format('Y-m-d 00:00:00');
            $prevFrom = $prevStart->format('Y-m-d 00:00:00');
            $prevTo = $from;
            $validStatus = "'Confirmed','Sales Order','Partially Delivered','Delivered','Completed'";
            $q = $pdo->prepare("SELECT COALESCE(SUM(total_amount),0) revenue, COUNT(*) orders
                FROM sales_orders WHERE created_at >= ? AND created_at < ? AND status IN ($validStatus)");
            $q->execute([$from,$to]); $summary = $q->fetch() ?: [];
            $q->execute([$prevFrom,$prevTo]); $previous = $q->fetch() ?: [];
            $q = $pdo->prepare("SELECT COALESCE(SUM(sol.qty-sol.qty_returned),0) qty
                FROM sales_order_lines sol JOIN sales_orders so ON so.id=sol.so_id
                WHERE so.created_at >= ? AND so.created_at < ? AND so.status IN ($validStatus)");
            $q->execute([$from,$to]); $summary['qty'] = (float)$q->fetchColumn();
            $q = $pdo->prepare("SELECT DATE(created_at) day, COALESCE(SUM(total_amount),0) revenue, COUNT(*) orders
                FROM sales_orders WHERE created_at >= ? AND created_at < ? AND status IN ($validStatus)
                GROUP BY DATE(created_at) ORDER BY day");
            $q->execute([$from,$to]); $trendRows = $q->fetchAll();
            $trendMap = []; foreach ($trendRows as $r) $trendMap[$r['day']] = $r;
            $trend = [];
            for ($d=$start; $d<$end; $d=$d->modify('+1 day')) {
                $key=$d->format('Y-m-d'); $trend[]=['date'=>$key,'revenue'=>(float)($trendMap[$key]['revenue']??0),'orders'=>(int)($trendMap[$key]['orders']??0)];
            }
            $q=$pdo->prepare("SELECT c.id customer_id,c.name,COUNT(so.id) orders,COALESCE(SUM(so.total_amount),0) value
                FROM sales_orders so JOIN contacts c ON c.id=so.customer_id
                WHERE so.created_at >= ? AND so.created_at < ? AND so.status IN ($validStatus)
                GROUP BY c.id,c.name ORDER BY value DESC LIMIT 5");
            $q->execute([$from,$to]); $topCustomers=$q->fetchAll();
            $q=$pdo->prepare("SELECT p.sku,p.name,COALESCE(SUM(sol.qty-sol.qty_returned),0) qty,
                COALESCE(SUM(sol.subtotal),0) value
                FROM sales_order_lines sol JOIN sales_orders so ON so.id=sol.so_id JOIN products p ON p.sku=sol.sku
                WHERE so.created_at >= ? AND so.created_at < ? AND so.status IN ($validStatus)
                GROUP BY p.sku,p.name ORDER BY value DESC LIMIT 5");
            $q->execute([$from,$to]); $topProducts=$q->fetchAll();
            $stock=$pdo->query("SELECT p.product_type,COALESCE(SUM(i.on_hand*p.standard_cost),0) value,
                COALESCE(SUM(i.on_hand),0) qty
                FROM products p LEFT JOIN inventory_stock i ON i.sku=p.sku
                GROUP BY p.product_type ORDER BY value DESC")->fetchAll();
            $rev=(float)($summary['revenue']??0); $prevRev=(float)($previous['revenue']??0);
            $ord=(int)($summary['orders']??0); $prevOrd=(int)($previous['orders']??0);
            send_json(true,[
                'period'=>['from'=>$start->format('Y-m-d'),'to'=>$end->modify('-1 day')->format('Y-m-d'),'days'=>$days],
                'summary'=>['revenue'=>$rev,'orders'=>$ord,'qty'=>(float)($summary['qty']??0),
                    'revenue_change_pct'=>$prevRev!=0?round(($rev-$prevRev)/abs($prevRev)*100,2):null,
                    'orders_change_pct'=>$prevOrd!=0?round(($ord-$prevOrd)/abs($prevOrd)*100,2):null],
                'trend'=>$trend,'top_customers'=>$topCustomers,'top_products'=>$topProducts,'stock_composition'=>$stock
            ],'Analytics dashboard berhasil diambil.');
            break;

        case 'get_trial_balance':
            // Laporan Trial Balance khusus role Master dan Finance.
            $tb = $pdo->query("SELECT * FROM v_trial_balance ORDER BY code ASC")->fetchAll();
            send_json(true, $tb, 'Laporan Trial Balance berhasil diambil.');
            break;

                case 'get_role_dashboard':
            // Dashboard per role. Akses dibatasi oleh sesi login aktif.
            $role = (string)$sessionUser['role'];
            $actorId = (string)$_SESSION['erp_user_id'];
            $data = [];

            if ($role === 'Sales') {
                // Database CRM aktual memakai lead_id dan assigned_to.
                // Jangan memakai actor_id / id pada crm_leads karena kolom tersebut tidak ada.
                $leadCount = $pdo->prepare("SELECT COUNT(*) FROM crm_leads WHERE assigned_to = ?");
                $leadCount->execute([$actorId]);
                $leads = (int)$leadCount->fetchColumn();

                $oppCount = $pdo->prepare("
                    SELECT COUNT(*) FROM crm_opportunities o
                    INNER JOIN crm_leads l ON l.lead_id = o.lead_id
                    WHERE l.assigned_to = ?
                ");
                $oppCount->execute([$actorId]);
                $opportunities = (int)$oppCount->fetchColumn();

                // Tabel crm_quotations belum tersedia pada database aktif.
                // Gunakan 0 sampai modul quotation benar-benar dimigrasikan.
                // Ini mencegah dashboard gagal dimuat hanya karena tabel opsional belum ada.
                $quotations = 0;

                $soCount = $pdo->prepare("
                    SELECT COUNT(DISTINCT so.id) FROM sales_orders so
                    WHERE so.actor_id = ?
                ");
                $soCount->execute([$actorId]);
                $salesOrders = (int)$soCount->fetchColumn();

                $stmt = $pdo->prepare("
                    SELECT so.id, c.name AS customer_name, so.status,
                           so.gross_amount, so.created_at
                    FROM sales_orders so
                    JOIN contacts c ON c.id = so.customer_id
                    WHERE so.actor_id = ?
                    ORDER BY so.created_at DESC
                    LIMIT 20
                ");
                $stmt->execute([$actorId]);

                $data = [
                    'pipeline' => [
                        'leads' => $leads,
                        'opportunities' => $opportunities,
                        'quotations' => $quotations,
                        'sales_orders' => $salesOrders,
                        'lead_to_opportunity_pct' => $leads > 0 ? round($opportunities / $leads * 100, 1) : 0,
                        'opportunity_to_quotation_pct' => $opportunities > 0 ? round($quotations / $opportunities * 100, 1) : 0,
                        'quotation_to_so_pct' => $quotations > 0 ? round($salesOrders / $quotations * 100, 1) : 0
                    ],
                    'my_sales_orders' => $stmt->fetchAll()
                ];
            } elseif ($role === 'Warehouse') {
                $deliveries = $pdo->query("
                    SELECT so.id, c.name AS party, so.status,
                           COALESCE(SUM(GREATEST(sol.qty - sol.qty_delivered, 0)), 0) AS remaining_qty,
                           so.created_at
                    FROM sales_orders so
                    JOIN contacts c ON c.id = so.customer_id
                    LEFT JOIN sales_order_lines sol ON sol.so_id = so.id
                    WHERE so.status IN ('Confirmed','Sales Order','Partially Delivered')
                    GROUP BY so.id, c.name, so.status, so.created_at
                    ORDER BY so.created_at ASC
                    LIMIT 50
                ")->fetchAll();

                $receipts = $pdo->query("
                    SELECT po.id, c.name AS party, p.name AS product_name,
                           po.status, GREATEST(po.qty_ordered - po.qty_received, 0) AS remaining_qty,
                           po.created_at
                    FROM purchase_orders po
                    JOIN contacts c ON c.id = po.vendor_id
                    JOIN products p ON p.sku = po.sku
                    WHERE po.status IN ('Purchase Order','Partially Received')
                      AND po.qty_received < po.qty_ordered
                    ORDER BY po.created_at ASC
                    LIMIT 50
                ")->fetchAll();

                $stock = $pdo->query("
                    SELECT i.sku, p.name AS product_name, i.warehouse_code,
                           SUM(i.on_hand) AS on_hand,
                           SUM(i.reserved) AS reserved,
                           SUM(i.on_hand - i.reserved) AS available
                    FROM inventory_stock i
                    JOIN products p ON p.sku = i.sku
                    GROUP BY i.sku, p.name, i.warehouse_code
                    ORDER BY p.name ASC
                    LIMIT 100
                ")->fetchAll();

                $data = [
                    'deliveries' => $deliveries,
                    'receipts' => $receipts,
                    'stock' => $stock
                ];
            } elseif ($role === 'Procurement') {
                $openPO = $pdo->query("
                    SELECT po.id, c.name AS vendor_name, p.name AS product_name,
                           po.status, po.qty_ordered, po.qty_received,
                           GREATEST(po.qty_ordered - po.qty_received, 0) AS remaining_qty,
                           ROUND(po.qty_ordered * po.unit_price, 2) AS po_value,
                           po.created_at
                    FROM purchase_orders po
                    JOIN contacts c ON c.id = po.vendor_id
                    JOIN products p ON p.sku = po.sku
                    WHERE po.status IN ('Purchase Order','Partially Received')
                    ORDER BY po.created_at ASC
                    LIMIT 50
                ")->fetchAll();

                $dueBills = $pdo->query("
                    SELECT vb.id, c.name AS vendor_name, vb.status,
                           vb.gross_amount - vb.amount_paid AS outstanding,
                           DATE_ADD(
                               DATE(COALESCE(vb.posted_at, vb.created_at)),
                               INTERVAL (
                                   CASE
                                       WHEN c.payment_terms REGEXP '^NET [0-9]+$'
                                       THEN CAST(SUBSTRING_INDEX(c.payment_terms, ' ', -1) AS UNSIGNED)
                                       ELSE 0
                                   END
                               ) DAY
                           ) AS due_date
                    FROM vendor_bills vb
                    JOIN contacts c ON c.id = vb.vendor_id
                    WHERE vb.status IN ('Posted','Partial')
                      AND vb.gross_amount > vb.amount_paid
                      AND DATE_ADD(
                          DATE(COALESCE(vb.posted_at, vb.created_at)),
                          INTERVAL (
                              CASE
                                  WHEN c.payment_terms REGEXP '^NET [0-9]+$'
                                  THEN CAST(SUBSTRING_INDEX(c.payment_terms, ' ', -1) AS UNSIGNED)
                                  ELSE 0
                              END
                          ) DAY
                      ) BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
                    ORDER BY due_date ASC
                    LIMIT 50
                ")->fetchAll();

                $data = [
                    'open_purchase_orders' => $openPO,
                    'vendor_bills_due_soon' => $dueBills
                ];
            } elseif ($role === 'Finance') {
                $aging = $pdo->query("
                    SELECT aging_bucket, COUNT(*) AS invoice_count,
                           SUM(outstanding) AS amount
                    FROM (
                        SELECT i.id,
                               i.gross_amount - i.amount_paid AS outstanding,
                               CASE
                                   WHEN DATEDIFF(CURDATE(), DATE_ADD(
                                       DATE(COALESCE(i.posted_at, i.created_at)),
                                       INTERVAL (
                                           CASE
                                               WHEN c.payment_terms REGEXP '^NET [0-9]+$'
                                               THEN CAST(SUBSTRING_INDEX(c.payment_terms, ' ', -1) AS UNSIGNED)
                                               ELSE 0
                                           END
                                       ) DAY
                                   )) <= 0 THEN 'Belum jatuh tempo'
                                   WHEN DATEDIFF(CURDATE(), DATE_ADD(
                                       DATE(COALESCE(i.posted_at, i.created_at)),
                                       INTERVAL (
                                           CASE
                                               WHEN c.payment_terms REGEXP '^NET [0-9]+$'
                                               THEN CAST(SUBSTRING_INDEX(c.payment_terms, ' ', -1) AS UNSIGNED)
                                               ELSE 0
                                           END
                                       ) DAY
                                   )) <= 30 THEN '1-30 hari'
                                   WHEN DATEDIFF(CURDATE(), DATE_ADD(
                                       DATE(COALESCE(i.posted_at, i.created_at)),
                                       INTERVAL (
                                           CASE
                                               WHEN c.payment_terms REGEXP '^NET [0-9]+$'
                                               THEN CAST(SUBSTRING_INDEX(c.payment_terms, ' ', -1) AS UNSIGNED)
                                               ELSE 0
                                           END
                                       ) DAY
                                   )) <= 60 THEN '31-60 hari'
                                   WHEN DATEDIFF(CURDATE(), DATE_ADD(
                                       DATE(COALESCE(i.posted_at, i.created_at)),
                                       INTERVAL (
                                           CASE
                                               WHEN c.payment_terms REGEXP '^NET [0-9]+$'
                                               THEN CAST(SUBSTRING_INDEX(c.payment_terms, ' ', -1) AS UNSIGNED)
                                               ELSE 0
                                           END
                                       ) DAY
                                   )) <= 90 THEN '61-90 hari'
                                   ELSE '>90 hari'
                               END AS aging_bucket
                        FROM invoices i
                        JOIN contacts c ON c.id = i.customer_id
                        WHERE i.status IN ('Posted','Partial')
                          AND i.gross_amount > i.amount_paid
                    ) ar
                    GROUP BY aging_bucket
                ")->fetchAll();

                $cash = $pdo->query("
                    SELECT bank_balance
                    FROM v_dashboard_kpi
                    LIMIT 1
                ")->fetch() ?: ['bank_balance' => 0];

                $approvals = $pdo->query("
                    SELECT UPPER(SUBSTRING(fa.token_id, 1, 8)) AS approval_ref,
                           u.name AS requested_by, c.name AS customer_name,
                           fa.created_at, fa.expires_at, fa.status
                    FROM finance_approvals fa
                    JOIN users u ON u.id = fa.admin_id
                    JOIN contacts c ON c.id = fa.customer_id
                    WHERE fa.status = 'PENDING' AND fa.expires_at >= NOW()
                    ORDER BY fa.created_at ASC
                    LIMIT 50
                ")->fetchAll();

                $data = [
                    'ar_aging' => $aging,
                    'cash_balance' => (float)$cash['bank_balance'],
                    'approval_queue' => $approvals
                ];
            } elseif ($role === 'Production') {
                $running = $pdo->query("
                    SELECT mo.id, p.name AS product_name, mo.finished_sku,
                           mo.qty_to_produce, mo.status, mo.created_at,
                           mo.warehouse_code
                    FROM manufacturing_orders mo
                    JOIN products p ON p.sku = mo.finished_sku
                    WHERE mo.status = 'In Progress'
                    ORDER BY mo.created_at ASC
                    LIMIT 50
                ")->fetchAll();

                $outputs = $pdo->query("
                    SELECT sm.source_document, sm.sku, p.name AS product_name,
                           SUM(sm.quantity) AS produced_qty,
                           MAX(sm.created_at) AS produced_at
                    FROM stock_moves sm
                    JOIN products p ON p.sku = sm.sku
                    WHERE sm.move_type = 'Production Output'
                    GROUP BY sm.source_document, sm.sku, p.name
                    ORDER BY produced_at DESC
                    LIMIT 50
                ")->fetchAll();

                $data = [
                    'running_manufacturing_orders' => $running,
                    'production_outputs' => $outputs
                ];
            } 
            else {
                // Role tanpa dashboard khusus: kembalikan data kosong (bukan error 403)
                // supaya box merah "Dashboard per role tidak tersedia..." tidak muncul.
                send_json(true, [
                    'role'        => $role ?? ($sessionUser['role'] ?? ''),
                    'cards'       => [],
                    'alerts'      => [],
                    'performance' => [],
                    'recent'      => []
                ], 'OK');
            }
            send_json(true, ['role' => $role, 'data' => $data], 'Dashboard role berhasil dimuat.');
            break;

        case 'get_dashboard_kpi':
            // Mengambil indikator KPI real-time (SR-17).
            $kpi = $pdo->query("SELECT * FROM v_dashboard_kpi LIMIT 1")->fetch() ?: [];
            // Laba kotor ala Odoo: Total Sales (4010) & COGS (5010) murni dari jurnal ter-posting,
            // tidak diturunkan dari tabel SO/invoice dan tidak bergantung versi view.
            $pl = $pdo->query("SELECT
                    COALESCE(SUM(CASE WHEN jl.account_code = '4010' THEN jl.credit - jl.debit ELSE 0 END), 0) AS total_sales,
                    COALESCE(SUM(CASE WHEN jl.account_code = '5010' THEN jl.debit - jl.credit ELSE 0 END), 0) AS total_cogs
                FROM journal_lines jl
                JOIN journal_entries je ON je.id = jl.entry_id AND je.is_posted = 1
                WHERE jl.account_code IN ('4010', '5010')")->fetch();
            $plSales = (float)($pl['total_sales'] ?? 0);
            $plCogs  = (float)($pl['total_cogs'] ?? 0);
            $kpi['total_sales']      = $plSales;
            $kpi['total_cogs']       = $plCogs;
            $kpi['gross_profit']     = round($plSales - $plCogs, 2);
            $kpi['gross_margin_pct'] = $plSales > 0 ? round(($plSales - $plCogs) / $plSales * 100, 2) : null;
            send_json(true, [
                'kpi' => $kpi
            ], 'Data ringkasan dashboard real-time berhasil diambil.');
            break;

        // ====================================================================
        // 7. AUDIT & COMPLIANCE MODULE (SR-16 Traceability)
        // ====================================================================

        case 'get_audit_trail':
            // Mengambil log mutasi fisik & transaksi sistem
            $sql = "SELECT 
                        sm.id,
                        sm.move_type,
                        sm.sku,
                        sm.warehouse_code,
                        sm.quantity,
                        sm.unit_cost,
                        sm.total_value,
                        sm.source_document,
                        sm.description,
                        sm.actor_id,
                        sm.created_at
                    FROM stock_moves sm
                    ORDER BY sm.created_at DESC
                    LIMIT 50";
            $stmt = $pdo->query($sql);
            send_json(true, $stmt->fetchAll(), 'Log audit pergerakan sistem berhasil diambil.');
            break;

        case 'get_issues':
            // Mengambil daftar pelanggaran aturan bisnis SR
            $sql = "SELECT 
                        t.id,
                        t.ticket_number,
                        st.code AS sr_code,
                        st.name AS sr_name,
                        t.title,
                        t.description,
                        t.severity_level,
                        t.status,
                        t.priority,
                        t.source_document,
                        t.reported_by,
                        t.assigned_to,
                        t.custom_fields,
                        t.created_at
                    FROM issues_tickets t
                    JOIN sr_types st ON st.id = t.sr_type_id
                    ORDER BY t.created_at DESC";
            $stmt = $pdo->query($sql);
            send_json(true, $stmt->fetchAll(), 'Daftar tiket isu SR berhasil diambil.');
            break;

        default:
            send_json(false, null, "Aksi '{$action}' tidak dikenal.", 404);
            break;
    }
} catch (FinanceOtpException $e) {
    kyc_cleanup_staged_files();
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fa_send_otp_response($e);
} catch (ApiException $e) {
    kyc_cleanup_staged_files();
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    send_json(false, ['errors' => $e->errors], $e->getMessage(), $e->status);
} catch (PDOException $e) {
    kyc_cleanup_staged_files();
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    send_json(false, [
        'error_code' => $e->getCode(),
        'details'    => $e->getMessage()
    ], 'Pelanggaran Aturan Bisnis ERP: ' . $e->getMessage(), 400);
} catch (Throwable $e) {
    kyc_cleanup_staged_files();
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    send_json(false, null, 'Internal Server Error: ' . $e->getMessage(), 500);
}