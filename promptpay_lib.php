<?php
declare(strict_types=1);

/**
 * PromptPay Thai phone number + amount QR, in EMVCo TLV format.
 * Pure PHP payload and signing logic, no bank API and no payment verification.
 * The PNG renderer lives in promptpay_qr.php (qrencode CLI from Dockerfile).
 */
const PROMPTPAY_PHONE = '0828129100';

function pp_crc16(string $data): string {
    $crc = 0xFFFF;
    for ($i = 0, $len = strlen($data); $i < $len; $i++) {
        $crc ^= (ord($data[$i]) << 8);
        for ($j = 0; $j < 8; $j++) {
            $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) : ($crc << 1);
            $crc &= 0xFFFF;
        }
    }
    return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
}

function tlv(string $id, string $value): string {
    $size = strlen($value);
    if (!preg_match('/^[0-9]{2}$/D', $id) || $size > 99) {
        throw new InvalidArgumentException('Invalid TLV field');
    }
    return $id . sprintf('%02d', $size) . $value;
}

function pp_phone_0066(string $phone): string {
    $number = preg_replace('/\D+/', '', $phone) ?? '';
    if (!preg_match('/^0[689][0-9]{8}$/D', $number)) {
        throw new InvalidArgumentException('Invalid Thai PromptPay mobile number');
    }
    return '0066' . substr($number, 1);
}

function promptpay_payload_phone_amount(string $phone, float $amount): string {
    if (!is_finite($amount) || $amount <= 0 || $amount > 999999.99) {
        throw new InvalidArgumentException('Invalid PromptPay amount');
    }
    $merchantInfo = tlv('00', 'A000000677010111') . tlv('01', pp_phone_0066($phone));
    $payload = tlv('00', '01')
        . tlv('01', '12')
        . tlv('29', $merchantInfo)
        . tlv('52', '0000')
        . tlv('53', '764')
        . tlv('54', number_format($amount, 2, '.', ''))
        . tlv('58', 'TH')
        . tlv('59', 'TIRATIKORN')
        . tlv('60', 'BANGKOK');
    $withoutCrc = $payload . '6304';
    return $withoutCrc . pp_crc16($withoutCrc);
}

function promptpay_signing_secret(): string {
    // Optional dedicated secret; fall back to LINE channel secret already required by the bot.
    $secret = trim((string)(getenv('QR_SIGNING_SECRET') ?: getenv('LINE_CHANNEL_SECRET') ?: ''));
    if ($secret === '') {
        throw new RuntimeException('QR signing secret not configured');
    }
    return $secret;
}

function promptpay_amount_signature(int $satang): string {
    return hash_hmac('sha256', 'promptpay-qr:v1:' . $satang, promptpay_signing_secret());
}

function promptpay_qr_url(float $amount): string {
    if (!is_finite($amount) || $amount <= 0 || $amount > 999999.99) {
        throw new InvalidArgumentException('Invalid PromptPay amount');
    }
    $satang = (int)round($amount * 100);
    // Render provides this HTTPS URL automatically; PUBLIC_BASE_URL is an optional override.
    $baseUrl = trim((string)(getenv('PUBLIC_BASE_URL') ?: getenv('RENDER_EXTERNAL_URL') ?: ''));
    if (!filter_var($baseUrl, FILTER_VALIDATE_URL) || parse_url($baseUrl, PHP_URL_SCHEME) !== 'https') {
        throw new RuntimeException('Missing valid HTTPS PUBLIC_BASE_URL / RENDER_EXTERNAL_URL');
    }
    $url = rtrim($baseUrl, '/') . '/promptpay_qr.php';
    return $url . '?satang=' . $satang . '&sig=' . promptpay_amount_signature($satang);
}
