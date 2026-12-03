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

