<?php
/**
 * api_accounting.php - Accounting extension untuk PT Rona Kopi Riau ERP.
 *
 * Dimuat dari api.php (lihat PATCH_ACCOUNTING.md, blok A2/A3):
 *     require_once __DIR__ . '/api_accounting.php';
 *     acct_route($pdo, $action, $reqData, $sessionUser);
 * Route yang dikenali diproses di sini lalu keluar lewat send_json(); action lain
 * dikembalikan ke switch ($action) milik api.php. Karena hook dipasang SEBELUM switch,
 * get_trial_balance dan pay_invoice versi lama di api.php menjadi tidak terpakai.
 *
 * Prasyarat: database/015_accounting_hardening.sql dan 016_customer_payment_upgrade.sql sudah dijalankan.
 * STATUS: ditulis tetapi BELUM DIJALANKAN (tidak ada PHP/MariaDB di lingkungan penyusun).
 * Wajib: `php -l api_accounting.php` dan uji manual sebelum dipakai.
 * Kompatibel PHP 7.1+ (tanpa match/str_contains/named arguments).
 */

if (is_file(__DIR__ . '/rona_kopi_patch/config/payment_storage.php')) {
    require_once __DIR__ . '/rona_kopi_patch/config/payment_storage.php';
}

// ============================================================================
// 0. HELPER UMUM
// ============================================================================

function acct_fail(string $message, int $status = 400): void
{
    send_json(false, null, $message, $status);
}

function acct_role_flags(array $user): array
{
    $role = strtolower(trim((string)($user['role'] ?? '')));
    return [
        'master'  => strpos($role, 'master') !== false || strpos($role, 'director') !== false,
        'finance' => strpos($role, 'finance') !== false,
    ];
}

function acct_has_module(array $user, array $modules): bool
{
    if (acct_role_flags($user)['master']) {
        return true;
    }
    $allowed = json_decode((string)($user['allowed_modules'] ?? '[]'), true);
    if (!is_array($allowed)) {
        return false;
    }
    foreach ($modules as $m) {
        if (in_array($m, $allowed, true)) {
            return true;
        }
    }
    return false;
}

function acct_clean_error(Throwable $e): string
{
    $msg = $e->getMessage();
    if ($e instanceof PDOException) {
        $state = (string)$e->getCode();
        if ($state === '42S02' || $state === '42S22') {
            return 'Struktur database belum lengkap: pastikan database/015_accounting_hardening.sql dan database/016_customer_payment_upgrade.sql sudah dijalankan. Detail: ' . $msg;
        }
        // Ambil teks SIGNAL / pesan MySQL setelah kode error numerik, mis. "... 1644 SR-17 VIOLATION: ..."
        if (preg_match('/\b\d{4}\s+(.+)$/s', $msg, $m)) {
            return trim($m[1]);
        }
    }
    return $msg;
}

function acct_today(PDO $pdo): string
{
    return (string)$pdo->query('SELECT CURDATE()')->fetchColumn();
}

function acct_date($value, ?string $default, string $label): ?string
{
    $v = trim((string)($value ?? ''));
    if ($v === '') {
        return $default;
    }
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        throw new InvalidArgumentException("{$label} harus berformat YYYY-MM-DD.");
    }
    return $v;
}

function acct_amount($value, string $label): float
{
    if (is_string($value)) {
        $value = trim($value);
    }
    if ($value === '' || $value === null) {
        $value = 0;
    }
    if (!is_numeric($value)) {
        throw new InvalidArgumentException("{$label} harus berupa angka.");
    }
    $f = round((float)$value, 2);
    if (!is_finite($f) || abs($f) > 9999999999999.0) {
        throw new InvalidArgumentException("{$label} di luar batas yang diizinkan.");
    }
    return $f;
}

function acct_text($value, string $label, int $min, int $max, bool $required): string
{
    $v = trim((string)($value ?? ''));
    $v = preg_replace('/\s+/u', ' ', $v);
    $len = function_exists('mb_strlen') ? mb_strlen($v) : strlen($v);
    if ($required && $len === 0) {
        throw new InvalidArgumentException("{$label} wajib diisi.");
    }
    if ($len > 0 && $len < $min) {
        throw new InvalidArgumentException("{$label} minimal {$min} karakter.");
    }
    if ($len > $max) {
        throw new InvalidArgumentException("{$label} maksimal {$max} karakter.");
    }
    return $v;
}

function acct_uid(): string
{
    return (string)($_SESSION['erp_user_id'] ?? '');
}

function acct_lock_date(PDO $pdo): ?string
{
    $v = $pdo->query("SELECT setting_date FROM accounting_settings WHERE setting_key = 'lock_date'")->fetchColumn();
    return $v ? (string)$v : null;
}

function acct_audit(PDO $pdo, string $table, string $recordId, string $action, $old, $new, array $user, ?string $sourceDoc = null): void
{
    $st = $pdo->prepare(
        'INSERT INTO audit_trail (table_name, record_id, action, old_state, new_state, actor_id, actor_role, ip_address, session_id, source_document)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $st->execute([
        $table,
        $recordId,
        $action,
        $old === null ? null : json_encode($old, JSON_UNESCAPED_UNICODE),
        $new === null ? null : json_encode($new, JSON_UNESCAPED_UNICODE),
        acct_uid() !== '' ? acct_uid() : null,
        isset($user['role']) ? (string)$user['role'] : null,
        $_SERVER['REMOTE_ADDR'] ?? null,
        session_id() ?: null,
        $sourceDoc,
    ]);
}

/**
 * Posting jurnal dengan accounting date. Urutan wajib sesuai trigger DB:
 * INSERT entry (draft) -> INSERT lines -> UPDATE is_posted = 1.
 * $lines = [[account_code, debit, credit, label], ...]. Pemanggil membuka transaksi.
 */
function acct_post_entry(PDO $pdo, string $source, string $sourceDoc, string $description, string $idemKey, ?string $actorId, array $lines, string $entryDate, string $seq = 'JE'): string
{
    $clean = [];
    $sumD = 0;
    $sumC = 0;
    foreach ($lines as $l) {
        $d = (int)round(((float)$l[1]) * 100);
        $c = (int)round(((float)$l[2]) * 100);
        if ($d < 0 || $c < 0 || ($d > 0 && $c > 0)) {
            throw new RuntimeException('Baris jurnal tidak valid: isi salah satu debit/kredit dan tidak boleh negatif.');
        }
        if ($d === 0 && $c === 0) {
            continue;
        }
        $clean[] = [(string)$l[0], $d / 100, $c / 100, (string)($l[3] ?? '')];
        $sumD += $d;
        $sumC += $c;
    }
    if (count($clean) < 2 || $sumD !== $sumC) {
        throw new RuntimeException('SR-17: jurnal tidak seimbang atau kurang dari dua baris (debit ' . ($sumD / 100) . ' vs kredit ' . ($sumC / 100) . ').');
    }

    $st = $pdo->prepare('SELECT next_doc_number(?) AS n');
    $st->execute([$seq]);
    $entryNo = (string)$st->fetch()['n'];

    $pdo->prepare(
        'INSERT INTO journal_entries (entry_number, source, source_document, entry_date, description, idempotency_key, is_posted, actor_id)
         VALUES (?, ?, ?, ?, ?, ?, 0, ?)'
    )->execute([$entryNo, $source, $sourceDoc, $entryDate, $description, $idemKey, $actorId !== '' ? $actorId : null]);
    $jeId = (int)$pdo->lastInsertId();

    $jl = $pdo->prepare('INSERT INTO journal_lines (entry_id, account_code, debit, credit, label) VALUES (?, ?, ?, ?, ?)');
    foreach ($clean as $l) {
        $jl->execute([$jeId, $l[0], $l[1], $l[2], $l[3]]);
    }
    $pdo->prepare('UPDATE journal_entries SET is_posted = 1 WHERE id = ?')->execute([$jeId]);
    return $entryNo;
}

/** Total debit/kredit per akun dari jurnal ter-posting, dengan filter tanggal opsional. */
function acct_sum_by_account(PDO $pdo, ?string $from, ?string $to, ?string $before = null): array
{
    $where = ['je.is_posted = 1'];
    $params = [];
    if ($from !== null) {
        $where[] = 'je.entry_date >= ?';
        $params[] = $from;
    }
    if ($to !== null) {
        $where[] = 'je.entry_date <= ?';
        $params[] = $to;
    }
    if ($before !== null) {
        $where[] = 'je.entry_date < ?';
        $params[] = $before;
    }
    $st = $pdo->prepare(
        'SELECT jl.account_code, SUM(jl.debit) AS d, SUM(jl.credit) AS c
           FROM journal_lines jl JOIN journal_entries je ON je.id = jl.entry_id
          WHERE ' . implode(' AND ', $where) . '
          GROUP BY jl.account_code'
    );
    $st->execute($params);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[(string)$r['account_code']] = ['d' => round((float)$r['d'], 2), 'c' => round((float)$r['c'], 2)];
    }
    return $out;
}

function acct_gl_balance(PDO $pdo, string $code): float
{
    $st = $pdo->prepare(
        'SELECT COALESCE(SUM(jl.debit - jl.credit), 0)
           FROM journal_lines jl JOIN journal_entries je ON je.id = jl.entry_id
          WHERE je.is_posted = 1 AND jl.account_code = ?'
    );
    $st->execute([$code]);
    return round((float)$st->fetchColumn(), 2);
}

// ============================================================================
// 1. ROUTER
// ============================================================================

function acct_route(PDO $pdo, string $action, array $req, ?array $user): void
{
    // action => [handler, modul yang boleh, kebijakan role (any|fin|master), POST-only?]
    $routes = [
        'get_trial_balance'        => ['acct_get_trial_balance',       ['accounting'], 'fin',    false],
        'get_general_ledger'       => ['acct_get_general_ledger',      ['accounting'], 'fin',    false],
        'get_profit_loss'          => ['acct_get_profit_loss',         ['accounting'], 'fin',    false],
        'get_balance_sheet'        => ['acct_get_balance_sheet',       ['accounting'], 'fin',    false],
        'get_gl_reconciliation'    => ['acct_get_gl_reconciliation',   ['accounting'], 'fin',    false],
        'get_vat_summary'          => ['acct_get_vat_summary',         ['accounting'], 'fin',    false],
        'get_accounting_settings'  => ['acct_get_settings',            ['accounting'], 'any',    false],
        'set_lock_date'            => ['acct_set_lock_date',           ['accounting'], 'master', true],
        'create_manual_journal'    => ['acct_create_manual_journal',   ['accounting'], 'fin',    true],
        'reverse_journal_entry'    => ['acct_reverse_journal_entry',   ['accounting'], 'fin',    true],
        'set_faktur_pajak'         => ['acct_set_faktur_pajak',        ['accounting'], 'fin',    true],
        'get_payments'             => ['acct_get_payments',            ['accounting'], 'any',    false],
        'get_payment_accounts'     => ['acct_get_payment_accounts',    ['accounting'], 'fin',    false],
        'get_payment_evidence'    => ['acct_get_payment_evidence',   ['accounting'], 'fin',    false],
        'request_customer_payment_otp' => ['acct_request_customer_payment_otp', ['accounting'], 'fin', true],
        'get_customer_payment_otps' => ['acct_get_customer_payment_otps', ['accounting'], 'fin', false],
        'get_customer_deposits'  => ['acct_get_customer_deposits',   ['accounting'], 'fin', false],
        'request_payment_reversal_otp' => ['acct_request_payment_reversal_otp', ['accounting'], 'fin', true],
        'reverse_customer_payment' => ['acct_reverse_customer_payment', ['accounting'], 'fin', true],
        'pay_invoice'              => ['acct_pay_invoice',             ['accounting'], 'fin',    true],
        'get_vendor_bills'         => ['acct_get_vendor_bills',        ['accounting'], 'any',    false],
        'create_vendor_bill'       => ['acct_create_vendor_bill',      ['accounting'], 'any',    true],
        'pay_vendor_bill'          => ['acct_pay_vendor_bill',         ['accounting'], 'any',    true],
        'get_credit_notes'         => ['acct_get_credit_notes',        ['accounting'], 'any',    false],
        'get_invoice_lines'        => ['acct_get_invoice_lines',       ['accounting'], 'any',    false],
        'get_invoice_detail'       => ['acct_get_invoice_detail',      ['accounting'], 'any',    false],
        'get_journal_detail'       => ['acct_get_journal_detail',      ['accounting'], 'any',    false],
        'export_journal'           => ['acct_export_journal',          ['accounting'], 'any',    true],
        'create_credit_note'       => ['acct_create_credit_note',      ['accounting'], 'any',    true],
        'get_internal_transfers'   => ['acct_get_internal_transfers',  ['inventory', 'accounting'], 'any', false],
        'create_internal_transfer' => ['acct_create_internal_transfer', ['inventory', 'accounting'], 'any', true],
    ];

    if (!isset($routes[$action])) {
        return; // bukan milik modul ini: lanjutkan ke switch ($action) di api.php
    }

    $user = $user ?: [];
    list($handler, $modules, $policy, $postOnly) = $routes[$action];

    if ($postOnly && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        acct_fail('Endpoint ini hanya mendukung metode POST.', 405);
    }
    if (!acct_has_module($user, $modules)) {
        acct_fail('Akses modul ditolak. Hubungi Master Account.', 403);
    }
    $flags = acct_role_flags($user);
    if ($policy === 'fin' && !$flags['master'] && !$flags['finance']) {
        acct_fail('Akses ditolak: aksi ini hanya untuk Master dan Finance.', 403);
    }
    if ($policy === 'master' && !$flags['master']) {
        acct_fail('Akses ditolak: aksi ini hanya untuk Master.', 403);
    }

    try {
        $handler($pdo, $req, $user);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        acct_fail(acct_clean_error($e), $e instanceof InvalidArgumentException ? 422 : 400);
    }
}

// ============================================================================
// 2. LAPORAN
// ============================================================================

/**
 * Trial Balance. Tanpa parameter = kumulatif (kompatibel dengan UI lama); date_from/date_to opsional.
 * Per akun: opening_* (saldo sebelum date_from), total_debit/total_credit (mutasi periode),
 * closing_* (saldo akhir). *_debit/*_credit adalah saldo bersih yang dipecah ke sisi normalnya,
 * dihitung dalam sen (integer) agar tidak terkena selisih pembulatan floating point.
 * balance/opening_balance tetap ada (bertanda: debit - kredit) demi kompatibilitas.
 */
function acct_get_trial_balance(PDO $pdo, array $req, array $user): void
{
    $from = acct_date($req['date_from'] ?? '', null, 'date_from');
    $to   = acct_date($req['date_to'] ?? '', null, 'date_to');
    if ($from !== null && $to !== null && $from > $to) {
        throw new InvalidArgumentException('date_from tidak boleh setelah date_to.');
    }
    $opening = $from !== null ? acct_sum_by_account($pdo, null, null, $from) : [];
    $period  = acct_sum_by_account($pdo, $from, $to, null);

    $cents = static function ($v): int {
        return (int)round(((float)$v) * 100);
    };
    $split = static function (int $net): array {
        return [$net > 0 ? $net / 100 : 0.0, $net < 0 ? -$net / 100 : 0.0];
    };

    $rows = [];
    foreach ($pdo->query('SELECT code, name, account_type FROM chart_of_accounts ORDER BY code ASC')->fetchAll() as $a) {
        $code = (string)$a['code'];
        $pd = $period[$code]['d'] ?? 0.0;
        $pc = $period[$code]['c'] ?? 0.0;
        $openNet  = $cents($opening[$code]['d'] ?? 0.0) - $cents($opening[$code]['c'] ?? 0.0);
        $closeNet = $openNet + $cents($pd) - $cents($pc);
        list($openD, $openC)   = $split($openNet);
        list($closeD, $closeC) = $split($closeNet);
        $rows[] = [
            'code'            => $code,
            'name'            => $a['name'],
            'account_type'    => $a['account_type'],
            'opening_balance' => $openNet / 100,
            'opening_debit'   => $openD,
            'opening_credit'  => $openC,
            'total_debit'     => $pd,
            'total_credit'    => $pc,
            'balance'         => $closeNet / 100,
            'closing_debit'   => $closeD,
            'closing_credit'  => $closeC,
        ];
    }
    send_json(true, $rows, 'Laporan Trial Balance berhasil diambil.');
}

function acct_get_general_ledger(PDO $pdo, array $req, array $user): void
{
    $code = trim((string)($req['account_code'] ?? ''));
    if ($code === '') {
        throw new InvalidArgumentException('account_code wajib diisi.');
    }
    $acc = $pdo->prepare('SELECT code, name, account_type FROM chart_of_accounts WHERE code = ?');
    $acc->execute([$code]);
    $account = $acc->fetch();
    if (!$account) {
        throw new InvalidArgumentException("Akun {$code} tidak ditemukan.");
    }
    $from = acct_date($req['date_from'] ?? '', null, 'date_from');
    $to   = acct_date($req['date_to'] ?? '', null, 'date_to');
    if ($from !== null && $to !== null && $from > $to) {
        throw new InvalidArgumentException('date_from tidak boleh setelah date_to.');
    }

    $opening = 0.0;
    if ($from !== null) {
        $o = acct_sum_by_account($pdo, null, null, $from);
        $opening = round(($o[$code]['d'] ?? 0.0) - ($o[$code]['c'] ?? 0.0), 2);
    }

    $where = ['je.is_posted = 1', 'jl.account_code = ?'];
    $params = [$code];
    if ($from !== null) {
        $where[] = 'je.entry_date >= ?';
        $params[] = $from;
    }
    if ($to !== null) {
        $where[] = 'je.entry_date <= ?';
        $params[] = $to;
    }
    $limit = 2000;
    $st = $pdo->prepare(
        'SELECT je.entry_date, je.entry_number, je.source, je.source_document, je.description, jl.label, jl.debit, jl.credit
           FROM journal_lines jl JOIN journal_entries je ON je.id = jl.entry_id
          WHERE ' . implode(' AND ', $where) . '
          ORDER BY je.entry_date ASC, je.id ASC, jl.id ASC
          LIMIT ' . ($limit + 1)
    );
    $st->execute($params);
    $lines = $st->fetchAll();
    $truncated = count($lines) > $limit;
    if ($truncated) {
        $lines = array_slice($lines, 0, $limit);
    }

    $running = $opening;
    foreach ($lines as &$l) {
        $running = round($running + (float)$l['debit'] - (float)$l['credit'], 2);
        $l['running_balance'] = $running;
    }
    unset($l);

    send_json(true, [
        'account'         => $account,
        'date_from'       => $from,
        'date_to'         => $to,
        'opening_balance' => $opening,
        'closing_balance' => $running,
        'truncated'       => $truncated,
        'lines'           => $lines,
    ], 'General Ledger berhasil diambil.');
}

function acct_get_profit_loss(PDO $pdo, array $req, array $user): void
{
    $today = acct_today($pdo);
    $from = acct_date($req['date_from'] ?? '', substr($today, 0, 8) . '01', 'date_from');
    $to   = acct_date($req['date_to'] ?? '', $today, 'date_to');
    if ($from > $to) {
        throw new InvalidArgumentException('date_from tidak boleh setelah date_to.');
    }
    $sums = acct_sum_by_account($pdo, $from, $to, null);

    $revenue = [];
    $cogs = [];
    $opex = [];
    $tRev = 0.0;
    $tCogs = 0.0;
    $tOpex = 0.0;
    $accs = $pdo->query("SELECT code, name, account_type FROM chart_of_accounts WHERE account_type IN ('Revenue','Expense') ORDER BY code ASC")->fetchAll();
    foreach ($accs as $a) {
        $code = (string)$a['code'];
        $d = $sums[$code]['d'] ?? 0.0;
        $c = $sums[$code]['c'] ?? 0.0;
        if ($d == 0.0 && $c == 0.0) {
            continue;
        }
        if ($a['account_type'] === 'Revenue') {
            $amt = round($c - $d, 2);
            $revenue[] = ['code' => $code, 'name' => $a['name'], 'amount' => $amt];
            $tRev += $amt;
        } elseif (substr($code, 0, 1) === '5') {
            $amt = round($d - $c, 2);
            $cogs[] = ['code' => $code, 'name' => $a['name'], 'amount' => $amt];
            $tCogs += $amt;
        } else {
            $amt = round($d - $c, 2);
            $opex[] = ['code' => $code, 'name' => $a['name'], 'amount' => $amt];
            $tOpex += $amt;
        }
    }
    $gross = round($tRev - $tCogs, 2);
    send_json(true, [
        'date_from'        => $from,
        'date_to'          => $to,
        'revenue'          => $revenue,
        'total_revenue'    => round($tRev, 2),
        'cost_of_sales'    => $cogs,
        'total_cost_of_sales' => round($tCogs, 2),
        'gross_profit'     => $gross,
        'operating_expenses' => $opex,
        'total_operating_expenses' => round($tOpex, 2),
        'net_profit'       => round($gross - $tOpex, 2),
    ], 'Profit & Loss berhasil diambil.');
}

function acct_get_balance_sheet(PDO $pdo, array $req, array $user): void
{
    $asOf = acct_date($req['as_of'] ?? '', acct_today($pdo), 'as_of');
    $sums = acct_sum_by_account($pdo, null, $asOf, null);

    $assets = [];
    $liab = [];
    $equity = [];
    $tA = 0.0;
    $tL = 0.0;
    $tE = 0.0;
    $earn = 0.0;
    foreach ($pdo->query('SELECT code, name, account_type FROM chart_of_accounts ORDER BY code ASC')->fetchAll() as $a) {
        $code = (string)$a['code'];
        $d = $sums[$code]['d'] ?? 0.0;
        $c = $sums[$code]['c'] ?? 0.0;
        $type = $a['account_type'];
        if ($type === 'Revenue') {
            $earn += ($c - $d);
            continue;
        }
        if ($type === 'Expense') {
            $earn -= ($d - $c);
            continue;
        }
        if ($d == 0.0 && $c == 0.0) {
            continue;
        }
        if ($type === 'Asset') {
            $amt = round($d - $c, 2);
            $assets[] = ['code' => $code, 'name' => $a['name'], 'amount' => $amt];
            $tA += $amt;
        } elseif ($type === 'Liability') {
            $amt = round($c - $d, 2);
            $liab[] = ['code' => $code, 'name' => $a['name'], 'amount' => $amt];
            $tL += $amt;
        } else {
            $amt = round($c - $d, 2);
            $equity[] = ['code' => $code, 'name' => $a['name'], 'amount' => $amt];
            $tE += $amt;
        }
    }
    $earn = round($earn, 2);
    $totalLE = round($tL + $tE + $earn, 2);
    send_json(true, [
        'as_of'             => $asOf,
        'assets'            => $assets,
        'total_assets'      => round($tA, 2),
        'liabilities'       => $liab,
        'total_liabilities' => round($tL, 2),
        'equity'            => $equity,
        'total_equity'      => round($tE, 2),
        'cumulative_earnings' => $earn,
        'total_liabilities_equity' => $totalLE,
        'difference'        => round($tA - $totalLE, 2),
        'note'              => 'Belum ada proses year-end closing; laba/rugi kumulatif seluruh periode sampai tanggal ini ditampilkan sebagai Cumulative Earnings.',
    ], 'Balance Sheet berhasil diambil.');
}

/** Kontrol GL vs subledger. Selisih bukan otomatis salah; baca kolom note sebelum mengoreksi. */
function acct_get_gl_reconciliation(PDO $pdo, array $req, array $user): void
{
    $rows = [];
    $add = function (string $check, float $gl, float $sub, string $note) use (&$rows) {
        $diff = round($gl - $sub, 2);
        $rows[] = [
            'check'            => $check,
            'gl_amount'        => round($gl, 2),
            'subledger_amount' => round($sub, 2),
            'difference'       => $diff,
            'status'           => abs($diff) <= 0.01 ? 'OK' : 'MISMATCH',
            'note'             => $note,
        ];
    };

    $arSub = (float)$pdo->query("SELECT COALESCE(SUM(gross_amount - amount_paid), 0) FROM invoices WHERE status IN ('Posted','Partial','Paid')")->fetchColumn()
           - (float)$pdo->query("SELECT COALESCE(SUM(gross_amount), 0) FROM credit_notes WHERE status = 'Return Validated'")->fetchColumn();
    $add('1100 Accounts Receivable vs invoice terbuka - credit note', acct_gl_balance($pdo, '1100'), $arSub,
        'Invoice Cancelled tidak punya jurnal pembalik dan akan terlihat sebagai selisih.');

    $apSub = (float)$pdo->query("SELECT COALESCE(SUM(gross_amount - amount_paid), 0) FROM vendor_bills WHERE status IN ('Posted','Partial','Paid')")->fetchColumn();
    $add('2010 Accounts Payable vs vendor bill terbuka', -acct_gl_balance($pdo, '2010'), $apSub, '');

    $stockSub = (float)$pdo->query('SELECT COALESCE(SUM(ROUND(i.on_hand * p.standard_cost, 2)), 0) FROM inventory_stock i JOIN products p ON p.sku = i.sku')->fetchColumn();
    $add('1130 Stock Valuation vs on-hand x standard cost', acct_gl_balance($pdo, '1130'), $stockSub, '');

    $grniSub = (float)$pdo->query("SELECT COALESCE(SUM(ROUND(qty_accepted * unit_price, 2)), 0) FROM purchase_orders WHERE is_billed = 0 AND status <> 'Cancelled'")->fetchColumn();
    $add('2020 Stock Interim (GRNI) vs PO diterima belum di-bill', -acct_gl_balance($pdo, '2020'), $grniSub,
        'Indikatif: PO yang sudah di-bill lalu menerima barang lagi akan terlihat sebagai selisih.');

    $unbal = (int)$pdo->query(
        'SELECT COUNT(*) FROM (SELECT je.id FROM journal_entries je JOIN journal_lines jl ON jl.entry_id = je.id
          WHERE je.is_posted = 1 GROUP BY je.id HAVING ROUND(SUM(jl.debit) - SUM(jl.credit), 2) <> 0) x'
    )->fetchColumn();
    $add('Jurnal ter-posting yang tidak balance', (float)$unbal, 0.0, 'Harus 0; trigger SR-17 seharusnya mencegahnya.');

    $noJe = (int)$pdo->query(
        "SELECT COUNT(*) FROM invoices i WHERE i.status IN ('Posted','Partial','Paid')
            AND NOT EXISTS (SELECT 1 FROM journal_entries je WHERE je.source = 'Sales' AND je.source_document = i.id AND je.is_posted = 1)"
    )->fetchColumn();
    $add('Invoice aktif tanpa jurnal Sales', (float)$noJe, 0.0, 'Harus 0.');

    send_json(true, $rows, 'Rekonsiliasi GL vs subledger berhasil dihitung.');
}

/** Ringkasan PPN Keluaran/Masukan + daftar dokumen tanpa nomor Faktur Pajak. */
function acct_get_vat_summary(PDO $pdo, array $req, array $user): void
{
    $today = acct_today($pdo);
    $from = acct_date($req['date_from'] ?? '', substr($today, 0, 8) . '01', 'date_from');
    $to   = acct_date($req['date_to'] ?? '', $today, 'date_to');
    if ($from > $to) {
        throw new InvalidArgumentException('date_from tidak boleh setelah date_to.');
    }

    $st = $pdo->prepare(
        "SELECT COUNT(*) AS n, COALESCE(SUM(net_amount),0) AS net, COALESCE(SUM(dpp_nilai_lain),0) AS dpp, COALESCE(SUM(vat_amount),0) AS vat
           FROM invoices WHERE status <> 'Cancelled' AND DATE(COALESCE(posted_at, created_at)) BETWEEN ? AND ?"
    );
    $st->execute([$from, $to]);
    $out = $st->fetch();

    $st = $pdo->prepare(
        "SELECT COALESCE(SUM(net_amount),0) AS net, COALESCE(SUM(vat_amount),0) AS vat
           FROM credit_notes WHERE status = 'Return Validated' AND DATE(validated_at) BETWEEN ? AND ?"
    );
    $st->execute([$from, $to]);
    $cn = $st->fetch();

    $st = $pdo->prepare(
        "SELECT COUNT(*) AS n, COALESCE(SUM(net_amount),0) AS net, COALESCE(SUM(vat_amount),0) AS vat
           FROM vendor_bills WHERE status <> 'Cancelled' AND DATE(COALESCE(posted_at, created_at)) BETWEEN ? AND ?"
    );
    $st->execute([$from, $to]);
    $in = $st->fetch();

    $st = $pdo->prepare(
        "SELECT i.id, c.name AS customer_name, i.net_amount, i.vat_amount, DATE(COALESCE(i.posted_at, i.created_at)) AS invoice_date
           FROM invoices i JOIN contacts c ON c.id = i.customer_id
          WHERE i.status <> 'Cancelled' AND i.faktur_pajak_no IS NULL
            AND DATE(COALESCE(i.posted_at, i.created_at)) BETWEEN ? AND ?
          ORDER BY i.id ASC LIMIT 100"
    );
    $st->execute([$from, $to]);
    $missingOut = $st->fetchAll();

    $st = $pdo->prepare(
        "SELECT b.id, c.name AS vendor_name, b.net_amount, b.vat_amount, DATE(COALESCE(b.posted_at, b.created_at)) AS bill_date
           FROM vendor_bills b JOIN contacts c ON c.id = b.vendor_id
          WHERE b.status <> 'Cancelled' AND b.vendor_faktur_no IS NULL AND b.vat_amount > 0
            AND DATE(COALESCE(b.posted_at, b.created_at)) BETWEEN ? AND ?
          ORDER BY b.id ASC LIMIT 100"
    );
    $st->execute([$from, $to]);
    $missingIn = $st->fetchAll();

    $outVat = round((float)$out['vat'] - (float)$cn['vat'], 2);
    $inVat  = round((float)$in['vat'], 2);
    $byDpp  = round((float)$out['dpp'] * 0.12, 2);

    send_json(true, [
        'date_from' => $from,
        'date_to'   => $to,
        'output' => [
            'invoice_count'   => (int)$out['n'],
            'net_sales'       => round((float)$out['net'], 2),
            'dpp_nilai_lain'  => round((float)$out['dpp'], 2),
            'vat_recorded'    => round((float)$out['vat'], 2),
            'vat_12pct_x_dpp' => $byDpp,
            'rounding_diff'   => round($byDpp - (float)$out['vat'], 2),
            'credit_note_vat' => round((float)$cn['vat'], 2),
            'vat_output_net'  => $outVat,
        ],
        'input' => [
            'bill_count' => (int)$in['n'],
            'net'        => round((float)$in['net'], 2),
            'vat_input'  => $inVat,
        ],
        'vat_payable_estimate' => round($outVat - $inVat, 2),
        'gl_vat_output_2030'   => round(-acct_gl_balance($pdo, '2030'), 2),
        'gl_vat_input_1140'    => acct_gl_balance($pdo, '1140'),
        'invoices_without_faktur'      => $missingOut,
        'vendor_bills_without_faktur'  => $missingIn,
        'note' => 'Estimasi dari dokumen pada rentang tanggal; bukan SPT Masa PPN. PPN Masukan hanya dapat dikreditkan bila Faktur Pajak vendor sah. Settlement PPN ke akun 2050 dilakukan lewat jurnal manual.',
    ], 'Ringkasan PPN berhasil dihitung.');
}

// ============================================================================
// 3. SETTINGS, MANUAL JOURNAL, REVERSAL
// ============================================================================

function acct_get_settings(PDO $pdo, array $req, array $user): void
{
    send_json(true, ['lock_date' => acct_lock_date($pdo), 'today' => acct_today($pdo)], 'Pengaturan accounting berhasil diambil.');
}

function acct_set_lock_date(PDO $pdo, array $req, array $user): void
{
    $raw = trim((string)($req['lock_date'] ?? ''));
    $new = $raw === '' ? null : acct_date($raw, null, 'lock_date');
    if ($new !== null && $new >= acct_today($pdo)) {
        throw new InvalidArgumentException('Lock date harus lebih awal dari hari ini (jurnal hari ini tetap harus bisa diposting).');
    }
    $old = acct_lock_date($pdo);

    $pdo->beginTransaction();
    $pdo->prepare(
        "INSERT INTO accounting_settings (setting_key, setting_date, setting_text, updated_by)
         VALUES ('lock_date', ?, 'Jurnal bertanggal pada/sebelum tanggal ini tidak boleh diposting', ?)
         ON DUPLICATE KEY UPDATE setting_date = VALUES(setting_date), updated_by = VALUES(updated_by)"
    )->execute([$new, acct_uid() !== '' ? acct_uid() : null]);
    acct_audit($pdo, 'accounting_settings', 'lock_date', 'ACC_LOCK_DATE', ['lock_date' => $old], ['lock_date' => $new], $user);
    $pdo->commit();

    send_json(true, ['lock_date' => $new], $new === null ? 'Lock date dihapus.' : "Periode sampai {$new} dikunci.");
}

function acct_create_manual_journal(PDO $pdo, array $req, array $user): void
{
    $today = acct_today($pdo);
    $date  = acct_date($req['entry_date'] ?? '', $today, 'entry_date');
    if ($date > $today) {
        throw new InvalidArgumentException('Tanggal jurnal tidak boleh di masa depan.');
    }
    $desc = acct_text($req['description'] ?? '', 'Deskripsi', 3, 400, true);
    $lock = acct_lock_date($pdo);
    if ($lock !== null && $date <= $lock) {
        throw new InvalidArgumentException("Periode sampai {$lock} sudah dikunci; pilih tanggal setelahnya.");
    }

    $lines = $req['lines'] ?? null;
    if (!is_array($lines) || count($lines) < 2 || count($lines) > 50) {
        throw new InvalidArgumentException('Jurnal manual membutuhkan 2 sampai 50 baris.');
    }

    // Akun kontrol/subledger hanya boleh bergerak lewat dokumen (invoice, bill, stok, MO), bukan manual.
    $blocked = ['1100', '2010', '1130', '2020', '1200'];
    $valid = [];
    foreach ($pdo->query('SELECT code FROM chart_of_accounts WHERE is_active = 1')->fetchAll(PDO::FETCH_COLUMN) as $c) {
        $valid[(string)$c] = true;
    }

    $prepared = [];
    $sumD = 0;
    $sumC = 0;
    foreach (array_values($lines) as $i => $l) {
        $n = $i + 1;
        if (!is_array($l)) {
            throw new InvalidArgumentException("Baris {$n} tidak valid.");
        }
        $code = trim((string)($l['account_code'] ?? ''));
        if (!isset($valid[$code])) {
            throw new InvalidArgumentException("Baris {$n}: akun {$code} tidak ditemukan atau nonaktif.");
        }
        if (in_array($code, $blocked, true)) {
            throw new InvalidArgumentException("Baris {$n}: akun {$code} adalah akun kontrol dan hanya bergerak lewat dokumen (invoice, vendor bill, stok, MO).");
        }
        $deb = acct_amount($l['debit'] ?? 0, "Debit baris {$n}");
        $cre = acct_amount($l['credit'] ?? 0, "Kredit baris {$n}");
        if ($deb < 0 || $cre < 0 || ($deb > 0 && $cre > 0) || ($deb == 0.0 && $cre == 0.0)) {
            throw new InvalidArgumentException("Baris {$n}: isi salah satu debit atau kredit dengan nilai positif.");
        }
        $label = acct_text($l['label'] ?? '', "Label baris {$n}", 0, 200, false);
        $prepared[] = [$code, $deb, $cre, $label !== '' ? $label : $desc];
        $sumD += (int)round($deb * 100);
        $sumC += (int)round($cre * 100);
    }
    if ($sumD !== $sumC) {
        throw new InvalidArgumentException('Jurnal tidak seimbang: total debit ' . ($sumD / 100) . ' vs kredit ' . ($sumC / 100) . '.');
    }

    $reqId = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($req['request_id'] ?? ''));
    $idem  = 'MANUAL:' . ($reqId !== '' ? substr($reqId, 0, 60) : bin2hex(random_bytes(8)));

    $pdo->beginTransaction();
    try {
        $entryNo = acct_post_entry($pdo, 'Manual', 'MANUAL', $desc, $idem, acct_uid(), $prepared, $date, 'MJE');
        acct_audit($pdo, 'journal_entries', $entryNo, 'MANUAL_JOURNAL', null,
            ['entry_date' => $date, 'description' => $desc, 'lines' => $prepared], $user, $entryNo);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ((string)$e->getCode() === '23000' && strpos($e->getMessage(), 'uq_je_idem') !== false) {
            throw new RuntimeException('Jurnal dengan request_id ini sudah pernah diposting.');
        }
        throw $e;
    }
    send_json(true, ['entry_number' => $entryNo, 'entry_date' => $date], "Jurnal manual {$entryNo} berhasil diposting.");
}

function acct_reverse_journal_entry(PDO $pdo, array $req, array $user): void
{
    $entryNo = trim((string)($req['entry_number'] ?? ''));
    if ($entryNo === '') {
        throw new InvalidArgumentException('entry_number wajib diisi.');
    }
    $reason = acct_text($req['reason'] ?? '', 'Alasan', 5, 300, true);
    $today  = acct_today($pdo);
    $date   = acct_date($req['reversal_date'] ?? '', $today, 'reversal_date');
    if ($date > $today) {
        throw new InvalidArgumentException('Tanggal reversal tidak boleh di masa depan.');
    }
    $lock = acct_lock_date($pdo);
    if ($lock !== null && $date <= $lock) {
        throw new InvalidArgumentException("Periode sampai {$lock} sudah dikunci; pilih tanggal setelahnya.");
    }

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT id, entry_number, source, entry_date, is_posted, idempotency_key, description FROM journal_entries WHERE entry_number = ? FOR UPDATE');
        $st->execute([$entryNo]);
        $je = $st->fetch();
        if (!$je) {
            throw new InvalidArgumentException("Jurnal {$entryNo} tidak ditemukan.");
        }
        if ((int)$je['is_posted'] !== 1) {
            throw new InvalidArgumentException('Hanya jurnal ter-posting yang dapat dibalik.');
        }
        if ($je['source'] !== 'Manual') {
            throw new InvalidArgumentException('Hanya jurnal manual yang dapat dibalik dari sini. Koreksi dokumen (invoice, bill, pengiriman) harus lewat credit note/retur agar subledger tetap sinkron.');
        }
        if (strpos((string)$je['idempotency_key'], 'REV:') === 0) {
            throw new InvalidArgumentException('Jurnal reversal tidak dapat dibalik lagi.');
        }
        if ($date < (string)$je['entry_date']) {
            throw new InvalidArgumentException('Tanggal reversal tidak boleh lebih awal dari tanggal jurnal asal (' . $je['entry_date'] . ').');
        }

        $ls = $pdo->prepare('SELECT account_code, debit, credit, label FROM journal_lines WHERE entry_id = ? ORDER BY id ASC');
        $ls->execute([(int)$je['id']]);
        $reversed = [];
        foreach ($ls->fetchAll() as $l) {
            $reversed[] = [(string)$l['account_code'], (float)$l['credit'], (float)$l['debit'], 'Reversal: ' . ($l['label'] ?? '')];
        }

        $newNo = acct_post_entry(
            $pdo, 'Manual', $entryNo,
            'Reversal of ' . $entryNo . ': ' . $reason,
            'REV:' . (int)$je['id'], acct_uid(), $reversed, $date, 'MJE'
        );
        acct_audit($pdo, 'journal_entries', $entryNo, 'REVERSE_JOURNAL', ['entry_number' => $entryNo],
            ['reversal_entry' => $newNo, 'reason' => $reason, 'reversal_date' => $date], $user, $newNo);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ((string)$e->getCode() === '23000' && strpos($e->getMessage(), 'uq_je_idem') !== false) {
            throw new RuntimeException("Jurnal {$entryNo} sudah pernah dibalik.");
        }
        throw $e;
    }
    send_json(true, ['reversal_entry' => $newNo], "Jurnal {$entryNo} dibalik dengan {$newNo}.");
}

// ============================================================================
// 4. PAYMENTS (customer + vendor)
// ============================================================================

function acct_get_payments(PDO $pdo, array $req, array $user): void
{
    $rows = $pdo->query(
        'SELECT p.id, p.payment_type, p.partner_id, c.name AS partner_name, p.invoice_id, p.vendor_bill_id,
                p.payment_date, p.amount, CASE WHEN p.applied_amount IS NULL OR p.applied_amount=0 THEN p.amount ELSE p.applied_amount END AS applied_amount, p.method, p.account_code, p.reference, p.evidence_path, p.notes, p.status, p.reversed_at, p.reversal_reason, p.reversal_journal_entry_number, p.journal_entry_number, p.created_at
           FROM payments p JOIN contacts c ON c.id = p.partner_id
          ORDER BY p.created_at DESC, p.id DESC LIMIT 300'
    )->fetchAll();
    send_json(true, $rows, 'Daftar pembayaran berhasil diambil.');
}

function acct_run_payment(PDO $pdo, array $req, string $procedure, string $docKey, string $docLabel, string $verb): void
{
    $docId = trim((string)($req[$docKey] ?? ''));
    if ($docId === '') {
        throw new InvalidArgumentException("{$docKey} wajib diisi.");
    }
    $amount = acct_amount($req['amount'] ?? 0, 'Nominal pembayaran');
    if ($amount <= 0) {
        throw new InvalidArgumentException('Nominal pembayaran harus lebih dari 0.');
    }
    $date   = acct_date($req['payment_date'] ?? '', null, 'payment_date');
    $method = trim((string)($req['method'] ?? '')) !== '' ? trim((string)$req['method']) : 'Bank Transfer';
    if (!in_array($method, ['Bank Transfer', 'Cash', 'Other'], true)) {
        throw new InvalidArgumentException('Metode pembayaran harus Bank Transfer, Cash, atau Other.');
    }
    $ref = acct_text($req['reference'] ?? '', 'Referensi', 0, 100, false);

    $st = $pdo->prepare("CALL {$procedure}(?, ?, ?, ?, ?, ?, @out_pay_id)");
    $st->execute([$docId, $amount, $date, $method, $ref !== '' ? $ref : null, acct_uid() !== '' ? acct_uid() : null]);
    $row = $st->fetch();
    $st->closeCursor();
    $payId = is_array($row) && isset($row['payment_id']) ? $row['payment_id'] : $pdo->query('SELECT @out_pay_id')->fetchColumn();

    send_json(true, [
        $docKey            => $docId,
        'payment_id'       => $payId,
        'amount'           => $amount,
        'remaining_balance'=> is_array($row) ? ($row['remaining_balance'] ?? null) : null,
    ], "Pembayaran {$payId} untuk {$docLabel} {$docId} berhasil {$verb}.");
}

function acct_payment_storage_dir(): string
{
    if (function_exists('rona_kopi_payment_storage_path')) return rona_kopi_payment_storage_path();
    $configured = getenv('RONA_KOPI_PAYMENT_STORAGE');
    if ($configured === false || trim($configured) === '') $configured = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'RonaKopi_Data' . DIRECTORY_SEPARATOR . 'payment_evidence';
    return rtrim($configured, DIRECTORY_SEPARATOR);
}

function acct_payment_actor(array $user): string
{
    $flags = acct_role_flags($user);
    if (!$flags['master'] && !$flags['finance']) {
        acct_fail('Hanya Finance/Master yang boleh mencatat pembayaran.', 403);
    }
    return acct_uid();
}

function acct_payment_context(PDO $pdo, array $req): string
{
    $method=trim((string)($req['method']??''));
    if (!in_array($method,['Bank Transfer','Cash','Other'],true)) throw new InvalidArgumentException('Metode pembayaran tidak valid.');
    $account=acct_text($req['account_code']??'','Akun kas/bank',1,10,true);
    $date=acct_date($req['payment_date']??'',acct_today($pdo),'Tanggal pembayaran');
    if ($date>acct_today($pdo)) throw new InvalidArgumentException('Tanggal pembayaran tidak boleh di masa depan.');
    $reference=acct_text($req['reference']??'','Referensi',0,100,false);
    $notes=acct_text($req['notes']??'','Catatan',0,1000,false);
    $acc=$pdo->prepare("SELECT code,name FROM chart_of_accounts WHERE code=? AND is_active=1 AND account_type='Asset' AND (code IN ('1010','1020') OR LOWER(name) LIKE '%bank%' OR LOWER(name) LIKE '%cash%' OR LOWER(name) LIKE '%kas%')");
    $acc->execute([$account]); $accountRow=$acc->fetch(PDO::FETCH_ASSOC);
    if (!$accountRow) throw new InvalidArgumentException('Akun kas/bank tidak valid.');
    $accountName=strtolower((string)$accountRow['name']);
    if ($method==='Cash' && $account!=='1020' && strpos($accountName,'cash')===false && strpos($accountName,'kas')===false) throw new InvalidArgumentException('Metode Cash harus menggunakan akun kas.');
    if ($method==='Bank Transfer' && $account!=='1010' && strpos($accountName,'bank')===false) throw new InvalidArgumentException('Metode Bank Transfer harus menggunakan akun bank.');
    return json_encode(['method'=>$method,'account_code'=>$account,'payment_date'=>$date,'reference'=>$reference,'notes'=>$notes],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}

function acct_payment_otp_create(PDO $pdo, array $user, string $purpose, string $invoiceId, float $amount, ?string $paymentId = null, string $context = ''): array
{
    $actor = acct_payment_actor($user);
    if (!function_exists('fa_encrypt')) {
        throw new RuntimeException('Modul enkripsi Finance OTP tidak tersedia.');
    }
    $otpId = bin2hex(random_bytes(16));
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $encrypted = fa_encrypt($code, $otpId);
    $st = $pdo->prepare("INSERT INTO customer_payment_otp (token_id, purpose, invoice_id, payment_id, actor_id, amount, context_hash, otp_code_enc, expires_at, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE), 'Pending')");
    $st->execute([$otpId, $purpose, $invoiceId !== '' ? $invoiceId : null, $paymentId, $actor, $amount, $context !== '' ? hash('sha256', $context) : null, $encrypted]);
    return ['otp_id' => $otpId, 'expires_in_seconds' => 600, 'purpose' => $purpose];
}

function acct_get_payment_accounts(PDO $pdo, array $req, array $user): void
{
    $rows = $pdo->query("SELECT code, name, account_type FROM chart_of_accounts WHERE is_active=1 AND account_type='Asset' AND (code IN ('1010','1020') OR LOWER(name) LIKE '%bank%' OR LOWER(name) LIKE '%cash%' OR LOWER(name) LIKE '%kas%') ORDER BY code")->fetchAll(PDO::FETCH_ASSOC);
    send_json(true, $rows, 'Akun kas/bank berhasil diambil.');
}

function acct_request_customer_payment_otp(PDO $pdo, array $req, array $user): void
{
    $invoiceId = acct_text($req['invoice_id'] ?? '', 'Invoice', 1, 30, true);
    $amount = acct_amount($req['amount'] ?? 0, 'Nominal pembayaran');
    if ($amount <= 0) throw new InvalidArgumentException('Nominal pembayaran harus lebih dari 0.');
    $st = $pdo->prepare("SELECT id FROM invoices WHERE id=? AND status IN ('Posted','Partial')");
    $st->execute([$invoiceId]);
    if (!$st->fetchColumn()) throw new InvalidArgumentException('Invoice tidak ditemukan atau sudah ditutup.');
    $context=acct_payment_context($pdo,$req);
    $data = acct_payment_otp_create($pdo, $user, 'Payment', $invoiceId, $amount, null, $context);
    send_json(true, $data, 'OTP pembayaran dibuat. Buka panel Finance OTP untuk melihat kode.');
}

function acct_get_customer_payment_otps(PDO $pdo, array $req, array $user): void
{
    if (!function_exists('fa_decrypt')) throw new RuntimeException('Modul enkripsi Finance OTP tidak tersedia.');
    $st = $pdo->prepare("SELECT token_id, purpose, invoice_id, payment_id, amount, otp_code_enc, expires_at, created_at FROM customer_payment_otp WHERE status='Pending' AND actor_id=? AND expires_at > NOW() ORDER BY created_at DESC LIMIT 30");
    $st->execute([acct_uid()]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $code = fa_decrypt((string)$r['otp_code_enc'], (string)$r['token_id']);
        if ($code === null) continue;
        $out[] = ['otp_id'=>$r['token_id'], 'purpose'=>$r['purpose'], 'invoice_id'=>$r['invoice_id'], 'payment_id'=>$r['payment_id'], 'amount'=>(float)$r['amount'], 'otp'=>$code, 'expires_at'=>$r['expires_at'], 'created_at'=>$r['created_at']];
    }
    send_json(true, $out, 'Panel Finance OTP. Kode hanya dapat dilihat Finance/Master.');
}

function acct_get_payment_evidence(PDO $pdo, array $req, array $user): void
{
    $paymentId=acct_text($req['payment_id']??'','Payment ID',1,30,true);
    $st=$pdo->prepare('SELECT evidence_path FROM payments WHERE id=?'); $st->execute([$paymentId]);
    $name=$st->fetchColumn();
    if (!$name) acct_fail('Bukti pembayaran tidak ditemukan.',404);
    $name=basename((string)$name); $path=acct_payment_storage_dir().DIRECTORY_SEPARATOR.$name;
    if (!is_file($path)) acct_fail('File bukti pembayaran tidak tersedia pada storage.',404);
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($path);
    if (!in_array($mime,['image/jpeg','image/png','application/pdf'],true)) acct_fail('Tipe file bukti tidak diizinkan.',415);
    header('Content-Type: '.$mime); header('X-Content-Type-Options: nosniff'); header('Content-Length: '.filesize($path));
    header('Content-Disposition: inline; filename="'.rawurlencode($name).'"'); header('Cache-Control: private, no-store');
    readfile($path); exit;
}

function acct_get_customer_deposits(PDO $pdo, array $req, array $user): void
{
    $customerId = trim((string)($req['customer_id'] ?? ''));
    $sql = "SELECT c.id AS customer_id, c.name AS customer_name, COALESCE(SUM(d.amount),0) AS deposit_balance FROM contacts c LEFT JOIN customer_deposit_ledger d ON d.customer_id=c.id WHERE c.contact_type IN ('Customer','Both')";
    $params=[];
    if ($customerId !== '') { $sql .= ' AND c.id=?'; $params[]=$customerId; }
    $sql .= ' GROUP BY c.id,c.name ORDER BY c.name';
    $st=$pdo->prepare($sql); $st->execute($params);
    send_json(true, $st->fetchAll(PDO::FETCH_ASSOC), 'Saldo deposit pelanggan berhasil diambil.');
}

function acct_request_payment_reversal_otp(PDO $pdo, array $req, array $user): void
{
    $paymentId = acct_text($req['payment_id'] ?? '', 'Payment ID', 1, 30, true);
    $reason = acct_text($req['reason'] ?? '', 'Alasan reversal', 5, 500, true);
    $st=$pdo->prepare("SELECT id, invoice_id, amount FROM payments WHERE id=? AND status='Posted'");
    $st->execute([$paymentId]); $p=$st->fetch(PDO::FETCH_ASSOC);
    if (!$p) throw new InvalidArgumentException('Pembayaran tidak ditemukan atau sudah di-reverse.');
    $data=acct_payment_otp_create($pdo,$user,'Reversal',(string)($p['invoice_id']??''),(float)$p['amount'],$paymentId,$reason);
    $data['reason']=$reason;
    send_json(true,$data,'OTP reversal dibuat. Buka panel Finance OTP untuk melihat kode.');
}

function acct_save_payment_evidence(): string
{
    if (empty($_FILES['evidence']) || !is_array($_FILES['evidence'])) throw new InvalidArgumentException('Bukti pembayaran wajib diunggah.');
    $f=$_FILES['evidence'];
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new InvalidArgumentException('Upload bukti pembayaran gagal.');
    if ((int)$f['size'] <= 0 || (int)$f['size'] > 10*1024*1024) throw new InvalidArgumentException('Ukuran bukti pembayaran maksimal 10 MB.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $map=['image/jpeg'=>'jpg','image/png'=>'png','application/pdf'=>'pdf'];
    if (!isset($map[$mime])) throw new InvalidArgumentException('Format bukti harus JPG, PNG, atau PDF.');
    $dir=acct_payment_storage_dir();
    if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('Folder penyimpanan bukti tidak dapat dibuat.');
    $name='evidence_'.date('Ymd_His').'_'.bin2hex(random_bytes(8)).'.'.$map[$mime];
    if (!move_uploaded_file($f['tmp_name'],$dir.DIRECTORY_SEPARATOR.$name)) throw new RuntimeException('Bukti pembayaran gagal disimpan.');
    return $name;
}

function acct_pay_invoice(PDO $pdo, array $req, array $user): void
{
    $actor=acct_payment_actor($user);
    $invoiceId=acct_text($req['invoice_id']??'','Invoice',1,30,true);
    $amount=acct_amount($req['amount']??0,'Nominal pembayaran');
    if ($amount<=0) throw new InvalidArgumentException('Nominal pembayaran harus lebih dari 0.');
    $date=acct_date($req['payment_date']??'',acct_today($pdo),'Tanggal pembayaran');
    if ($date>acct_today($pdo)) throw new InvalidArgumentException('Tanggal pembayaran tidak boleh di masa depan.');
    $locked=acct_lock_date($pdo); if ($locked !== null && $date <= $locked) throw new InvalidArgumentException('Tanggal pembayaran berada pada periode accounting yang sudah dikunci.');
    $method=trim((string)($req['method']??''));
    if (!in_array($method,['Bank Transfer','Cash','Other'],true)) throw new InvalidArgumentException('Metode pembayaran tidak valid.');
    $account=acct_text($req['account_code']??'','Akun kas/bank',1,10,true);
    $reference=acct_text($req['reference']??'','Referensi',0,100,false);
    $notes=acct_text($req['notes']??'','Catatan',0,1000,false);
    $otpId=acct_text($req['otp_id']??'','OTP ID',32,32,true);
    $otp=acct_text($req['otp']??'','Finance OTP',6,6,true);
    $pdo->beginTransaction();
    $st=$pdo->prepare("SELECT * FROM customer_payment_otp WHERE token_id=? AND purpose='Payment' AND invoice_id=? AND actor_id=? AND status='Pending' AND expires_at>NOW() FOR UPDATE");
    $st->execute([$otpId,$invoiceId,$actor]); $challenge=$st->fetch(PDO::FETCH_ASSOC);
    if (!$challenge || !function_exists('fa_decrypt')) throw new InvalidArgumentException('OTP tidak valid atau kedaluwarsa.');
    $expected=fa_decrypt((string)$challenge['otp_code_enc'],$otpId);
    if (!is_string($expected) || !hash_equals($expected,$otp)) {
        $pdo->prepare("UPDATE customer_payment_otp SET status=IF(attempts>=4,'Locked',status), attempts=attempts+1 WHERE token_id=?")->execute([$otpId]);
        $pdo->commit();
        throw new InvalidArgumentException('Finance OTP salah.');
    }
    if (abs((float)$challenge['amount']-$amount)>0.009) throw new InvalidArgumentException('Nominal pembayaran berubah. Minta OTP baru.');
    $context=acct_payment_context($pdo,$req);
    if (!hash_equals((string)$challenge['context_hash'],hash('sha256',$context))) throw new InvalidArgumentException('Detail pembayaran berubah setelah OTP diminta. Minta OTP baru.');
    $evidence=acct_save_payment_evidence();
    try {
        $st=$pdo->prepare("SELECT gross_amount,amount_paid,status,customer_id,DATE(COALESCE(posted_at,created_at)) invoice_date FROM invoices WHERE id=? FOR UPDATE");
        $st->execute([$invoiceId]); $inv=$st->fetch(PDO::FETCH_ASSOC);
        if (!$inv || !in_array($inv['status'],['Posted','Partial'],true)) throw new InvalidArgumentException('Invoice tidak ditemukan atau sudah lunas/ditutup.');
        if ($date<$inv['invoice_date']) throw new InvalidArgumentException('Tanggal pembayaran tidak boleh sebelum tanggal invoice.');
        $outstanding=max(0,round((float)$inv['gross_amount']-(float)$inv['amount_paid'],2));
        $applied=min($amount,$outstanding); $excess=round($amount-$applied,2);
        $payId=(string)$pdo->query("SELECT next_doc_number('PAY')")->fetchColumn();
        $je=acct_post_entry($pdo,'Payment',$invoiceId,'Customer payment '.$payId.' for '.$invoiceId,'PAY:'.$payId,$actor,[[$account,$amount,0,'Customer payment '.$method],['1100',0,$applied,'Accounts receivable settlement'],['2040',0,$excess,'Customer deposit']],$date,'JE');
        $pdo->prepare("INSERT INTO payments (id,payment_type,partner_id,invoice_id,payment_date,amount,method,account_code,reference,journal_entry_number,idempotency_key,actor_id,applied_amount,evidence_path,notes,status) VALUES (?,'Inbound',?,?,?,?,?,?,?,?,?,?,?,?,?,'Posted')")
            ->execute([$payId,$inv['customer_id'],$invoiceId,$date,$amount,$method,$account,$reference?:null,$je,'PAY:'.$payId,$actor,$applied,$evidence,$notes?:null]);
        if ($applied>0) {
            $newPaid=round((float)$inv['amount_paid']+$applied,2);
            $pdo->prepare("UPDATE invoices SET amount_paid=?, status=IF(? >= gross_amount,'Paid','Partial'), actor_id=? WHERE id=?")->execute([$newPaid,$newPaid,$actor,$invoiceId]);
        }
        if ($excess>0) $pdo->prepare("INSERT INTO customer_deposit_ledger (customer_id,payment_id,amount,entry_type,description,actor_id) VALUES (?,?,?,'PaymentOverage',?,?)")->execute([$inv['customer_id'],$payId,$excess,'Overpayment from '.$invoiceId,$actor]);
        $pdo->prepare("UPDATE customer_payment_otp SET status='Used',used_at=NOW() WHERE token_id=?")->execute([$otpId]);
        acct_audit($pdo,'payments',$payId,'INSERT',null,['invoice_id'=>$invoiceId,'amount'=>$amount,'applied_amount'=>$applied,'deposit'=>$excess,'evidence'=>$evidence,'journal'=>$je],$user,$invoiceId);
        $pdo->commit();
        send_json(true,['payment_id'=>$payId,'invoice_id'=>$invoiceId,'amount'=>$amount,'applied_amount'=>$applied,'deposit_created'=>$excess,'outstanding_balance'=>round($outstanding-$applied,2),'journal_entry_number'=>$je],'Pembayaran berhasil dicatat.');
    } catch(Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $path=acct_payment_storage_dir().DIRECTORY_SEPARATOR.$evidence; if (is_file($path)) @unlink($path);
        throw $e;
    }
}

function acct_reverse_customer_payment(PDO $pdo, array $req, array $user): void
{
    $actor=acct_payment_actor($user);
    $paymentId=acct_text($req['payment_id']??'','Payment ID',1,30,true);
    $reason=acct_text($req['reason']??'','Alasan reversal',5,500,true);
    $otpId=acct_text($req['otp_id']??'','OTP ID',32,32,true);
    $otp=acct_text($req['otp']??'','Finance OTP',6,6,true);
    $pdo->beginTransaction();
    try {
        $st=$pdo->prepare("SELECT * FROM payments WHERE id=? AND status='Posted' FOR UPDATE"); $st->execute([$paymentId]); $p=$st->fetch(PDO::FETCH_ASSOC);
        if (!$p) throw new InvalidArgumentException('Pembayaran tidak ditemukan atau sudah dibatalkan.');
        $st=$pdo->prepare("SELECT * FROM customer_payment_otp WHERE token_id=? AND purpose='Reversal' AND payment_id=? AND actor_id=? AND status='Pending' AND expires_at>NOW() FOR UPDATE");
        $st->execute([$otpId,$paymentId,$actor]); $ch=$st->fetch(PDO::FETCH_ASSOC);
        $expected=$ch && function_exists('fa_decrypt') ? fa_decrypt((string)$ch['otp_code_enc'],$otpId) : null;
        if (!$ch) throw new InvalidArgumentException('OTP reversal tidak valid atau kedaluwarsa.');
        if (!is_string($expected)||!hash_equals($expected,$otp)) { $pdo->prepare("UPDATE customer_payment_otp SET status=IF(attempts>=4,'Locked',status),attempts=attempts+1 WHERE token_id=? AND actor_id=?")->execute([$otpId,$actor]); $pdo->commit(); throw new InvalidArgumentException('Finance OTP reversal salah atau kedaluwarsa.'); }
        if (abs((float)$ch['amount']-(float)$p['amount'])>0.009) throw new InvalidArgumentException('Nominal pembayaran berubah. Minta OTP reversal baru.');
        if (!hash_equals((string)$ch['context_hash'],hash('sha256',$reason))) throw new InvalidArgumentException('Alasan reversal berubah. Minta OTP baru.') ;
        // Derive the original allocation from the posted journal, not from
        // payments.applied_amount alone. Legacy rows may have applied_amount=0
        // even though their original journal already credited Accounts Receivable.
        // This also preserves genuine overpayments recorded to account 2040.
        if (($p['payment_type'] ?? '') !== 'Inbound' || empty($p['invoice_id'])) {
            throw new InvalidArgumentException('Reversal ini hanya tersedia untuk pembayaran pelanggan yang terkait invoice.');
        }
        $st=$pdo->prepare("SELECT je.is_posted,
                COALESCE(SUM(CASE WHEN jl.account_code='1100' THEN jl.credit-jl.debit ELSE 0 END),0) AS applied_from_journal,
                COALESCE(SUM(CASE WHEN jl.account_code='2040' THEN jl.credit-jl.debit ELSE 0 END),0) AS deposit_from_journal
            FROM journal_entries je
            LEFT JOIN journal_lines jl ON jl.entry_id=je.id
            WHERE je.entry_number=?
            GROUP BY je.id, je.is_posted");
        $st->execute([$p['journal_entry_number']]);
        $allocation=$st->fetch(PDO::FETCH_ASSOC);
        if (!$allocation || (int)$allocation['is_posted'] !== 1) {
            throw new RuntimeException('Jurnal pembayaran asal tidak ditemukan atau belum posted; reversal dibatalkan.');
        }
        $applied=round((float)$allocation['applied_from_journal'],2);
        $deposit=round((float)$allocation['deposit_from_journal'],2);
        $paymentAmount=round((float)$p['amount'],2);
        if ($applied < 0 || $deposit < 0 || abs(($applied+$deposit)-$paymentAmount) > 0.01) {
            throw new RuntimeException('Alokasi jurnal pembayaran tidak cocok dengan nominal pembayaran; reversal dibatalkan untuk pemeriksaan manual.');
        }
        $inv=null;
        if ($applied>0) {
            $st=$pdo->prepare("SELECT gross_amount,amount_paid FROM invoices WHERE id=? FOR UPDATE");
            $st->execute([$p['invoice_id']]);
            $inv=$st->fetch(PDO::FETCH_ASSOC);
            if (!$inv) throw new RuntimeException('Invoice asal tidak ditemukan; reversal dibatalkan.');
            if ((float)$inv['amount_paid'] + 0.01 < $applied) {
                throw new RuntimeException('Saldo pembayaran invoice lebih kecil daripada alokasi jurnal; reversal dibatalkan untuk mencegah saldo tidak konsisten.');
            }
        }
        $lines=[[$p['account_code'],0,$paymentAmount,'Reverse payment '.$paymentId]];
        if ($applied>0) $lines[]=['1100',$applied,0,'Restore accounts receivable'];
        if ($deposit>0) $lines[]=['2040',$deposit,0,'Reverse customer deposit'];
        $locked=acct_lock_date($pdo); if ($locked !== null && acct_today($pdo) <= $locked) throw new InvalidArgumentException('Periode accounting saat ini dikunci; reversal tidak dapat diposting.');
        $je=acct_post_entry($pdo,'PaymentReversal',$paymentId,'Reverse customer payment '.$paymentId.' - '.$reason,'PAYREV:'.$paymentId,$actor,$lines,acct_today($pdo),'JE');
        if ($applied>0 && $inv) {
            $paid=round((float)$inv['amount_paid']-$applied,2);
            $status=$paid<=0?'Posted':'Partial';
            $pdo->prepare("UPDATE invoices SET amount_paid=?,status=?,actor_id=? WHERE id=?")->execute([$paid,$status,$actor,$p['invoice_id']]);
        }
        if ($deposit>0) $pdo->prepare("INSERT INTO customer_deposit_ledger (customer_id,payment_id,amount,entry_type,description,actor_id) VALUES (?,?,?,'Reversal',?,?)")->execute([$p['partner_id'],$paymentId,-$deposit,'Reverse overpayment '.$paymentId,$actor]);
        $pdo->prepare("UPDATE payments SET status='Reversed',reversed_at=NOW(),reversed_by=?,reversal_reason=?,reversal_journal_entry_number=? WHERE id=?")->execute([$actor,$reason,$je,$paymentId]);
        $pdo->prepare("UPDATE customer_payment_otp SET status='Used',used_at=NOW() WHERE token_id=?")->execute([$otpId]);
        acct_audit($pdo,'payments',$paymentId,'REVERSE',['status'=>'Posted'],['status'=>'Reversed','reason'=>$reason,'reversal_journal'=>$je],$user,$p['invoice_id']);
        $pdo->commit(); send_json(true,['payment_id'=>$paymentId,'reversal_journal_entry_number'=>$je],'Pembayaran berhasil di-reverse. Riwayat asli tetap tersimpan.');
    } catch(Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

function acct_pay_vendor_bill(PDO $pdo, array $req, array $user): void
{
    acct_run_payment($pdo, $req, 'sp_register_vendor_payment_v2', 'vendor_bill_id', 'vendor bill', 'dicatat');
}

// ============================================================================
// 5. VENDOR BILLS
// ============================================================================

function acct_get_vendor_bills(PDO $pdo, array $req, array $user): void
{
    $bills = $pdo->query(
        'SELECT b.id, b.po_id, b.vendor_id, c.name AS vendor_name, b.net_amount, b.vat_amount, b.gross_amount,
                b.amount_paid, b.status, b.vendor_faktur_no, b.vendor_faktur_date, b.posted_at
           FROM vendor_bills b JOIN contacts c ON c.id = b.vendor_id
          ORDER BY b.posted_at DESC, b.id DESC LIMIT 300'
    )->fetchAll();
    $billable = $pdo->query(
        "SELECT po.id, po.vendor_id, c.name AS vendor_name, po.sku, po.qty_accepted, po.unit_price, po.tax_rate,
                ROUND(po.qty_accepted * po.unit_price, 2) AS est_net
           FROM purchase_orders po JOIN contacts c ON c.id = po.vendor_id
          WHERE po.is_billed = 0 AND po.qty_accepted > 0 AND po.status <> 'Cancelled'
          ORDER BY po.id ASC"
    )->fetchAll();
    send_json(true, ['bills' => $bills, 'billable_pos' => $billable], 'Daftar vendor bill berhasil diambil.');
}

function acct_create_vendor_bill(PDO $pdo, array $req, array $user): void
{
    $poId = trim((string)($req['po_id'] ?? ''));
    if ($poId === '') {
        throw new InvalidArgumentException('po_id wajib diisi.');
    }
    $st = $pdo->prepare('CALL sp_create_vendor_bill(?, ?, @out_bill_id)');
    $st->execute([$poId, acct_uid() !== '' ? acct_uid() : null]);
    $row = $st->fetch();
    $st->closeCursor();
    $billId = is_array($row) && isset($row['vendor_bill_id']) ? $row['vendor_bill_id'] : $pdo->query('SELECT @out_bill_id')->fetchColumn();
    send_json(true, [
        'vendor_bill_id' => $billId,
        'net_amount'     => is_array($row) ? ($row['net_amount'] ?? null) : null,
        'vat_amount'     => is_array($row) ? ($row['vat_amount'] ?? null) : null,
        'gross_amount'   => is_array($row) ? ($row['gross_amount'] ?? null) : null,
    ], "Vendor bill {$billId} berhasil diposting.");
}

// ============================================================================
// 6. CREDIT NOTE / RETUR
// ============================================================================

function acct_get_credit_notes(PDO $pdo, array $req, array $user): void
{
    $rows = $pdo->query(
        'SELECT cn.id, cn.invoice_id, cn.so_id, cn.customer_id, c.name AS customer_name, cn.qty_returned,
                cn.net_amount, cn.vat_amount, cn.gross_amount, cn.restock_qty, cn.status, cn.validated_at
           FROM credit_notes cn JOIN contacts c ON c.id = cn.customer_id
          ORDER BY cn.id DESC LIMIT 300'
    )->fetchAll();
    send_json(true, $rows, 'Daftar credit note berhasil diambil.');
}

function acct_get_invoice_lines(PDO $pdo, array $req, array $user): void
{
    $invId = trim((string)($req['invoice_id'] ?? ''));
    if ($invId === '') {
        throw new InvalidArgumentException('invoice_id wajib diisi.');
    }
    $st = $pdo->prepare('SELECT id AS invoice_id, so_id, status, qty_invoiced, gross_amount FROM invoices WHERE id = ?');
    $st->execute([$invId]);
    $inv = $st->fetch();
    if (!$inv) {
        throw new InvalidArgumentException("Invoice {$invId} tidak ditemukan.");
    }
    $ls = $pdo->prepare(
        'SELECT sol.id AS line_id, sol.sku, p.name AS product_name, sol.qty, sol.qty_delivered, sol.qty_returned,
                (sol.qty_delivered - sol.qty_returned) AS returnable, sol.unit_price, sol.discount_pct
           FROM sales_order_lines sol JOIN products p ON p.sku = sol.sku
          WHERE sol.so_id = ? ORDER BY sol.id ASC'
    );
    $ls->execute([$inv['so_id']]);
    send_json(true, ['invoice' => $inv, 'lines' => $ls->fetchAll()], 'Baris invoice berhasil diambil.');
}

function acct_create_credit_note(PDO $pdo, array $req, array $user): void
{
    $invId  = trim((string)($req['invoice_id'] ?? ''));
    $lineId = (int)($req['line_id'] ?? 0);
    if ($invId === '' || $lineId <= 0) {
        throw new InvalidArgumentException('invoice_id dan line_id wajib diisi.');
    }
    $qty = acct_amount($req['qty_return'] ?? 0, 'Qty retur');
    if ($qty <= 0) {
        throw new InvalidArgumentException('Qty retur harus lebih dari 0.');
    }
    $restockRaw = $req['restock_qty'] ?? '';
    $restock = ($restockRaw === '' || $restockRaw === null) ? null : acct_amount($restockRaw, 'Qty restock');
    if ($restock !== null && ($restock < 0 || $restock > $qty)) {
        throw new InvalidArgumentException('Qty restock harus antara 0 dan qty retur.');
    }

    $st = $pdo->prepare('CALL sp_validate_return_line(?, ?, ?, ?, ?, @out_cn_id)');
    $st->execute([$invId, $lineId, $qty, $restock, acct_uid() !== '' ? acct_uid() : null]);
    $row = $st->fetch();
    $st->closeCursor();
    $cnId = is_array($row) && isset($row['credit_note_id']) ? $row['credit_note_id'] : $pdo->query('SELECT @out_cn_id')->fetchColumn();
    send_json(true, [
        'credit_note_id'     => $cnId,
        'ar_reduced'         => is_array($row) ? ($row['ar_reduced'] ?? null) : null,
        'inventory_restored' => is_array($row) ? ($row['inventory_restored'] ?? null) : null,
    ], "Credit note {$cnId} berhasil divalidasi.");
}

// ============================================================================
// 7. INTERNAL TRANSFER
// ============================================================================

function acct_get_internal_transfers(PDO $pdo, array $req, array $user): void
{
    $rows = $pdo->query(
        'SELECT id, sku, from_warehouse, to_warehouse, quantity, unit_cost, status, completed_at
           FROM internal_transfers ORDER BY id DESC LIMIT 100'
    )->fetchAll();
    send_json(true, $rows, 'Daftar internal transfer berhasil diambil.');
}

function acct_create_internal_transfer(PDO $pdo, array $req, array $user): void
{
    $sku  = trim((string)($req['sku'] ?? ''));
    $from = trim((string)($req['from_warehouse'] ?? ''));
    $to   = trim((string)($req['to_warehouse'] ?? ''));
    $qty  = acct_amount($req['qty'] ?? 0, 'Qty transfer');
    if ($sku === '' || $from === '' || $to === '') {
        throw new InvalidArgumentException('sku, from_warehouse, dan to_warehouse wajib diisi.');
    }
    if ($qty <= 0) {
        throw new InvalidArgumentException('Qty transfer harus lebih dari 0.');
    }
    $st = $pdo->prepare('CALL sp_internal_transfer(?, ?, ?, ?, ?, @out_trf_id)');
    $st->execute([$sku, $from, $to, $qty, acct_uid() !== '' ? acct_uid() : null]);
    $row = $st->fetch();
    $st->closeCursor();
    $trfId = is_array($row) && isset($row['transfer_id']) ? $row['transfer_id'] : $pdo->query('SELECT @out_trf_id')->fetchColumn();
    send_json(true, ['transfer_id' => $trfId, 'qty' => $qty], "Internal transfer {$trfId} berhasil.");
}

// ============================================================================
// 8. FAKTUR PAJAK
// ============================================================================

function acct_set_faktur_pajak(PDO $pdo, array $req, array $user): void
{
    $type  = trim((string)($req['doc_type'] ?? 'invoice'));
    $docId = trim((string)($req['doc_id'] ?? ''));
    $no    = trim((string)($req['faktur_no'] ?? ''));
    if (!in_array($type, ['invoice', 'vendor_bill'], true)) {
        throw new InvalidArgumentException('doc_type harus invoice atau vendor_bill.');
    }
    if ($docId === '') {
        throw new InvalidArgumentException('doc_id wajib diisi.');
    }
    if (!preg_match('/^[0-9.\-]+$/', $no)) {
        throw new InvalidArgumentException('Nomor Faktur Pajak hanya boleh berisi angka, titik, dan strip.');
    }
    $digits = strlen(preg_replace('/\D/', '', $no));
    if ($digits < 13 || $digits > 20) {
        throw new InvalidArgumentException('Nomor Faktur Pajak harus 13-20 digit (format resmi dari DJP/Coretax).');
    }
    $today = acct_today($pdo);
    $date  = acct_date($req['faktur_date'] ?? '', $today, 'faktur_date');

    if ($type === 'invoice') {
        $table = 'invoices';
        $noCol = 'faktur_pajak_no';
        $dtCol = 'faktur_pajak_date';
    } else {
        $table = 'vendor_bills';
        $noCol = 'vendor_faktur_no';
        $dtCol = 'vendor_faktur_date';
    }

    $chk = $pdo->prepare("SELECT id, {$noCol} AS old_no FROM {$table} WHERE id = ? AND status <> 'Cancelled'");
    $chk->execute([$docId]);
    $row = $chk->fetch();
    if (!$row) {
        throw new InvalidArgumentException("Dokumen {$docId} tidak ditemukan atau sudah dibatalkan.");
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE {$table} SET {$noCol} = ?, {$dtCol} = ? WHERE id = ?")->execute([$no, $date, $docId]);
        acct_audit($pdo, $table, $docId, 'SET_FAKTUR', ['faktur_no' => $row['old_no']], ['faktur_no' => $no, 'faktur_date' => $date], $user, $docId);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ((string)$e->getCode() === '23000') {
            throw new RuntimeException('Nomor Faktur Pajak ini sudah dipakai dokumen lain.');
        }
        throw $e;
    }
    send_json(true, ['doc_id' => $docId, 'faktur_no' => $no, 'faktur_date' => $date], "Nomor Faktur Pajak untuk {$docId} tersimpan.");
}

// ============================================================================
// 9. AR: JATUH TEMPO + DETAIL INVOICE
// ============================================================================

/** Jumlah hari termin dari teks contacts.payment_terms ("COD" = 0, "NET 30" = 30, lainnya = 14). */
function acct_terms_days($terms): int
{
    $t = strtoupper(trim((string)$terms));
    if ($t === 'COD') {
        return 0;
    }
    if (preg_match('/(\d+)/', $t, $m)) {
        return (int)$m[1];
    }
    return 14;
}

/**
 * Tambahkan field AR ke satu baris invoice: invoice_date, terms_days, due_date,
 * outstanding, days_overdue (0 bila belum jatuh tempo / sudah lunas), is_overdue.
 * Dipakai get_invoices (api.php) dan get_invoice_detail.
 */
function acct_invoice_ar_fields(array $row, ?string $today = null): array
{
    $today = $today ?: date('Y-m-d');
    $base  = (string)($row['posted_at'] ?? '');
    $invDate = $base !== '' ? substr($base, 0, 10) : $today;
    $days  = acct_terms_days($row['payment_terms'] ?? '');
    $due   = date('Y-m-d', strtotime($invDate . ' +' . $days . ' days'));
    $rawOut = round(max(0.0, (float)$row['gross_amount'] - (float)$row['amount_paid']), 2);
    $open  = in_array((string)$row['status'], ['Posted', 'Partial'], true) && $rawOut > 0;
    $outstanding = $open ? $rawOut : 0.0;   // Draft/Cancelled/Paid tidak dihitung sebagai piutang
    $over  = 0;
    if ($open && $due < $today) {
        $over = (int)floor((strtotime($today) - strtotime($due)) / 86400);
    }
    $row['days_to_due'] = (int)floor((strtotime($due) - strtotime($today)) / 86400);
    $row['invoice_date']  = $invDate;
    $row['terms_days']    = $days;
    $row['due_date']      = $due;
    $row['outstanding']   = $outstanding;
    $row['is_open']       = $open ? 1 : 0;
    $row['days_overdue']  = $over;
    $row['is_overdue']    = $over > 0 ? 1 : 0;
    return $row;
}

function acct_get_invoice_detail(PDO $pdo, array $req, array $user): void
{
    $invId = trim((string)($req['invoice_id'] ?? ''));
    if ($invId === '') {
        throw new InvalidArgumentException('invoice_id wajib diisi.');
    }
    $st = $pdo->prepare(
        'SELECT i.id, i.so_id, i.customer_id, c.name AS customer_name, c.payment_terms,
                i.qty_invoiced, i.net_amount, i.vat_amount, i.gross_amount, i.amount_paid,
                i.status, i.posted_at, i.faktur_pajak_no, i.faktur_pajak_date,
                i.actor_id, u.name AS actor_name,
                so.status AS so_status
           FROM invoices i
           JOIN contacts c ON c.id = i.customer_id
           LEFT JOIN users u ON u.id = i.actor_id
           LEFT JOIN sales_orders so ON so.id = i.so_id
          WHERE i.id = ?'
    );
    $st->execute([$invId]);
    $inv = $st->fetch();
    if (!$inv) {
        throw new InvalidArgumentException("Invoice {$invId} tidak ditemukan.");
    }
    $inv = acct_invoice_ar_fields($inv, acct_today($pdo));

    // Item invoice = baris Sales Order (invoice dibuat dari kuantitas terkirim)
    $ls = $pdo->prepare(
        'SELECT sol.id AS line_id, sol.sku, p.name AS product_name, sol.qty, sol.qty_delivered, sol.qty_returned,
                sol.unit_price, sol.discount_pct,
                ROUND(sol.qty_delivered * sol.unit_price * (1 - sol.discount_pct / 100), 2) AS delivered_amount
           FROM sales_order_lines sol JOIN products p ON p.sku = sol.sku
          WHERE sol.so_id = ? ORDER BY sol.id ASC'
    );
    $ls->execute([$inv['so_id']]);
    $lines = $ls->fetchAll();

    // Pengiriman (DO) = mutasi stok bertipe Delivery dengan dokumen sumber SO
    $ds = $pdo->prepare(
        "SELECT sm.id, sm.created_at, sm.sku, p.name AS product_name, sm.warehouse_code, (-sm.quantity) AS qty
           FROM stock_moves sm LEFT JOIN products p ON p.sku = sm.sku
          WHERE sm.move_type = 'Delivery' AND sm.source_document = ?
          ORDER BY sm.created_at ASC, sm.id ASC"
    );
    $ds->execute([$inv['so_id']]);
    $deliveries = $ds->fetchAll();

    $ps = $pdo->prepare(
        "SELECT p.id, p.payment_date, p.amount,
                CASE WHEN p.applied_amount IS NULL OR p.applied_amount = 0 THEN p.amount ELSE p.applied_amount END AS applied_amount,
                p.method, p.account_code, p.reference, p.status, p.reversed_at, p.reversal_reason,
                p.journal_entry_number, p.reversal_journal_entry_number, p.actor_id, u.name AS actor_name
           FROM payments p LEFT JOIN users u ON u.id = p.actor_id
          WHERE p.invoice_id = ? ORDER BY p.payment_date ASC, p.created_at ASC"
    );
    $ps->execute([$invId]);
    $payments = $ps->fetchAll();

    $js = $pdo->prepare(
        'SELECT je.entry_number, je.source, je.entry_date, je.description,
                COALESCE((SELECT SUM(jl.debit)  FROM journal_lines jl WHERE jl.entry_id = je.id), 0) AS total_debit,
                COALESCE((SELECT SUM(jl.credit) FROM journal_lines jl WHERE jl.entry_id = je.id), 0) AS total_credit
           FROM journal_entries je
          WHERE je.is_posted = 1 AND je.source_document = ?
          ORDER BY je.id ASC'
    );
    $js->execute([$invId]);
    $journals = $js->fetchAll();

    $cs = $pdo->prepare(
        'SELECT id, qty_returned, gross_amount, status, validated_at FROM credit_notes WHERE invoice_id = ? ORDER BY id ASC'
    );
    $cs->execute([$invId]);
    $creditNotes = $cs->fetchAll();

    send_json(true, [
        'invoice'      => $inv,
        'lines'        => $lines,
        'deliveries'   => $deliveries,
        'payments'     => $payments,
        'journals'     => $journals,
        'credit_notes' => $creditNotes,
    ], 'Detail invoice berhasil diambil.');
}

// ============================================================================
// 10. JURNAL: DETAIL + EXPORT BERSTEMPEL (user, tanggal & jam)
// ============================================================================

function acct_get_journal_detail(PDO $pdo, array $req, array $user): void
{
    $no = trim((string)($req['entry_number'] ?? ''));
    if ($no === '') {
        throw new InvalidArgumentException('entry_number wajib diisi.');
    }
    $st = $pdo->prepare(
        'SELECT je.id, je.entry_number, je.source, je.source_document, je.description, je.is_posted, je.posted_at,
                je.created_at, je.idempotency_key,
                COALESCE(je.entry_date, DATE(COALESCE(je.posted_at, je.created_at))) AS entry_date,
                je.actor_id, u.name AS actor_name, u.role AS actor_role
           FROM journal_entries je LEFT JOIN users u ON u.id = je.actor_id
          WHERE je.entry_number = ?'
    );
    $st->execute([$no]);
    $je = $st->fetch();
    if (!$je) {
        throw new InvalidArgumentException("Jurnal {$no} tidak ditemukan.");
    }

    $ls = $pdo->prepare(
        'SELECT jl.id, jl.account_code, coa.name AS account_name, jl.debit, jl.credit, jl.label
           FROM journal_lines jl LEFT JOIN chart_of_accounts coa ON coa.code = jl.account_code
          WHERE jl.entry_id = ? ORDER BY jl.id ASC'
    );
    $ls->execute([(int)$je['id']]);
    $lines = $ls->fetchAll();
    $td = 0;
    $tc = 0;
    foreach ($lines as $l) {
        $td += (int)round((float)$l['debit'] * 100);
        $tc += (int)round((float)$l['credit'] * 100);
    }

    $isReversal = strpos((string)$je['idempotency_key'], 'REV:') === 0;
    $rv = $pdo->prepare('SELECT entry_number, entry_date FROM journal_entries WHERE idempotency_key = ? LIMIT 1');
    $rv->execute(['REV:' . (int)$je['id']]);
    $reversedBy = $rv->fetch() ?: null;

    $au = $pdo->prepare(
        "SELECT a.created_at, a.action, a.actor_id, u.name AS actor_name, a.new_state
           FROM audit_trail a LEFT JOIN users u ON u.id = a.actor_id
          WHERE a.table_name = 'journal_entries' AND a.record_id = ? AND a.action <> 'EXPORT_JOURNAL'
          ORDER BY a.id ASC"
    );
    $au->execute([$no]);

    $flags = acct_role_flags($user);
    $je['total_debit']   = $td / 100;
    $je['total_credit']  = $tc / 100;
    $je['is_balanced']   = ($td === $tc) ? 1 : 0;
    $je['is_reversal']   = $isReversal ? 1 : 0;
    $je['reversal_of']   = $isReversal ? $je['source_document'] : null;
    $je['reversed_by']   = $reversedBy;
    $je['can_reverse']   = ($je['source'] === 'Manual' && (int)$je['is_posted'] === 1 && !$isReversal
                             && !$reversedBy && ($flags['master'] || $flags['finance'])) ? 1 : 0;
    unset($je['idempotency_key']);

    send_json(true, ['entry' => $je, 'lines' => $lines, 'audit' => $au->fetchAll()], 'Detail jurnal berhasil diambil.');
}

/** Cegah CSV/formula injection di Excel: sel teks yang diawali = + - @ diberi apostrof. */
function acct_csv_text($v): string
{
    $s = str_replace(["\r", "\n"], ' ', (string)$v);
    if ($s !== '' && strpos("=+-@\t", $s[0]) !== false) {
        $s = "'" . $s;
    }
    return $s;
}

function acct_csv_num($v): string
{
    return number_format((float)$v, 2, '.', '');
}

/** Satu baris CSV (delimiter ';', cocok untuk Excel regional Indonesia). */
function acct_csv_line(array $cells): string
{
    $out = [];
    foreach ($cells as $c) {
        $c = (string)$c;
        $out[] = (strpbrk($c, ";\"\r\n") !== false) ? '"' . str_replace('"', '""', $c) . '"' : $c;
    }
    return implode(';', $out) . "\r\n";
}

/**
 * Export jurnal. Body JSON: entry_numbers[] (maks 5000, sesuai baris yang tampil di layar),
 * mode = summary|detail, format = csv|json, filter_label (teks keterangan filter).
 * Data selalu dibaca ulang dari database; identitas user & waktu export berasal dari server
 * (sesi login + NOW() database), lalu dicatat ke audit_trail (EXPORT_JOURNAL).
 */
function acct_export_journal(PDO $pdo, array $req, array $user): void
{
    $nums = $req['entry_numbers'] ?? [];
    if (!is_array($nums) || count($nums) === 0) {
        throw new InvalidArgumentException('Tidak ada jurnal untuk diexport. Ubah filter terlebih dahulu.');
    }
    if (count($nums) > 5000) {
        throw new InvalidArgumentException('Maksimal 5000 jurnal per export. Persempit filter (mis. periode lebih pendek).');
    }
    $nums = array_values(array_unique(array_map('strval', $nums)));
    $mode   = (($req['mode'] ?? 'summary') === 'detail') ? 'detail' : 'summary';
    $format = (($req['format'] ?? 'csv') === 'json') ? 'json' : 'csv';
    $label  = mb_substr(trim((string)($req['filter_label'] ?? '')), 0, 500);

    $entries = [];
    foreach (array_chunk($nums, 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $st = $pdo->prepare(
            "SELECT je.id, je.entry_number, je.source, je.source_document, je.description, je.is_posted, je.posted_at,
                    je.idempotency_key, COALESCE(je.entry_date, DATE(COALESCE(je.posted_at, je.created_at))) AS entry_date,
                    u.name AS actor_name, je.actor_id,
                    COALESCE((SELECT SUM(jl.debit)  FROM journal_lines jl WHERE jl.entry_id = je.id), 0) AS total_debit,
                    COALESCE((SELECT SUM(jl.credit) FROM journal_lines jl WHERE jl.entry_id = je.id), 0) AS total_credit
               FROM journal_entries je LEFT JOIN users u ON u.id = je.actor_id
              WHERE je.entry_number IN ({$ph})"
        );
        $st->execute($chunk);
        foreach ($st->fetchAll() as $r) {
            $entries[] = $r;
        }
    }
    if (!$entries) {
        throw new InvalidArgumentException('Jurnal yang diminta tidak ditemukan.');
    }
    usort($entries, static function ($a, $b) {
        return [$a['entry_date'], (int)$a['id']] <=> [$b['entry_date'], (int)$b['id']];
    });

    // Detail baris (mode detail) dibaca sekaligus
    $linesByEntry = [];
    if ($mode === 'detail') {
        $ids = array_map(static function ($e) { return (int)$e['id']; }, $entries);
        foreach (array_chunk($ids, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $ls = $pdo->prepare(
                "SELECT jl.entry_id, jl.account_code, coa.name AS account_name, jl.debit, jl.credit, jl.label
                   FROM journal_lines jl LEFT JOIN chart_of_accounts coa ON coa.code = jl.account_code
                  WHERE jl.entry_id IN ({$ph}) ORDER BY jl.entry_id ASC, jl.id ASC"
            );
            $ls->execute($chunk);
            foreach ($ls->fetchAll() as $l) {
                $linesByEntry[(int)$l['entry_id']][] = $l;
            }
        }
    }

    // Total per periode (bulan) dalam sen agar bebas selisih floating point
    $periods = [];
    $grandD = 0;
    $grandC = 0;
    foreach ($entries as $e) {
        $ym = substr((string)$e['entry_date'], 0, 7);
        $d = (int)round((float)$e['total_debit'] * 100);
        $c = (int)round((float)$e['total_credit'] * 100);
        if (!isset($periods[$ym])) {
            $periods[$ym] = ['period' => $ym, 'count' => 0, 'debit' => 0, 'credit' => 0];
        }
        $periods[$ym]['count']++;
        $periods[$ym]['debit']  += $d;
        $periods[$ym]['credit'] += $c;
        $grandD += $d;
        $grandC += $c;
    }
    ksort($periods);

    // Stempel export: user dari sesi, waktu dari server database
    $uid = acct_uid();
    $un = $pdo->prepare('SELECT name, role FROM users WHERE id = ?');
    $un->execute([$uid]);
    $ur = $un->fetch() ?: ['name' => $uid, 'role' => (string)($user['role'] ?? '')];
    $now = (string)$pdo->query('SELECT NOW()')->fetchColumn();
    $nowFmt = date('d/m/Y H:i:s', strtotime($now));
    $by = $ur['name'] . ' (' . $uid . ' · ' . $ur['role'] . ')';

    acct_audit($pdo, 'journal_entries', 'EXPORT', 'EXPORT_JOURNAL', null, [
        'format' => $format, 'mode' => $mode, 'journal_count' => count($entries),
        'total_debit' => $grandD / 100, 'total_credit' => $grandC / 100,
        'filter' => $label, 'exported_at' => $now,
    ], $user, null);

    $periodRows = [];
    foreach ($periods as $p) {
        $periodRows[] = ['period' => $p['period'], 'count' => $p['count'], 'debit' => $p['debit'] / 100, 'credit' => $p['credit'] / 100];
    }

    if ($format === 'json') {
        $out = [];
        foreach ($entries as $e) {
            $out[] = [
                'entry_date' => $e['entry_date'], 'entry_number' => $e['entry_number'], 'source' => $e['source'],
                'source_document' => $e['source_document'], 'description' => $e['description'],
                'actor_name' => $e['actor_name'], 'total_debit' => (float)$e['total_debit'], 'total_credit' => (float)$e['total_credit'],
                'is_balanced' => ((int)round((float)$e['total_debit'] * 100) === (int)round((float)$e['total_credit'] * 100)) ? 1 : 0,
            ];
        }
        send_json(true, [
            'meta' => ['exported_by' => $by, 'exported_at' => $nowFmt, 'filter' => $label, 'count' => count($entries)],
            'rows' => $out, 'periods' => $periodRows,
            'total' => ['debit' => $grandD / 100, 'credit' => $grandC / 100],
        ], 'Data export siap.');
    }

    $csv  = "\xEF\xBB\xBF";
    $csv .= acct_csv_line(['Jurnal Umum (Posted Journal Entries)']);
    $csv .= acct_csv_line(['Diexport oleh', acct_csv_text($by)]);
    $csv .= acct_csv_line(['Tanggal & jam export', $nowFmt . ' (waktu server)']);
    $csv .= acct_csv_line(['Filter', acct_csv_text($label !== '' ? $label : 'Semua jurnal')]);
    $csv .= acct_csv_line(['Mode', $mode === 'detail' ? 'Detail per akun' : 'Ringkas per jurnal']);
    $csv .= acct_csv_line(['Jumlah jurnal', (string)count($entries)]);
    $csv .= acct_csv_line([]);

    if ($mode === 'detail') {
        $csv .= acct_csv_line(['Tanggal', 'Referensi', 'Source', 'Dokumen Sumber', 'Deskripsi', 'Kode Akun', 'Nama Akun', 'Keterangan Baris', 'Debit', 'Kredit', 'Diposting Oleh', 'Waktu Posting']);
        foreach ($entries as $e) {
            foreach ($linesByEntry[(int)$e['id']] ?? [] as $l) {
                $csv .= acct_csv_line([
                    $e['entry_date'], $e['entry_number'], $e['source'], acct_csv_text($e['source_document']), acct_csv_text($e['description']),
                    $l['account_code'], acct_csv_text($l['account_name']), acct_csv_text($l['label']),
                    acct_csv_num($l['debit']), acct_csv_num($l['credit']), acct_csv_text($e['actor_name'] ?? $e['actor_id']), $e['posted_at'],
                ]);
            }
        }
    } else {
        $csv .= acct_csv_line(['Tanggal', 'Referensi', 'Source', 'Dokumen Sumber', 'Deskripsi', 'Debit', 'Kredit', 'Balance', 'Jenis', 'Diposting Oleh', 'Waktu Posting']);
        foreach ($entries as $e) {
            $d = (int)round((float)$e['total_debit'] * 100);
            $c = (int)round((float)$e['total_credit'] * 100);
            $csv .= acct_csv_line([
                $e['entry_date'], $e['entry_number'], $e['source'], acct_csv_text($e['source_document']), acct_csv_text($e['description']),
                acct_csv_num($d / 100), acct_csv_num($c / 100), $d === $c ? 'Balance' : 'TIDAK BALANCE',
                strpos((string)$e['idempotency_key'], 'REV:') === 0 ? 'Reversal' : 'Normal',
                acct_csv_text($e['actor_name'] ?? $e['actor_id']), $e['posted_at'],
            ]);
        }
    }
    $csv .= acct_csv_line(['', '', '', '', 'TOTAL', acct_csv_num($grandD / 100), acct_csv_num($grandC / 100)]);
    $csv .= acct_csv_line([]);
    $csv .= acct_csv_line(['Total per periode (bulan)']);
    $csv .= acct_csv_line(['Periode', 'Jumlah Jurnal', 'Total Debit', 'Total Kredit', 'Selisih']);
    foreach ($periodRows as $p) {
        $csv .= acct_csv_line([$p['period'], (string)$p['count'], acct_csv_num($p['debit']), acct_csv_num($p['credit']), acct_csv_num($p['debit'] - $p['credit'])]);
    }

    $fname = 'jurnal-umum_' . date('Ymd-His', strtotime($now)) . '.csv';
    header_remove('Content-Type');
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('Cache-Control: no-store');
    echo $csv;
    exit;
}
