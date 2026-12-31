<?php
declare(strict_types=1);

/**
 * Krungthai Tung Ngern (Thai QR bill payment) + amount, in EMVCo TLV format.
 * Values below come from the shop's own Tung Ngern receive QR.
 * Pure PHP payload and signing logic, no bank API and no payment verification.
 * The PNG renderer lives in promptpay_qr.php (qrencode CLI from Dockerfile).
 */
const TUNGNGERN_BILLER_ID = '010753700088205';
const TUNGNGERN_REF1 = 'TU112970QO1461531XI';
const TUNGNGERN_REF2 = 'KHAYTHUK';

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

function tungngern_payload_amount(float $amount): string {
    if (!is_finite($amount) || $amount <= 0 || $amount > 999999.99) {
        throw new InvalidArgumentException('Invalid QR amount');
    }
    $merchantInfo = tlv('00', 'A000000677010112')
        . tlv('01', TUNGNGERN_BILLER_ID)
        . tlv('02', TUNGNGERN_REF1)
        . tlv('03', TUNGNGERN_REF2);
    $payload = tlv('00', '01')
        . tlv('01', '12')
        . tlv('30', $merchantInfo)
        . tlv('53', '764')
        . tlv('54', number_format($amount, 2, '.', ''))
        . tlv('58', 'TH')
        . tlv('62', tlv('07', '0000'));
    $withoutCrc = $payload . '6304';
    return $withoutCrc . pp_crc16($withoutCrc);
}

// TrueMoney Wallet: พร้อมเพย์ e-Wallet ID จาก QR รับเงินของร้าน + ยอด
const TRUEMONEY_EWALLET_ID = '140000801852952';
function truemoney_payload_amount(float $amount): string {
    if (!is_finite($amount) || $amount <= 0 || $amount > 999999.99) {
        throw new InvalidArgumentException('Invalid QR amount');
    }
    $payload = tlv('00', '01') . tlv('01', '12')
        . tlv('29', tlv('00', 'A000000677010111') . tlv('03', TRUEMONEY_EWALLET_ID))
        . tlv('58', 'TH') . tlv('53', '764')
        . tlv('54', number_format($amount, 2, '.', '')) . '6304';
    return $payload . pp_crc16($payload);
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

function promptpay_qr_url(float $amount, bool $wallet = false): string {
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
    return $url . ($wallet ? '?v=tm&w=1&satang=' : '?v=tn&satang=') . $satang . '&sig=' . promptpay_amount_signature($satang);
}
