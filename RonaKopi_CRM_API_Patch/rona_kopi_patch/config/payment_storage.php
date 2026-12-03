<?php
// Penyimpanan bukti di luar folder aplikasi. Override dengan env RONA_KOPI_PAYMENT_STORAGE.
function rona_kopi_payment_storage_path(): string {
    $path = getenv('RONA_KOPI_PAYMENT_STORAGE');
    if ($path === false || trim($path) === '') $path = dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . 'RonaKopi_Data' . DIRECTORY_SEPARATOR . 'payment_evidence';
    return rtrim($path, DIRECTORY_SEPARATOR);
}
