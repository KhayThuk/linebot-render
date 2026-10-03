<?php
declare(strict_types=1);

/**
 * - เมนูสินค้า + เลือกแพ็กเกจด้วยปุ่ม (ส่งรหัสอัตโนมัติ) หรือพิมพ์รหัสเอง
 * - สรุปรายการ + ช่องทางชำระเงิน + QR PromptPay (ตามยอด)
 * - ส่งข้อความ “พิมพ์ เมนู …” แค่ครั้งเดียวต่อ user (ครั้งแรกที่ทัก / หรือ follow)
 *
 * ไฟล์นี้วางที่: C:\xampp\htdocs\linebot\webhook.php
 */

date_default_timezone_set('Asia/Bangkok');
/* =========================
   1) CONFIG (ต้องใส่ให้ถูก)
   ========================= */
const CHANNEL_SECRET = '3d8bdb143a97c99bacafb623f699ae14';
const CHANNEL_ACCESS_TOKEN = 'LX9b8iaI15YuV89f0ReBdpZg2LEgzzfBykcMaMaZjxRdtUO+pWNYBDYtKy0khdYs9wJn/EC69WqYiqhSKghNxNY8GMSdE0byZBf3ITivOIrGbuIc4Zy+z2O/z6lRhdORElaQPGfRSLUB0ymy91hEvgdB04t89/1O/w1cDnyilFU=';

// พร้อมเพย์ (เบอร์) สำหรับสร้าง QR
const PROMPTPAY_PHONE = '0828129100';
// QR พร้อมเพย์ (ใช้รูปคงที่แทนการสร้าง QR แบบไดนามิก)
const STATIC_QR_IMAGE_URL = 'https://manager.line-scdn.net/0hqi1I6-1WLkYMMD-ClSVREV11ICt7HjcOYg1gZVVrCzZydhZTYgo8I0FVBHZJSAJbUTAgZlZCG3dAaRVMZTNgaUJ7EDBzZjRTTAozIFdFADBaXDMYTCY';

// ===== ใบเสนอราคาแบบใหม่ (เลือกช่องทางชำระเงิน) =====
const BANK_QR_IMAGE_URL   = 'https://img2.pic.in.th/line_oa_chat_260814_171707.jpg';
const WALLET_QR_IMAGE_URL = 'https://img2.pic.in.th/line_oa_chat_260212_193657.jpg';
const WALLET_DEEPLINK_URL = 'https:/';

const STORE_ACCOUNT_NAME     = 'นาย ธีรติกรณ์ ชุนรัตน';
const STORE_BANK_ACCOUNT_NO  = '1231634823';
const STORE_BANK_NAME        = 'กสิกรไทย';
const STORE_WALLET_NO        = '0801852952';


// ช่องทางการชำระเงิน
const BANK_TEXT = "ช่องทางการชำระเงิน\n5340706621 กรุงไทย\n1231634823 กสิกรไทย\n0801852952 วอเลต\nชื่อบัญชี ธีรติกรณ์ ชุนรัตน\n";

// เปิด/ปิดตรวจ signature (ตอนดีบักตั้งเป็น false ได้)
const VERIFY_SIGNATURE = true;

/* =========================
   2) UTIL
   ========================= */
function log_debug(string $msg): void {
  $file = __DIR__ . '/debug.log';
  $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
  @file_put_contents($file, $line, FILE_APPEND);
}

function json_response(int $code, array $payload): void {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

function line_reply(string $replyToken, array $messages): void {
  $url = 'https://api.line.me/v2/bot/message/reply';
  $body = json_encode([
    'replyToken' => $replyToken,
    'messages'   => $messages,
  ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
      'Content-Type: application/json',
      'Authorization: Bearer ' . CHANNEL_ACCESS_TOKEN,
    ],
    CURLOPT_POSTFIELDS => $body,
    CURLOPT_TIMEOUT => 8,
  ]);

  $resp = curl_exec($ch);
  $errno = curl_errno($ch);
  $err = curl_error($ch);
  $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  if ($errno !== 0 || $http >= 300) {
    log_debug("LINE reply failed http={$http} errno={$errno} err={$err} resp={$resp}");
  } else {
    log_debug("LINE reply ok http={$http}");
  }
}


/* =========================
   2.2) LINE GET PROFILE (ดึงรูป+ชื่อ)
   ========================= */
function line_get_profile(string $userId): ?array {
  if ($userId === '') return null;
  $url = 'https://api.line.me/v2/bot/profile/' . rawurlencode($userId);
