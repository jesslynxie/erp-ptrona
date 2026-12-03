<?php
/**
 * PT Rona Kopi Riau - Koneksi Database (dipakai oleh api.php via require_once)
 * Default XAMPP: user "root", password kosong. Ubah di bawah bila berbeda.
 */
declare(strict_types=1);

$DB_HOST = '127.0.0.1';
$DB_PORT = '3306';
$DB_NAME = 'db_erp_rona';
$DB_USER = 'root';
$DB_PASS = '';

try {
    $pdo = new PDO(
        "mysql:host={$DB_HOST};port={$DB_PORT};dbname={$DB_NAME};charset=utf8mb4",
        $DB_USER,
        $DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
    $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (PDOException $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'success'   => false,
        'message'   => 'Koneksi database gagal. Periksa MySQL aktif, nama database, user, dan password di db.php. Detail: ' . $e->getMessage(),
        'data'      => null,
        'timestamp' => date('Y-m-d H:i:s'),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}