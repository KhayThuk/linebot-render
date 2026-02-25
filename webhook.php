<?php
declare(strict_types=1);

/**
 * LINE OA Webhook (XAMPP / PHP)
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
const CHANNEL_SECRET = 'e199ef9743b63f115ec71b13cac7d26d';
const CHANNEL_ACCESS_TOKEN = 'e5OY4stR82I+KRN4o3UbQVPrrCX4sEKoGAo1eLGQvGzaX4ddDlmNr6b/ip7FbjwE9wJn/EC69WqYiqhSKghNxNY8GMSdE0byZBf3ITivOIpf8oOg8s7PK4iiJMkAqt9fNMlvrVeMJygnRJ4GJgRlOQdB04t89/1O/w1cDnyilFU=';

// พร้อมเพย์ (เบอร์) สำหรับสร้าง QR
const PROMPTPAY_PHONE = '0828129100';

// QR พร้อมเพย์ (ใช้รูปคงที่แทนการสร้าง QR แบบไดนามิก)
const STATIC_QR_IMAGE_URL = 'https://manager.line-scdn.net/0hqi1I6-1WLkYMMD-ClSVREV11ICt7HjcOYg1gZVVrCzZydhZTYgo8I0FVBHZJSAJbUTAgZlZCG3dAaRVMZTNgaUJ7EDBzZjRTTAozIFdFADBaXDMYTCY';

// ===== ใบเสนอราคาแบบใหม่ (เลือกช่องทางชำระเงิน) =====
const BANK_QR_IMAGE_URL   = 'https://img2.pic.in.th/line_oa_chat_260209_224718.jpg';
const WALLET_QR_IMAGE_URL = 'https://img2.pic.in.th/line_oa_chat_260212_193657.jpg';
const WALLET_DEEPLINK_URL = 'https:/';

const STORE_ACCOUNT_NAME     = 'นาย ธีรติกรณ์ ชุนรัตน';
const STORE_BANK_ACCOUNT_NO  = '5340706621';
const STORE_BANK_NAME        = 'กรุงไทย';
const STORE_WALLET_NO        = '0801852952';


// SlipOK (ตรวจสลิป)
const SLIPOK_BRANCH_ID = ''; // ใส่ Branch ID ของคุณ
const SLIPOK_API_KEY   = ''; // ใส่ API Key ของคุณ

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
   2.5) LINE GET CONTENT + SLIPOK CHECK
   ========================= */
function line_get_message_content(string $messageId): ?string {
  if ($messageId === '') return null;

  $url = 'https://api-data.line.me/v2/bot/message/' . rawurlencode($messageId) . '/content';
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_HTTPGET => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
      'Authorization: Bearer ' . CHANNEL_ACCESS_TOKEN,
    ],
    CURLOPT_TIMEOUT => 20,
  ]);

  $bin = curl_exec($ch);
  $errno = curl_errno($ch);
  $err = curl_error($ch);
  $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  if ($bin === false || $errno !== 0 || $http >= 300) {
    log_debug("LINE get content failed http={$http} errno={$errno} err={$err}");
    return null;
  }
  return (string)$bin;
}

/* =========================
   2.6) QR DETECT (ตอบเฉพาะรูปที่มี QR)
   ========================= */
function cmd_exists(string $cmd): bool {
  $cmd = trim($cmd);
  if ($cmd === '') return false;

  $isWin = (stripos(PHP_OS_FAMILY, 'Windows') !== false);
  $check = $isWin ? ("where " . $cmd . " 2>NUL") : ("command -v " . $cmd . " 2>/dev/null");
  $out = @shell_exec($check);
  return is_string($out) && trim($out) !== '';
}

function qr_decode_bytes(string $bytes): array {
  if ($bytes === '') return [];

  $tmp = tempnam(sys_get_temp_dir(), 'qr_');
  if ($tmp === false) return [];
  @file_put_contents($tmp, $bytes);

  $decoded = [];

  try {
    // 1) ถ้าเครื่องมี zbarimg จะอ่าน QR แบบ local (ไม่ส่งออกนอกเครื่อง)
    if (cmd_exists('zbarimg')) {
      $isWin = (stripos(PHP_OS_FAMILY, 'Windows') !== false);
      $redir = $isWin ? " 2>NUL" : " 2>/dev/null";
      $cmd = 'zbarimg -q --raw ' . escapeshellarg($tmp) . $redir;
      $out = @shell_exec($cmd);
      if (is_string($out)) {
        foreach (preg_split('/\r\n|\r|\n/', trim($out)) as $line) {
          $line = trim($line);
          if ($line !== '') $decoded[] = $line;
        }
      }
    } else {
      // 2) fallback: ใช้บริการอ่าน QR ทั่วไป (กรณีไม่มี zbarimg)
      if (function_exists('curl_init') && class_exists('CURLFile')) {
        $ch = curl_init('https://api.qrserver.com/v1/read-qr-code/');
        $file = new CURLFile($tmp);
        curl_setopt_array($ch, [
          CURLOPT_POST => true,
          CURLOPT_RETURNTRANSFER => true,
          CURLOPT_TIMEOUT => 12,
          CURLOPT_POSTFIELDS => ['file' => $file],
        ]);
        $resp = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (is_string($resp) && $http < 300) {
          $j = json_decode($resp, true);
          if (is_array($j)) {
            foreach ($j as $item) {
              $sym = $item['symbol'] ?? null;
              if (is_array($sym)) {
                foreach ($sym as $s) {
                  $d = $s['data'] ?? '';
                  if (is_string($d)) {
                    $d = trim($d);
                    if ($d !== '') $decoded[] = $d;
                  }
                }
              }
            }
          }
        }
      }
    }
  } finally {
    @unlink($tmp);
  }

  $decoded = array_values(array_unique($decoded));
  $decoded = array_values(array_filter($decoded, function($v){
    return is_string($v) && trim($v) !== '';
  }));
  return $decoded;
}

function image_has_qr(string $bytes): bool {
  return count(qr_decode_bytes($bytes)) > 0;
}


function slipok_receiver_matches_store(array $data): bool {
  $recv = $data['receiver'] ?? [];
  if (!is_array($recv)) $recv = [];

  $name  = (string)($recv['displayName'] ?? ($recv['name'] ?? ''));
  $acc   = (string)(($recv['account']['value'] ?? '') ?? '');
  $proxy = (string)(($recv['proxy']['value'] ?? '') ?? '');

  $hay = mb_strtolower(preg_replace('/\s+/u', '', $name . ' ' . $acc . ' ' . $proxy));

  // ตัวตนบัญชีร้าน (เช็คแบบ partial)
  $needles = [
    'อินทรสมบัติ',
    'ชุนรัตน',
    '6810', // 1941826810
    '4018', // 0980514018
  ];
  foreach ($needles as $n) {
    $nn = mb_strtolower(preg_replace('/\s+/u', '', (string)$n));
    if ($nn !== '' && str_contains($hay, $nn)) return true;
  }
  return false;
}

function slipok_check_slip_bytes(string $bytes, ?float $expectedAmount = null): array {
  if (SLIPOK_BRANCH_ID === '' || SLIPOK_API_KEY === '') {
    return [
      'ok' => false,
      'text' => 'ยังไม่ได้ตั้งค่า SlipOK (SLIPOK_BRANCH_ID / SLIPOK_API_KEY) ค่ะ',
    ];
  }

  $tmp = tempnam(sys_get_temp_dir(), 'slip_');
  if ($tmp === false) {
    return ['ok' => false, 'text' => 'ระบบไม่สามารถสร้างไฟล์ชั่วคราวเพื่อตรวจสลิปได้ค่ะ'];
  }
  $tmpFile = $tmp . '.jpg';
  @rename($tmp, $tmpFile);
  @file_put_contents($tmpFile, $bytes);

  $url = 'https://api.slipok.com/api/line/apikey/' . rawurlencode(SLIPOK_BRANCH_ID);

  $post = [
    'files' => new CURLFile($tmpFile, 'image/jpeg', 'slip.jpg'),
    'log'   => 'true',
  ];
  if ($expectedAmount !== null && $expectedAmount > 0) {
    $post['amount'] = (string)$expectedAmount;
  }

  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
      'x-authorization: ' . SLIPOK_API_KEY,
    ],
    CURLOPT_POSTFIELDS => $post,
    CURLOPT_TIMEOUT => 25,
  ]);

  $resp = curl_exec($ch);
  $errno = curl_errno($ch);
  $err = curl_error($ch);
  $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  @unlink($tmpFile);

  if ($resp === false || $errno !== 0 || $http >= 300) {
    log_debug("SlipOK failed http={$http} errno={$errno} err={$err} resp={$resp}");
    return [
      'ok' => false,
      'text' => 'ตรวจสอบสลิปไม่สำเร็จ กรุณาลองส่งรูปสลิปใหม่อีกครั้งค่ะ',
    ];
  }

  $j = json_decode((string)$resp, true);
  if (!is_array($j)) {
    log_debug("SlipOK invalid json resp={$resp}");
    return [
      'ok' => false,
      'text' => 'ตรวจสอบสลิปไม่สำเร็จ (รูปแบบข้อมูลผิดพลาด) กรุณาส่งใหม่ค่ะ',
    ];
  }

  if (($j['success'] ?? false) !== true) {
    $msg = (string)($j['message'] ?? 'ตรวจสอบสลิปไม่สำเร็จ');
    return ['ok' => false, 'text' => 'ตรวจสอบสลิปไม่สำเร็จ: ' . $msg];
  }

  $data = $j['data'] ?? null;
  if (!is_array($data)) {
    return ['ok' => false, 'text' => 'ตรวจสอบสลิปไม่สำเร็จ (ไม่พบข้อมูลสลิป)'];
  }

  if (($data['success'] ?? false) !== true) {
    $msg = (string)($data['message'] ?? 'สลิปไม่ถูกต้อง');
    return ['ok' => false, 'text' => '❌ ' . $msg];
  }

  $amt = $data['amount'] ?? null;
  $sender = $data['sender'] ?? [];
  $receiver = $data['receiver'] ?? [];

  $senderName = (string)(($sender['displayName'] ?? ($sender['name'] ?? '-')) ?? '-');
  $recvName   = (string)(($receiver['displayName'] ?? ($receiver['name'] ?? '-')) ?? '-');

  $date = (string)($data['transDate'] ?? '');
  $time = (string)($data['transTime'] ?? '');
  $ref  = (string)($data['transRef'] ?? '');

  $out = "✅ สลิปถูกต้อง\n";
  if ($amt !== null && $amt !== '') $out .= "ยอด: {$amt} บาท\n";
  if ($senderName !== '') $out .= "ผู้โอน: {$senderName}\n";
  if ($date !== '' || $time !== '') $out .= "วันเวลา: {$date} {$time}\n";
  if ($recvName !== '') $out .= "ผู้รับ: {$recvName}\n";
  if ($ref !== '') $out .= "อ้างอิง: {$ref}\n";

  // เช็คยอด (ถ้ามี)
  if ($expectedAmount !== null && $amt !== null && is_numeric($amt)) {
    $diff = abs(((float)$amt) - $expectedAmount);
    if ($diff > 0.01) {
      $out .= "⚠️ ยอดในสลิปไม่ตรง (คาดว่า {$expectedAmount} บาท)\n";
    }
  }

  // เช็คผู้รับ (ชื่อ/เลขท้าย)
  if (!slipok_receiver_matches_store($data)) {
    $out .= "⚠️ ชื่อ/บัญชีผู้รับไม่ตรงกับบัญชีร้าน กรุณาตรวจสอบก่อนนะคะ\n";
  }

  return ['ok' => true, 'text' => trim($out)];
}

function slipok_verify_line_image(string $messageId, ?float $expectedAmount = null): array {
  $bytes = line_get_message_content($messageId);
  if ($bytes === null) {
    return ['ok' => false, 'text' => 'ไม่สามารถอ่านรูปได้ กรุณาส่งรูปสลิปใหม่อีกครั้งค่ะ'];
  }
  return slipok_check_slip_bytes($bytes, $expectedAmount);
}


/* =========================
   3) WELCOME ONCE (กันส่งซ้ำ)
   ========================= */
// ปรับได้ตามต้องการ: ส่งข้อความต้อนรับซ้ำได้เมื่อห่างจากครั้งล่าสุดกี่วินาที
// - ตั้งเป็น 0   = ส่งครั้งเดียว "ตลอดไป" (ถ้าเคยส่งแล้ว จะไม่ส่งอีก)
// - ตั้งเป็น 10800 = ส่งได้ไม่เกินทุก 3 ชั่วโมง (ตามที่ขอ 2–3 ชม/ครั้ง)
const WELCOME_COOLDOWN_SECONDS = 86400;
// เปิด/ปิดข้อความทักทายอัตโนมัติ (ผู้ใช้ขอปิด เพื่อไม่ให้ส่งซ้ำเวลาเจ้าของกดคีย์เวิร์ด)
const ENABLE_WELCOME = true;


/**
 * สร้างคีย์อ้างอิง "แชทนั้นๆ" เพื่อเก็บสถานะทักทายแบบรายแชท
 * - แชทเดี่ยว: user:{userId}
 * - กรุ๊ป: group:{groupId}
 * - ห้อง: room:{roomId}
 */
function chat_key(array $event): string {
  $src = $event['source'] ?? [];
  $type = $src['type'] ?? '';
  if ($type === 'group' && !empty($src['groupId'])) return 'group:' . $src['groupId'];
  if ($type === 'room'  && !empty($src['roomId']))  return 'room:'  . $src['roomId'];
  if (!empty($src['userId'])) return 'user:' . $src['userId'];
  return '';
}


function welcome_store_path(): string {
  $dir = __DIR__ . '/data';
  if (!is_dir($dir)) @mkdir($dir, 0777, true);
  return $dir . '/welcome_sent.json';
}

function welcome_has_sent(string $chatKey): bool {
  $path = welcome_store_path();
  if (!is_file($path)) return false;

  $raw = @file_get_contents($path);
  if (!$raw) return false;

  $data = json_decode($raw, true);
  if (!is_array($data)) return false;

  if (!isset($data[$chatKey])) return false;

  $ts = (int)$data[$chatKey];

  // 0 = ส่งครั้งเดียวตลอดไป
  if (WELCOME_COOLDOWN_SECONDS <= 0) return true;

  // ส่งได้ใหม่เมื่อเกินช่วง cooldown
  return (time() - $ts) < WELCOME_COOLDOWN_SECONDS;
}

function welcome_mark_sent(string $chatKey): void {
  $path = welcome_store_path();
  $data = [];

  if (is_file($path)) {
    $raw = @file_get_contents($path);
    $j = json_decode((string)$raw, true);
    if (is_array($j)) $data = $j;
  }

  $data[$chatKey] = time();

  // เขียนแบบ lock เพื่อกันชนกันหลาย request
  @file_put_contents(
    $path,
    json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    LOCK_EX
  );
}

// Flex Message: ข้อความต้อนรับ + ปุ่ม "เมนู"
function welcome_flex_message(): array {
  return [
    'type' => 'flex',
    'altText' => 'สวัสดีค่ะ 😊 กดเมนูเพื่อสมัครแอพ',
    'contents' => [
      'type' => 'bubble',
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'sm',
        'contents' => [
          [
            'type' => 'text',
            'text' => 'สวัสดีค่ะ 😊',
            'weight' => 'bold',
            'size' => 'lg',
            'wrap' => true
          ],
          [
            'type' => 'text',
            'text' => 'หากต้องการสมัครแอพ กดที่คำว่า “เมนู” ได้เลยค่ะ',
            'wrap' => true
          ],
          [
            'type' => 'text',
            'text' => 'ถ้ากดแล้วไม่ขึ้น รอสักครู่ ระบบกำลังโหลดนะคะ',
            'size' => 'sm',
            'color' => '#888888',
            'wrap' => true
          ],
        ],
      ],
      'footer' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'sm',
        'contents' => [
          [
            'type' => 'button',
            'style' => 'primary',
            'action' => [
              'type' => 'message',
              'label' => 'เมนู',
              'text' => 'เมนู'
            ]
          ],
        ],
      ],
    ],
  ];
}

/* =========================
   3.5) LAST ORDER (เก็บยอดล่าสุดต่อ user)
   ========================= */
function last_order_store_path(): string {
  $dir = __DIR__ . '/data';
  if (!is_dir($dir)) @mkdir($dir, 0777, true);
  return $dir . '/last_order.json';
}
function last_order_get(string $userId): ?float {
  $path = last_order_store_path();
  if (!is_file($path)) return null;
  $raw = @file_get_contents($path);
  if (!$raw) return null;
  $data = json_decode($raw, true);
  if (!is_array($data)) return null;
  if (!isset($data[$chatKey])) return null;
  $v = $data[$userId];
  if (!is_numeric($v)) return null;
  return (float)$v;
}
function last_order_set(string $userId, float $amount): void {
  if ($userId === '') return;
  $path = last_order_store_path();
  $data = [];
  if (is_file($path)) {
    $raw = @file_get_contents($path);
    $j = json_decode((string)$raw, true);
    if (is_array($j)) $data = $j;
  }
  $data[$userId] = $amount;
  @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}



/* =========================
   3.6) PENDING ORDER (เก็บรายละเอียดออเดอร์ เพื่อรอเลือกช่องทางชำระเงิน)
   ========================= */
function pending_order_store_path(): string {
  $dir = __DIR__ . '/data';
  if (!is_dir($dir)) @mkdir($dir, 0777, true);
  return $dir . '/pending_order.json';
}

function pending_order_set(string $userId, array $order): void {
  if ($userId === '') return;
  $path = pending_order_store_path();
  $data = [];
  if (is_file($path)) {
    $raw = @file_get_contents($path);
    $j = json_decode((string)$raw, true);
    if (is_array($j)) $data = $j;
  }
  $order['ts'] = (int)($order['ts'] ?? time());
  $data[$userId] = $order;
  @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

function pending_order_get(string $userId): ?array {
  if ($userId === '') return null;
  $path = pending_order_store_path();
  if (!is_file($path)) return null;
  $raw = @file_get_contents($path);
  if (!$raw) return null;
  $data = json_decode((string)$raw, true);
  if (!is_array($data) || !isset($data[$userId]) || !is_array($data[$userId])) return null;

  $order = $data[$userId];
  $ts = (int)($order['ts'] ?? 0);

  // หมดอายุ 24 ชั่วโมง
  if ($ts > 0 && (time() - $ts) > 86400) {
    pending_order_clear($userId);
    return null;
  }
  return $order;
}

function pending_order_clear(string $userId): void {
  if ($userId === '') return;
  $path = pending_order_store_path();
  if (!is_file($path)) return;

  $raw = @file_get_contents($path);
  if (!$raw) return;

  $data = json_decode((string)$raw, true);
  if (!is_array($data) || !isset($data[$userId])) return;

  unset($data[$userId]);
  @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

/* =========================
   4) PromptPay QR (EMV TLV + CRC16)
   ========================= */
function pp_crc16(string $data): string {
  // CRC-16/CCITT-FALSE (poly 0x1021, init 0xFFFF)
  $crc = 0xFFFF;
  $len = strlen($data);
  for ($i = 0; $i < $len; $i++) {
    $crc ^= (ord($data[$i]) << 8);
    for ($b = 0; $b < 8; $b++) {
      $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) : ($crc << 1);
      $crc &= 0xFFFF;
    }
  }
  return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
}

function tlv(string $id, string $value): string {
  $len = strlen($value);
  return $id . str_pad((string)$len, 2, '0', STR_PAD_LEFT) . $value;
}

function pp_phone_0066(string $phone): string {
  $p = preg_replace('/\D+/', '', $phone);
  if ($p === null) $p = '';
  if (str_starts_with($p, '0')) $p = substr($p, 1);     // 082... -> 82...
  if (!str_starts_with($p, '66')) $p = '66' . $p;        // -> 6682...
  if (!str_starts_with($p, '0066')) $p = '00' . $p;      // -> 006682...
  return $p;
}

function promptpay_payload_phone_amount(string $phone, float $amount): string {
  $amt = number_format($amount, 2, '.', '');
  $pp = pp_phone_0066($phone);

  // Merchant Account Information (PromptPay): ID 29
  $merchantInfo = tlv('00', 'A000000677010111') . tlv('01', $pp);

  $payload =
    tlv('00', '01') .              // Payload Format Indicator
    tlv('01', '12') .              // Point of Initiation Method (12 = dynamic)
    tlv('29', $merchantInfo) .     // PromptPay
    tlv('52', '0000') .            // Merchant Category Code
    tlv('53', '764') .             // THB
    tlv('54', $amt) .              // Amount
    tlv('58', 'TH') .              // Country
    tlv('59', 'THIRATIKORN') .     // Merchant Name (ปรับได้)
    tlv('60', 'BANGKOK');          // City (ปรับได้)

  // CRC (63)
  $payloadNoCrc = $payload . '6304';
  $crc = pp_crc16($payloadNoCrc);
  return $payloadNoCrc . $crc;
}

function promptpay_qr_url(float $amount): string {
  // ใช้ QR รูปคงที่ (ตามที่กำหนด) แทนการสร้าง QR ตามยอด
  return STATIC_QR_IMAGE_URL;
}

/* =========================
   5) CATALOG (สินค้า/รหัส)
   ========================= */
function catalog(): array {
  return [
    'NETFLIX' => [
      'title' => 'NETFLIX',
      'subtitle' => "ราคา Netflix 4K จอส่วนตัว\n(แอคหาร5 พร้อมกันได้4)",
      'image' => 'https://platform.theverge.com/wp-content/uploads/sites/2/chorus/uploads/chorus_asset/file/15844974/netflixlogo.0.0.1466448626.png?quality=90&strip=all&crop=1.2535702951444%2C0%2C97.492859409711%2C100&w=2400',
      'groups' => [
        [
          'name' => 'มือถือ iPad คอม🍁',
          'items' => [
            ['code' => 'NF1', 'label' => '7วัน 39฿',  'price' => 39],
            ['code' => 'NF2', 'label' => '30วัน 110฿', 'price' => 110],
          ],
        ],
        [
          'name' => 'ทีวีและอุปกรณ์ต่างๆ',
          'items' => [
            ['code' => 'NF3', 'label' => '7วัน 55฿',  'price' => 55],
            ['code' => 'NF4', 'label' => '30วัน 170฿', 'price' => 170],
          ],
        ],
        [
          'name' => 'จอเสริมส่วนตัวไม่ชนไม่หารกับใคร',
          'items' => [
            ['code' => 'NF5', 'label' => '7วัน 89฿',  'price' => 89],
            ['code' => 'NF6', 'label' => '30วัน 199฿', 'price' => 199],
          ],
        ],
      ],
    ],

    'IQIYI' => [
      'title' => 'IQIYI',
      'subtitle' => 'ราคา IQIYI🥑🥑',
      'image' => 'https://images-eds-ssl.xboxlive.com/image?url=4rt9.lXDC4H_93laV1_eHHFT949fUipzkiFOBH3fAiZZUCdYojwUyX2aTonS1aIwMrx6NUIsHfUHSLzjGJFxxtKW9JBQRXmiF9WwKoKZOyNbW1zhs1E97.OjVVvkkLXDMh9DjA2zTL7C9CrVFcZA61gJTRQOpqe8QQ4mpHEJCPU-&format=source',
      'groups' => [
        [
          'name' => 'แพ็กเกจ',
          'items' => [
            ['code' => 'IQ1', 'label' => '30วัน 49฿ ชน',   'price' => 49],
            ['code' => 'IQ2', 'label' => '30วัน 79฿ ไม่ชน', 'price' => 79],
            ['code' => 'IQ3', 'label' => '30วัน 110฿ ยกแอค', 'price' => 110],
          ],
        ],
      ],
    ],

    'DISNEY' => [
      'title' => 'Disney+🍒🍒',
      'subtitle' => 'รับเคลมกดใหม่ฟรีหากหลุดต้องมีหลักฐาน',
      'image' => 'https://storage.googleapis.com/techsauce-prod/uploads/2018/11/Disney-Logo-700x464.jpg',
      'groups' => [
        [
          'name' => 'ราคา Disney+ 1 วัน',
          'items' => [
            ['code' => 'DS1', 'label' => '1วัน 39฿ ไม่ชน', 'price' => 39],
          ],
        ],
        [
          'name' => 'ราคา Disney+ 7 วัน',
          'items' => [
            ['code' => 'DS2', 'label' => '7วัน 69฿ จอชน', 'price' => 69],
            ['code' => 'DS3', 'label' => '7วัน 79฿ ไม่ชน', 'price' => 79],
          ],
        ],
        [
          'name' => 'ราคา Disney+ 30 วัน',
          'items' => [
            ['code' => 'DS4', 'label' => '30วัน 149฿ ไม่ชน', 'price' => 149],
            ['code' => 'DS5', 'label' => '30วัน 139฿ จอชน', 'price' => 139],
          ],
        ],
      ],
    ],

    'WETV' => [
      'title' => 'WETV🍇',
      'subtitle' => 'ราคา WETV🍇',
      'image' => 'https://s.isanook.com/hi/0/ud/317/1589347/file.jpg',
      'groups' => [
        [
          'name' => 'แพ็กเกจ',
          'items' => [
            ['code' => 'WE1', 'label' => '30วัน 49฿ ชน', 'price' => 49],
            ['code' => 'WE2', 'label' => '30วัน 79฿ ไม่ชน', 'price' => 79],
            ['code' => 'WE3', 'label' => '30วัน 120฿ ยกแอค', 'price' => 120],
            ['code' => 'WE4', 'label' => '90วัน 99฿ หาร4ชน', 'price' => 99],
          ],
        ],
      ],
    ],

    'HBOMAX' => [
      'title' => 'HBO MAX 🥦',
      'subtitle' => 'เลือกความชัดได้',
      'image' => 'https://www.thumbsup.in.th/wp-content/uploads/2022/01/262427743_1364470070705092_4038507446999668489_n.png',
      'groups' => [
        [
          'name' => 'FULL HD🍍',
          'items' => [
            ['code' => 'HB1', 'label' => '30วัน 79฿ จอชน', 'price' => 79],
            ['code' => 'HB2', 'label' => '30วัน 99฿ ไม่ชน', 'price' => 99],
          ],
        ],
        [
          'name' => '4K',
          'items' => [
            ['code' => 'HB3', 'label' => '30วัน 129฿ จอชน', 'price' => 129],
            ['code' => 'HB4', 'label' => '30วัน 139฿ ไม่ชน', 'price' => 139],
          ],
        ],
      ],
    ],
  ];
}

function find_by_code(string $code): ?array {
  $code = strtoupper(trim($code));
  foreach (catalog() as $productKey => $p) {
    foreach ($p['groups'] as $g) {
      foreach ($g['items'] as $item) {
        if ($item['code'] === $code) {
          return [
            'productKey' => $productKey,
            'productTitle' => $p['title'],
            'groupName' => $g['name'],
            'item' => $item,
            'note' => $p['subtitle'] ?? '',
          ];
        }
      }
    }
  }
  return null;
}

/* =========================
   6) FLEX BUILDERS
   ========================= */
function flex_main_menu(): array {
  $cats = catalog();
  $buttons = [];
  foreach ($cats as $key => $p) {
    $buttons[] = [
      'type' => 'button',
      'style' => 'primary',
      'height' => 'sm',
      'action' => ['type' => 'message', 'label' => $p['title'], 'text' => $key],
    ];
  }
  $buttons[] = [
    'type' => 'button',
    'style' => 'secondary',
    'height' => 'sm',
    'action' => ['type' => 'message', 'label' => 'สินค้าอื่นๆ', 'text' => 'สินค้าอื่น'],
  ];

  return [
    'type' => 'bubble',
    'hero' => [
      'type' => 'image',
      'url' => 'https://zeroth-bronze-le9xjnni1y.edgeone.app/W8efnuvhJIiq85FTEW9qb-3CpBKDRyZHdflKnc0e8OW0TomUZmTHrOgsDDRf4LULxFBN0QByXfT68gvNrQ45ugnpn7aLhnG24okrREelbMXfTKnnrHmtD7y8AB4IzQWykCPUNF5rJUTpUxwFl42Qjw==.jpg',
      'size' => 'full',
      'aspectRatio' => '16:9',
      'aspectMode' => 'cover',
    ],
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'md',
      'contents' => array_merge([
        ['type' => 'text', 'text' => 'เมนูสินค้า', 'weight' => 'bold', 'size' => 'xl'],
        ['type' => 'text', 'text' => 'กดเลือกหมวด หรือพิมพ์รหัสสินค้า (เช่น NF1, DS4)', 'size' => 'sm', 'wrap' => true, 'color' => '#666666'],
      ], $buttons),
    ],
  ];
}



// ==========================
// FLEX: เมนูสินค้าเพิ่มเติม (สินค้าอื่นๆ) — แบบสวย + มีรูป + แยกสินค้า
// ==========================
function flex_other_products_menu(): array {
  $items = [
    [
      'key' => 'VIU',
      'title' => 'VIU',
      'subtitle' => 'กดเพื่อดูแพ็กเกจ/ราคา',
      'image' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/3/3b/Viu_logo.svg/512px-Viu_logo.svg.png',
      'actionText' => 'VIU',
    ],
    [
      'key' => 'PRIME',
      'title' => 'Prime Video',
      'subtitle' => 'กดเพื่อดูแพ็กเกจ/ราคา',
      'image' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/1/11/Amazon_Prime_Video_logo.svg/512px-Amazon_Prime_Video_logo.svg.png',
      'actionText' => 'PRIME',
    ],
    [
      'key' => 'YOUKU',
      'title' => 'YOUKU',
      'subtitle' => 'กดเพื่อดูแพ็กเกจ/ราคา',
      'image' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/3/3e/Youku_logo.svg/512px-Youku_logo.svg.png',
      'actionText' => 'YOUKU',
    ],
    [
      'key' => 'YOUTUBE',
      'title' => 'YOUTUBE',
      'subtitle' => 'กดเพื่อดูแพ็กเกจ/ราคา',
      'image' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/b/b8/YouTube_Logo_2017.svg/512px-YouTube_Logo_2017.svg.png',
      'actionText' => 'YOUTUBE',
    ],
  ];

  $bubbles = [];
  foreach ($items as $it) {
    $bubbles[] = [
      'type' => 'bubble',
      'size' => 'mega',
      'hero' => [
        'type' => 'image',
        'url' => $it['image'],
        'size' => 'full',
        'aspectRatio' => '16:9',
        'aspectMode' => 'fit',
        'backgroundColor' => '#FFFFFF',
      ],
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'sm',
        'contents' => [
          ['type' => 'text', 'text' => $it['title'], 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'wrap' => true],
          ['type' => 'text', 'text' => $it['subtitle'], 'size' => 'sm', 'color' => '#888888', 'align' => 'center', 'wrap' => true],
          [
            'type' => 'button',
            'style' => 'primary',
            'height' => 'sm',
            'action' => ['type' => 'message', 'label' => 'ดูตัวเลือกสินค้า', 'text' => $it['actionText']],
          ],
        ],
      ],
    ];
  }

  return [
    'type' => 'flex',
    'altText' => 'สินค้าเพิ่มเติม',
    'contents' => [
      'type' => 'carousel',
      'contents' => $bubbles,
    ],
  ];
}

function flex_viu_options(): array {
  return [
    'type' => 'flex',
    'altText' => 'VIU ราคา/แพ็กเกจ',
    'contents' => [
      'type' => 'bubble',
      'size' => 'mega',
      'hero' => [
        'type' => 'image',
        'url' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/3/3b/Viu_logo.svg/512px-Viu_logo.svg.png',
        'size' => 'full',
        'aspectRatio' => '16:9',
        'aspectMode' => 'fit',
        'backgroundColor' => '#FFFFFF',
      ],
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'md',
        'contents' => [
          ['type' => 'text', 'text' => 'VIU', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center'],
          ['type' => 'text', 'text' => 'ราคา VIU', 'size' => 'sm', 'color' => '#888888', 'align' => 'center'],
          ['type' => 'separator', 'margin' => 'md'],

          ['type' => 'text', 'text' => 'หัวข้อที่ 1: หาร 4 มีชน', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '30 วัน 39.-', 'text' => 'VIU หาร4 30วัน 39']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '60 วัน 59.-', 'text' => 'VIU หาร4 60วัน 59']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '90 วัน 69.-', 'text' => 'VIU หาร4 90วัน 69']],

          ['type' => 'text', 'text' => 'หัวข้อที่ 2: แอคส่วนตัว', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md'],
          ['type' => 'button', 'style' => 'secondary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '30 วัน 79.-', 'text' => 'VIU ส่วนตัว 30วัน 79']],

          ['type' => 'separator', 'margin' => 'md'],
          ['type' => 'button', 'style' => 'link', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '⬅️ กลับสินค้าอื่นๆ', 'text' => 'สินค้าอื่น']],
        ],
      ],
    ],
  ];
}

function flex_prime_options(): array {
  return [
    'type' => 'flex',
    'altText' => 'Prime Video ราคา/แพ็กเกจ',
    'contents' => [
      'type' => 'bubble',
      'size' => 'mega',
      'hero' => [
        'type' => 'image',
        'url' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/1/11/Amazon_Prime_Video_logo.svg/512px-Amazon_Prime_Video_logo.svg.png',
        'size' => 'full',
        'aspectRatio' => '16:9',
        'aspectMode' => 'fit',
        'backgroundColor' => '#FFFFFF',
      ],
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'md',
        'contents' => [
          ['type' => 'text', 'text' => 'Prime Video', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'wrap' => true],
          ['type' => 'text', 'text' => 'ราคา Prime', 'size' => 'sm', 'color' => '#888888', 'align' => 'center'],
          ['type' => 'separator', 'margin' => 'md'],

          ['type' => 'text', 'text' => 'หัวข้อที่ 1: 7 วัน แบบมีชน', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '7 วัน 29.- (หาร6)', 'text' => 'PRIME 7วัน 29 หาร6']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '7 วัน 49.- (หาร4)', 'text' => 'PRIME 7วัน 49 หาร4']],

          ['type' => 'text', 'text' => 'หัวข้อที่ 2: 30 วัน', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md'],
          ['type' => 'button', 'style' => 'secondary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '30 วัน 79.- (ชน)', 'text' => 'PRIME 30วัน 79 ชน']],
          ['type' => 'button', 'style' => 'secondary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '30 วัน 99.- (ไม่ชน)', 'text' => 'PRIME 30วัน 99 ไม่ชน']],

          ['type' => 'separator', 'margin' => 'md'],
          ['type' => 'button', 'style' => 'link', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '⬅️ กลับสินค้าอื่นๆ', 'text' => 'สินค้าอื่น']],
        ],
      ],
    ],
  ];
}

function flex_youku_options(): array {
  return [
    'type' => 'flex',
    'altText' => 'YOUKU ราคา/แพ็กเกจ',
    'contents' => [
      'type' => 'bubble',
      'size' => 'mega',
      'hero' => [
        'type' => 'image',
        'url' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/3/3e/Youku_logo.svg/512px-Youku_logo.svg.png',
        'size' => 'full',
        'aspectRatio' => '16:9',
        'aspectMode' => 'fit',
        'backgroundColor' => '#FFFFFF',
      ],
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'md',
        'contents' => [
          ['type' => 'text', 'text' => 'YOUKU', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center'],
          ['type' => 'text', 'text' => 'ราคา YOUKU', 'size' => 'sm', 'color' => '#888888', 'align' => 'center'],
          ['type' => 'separator', 'margin' => 'md'],

          ['type' => 'text', 'text' => 'หัวข้อที่ 1: เลือกรายการ', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '30 วัน 49.- (ชน)', 'text' => 'YOUKU 30วัน 49 ชน']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '30 วัน 59.- (ชนน้อย)', 'text' => 'YOUKU 30วัน 59 ชนน้อย']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '30 วัน 69.- (ไม่ชน)', 'text' => 'YOUKU 30วัน 69 ไม่ชน']],

          ['type' => 'separator', 'margin' => 'md'],
          ['type' => 'button', 'style' => 'link', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '⬅️ กลับสินค้าอื่นๆ', 'text' => 'สินค้าอื่น']],
        ],
      ],
    ],
  ];
}

function flex_youtube_options(): array {
  return [
    'type' => 'flex',
    'altText' => 'YOUTUBE ราคา/แพ็กเกจ',
    'contents' => [
      'type' => 'bubble',
      'size' => 'mega',
      'hero' => [
        'type' => 'image',
        'url' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/b/b8/YouTube_Logo_2017.svg/512px-YouTube_Logo_2017.svg.png',
        'size' => 'full',
        'aspectRatio' => '16:9',
        'aspectMode' => 'fit',
        'backgroundColor' => '#FFFFFF',
      ],
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'md',
        'contents' => [
          ['type' => 'text', 'text' => 'YOUTUBE', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center'],
          ['type' => 'text', 'text' => 'แบบต่อเมลได้ ใช้เมลลูกค้าเท่านั้น', 'size' => 'xs', 'color' => '#888888', 'wrap' => true, 'align' => 'center'],
          ['type' => 'separator', 'margin' => 'md'],

          ['type' => 'text', 'text' => 'หัวข้อที่ 1: แบบบุคคล (เมลติด 12 เดือนสมัครได้)', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '1 เดือน 139.-', 'text' => 'YOUTUBE บุคคล 1เดือน 139']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '2 เดือน 229.-', 'text' => 'YOUTUBE บุคคล 2เดือน 229']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '3 เดือน 309.-', 'text' => 'YOUTUBE บุคคล 3เดือน 309']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => 'รายปี 1400.-', 'text' => 'YOUTUBE บุคคล รายปี 1400']],

          ['type' => 'text', 'text' => 'หัวข้อที่ 2: แบบแฟมิลี่', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md'],
          ['type' => 'button', 'style' => 'secondary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '1 เดือน 129.-', 'text' => 'YOUTUBE แฟมิลี่ 1เดือน 129']],
          ['type' => 'button', 'style' => 'secondary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '2 เดือน 219.-', 'text' => 'YOUTUBE แฟมิลี่ 2เดือน 219']],
          ['type' => 'button', 'style' => 'secondary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '3 เดือน 299.-', 'text' => 'YOUTUBE แฟมิลี่ 3เดือน 299']],
          ['type' => 'button', 'style' => 'secondary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => 'รายปี 1390.-', 'text' => 'YOUTUBE แฟมิลี่ รายปี 1390']],

          ['type' => 'separator', 'margin' => 'md'],
          ['type' => 'button', 'style' => 'link', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '⬅️ กลับสินค้าอื่นๆ', 'text' => 'สินค้าอื่น']],
        ],
      ],
    ],
  ];
}


function flex_product(string $productKey): ?array {
  $cats = catalog();
  if (!isset($cats[$productKey])) return null;
  $p = $cats[$productKey];

  $bubbles = [];
  foreach ($p['groups'] as $g) {
    $contents = [
      ['type' => 'text', 'text' => $p['title'], 'weight' => 'bold', 'size' => 'lg'],
      ['type' => 'text', 'text' => $g['name'], 'size' => 'sm', 'wrap' => true, 'color' => '#666666'],
      ['type' => 'separator', 'margin' => 'md'],
    ];

    foreach ($g['items'] as $it) {
      $label = $it['code'] . ' ' . $it['label'];
      if (mb_strlen($label) > 20) $label = $it['code'] . ' เลือกแพ็ก';
      $contents[] = [
        'type' => 'button',
        'style' => 'primary',
        'height' => 'sm',
        'action' => ['type' => 'message', 'label' => $label, 'text' => $it['code']],
      ];
    }

    $bubbles[] = [
      'type' => 'bubble',
      'hero' => [
        'type' => 'image',
        'url' => $p['image'],
        'size' => 'full',
        'aspectRatio' => '16:9',
        'aspectMode' => 'cover',
      ],
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'md',
        'contents' => $contents,
      ],
      'footer' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'sm',
        'contents' => [
          ['type' => 'text', 'text' => 'หรือพิมพ์รหัสเองได้เลย', 'size' => 'xs', 'color' => '#999999', 'wrap' => true],
        ],
      ],
    ];
  }

  return [
    'type' => 'carousel',
    'contents' => $bubbles,
  ];
}

function flex_order_summary(array $found): array {
  $title = $found['productTitle'];
  $group = $found['groupName'];
  $label = $found['item']['label'];
  $price = (int)$found['item']['price'];

  $qr = promptpay_qr_url((float)$price);

  $text =
    "สรุปรายการสั่งซื้อ\n" .
    "{$title} / {$group} / {$label}\n" .
    "ยอดชำระ: {$price}฿\n\n " .
    BANK_TEXT . "\n\n" .
    "PromptPay QR (ยอด {$price}฿) ส่งให้ด้านล่างนะคะ\n" .
    "โอนแล้วเเจ้งสลิปมาได้เลยนะคะ ขอบคุณค่ะ";

  return [
    'text' => $text,
    'qrUrl' => $qr,
    'price' => $price,
  ];
}



function payment_method_from_text(string $text): ?string {
  $t = mb_strtolower(trim($text), 'UTF-8');
  $t = preg_replace('/\s+/u', '', $t) ?? '';
  if ($t === '') return null;

  // ปุ่มจะส่งข้อความตามนี้
  if ($t === mb_strtolower('ชำระผ่านพร้อมเพย์', 'UTF-8') || $t === 'ชำระผ่านpromptpay' || $t === mb_strtolower('ชำระผ่านธนาคาร', 'UTF-8')) {
    return 'bank';
  }
  if ($t === mb_strtolower('ชำระผ่านtruewallet', 'UTF-8') || $t === mb_strtolower('ชำระผ่านtruemoney', 'UTF-8') || $t === mb_strtolower('ชำระผ่านวอเลต', 'UTF-8') || $t === mb_strtolower('ชำระผ่านทรูมันนี่วอเลต', 'UTF-8')) {
    return 'wallet';
  }

  // fallback: จับคำ
  if (str_contains($t, mb_strtolower('ชำระผ่าน', 'UTF-8'))) {
    if (str_contains($t, 'พร้อมเพย์') || str_contains($t, 'promptpay') || str_contains($t, 'ธนาคาร')) return 'bank';
    if (str_contains($t, 'truewallet') || str_contains($t, 'truemoney') || str_contains($t, 'wallet') || str_contains($t, 'ทรู') || str_contains($t, 'วอเลต')) return 'wallet';
  }
  return null;
}

function flex_payment_options(): array {
  $bankBubble = [
    'type' => 'bubble',
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'md',
      'contents' => [
        ['type' => 'text', 'text' => 'PromptPay', 'weight' => 'bold', 'size' => 'xxl', 'align' => 'center', 'color' => '#1D4E89'],
        ['type' => 'text', 'text' => 'ชำระผ่าน พร้อมเพย์ / ธนาคาร', 'size' => 'sm', 'align' => 'center', 'color' => '#64748B', 'wrap' => true],
        ['type' => 'separator', 'margin' => 'lg'],
        [
          'type' => 'button',
          'style' => 'primary',
          'height' => 'sm',
          'color' => '#1D4E89',
          'action' => ['type' => 'message', 'label' => 'ชำระผ่าน พร้อมเพย์', 'text' => 'ชำระผ่าน พร้อมเพย์'],
        ],
      ],
    ],
  ];

  $walletBubble = [
    'type' => 'bubble',
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'md',
      'contents' => [
        ['type' => 'text', 'text' => 'TrueMoney', 'weight' => 'bold', 'size' => 'xxl', 'align' => 'center', 'color' => '#F97316'],
        ['type' => 'text', 'text' => 'Wallet', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'color' => '#F97316'],
        ['type' => 'text', 'text' => 'ชำระผ่าน ทรูมันนี่วอเลต', 'size' => 'sm', 'align' => 'center', 'color' => '#64748B', 'wrap' => true],
        ['type' => 'separator', 'margin' => 'lg'],
        [
          'type' => 'button',
          'style' => 'primary',
          'height' => 'sm',
          'color' => '#F97316',
          'action' => ['type' => 'message', 'label' => 'ชำระผ่าน TrueWallet', 'text' => 'ชำระผ่าน TrueWallet'],
        ],
      ],
    ],
  ];

  return [
    'type' => 'carousel',
    'contents' => [$bankBubble, $walletBubble],
  ];
}

function flex_invoice_promptpay(string $productLine, int $price): array {
  return [
    'type' => 'bubble',
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'sm',
      'contents' => [
        ['type' => 'text', 'text' => '📋 ใบรายการสินค้า', 'weight' => 'bold', 'size' => 'xl', 'color' => '#1D4E89'],
        ['type' => 'separator', 'margin' => 'md'],

        ['type' => 'text', 'text' => "🛒 ซื้อสินค้า : {$productLine}", 'wrap' => true, 'size' => 'md', 'color' => '#334155'],

        [
          'type' => 'box',
          'layout' => 'baseline',
          'margin' => 'md',
          'contents' => [
            ['type' => 'text', 'text' => 'ราคารวม', 'flex' => 0, 'color' => '#475569'],
            ['type' => 'text', 'text' => "{$price} บาท", 'flex' => 1, 'align' => 'end', 'weight' => 'bold', 'color' => '#0f172a'],
          ],
        ],

        ['type' => 'separator', 'margin' => 'md'],

        ['type' => 'text', 'text' => 'สแกน qrcode เพื่อชำระเงิน', 'align' => 'center', 'weight' => 'bold', 'color' => '#1D4E89', 'wrap' => true, 'margin' => 'md'],

        ['type' => 'image', 'url' => BANK_QR_IMAGE_URL, 'size' => 'xl', 'aspectMode' => 'fit', 'margin' => 'md'],

        ['type' => 'text', 'text' => STORE_ACCOUNT_NAME, 'align' => 'center', 'weight' => 'bold', 'color' => '#1D4E89', 'margin' => 'md'],
        ['type' => 'text', 'text' => 'เลขบัญชี : ' . STORE_BANK_ACCOUNT_NO . ' ' . STORE_BANK_NAME, 'align' => 'center', 'weight' => 'bold', 'color' => '#1D4E89', 'size' => 'lg', 'wrap' => true],

        ['type' => 'text', 'text' => '!! เเจ้งสลิปทุกครั้งหลังโอน !!', 'align' => 'center', 'color' => '#DC2626', 'weight' => 'bold', 'wrap' => true, 'margin' => 'md'],
      ],
    ],
    'footer' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'sm',
      'contents' => [
        [
          'type' => 'button',
          'style' => 'primary',
          'color' => '#1D4E89',
          'action' => ['type' => 'clipboard', 'label' => '📋 คัดลอกเลขบัญชี', 'clipboardText' => STORE_BANK_ACCOUNT_NO],
        ],
      ],
    ],
  ];
}

function flex_invoice_truewallet(string $productLine, int $price): array {
  return [
    'type' => 'bubble',
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'sm',
      'contents' => [
        ['type' => 'text', 'text' => '📋 ใบรายการสินค้า', 'weight' => 'bold', 'size' => 'xl', 'color' => '#F97316'],
        ['type' => 'separator', 'margin' => 'md'],

        ['type' => 'text', 'text' => "🛒 ซื้อสินค้า : {$productLine}", 'wrap' => true, 'size' => 'md', 'color' => '#334155'],

        [
          'type' => 'box',
          'layout' => 'baseline',
          'margin' => 'md',
          'contents' => [
            ['type' => 'text', 'text' => 'ราคารวม', 'flex' => 0, 'color' => '#475569'],
            ['type' => 'text', 'text' => "{$price} บาท", 'flex' => 1, 'align' => 'end', 'weight' => 'bold', 'color' => '#0f172a'],
          ],
        ],

        ['type' => 'separator', 'margin' => 'md'],

        ['type' => 'text', 'text' => 'สแกน qrcode เพื่อชำระเงิน', 'align' => 'center', 'weight' => 'bold', 'color' => '#F97316', 'wrap' => true, 'margin' => 'md'],

        ['type' => 'image', 'url' => WALLET_QR_IMAGE_URL, 'size' => 'xl', 'aspectMode' => 'fit', 'margin' => 'md'],

        ['type' => 'text', 'text' => STORE_ACCOUNT_NAME, 'align' => 'center', 'weight' => 'bold', 'color' => '#DC2626', 'margin' => 'md'],
        ['type' => 'text', 'text' => 'เลขบัญชีวอเลต : ' . STORE_WALLET_NO, 'align' => 'center', 'weight' => 'bold', 'color' => '#DC2626', 'size' => 'lg', 'wrap' => true],

        ['type' => 'text', 'text' => '!! เเจ้งสลิปทุกครั้งหลังโอน !!', 'align' => 'center', 'color' => '#DC2626', 'weight' => 'bold', 'wrap' => true, 'margin' => 'md'],
      ],
    ],
    'footer' => [
  'type' => 'box',
  'layout' => 'vertical',
  'spacing' => 'sm',
  'contents' => [
    [
      'type' => 'button',
      'style' => 'primary',
      'color' => '#F59E0B',
      'action' => ['type' => 'clipboard', 'label' => '📋 คัดลอกวอเลต', 'clipboardText' => STORE_WALLET_NO],
    ],
  ],
],
  ];
}


/* =========================
   7) WEBHOOK ENTRY
   ========================= */

// ทดสอบด้วยเบราว์เซอร์ (GET) ให้ขึ้น OK เฉยๆ
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  header('Content-Type: text/plain; charset=utf-8');
  echo 'OK';
  exit;
}

$body = file_get_contents('php://input') ?: '';
$signature = $_SERVER['HTTP_X_LINE_SIGNATURE'] ?? '';

if (VERIFY_SIGNATURE) {
  if ($signature === '') {
    http_response_code(400);
    echo 'Missing signature';
    exit;
  }
  $hash = base64_encode(hash_hmac('sha256', $body, CHANNEL_SECRET, true));
  if (!hash_equals($hash, $signature)) {
    http_response_code(400);
    echo 'Bad signature';
    exit;
  }
}

$data = json_decode($body, true);
$events = $data['events'] ?? [];
if (!is_array($events) || count($events) === 0) {
  echo 'OK';
  exit;
}

// ===== ส่ง 200 ให้ LINE เร็วที่สุด แล้วค่อยประมวลผลต่อ =====
// ช่วยลดปัญหา LINE รอ/รีไทร และลดอาการลูกค้าต้องกดย้ำเมื่อระบบหน่วง
header('Content-Type: text/plain; charset=utf-8');
echo 'OK';
if (function_exists('fastcgi_finish_request')) {
  @fastcgi_finish_request(); // ปล่อย response ให้ LINE ก่อน (ถ้าเป็น PHP-FPM)
}
@ignore_user_abort(true);

foreach ($events as $event) {
  $type = $event['type'] ?? '';
  $sourceType = $event['source']['type'] ?? '';
  $userId = $event['source']['userId'] ?? '';
  $chatKey = chat_key($event);

  // 1) ตอนเพิ่มเพื่อน (follow) -> ส่งข้อความครั้งเดียว
  if (ENABLE_WELCOME && $type === 'follow' && $chatKey !== '') {
    if (!welcome_has_sent($chatKey)) {
      welcome_mark_sent($chatKey);
      line_reply($event['replyToken'], [
        welcome_flex_message(),
      ]);
    }
    continue;
  }

  // 2) ลูกค้าส่งรูป -> ตอบเฉพาะรูปที่มี QR เท่านั้น
  if ($type === 'message') {
    $msgType = $event['message']['type'] ?? '';
    if ($msgType === 'image') {
      $replyToken = $event['replyToken'] ?? '';
      $messageId  = $event['message']['id'] ?? '';

      $bytes = ($messageId !== '') ? line_get_message_content($messageId) : null;

      // รูปทั่วไปไม่ตอบ / ตอบเฉพาะรูปที่มี QR
   <?php

function line_get_display_name($userId, $channelAccessToken) {
  if (!$userId) return null;

  $url = "https://api.line.me/v2/bot/profile/" . urlencode($userId);

  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
      "Authorization: Bearer {$channelAccessToken}"
    ],
    CURLOPT_TIMEOUT => 8,
  ]);

  $res = curl_exec($ch);
  $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  if ($http !== 200 || !$res) return null;

  $json = json_decode($res, true);
  return $json['displayName'] ?? null;
}

declare(strict_types=1);

/**
 * LINE OA Webhook (XAMPP / PHP)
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
const CHANNEL_SECRET = 'e199ef9743b63f115ec71b13cac7d26d';
const CHANNEL_ACCESS_TOKEN = 'e5OY4stR82I+KRN4o3UbQVPrrCX4sEKoGAo1eLGQvGzaX4ddDlmNr6b/ip7FbjwE9wJn/EC69WqYiqhSKghNxNY8GMSdE0byZBf3ITivOIpf8oOg8s7PK4iiJMkAqt9fNMlvrVeMJygnRJ4GJgRlOQdB04t89/1O/w1cDnyilFU=';

// พร้อมเพย์ (เบอร์) สำหรับสร้าง QR
const PROMPTPAY_PHONE = '0828129100';

// QR พร้อมเพย์ (ใช้รูปคงที่แทนการสร้าง QR แบบไดนามิก)
const STATIC_QR_IMAGE_URL = 'https://manager.line-scdn.net/0hqi1I6-1WLkYMMD-ClSVREV11ICt7HjcOYg1gZVVrCzZydhZTYgo8I0FVBHZJSAJbUTAgZlZCG3dAaRVMZTNgaUJ7EDBzZjRTTAozIFdFADBaXDMYTCY';

// ===== ใบเสนอราคาแบบใหม่ (เลือกช่องทางชำระเงิน) =====
const BANK_QR_IMAGE_URL   = 'https://img2.pic.in.th/line_oa_chat_260209_224718.jpg';
const WALLET_QR_IMAGE_URL = 'https://img2.pic.in.th/line_oa_chat_260212_193657.jpg';
const WALLET_DEEPLINK_URL = 'https:/';

const STORE_ACCOUNT_NAME     = 'นาย ธีรติกรณ์ ชุนรัตน';
const STORE_BANK_ACCOUNT_NO  = '5340706621';
const STORE_BANK_NAME        = 'กรุงไทย';
const STORE_WALLET_NO        = '0801852952';


// SlipOK (ตรวจสลิป)
const SLIPOK_BRANCH_ID = ''; // ใส่ Branch ID ของคุณ
const SLIPOK_API_KEY   = ''; // ใส่ API Key ของคุณ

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
   2.5) LINE GET CONTENT + SLIPOK CHECK
   ========================= */
function line_get_message_content(string $messageId): ?string {
  if ($messageId === '') return null;

  $url = 'https://api-data.line.me/v2/bot/message/' . rawurlencode($messageId) . '/content';
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_HTTPGET => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
      'Authorization: Bearer ' . CHANNEL_ACCESS_TOKEN,
    ],
    CURLOPT_TIMEOUT => 20,
  ]);

  $bin = curl_exec($ch);
  $errno = curl_errno($ch);
  $err = curl_error($ch);
  $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  if ($bin === false || $errno !== 0 || $http >= 300) {
    log_debug("LINE get content failed http={$http} errno={$errno} err={$err}");
    return null;
  }
  return (string)$bin;
}

/* =========================
   2.6) QR DETECT (ตอบเฉพาะรูปที่มี QR)
   ========================= */
function cmd_exists(string $cmd): bool {
  $cmd = trim($cmd);
  if ($cmd === '') return false;

  $isWin = (stripos(PHP_OS_FAMILY, 'Windows') !== false);
  $check = $isWin ? ("where " . $cmd . " 2>NUL") : ("command -v " . $cmd . " 2>/dev/null");
  $out = @shell_exec($check);
  return is_string($out) && trim($out) !== '';
}

function qr_decode_bytes(string $bytes): array {
  if ($bytes === '') return [];

  $tmp = tempnam(sys_get_temp_dir(), 'qr_');
  if ($tmp === false) return [];
  @file_put_contents($tmp, $bytes);

  $decoded = [];

  try {
    // 1) ถ้าเครื่องมี zbarimg จะอ่าน QR แบบ local (ไม่ส่งออกนอกเครื่อง)
    if (cmd_exists('zbarimg')) {
      $isWin = (stripos(PHP_OS_FAMILY, 'Windows') !== false);
      $redir = $isWin ? " 2>NUL" : " 2>/dev/null";
      $cmd = 'zbarimg -q --raw ' . escapeshellarg($tmp) . $redir;
      $out = @shell_exec($cmd);
      if (is_string($out)) {
        foreach (preg_split('/\r\n|\r|\n/', trim($out)) as $line) {
          $line = trim($line);
          if ($line !== '') $decoded[] = $line;
        }
      }
    } else {
      // 2) fallback: ใช้บริการอ่าน QR ทั่วไป (กรณีไม่มี zbarimg)
      if (function_exists('curl_init') && class_exists('CURLFile')) {
        $ch = curl_init('https://api.qrserver.com/v1/read-qr-code/');
        $file = new CURLFile($tmp);
        curl_setopt_array($ch, [
          CURLOPT_POST => true,
          CURLOPT_RETURNTRANSFER => true,
          CURLOPT_TIMEOUT => 12,
          CURLOPT_POSTFIELDS => ['file' => $file],
        ]);
        $resp = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (is_string($resp) && $http < 300) {
          $j = json_decode($resp, true);
          if (is_array($j)) {
            foreach ($j as $item) {
              $sym = $item['symbol'] ?? null;
              if (is_array($sym)) {
                foreach ($sym as $s) {
                  $d = $s['data'] ?? '';
                  if (is_string($d)) {
                    $d = trim($d);
                    if ($d !== '') $decoded[] = $d;
                  }
                }
              }
            }
          }
        }
      }
    }
  } finally {
    @unlink($tmp);
  }

  $decoded = array_values(array_unique($decoded));
  $decoded = array_values(array_filter($decoded, function($v){
    return is_string($v) && trim($v) !== '';
  }));
  return $decoded;
}

function image_has_qr(string $bytes): bool {
  return count(qr_decode_bytes($bytes)) > 0;
}


function slipok_receiver_matches_store(array $data): bool {
  $recv = $data['receiver'] ?? [];
  if (!is_array($recv)) $recv = [];

  $name  = (string)($recv['displayName'] ?? ($recv['name'] ?? ''));
  $acc   = (string)(($recv['account']['value'] ?? '') ?? '');
  $proxy = (string)(($recv['proxy']['value'] ?? '') ?? '');

  $hay = mb_strtolower(preg_replace('/\s+/u', '', $name . ' ' . $acc . ' ' . $proxy));

  // ตัวตนบัญชีร้าน (เช็คแบบ partial)
  $needles = [
    'อินทรสมบัติ',
    'ชุนรัตน',
    '6810', // 1941826810
    '4018', // 0980514018
  ];
  foreach ($needles as $n) {
    $nn = mb_strtolower(preg_replace('/\s+/u', '', (string)$n));
    if ($nn !== '' && str_contains($hay, $nn)) return true;
  }
  return false;
}

function slipok_check_slip_bytes(string $bytes, ?float $expectedAmount = null): array {
  if (SLIPOK_BRANCH_ID === '' || SLIPOK_API_KEY === '') {
    return [
      'ok' => false,
      'text' => 'ยังไม่ได้ตั้งค่า SlipOK (SLIPOK_BRANCH_ID / SLIPOK_API_KEY) ค่ะ',
    ];
  }

  $tmp = tempnam(sys_get_temp_dir(), 'slip_');
  if ($tmp === false) {
    return ['ok' => false, 'text' => 'ระบบไม่สามารถสร้างไฟล์ชั่วคราวเพื่อตรวจสลิปได้ค่ะ'];
  }
  $tmpFile = $tmp . '.jpg';
  @rename($tmp, $tmpFile);
  @file_put_contents($tmpFile, $bytes);

  $url = 'https://api.slipok.com/api/line/apikey/' . rawurlencode(SLIPOK_BRANCH_ID);

  $post = [
    'files' => new CURLFile($tmpFile, 'image/jpeg', 'slip.jpg'),
    'log'   => 'true',
  ];
  if ($expectedAmount !== null && $expectedAmount > 0) {
    $post['amount'] = (string)$expectedAmount;
  }

  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
      'x-authorization: ' . SLIPOK_API_KEY,
    ],
    CURLOPT_POSTFIELDS => $post,
    CURLOPT_TIMEOUT => 25,
  ]);

  $resp = curl_exec($ch);
  $errno = curl_errno($ch);
  $err = curl_error($ch);
  $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  @unlink($tmpFile);

  if ($resp === false || $errno !== 0 || $http >= 300) {
    log_debug("SlipOK failed http={$http} errno={$errno} err={$err} resp={$resp}");
    return [
      'ok' => false,
      'text' => 'ตรวจสอบสลิปไม่สำเร็จ กรุณาลองส่งรูปสลิปใหม่อีกครั้งค่ะ',
    ];
  }

  $j = json_decode((string)$resp, true);
  if (!is_array($j)) {
    log_debug("SlipOK invalid json resp={$resp}");
    return [
      'ok' => false,
      'text' => 'ตรวจสอบสลิปไม่สำเร็จ (รูปแบบข้อมูลผิดพลาด) กรุณาส่งใหม่ค่ะ',
    ];
  }

  if (($j['success'] ?? false) !== true) {
    $msg = (string)($j['message'] ?? 'ตรวจสอบสลิปไม่สำเร็จ');
    return ['ok' => false, 'text' => 'ตรวจสอบสลิปไม่สำเร็จ: ' . $msg];
  }

  $data = $j['data'] ?? null;
  if (!is_array($data)) {
    return ['ok' => false, 'text' => 'ตรวจสอบสลิปไม่สำเร็จ (ไม่พบข้อมูลสลิป)'];
  }

  if (($data['success'] ?? false) !== true) {
    $msg = (string)($data['message'] ?? 'สลิปไม่ถูกต้อง');
    return ['ok' => false, 'text' => '❌ ' . $msg];
  }

  $amt = $data['amount'] ?? null;
  $sender = $data['sender'] ?? [];
  $receiver = $data['receiver'] ?? [];

  $senderName = (string)(($sender['displayName'] ?? ($sender['name'] ?? '-')) ?? '-');
  $recvName   = (string)(($receiver['displayName'] ?? ($receiver['name'] ?? '-')) ?? '-');

  $date = (string)($data['transDate'] ?? '');
  $time = (string)($data['transTime'] ?? '');
  $ref  = (string)($data['transRef'] ?? '');

  $out = "✅ สลิปถูกต้อง\n";
  if ($amt !== null && $amt !== '') $out .= "ยอด: {$amt} บาท\n";
  if ($senderName !== '') $out .= "ผู้โอน: {$senderName}\n";
  if ($date !== '' || $time !== '') $out .= "วันเวลา: {$date} {$time}\n";
  if ($recvName !== '') $out .= "ผู้รับ: {$recvName}\n";
  if ($ref !== '') $out .= "อ้างอิง: {$ref}\n";

  // เช็คยอด (ถ้ามี)
  if ($expectedAmount !== null && $amt !== null && is_numeric($amt)) {
    $diff = abs(((float)$amt) - $expectedAmount);
    if ($diff > 0.01) {
      $out .= "⚠️ ยอดในสลิปไม่ตรง (คาดว่า {$expectedAmount} บาท)\n";
    }
  }

  // เช็คผู้รับ (ชื่อ/เลขท้าย)
  if (!slipok_receiver_matches_store($data)) {
    $out .= "⚠️ ชื่อ/บัญชีผู้รับไม่ตรงกับบัญชีร้าน กรุณาตรวจสอบก่อนนะคะ\n";
  }

  return ['ok' => true, 'text' => trim($out)];
}

function slipok_verify_line_image(string $messageId, ?float $expectedAmount = null): array {
  $bytes = line_get_message_content($messageId);
  if ($bytes === null) {
    return ['ok' => false, 'text' => 'ไม่สามารถอ่านรูปได้ กรุณาส่งรูปสลิปใหม่อีกครั้งค่ะ'];
  }
  return slipok_check_slip_bytes($bytes, $expectedAmount);
}


/* =========================
   3) WELCOME ONCE (กันส่งซ้ำ)
   ========================= */
// ปรับได้ตามต้องการ: ส่งข้อความต้อนรับซ้ำได้เมื่อห่างจากครั้งล่าสุดกี่วินาที
// - ตั้งเป็น 0   = ส่งครั้งเดียว "ตลอดไป" (ถ้าเคยส่งแล้ว จะไม่ส่งอีก)
// - ตั้งเป็น 10800 = ส่งได้ไม่เกินทุก 3 ชั่วโมง (ตามที่ขอ 2–3 ชม/ครั้ง)
const WELCOME_COOLDOWN_SECONDS = 86400;
// เปิด/ปิดข้อความทักทายอัตโนมัติ (ผู้ใช้ขอปิด เพื่อไม่ให้ส่งซ้ำเวลาเจ้าของกดคีย์เวิร์ด)
const ENABLE_WELCOME = true;


/**
 * สร้างคีย์อ้างอิง "แชทนั้นๆ" เพื่อเก็บสถานะทักทายแบบรายแชท
 * - แชทเดี่ยว: user:{userId}
 * - กรุ๊ป: group:{groupId}
 * - ห้อง: room:{roomId}
 */
function chat_key(array $event): string {
  $src = $event['source'] ?? [];
  $type = $src['type'] ?? '';
  if ($type === 'group' && !empty($src['groupId'])) return 'group:' . $src['groupId'];
  if ($type === 'room'  && !empty($src['roomId']))  return 'room:'  . $src['roomId'];
  if (!empty($src['userId'])) return 'user:' . $src['userId'];
  return '';
}


function welcome_store_path(): string {
  $dir = __DIR__ . '/data';
  if (!is_dir($dir)) @mkdir($dir, 0777, true);
  return $dir . '/welcome_sent.json';
}

function welcome_has_sent(string $chatKey): bool {
  $path = welcome_store_path();
  if (!is_file($path)) return false;

  $raw = @file_get_contents($path);
  if (!$raw) return false;

  $data = json_decode($raw, true);
  if (!is_array($data)) return false;

  if (!isset($data[$chatKey])) return false;

  $ts = (int)$data[$chatKey];

  // 0 = ส่งครั้งเดียวตลอดไป
  if (WELCOME_COOLDOWN_SECONDS <= 0) return true;

  // ส่งได้ใหม่เมื่อเกินช่วง cooldown
  return (time() - $ts) < WELCOME_COOLDOWN_SECONDS;
}

function welcome_mark_sent(string $chatKey): void {
  $path = welcome_store_path();
  $data = [];

  if (is_file($path)) {
    $raw = @file_get_contents($path);
    $j = json_decode((string)$raw, true);
    if (is_array($j)) $data = $j;
  }

  $data[$chatKey] = time();

  // เขียนแบบ lock เพื่อกันชนกันหลาย request
  @file_put_contents(
    $path,
    json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    LOCK_EX
  );
}

// Flex Message: ข้อความต้อนรับ + ปุ่ม "เมนู"
function welcome_flex_message(): array {
  return [
    'type' => 'flex',
    'altText' => 'สวัสดีค่ะ 😊 กดเมนูเพื่อสมัครแอพ',
    'contents' => [
      'type' => 'bubble',
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'sm',
        'contents' => [
          [
            'type' => 'text',
            'text' => 'สวัสดีค่ะ 😊',
            'weight' => 'bold',
            'size' => 'lg',
            'wrap' => true
          ],
          [
            'type' => 'text',
            'text' => 'หากต้องการสมัครแอพ กดที่คำว่า “เมนู” ได้เลยค่ะ',
            'wrap' => true
          ],
          [
            'type' => 'text',
            'text' => 'ถ้ากดแล้วไม่ขึ้น รอสักครู่ ระบบกำลังโหลดนะคะ',
            'size' => 'sm',
            'color' => '#888888',
            'wrap' => true
          ],
        ],
      ],
      'footer' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'sm',
        'contents' => [
          [
            'type' => 'button',
            'style' => 'primary',
            'action' => [
              'type' => 'message',
              'label' => 'เมนู',
              'text' => 'เมนู'
            ]
          ],
        ],
      ],
    ],
  ];
}

/* =========================
   3.5) LAST ORDER (เก็บยอดล่าสุดต่อ user)
   ========================= */
function last_order_store_path(): string {
  $dir = __DIR__ . '/data';
  if (!is_dir($dir)) @mkdir($dir, 0777, true);
  return $dir . '/last_order.json';
}
function last_order_get(string $userId): ?float {
  $path = last_order_store_path();
  if (!is_file($path)) return null;
  $raw = @file_get_contents($path);
  if (!$raw) return null;
  $data = json_decode($raw, true);
  if (!is_array($data)) return null;
  if (!isset($data[$chatKey])) return null;
  $v = $data[$userId];
  if (!is_numeric($v)) return null;
  return (float)$v;
}
function last_order_set(string $userId, float $amount): void {
  if ($userId === '') return;
  $path = last_order_store_path();
  $data = [];
  if (is_file($path)) {
    $raw = @file_get_contents($path);
    $j = json_decode((string)$raw, true);
    if (is_array($j)) $data = $j;
  }
  $data[$userId] = $amount;
  @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}



/* =========================
   3.6) PENDING ORDER (เก็บรายละเอียดออเดอร์ เพื่อรอเลือกช่องทางชำระเงิน)
   ========================= */
function pending_order_store_path(): string {
  $dir = __DIR__ . '/data';
  if (!is_dir($dir)) @mkdir($dir, 0777, true);
  return $dir . '/pending_order.json';
}

function pending_order_set(string $userId, array $order): void {
  if ($userId === '') return;
  $path = pending_order_store_path();
  $data = [];
  if (is_file($path)) {
    $raw = @file_get_contents($path);
    $j = json_decode((string)$raw, true);
    if (is_array($j)) $data = $j;
  }
  $order['ts'] = (int)($order['ts'] ?? time());
  $data[$userId] = $order;
  @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

function pending_order_get(string $userId): ?array {
  if ($userId === '') return null;
  $path = pending_order_store_path();
  if (!is_file($path)) return null;
  $raw = @file_get_contents($path);
  if (!$raw) return null;
  $data = json_decode((string)$raw, true);
  if (!is_array($data) || !isset($data[$userId]) || !is_array($data[$userId])) return null;

  $order = $data[$userId];
  $ts = (int)($order['ts'] ?? 0);

  // หมดอายุ 24 ชั่วโมง
  if ($ts > 0 && (time() - $ts) > 86400) {
    pending_order_clear($userId);
    return null;
  }
  return $order;
}

function pending_order_clear(string $userId): void {
  if ($userId === '') return;
  $path = pending_order_store_path();
  if (!is_file($path)) return;

  $raw = @file_get_contents($path);
  if (!$raw) return;

  $data = json_decode((string)$raw, true);
  if (!is_array($data) || !isset($data[$userId])) return;

  unset($data[$userId]);
  @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

/* =========================
   4) PromptPay QR (EMV TLV + CRC16)
   ========================= */
function pp_crc16(string $data): string {
  // CRC-16/CCITT-FALSE (poly 0x1021, init 0xFFFF)
  $crc = 0xFFFF;
  $len = strlen($data);
  for ($i = 0; $i < $len; $i++) {
    $crc ^= (ord($data[$i]) << 8);
    for ($b = 0; $b < 8; $b++) {
      $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) : ($crc << 1);
      $crc &= 0xFFFF;
    }
  }
  return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
}

function tlv(string $id, string $value): string {
  $len = strlen($value);
  return $id . str_pad((string)$len, 2, '0', STR_PAD_LEFT) . $value;
}

function pp_phone_0066(string $phone): string {
  $p = preg_replace('/\D+/', '', $phone);
  if ($p === null) $p = '';
  if (str_starts_with($p, '0')) $p = substr($p, 1);     // 082... -> 82...
  if (!str_starts_with($p, '66')) $p = '66' . $p;        // -> 6682...
  if (!str_starts_with($p, '0066')) $p = '00' . $p;      // -> 006682...
  return $p;
}

function promptpay_payload_phone_amount(string $phone, float $amount): string {
  $amt = number_format($amount, 2, '.', '');
  $pp = pp_phone_0066($phone);

  // Merchant Account Information (PromptPay): ID 29
  $merchantInfo = tlv('00', 'A000000677010111') . tlv('01', $pp);

  $payload =
    tlv('00', '01') .              // Payload Format Indicator
    tlv('01', '12') .              // Point of Initiation Method (12 = dynamic)
    tlv('29', $merchantInfo) .     // PromptPay
    tlv('52', '0000') .            // Merchant Category Code
    tlv('53', '764') .             // THB
    tlv('54', $amt) .              // Amount
    tlv('58', 'TH') .              // Country
    tlv('59', 'THIRATIKORN') .     // Merchant Name (ปรับได้)
    tlv('60', 'BANGKOK');          // City (ปรับได้)

  // CRC (63)
  $payloadNoCrc = $payload . '6304';
  $crc = pp_crc16($payloadNoCrc);
  return $payloadNoCrc . $crc;
}

function promptpay_qr_url(float $amount): string {
  // ใช้ QR รูปคงที่ (ตามที่กำหนด) แทนการสร้าง QR ตามยอด
  return STATIC_QR_IMAGE_URL;
}

/* =========================
   5) CATALOG (สินค้า/รหัส)
   ========================= */
function catalog(): array {
  return [
    'NETFLIX' => [
      'title' => 'NETFLIX',
      'subtitle' => "ราคา Netflix 4K จอส่วนตัว\n(แอคหาร5 พร้อมกันได้4)",
      'image' => 'https://platform.theverge.com/wp-content/uploads/sites/2/chorus/uploads/chorus_asset/file/15844974/netflixlogo.0.0.1466448626.png?quality=90&strip=all&crop=1.2535702951444%2C0%2C97.492859409711%2C100&w=2400',
      'groups' => [
        [
          'name' => 'มือถือ iPad คอม🍁',
          'items' => [
            ['code' => 'NF1', 'label' => '7วัน 39฿',  'price' => 39],
            ['code' => 'NF2', 'label' => '30วัน 110฿', 'price' => 110],
          ],
        ],
        [
          'name' => 'ทีวีและอุปกรณ์ต่างๆ',
          'items' => [
            ['code' => 'NF3', 'label' => '7วัน 55฿',  'price' => 55],
            ['code' => 'NF4', 'label' => '30วัน 170฿', 'price' => 170],
          ],
        ],
        [
          'name' => 'จอเสริมส่วนตัวไม่ชนไม่หารกับใคร',
          'items' => [
            ['code' => 'NF5', 'label' => '7วัน 89฿',  'price' => 89],
            ['code' => 'NF6', 'label' => '30วัน 199฿', 'price' => 199],
          ],
        ],
      ],
    ],

    'IQIYI' => [
      'title' => 'IQIYI',
      'subtitle' => 'ราคา IQIYI🥑🥑',
      'image' => 'https://images-eds-ssl.xboxlive.com/image?url=4rt9.lXDC4H_93laV1_eHHFT949fUipzkiFOBH3fAiZZUCdYojwUyX2aTonS1aIwMrx6NUIsHfUHSLzjGJFxxtKW9JBQRXmiF9WwKoKZOyNbW1zhs1E97.OjVVvkkLXDMh9DjA2zTL7C9CrVFcZA61gJTRQOpqe8QQ4mpHEJCPU-&format=source',
      'groups' => [
        [
          'name' => 'แพ็กเกจ',
          'items' => [
            ['code' => 'IQ1', 'label' => '30วัน 49฿ ชน',   'price' => 49],
            ['code' => 'IQ2', 'label' => '30วัน 79฿ ไม่ชน', 'price' => 79],
            ['code' => 'IQ3', 'label' => '30วัน 110฿ ยกแอค', 'price' => 110],
          ],
        ],
      ],
    ],

    'DISNEY' => [
      'title' => 'Disney+🍒🍒',
      'subtitle' => 'รับเคลมกดใหม่ฟรีหากหลุดต้องมีหลักฐาน',
      'image' => 'https://storage.googleapis.com/techsauce-prod/uploads/2018/11/Disney-Logo-700x464.jpg',
      'groups' => [
        [
          'name' => 'ราคา Disney+ 1 วัน',
          'items' => [
            ['code' => 'DS1', 'label' => '1วัน 39฿ ไม่ชน', 'price' => 39],
          ],
        ],
        [
          'name' => 'ราคา Disney+ 7 วัน',
          'items' => [
            ['code' => 'DS2', 'label' => '7วัน 69฿ จอชน', 'price' => 69],
            ['code' => 'DS3', 'label' => '7วัน 79฿ ไม่ชน', 'price' => 79],
          ],
        ],
        [
          'name' => 'ราคา Disney+ 30 วัน',
          'items' => [
            ['code' => 'DS4', 'label' => '30วัน 149฿ ไม่ชน', 'price' => 149],
            ['code' => 'DS5', 'label' => '30วัน 139฿ จอชน', 'price' => 139],
          ],
        ],
      ],
    ],

    'WETV' => [
      'title' => 'WETV🍇',
      'subtitle' => 'ราคา WETV🍇',
      'image' => 'https://s.isanook.com/hi/0/ud/317/1589347/file.jpg',
      'groups' => [
        [
          'name' => 'แพ็กเกจ',
          'items' => [
            ['code' => 'WE1', 'label' => '30วัน 49฿ ชน', 'price' => 49],
            ['code' => 'WE2', 'label' => '30วัน 79฿ ไม่ชน', 'price' => 79],
            ['code' => 'WE3', 'label' => '30วัน 120฿ ยกแอค', 'price' => 120],
            ['code' => 'WE4', 'label' => '90วัน 99฿ หาร4ชน', 'price' => 99],
          ],
        ],
      ],
    ],

    'HBOMAX' => [
      'title' => 'HBO MAX 🥦',
      'subtitle' => 'เลือกความชัดได้',
      'image' => 'https://www.thumbsup.in.th/wp-content/uploads/2022/01/262427743_1364470070705092_4038507446999668489_n.png',
      'groups' => [
        [
          'name' => 'FULL HD🍍',
          'items' => [
            ['code' => 'HB1', 'label' => '30วัน 79฿ จอชน', 'price' => 79],
            ['code' => 'HB2', 'label' => '30วัน 99฿ ไม่ชน', 'price' => 99],
          ],
        ],
        [
          'name' => '4K',
          'items' => [
            ['code' => 'HB3', 'label' => '30วัน 129฿ จอชน', 'price' => 129],
            ['code' => 'HB4', 'label' => '30วัน 139฿ ไม่ชน', 'price' => 139],
          ],
        ],
      ],
    ],
  ];
}

function find_by_code(string $code): ?array {
  $code = strtoupper(trim($code));
  foreach (catalog() as $productKey => $p) {
    foreach ($p['groups'] as $g) {
      foreach ($g['items'] as $item) {
        if ($item['code'] === $code) {
          return [
            'productKey' => $productKey,
            'productTitle' => $p['title'],
            'groupName' => $g['name'],
            'item' => $item,
            'note' => $p['subtitle'] ?? '',
          ];
        }
      }
    }
  }
  return null;
}

/* =========================
   6) FLEX BUILDERS
   ========================= */
function flex_main_menu(): array {
  $cats = catalog();
  $buttons = [];
  foreach ($cats as $key => $p) {
    $buttons[] = [
      'type' => 'button',
      'style' => 'primary',
      'height' => 'sm',
      'action' => ['type' => 'message', 'label' => $p['title'], 'text' => $key],
    ];
  }
  $buttons[] = [
    'type' => 'button',
    'style' => 'secondary',
    'height' => 'sm',
    'action' => ['type' => 'message', 'label' => 'สินค้าอื่นๆ', 'text' => 'สินค้าอื่น'],
  ];

  return [
    'type' => 'bubble',
    'hero' => [
      'type' => 'image',
      'url' => 'https://zeroth-bronze-le9xjnni1y.edgeone.app/W8efnuvhJIiq85FTEW9qb-3CpBKDRyZHdflKnc0e8OW0TomUZmTHrOgsDDRf4LULxFBN0QByXfT68gvNrQ45ugnpn7aLhnG24okrREelbMXfTKnnrHmtD7y8AB4IzQWykCPUNF5rJUTpUxwFl42Qjw==.jpg',
      'size' => 'full',
      'aspectRatio' => '16:9',
      'aspectMode' => 'cover',
    ],
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'md',
      'contents' => array_merge([
        ['type' => 'text', 'text' => 'เมนูสินค้า', 'weight' => 'bold', 'size' => 'xl'],
        ['type' => 'text', 'text' => 'กดเลือกหมวด หรือพิมพ์รหัสสินค้า (เช่น NF1, DS4)', 'size' => 'sm', 'wrap' => true, 'color' => '#666666'],
      ], $buttons),
    ],
  ];
}



// ==========================
// FLEX: เมนูสินค้าเพิ่มเติม (สินค้าอื่นๆ) — แบบสวย + มีรูป + แยกสินค้า
// ==========================
function flex_other_products_menu(): array {
  $items = [
    [
      'key' => 'VIU',
      'title' => 'VIU',
      'subtitle' => 'กดเพื่อดูแพ็กเกจ/ราคา',
      'image' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/3/3b/Viu_logo.svg/512px-Viu_logo.svg.png',
      'actionText' => 'VIU',
    ],
    [
      'key' => 'PRIME',
      'title' => 'Prime Video',
      'subtitle' => 'กดเพื่อดูแพ็กเกจ/ราคา',
      'image' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/1/11/Amazon_Prime_Video_logo.svg/512px-Amazon_Prime_Video_logo.svg.png',
      'actionText' => 'PRIME',
    ],
    [
      'key' => 'YOUKU',
      'title' => 'YOUKU',
      'subtitle' => 'กดเพื่อดูแพ็กเกจ/ราคา',
      'image' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/3/3e/Youku_logo.svg/512px-Youku_logo.svg.png',
      'actionText' => 'YOUKU',
    ],
    [
      'key' => 'YOUTUBE',
      'title' => 'YOUTUBE',
      'subtitle' => 'กดเพื่อดูแพ็กเกจ/ราคา',
      'image' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/b/b8/YouTube_Logo_2017.svg/512px-YouTube_Logo_2017.svg.png',
      'actionText' => 'YOUTUBE',
    ],
  ];

  $bubbles = [];
  foreach ($items as $it) {
    $bubbles[] = [
      'type' => 'bubble',
      'size' => 'mega',
      'hero' => [
        'type' => 'image',
        'url' => $it['image'],
        'size' => 'full',
        'aspectRatio' => '16:9',
        'aspectMode' => 'fit',
        'backgroundColor' => '#FFFFFF',
      ],
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'sm',
        'contents' => [
          ['type' => 'text', 'text' => $it['title'], 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'wrap' => true],
          ['type' => 'text', 'text' => $it['subtitle'], 'size' => 'sm', 'color' => '#888888', 'align' => 'center', 'wrap' => true],
          [
            'type' => 'button',
            'style' => 'primary',
            'height' => 'sm',
            'action' => ['type' => 'message', 'label' => 'ดูตัวเลือกสินค้า', 'text' => $it['actionText']],
          ],
        ],
      ],
    ];
  }

  return [
    'type' => 'flex',
    'altText' => 'สินค้าเพิ่มเติม',
    'contents' => [
      'type' => 'carousel',
      'contents' => $bubbles,
    ],
  ];
}

function flex_viu_options(): array {
  return [
    'type' => 'flex',
    'altText' => 'VIU ราคา/แพ็กเกจ',
    'contents' => [
      'type' => 'bubble',
      'size' => 'mega',
      'hero' => [
        'type' => 'image',
        'url' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/3/3b/Viu_logo.svg/512px-Viu_logo.svg.png',
        'size' => 'full',
        'aspectRatio' => '16:9',
        'aspectMode' => 'fit',
        'backgroundColor' => '#FFFFFF',
      ],
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'md',
        'contents' => [
          ['type' => 'text', 'text' => 'VIU', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center'],
          ['type' => 'text', 'text' => 'ราคา VIU', 'size' => 'sm', 'color' => '#888888', 'align' => 'center'],
          ['type' => 'separator', 'margin' => 'md'],

          ['type' => 'text', 'text' => 'หัวข้อที่ 1: หาร 4 มีชน', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '30 วัน 39.-', 'text' => 'VIU หาร4 30วัน 39']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '60 วัน 59.-', 'text' => 'VIU หาร4 60วัน 59']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '90 วัน 69.-', 'text' => 'VIU หาร4 90วัน 69']],

          ['type' => 'text', 'text' => 'หัวข้อที่ 2: แอคส่วนตัว', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md'],
          ['type' => 'button', 'style' => 'secondary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '30 วัน 79.-', 'text' => 'VIU ส่วนตัว 30วัน 79']],

          ['type' => 'separator', 'margin' => 'md'],
          ['type' => 'button', 'style' => 'link', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '⬅️ กลับสินค้าอื่นๆ', 'text' => 'สินค้าอื่น']],
        ],
      ],
    ],
  ];
}

function flex_prime_options(): array {
  return [
    'type' => 'flex',
    'altText' => 'Prime Video ราคา/แพ็กเกจ',
    'contents' => [
      'type' => 'bubble',
      'size' => 'mega',
      'hero' => [
        'type' => 'image',
        'url' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/1/11/Amazon_Prime_Video_logo.svg/512px-Amazon_Prime_Video_logo.svg.png',
        'size' => 'full',
        'aspectRatio' => '16:9',
        'aspectMode' => 'fit',
        'backgroundColor' => '#FFFFFF',
      ],
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'md',
        'contents' => [
          ['type' => 'text', 'text' => 'Prime Video', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'wrap' => true],
          ['type' => 'text', 'text' => 'ราคา Prime', 'size' => 'sm', 'color' => '#888888', 'align' => 'center'],
          ['type' => 'separator', 'margin' => 'md'],

          ['type' => 'text', 'text' => 'หัวข้อที่ 1: 7 วัน แบบมีชน', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '7 วัน 29.- (หาร6)', 'text' => 'PRIME 7วัน 29 หาร6']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '7 วัน 49.- (หาร4)', 'text' => 'PRIME 7วัน 49 หาร4']],

          ['type' => 'text', 'text' => 'หัวข้อที่ 2: 30 วัน', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md'],
          ['type' => 'button', 'style' => 'secondary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '30 วัน 79.- (ชน)', 'text' => 'PRIME 30วัน 79 ชน']],
          ['type' => 'button', 'style' => 'secondary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '30 วัน 99.- (ไม่ชน)', 'text' => 'PRIME 30วัน 99 ไม่ชน']],

          ['type' => 'separator', 'margin' => 'md'],
          ['type' => 'button', 'style' => 'link', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '⬅️ กลับสินค้าอื่นๆ', 'text' => 'สินค้าอื่น']],
        ],
      ],
    ],
  ];
}

function flex_youku_options(): array {
  return [
    'type' => 'flex',
    'altText' => 'YOUKU ราคา/แพ็กเกจ',
    'contents' => [
      'type' => 'bubble',
      'size' => 'mega',
      'hero' => [
        'type' => 'image',
        'url' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/3/3e/Youku_logo.svg/512px-Youku_logo.svg.png',
        'size' => 'full',
        'aspectRatio' => '16:9',
        'aspectMode' => 'fit',
        'backgroundColor' => '#FFFFFF',
      ],
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'md',
        'contents' => [
          ['type' => 'text', 'text' => 'YOUKU', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center'],
          ['type' => 'text', 'text' => 'ราคา YOUKU', 'size' => 'sm', 'color' => '#888888', 'align' => 'center'],
          ['type' => 'separator', 'margin' => 'md'],

          ['type' => 'text', 'text' => 'หัวข้อที่ 1: เลือกรายการ', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '30 วัน 49.- (ชน)', 'text' => 'YOUKU 30วัน 49 ชน']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '30 วัน 59.- (ชนน้อย)', 'text' => 'YOUKU 30วัน 59 ชนน้อย']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '30 วัน 69.- (ไม่ชน)', 'text' => 'YOUKU 30วัน 69 ไม่ชน']],

          ['type' => 'separator', 'margin' => 'md'],
          ['type' => 'button', 'style' => 'link', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '⬅️ กลับสินค้าอื่นๆ', 'text' => 'สินค้าอื่น']],
        ],
      ],
    ],
  ];
}

function flex_youtube_options(): array {
  return [
    'type' => 'flex',
    'altText' => 'YOUTUBE ราคา/แพ็กเกจ',
    'contents' => [
      'type' => 'bubble',
      'size' => 'mega',
      'hero' => [
        'type' => 'image',
        'url' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/b/b8/YouTube_Logo_2017.svg/512px-YouTube_Logo_2017.svg.png',
        'size' => 'full',
        'aspectRatio' => '16:9',
        'aspectMode' => 'fit',
        'backgroundColor' => '#FFFFFF',
      ],
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'md',
        'contents' => [
          ['type' => 'text', 'text' => 'YOUTUBE', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center'],
          ['type' => 'text', 'text' => 'แบบต่อเมลได้ ใช้เมลลูกค้าเท่านั้น', 'size' => 'xs', 'color' => '#888888', 'wrap' => true, 'align' => 'center'],
          ['type' => 'separator', 'margin' => 'md'],

          ['type' => 'text', 'text' => 'หัวข้อที่ 1: แบบบุคคล (เมลติด 12 เดือนสมัครได้)', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '1 เดือน 139.-', 'text' => 'YOUTUBE บุคคล 1เดือน 139']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '2 เดือน 229.-', 'text' => 'YOUTUBE บุคคล 2เดือน 229']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '3 เดือน 309.-', 'text' => 'YOUTUBE บุคคล 3เดือน 309']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => 'รายปี 1400.-', 'text' => 'YOUTUBE บุคคล รายปี 1400']],

          ['type' => 'text', 'text' => 'หัวข้อที่ 2: แบบแฟมิลี่', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md'],
          ['type' => 'button', 'style' => 'secondary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '1 เดือน 129.-', 'text' => 'YOUTUBE แฟมิลี่ 1เดือน 129']],
          ['type' => 'button', 'style' => 'secondary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '2 เดือน 219.-', 'text' => 'YOUTUBE แฟมิลี่ 2เดือน 219']],
          ['type' => 'button', 'style' => 'secondary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '3 เดือน 299.-', 'text' => 'YOUTUBE แฟมิลี่ 3เดือน 299']],
          ['type' => 'button', 'style' => 'secondary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => 'รายปี 1390.-', 'text' => 'YOUTUBE แฟมิลี่ รายปี 1390']],

          ['type' => 'separator', 'margin' => 'md'],
          ['type' => 'button', 'style' => 'link', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '⬅️ กลับสินค้าอื่นๆ', 'text' => 'สินค้าอื่น']],
        ],
      ],
    ],
  ];
}


function flex_product(string $productKey): ?array {
  $cats = catalog();
  if (!isset($cats[$productKey])) return null;
  $p = $cats[$productKey];

  $bubbles = [];
  foreach ($p['groups'] as $g) {
    $contents = [
      ['type' => 'text', 'text' => $p['title'], 'weight' => 'bold', 'size' => 'lg'],
      ['type' => 'text', 'text' => $g['name'], 'size' => 'sm', 'wrap' => true, 'color' => '#666666'],
      ['type' => 'separator', 'margin' => 'md'],
    ];

    foreach ($g['items'] as $it) {
      $label = $it['code'] . ' ' . $it['label'];
      if (mb_strlen($label) > 20) $label = $it['code'] . ' เลือกแพ็ก';
      $contents[] = [
        'type' => 'button',
        'style' => 'primary',
        'height' => 'sm',
        'action' => ['type' => 'message', 'label' => $label, 'text' => $it['code']],
      ];
    }

    $bubbles[] = [
      'type' => 'bubble',
      'hero' => [
        'type' => 'image',
        'url' => $p['image'],
        'size' => 'full',
        'aspectRatio' => '16:9',
        'aspectMode' => 'cover',
      ],
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'md',
        'contents' => $contents,
      ],
      'footer' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'sm',
        'contents' => [
          ['type' => 'text', 'text' => 'หรือพิมพ์รหัสเองได้เลย', 'size' => 'xs', 'color' => '#999999', 'wrap' => true],
        ],
      ],
    ];
  }

  return [
    'type' => 'carousel',
    'contents' => $bubbles,
  ];
}

function flex_order_summary(array $found): array {
  $title = $found['productTitle'];
  $group = $found['groupName'];
  $label = $found['item']['label'];
  $price = (int)$found['item']['price'];

  $qr = promptpay_qr_url((float)$price);

  $text =
    "สรุปรายการสั่งซื้อ\n" .
    "{$title} / {$group} / {$label}\n" .
    "ยอดชำระ: {$price}฿\n\n " .
    BANK_TEXT . "\n\n" .
    "PromptPay QR (ยอด {$price}฿) ส่งให้ด้านล่างนะคะ\n" .
    "โอนแล้วเเจ้งสลิปมาได้เลยนะคะ ขอบคุณค่ะ";

  return [
    'text' => $text,
    'qrUrl' => $qr,
    'price' => $price,
  ];
}



function payment_method_from_text(string $text): ?string {
  $t = mb_strtolower(trim($text), 'UTF-8');
  $t = preg_replace('/\s+/u', '', $t) ?? '';
  if ($t === '') return null;

  // ปุ่มจะส่งข้อความตามนี้
  if ($t === mb_strtolower('ชำระผ่านพร้อมเพย์', 'UTF-8') || $t === 'ชำระผ่านpromptpay' || $t === mb_strtolower('ชำระผ่านธนาคาร', 'UTF-8')) {
    return 'bank';
  }
  if ($t === mb_strtolower('ชำระผ่านtruewallet', 'UTF-8') || $t === mb_strtolower('ชำระผ่านtruemoney', 'UTF-8') || $t === mb_strtolower('ชำระผ่านวอเลต', 'UTF-8') || $t === mb_strtolower('ชำระผ่านทรูมันนี่วอเลต', 'UTF-8')) {
    return 'wallet';
  }

  // fallback: จับคำ
  if (str_contains($t, mb_strtolower('ชำระผ่าน', 'UTF-8'))) {
    if (str_contains($t, 'พร้อมเพย์') || str_contains($t, 'promptpay') || str_contains($t, 'ธนาคาร')) return 'bank';
    if (str_contains($t, 'truewallet') || str_contains($t, 'truemoney') || str_contains($t, 'wallet') || str_contains($t, 'ทรู') || str_contains($t, 'วอเลต')) return 'wallet';
  }
  return null;
}

function flex_payment_options(): array {
  $bankBubble = [
    'type' => 'bubble',
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'md',
      'contents' => [
        ['type' => 'text', 'text' => 'PromptPay', 'weight' => 'bold', 'size' => 'xxl', 'align' => 'center', 'color' => '#1D4E89'],
        ['type' => 'text', 'text' => 'ชำระผ่าน พร้อมเพย์ / ธนาคาร', 'size' => 'sm', 'align' => 'center', 'color' => '#64748B', 'wrap' => true],
        ['type' => 'separator', 'margin' => 'lg'],
        [
          'type' => 'button',
          'style' => 'primary',
          'height' => 'sm',
          'color' => '#1D4E89',
          'action' => ['type' => 'message', 'label' => 'ชำระผ่าน พร้อมเพย์', 'text' => 'ชำระผ่าน พร้อมเพย์'],
        ],
      ],
    ],
  ];

  $walletBubble = [
    'type' => 'bubble',
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'md',
      'contents' => [
        ['type' => 'text', 'text' => 'TrueMoney', 'weight' => 'bold', 'size' => 'xxl', 'align' => 'center', 'color' => '#F97316'],
        ['type' => 'text', 'text' => 'Wallet', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'color' => '#F97316'],
        ['type' => 'text', 'text' => 'ชำระผ่าน ทรูมันนี่วอเลต', 'size' => 'sm', 'align' => 'center', 'color' => '#64748B', 'wrap' => true],
        ['type' => 'separator', 'margin' => 'lg'],
        [
          'type' => 'button',
          'style' => 'primary',
          'height' => 'sm',
          'color' => '#F97316',
          'action' => ['type' => 'message', 'label' => 'ชำระผ่าน TrueWallet', 'text' => 'ชำระผ่าน TrueWallet'],
        ],
      ],
    ],
  ];

  return [
    'type' => 'carousel',
    'contents' => [$bankBubble, $walletBubble],
  ];
}

function flex_invoice_promptpay(string $productLine, int $price): array {
  return [
    'type' => 'bubble',
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'sm',
      'contents' => [
        ['type' => 'text', 'text' => '📋 ใบรายการสินค้า', 'weight' => 'bold', 'size' => 'xl', 'color' => '#1D4E89'],
        ['type' => 'separator', 'margin' => 'md'],

        ['type' => 'text', 'text' => "🛒 ซื้อสินค้า : {$productLine}", 'wrap' => true, 'size' => 'md', 'color' => '#334155'],

        [
          'type' => 'box',
          'layout' => 'baseline',
          'margin' => 'md',
          'contents' => [
            ['type' => 'text', 'text' => 'ราคารวม', 'flex' => 0, 'color' => '#475569'],
            ['type' => 'text', 'text' => "{$price} บาท", 'flex' => 1, 'align' => 'end', 'weight' => 'bold', 'color' => '#0f172a'],
          ],
        ],

        ['type' => 'separator', 'margin' => 'md'],

        ['type' => 'text', 'text' => 'สแกน qrcode เพื่อชำระเงิน', 'align' => 'center', 'weight' => 'bold', 'color' => '#1D4E89', 'wrap' => true, 'margin' => 'md'],

        ['type' => 'image', 'url' => BANK_QR_IMAGE_URL, 'size' => 'xl', 'aspectMode' => 'fit', 'margin' => 'md'],

        ['type' => 'text', 'text' => STORE_ACCOUNT_NAME, 'align' => 'center', 'weight' => 'bold', 'color' => '#1D4E89', 'margin' => 'md'],
        ['type' => 'text', 'text' => 'เลขบัญชี : ' . STORE_BANK_ACCOUNT_NO . ' ' . STORE_BANK_NAME, 'align' => 'center', 'weight' => 'bold', 'color' => '#1D4E89', 'size' => 'lg', 'wrap' => true],

        ['type' => 'text', 'text' => '!! เเจ้งสลิปทุกครั้งหลังโอน !!', 'align' => 'center', 'color' => '#DC2626', 'weight' => 'bold', 'wrap' => true, 'margin' => 'md'],
      ],
    ],
    'footer' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'sm',
      'contents' => [
        [
          'type' => 'button',
          'style' => 'primary',
          'color' => '#1D4E89',
          'action' => ['type' => 'clipboard', 'label' => '📋 คัดลอกเลขบัญชี', 'clipboardText' => STORE_BANK_ACCOUNT_NO],
        ],
      ],
    ],
  ];
}

function flex_invoice_truewallet(string $productLine, int $price): array {
  return [
    'type' => 'bubble',
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'sm',
      'contents' => [
        ['type' => 'text', 'text' => '📋 ใบรายการสินค้า', 'weight' => 'bold', 'size' => 'xl', 'color' => '#F97316'],
        ['type' => 'separator', 'margin' => 'md'],

        ['type' => 'text', 'text' => "🛒 ซื้อสินค้า : {$productLine}", 'wrap' => true, 'size' => 'md', 'color' => '#334155'],

        [
          'type' => 'box',
          'layout' => 'baseline',
          'margin' => 'md',
          'contents' => [
            ['type' => 'text', 'text' => 'ราคารวม', 'flex' => 0, 'color' => '#475569'],
            ['type' => 'text', 'text' => "{$price} บาท", 'flex' => 1, 'align' => 'end', 'weight' => 'bold', 'color' => '#0f172a'],
          ],
        ],

        ['type' => 'separator', 'margin' => 'md'],

        ['type' => 'text', 'text' => 'สแกน qrcode เพื่อชำระเงิน', 'align' => 'center', 'weight' => 'bold', 'color' => '#F97316', 'wrap' => true, 'margin' => 'md'],

        ['type' => 'image', 'url' => WALLET_QR_IMAGE_URL, 'size' => 'xl', 'aspectMode' => 'fit', 'margin' => 'md'],

        ['type' => 'text', 'text' => STORE_ACCOUNT_NAME, 'align' => 'center', 'weight' => 'bold', 'color' => '#DC2626', 'margin' => 'md'],
        ['type' => 'text', 'text' => 'เลขบัญชีวอเลต : ' . STORE_WALLET_NO, 'align' => 'center', 'weight' => 'bold', 'color' => '#DC2626', 'size' => 'lg', 'wrap' => true],

        ['type' => 'text', 'text' => '!! เเจ้งสลิปทุกครั้งหลังโอน !!', 'align' => 'center', 'color' => '#DC2626', 'weight' => 'bold', 'wrap' => true, 'margin' => 'md'],
      ],
    ],
    'footer' => [
  'type' => 'box',
  'layout' => 'vertical',
  'spacing' => 'sm',
  'contents' => [
    [
      'type' => 'button',
      'style' => 'primary',
      'color' => '#F59E0B',
      'action' => ['type' => 'clipboard', 'label' => '📋 คัดลอกวอเลต', 'clipboardText' => STORE_WALLET_NO],
    ],
  ],
],
  ];
}


/* =========================
   7) WEBHOOK ENTRY
   ========================= */

// ทดสอบด้วยเบราว์เซอร์ (GET) ให้ขึ้น OK เฉยๆ
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  header('Content-Type: text/plain; charset=utf-8');
  echo 'OK';
  exit;
}

$body = file_get_contents('php://input') ?: '';
$signature = $_SERVER['HTTP_X_LINE_SIGNATURE'] ?? '';

if (VERIFY_SIGNATURE) {
  if ($signature === '') {
    http_response_code(400);
    echo 'Missing signature';
    exit;
  }
  $hash = base64_encode(hash_hmac('sha256', $body, CHANNEL_SECRET, true));
  if (!hash_equals($hash, $signature)) {
    http_response_code(400);
    echo 'Bad signature';
    exit;
  }
}

$data = json_decode($body, true);
$events = $data['events'] ?? [];
if (!is_array($events) || count($events) === 0) {
  echo 'OK';
  exit;
}

// ===== ส่ง 200 ให้ LINE เร็วที่สุด แล้วค่อยประมวลผลต่อ =====
// ช่วยลดปัญหา LINE รอ/รีไทร และลดอาการลูกค้าต้องกดย้ำเมื่อระบบหน่วง
header('Content-Type: text/plain; charset=utf-8');
echo 'OK';
if (function_exists('fastcgi_finish_request')) {
  @fastcgi_finish_request(); // ปล่อย response ให้ LINE ก่อน (ถ้าเป็น PHP-FPM)
}
@ignore_user_abort(true);

foreach ($events as $event) {
  $type = $event['type'] ?? '';
  $sourceType = $event['source']['type'] ?? '';
  $userId = $event['source']['userId'] ?? '';
  $chatKey = chat_key($event);

  // 1) ตอนเพิ่มเพื่อน (follow) -> ส่งข้อความครั้งเดียว
  if (ENABLE_WELCOME && $type === 'follow' && $chatKey !== '') {
    if (!welcome_has_sent($chatKey)) {
      welcome_mark_sent($chatKey);
      line_reply($event['replyToken'], [
        welcome_flex_message(),
      ]);
    }
    continue;
  }

  // 2) ลูกค้าส่งรูป -> ตอบเฉพาะรูปที่มี QR เท่านั้น
  if ($type === 'message') {
    $msgType = $event['message']['type'] ?? '';
    if ($msgType === 'image') {
      $replyToken = $event['replyToken'] ?? '';
      $messageId  = $event['message']['id'] ?? '';

      $bytes = ($messageId !== '') ? line_get_message_content($messageId) : null;

      // รูปทั่วไปไม่ตอบ / ตอบเฉพาะรูปที่มี QR
      if ($bytes !== null && $replyToken !== '' && image_has_qr($bytes)) {
        line_reply($replyToken, [
          [
            'type' => 'flex',
            'altText' => 'ใบยืนยันคำสั่งซื้อ',
            'contents' => [
              'type' => 'bubble',
              'size' => 'mega',
              'body' => [
                'type' => 'box',
                'layout' => 'vertical',
                'spacing' => 'md',
                'contents' => [
                  [
                    'type' => 'text',
                    'text' => '✅ รับหลักฐานการชำระเงินแล้ว',
                    'weight' => 'bold',
                    'size' => 'lg',
                    'align' => 'center',
                  ],
                  [
                    'type' => 'text',
                    'text' => 'OFFICIAL NOTICE',
                    'size' => 'xs',
                    'align' => 'center',
                    'color' => '#888888',
                  ],
                  [
                    'type' => 'text',
                    'text' => "คุณ {$displayName}",
                    'size' => 'sm',
                    'align' => 'center',
                    'color' => '#444444',
                    'wrap' => true,
                  ],
                  [
                    'type' => 'text',
                    'size' => 'xs',
                    'align' => 'center',
                    'color' => '#888888',
                  ],
                  [
                    'type' => 'separator',
                    'margin' => 'md',
                  ],
                  [
                    'type' => 'box',
                    'layout' => 'vertical',
                    'margin' => 'md',
                    'spacing' => 'sm',
                    'contents' => [
                      [
                        'type' => 'text',
                        'text' => 'สถานะ: รับออเดอร์เรียบร้อย',
                        'weight' => 'bold',
                        'size' => 'sm',
                        'wrap' => true,
                      ],
                      [
                        'type' => 'text',
                        'text' => 'ระบบรับคำสั่งซื้อเเล้วและส่งรายการไปยังแอดมินเรียบร้อยค่ะ',
                        'size' => 'sm',
                        'wrap' => true,
                      ],
                      [
                        'type' => 'text',
                        'text' => 'เวลาทำการ: 10.00 – 00.00 น.',
                        'size' => 'sm',
                        'wrap' => true,
                      ],
                      [
                        'type' => 'text',
                        'text' => 'นอกเวลาทำการ อาจมีแอดมินเข้ามาเช็คเป็นช่วง ๆ นะคะ',
                        'size' => 'xs',
                        'wrap' => true,
                        'color' => '#888888',
                      ],
                    ],
                  ],
                ],
              ],
            ],
          ],
        ]);
      }
      continue;
    }
  }


// 3) ข้อความทั่วไป
  if ($type !== 'message') continue;
  if (($event['message']['type'] ?? '') !== 'text') continue;

  $replyToken = $event['replyToken'] ?? '';
  $textIn = trim((string)($event['message']['text'] ?? ''));
  if ($replyToken === '' || $textIn === '') continue;

  $textUpper = strtoupper($textIn);
  // ===== เลือกช่องทางชำระเงิน (หลังจากเลือกรหัสสินค้า) =====
  $method = payment_method_from_text($textIn);
  if ($method !== null) {
    if ($userId === '') {
      line_reply($replyToken, [['type' => 'text', 'text' => 'กรุณาเลือกรหัสสินค้าก่อนนะคะ']]);
      continue;
    }

    $order = pending_order_get($userId);
    if (!$order) {
      line_reply($replyToken, [['type' => 'text', 'text' => 'ยังไม่พบรายการสั่งซื้อค่ะ กรุณาพิมพ์รหัสสินค้า (เช่น NF1) ก่อนนะคะ']]);
      continue;
    }

    $productLine = trim((string)($order['productTitle'] ?? '') . ' ' . (string)($order['label'] ?? ''));
    $group = (string)($order['groupName'] ?? '');
    if ($group !== '') $productLine .= " ({$group})";
    $price = (int)($order['price'] ?? 0);

    $contents = ($method === 'wallet')
      ? flex_invoice_truewallet($productLine, $price)
      : flex_invoice_promptpay($productLine, $price);

    line_reply($replyToken, [
      ['type' => 'flex', 'altText' => 'ใบเสนอราคา', 'contents' => $contents],
    ]);

    pending_order_clear($userId);
    continue;
  }

  // A) เมนูหลัก
  if ($textIn === 'เมนู' || $textUpper === 'MENU') {
    if (ENABLE_WELCOME && $chatKey !== '' && !welcome_has_sent($chatKey)) { welcome_mark_sent($chatKey); }
    line_reply($replyToken, [
      ['type' => 'flex', 'altText' => 'เมนูสินค้า', 'contents' => flex_main_menu()],
    ]);
    continue;
  }

  // B) เลือกหมวด (NETFLIX / IQIYI / DISNEY / WETV / HBOMAX)
  $cats = catalog();
  if (isset($cats[$textUpper])) {
    $flex = flex_product($textUpper);
    if (ENABLE_WELCOME && $chatKey !== '' && !welcome_has_sent($chatKey)) { welcome_mark_sent($chatKey); }
    if ($flex) {
      line_reply($replyToken, [
        ['type' => 'flex', 'altText' => 'รายการแพ็กเกจ', 'contents' => $flex],
      ]);
    }
    continue;
  }

  // C) สินค้าอื่น
  if ($textIn === 'สินค้าอื่น' || $textIn === 'อื่นๆ' || $textUpper === 'OTHER') {
    line_reply($replyToken, [
      flex_other_products_menu(),
    ]);
    continue;
  }


  // C.1) สินค้าเพิ่มเติม: เลือกสินค้า (VIU / PRIME / YOUKU / YOUTUBE)
  if ($textUpper === 'VIU') {
    line_reply($replyToken, [ flex_viu_options() ]);
    continue;
  }
  if ($textUpper === 'PRIME' || $textUpper === 'PRIMEVIDEO' || $textUpper === 'PRIME VIDEO') {
    line_reply($replyToken, [ flex_prime_options() ]);
    continue;
  }
  if ($textUpper === 'YOUKU') {
    line_reply($replyToken, [ flex_youku_options() ]);
    continue;
  }
  if ($textUpper === 'YOUTUBE' || $textUpper === 'YOUTUBE PREMIUM' || $textUpper === 'YTPREMIUM') {
    line_reply($replyToken, [ flex_youtube_options() ]);
    continue;
  }

  // D) พิมพ์รหัส (NF1, DS4, ...)
  $found = find_by_code($textUpper);
  if ($found) {
    $title = (string)$found['productTitle'];
    $group = (string)$found['groupName'];
    $label = (string)$found['item']['label'];
    $price = (int)$found['item']['price'];

    if ($userId !== '') {
      // เก็บยอดล่าสุด (ของเดิม) + เก็บรายละเอียดไว้รอเลือกช่องทางชำระเงิน
      last_order_set($userId, (float)$price);
      pending_order_set($userId, [
        'code' => (string)$found['item']['code'],
        'productTitle' => $title,
        'groupName' => $group,
        'label' => $label,
        'price' => $price,
        'ts' => time(),
      ]);

      // ส่งการ์ดให้เลือกช่องทางชำระเงิน (PromptPay / TrueWallet)
      line_reply($replyToken, [
        ['type' => 'flex', 'altText' => 'เลือกช่องทางชำระเงิน', 'contents' => flex_payment_options()],
      ]);
    } else {
      // fallback (กรณีไม่มี userId) ใช้แบบเดิม
      $sum = flex_order_summary($found);
      line_reply($replyToken, [
        ['type' => 'text', 'text' => $sum['text']],
        ['type' => 'image', 'originalContentUrl' => $sum['qrUrl'], 'previewImageUrl' => $sum['qrUrl']],
      ]);
    }
    continue;
  }

  // E) ถ้าพิมพ์ว่ามีสลิป/โอนแล้ว (เป็นข้อความ)
  if (mb_stripos($textIn, 'สลิป') !== false || mb_stripos($textIn, 'โอน') !== false) {
    line_reply($replyToken, [
      ['type' => 'text', 'text' => 'ส่งสลิปยืนยันด้วยนะคะหากส่งเเล้ว
รอดำเนินการนะคะหากล่าช้าต้องขออภัยด้วยค่ะ'],
    ]);
    continue;
  }

  // ถ้าไม่เข้าใจ และยังไม่เคยทักทายภายใน 24 ชม. ของ "แชทนั้นๆ" -> ส่งทักทาย 1 ครั้ง
  if (ENABLE_WELCOME && $chatKey !== '' && !welcome_has_sent($chatKey)) {
    welcome_mark_sent($chatKey);
    line_reply($replyToken, [ welcome_flex_message() ]);
    continue;
  }

  // ไม่เข้าใจ -> ไม่ส่งซ้ำๆ (กันสแปม)
  // ถ้าต้องการให้ตอบกลับ ให้ปลดคอมเมนต์ด้านล่าง
  // line_reply($replyToken, [['type' => 'text', 'text' => 'พิมพ์ "เมนู" เพื่อดูรายการสินค้า หรือพิมพ์รหัส (เช่น NF1) ได้เลยค่ะ']]);
}

echo 'OK';



// 3) ข้อความทั่วไป
  if ($type !== 'message') continue;
  if (($event['message']['type'] ?? '') !== 'text') continue;

  $replyToken = $event['replyToken'] ?? '';
  $textIn = trim((string)($event['message']['text'] ?? ''));
  if ($replyToken === '' || $textIn === '') continue;

  $textUpper = strtoupper($textIn);
  // ===== เลือกช่องทางชำระเงิน (หลังจากเลือกรหัสสินค้า) =====
  $method = payment_method_from_text($textIn);
  if ($method !== null) {
    if ($userId === '') {
      line_reply($replyToken, [['type' => 'text', 'text' => 'กรุณาเลือกรหัสสินค้าก่อนนะคะ']]);
      continue;
    }

    $order = pending_order_get($userId);
    if (!$order) {
      line_reply($replyToken, [['type' => 'text', 'text' => 'ยังไม่พบรายการสั่งซื้อค่ะ กรุณาพิมพ์รหัสสินค้า (เช่น NF1) ก่อนนะคะ']]);
      continue;
    }

    $productLine = trim((string)($order['productTitle'] ?? '') . ' ' . (string)($order['label'] ?? ''));
    $group = (string)($order['groupName'] ?? '');
    if ($group !== '') $productLine .= " ({$group})";
    $price = (int)($order['price'] ?? 0);

    $contents = ($method === 'wallet')
      ? flex_invoice_truewallet($productLine, $price)
      : flex_invoice_promptpay($productLine, $price);

    line_reply($replyToken, [
      ['type' => 'flex', 'altText' => 'ใบเสนอราคา', 'contents' => $contents],
    ]);

    pending_order_clear($userId);
    continue;
  }

  // A) เมนูหลัก
  if ($textIn === 'เมนู' || $textUpper === 'MENU') {
    if (ENABLE_WELCOME && $chatKey !== '' && !welcome_has_sent($chatKey)) { welcome_mark_sent($chatKey); }
    line_reply($replyToken, [
      ['type' => 'flex', 'altText' => 'เมนูสินค้า', 'contents' => flex_main_menu()],
    ]);
    continue;
  }

  // B) เลือกหมวด (NETFLIX / IQIYI / DISNEY / WETV / HBOMAX)
  $cats = catalog();
  if (isset($cats[$textUpper])) {
    $flex = flex_product($textUpper);
    if (ENABLE_WELCOME && $chatKey !== '' && !welcome_has_sent($chatKey)) { welcome_mark_sent($chatKey); }
    if ($flex) {
      line_reply($replyToken, [
        ['type' => 'flex', 'altText' => 'รายการแพ็กเกจ', 'contents' => $flex],
      ]);
    }
    continue;
  }

  // C) สินค้าอื่น
  if ($textIn === 'สินค้าอื่น' || $textIn === 'อื่นๆ' || $textUpper === 'OTHER') {
    line_reply($replyToken, [
      flex_other_products_menu(),
    ]);
    continue;
  }


  // C.1) สินค้าเพิ่มเติม: เลือกสินค้า (VIU / PRIME / YOUKU / YOUTUBE)
  if ($textUpper === 'VIU') {
    line_reply($replyToken, [ flex_viu_options() ]);
    continue;
  }
  if ($textUpper === 'PRIME' || $textUpper === 'PRIMEVIDEO' || $textUpper === 'PRIME VIDEO') {
    line_reply($replyToken, [ flex_prime_options() ]);
    continue;
  }
  if ($textUpper === 'YOUKU') {
    line_reply($replyToken, [ flex_youku_options() ]);
    continue;
  }
  if ($textUpper === 'YOUTUBE' || $textUpper === 'YOUTUBE PREMIUM' || $textUpper === 'YTPREMIUM') {
    line_reply($replyToken, [ flex_youtube_options() ]);
    continue;
  }

  // D) พิมพ์รหัส (NF1, DS4, ...)
  $found = find_by_code($textUpper);
  if ($found) {
    $title = (string)$found['productTitle'];
    $group = (string)$found['groupName'];
    $label = (string)$found['item']['label'];
    $price = (int)$found['item']['price'];

    if ($userId !== '') {
      // เก็บยอดล่าสุด (ของเดิม) + เก็บรายละเอียดไว้รอเลือกช่องทางชำระเงิน
      last_order_set($userId, (float)$price);
      pending_order_set($userId, [
        'code' => (string)$found['item']['code'],
        'productTitle' => $title,
        'groupName' => $group,
        'label' => $label,
        'price' => $price,
        'ts' => time(),
      ]);

      // ส่งการ์ดให้เลือกช่องทางชำระเงิน (PromptPay / TrueWallet)
      line_reply($replyToken, [
        ['type' => 'flex', 'altText' => 'เลือกช่องทางชำระเงิน', 'contents' => flex_payment_options()],
      ]);
    } else {
      // fallback (กรณีไม่มี userId) ใช้แบบเดิม
      $sum = flex_order_summary($found);
      line_reply($replyToken, [
        ['type' => 'text', 'text' => $sum['text']],
        ['type' => 'image', 'originalContentUrl' => $sum['qrUrl'], 'previewImageUrl' => $sum['qrUrl']],
      ]);
    }
    continue;
  }

  // E) ถ้าพิมพ์ว่ามีสลิป/โอนแล้ว (เป็นข้อความ)
  if (mb_stripos($textIn, 'สลิป') !== false || mb_stripos($textIn, 'โอน') !== false) {
    line_reply($replyToken, [
      ['type' => 'text', 'text' => 'ส่งสลิปยืนยันด้วยนะคะหากส่งเเล้ว
รอดำเนินการนะคะหากล่าช้าต้องขออภัยด้วยค่ะ'],
    ]);
    continue;
  }

  // ถ้าไม่เข้าใจ และยังไม่เคยทักทายภายใน 24 ชม. ของ "แชทนั้นๆ" -> ส่งทักทาย 1 ครั้ง
  if (ENABLE_WELCOME && $chatKey !== '' && !welcome_has_sent($chatKey)) {
    welcome_mark_sent($chatKey);
    line_reply($replyToken, [ welcome_flex_message() ]);
    continue;
  }

  // ไม่เข้าใจ -> ไม่ส่งซ้ำๆ (กันสแปม)
  // ถ้าต้องการให้ตอบกลับ ให้ปลดคอมเมนต์ด้านล่าง
  // line_reply($replyToken, [['type' => 'text', 'text' => 'พิมพ์ "เมนู" เพื่อดูรายการสินค้า หรือพิมพ์รหัส (เช่น NF1) ได้เลยค่ะ']]);
}

echo 'OK';
