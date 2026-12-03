<?php
/**
 * PT Rona Kopi Riau - Setup Autentikasi (jalankan SEKALI)
 * - Membuat tabel erp_user_credentials (dipakai auth_login di api.php)
 * - Mengisi 6 akun login (password di-hash dengan password_hash)
 *
 * Buka: http://localhost/RonaKopi_CRM_API_Patch/rona_kopi_patch/setup_auth.php
 * Syarat: database sudah diimpor (tabel users berisi U001-U006).
 * Setelah berhasil: GANTI password di bawah lalu HAPUS file ini dari server.
 */
declare(strict_types=1);
header('Content-Type: text/plain; charset=UTF-8');

// Hanya boleh dari komputer lokal / CLI.
if (PHP_SAPI !== 'cli' && !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(403);
    exit("Ditolak: setup_auth.php hanya boleh dijalankan dari localhost.\n");
}

require_once __DIR__ . '/db.php';

$accounts = [
    ['U001', 'hasan.bahri@ronakopi.co.id',     'RonaAdmin#26'],
    ['U002', 'dina.putri@ronakopi.co.id',      'SalesRona#26'],
    ['U003', 'fajar.ramadhan@ronakopi.co.id',  'GudangRona#26'],
    ['U004', 'sari.ningsih@ronakopi.co.id',    'BeliRona#26'],
    ['U005', 'rizal.maulana@ronakopi.co.id',   'FinanceRona#26'],
    ['U006', 'nadia.rahmi@ronakopi.co.id',     'ProduksiRona#26'],
];

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `erp_user_credentials` (
        `user_id`       VARCHAR(10)  NOT NULL,
        `email`         VARCHAR(150) NOT NULL,
        `password_hash` VARCHAR(255) NOT NULL,
        `is_active`     TINYINT(1)   NOT NULL DEFAULT 1,
        `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`user_id`),
        UNIQUE KEY `uq_erp_cred_email` (`email`),
        CONSTRAINT `fk_erp_cred_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
            ON UPDATE CASCADE ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "Tabel erp_user_credentials siap.\n\n";

    $exists = $pdo->prepare("SELECT 1 FROM users WHERE id = ? LIMIT 1");
    $upsert = $pdo->prepare("INSERT INTO erp_user_credentials (user_id, email, password_hash, is_active)
        VALUES (?, ?, ?, 1)
        ON DUPLICATE KEY UPDATE email = VALUES(email), password_hash = VALUES(password_hash), is_active = 1");

    foreach ($accounts as [$id, $email, $password]) {
        $exists->execute([$id]);
        if (!$exists->fetchColumn()) {
            echo "SKIP  {$id} ({$email}): user tidak ada di tabel users. Impor 004_seed_data.sql dulu.\n";
            continue;
        }
        $upsert->execute([$id, $email, password_hash($password, PASSWORD_DEFAULT)]);
        echo "OK    {$id}  {$email}\n";
    }
    echo "\nSelesai. Ganti password default, lalu hapus setup_auth.php.\n";
} catch (Throwable $e) {
    http_response_code(500);
    echo "GAGAL: " . $e->getMessage() . "\n";
}