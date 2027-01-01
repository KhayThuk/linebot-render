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
define('CHANNEL_SECRET', (string)(getenv('LINE_CHANNEL_SECRET') ?: ''));
define('CHANNEL_ACCESS_TOKEN', (string)(getenv('LINE_CHANNEL_ACCESS_TOKEN') ?: ''));

// พร้อมเพย์ (เบอร์) สำหรับสร้าง QR
// PromptPay helpers + signed dynamic QR URLs (see promptpay_lib.php)
require_once __DIR__ . '/promptpay_lib.php';
require_once __DIR__ . '/khaythuk_tracking.php';

// ===== ใบเสนอราคาแบบใหม่ (เลือกช่องทางชำระเงิน) =====
const WALLET_QR_IMAGE_URL = 'https://img2.pic.in.th/line_oa_chat_260212_193657.jpg';
const WALLET_DEEPLINK_URL = 'https:/';

const STORE_ACCOUNT_NAME     = 'นาย ธีรติกรณ์ ชุนรัตน';
const STORE_BANK_ACCOUNT_NO  = '1231634823';
const STORE_BANK_NAME        = 'กสิกรไทย';
const STORE_WALLET_NO        = '0801852952';


// ช่องทางการชำระเงิน
const BANK_TEXT = "ช่องทางการชำระเงิน\n5340706621 กรุงไทย\n1231634823 กสิกรไทย\n0801852952 วอเลต\n";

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

function flex_apply_palette(array $component): array {
  $type = $component['type'] ?? '';

  if (!empty($component['keepColors'])) { // ใช้สีของตัวเอง
    unset($component['keepColors']);
    return $component;
  }

  if (array_key_exists('backgroundColor', $component)) {
    $component['backgroundColor'] = '#FFF8F0';
  }
  if (array_key_exists('borderColor', $component)) {
    $component['borderColor'] = '#C9A227';
  }

  if ($type === 'button') {
    $style = $component['style'] ?? '';
    if ($style === 'primary') {
      $component['color'] = '#B3261E';
    } elseif ($style === 'secondary') {
      $component['color'] = '#E8C766';
    } elseif ($style === 'link') {
      $component['color'] = '#14532D';
    }
  } elseif ($type === 'separator') {
    $component['color'] = '#C9A227';
  } elseif ($type === 'text' && array_key_exists('color', $component)) {
    $component['color'] = ($component['weight'] ?? '') === 'bold' ? '#14532D' : '#4A6352';
  }

  foreach ($component as $key => $value) {
    if (is_array($value)) {
      $component[$key] = flex_apply_palette($value);
    }
  }

  return $component;
}

/* ===== ขึ้น "อ่านแล้ว" ทุกข้อความ ยกเว้นเรื่องที่รอแอดมิน ===== */
function transfer_intent(string $text): string {
  $t = preg_replace('/\s+/u', '', mb_strtolower($text));
  if (!preg_match('/โอน|สลิป/u', $t)) return '';
  if (preg_match('/คืน|โอนผิด/u', $t)) return ''; // เรื่องคืนเงิน/โอนผิด ให้แอดมินตอบ
  // ถามวิธีหรือช่องทางโอน
  if (preg_match('/(โอน(เงิน)?(ยังไง|อย่างไร|ไง|ทางไหน|ช่องทาง|เข้าไหน|ที่ไหน|บัญชีไหน|เลขไหน|ได้ที่))|(ช่องทาง(การ)?โอน)|(ขอ(เลข(บัญชี)?|บัญชี)(สำหรับ)?โอน)|(เลข(บัญชี)?(ที่จะ)?โอน)/u', $t)) return 'howto';
  // คำถาม ปฏิเสธ หรือเรื่องคืนเงิน ปล่อยให้แอดมินตอบ
  if (preg_match('/ไหม|มั้ย|หรือยัง|รึยัง|ยังไม่|ไม่ได้โอน|คืน|ผิด|\?/u', $t)) return '';
  // แจ้งว่าโอนหรือส่งสลิปแล้ว
  if (preg_match('/(โอน(เงิน)?(ให้|ไป|มา)?(แล้ว|เเล้ว|เรียบร้อย))|((ส่ง|แนบ)สลิป)|(สลิป(แล้ว|ค่ะ|คะ|ครับ|นะ|$))|(^โอน(ละ|ล่ะ))/u', $t)) return 'done';
  return '';
}

function line_hold_path(string $userId): string {
  return dirname(support_store_path()) . '/hold_' . md5($userId);
}
function line_hold_if_waiting(array $messages): void {
  $userId = (string)($GLOBALS['readUserId'] ?? '');
  if ($userId === '') return;
  $json = (string)json_encode($messages, JSON_UNESCAPED_UNICODE);
  foreach (['รับแจ้งปัญหาแล้ว', 'ได้รับสลิปและแจ้งแอดมิน'] as $waiting) {
    if (strpos($json, $waiting) !== false) { @touch(line_hold_path($userId)); return; }
  }
}
function line_mark_read(array $events): void {
  foreach ($events as $event) {
    $token = (string)($event['message']['markAsReadToken'] ?? '');
    $userId = (string)($event['source']['userId'] ?? '');
    if ($token === '' || $userId === '') continue;
    // การกดอ่านมีผลกับข้อความก่อนหน้าด้วย จึงพักไว้ 12 ชั่วโมงหลังมีเรื่องรอแอดมิน
    $hold = line_hold_path($userId);
    clearstatcache();
    if (is_file($hold) && time() - filemtime($hold) < 43200) continue;

    $ch = curl_init('https://api.line.me/v2/bot/chat/markAsRead');
    curl_setopt_array($ch, [
      CURLOPT_POST => true,
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . CHANNEL_ACCESS_TOKEN],
      CURLOPT_POSTFIELDS => json_encode(['markAsReadToken' => $token]),
      CURLOPT_TIMEOUT => 5,
    ]);
    curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($http !== 200) log_debug("LINE markAsRead failed http={$http}");
  }
}

function line_reply(string $replyToken, array $messages): int {
  foreach ($messages as $index => $message) {
    if (is_array($message) && ($message['type'] ?? '') === 'flex' && is_array($message['contents'] ?? null)) {
      $messages[$index]['contents'] = flex_apply_palette($message['contents']);
    }
  }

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

  if ($errno !== 0 || $http >= 300 || $http === 0) {
    // stderr is visible in Render -> Logs. Never log channel tokens or secrets.
    $details = substr(preg_replace('/[\r\n]+/', ' ', (string)$resp) ?? '', 0, 700);
    error_log("LINE reply failed http={$http} errno={$errno} err={$err} resp={$details}");
    log_debug("LINE reply failed http={$http} errno={$errno} err={$err} resp={$details}");
  } else {
    log_debug("LINE reply ok http={$http}");
  }
  line_hold_if_waiting($messages);
  return $http;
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
/* ===== แจ้งปัญหาแบบกดเลือก ===== */
function support_photo_path(string $userId): string {
  return dirname(support_store_path()) . '/photo_' . md5($userId);
}
function support_photo_recent(string $userId): bool {
  $f = support_photo_path($userId);
  clearstatcache();
  return is_file($f) && time() - filemtime($f) < 3600;
}
function support_choices(string $title, array $choices, string $fill = ''): array {
  $buttons = [];
  if ($fill !== '') { // เปิดแป้นพิมพ์ให้ลูกค้าพิมพ์เอง (LINE มือถือ 12.6.0 ขึ้นไป)
    $buttons[] = ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => [
      'type' => 'postback', 'label' => '✍️ แตะเพื่อพิมพ์', 'data' => 'support_type',
      'inputOption' => 'openKeyboard', 'fillInText' => $fill]];
  }
  foreach ($choices as $label => $text) {
    $buttons[] = ['type' => 'button', 'style' => 'secondary', 'height' => 'sm',
      'action' => ['type' => 'message', 'label' => $label, 'text' => $text]];
  }
  $buttons[] = ['type' => 'button', 'style' => 'link', 'height' => 'sm',
    'action' => ['type' => 'message', 'label' => 'ยกเลิกการแจ้งปัญหา', 'text' => 'ยกเลิกแจ้งปัญหา']];
  $buttons[] = ['type' => 'text', 'text' => '🤖 ระบบอัตโนมัติ | ร้านเปิด 11:00–03:00 น. รอแอดมินดำเนินการตามคิว', 'size' => 'xxs', 'wrap' => true, 'align' => 'center', 'margin' => 'md'];
  return ['type' => 'flex', 'altText' => $title, 'contents' => ['type' => 'bubble', 'body' => [
    'type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm',
    'contents' => array_merge([['type' => 'text', 'text' => $title, 'weight' => 'bold', 'size' => 'lg', 'wrap' => true]], $buttons),
  ]]];
}
function support_done_message(string $app, string $issue): array {
  $lines = ["ชื่อแอป: " . ($app !== '' ? $app : '-'), "ปัญหา: " . ($issue !== '' ? $issue : '-'),
    'ทีมงานจะตรวจสอบรูปและตอบกลับในแชทนี้ค่ะ', 'เวลาทำการ 11:00–03:00 น. งดเร่ง ทีมงานตอบตามคิว'];
  $contents = [['type' => 'text', 'text' => '✅ รับแจ้งปัญหาแล้ว', 'weight' => 'bold', 'size' => 'lg', 'align' => 'center']];
  foreach ($lines as $l) $contents[] = ['type' => 'text', 'text' => $l, 'wrap' => true];
  $contents[] = ['type' => 'text', 'text' => '🤖 ระบบอัตโนมัติ | ร้านเปิด 11:00–03:00 น. รอแอดมินดำเนินการตามคิว', 'size' => 'xxs', 'wrap' => true, 'align' => 'center', 'margin' => 'md'];
  return ['type' => 'flex', 'altText' => 'รับแจ้งปัญหาแล้ว', 'contents' => ['type' => 'bubble',
    'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'md', 'contents' => $contents]]];
}


/* =========================
   2.4) FLEX: โปรไฟล์/หน้าแรก (โทนครีม)
   ========================= */
function flex_profile_home(string $displayName, string $pictureUrl): array {
  $name = trim($displayName) !== '' ? $displayName : 'ลูกค้า';
  $pic  = trim($pictureUrl) !== '' ? $pictureUrl : 'https://dummyimage.com/200x200/ddd/000.png&text=USER';

  return [
    'type' => 'bubble',
    'size' => 'mega',
    'styles' => [
      'body' => ['backgroundColor' => '#FFF7E6'],
      'footer' => ['backgroundColor' => '#FFF7E6'],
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
          'borderColor' => '#F2C94C',
        ],
        [
          'type' => 'text',
          'text' => $name,
          'weight' => 'bold',
          'size' => 'xl',
          'align' => 'center',
          'wrap' => true,
          'color' => '#3B2F2F',
        ],
        [
          'type' => 'text',
          'text' => 'ยินดีต้อนรับ 👋 เลือกเมนูด้านล่างได้เลย',
          'size' => 'sm',
          'align' => 'center',
          'wrap' => true,
          'color' => '#6B5B4D',
        ],
        [
          'type' => 'separator',
          'margin' => 'md',
          'color' => '#E8DCC8',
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
              'color' => '#F2C94C',
              'action' => ['type' => 'message', 'label' => 'สั่งซื้อสินค้า', 'text' => 'เมนู'],
            ],
            [
              'type' => 'button',
              'style' => 'secondary',
              'action' => ['type' => 'message', 'label' => 'วิธีการสมัคร / วิธีสั่งซื้อ', 'text' => 'วิธีการสมัคร'],
            ],
            [
              'type' => 'button',
              'style' => 'secondary',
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
          'text' => 'เวลาทำการ 11:00–03:00 น. (งดเร่ง ทีมงานตอบตามคิว)',
          'size' => 'xs',
          'wrap' => true,
          'align' => 'center',
          'color' => '#8B7E74',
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
      'body' => ['backgroundColor' => '#FFF7E6'],
    ],
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'md',
      'contents' => [
        ['type' => 'text', 'text' => 'วิธีการสมัคร / วิธีสั่งซื้อ', 'weight' => 'bold', 'size' => 'xl', 'wrap' => true, 'color' => '#3B2F2F'],
        ['type' => 'separator', 'margin' => 'md', 'color' => '#E8DCC8'],
        [
          'type' => 'box',
          'layout' => 'vertical',
          'spacing' => 'sm',
          'margin' => 'md',
          'contents' => [
            ['type' => 'text', 'text' => '1) กด “สั่งซื้อสินค้า” หรือพิมพ์คำว่า เมนู', 'wrap' => true, 'color' => '#6B5B4D'],
            ['type' => 'text', 'text' => '2) เลือกแอพ/แพ็กเกจที่ต้องการ ระบบจะสรุปยอดให้', 'wrap' => true, 'color' => '#6B5B4D'],
            ['type' => 'text', 'text' => '3) เลือกช่องทางชำระเงิน (พร้อมเพย์/วอเลต) ระบบจะส่งเลข/QR ให้', 'wrap' => true, 'color' => '#6B5B4D'],
            ['type' => 'text', 'text' => '4) โอนเงินแล้ว “ส่งสลิป” ในแชทนี้ได้เลย', 'wrap' => true, 'color' => '#6B5B4D'],
            ['type' => 'text', 'text' => '5) ทีมงานตรวจสอบ แล้วส่งข้อมูลใช้งาน/รหัสให้ในแชทนี้', 'wrap' => true, 'color' => '#6B5B4D'],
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
      'body' => ['backgroundColor' => '#FFF7E6'],
    ],
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'md',
      'contents' => [
        ['type' => 'text', 'text' => 'แจ้งปัญหาการใช้งาน', 'weight' => 'bold', 'size' => 'xl', 'wrap' => true, 'color' => '#3B2F2F'],
        ['type' => 'separator', 'margin' => 'md', 'color' => '#E8DCC8'],
        [
          'type' => 'box',
          'layout' => 'vertical',
          'spacing' => 'sm',
          'margin' => 'md',
          'contents' => [
            ['type' => 'text', 'text' => 'เตรียมข้อมูลก่อนแจ้ง', 'weight' => 'bold', 'wrap' => true, 'color' => '#6B5B4D'],
            ['type' => 'text', 'text' => '1) ชื่อแอพที่สมัคร', 'wrap' => true, 'color' => '#6B5B4D'],
            ['type' => 'text', 'text' => '2) ปัญหาการใช้งานคืออะไร', 'wrap' => true, 'color' => '#6B5B4D'],
            ['type' => 'text', 'text' => '3) แคป/ถ่ายภาพหน้าจอที่มีปัญหา', 'wrap' => true, 'color' => '#6B5B4D'],
            ['type' => 'text', 'text' => 'เวลาทำการ 11:00–03:00 น. งดเร่ง ทีมงานตอบตามคิว หากกดเเจ้งปัญหาเเล้วรบกวนตอบคำถามให้ครบทุกครั้ง', 'size' => 'xs', 'wrap' => true, 'color' => '#8B7E74', 'margin' => 'md'],
          ],
        ],
        [
          'type' => 'button',
          'style' => 'primary',
          'color' => '#F2C94C',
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
      'body' => ['backgroundColor' => '#EEF3FF'],
      'footer' => ['backgroundColor' => '#EEF3FF'],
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
          'color' => '#334155',
        ],
        [
          'type' => 'text',
          'text' => 'ถ้าเป็นปัญหาอื่นจากรายการด้านบน กดปุ่มด้านล่างได้เลยค่ะ',
          'wrap' => true,
          'size' => 'sm',
          'color' => '#64748B',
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
              'color' => '#111827',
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
          'color' => '#8B7E74',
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
// ปรับได้ตามต้องการ: ส่งข้อความต้อนรับซ้ำได้เมื่อห่างจากครั้งล่าสุดกี่วินาที
// - ตั้งเป็น 0   = ส่งครั้งเดียว "ตลอดไป" (ถ้าเคยส่งแล้ว จะไม่ส่งอีก)
// - ตั้งเป็น 10800 = ส่งได้ไม่เกินทุก 3 ชั่วโมง (ตามที่ขอ 2–3 ชม/ครั้ง)
const WELCOME_COOLDOWN_SECONDS = 10800; // 3 ชั่วโมง (ปรับได้)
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


/* =========================
   3.2) INACTIVITY GREETING (ทักเมื่อผู้ใช้เงียบไปนาน)
   ========================= */
// เกณฑ์ความเงียบ (วินาที) ก่อนจะทักเมนูหลักอีกครั้ง
// - 10800 = 3 ชั่วโมง
// - 18000 = 5 ชั่วโมง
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
  if ($last <= 0) return true; // ไม่เคยทักมาก่อน => ทักเมนูหลัก
  if (INACTIVITY_SECONDS <= 0) return false;
  return (time() - $last) >= INACTIVITY_SECONDS;
}


// Flex Message: ข้อความต้อนรับ + ปุ่มเมนู
function welcome_flex_message(): array {
  $rows = [];
  foreach ([
    ['🛍️', 'ดูรายการสินค้า', 'เลือกแอปและแพ็กเกจที่ต้องการ', 'เมนู'],
    ['📦', 'วิธีการสมัคร', 'ดูขั้นตอนสั่งซื้อและชำระเงิน', 'วิธีการสมัคร'],
    ['🛠️', 'แจ้งปัญหาการใช้งาน', 'เข้าไม่ได้ จอชน หรือปัญหาอื่น', 'แจ้งปัญหาการใช้งาน'],
  ] as [$icon, $title, $detail, $send]) {
    $rows[] = [
      'type' => 'box', 'layout' => 'horizontal', 'spacing' => 'md', 'paddingAll' => '12px',
      'cornerRadius' => '12px', 'borderWidth' => '1px', 'borderColor' => '#C9A227',
      'action' => ['type' => 'message', 'label' => $title, 'text' => $send],
      'contents' => [
        ['type' => 'text', 'text' => $icon, 'size' => 'xxl', 'flex' => 0, 'gravity' => 'center'],
        ['type' => 'box', 'layout' => 'vertical', 'contents' => [
          ['type' => 'text', 'text' => $title, 'weight' => 'bold', 'size' => 'md', 'wrap' => true],
          ['type' => 'text', 'text' => $detail, 'size' => 'xs', 'wrap' => true],
        ]],
        ['type' => 'text', 'text' => '›', 'size' => 'xxl', 'flex' => 0, 'gravity' => 'center'],
      ],
    ];
  }
  return [
    'type' => 'flex',
    'altText' => 'สวัสดีค่ะ ✨ เลือกเมนูที่ต้องการได้เลยค่ะ',
    'contents' => ['type' => 'bubble', 'size' => 'mega', 'body' => [
      'type' => 'box', 'layout' => 'vertical', 'spacing' => 'md', 'paddingAll' => '16px',
      'contents' => array_merge([
        ['type' => 'text', 'text' => '🎄 สวัสดีค่ะ 🎄', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center'],
        ['type' => 'text', 'text' => "ยินดีต้อนรับสู่ร้านของเรา\nแตะเลือกสิ่งที่ต้องการได้เลยค่ะ", 'size' => 'sm', 'align' => 'center', 'wrap' => true],
      ], $rows, [
        ['type' => 'text', 'text' => '🤖 ระบบอัตโนมัติ | ร้านเปิด 11:00–03:00 น.', 'size' => 'xxs', 'align' => 'center', 'wrap' => true],
      ]),
    ]],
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
   3.6.1) AWAITING SLIP (เปิดตรวจ QR หลังส่งใบชำระเงินเท่านั้น)
   ========================= */
function awaiting_slip_store_path(): string {
  $dir = __DIR__ . '/data';
  if (!is_dir($dir)) @mkdir($dir, 0777, true);
  return $dir . '/awaiting_slip.json';
}

function awaiting_slip_set(string $userId, string $paymentMethod = '', array $items = []): void {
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
    'items' => $items, // snapshot ก่อนล้างตะกร้า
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

  // สถานะรอสลิปหมดอายุอัตโนมัติภายใน 24 ชั่วโมง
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
/* ===== โปรปีใหม่: ลดรายการละ 9 บาท 1 ม.ค. 2027 00:00 ถึง 3 ม.ค. 03:00 (เวลาไทย) ===== */
function promo_active(): bool {
  $now = (int)($GLOBALS['promoNow'] ?? time());
  $from = (new DateTime('2027-01-01 00:00:00', new DateTimeZone('Asia/Bangkok')))->getTimestamp();
  $to = (new DateTime('2027-01-03 03:00:00', new DateTimeZone('Asia/Bangkok')))->getTimestamp();
  return $now >= $from && $now < $to;
}
function promo_label(string $text, int $old, int $new): string {
  // เปลี่ยนเฉพาะตัวเลขราคา ไม่แตะจำนวนวัน/เดือน/จอ หรือรหัสสินค้า
  return preg_replace('/(?<![\dA-Za-z])' . $old . '(?!\d|\s*(วัน|เดือน|ปี|จอ))/u', (string)$new, $text) ?? $text;
}
// ราคาโปร: ปกติลด 9 บาท ยกเว้น YouTube แฟมิลี่ไม่ต่อเมล 59 เหลือ 39
function promo_new_price(int $old, string $name): int {
  return (str_starts_with(strtoupper($name), 'YOUTUBE') && $old === 59) ? 39 : $old - 9;
}
function promo_item(array $item): array {
  $old = (int)($item['price'] ?? 0);
  if (!promo_active() || $old <= 9 || isset($item['original'])) return $item;
  $item['original'] = $old;
  $new = promo_new_price($old, (string)($item['productTitle'] ?? ''));
  $item['price'] = $new;
  foreach (['label', 'button'] as $k) {
    if (isset($item[$k])) $item[$k] = promo_label((string)$item[$k], $old, $new);
  }
  return $item;
}
function promo_price_note(int $old, int $new): array {
  return ['type' => 'text', 'size' => 'sm', 'wrap' => true, 'align' => 'center', 'margin' => 'sm', 'contents' => [
    ['type' => 'span', 'text' => '🎉 โปรปีใหม่ จาก '],
    ['type' => 'span', 'text' => number_format($old), 'decoration' => 'line-through'],
    ['type' => 'span', 'text' => ' เหลือ ' . number_format($new) . ' บาท', 'weight' => 'bold'],
  ]];
}
// การ์ดตัวเลือกที่เขียนราคาไว้บนปุ่ม (VIU, Prime, YouTube, YOUKU)
function promo_card(array $node): array {
  if (!promo_active()) return $node;
  foreach ($node as $k => $child) {
    if (is_array($child) && $k !== 'contents') $node[$k] = promo_card($child);
  }
  if (!isset($node['contents']) || !is_array($node['contents'])) return $node;
  if (!array_is_list($node['contents'])) { $node['contents'] = promo_card($node['contents']); return $node; }
  $out = [];
  foreach ($node['contents'] as $child) {
    if (($child['type'] ?? '') === 'button' && preg_match('/(\d+)\.-/u', (string)($child['action']['label'] ?? ''), $m)) {
      $old = (int)$m[1];
      $new = promo_new_price($old, (string)($child['action']['text'] ?? ''));
      $out[] = promo_price_note($old, $new);
      $child['action']['label'] = str_replace($old . '.-', $new . '.-', $child['action']['label']);
    }
    $out[] = promo_card($child);
  }
  $node['contents'] = $out;
  return $node;
}
function promo_invoice_box(int $original, int $price): array {
  return ['type' => 'box', 'layout' => 'vertical', 'margin' => 'md', 'contents' => [
    ['type' => 'text', 'text' => '🎆 สุขสันต์วันปีใหม่นะคะ', 'weight' => 'bold', 'align' => 'center', 'wrap' => true],
    promo_price_note($original, $price),
    ['type' => 'text', 'text' => 'โปรโมชั่นถึงวันที่ 2 ม.ค. นี้เท่านั้น', 'size' => 'xs', 'align' => 'center', 'wrap' => true],
  ]];
}
function promo_insert_invoice(array $node, array $box, int $price): array {
  if (isset($node['contents']) && is_array($node['contents']) && array_is_list($node['contents'])) {
    foreach ($node['contents'] as $i => $child) {
      foreach ($child['contents'] ?? [] as $c) {
        if (($c['text'] ?? '') === "{$price} บาท") {
          array_splice($node['contents'], $i + 1, 0, [$box]);
          return $node;
        }
      }
    }
  }
  foreach ($node as $k => $v) {
    if (is_array($v)) {
      $new = promo_insert_invoice($v, $box, $price);
      if ($new !== $v) { $node[$k] = $new; return $node; }
    }
  }
  return $node;
}
function cart_original_total(array $items): int {
  $total = 0;
  foreach ($items as $item) $total += (int)($item['original'] ?? $item['price'] ?? 0);
  return $total;
}

function order_item_from_found(array $found): array {
  return [
    'code' => (string)($found['item']['code'] ?? ''),
    'productTitle' => (string)($found['productTitle'] ?? ''),
    'groupName' => (string)($found['groupName'] ?? ''),
    'label' => (string)($found['item']['label'] ?? ''),
    'price' => (int)($found['item']['price'] ?? 0),
  ] + (isset($found['item']['original']) ? ['original' => (int)$found['item']['original']] : []);
}

function pending_order_items(array $order): array {
  if (isset($order['items']) && is_array($order['items'])) {
    return array_values(array_filter($order['items'], 'is_array'));
  }

  // รองรับออเดอร์รูปแบบเดิมที่มีสินค้าเพียงชิ้นเดียว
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
    '/^YOUKU\\s+30วัน\\s+(?<price>49)\\s+ชน$/iu',
    '/^YOUTUBE\\s+(บุคคล|แฟมิลี่)\\s+(1เดือน|2เดือน|3เดือน|รายปี)\\s+(?<price>59|129|139|219|229|299|309|1390|1400)$/iu',
  ];
  foreach ($patterns as $pattern) {
    if (preg_match($pattern, $t, $m)) {
      $price = (int)($m['price'] ?? 0);
      if ($price <= 0) return null;

      $parts = preg_split('/\\s+/u', $t) ?: [];
      $title = strtoupper((string)($parts[0] ?? 'สินค้า'));
      return promo_item([
        'code' => '',
        'productTitle' => $title,
        'groupName' => '',
        'label' => trim(mb_substr($t, mb_strlen((string)($parts[0] ?? '')), null, 'UTF-8')),
        'price' => $price,
      ]);
    }
  }
  return null;
}

/* =========================
   4) PromptPay QR helpers are in promptpay_lib.php
   ========================= */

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
            ['code' => 'NF1', 'label' => '7วัน 49฿', 'price' => 49],
            ['code' => 'NF2', 'label' => '30วัน 129฿', 'price' => 129],
          ],
        ],
        [
          'name' => 'ทีวีและอุปกรณ์ต่างๆ แอค5จอพร้อมกัน4จอ',
          'items' => [
            ['code' => 'NF3', 'label' => '7วัน 69฿', 'price' => 69],
            ['code' => 'NF4', 'label' => '30วัน 199฿', 'price' => 199],
          ],
        ],
        [
          'name' => 'จอเสริมส่วนตัวไม่ชนไม่หารกับใคร',
          'items' => [
            ['code' => 'NF5', 'label' => '7วัน 99฿', 'price' => 99],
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
            ['code' => 'IQ1', 'label' => '30วัน 49฿ชน', 'price' => 49],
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
          'name' => 'ราคา Disney+ 1 วัน ไม่ชน',
          'items' => [
            ['code' => 'DS1', 'label' => '1วัน 39฿ ไม่ชน มือถือ', 'button' => 'DS1 มือถือ 39฿', 'price' => 39],
            ['code' => 'DS2', 'label' => '1วัน 49฿ ไม่ชน ทีวี', 'button' => 'DS2 ทีวี 49฿', 'price' => 49],
          ],
        ],
        [
          'name' => 'ราคา Disney+ 7 วัน จอชน',
          'items' => [
            ['code' => 'DS3', 'label' => '7วัน 69฿ จอชน มือถือ', 'button' => 'DS3 มือถือ 69฿', 'price' => 69],
            ['code' => 'DS4', 'label' => '7วัน 79฿ จอชน ทีวี', 'button' => 'DS4 ทีวี 79฿', 'price' => 79],
          ],
        ],
        [
          'name' => 'ราคา Disney+ 7 วัน ไม่ชน',
          'items' => [
            ['code' => 'DS5', 'label' => '7วัน 79฿ ไม่ชน มือถือ', 'button' => 'DS5 มือถือ 79฿', 'price' => 79],
            ['code' => 'DS6', 'label' => '7วัน 89฿ ไม่ชน ทีวี', 'button' => 'DS6 ทีวี 89฿', 'price' => 89],
          ],
        ],
        [
          'name' => 'ราคา Disney+ 30 วัน จอชน',
          'items' => [
            ['code' => 'DS7', 'label' => '30วัน 139฿ จอชน มือถือ', 'button' => 'DS7 มือถือ 139฿', 'price' => 139],
            ['code' => 'DS8', 'label' => '30วัน 149฿ จอชน ทีวี', 'button' => 'DS8 ทีวี 149฿', 'price' => 149],
          ],
        ],
        [
          'name' => 'ราคา Disney+ 30 วัน ไม่ชน',
          'items' => [
            ['code' => 'DS9', 'label' => '30วัน 149฿ ไม่ชน มือถือ', 'button' => 'DS9 มือถือ 149฿', 'price' => 149],
            ['code' => 'DS10', 'label' => '30วัน 159฿ ไม่ชน ทีวี', 'button' => 'DS10 ทีวี 159฿', 'price' => 159],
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

    'ONED' => [
      'title' => 'OneD',
      'subtitle' => 'ราคา OneD 30 วัน',
      'image' => public_asset_url('images/oned.png'),
      'groups' => [
        [
          'name' => 'แพ็กเกจ OneD 30 วัน',
          'items' => [
            ['code' => 'OD1', 'label' => '30 วัน 79.- หาร 4 ชน', 'price' => 79],
            ['code' => 'OD2', 'label' => '30 วัน 99.- หาร 3 ชน', 'price' => 99],
            ['code' => 'OD3', 'label' => '30 วัน 119.- หาร 2 ไม่ชน', 'price' => 119],
            ['code' => 'OD4', 'label' => '30 วัน 179.- ยกแอคส่วนตัว ไม่หาร', 'price' => 179],
          ],
        ],
      ],
    ],

    'CH3PLUS' => [
      'title' => 'CH3 Plus',
      'subtitle' => 'ราคา CH3 Plus 30 วัน',
      'image' => public_asset_url('images/ch3plus.png'),
      'showInMainMenu' => false,
      'groups' => [
        [
          'name' => 'แบบจอหาร (มีชน)',
          'items' => [
            ['code' => 'CH31', 'label' => '30วัน 59฿ จอหาร มีชน', 'button' => 'CH31 จอหาร 59฿', 'price' => 59],
          ],
        ],
        [
          'name' => 'แอคเคาท์ส่วนตัว',
          'items' => [
            ['code' => 'CH32', 'label' => '30วัน 99฿ ใช้เบอร์โทร ลูกค้ากดเอง', 'button' => 'CH32 กดเอง 99฿', 'price' => 99],
            ['code' => 'CH33', 'label' => '30วัน 109฿ ยกเมลให้ร้านทำให้', 'button' => 'CH33 ร้านทำ 109฿', 'price' => 109],
          ],
        ],
      ],
    ],

    'CH7ON' => [
      'title' => 'CH7ON',
      'subtitle' => 'ราคา CH7ON 30 วัน',
      'image' => 'https://image-sapp-prod.bugaboo.tv/share/share-light.jpg',
      'showInMainMenu' => false,
      'groups' => [
        [
          'name' => 'แพ็กเกจ CH7ON 30 วัน [รายการช่อง7]',
          'items' => [
            ['code' => 'C7O1', 'label' => '30 วัน หาร 2 คน 79.- มีชน', 'price' => 79],
            ['code' => 'C7O2', 'label' => '30 วัน ส่วนตัว ไม่หาร 139.-', 'price' => 139],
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
            'item' => promo_item($item),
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
                'backgroundColor' => '#F0FDF4',
            ],
            'footer' => [
                'backgroundColor' => '#FFFFFF',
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
                    'text' => '✅ ได้รับสลิปและแจ้งแอดมินเรียบร้อยแล้วค่ะ',
                    'weight' => 'bold',
                    'size' => 'xl',
                    'align' => 'center',
                    'wrap' => true,
                    'color' => '#16A34A',
                ],
                [
                    'type' => 'separator',
                    'margin' => 'md',
                    'color' => '#BBF7D0',
                ],
                [
                    'type' => 'text',
                    'text' => 'กรุณารอแอดมินตรวจสอบยอดและจัดส่งสินค้าตามคิวนะคะ อาจไม่ได้รับทันที',
                    'size' => 'md',
                    'align' => 'center',
                    'wrap' => true,
                    'color' => '#334155',
                ],
                [
                    'type' => 'text',
                    'text' => 'ร้านเปิด 11:00 – 03:00 น. หากส่งนอกเวลา แอดมินจะดำเนินการเมื่อร้านเปิดค่ะ',
                    'size' => 'sm',
                    'align' => 'center',
                    'wrap' => true,
                    'color' => '#64748B',
                ],
                [
                    'type' => 'box',
                    'layout' => 'vertical',
                    'margin' => 'md',
                    'paddingAll' => '14px',
                    'cornerRadius' => '12px',
                    'backgroundColor' => '#DCFCE7',
                    'contents' => [
                        [
                            'type' => 'text',
                            'text' => 'กรุณาอย่าส่งสลิปซ้ำนะคะ',
                            'size' => 'xs',
                            'align' => 'center',
                            'wrap' => true,
                            'color' => '#166534',
                        ],
                    ],
                ],
                ['type' => 'text', 'text' => '🤖 ตอบรับโดยระบบอัตโนมัติ ยังไม่ใช่การตอบจากแอดมิน', 'size' => 'xxs', 'align' => 'center', 'wrap' => true, 'color' => '#8B7E74', 'margin' => 'md'],
            ],
        ],
        'footer' => [
            'type' => 'box',
            'layout' => 'vertical',
            'paddingAll' => '16px',
            'contents' => [
                [
                    'type' => 'text',
                    'text' => 'ขอบคุณที่ใช้บริการค่ะ 💚',
                    'size' => 'sm',
                    'weight' => 'bold',
                    'align' => 'center',
                    'color' => '#16A34A',
                ],
            ],
        ],
    ];
}

function flex_main_menu(): array {
  $apps = [
    'NETFLIX' => ['Netflix', 'netflix'],
    'IQIYI' => ['iQIYI', 'iqiyi'],
    'DISNEY' => ['Disney+', 'disney'],
    'WETV' => ['WeTV', 'wetv'],
    'HBOMAX' => ['HBO Max', 'hbomax'],
    'ONED' => ['oneD', 'oned'],
  ];
  $tiles = [];
  foreach ($apps as $key => [$name, $logo]) {
    $tiles[] = [
      'type' => 'box',
      'layout' => 'vertical',
      'flex' => 1,
      'spacing' => 'sm',
      'paddingAll' => '8px',
      'cornerRadius' => '12px',
      'borderWidth' => '1px',
      'borderColor' => '#C9A227',
      'action' => ['type' => 'message', 'label' => $name, 'text' => $key],
      'contents' => [
        ['type' => 'image', 'url' => public_asset_url('images/logo-' . $logo . '.png'), 'size' => 'full', 'aspectRatio' => '1:1', 'aspectMode' => 'fit'],
        ['type' => 'text', 'text' => $name, 'size' => 'md', 'weight' => 'bold', 'align' => 'center', 'color' => '#14532D'],
      ],
    ];
  }
  $rows = [];
  foreach (array_chunk($tiles, 3) as $row) {
    $rows[] = ['type' => 'box', 'layout' => 'horizontal', 'spacing' => 'sm', 'contents' => $row];
  }

  return [
    'type' => 'bubble',
    'size' => 'giga',
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'sm',
      'paddingAll' => '14px',
      'backgroundColor' => '#FFF8F0',
      'contents' => array_merge([
        ['type' => 'text', 'text' => '🎄 เมนูสินค้า 🎄', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'color' => '#14532D'],
        ['type' => 'text', 'text' => "👇 แตะที่ไอคอนแอปที่ต้องการได้เลยค่ะ\nหรือกดปุ่ม “สินค้าอื่นๆ” ด้านล่าง เพื่อเลือกรายการเพิ่มเติม", 'size' => 'md', 'align' => 'center', 'wrap' => true, 'color' => '#4A6352'],
        ['type' => 'separator', 'margin' => 'md'],
      ], promo_active() ? [
        ['type' => 'text', 'text' => '🎉 สวัสดีปีใหม่ ลดราคาทุกแอป', 'weight' => 'bold', 'size' => 'lg', 'align' => 'center', 'wrap' => true, 'color' => '#B3261E'],
        ['type' => 'text', 'text' => 'โปรโมชั่นถึงวันที่ 2 ม.ค. นี้เท่านั้น', 'size' => 'sm', 'align' => 'center', 'wrap' => true],
      ] : [], $rows, [[
        'type' => 'button',
        'style' => 'primary',
        'height' => 'sm',
        'margin' => 'md',
        'action' => ['type' => 'message', 'label' => 'สินค้าอื่นๆ', 'text' => 'สินค้าอื่น'],
      ]]),
    ],
  ];
}



// ==========================
// FLEX: เมนูสินค้าเพิ่มเติม (สินค้าอื่นๆ) — แบบสวย + มีรูป + แยกสินค้า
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
      'image' => public_asset_url('images/youku-v2.png'),
      'actionText' => 'YOUKU',
    ],
    [
      'key' => 'YOUTUBE',
      'title' => 'YOUTUBE',
      'subtitle' => 'กดเพื่อดูแพ็กเกจ/ราคา',
      'image' => public_asset_url('images/youtube.png'),
      'actionText' => 'YOUTUBE',
    ],
    [
      'key' => 'ONED',
      'title' => 'OneD',
      'subtitle' => 'กดเพื่อดูแพ็กเกจ/ราคา',
      'image' => public_asset_url('images/oned.png'),
      'actionText' => 'ONED',
    ],
    [
      'key' => 'CH7ON',
      'title' => 'CH7ON',
      'subtitle' => 'กดเพื่อดูแพ็กเกจ/ราคา',
      'image' => 'https://image-sapp-prod.bugaboo.tv/share/share-light.jpg',
      'actionText' => 'CH7ON',
    ],
    [
      'key' => 'CH3PLUS',
      'title' => 'CH3 Plus',
      'subtitle' => 'กดเพื่อดูแพ็กเกจ/ราคา',
      'image' => public_asset_url('images/ch3plus.png'),
      'actionText' => 'CH3PLUS',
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

  // แบ่งเป็น 2 ข้อความ เพื่อให้ลูกค้าไม่ต้องเลื่อนยาว
  $messages = [];
  foreach (array_chunk($bubbles, (int)ceil(count($bubbles) / 2)) as $i => $chunk) {
    $messages[] = [
      'type' => 'flex',
      'altText' => 'สินค้าเพิ่มเติม (' . ($i + 1) . ')',
      'contents' => ['type' => 'carousel', 'contents' => $chunk],
    ];
  }
  return $messages;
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
        'url' => public_asset_url('images/viu.png'),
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
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '30 วัน 79.-', 'text' => 'VIU ส่วนตัว 30วัน 79']],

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
        'url' => public_asset_url('images/prime-video.png'),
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

          ['type' => 'text', 'text' => 'แบบ 7 วัน', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '7 วัน 29.- (หาร6)', 'text' => 'PRIME 7วัน 29 หาร6']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '7 วัน 49.- (หาร4)', 'text' => 'PRIME 7วัน 49 หาร4']],

          ['type' => 'text', 'text' => 'แบบ 30 วัน', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '30 วัน 79.- (ชน)', 'text' => 'PRIME 30วัน 79 ชน']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '30 วัน 99.- (ไม่ชน)', 'text' => 'PRIME 30วัน 99 ไม่ชน']],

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
        'url' => public_asset_url('images/youku-v2.png'),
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
    'altText' => 'YOUTUBE ราคา/แพ็กเกจ/เมลลูกค้า/เมลร้านสอบถามแอดมินเพิ่มเติม',
    'contents' => [
      'type' => 'bubble',
      'size' => 'mega',
      'hero' => [
        'type' => 'image',
        'url' => public_asset_url('images/youtube.png'),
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

          ['type' => 'text', 'text' => 'แบบบุคคล มีปัญหาน้อย ต้องใช้เมลใหม่', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '1 เดือน 139.-', 'text' => 'YOUTUBE บุคคล 1เดือน 139']],
   

          ['type' => 'text', 'text' => '  แบบแฟมิลี่ ต่อเมลเดิมได้ ', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '1 เดือน 129.-', 'text' => 'YOUTUBE แฟมิลี่ 1เดือน 129']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '2 เดือน 219.-', 'text' => 'YOUTUBE แฟมิลี่ 2เดือน 219']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '3 เดือน 299.-', 'text' => 'YOUTUBE แฟมิลี่ 3เดือน 299']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => 'รายปี 1390.-', 'text' => 'YOUTUBE แฟมิลี่ รายปี 1390']],

          ['type' => 'text', 'text' => '  แบบแฟมิลี่ ไม่ต่อเมล ', 'weight' => 'bold', 'size' => 'sm', 'wrap' => true, 'margin' => 'md'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '1 เดือน 59.-', 'text' => 'YOUTUBE แฟมิลี่ 1เดือน 59']],

          ['type' => 'separator', 'margin' => 'md'],
          ['type' => 'button', 'style' => 'link', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => '⬅️ กลับสินค้าอื่นๆ', 'text' => 'สินค้าอื่น']],
        ],
      ],
    ],
  ];
}


function price_display_box(array $item): array {
  $price = (int)($item['price'] ?? 0);
  // Show only the regular catalog price; no promotional strike-through or SALE calculation.
  $priceContents = [[
    'type' => 'text',
    'text' => number_format($price) . '.-',
    'size' => 'md',
    'weight' => 'bold',
    'color' => '#3B2F22',
    'align' => 'end',
  ]];

  return [
    'type' => 'box',
    'layout' => 'horizontal',
    'justifyContent' => 'space-between',
    'alignItems' => 'center',
    'margin' => 'sm',
    'contents' => [
      [
        'type' => 'text',
        'text' => $item['label'],
        'weight' => 'bold',
        'size' => 'sm',
        'color' => '#3B2F22',
        'flex' => 1,
        'wrap' => true,
      ],
      [
        'type' => 'box',
        'layout' => 'vertical',
        // LINE Flex box has alignItems, not align. Text children already use align=end.
        // Removing unsupported box.align keeps the original right-aligned price appearance.
        'contents' => $priceContents,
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
      $it = promo_item($it);
      $contents[] = price_display_box($it);
      if (isset($it['original'])) $contents[] = promo_price_note((int)$it['original'], (int)$it['price']);

      if ($productKey === 'ONED') {
        $label = 'เลือก ' . $it['code'];
      } else {
        $label = $it['button'] ?? ($it['code'] . ' ' . $it['label']);
        if (mb_strlen($label) > 20) $label = $it['code'] . ' เลือกแพ็ก';
      }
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
    "QR Code ชื่อบัญชี KhayThuk (ยอด {$price}฿) ส่งให้ด้านล่างนะคะ\n" .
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

function flex_continue_shopping(array $order): array {
  $items = pending_order_items($order);
  $total = cart_total($items);
  $summary = implode("\n", cart_product_lines($items));

  return [
    'type' => 'bubble',
    'size' => 'mega',
    'styles' => [
      'body' => ['backgroundColor' => '#FFF9FB'],
      'footer' => ['backgroundColor' => '#FFF1F5'],
    ],
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'md',
      'paddingAll' => '20px',
      'contents' => [
        ['type' => 'text', 'text' => 'ต้องการเลือกสินค้าเพิ่มหรือไม่?', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'wrap' => true, 'color' => '#BE123C'],
        ['type' => 'text', 'text' => 'เลือกชมสินค้าอื่นเพิ่มเติม หรือสรุปคำสั่งซื้อเพื่อไปยังขั้นตอนชำระเงิน', 'size' => 'sm', 'align' => 'center', 'wrap' => true, 'color' => '#475569'],
        ['type' => 'separator', 'margin' => 'md', 'color' => '#FBCFE8'],
        ['type' => 'text', 'text' => 'รายการที่เลือกแล้ว', 'weight' => 'bold', 'size' => 'sm', 'color' => '#9F1239'],
        ['type' => 'text', 'text' => $summary, 'size' => 'sm', 'wrap' => true, 'color' => '#334155'],
        [
          'type' => 'box', 'layout' => 'baseline', 'margin' => 'md',
          'contents' => [
            ['type' => 'text', 'text' => 'ยอดรวมปัจจุบัน', 'color' => '#64748B', 'flex' => 0],
            ['type' => 'text', 'text' => $total . ' บาท', 'weight' => 'bold', 'size' => 'lg', 'align' => 'end', 'color' => '#BE123C'],
          ],
        ],
        ['type' => 'text', 'text' => 'สามารถเลือกได้หลายรายการและชำระพร้อมกันในครั้งเดียว หากไม่ต้องการเลือกเพิ่ม กด “สรุปคำสั่งซื้อ” ได้เลยค่ะ', 'size' => 'xs', 'align' => 'center', 'wrap' => true, 'color' => '#7C3AED', 'margin' => 'md'],
      ],
    ],
    'footer' => [
      'type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'paddingAll' => '16px',
      'contents' => [
        ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#EC4899', 'action' => ['type' => 'message', 'label' => 'เลือกสินค้าอื่นเพิ่มเติม', 'text' => 'เลือกสินค้าอื่นเพิ่มเติม']],
        ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#7C3AED', 'action' => ['type' => 'message', 'label' => 'สรุปคำสั่งซื้อ', 'text' => 'สรุปคำสั่งซื้อ']],
        ['type' => 'button', 'style' => 'secondary', 'height' => 'sm', 'color' => '#64748B', 'action' => ['type' => 'message', 'label' => 'ยกเลิกรายการสินค้า', 'text' => 'ยกเลิกรายการสินค้า']],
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
      'body' => ['backgroundColor' => '#F8FAFC'],
      'footer' => ['backgroundColor' => '#EEF2FF'],
    ],
    'body' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'md',
      'paddingAll' => '20px',
      'contents' => [
        ['type' => 'text', 'text' => 'เลือกช่องทางชำระเงิน', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'color' => '#0F172A'],
        ['type' => 'text', 'text' => 'ตรวจสอบรายการก่อนเลือกช่องทางชำระเงิน', 'size' => 'xs', 'align' => 'center', 'color' => '#64748B'],
        ['type' => 'separator', 'margin' => 'md', 'color' => '#CBD5E1'],
        ['type' => 'text', 'text' => $summary, 'wrap' => true, 'size' => 'sm', 'color' => '#334155'],
        [
          'type' => 'box', 'layout' => 'baseline', 'margin' => 'md',
          'contents' => [
            ['type' => 'text', 'text' => 'ยอดชำระทั้งหมด', 'flex' => 0, 'weight' => 'bold', 'color' => '#475569'],
            ['type' => 'text', 'text' => $total . ' บาท', 'flex' => 1, 'align' => 'end', 'weight' => 'bold', 'size' => 'xxl', 'color' => '#0F172A'],
          ],
        ],
        ['type' => 'separator', 'margin' => 'md', 'color' => '#CBD5E1'],
      ],
    ],
    'footer' => [
      'type' => 'box', 'layout' => 'vertical', 'spacing' => 'md', 'paddingAll' => '16px',
      'contents' => [
        ['type' => 'box', 'layout' => 'horizontal', 'spacing' => 'md', 'contents' => [
          payment_logo_tile('logo-promptpay', 'ชำระผ่านพร้อมเพย์', 'ชำระผ่านพร้อมเพย์'),
          payment_logo_tile('logo-truemoney', 'ชำระผ่าน TrueMoney', 'ชำระผ่าน TrueWallet'),
        ]],
        ['type' => 'button', 'style' => 'secondary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => 'ยกเลิกรายการสินค้า', 'text' => 'ยกเลิกรายการสินค้า']],
      ],
    ],
  ];
}

function payment_logo_tile(string $logo, string $label, string $send): array {
  return [
    'type' => 'box', 'layout' => 'vertical', 'flex' => 1, 'spacing' => 'sm', 'paddingAll' => '10px',
    'cornerRadius' => '12px', 'borderWidth' => '1px', 'borderColor' => '#C9A227',
    'action' => ['type' => 'message', 'label' => $label, 'text' => $send],
    'contents' => [
      ['type' => 'image', 'url' => public_asset_url('images/' . $logo . '.png'), 'size' => 'full', 'aspectRatio' => '1:1', 'aspectMode' => 'fit'],
      ['type' => 'text', 'text' => $label, 'size' => 'xxs', 'align' => 'center', 'wrap' => true],
    ],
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

        ['type' => 'text', 'text' => 'สแกน QR Code ชื่อบัญชี KhayThuk ยอด ' . number_format($price, 2) . ' บาท', 'align' => 'center', 'weight' => 'bold', 'color' => '#1D4E89', 'wrap' => true, 'margin' => 'md'],

        ['type' => 'image', 'url' => promptpay_qr_url((float)$price), 'size' => 'xl', 'aspectMode' => 'fit', 'margin' => 'md'],

        ['type' => 'text', 'text' => 'หรือโอนเข้าเลขบัญชี : ' . STORE_BANK_ACCOUNT_NO . ' ' . STORE_BANK_NAME, 'align' => 'center', 'weight' => 'bold', 'color' => '#1D4E89', 'size' => 'lg', 'wrap' => true, 'margin' => 'md'],

        ['type' => 'text', 'text' => '!! เเเจ้งสลิปทุกครั้งหลังโอน !!', 'align' => 'center', 'color' => '#DC2626', 'weight' => 'bold', 'wrap' => true, 'margin' => 'md'],
        ['type' => 'text', 'text' => "🤖 ข้อความนี้ส่งโดยระบบอัตโนมัติ\nร้านเปิด 11:00 – 03:00 น.\nสินค้าไม่ได้จัดส่งทันที แอดมินดำเนินการตามคิวค่ะ", 'size' => 'xxs', 'align' => 'center', 'wrap' => true, 'color' => '#8B7E74', 'margin' => 'md'],
      ],
    ],
    'footer' => [
      'type' => 'box',
      'layout' => 'vertical',
      'spacing' => 'sm',
      'contents' => [
        [ // กรอบนูน: ขอบล่างเข้มทำให้ดูเป็นปุ่มยกขึ้น
          'type' => 'box', 'layout' => 'vertical', 'keepColors' => true,
          'backgroundColor' => '#7A1712', 'cornerRadius' => '14px', 'paddingBottom' => '5px',
          'contents' => [[
            'type' => 'box', 'layout' => 'vertical', 'backgroundColor' => '#B3261E',
            'cornerRadius' => '14px', 'paddingAll' => '12px',
            'contents' => [
              ['type' => 'text', 'text' => '📸 แคปหน้าจอนี้', 'weight' => 'bold', 'size' => 'lg', 'align' => 'center', 'color' => '#FFFFFF'],
              ['type' => 'text', 'text' => 'แล้วสแกนจ่ายในแอปธนาคารได้เลยค่ะ', 'size' => 'sm', 'align' => 'center', 'wrap' => true, 'color' => '#FFFFFF'],
            ],
          ]],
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

        ['type' => 'text', 'text' => 'สแกน QR Code เพื่อชำระเงิน ยอด ' . number_format($price, 2) . ' บาท', 'align' => 'center', 'weight' => 'bold', 'color' => '#F97316', 'wrap' => true, 'margin' => 'md'],

        ['type' => 'image', 'url' => promptpay_qr_url((float)$price, true), 'size' => 'xl', 'aspectMode' => 'fit', 'margin' => 'md'],

        ['type' => 'text', 'text' => STORE_ACCOUNT_NAME, 'align' => 'center', 'weight' => 'bold', 'color' => '#DC2626', 'margin' => 'md'],
        ['type' => 'text', 'text' => 'เลขบัญชีวอเลต : ' . STORE_WALLET_NO, 'align' => 'center', 'weight' => 'bold', 'color' => '#DC2626', 'size' => 'lg', 'wrap' => true],

        ['type' => 'text', 'text' => '!! เเเจ้งสลิปทุกครั้งหลังโอน !!', 'align' => 'center', 'color' => '#DC2626', 'weight' => 'bold', 'wrap' => true, 'margin' => 'md'],
        ['type' => 'text', 'text' => "🤖 ข้อความนี้ส่งโดยระบบอัตโนมัติ\nร้านเปิด 11:00 – 03:00 น.\nสินค้าไม่ได้จัดส่งทันที แอดมินดำเนินการตามคิวค่ะ", 'size' => 'xxs', 'align' => 'center', 'wrap' => true, 'color' => '#8B7E74', 'margin' => 'md'],
      ],
    ],
    'footer' => [
      'type' => 'box', 'layout' => 'vertical',
      'contents' => [[ // กรอบนูน: ขอบล่างเข้ม
        'type' => 'box', 'layout' => 'vertical', 'keepColors' => true,
        'backgroundColor' => '#9A3D00', 'cornerRadius' => '14px', 'paddingBottom' => '5px',
        'contents' => [[
          'type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'paddingAll' => '14px',
          'backgroundColor' => '#C2500A', 'cornerRadius' => '14px',
          'contents' => [
            ['type' => 'text', 'text' => '📸 แคปหน้าจอนี้', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'color' => '#FFFFFF'],
            ['type' => 'text', 'text' => 'แล้วสแกนจ่ายในแอป TrueMoney Wallet ได้เลยค่ะ', 'weight' => 'bold', 'size' => 'md', 'align' => 'center', 'wrap' => true, 'color' => '#FFFFFF'],
            ['type' => 'text', 'text' => 'ไม่ต้องพิมพ์เบอร์มือถือ', 'size' => 'md', 'align' => 'center', 'wrap' => true, 'color' => '#FFFFFF'],
          ],
        ]],
      ]],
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

register_shutdown_function('line_mark_read', $events); // กดอ่านหลังประมวลผลครบ
foreach ($events as $event) {
  $type = $event['type'] ?? '';
  $sourceType = $event['source']['type'] ?? '';
  $userId = $event['source']['userId'] ?? '';
  $chatKey = chat_key($event);
  $GLOBALS['readUserId'] = $userId;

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

      if ($chatKey !== '') inbound_mark_now($chatKey);

      $bytes = ($messageId !== '') ? line_get_message_content($messageId) : null;

// จำว่าลูกค้าส่งรูปแล้ว และปิดเคสถ้ากำลังรอรูปแจ้งปัญหา
if ($userId !== '') {
  $st = support_get($userId);
  $inFlow = is_array($st) && time() - (int)($st['ts'] ?? 0) < 21600;
  if ($inFlow && (int)($st['step'] ?? 0) === 3) {
    support_clear($userId);
    line_reply($replyToken, [support_done_message((string)($st['app'] ?? ''), (string)($st['issue'] ?? ''))]);
    continue;
  }
  if ((awaiting_slip_get($userId)['stage'] ?? '') !== 'awaiting_slip') @touch(support_photo_path($userId));
}


      // ตรวจ QR เฉพาะลูกค้าที่ระบบส่งใบชำระเงินไปแล้วเท่านั้น
      $slipState = ($userId !== '') ? awaiting_slip_get($userId) : null;
      $isWaitingSlip = is_array($slipState)
        && (($slipState['stage'] ?? '') === 'awaiting_slip');

      if (
        $isWaitingSlip
        && $bytes !== null
        && $replyToken !== ''
        && image_has_qr($bytes)
      ) {
        line_reply($replyToken, [
          [
            'type' => 'flex',
            'altText' => 'ใบยืนยันคำสั่งซื้อ',
            'contents' => flex_slip_received(),
          ],
        ]);

        // รับรูปที่มี QR แล้ว ปิดสถานะรอสลิปเพื่อไม่ให้ตอบซ้ำ
        awaiting_slip_clear($userId);
        // บันทึกเฉพาะเมื่อเข้าเงื่อนไข QR เดิม ไม่ส่งข้อความเพิ่ม
        try { kt_record_slip($userId, $slipState, $event); }
        catch (Throwable $e) { error_log('KhayThuk tracking: record failed'); }
      }
      continue;
    }
  }




// =========================
// Flex Message: ข้อมูลบัญชีธนาคารกรุงไทย
// เรียกใช้เมื่อผู้ใช้พิมพ์ "เลขบัญชี" หรือ "บัญชีธนาคาร"
// QR ในการ์ดนี้เป็น QR จริงของร้านแบบไม่ล็อกยอด ไม่เกี่ยวกับ QR ตามออเดอร์
function payment_config(): array {
  return [
    'STORE_NAME' => 'KhayThuk Premium',
    'BANK_NAME' => 'ธนาคารกรุงไทย',
    'BANK_NAME_EN' => 'Krungthai Bank',
    'ACCOUNT_TYPE' => 'NEXT Savings',
    'ACCOUNT_NAME' => 'นาย ธีรติกรณ์ ชุนรัตน',
    'ACCOUNT_NUMBER' => '534-0-70662-1',
    'ACCOUNT_NUMBER_RAW' => '5340706621',
    // header มีโลโก้ Krungthai และมัสคอตร้านรวมอยู่ในรูปเดียว
    'HEADER_IMAGE_URL' => public_asset_url('images/pay-header.png'),
    'QR_IMAGE_URL' => public_asset_url('images/qr-shop-static.png'),
    'BANK_LOGO_URL' => public_asset_url('images/logo-krungthai.png'),
    'THAIQR_LOGO_URL' => public_asset_url('images/logo-promptpay.png'),
    'PRIMARY_COLOR' => '#00A6D6',
    'SECONDARY_COLOR' => '#004578',
    'BUTTON_COLOR' => '#007DB9',
    'BACKGROUND_COLOR' => '#EAF7FC',
    'TEXT_COLOR' => '#002B50',
  ];
}

function flex_bank_account(): array {
  $c = payment_config();
  $text = fn(string $t, array $o = []) => array_merge(['type' => 'text', 'text' => $t, 'wrap' => true, 'color' => $c['TEXT_COLOR']], $o);
  $bar = fn(string $logo, array $lines) => [
    'type' => 'box', 'layout' => 'horizontal', 'spacing' => 'md', 'paddingAll' => '6px',
    'backgroundColor' => $c['SECONDARY_COLOR'],
    'contents' => [
      ['type' => 'image', 'url' => $logo, 'size' => 'xxs', 'aspectRatio' => '1:1', 'aspectMode' => 'fit', 'flex' => 0],
      ['type' => 'box', 'layout' => 'vertical', 'justifyContent' => 'center', 'contents' => $lines],
    ],
  ];
  $card = fn(array $contents) => [
    'type' => 'box', 'layout' => 'vertical', 'backgroundColor' => '#FFFFFF', 'cornerRadius' => '14px',
    'borderWidth' => '1px', 'borderColor' => $c['PRIMARY_COLOR'], 'contents' => $contents,
  ];
  $line = ['type' => 'box', 'layout' => 'vertical', 'height' => '2px', 'backgroundColor' => $c['PRIMARY_COLOR'], 'contents' => [['type' => 'filler']]];
  $lineWrap = ['type' => 'box', 'layout' => 'vertical', 'justifyContent' => 'center', 'flex' => 3, 'contents' => [$line]];

  return [
    'type' => 'bubble',
    'size' => 'kilo',
    'hero' => [
      'type' => 'image', 'url' => $c['HEADER_IMAGE_URL'],
      'size' => 'full', 'aspectRatio' => '1024:350', 'aspectMode' => 'cover',
    ],
    'body' => [
      'type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'paddingAll' => '8px',
      'keepColors' => true, // ไม่ให้ธีมคริสต์มาสเขียนทับสีธนาคาร
      'background' => ['type' => 'linearGradient', 'angle' => '180deg', 'startColor' => $c['BACKGROUND_COLOR'], 'endColor' => $c['PRIMARY_COLOR']],
      'contents' => [
        $card([
          $bar($c['BANK_LOGO_URL'], [
            $text($c['BANK_NAME'] . ' (' . $c['BANK_NAME_EN'] . ')', ['weight' => 'bold', 'size' => 'sm', 'color' => '#FFFFFF']),
            $text('บัญชีออมทรัพย์ (' . $c['ACCOUNT_TYPE'] . ')', ['size' => 'xs', 'color' => '#FFFFFF']),
          ]),
          ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'xs', 'paddingAll' => '8px', 'contents' => [
            $text('ชื่อบัญชี', ['size' => 'xxs', 'align' => 'center']),
            $text($c['ACCOUNT_NAME'], ['weight' => 'bold', 'size' => 'sm', 'align' => 'center']),
            ['type' => 'separator', 'color' => '#CBE7F5'],
            $text('เลขที่บัญชี', ['size' => 'xxs', 'align' => 'center']),
            ['type' => 'box', 'layout' => 'vertical', 'backgroundColor' => $c['BACKGROUND_COLOR'], 'cornerRadius' => '10px', 'paddingAll' => '4px', 'contents' => [
              $text($c['ACCOUNT_NUMBER'], ['weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'color' => $c['SECONDARY_COLOR']]),
            ]],
            ['type' => 'button', 'style' => 'primary', 'color' => $c['BUTTON_COLOR'], 'height' => 'sm', 'margin' => 'sm',
              'action' => ['type' => 'clipboard', 'label' => 'คัดลอกเลขบัญชี', 'clipboardText' => $c['ACCOUNT_NUMBER_RAW']]],
          ]],
        ]),
        ['type' => 'box', 'layout' => 'horizontal', 'spacing' => 'md', 'contents' => [
          $lineWrap,
          $text('หรือ', ['weight' => 'bold', 'align' => 'center', 'flex' => 2, 'color' => $c['SECONDARY_COLOR']]),
          $lineWrap,
        ]],
        $card([
          $bar($c['THAIQR_LOGO_URL'], [$text('THAI QR PAYMENT', ['weight' => 'bold', 'size' => 'md', 'color' => '#FFFFFF'])]),
          ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'xs', 'paddingAll' => '8px', 'contents' => [
            ['type' => 'image', 'url' => $c['QR_IMAGE_URL'], 'size' => '160px', 'aspectRatio' => '1:1', 'aspectMode' => 'fit',
              'action' => ['type' => 'uri', 'label' => 'ดูรูป QR', 'uri' => $c['QR_IMAGE_URL']]],
            $text($c['STORE_NAME'], ['weight' => 'bold', 'size' => 'md', 'align' => 'center', 'color' => $c['SECONDARY_COLOR']]),
            $text('สแกน QR เพื่อชำระเงินผ่านแอปธนาคาร', ['size' => 'xxs', 'align' => 'center']),
          ]],
        ]),
        ['type' => 'box', 'layout' => 'horizontal', 'spacing' => 'md', 'paddingAll' => '6px', 'backgroundColor' => '#FFFFFF', 'cornerRadius' => '12px', 'contents' => [
          $text('🛡️', ['size' => 'lg', 'flex' => 0, 'gravity' => 'center']),
          ['type' => 'box', 'layout' => 'vertical', 'contents' => [
            $text('กรุณาตรวจสอบชื่อบัญชีและยอดเงินก่อนโอนทุกครั้ง', ['size' => 'xxs']),
            $text('หลังชำระเงินแล้ว กรุณาส่งสลิปในแชท', ['size' => 'xxs']),
          ]],
        ]],
        ['type' => 'box', 'layout' => 'vertical', 'paddingAll' => '6px', 'backgroundColor' => $c['SECONDARY_COLOR'], 'cornerRadius' => '12px', 'contents' => [
          $text('Thai QR Payment | จากธนาคารกรุงไทย', ['size' => 'xxs', 'align' => 'center', 'color' => '#FFFFFF']),
        ]],
      ],
    ],
  ];
}


// 3) ข้อความทั่วไป
  if ($type !== 'message') continue;
  if (($event['message']['type'] ?? '') !== 'text') continue;

  $replyToken = $event['replyToken'] ?? '';
  $textIn = trim((string)($event['message']['text'] ?? ''));
  if ($replyToken === '' || $textIn === '') continue;

  $textUpper = strtoupper($textIn);

  // ===== คำสั่งทดสอบข้อความทักทาย (แสดงได้ทุกครั้ง ไม่ติด cooldown) =====
  if ($textIn === '/ทดสอบทักทาย') {
    line_reply($replyToken, [ welcome_flex_message() ]);
    continue;
  }

  // บันทึกเวลา "ข้อความล่าสุดจากลูกค้า" เสมอ
  if ($chatKey !== '') inbound_mark_now($chatKey);

  // ===== ทักทายครั้งแรก: ส่ง FLEX ตามรูป (ปุ่มกดได้ -> ส่งคำว่า "เมนู") =====
  // เงื่อนไขตามที่ขอ:
  // - ถ้าลูกค้า "ไม่เคยทัก" แล้วทักมาเป็นคีย์เวิร์ดที่ตั้งไว้ (เช่น เมนู/ชื่อสินค้า/วิธีการสมัคร/แจ้งปัญหา) -> ไม่ต้องส่งทักทาย
  //   แต่ต้อง mark ว่าเคยทักแล้ว เพื่อไม่ให้ข้อความถัดไปโดนทักทายย้อนหลัง
  // - ถ้าข้อความไม่ใช่คีย์เวิร์ด -> ส่งทักทายตามปกติ

  if (ENABLE_WELCOME && $chatKey !== '' && !welcome_has_sent($chatKey)) {

    // กลุ่มคีย์เวิร์ดที่ "ไม่ต้องทักทาย" (เพิ่มได้ตามต้องการ)
    $noWelcomeKeywords = [
      'เมนู','MENU',
      // เมนู/บริการ
      'สั่งซื้อสินค้า','BUY','ORDER',
      'วิธีการสมัคร','วิธีใช้','HOWTO',
      'แจ้งปัญหาการใช้งาน','แจ้งปัญหา','เริ่มแจ้งปัญหา','ปัญหาอื่นๆ',
      'เลขบัญชี','บัญชีธนาคาร',
      // หมวดสินค้า (ตามปุ่มเมนูสินค้า)
      'NETFLIX','IQYI','DISNEY+','DISNEY PLUS','WETV','HBO MAX','HBO',
      'สินค้าอื่นๆ','สินค้าอื่นๆ'
    ];
    $noWelcomeKeywords = array_merge($noWelcomeKeywords, array_keys(catalog()));

    // normalize ข้อความ
    $t = trim($textIn);
    $tUpper = strtoupper($t);

    $isKeyword = in_array($t, $noWelcomeKeywords, true) || in_array($tUpper, $noWelcomeKeywords, true);

    if ($isKeyword) {
      // mark ว่าเคยทักแล้ว แต่ "ไม่ส่ง" ข้อความทักทาย
      welcome_mark_sent($chatKey);
      // ปล่อยให้ไหลไปทำงานตามคีย์เวิร์ดด้านล่าง
    } else {
      // ไม่ใช่คีย์เวิร์ด -> ส่งทักทายตามปกติ
      welcome_mark_sent($chatKey);
      line_reply($replyToken, [ welcome_flex_message() ]);
      continue;
    }
  }


// ===== ข้อมูลบัญชีธนาคาร =====
if ($textIn === 'เลขบัญชี' || $textIn === 'บัญชีธนาคาร') {
  line_reply($replyToken, [
    ['type' => 'flex', 'altText' => 'ข้อมูลบัญชีธนาคาร กรุงไทย 5340706621', 'contents' => flex_bank_account()],
  ]);
  continue;
}

// ===== เมนู (ไม่ดึงโปรไฟล์) =====
if ($textIn === 'โปรไฟล์' || $textUpper === 'PROFILE') {
  line_reply($replyToken, [ welcome_flex_message() ]);
  continue;
}

// ===== วิธีการสมัคร / วิธีสั่งซื้อ =====
if ($textIn === 'วิธีการสมัคร' || $textIn === 'วิธีใช้' || $textUpper === 'HOWTO') {
  line_reply($replyToken, [
    ['type' => 'flex', 'altText' => 'วิธีการสมัคร', 'contents' => flex_howto()],
  ]);
  continue;
}

// ===== แจ้งปัญหา: เลือกแอป -> เลือกอาการ -> ส่งรูป =====
if ($textIn === 'ยกเลิกแจ้งปัญหา') {
  support_clear($userId);
  line_reply($replyToken, [['type' => 'text', 'text' => 'ยกเลิกการแจ้งปัญหาแล้วค่ะ พิมพ์ “เมนู” เพื่อดูสินค้าได้เลย']]);
  continue;
}
$supportApps = ['Netflix' => 'แจ้งแอป Netflix', 'YouTube Premium' => 'แจ้งแอป YouTube', 'แอปอื่นๆ' => 'แจ้งแอป อื่นๆ'];
if (in_array($textIn, ['แจ้งปัญหาการใช้งาน', 'แจ้งปัญหา', 'เริ่มแจ้งปัญหา', 'ปัญหาอื่นๆ'], true)) {
  support_set($userId, ['step' => 1, 'app' => '', 'issue' => '']);
  line_reply($replyToken, [support_choices('พบปัญหากับแอปไหนคะ', $supportApps)]);
  continue;
}
if ($userId !== '' && is_array($st = support_get($userId))) {
  $step = (int)($st['step'] ?? 0);
  $isCommand = in_array($textUpper, ['เมนู', 'MENU', 'เลขบัญชี', 'บัญชีธนาคาร', 'สั่งซื้อสินค้า', 'สินค้าอื่น', 'สินค้าอื่นๆ'], true)
    || isset(catalog()[$textUpper]) || find_by_code($textUpper) !== null;
  $done = false;
  if ($isCommand || time() - (int)($st['ts'] ?? 0) >= 21600) {
    support_clear($userId); // ลูกค้าไปทำอย่างอื่นแล้ว
  } elseif ($step === 1) {
    $app = array_search($textIn, $supportApps, true);
    if ($app === false) $app = $textIn;
    support_set($userId, ['step' => 2, 'app' => $app, 'issue' => '']);
    $symptoms = [
      'Netflix' => ['เข้าใช้งานไม่ได้', 'รหัสผ่านไม่ถูกต้อง', 'ถูกเด้งออกจากระบบ', 'จอชน / ดูไม่ได้', 'ดูบนทีวีไม่ได้'],
      'YouTube Premium' => ['Premium หาย', 'เข้ากลุ่มครอบครัวไม่ได้', 'ยังมีโฆษณา', 'เข้าบัญชีไม่ได้'],
    ][$app] ?? null;
    if ($symptoms === null) {
      line_reply($replyToken, [support_choices('พิมพ์ชื่อแอปและอาการที่เจอได้เลยค่ะ', [], "แอป: \nอาการ: ")]);
    } else {
      $choices = array_combine($symptoms, $symptoms);
      $choices['อื่นๆ'] = 'อาการอื่นๆ';
      line_reply($replyToken, [support_choices($app . ' มีอาการแบบไหนคะ', $choices)]);
    }
    continue;
  } elseif ($step === 2 || $step === 4) {
    if ($textIn === 'อาการอื่นๆ') {
      line_reply($replyToken, [support_choices('พิมพ์อาการที่เจอได้เลยค่ะ', [], 'อาการ: ')]);
      continue;
    }
    $confirmed = $step === 4 && $textIn === 'ยืนยันการแจ้งปัญหา';
    $tapped = in_array($textIn, ['เข้าใช้งานไม่ได้', 'รหัสผ่านไม่ถูกต้อง', 'ถูกเด้งออกจากระบบ', 'จอชน / ดูไม่ได้', 'ดูบนทีวีไม่ได้',
      'Premium หาย', 'เข้ากลุ่มครอบครัวไม่ได้', 'ยังมีโฆษณา', 'เข้าบัญชีไม่ได้'], true);
    if (!$confirmed) $st['issue'] = $textIn;
    if (!$confirmed && !$tapped) { // ข้อความที่พิมพ์เอง ให้ยืนยันก่อน
      $st['step'] = 4;
      support_set($userId, $st);
      line_reply($replyToken, [support_choices(($st['app'] === 'แอปอื่นๆ' ? '' : "แอป: {$st['app']}\n") . "{$textIn}\n\nถูกต้องไหมคะ (ถ้าจะแก้ พิมพ์ใหม่ได้เลย)", ['ยืนยันการแจ้งปัญหา' => 'ยืนยันการแจ้งปัญหา'])]);
      continue;
    }
    if (support_photo_recent($userId)) {
      $done = true;
    } else {
      $st['step'] = 3;
      support_set($userId, $st);
      line_reply($replyToken, [support_choices('ส่งภาพหน้าจอที่มีปัญหาได้เลยค่ะ', ['ส่งรูปไปแล้ว' => 'ส่งรูปไปแล้ว'])]);
      continue;
    }
  } elseif ($step === 3) {
    if ($textIn === 'ส่งรูปไปแล้ว') {
      $done = true;
    } else {
      line_reply($replyToken, [support_choices('รอภาพหน้าจออยู่ค่ะ', ['ส่งรูปไปแล้ว' => 'ส่งรูปไปแล้ว'])]);
      continue;
    }
  }
  if ($done) {
    support_clear($userId);
    line_reply($replyToken, [support_done_message((string)$st['app'], (string)$st['issue'])]);
    continue;
  }
}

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

    $items = pending_order_items($order);
    $productLine = implode("\n", cart_product_lines($items));
    $price = cart_total($items);

    $contents = ($method === 'wallet')
      ? flex_invoice_truewallet($productLine, $price)
      : flex_invoice_promptpay($productLine, $price);
    $original = cart_original_total($items);
    if ($original > $price) { // แทรกข้อความโปรต่อจากบรรทัดราคารวม
      $contents = promo_insert_invoice($contents, promo_invoice_box($original, $price), $price);
    }

    line_reply($replyToken, [
      ['type' => 'flex', 'altText' => 'ใบเสนอราคา', 'contents' => $contents],
    ]);

    // หลังส่งใบชำระเงินแล้ว จึงเปิดให้ตรวจรูป QR ของลูกค้าคนนี้
    awaiting_slip_set($userId, $method, $items);

    // ล้างตะกร้าตามพฤติกรรมเดิม เพื่อไม่ให้กระทบการเริ่มออเดอร์ใหม่
    pending_order_clear($userId);
    continue;
  }

  // ===== ตะกร้าสินค้า: เลือกเพิ่ม / สรุปคำสั่งซื้อ / ยกเลิกรายการสินค้า =====
  if ($textIn === 'เลือกสินค้าอื่นเพิ่มเติม') {
    if ($userId === '' || !pending_order_get($userId)) {
      line_reply($replyToken, [['type' => 'text', 'text' => 'ยังไม่พบรายการในตะกร้าค่ะ กรุณาเลือกรหัสสินค้าก่อน']]);
      continue;
    }
    $order = pending_order_get($userId);
    $order['stage'] = 'adding';
    $order['ts'] = time();
    pending_order_set($userId, $order);
    line_reply($replyToken, [
      ['type' => 'flex', 'altText' => 'เลือกสินค้าเพิ่มเติม', 'contents' => flex_main_menu()],
    ]);
    continue;
  }

  if ($textIn === 'สรุปคำสั่งซื้อ') {
    $order = $userId !== '' ? pending_order_get($userId) : null;
    if (!$order || count(pending_order_items($order)) === 0) {
      line_reply($replyToken, [['type' => 'text', 'text' => 'ยังไม่พบรายการในตะกร้าค่ะ กรุณาเลือกรหัสสินค้าก่อน']]);
      continue;
    }
    $order['stage'] = 'payment';
    $order['ts'] = time();
    pending_order_set($userId, $order);
    line_reply($replyToken, [
      ['type' => 'flex', 'altText' => 'เลือกช่องทางชำระเงิน', 'contents' => flex_payment_options($order)],
    ]);
    continue;
  }

  // ===== ยกเลิกรายการสินค้า (เคลียร์ตะกร้าและเริ่มใหม่) =====
  if ($textIn === 'ยกเลิกรายการสินค้า') {
    if ($userId !== '') {
      $order = pending_order_get($userId);
      if ($order && count(pending_order_items($order)) > 0) {
        // ดึงรายการเก่ามาแสดงให้ลูกค้าดูก่อนว่ายกเลิกอะไรไปบ้าง
        $items = pending_order_items($order);
        $summary = implode("\n", cart_product_lines($items));
        
        // สั่งล้างตะกร้า
        pending_order_clear($userId);
        
        // ส่งข้อความแจ้งยกเลิก และส่งเมนูให้เริ่มทำรายการใหม่
        line_reply($replyToken, [
          [
            'type' => 'text', 
            'text' => "รายการสินค้าที่คุณเคยกดไว้:\n" . $summary . "\n\n❌ ถูกยกเลิกเรียบร้อยแล้ว\nกรุณาทำรายการสั่งซื้อใหม่อีกครั้งค่ะ"
          ],
          ['type' => 'flex', 'altText' => 'เมนูสินค้า', 'contents' => flex_main_menu()]
        ]);
      } else {
        line_reply($replyToken, [['type' => 'text', 'text' => 'ไม่มีรายการสินค้าค้างในระบบค่ะ สามารถเลือกสินค้าใหม่ได้เลย']]);
      }
    }
    continue;
  }

  // A) เมนูหลัก
  if ($textIn === 'เมนู' || $textUpper === 'MENU') {
    line_reply($replyToken, [
      ['type' => 'flex', 'altText' => 'เมนูสินค้า', 'contents' => flex_main_menu()],
    ]);
    continue;
  }

  // B) เลือกหมวดหลัก: ใช้รายการและหน้าตาเดิม พร้อม fallback เมื่อรูปภายนอกถูก LINE ปฏิเสธ
  $cats = catalog();
  if (isset($cats[$textUpper])) {
    $flex = flex_product($textUpper);
    if ($flex) {
      $replyStatus = line_reply($replyToken, [
        ['type' => 'flex', 'altText' => 'รายการแพ็กเกจ', 'contents' => $flex],
      ]);
      if ($replyStatus === 400) {
        // Hero images from other sites may be blocked/expired. Preserve all buttons,
        // prices, colors and group structure; only drop the hero if the first reply failed.
        $fallback = $flex;
        foreach ($fallback['contents'] as &$bubble) {
          unset($bubble['hero']);
        }
        unset($bubble);
        $retryStatus = line_reply($replyToken, [
          ['type' => 'flex', 'altText' => 'รายการแพ็กเกจ', 'contents' => $fallback],
        ]);
        if ($retryStatus === 400) {
          // Plain text is a last-resort escape hatch rather than silently ignoring a category.
          $lines = [$cats[$textUpper]['title'] . ' - รายการแพ็กเกจ'];
          foreach ($cats[$textUpper]['groups'] as $group) {
            $lines[] = $group['name'];
            foreach ($group['items'] as $item) {
              $lines[] = $item['code'] . ' ' . $item['label'] . ' ' . (int)$item['price'] . ' บาท';
            }
          }
          $lines[] = 'พิมพ์รหัสสินค้าที่ต้องการเพื่อสั่งซื้อได้เลยค่ะ';
          line_reply($replyToken, [['type' => 'text', 'text' => implode("\n", $lines)]]);
        }
      }
    }
    continue;
  }

  // C) สินค้าอื่น
  if ($textIn === 'สินค้าอื่น' || $textIn === 'อื่นๆ' || $textUpper === 'OTHER') {
    line_reply($replyToken, flex_other_products_menu());
    continue;
  }


  // C.1) สินค้าเพิ่มเติม: เลือกสินค้า (VIU / PRIME / YOUKU / YOUTUBE)
  if ($textUpper === 'VIU') {
    line_reply($replyToken, [ promo_card(flex_viu_options()) ]);
    continue;
  }
  if ($textUpper === 'PRIME' || $textUpper === 'PRIMEVIDEO' || $textUpper === 'PRIME VIDEO') {
    line_reply($replyToken, [ promo_card(flex_prime_options()) ]);
    continue;
  }
  if ($textUpper === 'YOUKU') {
    line_reply($replyToken, [ promo_card(flex_youku_options()) ]);
    continue;
  }
  if ($textUpper === 'YOUTUBE' || $textUpper === 'YOUTUBE PREMIUM' || $textUpper === 'YTPREMIUM') {
    line_reply($replyToken, [ promo_card(flex_youtube_options()) ]);
    continue;
  }

  // C.2) รายการจากเมนูสินค้าอื่น (ปุ่มส่งชื่อแพ็กเกจและราคา)
  $otherItem = find_other_product_selection($textIn);
  if ($otherItem !== null) {
    if ($userId === '') {
      line_reply($replyToken, [['type' => 'text', 'text' => 'ระบบไม่พบ userId กรุณาลองใหม่ในแชทส่วนตัวค่ะ']]);
      continue;
    }
    $existing = pending_order_get($userId);
    $isAdding = is_array($existing) && (($existing['stage'] ?? '') === 'adding');
    $order = pending_order_add_item($userId, $otherItem);
    line_reply($replyToken, [[
      'type' => 'flex',
      'altText' => $isAdding ? 'เลือกช่องทางชำระเงิน' : 'เลือกสินค้าเพิ่มเติมหรือสรุปคำสั่งซื้อ',
      'contents' => $isAdding ? flex_payment_options($order) : flex_continue_shopping($order),
    ]]);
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
      $existing = pending_order_get($userId);
      $isAdding = is_array($existing) && (($existing['stage'] ?? '') === 'adding');
      $order = pending_order_add_item($userId, order_item_from_found($found));

      if ($isAdding) {
        // เลือกสินค้าเพิ่มเสร็จแล้ว: รวมยอดและเข้าสู่ช่องทางชำระเงินทันที
        line_reply($replyToken, [
          ['type' => 'flex', 'altText' => 'เลือกช่องทางชำระเงิน', 'contents' => flex_payment_options($order)],
        ]);
      } else {
        // สินค้าชิ้นแรก: ถามก่อนว่าต้องการเลือกสินค้าเพิ่มหรือไม่
        line_reply($replyToken, [
          ['type' => 'flex', 'altText' => 'เลือกสินค้าเพิ่มเติมหรือสรุปคำสั่งซื้อ', 'contents' => flex_continue_shopping($order)],
        ]);
      }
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

  // E) ข้อความเรื่องการโอน: ดูความหมาย ไม่ใช่แค่มีคำว่า "โอน"
  $transfer = transfer_intent($textIn);
  if ($transfer === 'howto') { // ถามช่องทางโอน -> ส่งการ์ดเลขบัญชี
    line_reply($replyToken, [
      ['type' => 'flex', 'altText' => 'ข้อมูลบัญชีธนาคาร กรุงไทย 5340706621', 'contents' => flex_bank_account()],
    ]);
    continue;
  }
  if ($transfer === 'done') { // แจ้งว่าโอนแล้ว -> ขอสลิป
    line_reply($replyToken, [
      ['type' => 'text', 'text' => 'ส่งสลิปยืนยันด้วยนะคะหากส่งเเล้ว
รอดำเนินการนะคะ งดเร่งทีมงานตอบตามคิว'],
    ]);
    continue;
  }

  // ไม่เข้าใจ -> ไม่ส่งซ้ำๆ (กันสแปม)
  // ถ้าต้องการให้ตอบกลับ ให้ปลดคอมเมนต์ด้านล่าง
  // line_reply($replyToken, [['type' => 'text', 'text' => 'พิมพ์ "เมนู" เพื่อดูรายการสินค้า หรือพิมพ์รหัส (เช่น NF1) ได้เลยค่ะ']]);
}


echo 'OK';
