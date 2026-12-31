<?php
declare(strict_types=1);
require_once __DIR__ . '/promptpay_lib.php';

// LINE image components require a public HTTPS PNG or JPEG URL.
// No data is persisted. Only signed amounts issued by the bot are rendered.
function qr_image_fail(int $status): never {
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo 'QR image unavailable';
    exit;
}

$rawSatang = $_GET['satang'] ?? null;
$signature = $_GET['sig'] ?? null;
if (!is_string($rawSatang) || !preg_match('/^[1-9][0-9]{0,7}$/D', $rawSatang)
    || !is_string($signature) || !preg_match('/^[0-9a-f]{64}$/D', $signature)) {
    qr_image_fail(404);
}

$satang = (int)$rawSatang;
try {
    if (!hash_equals(promptpay_amount_signature($satang), $signature)) {
        qr_image_fail(404);
    }
    $payload = ($_GET['w'] ?? '') === '1'
        ? truemoney_payload_amount($satang / 100.0)
        : tungngern_payload_amount($satang / 100.0);
} catch (Throwable $e) {
    error_log('PromptPay QR configuration or payload error: ' . $e->getMessage());
    qr_image_fail(503);
}

// Use an argument array: avoids shell command injection.
$cmd = ['qrencode', '-t', 'PNG', '-o', '-', '-l', 'M', '-s', '7', '-m', '4', $payload];
$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
];
$process = @proc_open($cmd, $descriptors, $pipes);
if (!is_resource($process)) {
    error_log('qrencode executable missing or unavailable');
    qr_image_fail(503);
}
fclose($pipes[0]);
$png = stream_get_contents($pipes[1]);
$errorText = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$status = proc_close($process);
if ($status !== 0 || !is_string($png) || strlen($png) < 50 || substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") {
    error_log('qrencode failed (' . $status . '): ' . substr((string)$errorText, 0, 300));
    qr_image_fail(503);
}

header('Content-Type: image/png');
header('Content-Length: ' . strlen($png));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=3600');
echo $png;
