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

  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_HTTPGET => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
      'Authorization: Bearer ' . CHANNEL_ACCESS_TOKEN,
    ],
    CURLOPT_TIMEOUT => 8,
  ]);

  $resp = curl_exec($ch);
  $errno = curl_errno($ch);
  $err = curl_error($ch);
  $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  if (!is_string($resp) || $errno !== 0 || $http >= 300) {
    log_debug("LINE get profile failed http={$http} errno={$errno} err={$err} resp={$resp}");
    return null;
  }

  $j = json_decode($resp, true);
  if (!is_array($j)) return null;

  return [
    'displayName' => (string)($j['displayName'] ?? ''),
    'pictureUrl'  => (string)($j['pictureUrl'] ?? ''),
    'statusMessage' => (string)($j['statusMessage'] ?? ''),
  ];
}

/* =========================
   2.3) SUPPORT FLOW STATE (แจ้งปัญหาแบบถามทีละข้อ)
   ========================= */
function support_store_path(): string {
  $dir = __DIR__ . '/data';
  if (!is_dir($dir)) @mkdir($dir, 0777, true);
  return $dir . '/support_state.json';
}
function support_get(string $userId): ?array {
  if ($userId === '') return null;
  $path = support_store_path();
  if (!is_file($path)) return null;
  $raw = @file_get_contents($path);
  if (!$raw) return null;
  $data = json_decode((string)$raw, true);
  if (!is_array($data)) return null;
  $st = $data[$userId] ?? null;
  return is_array($st) ? $st : null;
}
function support_set(string $userId, array $state): void {
  if ($userId === '') return;
  $path = support_store_path();
  $data = [];
  if (is_file($path)) {
    $raw = @file_get_contents($path);
    $j = json_decode((string)$raw, true);
    if (is_array($j)) $data = $j;
  }
  $state['ts'] = time();
  $data[$userId] = $state;
  @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}
function support_clear(string $userId): void {
  if ($userId === '') return;
  $path = support_store_path();
  if (!is_file($path)) return;
  $raw = @file_get_contents($path);
  $data = json_decode((string)$raw, true);
  if (!is_array($data)) return;
  unset($data[$userId]);
  @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

/* =========================
   2.4) FLEX: โปรไฟล์/หน้าแรก (ธีมฮาโลวีน)
   ========================= */
function flex_profile_home(string $displayName, string $pictureUrl): array {
  $name = trim($displayName) !== '' ? $displayName : 'ลูกค้า';
  $pic  = trim($pictureUrl) !== '' ? $pictureUrl : 'https://dummyimage.com/200x200/ddd/000.png&text=USER';

  return [
    'type' => 'bubble',
    'size' => 'mega',
    'styles' => [
      'body' => ['backgroundColor' => '#1A1625'], // Dark purple/black
      'footer' => ['backgroundColor' => '#120F1A'],
    ],
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'md',
      'contents' => [
        [
          'type' => 'box',
          'layout' => 'vertical',
          'contents' => [
            [
              'type' => 'image',
              'url' => $pic,
              'size' => 'xxl',
              'aspectMode' => 'cover',
              'aspectRatio' => '1:1',
            ],
          ],
          'cornerRadius' => '100px',
          'width' => '120px',
          'height' => '120px',
          'align' => 'center',
          'borderWidth' => '3px',
          'borderColor' => '#FF7A00', // Halloween Orange
        ],
        [
          'type' => 'text',
          'text' => $name,
          'weight' => 'bold',
          'size' => 'xl',
          'align' => 'center',
          'wrap' => true,
          'color' => '#FF7A00', // Halloween Orange
        ],
        [
          'type' => 'text',
          'text' => 'ยินดีต้อนรับ 🦇 เลือกเมนูด้านล่างได้เลย',
          'size' => 'sm',
          'align' => 'center',
          'wrap' => true,
          'color' => '#E5E7EB', // Light Grey
        ],
        [
          'type' => 'separator',
          'margin' => 'md',
          'color' => '#4C1D95', // Deep Purple
        ],
        [
          'type' => 'box',
          'layout' => 'vertical',
          'spacing' => 'sm',
          'margin' => 'md',
          'contents' => [
            [
              'type' => 'button',
              'style' => 'primary',
              'color' => '#EA580C', // Pumpkin Orange
              'action' => ['type' => 'message', 'label' => 'สั่งซื้อสินค้า', 'text' => 'เมนู'],
            ],
            [
              'type' => 'button',
              'style' => 'secondary',
              'color' => '#3F3F46', // Dark Grey for contrast
              'action' => ['type' => 'message', 'label' => 'วิธีการสมัคร / วิธีสั่งซื้อ', 'text' => 'วิธีการสมัคร'],
            ],
            [
              'type' => 'button',
              'style' => 'secondary',
              'color' => '#3F3F46',
              'action' => ['type' => 'message', 'label' => 'แจ้งปัญหาการใช้งาน', 'text' => 'แจ้งปัญหา'],
            ],
          ],
        ],
      ],
    ],
    'footer' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'sm',
      'contents' => [
        [
          'type' => 'text',
          'text' => 'เวลาทำการ 10:00–00:00 น. (งดเร่ง ทีมงานตอบตามคิว)',
          'size' => 'xs',
          'wrap' => true,
          'align' => 'center',
          'color' => '#9CA3AF',
        ],
      ],
    ],
  ];
}

function flex_howto(): array {
  return [
    'type' => 'bubble',
    'size' => 'mega',
    'styles' => [
      'body' => ['backgroundColor' => '#1A1625'],
    ],
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'md',
      'contents' => [
        ['type' => 'text', 'text' => 'วิธีการสมัคร / วิธีสั่งซื้อ', 'weight' => 'bold', 'size' => 'xl', 'wrap' => true, 'color' => '#FF7A00'],
        ['type' => 'separator', 'margin' => 'md', 'color' => '#4C1D95'],
        [
          'type' => 'box',
          'layout' => 'vertical',
          'spacing' => 'sm',
          'margin' => 'md',
          'contents' => [
            ['type' => 'text', 'text' => '1) กด “สั่งซื้อสินค้า” หรือพิมพ์คำว่า เมนู', 'wrap' => true, 'color' => '#D1D5DB'],
            ['type' => 'text', 'text' => '2) เลือกแอพ/แพ็กเกจที่ต้องการ ระบบจะสรุปยอดให้', 'wrap' => true, 'color' => '#D1D5DB'],
            ['type' => 'text', 'text' => '3) เลือกช่องทางชำระเงิน (พร้อมเพย์/วอเลต) ระบบจะส่งเลข/QR ให้', 'wrap' => true, 'color' => '#D1D5DB'],
            ['type' => 'text', 'text' => '4) โอนเงินแล้ว “ส่งสลิป” ในแชทนี้ได้เลย', 'wrap' => true, 'color' => '#D1D5DB'],
            ['type' => 'text', 'text' => '5) ทีมงานตรวจสอบ แล้วส่งข้อมูลใช้งาน/รหัสให้ในแชทนี้', 'wrap' => true, 'color' => '#D1D5DB'],
          ],
        ],
      ],
    ],
  ];
}

function flex_support_info(): array {
  return [
    'type' => 'bubble',
    'size' => 'mega',
    'styles' => [
      'body' => ['backgroundColor' => '#1A1625'],
    ],
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'md',
      'contents' => [
        ['type' => 'text', 'text' => 'แจ้งปัญหาการใช้งาน', 'weight' => 'bold', 'size' => 'xl', 'wrap' => true, 'color' => '#FF7A00'],
        ['type' => 'separator', 'margin' => 'md', 'color' => '#4C1D95'],
        [
          'type' => 'box',
          'layout' => 'vertical',
          'spacing' => 'sm',
          'margin' => 'md',
          'contents' => [
            ['type' => 'text', 'text' => 'เตรียมข้อมูลก่อนแจ้ง', 'weight' => 'bold', 'wrap' => true, 'color' => '#F3F4F6'],
            ['type' => 'text', 'text' => '1) ชื่อแอพที่สมัคร', 'wrap' => true, 'color' => '#D1D5DB'],
            ['type' => 'text', 'text' => '2) ปัญหาการใช้งานคืออะไร', 'wrap' => true, 'color' => '#D1D5DB'],
            ['type' => 'text', 'text' => '3) แคป/ถ่ายภาพหน้าจอที่มีปัญหา', 'wrap' => true, 'color' => '#D1D5DB'],
            ['type' => 'text', 'text' => 'เวลาทำการ 10:00-00:00 น. งดเร่ง ทีมงานตอบตามคิว หากกดเเจ้งปัญหาเเล้วรบกวนตอบคำถามให้ครบทุกครั้ง', 'size' => 'xs', 'wrap' => true, 'color' => '#9CA3AF', 'margin' => 'md'],
          ],
        ],
        [
          'type' => 'button',
          'style' => 'primary',
          'color' => '#EA580C',
          'action' => ['type' => 'message', 'label' => 'แจ้งปัญหา', 'text' => 'แจ้งปัญหา'],
        ],
      ],
    ],
  ];
}

function flex_support_netflix(): array {
  $menuImage = public_asset_url('images/netflix_support_menu.png');

  return [
    'type' => 'bubble',
    'size' => 'giga',
    'styles' => [
      'body' => ['backgroundColor' => '#1C1917'], // Dark Stone
      'footer' => ['backgroundColor' => '#1C1917'],
    ],
    'hero' => [
      'type' => 'image',
      'url' => $menuImage,
      'size' => 'full',
      'aspectRatio' => '3:4',
      'aspectMode' => 'cover',
    ],
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'md',
      'paddingAll' => '18px',
      'contents' => [
        [
          'type' => 'text',
          'text' => 'หากปัญหาที่พบตรงกับรายการด้านบน กรุณาพิมพ์อาการหรือสาเหตุที่เจอมาได้เลย เพื่อให้ทีมงานช่วยตรวจสอบได้เร็วขึ้น',
          'wrap' => true,
          'size' => 'sm',
          'color' => '#F3F4F6',
        ],
        [
          'type' => 'text',
          'text' => 'ถ้าเป็นปัญหาอื่นจากรายการด้านบน กดปุ่มด้านล่างได้เลยค่ะ',
          'wrap' => true,
          'size' => 'sm',
          'color' => '#9CA3AF',
        ],
        [
          'type' => 'box',
          'layout' => 'vertical',
          'spacing' => 'sm',
          'margin' => 'md',
          'contents' => [
            [
              'type' => 'button',
              'style' => 'primary',
              'height' => 'sm',
              'color' => '#7E22CE', // Spooky Purple
              'action' => [
                'type' => 'message',
                'label' => 'ปัญหาอื่นๆ',
                'text' => 'ปัญหาอื่นๆ',
              ],
            ],
          ],
        ],
        [
          'type' => 'text',
          'text' => 'เมื่อแจ้งรายละเอียดแล้ว กรุณาแนบภาพหน้าจอที่มีปัญหาในแชทนี้ได้เลย',
          'wrap' => true,
          'size' => 'xs',
          'color' => '#9CA3AF',
        ],
      ],
    ],
  ];
}

function match_netflix_issue_label(string $text): ?string {
  $t = mb_strtolower(trim($text), 'UTF-8');
  if ($t === '') return null;

  $map = [
    'เข้าใช้งานไม่ได้' => ['เข้าใช้งานไม่ได้', 'ล็อกอินไม่ได้', 'เข้าสู่ระบบไม่ได้', 'เข้า netflix ไม่ได้', 'เข้าไม่ได้'],
    'รหัสผ่านไม่ถูกต้อง' => ['รหัสผ่านไม่ถูกต้อง', 'รหัสผิด', 'ใส่รหัสแล้วไม่เข้า', 'จำรหัสไม่ได้', 'พาสเวิร์ดไม่ถูก'],
    'ถูกเด้งออกจากระบบ' => ['ถูกเด้งออกจากระบบ', 'เด้งออกจากระบบ', 'เด้งออก', 'หลุดบ่อย', 'เด้งออกบ่อย'],
    'จอชน / ดูไม่ได้' => ['จอชน', 'ดูไม่ได้', 'มีผู้ใช้งานมากเกินไป', 'ใช้งานมากเกินไป', 'ดูไม่ได้เพราะจอชน'],
    'ใช้งานบนทีวีไม่ได้' => ['ใช้งานบนทีวีไม่ได้', 'ทีวีดูไม่ได้', 'เปิดบนทีวีไม่ได้', 'ทีวีค้าง', 'ใช้บนทีวีไม่ได้'],
    'ต้องการต่ออายุ' => ['ต้องการต่ออายุ', 'ต่ออายุ', 'ต่อแพ็กเกจ', 'ต่อแพคเกจ', 'ต่ออายุแพ็กเกจ'],
  ];

  foreach ($map as $label => $keywords) {
    foreach ($keywords as $kw) {
      if (mb_stripos($t, mb_strtolower($kw, 'UTF-8'), 0, 'UTF-8') !== false) {
        return $label;
      }
    }
  }
  return null;
}



/* =========================
   2.5) LINE GET CONTENT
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

/* =========================
   3) WELCOME ONCE (กันส่งซ้ำ)
   ========================= */
const WELCOME_COOLDOWN_SECONDS = 10800; // 3 ชั่วโมง
const ENABLE_WELCOME = true;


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

  if (WELCOME_COOLDOWN_SECONDS <= 0) return true;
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

  @file_put_contents(
    $path,
    json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    LOCK_EX
  );
}


/* =========================
   3.2) INACTIVITY GREETING
   ========================= */
const INACTIVITY_SECONDS = 10800;

function inbound_store_path(): string {
  $dir = __DIR__ . '/data';
  if (!is_dir($dir)) @mkdir($dir, 0777, true);
  return $dir . '/inbound_last.json';
}

function inbound_last_ts(string $chatKey): int {
  $path = inbound_store_path();
  if (!is_file($path)) return 0;
  $raw = @file_get_contents($path);
  if (!$raw) return 0;
  $data = json_decode($raw, true);
  if (!is_array($data)) return 0;
  return (int)($data[$chatKey] ?? 0);
}

function inbound_mark_now(string $chatKey): void {
  $path = inbound_store_path();
  $data = [];
  if (is_file($path)) {
    $raw = @file_get_contents($path);
    $j = json_decode((string)$raw, true);
    if (is_array($j)) $data = $j;
  }
  $data[$chatKey] = time();
  @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

function should_greet_by_inactivity(string $chatKey): bool {
  if ($chatKey === '') return false;
  $last = inbound_last_ts($chatKey);
  if ($last <= 0) return true;
  if (INACTIVITY_SECONDS <= 0) return false;
  return (time() - $last) >= INACTIVITY_SECONDS;
}


// Flex Message: ข้อความต้อนรับ + ปุ่มเมนู
function welcome_flex_message(): array {
  return [
    'type' => 'flex',
    'altText' => 'สวัสดีค่ะ 🦇 เลือกเมนูที่ต้องการได้เลยค่ะ',
    'contents' => [
      'type' => 'bubble',
      'size' => 'mega',
      'styles' => [
        'body' => ['backgroundColor' => '#18181B'], // Very dark
        'footer' => ['backgroundColor' => '#09090B'],
      ],
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'md',
        'paddingAll' => '18px',
        'contents' => [
          [
            'type' => 'text',
            'text' => 'สวัสดีค่ะ ยินดีต้อนรับสู่ร้านของเรา 🦇',
            'size' => 'sm',
            'align' => 'center',
            'wrap' => true,
            'color' => '#FF8C00', // Halloween Orange
          ],
          [
            'type' => 'text',
            'text' => 'เลือกเมนูที่ต้องการได้เลยค่ะ',
            'size' => 'xs',
            'align' => 'center',
            'wrap' => true,
            'color' => '#D1D5DB',
          ],
          [
            'type' => 'separator',
            'margin' => 'md',
            'color' => '#6B21A8', // Purple separator
          ],
          [
            'type' => 'button',
            'style' => 'primary',
            'height' => 'sm',
            'color' => '#EA580C', // Orange button
            'action' => [
              'type' => 'message',
              'label' => '🛍️ รายการสินค้า',
              'text' => 'เมนู',
            ],
          ],
          [
            'type' => 'button',
            'style' => 'primary',
            'height' => 'sm',
            'color' => '#7E22CE', // Purple button
            'action' => [
              'type' => 'message',
              'label' => '📦 วิธีการสมัคร',
              'text' => 'วิธีการสมัคร',
            ],
          ],
          [
            'type' => 'button',
            'style' => 'primary',
            'height' => 'sm',
            'color' => '#991B1B', // Dark Red button
            'action' => [
              'type' => 'message',
              'label' => '🛠️ แจ้งปัญหาการใช้งาน',
              'text' => 'แจ้งปัญหาการใช้งาน',
            ],
          ],
        ],
      ],
      'footer' => [
        'type' => 'box',
        'layout' => 'vertical',
        'paddingAll' => '14px',
        'contents' => [
          [
            'type' => 'text',
            'text' => 'Trick or Treat! 🎃',
            'align' => 'center',
            'size' => 'sm',
            'weight' => 'bold',
            'color' => '#FF8C00',
          ],
        ],
      ],
    ],
  ];
}


/* =========================
   3.5) LAST ORDER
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
  if (!isset($data[$userId])) return null;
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
   3.6) PENDING ORDER 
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
   3.6.1) AWAITING SLIP 
   ========================= */
function awaiting_slip_store_path(): string {
  $dir = __DIR__ . '/data';
  if (!is_dir($dir)) @mkdir($dir, 0777, true);
  return $dir . '/awaiting_slip.json';
}

function awaiting_slip_set(string $userId, string $paymentMethod = ''): void {
  if ($userId === '') return;
  $path = awaiting_slip_store_path();
  $data = [];
  if (is_file($path)) {
    $raw = @file_get_contents($path);
    $j = json_decode((string)$raw, true);
    if (is_array($j)) $data = $j;
  }
  $data[$userId] = [
    'stage' => 'awaiting_slip',
    'payment_method' => $paymentMethod,
    'ts' => time(),
  ];
  @file_put_contents(
    $path,
    json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    LOCK_EX
  );
}

function awaiting_slip_get(string $userId): ?array {
  if ($userId === '') return null;
  $path = awaiting_slip_store_path();
  if (!is_file($path)) return null;
  $raw = @file_get_contents($path);
  if (!$raw) return null;
  $data = json_decode((string)$raw, true);
  if (!is_array($data) || !isset($data[$userId]) || !is_array($data[$userId])) return null;

  $state = $data[$userId];
  $ts = (int)($state['ts'] ?? 0);

  if ($ts <= 0 || (time() - $ts) > 86400) {
    awaiting_slip_clear($userId);
    return null;
  }
  return $state;
}

function awaiting_slip_clear(string $userId): void {
  if ($userId === '') return;
  $path = awaiting_slip_store_path();
  if (!is_file($path)) return;
  $raw = @file_get_contents($path);
  if (!$raw) return;
  $data = json_decode((string)$raw, true);
  if (!is_array($data) || !isset($data[$userId])) return;

  unset($data[$userId]);
  @file_put_contents(
    $path,
    json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    LOCK_EX
  );
}


/* =========================
   3.7) MULTI-ITEM CART HELPERS
   ========================= */
function order_item_from_found(array $found): array {
  return [
    'code' => (string)($found['item']['code'] ?? ''),
    'productTitle' => (string)($found['productTitle'] ?? ''),
    'groupName' => (string)($found['groupName'] ?? ''),
    'label' => (string)($found['item']['label'] ?? ''),
    'price' => (int)($found['item']['price'] ?? 0),
  ];
}

function pending_order_items(array $order): array {
  if (isset($order['items']) && is_array($order['items'])) {
    return array_values(array_filter($order['items'], 'is_array'));
  }
  if (isset($order['productTitle']) || isset($order['label'])) {
    return [[
      'code' => (string)($order['code'] ?? ''),
      'productTitle' => (string)($order['productTitle'] ?? ''),
      'groupName' => (string)($order['groupName'] ?? ''),
      'label' => (string)($order['label'] ?? ''),
      'price' => (int)($order['price'] ?? 0),
    ]];
  }
  return [];
}

function cart_total(array $items): int {
  $total = 0;
  foreach ($items as $item) $total += max(0, (int)($item['price'] ?? 0));
  return $total;
}

function cart_product_lines(array $items): array {
  $lines = [];
  foreach ($items as $i => $item) {
    $name = trim((string)($item['productTitle'] ?? '') . ' ' . (string)($item['label'] ?? ''));
    $group = trim((string)($item['groupName'] ?? ''));
    if ($group !== '') $name .= " ({$group})";
    $price = (int)($item['price'] ?? 0);
    $lines[] = ($i + 1) . '. ' . $name . ' — ' . $price . ' บาท';
  }
  return $lines;
}

function pending_order_add_item(string $userId, array $item): array {
  $order = pending_order_get($userId) ?? ['items' => [], 'stage' => 'ask_more'];
  $items = pending_order_items($order);
  $items[] = $item;
  $order = [
    'items' => $items,
    'total' => cart_total($items),
    'stage' => count($items) === 1 ? 'ask_more' : 'payment',
    'ts' => time(),
  ];
  pending_order_set($userId, $order);
  last_order_set($userId, (float)$order['total']);
  return $order;
}

function find_other_product_selection(string $text): ?array {
  $t = trim(preg_replace('/\\s+/u', ' ', $text) ?? $text);
  $patterns = [
    '/^VIU\\s+หาร4\\s+(30วัน|60วัน|90วัน)\\s+(?<price>39|59|69)$/iu',
    '/^VIU\\s+ส่วนตัว\\s+30วัน\\s+(?<price>79)$/iu',
    '/^PRIME\\s+(7วัน|30วัน)\\s+(?<price>29|49|79|99)\\s+(หาร6|หาร4|ชน|ไม่ชน)$/iu',
    '/^YOUKU\\s+30วัน\\s+(?<price>49|59|69)\\s+(ชน|ชนน้อย|ไม่ชน)$/iu',
    '/^YOUTUBE\\s+(บุคคล|แฟมิลี่)\\s+(1เดือน|2เดือน|3เดือน|รายปี)\\s+(?<price>59|129|139|219|229|299|309|1390|1400)$/iu',
  ];
  foreach ($patterns as $pattern) {
    if (preg_match($pattern, $t, $m)) {
      $price = (int)($m['price'] ?? 0);
      if ($price <= 0) return null;

      $parts = preg_split('/\\s+/u', $t) ?: [];
      $title = strtoupper((string)($parts[0] ?? 'สินค้า'));
      return [
        'code' => '',
        'productTitle' => $title,
        'groupName' => '',
        'label' => trim(mb_substr($t, mb_strlen((string)($parts[0] ?? '')), null, 'UTF-8')),
        'price' => $price,
      ];
    }
  }
  return null;
}

/* =========================
   4) PromptPay QR (EMV TLV + CRC16)
   ========================= */
function pp_crc16(string $data): string {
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
  if (str_starts_with($p, '0')) $p = substr($p, 1);
  if (!str_starts_with($p, '66')) $p = '66' . $p;
  if (!str_starts_with($p, '0066')) $p = '00' . $p;
  return $p;
}

function promptpay_payload_phone_amount(string $phone, float $amount): string {
  $amt = number_format($amount, 2, '.', '');
  $pp = pp_phone_0066($phone);
  $merchantInfo = tlv('00', 'A000000677010111') . tlv('01', $pp);
  $payload =
    tlv('00', '01') .
    tlv('01', '12') .
    tlv('29', $merchantInfo) .
    tlv('52', '0000') .
    tlv('53', '764') .
    tlv('54', $amt) .
    tlv('58', 'TH') .
    tlv('59', 'TIRATIKORN') .
    tlv('60', 'BANGKOK');
  $payloadNoCrc = $payload . '6304';
  $crc = pp_crc16($payloadNoCrc);
  return $payloadNoCrc . $crc;
}

function promptpay_qr_url(float $amount): string {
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
          'name' => 'มือถือ iPad คอม🍁 แอค5จอพร้อมกัน4จอ',
          'items' => [
            ['code' => 'NF1', 'label' => '7วัน 49฿',  'price' => 49],
            ['code' => 'NF2', 'label' => '30วัน 129฿', 'price' => 129],
          ],
        ],
        [
          'name' => 'ทีวีและอุปกรณ์ต่างๆ แอค5จอพร้อมกัน4จอ',
          'items' => [
            ['code' => 'NF3', 'label' => '7วัน 69฿',  'price' => 69],
            ['code' => 'NF4', 'label' => '30วัน 199฿', 'price' => 199],
          ],
        ],
        [
          'name' => 'จอเสริมส่วนตัวไม่ชนไม่หารกับใคร',
          'items' => [
            ['code' => 'NF5', 'label' => '7วัน 99฿',  'price' => 99],
            ['code' => 'NF6', 'label' => '30วัน 210฿', 'price' => 210],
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
          'name' => 'แพ็กเกจ งดใช้บนทีวี',
          'items' => [
            ['code' => 'IQ1', 'label' => '30วัน 49฿ชน',   'price' => 49],
            ['code' => 'IQ2', 'label' => '30วัน 79฿ไม่ชน', 'price' => 79],
            ['code' => 'IQ3', 'label' => '30วัน 110฿ยกแอค', 'price' => 110],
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
            ['code' => 'WE3', 'label' => '30วัน 110฿ ยกแอค', 'price' => 110],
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
            ['code' => 'HB1', 'label' => '30วัน 99฿ จอชน', 'price' => 99],
            ['code' => 'HB2', 'label' => '30วัน 139฿ ไม่ชน', 'price' => 139],
          ],
        ],
        [
          'name' => '4K',
          'items' => [
            ['code' => 'HB3', 'label' => '30วัน 139฿ จอชน', 'price' => 139],
            ['code' => 'HB4', 'label' => '30วัน 149฿ ไม่ชน', 'price' => 149],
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
function flex_slip_received(): array
{
    return [
        'type' => 'bubble',
        'size' => 'mega',
        'styles' => [
            'body' => [
                'backgroundColor' => '#271414', // Blood red dark bg
            ],
            'footer' => [
                'backgroundColor' => '#1C0D0D', // Darker footer
            ],
        ],
        'body' => [
            'type' => 'box',
            'layout' => 'vertical',
            'spacing' => 'md',
            'paddingAll' => '22px',
            'contents' => [
                [
                    'type' => 'text',
                    'text' => '✅ ได้รับหลักฐานการชำระเงินแล้ว',
                    'weight' => 'bold',
                    'size' => 'xl',
                    'align' => 'center',
                    'wrap' => true,
                    'color' => '#EF4444', // Red Alert
                ],
                [
                    'type' => 'separator',
                    'margin' => 'md',
                    'color' => '#7F1D1D', // Deep Red line
                ],
                [
                    'type' => 'text',
                    'text' => 'ระบบได้รับรูปสลิปของคุณเรียบร้อยแล้ว',
                    'size' => 'md',
                    'align' => 'center',
                    'wrap' => true,
                    'color' => '#FCA5A5', // Soft Red Text
                ],
                [
                    'type' => 'text',
                    'text' => 'โปรดรอแอดมินตรวจสอบยอดชำระ และดำเนินการส่งข้อมูลสินค้าให้ตามลำดับคิวค่ะ',
                    'size' => 'sm',
                    'align' => 'center',
                    'wrap' => true,
                    'color' => '#D1D5DB', // Grey
                ],
                [
                    'type' => 'box',
                    'layout' => 'vertical',
                    'margin' => 'md',
                    'paddingAll' => '14px',
                    'cornerRadius' => '12px',
                    'backgroundColor' => '#450A0A', // Very dark red box
                    'contents' => [
                        [
                            'type' => 'text',
                            'text' => 'กรุณาอย่าส่งสลิปซ้ำ หากแอดมินยังไม่ตอบกลับ เวลาทำการ 10.00-00.00 น.',
                            'size' => 'xs',
                            'align' => 'center',
                            'wrap' => true,
                            'color' => '#F87171',
                        ],
                    ],
                ],
            ],
        ],
        'footer' => [
            'type' => 'box',
            'layout' => 'vertical',
            'paddingAll' => '16px',
            'contents' => [
                [
                    'type' => 'text',
                    'text' => 'ขอบคุณที่ใช้บริการค่ะ 🦇',
                    'size' => 'sm',
                    'weight' => 'bold',
                    'align' => 'center',
                    'color' => '#EF4444',
                ],
            ],
        ],
    ];
}

function flex_main_menu(): array {
  $cats = catalog();
  $buttons = [];
  foreach ($cats as $key => $p) {
    $buttons[] = [
      'type' => 'button',
      'style' => 'primary',
      'height' => 'sm',
      'color' => '#EA580C', // Orange
      'action' => ['type' => 'message', 'label' => $p['title'], 'text' => $key],
    ];
  }
  $buttons[] = [
    'type' => 'button',
    'style' => 'secondary',
    'height' => 'sm',
    'color' => '#3F3F46', // Dark Grey
    'action' => ['type' => 'message', 'label' => 'สินค้าอื่นๆ', 'text' => 'สินค้าอื่น'],
  ];

  return [
    'type' => 'bubble',
    'styles' => [
      'body' => ['backgroundColor' => '#18181B'],
    ],
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'md',
      'contents' => array_merge([
        ['type' => 'text', 'text' => 'เมนูสินค้า', 'weight' => 'bold', 'size' => 'xl', 'color' => '#FF8C00'],
        ['type' => 'text', 'text' => 'กดเลือกหมวด หรือพิมพ์รหัสสินค้า (เช่น NF1, DS4)', 'size' => 'sm', 'wrap' => true, 'color' => '#9CA3AF'],
      ], $buttons),
    ],
  ];
}



// ==========================
// FLEX: เมนูสินค้าเพิ่มเติม (สินค้าอื่นๆ)
// ==========================
function public_asset_url(string $file): string {
  $host = (string)($_SERVER['HTTP_HOST'] ?? '');
  $scriptDir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')));
  $scriptDir = $scriptDir === '/' ? '' : rtrim($scriptDir, '/');
  return 'https://' . $host . $scriptDir . '/' . ltrim($file, '/');
}

function flex_other_products_menu(): array {
  $items = [
    [
      'key' => 'VIU',
      'title' => 'VIU',
      'subtitle' => 'กดเพื่อดูแพ็กเกจ/ราคา',
      'image' => public_asset_url('images/viu.png'),
      'actionText' => 'VIU',
    ],
    [
      'key' => 'PRIME',
      'title' => 'Prime Video',
      'subtitle' => 'กดเพื่อดูแพ็กเกจ/ราคา',
      'image' => public_asset_url('images/prime-video.png'),
      'actionText' => 'PRIME',
    ],
    [
      'key' => 'YOUKU',
      'title' => 'YOUKU',
      'subtitle' => 'กดเพื่อดูแพ็กเกจ/ราคา',
      'image' => public_asset_url('images/youku.png'),
      'actionText' => 'YOUKU',
    ],
    [
      'key' => 'YOUTUBE',
      'title' => 'YOUTUBE',
      'subtitle' => 'กดเพื่อดูแพ็กเกจ/ราคา',
      'image' => public_asset_url('images/youtube.png'),
      'actionText' => 'YOUTUBE',
    ],
  ];

  $bubbles = [];
  foreach ($items as $it) {
    $bubbles[] = [
      'type' => 'bubble',
      'size' => 'mega',
      'styles' => [
        'body' => ['backgroundColor' => '#1F2937'] // Dark Gray
      ],
      'hero' => [
        'type' => 'image',
        'url' => $it['image'],
        'size' => 'full',
        'aspectRatio' => '16:9',
        'aspectMode' => 'fit',
        'backgroundColor' => '#000000',
      ],
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'sm',
        'contents' => [
          ['type' => 'text', 'text' => $it['title'], 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'wrap' => true, 'color' => '#F3F4F6'],
          ['type' => 'text', 'text' => $it['subtitle'], 'size' => 'sm', 'color' => '#9CA3AF', 'align' => 'center', 'wrap' => true],
          [
            'type' => 'button',
            'style' => 'primary',
            'height' => 'sm',
            'color' => '#EA580C',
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
      'styles' => ['body' => ['backgroundColor' => '#1F2937']],
      'hero' => [
        'type' => 'image',
        'url' => public_asset_url('images/viu.png'),
        'size' => 'full',
        'aspectRatio' => '16:9',
        'aspectMode' => 'fit',
        'backgroundColor' => '#000000',
      ],
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'md',
        'contents' => [
          ['type' => 'text', 'text' => 'VIU', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'color' => '#FF7A00'],
          ['type' => 'text', 'text' => 'ราคา VIU', 'size' => 'sm', 'color' => '#9CA3AF', 'align' => 'center'],
          ['type' => 'separator', 'margin' => 'md', 'color' => '#4C1D95'],

          ['type' => 'text', 'text' => 'หัวข้อที่ 1: หาร 4 มีชน', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md', 'color' => '#F3F4F6'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#EA580C', 'action' => ['type' => 'message', 'label' => '30 วัน 39.-', 'text' => 'VIU หาร4 30วัน 39']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#EA580C', 'action' => ['type' => 'message', 'label' => '60 วัน 59.-', 'text' => 'VIU หาร4 60วัน 59']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#EA580C', 'action' => ['type' => 'message', 'label' => '90 วัน 69.-', 'text' => 'VIU หาร4 90วัน 69']],

          ['type' => 'text', 'text' => 'หัวข้อที่ 2: แอคส่วนตัว', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md', 'color' => '#F3F4F6'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#7E22CE', 'action' => ['type' => 'message', 'label' => '30 วัน 79.-', 'text' => 'VIU ส่วนตัว 30วัน 79']],

          ['type' => 'separator', 'margin' => 'md', 'color' => '#4C1D95'],
          ['type' => 'button', 'style' => 'link', 'height' => 'sm', 'color' => '#FF8C00', 'action' => ['type' => 'message', 'label' => '⬅️ กลับสินค้าอื่นๆ', 'text' => 'สินค้าอื่น']],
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
      'styles' => ['body' => ['backgroundColor' => '#1F2937']],
      'hero' => [
        'type' => 'image',
        'url' => public_asset_url('images/prime-video.png'),
        'size' => 'full',
        'aspectRatio' => '16:9',
        'aspectMode' => 'fit',
        'backgroundColor' => '#000000',
      ],
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'md',
        'contents' => [
          ['type' => 'text', 'text' => 'Prime Video', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'wrap' => true, 'color' => '#FF7A00'],
          ['type' => 'text', 'text' => 'ราคา Prime', 'size' => 'sm', 'color' => '#9CA3AF', 'align' => 'center'],
          ['type' => 'separator', 'margin' => 'md', 'color' => '#4C1D95'],

          ['type' => 'text', 'text' => 'แบบ 7 วัน', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md', 'color' => '#F3F4F6'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#EA580C', 'action' => ['type' => 'message', 'label' => '7 วัน 29.- (หาร6)', 'text' => 'PRIME 7วัน 29 หาร6']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#EA580C', 'action' => ['type' => 'message', 'label' => '7 วัน 49.- (หาร4)', 'text' => 'PRIME 7วัน 49 หาร4']],

          ['type' => 'text', 'text' => 'แบบ 30 วัน', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md', 'color' => '#F3F4F6'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#7E22CE', 'action' => ['type' => 'message', 'label' => '30 วัน 79.- (ชน)', 'text' => 'PRIME 30วัน 79 ชน']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#7E22CE', 'action' => ['type' => 'message', 'label' => '30 วัน 99.- (ไม่ชน)', 'text' => 'PRIME 30วัน 99 ไม่ชน']],

          ['type' => 'separator', 'margin' => 'md', 'color' => '#4C1D95'],
          ['type' => 'button', 'style' => 'link', 'height' => 'sm', 'color' => '#FF8C00', 'action' => ['type' => 'message', 'label' => '⬅️ กลับสินค้าอื่นๆ', 'text' => 'สินค้าอื่น']],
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
      'styles' => ['body' => ['backgroundColor' => '#1F2937']],
      'hero' => [
        'type' => 'image',
        'url' => public_asset_url('images/youku.png'),
        'size' => 'full',
        'aspectRatio' => '16:9',
        'aspectMode' => 'fit',
        'backgroundColor' => '#000000',
      ],
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'md',
        'contents' => [
          ['type' => 'text', 'text' => 'YOUKU', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'color' => '#FF7A00'],
          ['type' => 'text', 'text' => 'ราคา YOUKU', 'size' => 'sm', 'color' => '#9CA3AF', 'align' => 'center'],
          ['type' => 'separator', 'margin' => 'md', 'color' => '#4C1D95'],

          ['type' => 'text', 'text' => 'หัวข้อที่ 1: เลือกรายการ', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md', 'color' => '#F3F4F6'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#EA580C', 'action' => ['type' => 'message', 'label' => '30 วัน 49.- (ชน)', 'text' => 'YOUKU 30วัน 49 ชน']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#EA580C', 'action' => ['type' => 'message', 'label' => '30 วัน 59.- (ชนน้อย)', 'text' => 'YOUKU 30วัน 59 ชนน้อย']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#7E22CE', 'action' => ['type' => 'message', 'label' => '30 วัน 69.- (ไม่ชน)', 'text' => 'YOUKU 30วัน 69 ไม่ชน']],

          ['type' => 'separator', 'margin' => 'md', 'color' => '#4C1D95'],
          ['type' => 'button', 'style' => 'link', 'height' => 'sm', 'color' => '#FF8C00', 'action' => ['type' => 'message', 'label' => '⬅️ กลับสินค้าอื่นๆ', 'text' => 'สินค้าอื่น']],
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
      'styles' => ['body' => ['backgroundColor' => '#1F2937']],
      'hero' => [
        'type' => 'image',
        'url' => public_asset_url('images/youtube.png'),
        'size' => 'full',
        'aspectRatio' => '16:9',
        'aspectMode' => 'fit',
        'backgroundColor' => '#000000',
      ],
      'body' => [
        'type' => 'box',
        'layout' => 'vertical',
        'spacing' => 'md',
        'contents' => [
          ['type' => 'text', 'text' => 'YOUTUBE', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'color' => '#FF7A00'],
          ['type' => 'text', 'text' => 'แบบต่อเมลได้', 'size' => 'xs', 'color' => '#9CA3AF', 'wrap' => true, 'align' => 'center'],
          ['type' => 'separator', 'margin' => 'md', 'color' => '#4C1D95'],

          ['type' => 'text', 'text' => 'แบบบุคคล มีปัญหาน้อย ต้องใช้เมลใหม่', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md', 'color' => '#F3F4F6'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#EA580C', 'action' => ['type' => 'message', 'label' => '1 เดือน 139.-', 'text' => 'YOUTUBE บุคคล 1เดือน 139']],
   
          ['type' => 'text', 'text' => '  แบบแฟมิลี่ ต่อเมลเดิมได้ ', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md', 'color' => '#F3F4F6'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#7E22CE', 'action' => ['type' => 'message', 'label' => '1 เดือน 129.-', 'text' => 'YOUTUBE แฟมิลี่ 1เดือน 129']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#7E22CE', 'action' => ['type' => 'message', 'label' => '2 เดือน 219.-', 'text' => 'YOUTUBE แฟมิลี่ 2เดือน 219']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#7E22CE', 'action' => ['type' => 'message', 'label' => '3 เดือน 299.-', 'text' => 'YOUTUBE แฟมิลี่ 3เดือน 299']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#7E22CE', 'action' => ['type' => 'message', 'label' => 'รายปี 1390.-', 'text' => 'YOUTUBE แฟมิลี่ รายปี 1390']],

          ['type' => 'text', 'text' => '  แบบแฟมิลี่ ไม่ต่อเมล', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md', 'color' => '#F3F4F6'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#991B1B', 'action' => ['type' => 'message', 'label' => '1 เดือน 59.-', 'text' => 'YOUTUBE แฟมิลี่ 1เดือน 59']],

          ['type' => 'separator', 'margin' => 'md', 'color' => '#4C1D95'],
          ['type' => 'button', 'style' => 'link', 'height' => 'sm', 'color' => '#FF8C00', 'action' => ['type' => 'message', 'label' => '⬅️ กลับสินค้าอื่นๆ', 'text' => 'สินค้าอื่น']],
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
      ['type' => 'text', 'text' => $p['title'], 'weight' => 'bold', 'size' => 'lg', 'color' => '#FF7A00'],
      ['type' => 'text', 'text' => $g['name'], 'size' => 'sm', 'wrap' => true, 'color' => '#D1D5DB'],
      ['type' => 'separator', 'margin' => 'md', 'color' => '#6B21A8'],
    ];

    foreach ($g['items'] as $it) {
      $label = $it['code'] . ' ' . $it['label'];
      if (mb_strlen($label) > 20) $label = $it['code'] . ' เลือกแพ็ก';
      $contents[] = [
        'type' => 'button',
        'style' => 'primary',
        'height' => 'sm',
        'color' => '#EA580C',
        'action' => ['type' => 'message', 'label' => $label, 'text' => $it['code']],
      ];
    }

    $bubbles[] = [
      'type' => 'bubble',
      'styles' => [
        'body' => ['backgroundColor' => '#18181B'],
        'footer' => ['backgroundColor' => '#09090B'],
      ],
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
          ['type' => 'text', 'text' => 'หรือพิมพ์รหัสเองได้เลย 👻', 'size' => 'xs', 'color' => '#9CA3AF', 'wrap' => true],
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

  if ($t === mb_strtolower('ชำระผ่านพร้อมเพย์', 'UTF-8') || $t === 'ชำระผ่านpromptpay' || $t === mb_strtolower('ชำระผ่านธนาคาร', 'UTF-8')) {
    return 'bank';
  }
  if ($t === mb_strtolower('ชำระผ่านtruewallet', 'UTF-8') || $t === mb_strtolower('ชำระผ่านtruemoney', 'UTF-8') || $t === mb_strtolower('ชำระผ่านวอเลต', 'UTF-8') || $t === mb_strtolower('ชำระผ่านทรูมันนี่วอเลต', 'UTF-8')) {
    return 'wallet';
  }

  if (str_contains($t, mb_strtolower('ชำระผ่าน', 'UTF-8'))) {
    if (str_contains($t, 'พร้อมเพย์') || str_contains($t, 'promptpay') || str_contains($t, 'ธนาคาร')) return 'bank';
    if (str_contains($t, 'truewallet') || str_contains($t, 'truemoney') || str_contains($t, 'wallet') || str_contains($t, 'ทรู') || str_contains($t, 'วอเลต')) return 'wallet';
  }
  return null;
}

function flex_continue_shopping(array $order): array {
  $items = pending_order_items($order);
  $total = cart_total($items);
  $summary = implode("\n", cart_product_lines($items));

  return [
    'type' => 'bubble',
    'size' => 'mega',
    'styles' => [
      'body' => ['backgroundColor' => '#2D1635'], // Halloween dark purple bg
      'footer' => ['backgroundColor' => '#1A0B22'],
    ],
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'md',
      'paddingAll' => '20px',
      'contents' => [
        ['type' => 'text', 'text' => 'ต้องการเลือกสินค้าเพิ่มหรือไม่?', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'wrap' => true, 'color' => '#FF7A00'],
        ['type' => 'text', 'text' => 'เลือกชมสินค้าอื่นเพิ่มเติม หรือสรุปคำสั่งซื้อเพื่อไปยังขั้นตอนชำระเงิน', 'size' => 'sm', 'align' => 'center', 'wrap' => true, 'color' => '#D1D5DB'],
        ['type' => 'separator', 'margin' => 'md', 'color' => '#6B21A8'],
        ['type' => 'text', 'text' => 'รายการที่เลือกแล้ว', 'weight' => 'bold', 'size' => 'sm', 'color' => '#FF8C00'],
        ['type' => 'text', 'text' => $summary, 'size' => 'sm', 'wrap' => true, 'color' => '#F3F4F6'],
        [
          'type' => 'box', 'layout' => 'baseline', 'margin' => 'md',
          'contents' => [
            ['type' => 'text', 'text' => 'ยอดรวมปัจจุบัน', 'color' => '#A78BFA', 'flex' => 0],
            ['type' => 'text', 'text' => $total . ' บาท', 'weight' => 'bold', 'size' => 'lg', 'align' => 'end', 'color' => '#FF7A00'],
          ],
        ],
        ['type' => 'text', 'text' => 'สามารถเลือกได้หลายรายการและชำระพร้อมกันในครั้งเดียว หากไม่ต้องการเลือกเพิ่ม กด “สรุปคำสั่งซื้อ” ได้เลยค่ะ', 'size' => 'xs', 'align' => 'center', 'wrap' => true, 'color' => '#C4B5FD', 'margin' => 'md'],
      ],
    ],
    'footer' => [
      'type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'paddingAll' => '16px',
      'contents' => [
        ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#EA580C', 'action' => ['type' => 'message', 'label' => 'เลือกสินค้าอื่นเพิ่มเติม', 'text' => 'เลือกสินค้าอื่นเพิ่มเติม']],
        ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#7E22CE', 'action' => ['type' => 'message', 'label' => 'สรุปคำสั่งซื้อ', 'text' => 'สรุปคำสั่งซื้อ']],
      ],
    ],
  ];
}

function flex_payment_options(array $order): array {
  $items = pending_order_items($order);
  $total = cart_total($items);
  $summary = implode("\n", cart_product_lines($items));

  return [
    'type' => 'bubble',
    'size' => 'mega',
    'styles' => [
      'body' => ['backgroundColor' => '#18181B'],
      'footer' => ['backgroundColor' => '#09090B'],
    ],
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'md',
      'paddingAll' => '20px',
      'contents' => [
        ['type' => 'text', 'text' => 'เลือกช่องทางชำระเงิน', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'color' => '#FF7A00'],
        ['type' => 'text', 'text' => 'ตรวจสอบรายการก่อนเลือกช่องทางชำระเงิน', 'size' => 'xs', 'align' => 'center', 'color' => '#9CA3AF'],
        ['type' => 'separator', 'margin' => 'md', 'color' => '#4C1D95'],
        ['type' => 'text', 'text' => $summary, 'wrap' => true, 'size' => 'sm', 'color' => '#F3F4F6'],
        [
          'type' => 'box', 'layout' => 'baseline', 'margin' => 'md',
          'contents' => [
            ['type' => 'text', 'text' => 'ยอดชำระทั้งหมด', 'flex' => 0, 'weight' => 'bold', 'color' => '#A78BFA'],
            ['type' => 'text', 'text' => $total . ' บาท', 'flex' => 1, 'align' => 'end', 'weight' => 'bold', 'size' => 'xxl', 'color' => '#FF7A00'],
          ],
        ],
        ['type' => 'separator', 'margin' => 'md', 'color' => '#4C1D95'],
      ],
    ],
    'footer' => [
      'type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'paddingAll' => '16px',
      'contents' => [
        ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#4338CA', 'action' => ['type' => 'message', 'label' => 'ชำระผ่าน PromptPay', 'text' => 'ชำระผ่านพร้อมเพย์']],
        ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#EA580C', 'action' => ['type' => 'message', 'label' => 'ชำระผ่าน TrueMoney', 'text' => 'ชำระผ่าน TrueWallet']],
      ],
    ],
  ];
}

function flex_invoice_promptpay(string $productLine, int $price): array {
  return [
    'type' => 'bubble',
    'styles' => [
      'body' => ['backgroundColor' => '#18181B'],
      'footer' => ['backgroundColor' => '#09090B'],
    ],
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'sm',
      'contents' => [
        ['type' => 'text', 'text' => '📋 ใบรายการสินค้า', 'weight' => 'bold', 'size' => 'xl', 'color' => '#FF7A00'],
        ['type' => 'separator', 'margin' => 'md', 'color' => '#4C1D95'],

        ['type' => 'text', 'text' => "🛒 ซื้อสินค้า : {$productLine}", 'wrap' => true, 'size' => 'md', 'color' => '#F3F4F6'],

        [
          'type' => 'box',
          'layout' => 'baseline',
          'margin' => 'md',
          'contents' => [
            ['type' => 'text', 'text' => 'ราคารวม', 'flex' => 0, 'color' => '#9CA3AF'],
            ['type' => 'text', 'text' => "{$price} บาท", 'flex' => 1, 'align' => 'end', 'weight' => 'bold', 'color' => '#FF7A00'],
          ],
        ],

        ['type' => 'separator', 'margin' => 'md', 'color' => '#4C1D95'],

        ['type' => 'text', 'text' => 'สแกน qrcode เพื่อชำระเงิน', 'align' => 'center', 'weight' => 'bold', 'color' => '#A78BFA', 'wrap' => true, 'margin' => 'md'],

        ['type' => 'image', 'url' => BANK_QR_IMAGE_URL, 'size' => 'xl', 'aspectMode' => 'fit', 'margin' => 'md'],

        ['type' => 'text', 'text' => STORE_ACCOUNT_NAME, 'align' => 'center', 'weight' => 'bold', 'color' => '#FF8C00', 'margin' => 'md'],
        ['type' => 'text', 'text' => 'เลขบัญชี : ' . STORE_BANK_ACCOUNT_NO . ' ' . STORE_BANK_NAME, 'align' => 'center', 'weight' => 'bold', 'color' => '#F3F4F6', 'size' => 'lg', 'wrap' => true],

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
          'color' => '#4338CA',
          'action' => ['type' => 'clipboard', 'label' => '📋 คัดลอกเลขบัญชี', 'clipboardText' => STORE_BANK_ACCOUNT_NO],
        ],
      ],
    ],
  ];
}

function flex_invoice_truewallet(string $productLine, int $price): array {
  return [
    'type' => 'bubble',
    'styles' => [
      'body' => ['backgroundColor' => '#18181B'],
      'footer' => ['backgroundColor' => '#09090B'],
    ],
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'sm',
      'contents' => [
        ['type' => 'text', 'text' => '📋 ใบรายการสินค้า', 'weight' => 'bold', 'size' => 'xl', 'color' => '#EA580C'],
        ['type' => 'separator', 'margin' => 'md', 'color' => '#6B21A8'],

        ['type' => 'text', 'text' => "🛒 ซื้อสินค้า : {$productLine}", 'wrap' => true, 'size' => 'md', 'color' => '#F3F4F6'],

        [
          'type' => 'box',
          'layout' => 'baseline',
          'margin' => 'md',
          'contents' => [
            ['type' => 'text', 'text' => 'ราคารวม', 'flex' => 0, 'color' => '#9CA3AF'],
            ['type' => 'text', 'text' => "{$price} บาท", 'flex' => 1, 'align' => 'end', 'weight' => 'bold', 'color' => '#EA580C'],
          ],
        ],

        ['type' => 'separator', 'margin' => 'md', 'color' => '#6B21A8'],

        ['type' => 'text', 'text' => 'สแกน qrcode เพื่อชำระเงิน', 'align' => 'center', 'weight' => 'bold', 'color' => '#F59E0B', 'wrap' => true, 'margin' => 'md'],

        ['type' => 'image', 'url' => WALLET_QR_IMAGE_URL, 'size' => 'xl', 'aspectMode' => 'fit', 'margin' => 'md'],

        ['type' => 'text', 'text' => STORE_ACCOUNT_NAME, 'align' => 'center', 'weight' => 'bold', 'color' => '#EF4444', 'margin' => 'md'],
        ['type' => 'text', 'text' => 'เลขบัญชีวอเลต : ' . STORE_WALLET_NO, 'align' => 'center', 'weight' => 'bold', 'color' => '#F3F4F6', 'size' => 'lg', 'wrap' => true],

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
          'color' => '#EA580C',
          'action' => ['type' => 'clipboard', 'label' => '📋 คัดลอกเบอร์วอเลต', 'clipboardText' => STORE_WALLET_NO],
        ],
      ],
    ],
  ];
}
