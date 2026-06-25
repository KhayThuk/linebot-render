<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Bangkok');

/* =========================
   1) CONFIG
   ========================= */
const CHANNEL_SECRET = 'e199ef9743b63f115ec71b13cac7d26d';
const CHANNEL_ACCESS_TOKEN = 'e5OY4stR82I+KRN4o3UbQVPrrCX4sEKoGAo1eLGQvGzaX4ddDlmNr6b/ip7FbjwE9wJn/EC69WqYiqhSKghNxNY8GMSdE0byZBf3ITivOIpf8oOg8s7PK4iiJMkAqt9fNMlvrVeMJygnRJ4GJgRlOQdB04t89/1O/w1cDnyilFU=';

const STATIC_QR_IMAGE_URL = 'https://manager.line-scdn.net/0hqi1I6-1WLkYMMD-ClSVREV11ICt7HjcOYg1gZVVrCzZydhZTYgo8I0FVBHZJSAJbUTAgZlZCG3dAaRVMZTNgaUJ7EDBzZjRTTAozIFdFADBaXDMYTCY';
const BANK_QR_IMAGE_URL   = 'https://img2.pic.in.th/line_oa_chat_260209_224718.jpg';
const WALLET_QR_IMAGE_URL = 'https://img2.pic.in.th/line_oa_chat_260212_193657.jpg';

const STORE_ACCOUNT_NAME     = 'นาย ธีรติกรณ์ ชุนรัตน';
const STORE_BANK_ACCOUNT_NO  = '5340706621';
const STORE_BANK_NAME        = 'กรุงไทย';
const STORE_WALLET_NO        = '0801852952';

// SlipOK Config
const SLIPOK_API_URL = 'https://api.slipok.com/api/line/apikey/69730';
const SLIPOK_KEY     = 'SLIPOKL8RKGYN';

const BANK_TEXT = "ช่องทางการชำระเงิน\n5340706621 กรุงไทย\n1231634823 กสิกรไทย\n0801852952 วอเลต\nชื่อบัญชี ธีรติกรณ์ ชุนรัตน\n";
const VERIFY_SIGNATURE = true;

/* =========================
   2) UTIL FUNCTIONS
   ========================= */
function log_debug(string $msg): void {
  $file = __DIR__ . '/debug.log';
  $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
  @file_put_contents($file, $line, FILE_APPEND);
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
  curl_exec($ch);
  curl_close($ch);
}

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
  return $data[$userId] ?? null;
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
  $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  return ($http < 300 && $bin !== false) ? (string)$bin : null;
}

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
    if (cmd_exists('zbarimg')) {
      $isWin = (stripos(PHP_OS_FAMILY, 'Windows') !== false);
      $redir = $isWin ? " 2>NUL" : " 2>/dev/null";
      $cmd = 'zbarimg -q --raw ' . escapeshellarg($tmp) . $redir;
      $out = @shell_exec($cmd);
      if (is_string($out)) {
        foreach (preg_split('/\r\n|\r|\n/', trim($out)) as $line) {
          if (trim($line) !== '') $decoded[] = trim($line);
        }
      }
    } else {
      if (function_exists('curl_init') && class_exists('CURLFile')) {
        $ch = curl_init('https://api.qrserver.com/v1/read-qr-code/');
        curl_setopt_array($ch, [
          CURLOPT_POST => true,
          CURLOPT_RETURNTRANSFER => true,
          CURLOPT_TIMEOUT => 12,
          CURLOPT_POSTFIELDS => ['file' => new CURLFile($tmp)],
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);
        $j = json_decode((string)$resp, true);
        if (is_array($j)) {
          foreach ($j as $item) {
            foreach ($item['symbol'] ?? [] as $s) {
              if (isset($s['data']) && trim($s['data']) !== '') $decoded[] = trim($s['data']);
            }
          }
        }
      }
    }
  } finally {
    @unlink($tmp);
  }
  return array_values(array_unique(array_filter($decoded)));
}

function image_has_qr(string $bytes): bool {
  return count(qr_decode_bytes($bytes)) > 0;
}

function slipok_check_slip_bytes(string $bytes): ?string {
  $tmp = tempnam(sys_get_temp_dir(), 'slip_') . '.jpg';
  @file_put_contents($tmp, $bytes);

  $ch = curl_init(SLIPOK_API_URL);
  curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['x-authorization: ' . SLIPOK_KEY],
    CURLOPT_POSTFIELDS => ['files' => new CURLFile($tmp, 'image/jpeg', 'slip.jpg'), 'log' => 'true'],
    CURLOPT_TIMEOUT => 25,
  ]);
  $resp = curl_exec($ch);
  curl_close($ch);
  @unlink($tmp);

  $j = json_decode((string)$resp, true);
  if (isset($j['success']) && $j['success'] === true && isset($j['data']['success']) && $j['data']['success'] === true) {
    $data = $j['data'];
    $amt = $data['amount'] ?? '-';
    $sender = $data['sender']['displayName'] ?? $data['sender']['name'] ?? '-';
    $receiver = $data['receiver']['displayName'] ?? $data['receiver']['name'] ?? '-';
    $date = $data['transDate'] ?? '';
    $time = $data['transTime'] ?? '';
    
    return "✅ ตรวจสอบสลิปสำเร็จ\nยอดเงิน: {$amt} บาท\nผู้โอน: {$sender}\nผู้รับ: {$receiver}\nเวลา: {$date} {$time}";
  }
  return null;
}

/* =========================
   3) DATA STORAGE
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
  $order['ts'] = time();
  $data[$userId] = $order;
  @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

function pending_order_get(string $userId): ?array {
  if ($userId === '') return null;
  $path = pending_order_store_path();
  if (!is_file($path)) return null;
  $data = json_decode((string)@file_get_contents($path), true);
  return $data[$userId] ?? null;
}

function pending_order_clear(string $userId): void {
  if ($userId === '') return;
  $path = pending_order_store_path();
  if (!is_file($path)) return;
  $data = json_decode((string)@file_get_contents($path), true);
  if (isset($data[$userId])) {
    unset($data[$userId]);
    @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
  }
}

/* =========================
   4) CATALOG & FLEX MESSAGES
   ========================= */
function catalog(): array {
  return [
    'NETFLIX' => [
      'title' => 'NETFLIX', 'subtitle' => "ราคา Netflix 4K จอส่วนตัว\n(แอคหาร5 พร้อมกันได้4)",
      'image' => 'https://platform.theverge.com/wp-content/uploads/sites/2/chorus/uploads/chorus_asset/file/15844974/netflixlogo.0.0.1466448626.png?quality=90&strip=all&crop=1.2535702951444%2C0%2C97.492859409711%2C100&w=2400',
      'groups' => [
        ['name' => 'มือถือ iPad คอม🍁 แอค5จอพร้อมกัน4จอ', 'items' => [['code' => 'NF1', 'label' => '7วัน 49฿', 'price' => 49], ['code' => 'NF2', 'label' => '30วัน 129฿', 'price' => 129]]],
        ['name' => 'ทีวีและอุปกรณ์ต่างๆ แอค5จอพร้อมกัน4จอ', 'items' => [['code' => 'NF3', 'label' => '7วัน 69฿', 'price' => 69], ['code' => 'NF4', 'label' => '30วัน 199฿', 'price' => 199]]],
        ['name' => 'จอเสริมส่วนตัวไม่ชนไม่หารกับใคร', 'items' => [['code' => 'NF5', 'label' => '7วัน 99฿', 'price' => 99], ['code' => 'NF6', 'label' => '30วัน 210฿', 'price' => 210]]]
      ]
    ],
    'IQIYI' => [
      'title' => 'IQIYI', 'subtitle' => 'ราคา IQIYI🥑🥑',
      'image' => 'https://images-eds-ssl.xboxlive.com/image?url=4rt9.lXDC4H_93laV1_eHHFT949fUipzkiFOBH3fAiZZUCdYojwUyX2aTonS1aIwMrx6NUIsHfUHSLzjGJFxxtKW9JBQRXmiF9WwKoKZOyNbW1zhs1E97.OjVVvkkLXDMh9DjA2zTL7C9CrVFcZA61gJTRQOpqe8QQ4mpHEJCPU-&format=source',
      'groups' => [['name' => 'แพ็กเกจ', 'items' => [['code' => 'IQ1', 'label' => '30วัน 49฿ ชน', 'price' => 49], ['code' => 'IQ2', 'label' => '30วัน 79฿ ไม่ชน', 'price' => 79], ['code' => 'IQ3', 'label' => '30วัน 110฿ ยกแอค', 'price' => 110]]]]
    ],
    'DISNEY' => [
      'title' => 'Disney+🍒🍒', 'subtitle' => 'รับเคลมกดใหม่ฟรีหากหลุดต้องมีหลักฐาน',
      'image' => 'https://storage.googleapis.com/techsauce-prod/uploads/2018/11/Disney-Logo-700x464.jpg',
      'groups' => [
        ['name' => 'ราคา Disney+ 1 วัน', 'items' => [['code' => 'DS1', 'label' => '1วัน 39฿ ไม่ชน', 'price' => 39]]],
        ['name' => 'ราคา Disney+ 7 วัน', 'items' => [['code' => 'DS2', 'label' => '7วัน 69฿ จอชน', 'price' => 69], ['code' => 'DS3', 'label' => '7วัน 79฿ ไม่ชน', 'price' => 79]]],
        ['name' => 'ราคา Disney+ 30 วัน', 'items' => [['code' => 'DS4', 'label' => '30วัน 149฿ ไม่ชน', 'price' => 149], ['code' => 'DS5', 'label' => '30วัน 139฿ จอชน', 'price' => 139]]]
      ]
    ],
    'WETV' => [
      'title' => 'WETV🍇', 'subtitle' => 'ราคา WETV🍇',
      'image' => 'https://s.isanook.com/hi/0/ud/317/1589347/file.jpg',
      'groups' => [['name' => 'แพ็กเกจ', 'items' => [['code' => 'WE1', 'label' => '30วัน 49฿ ชน', 'price' => 49], ['code' => 'WE2', 'label' => '30วัน 79฿ ไม่ชน', 'price' => 79], ['code' => 'WE3', 'label' => '30วัน 110฿ ยกแอค', 'price' => 110], ['code' => 'WE4', 'label' => '90วัน 99฿ หาร4ชน', 'price' => 99]]]]
    ],
    'HBOMAX' => [
      'title' => 'HBO MAX 🥦', 'subtitle' => 'เลือกความชัดได้',
      'image' => 'https://www.thumbsup.in.th/wp-content/uploads/2022/01/262427743_1364470070705092_4038507446999668489_n.png',
      'groups' => [
        ['name' => 'FULL HD🍍', 'items' => [['code' => 'HB1', 'label' => '30วัน 89฿ จอชน', 'price' => 89], ['code' => 'HB2', 'label' => '30วัน 119฿ ไม่ชน', 'price' => 119]]],
        ['name' => '4K', 'items' => [['code' => 'HB3', 'label' => '30วัน 139฿ จอชน', 'price' => 139], ['code' => 'HB4', 'label' => '30วัน 149฿ ไม่ชน', 'price' => 149]]]
      ]
    ]
  ];
}

function find_by_code(string $code): ?array {
  $code = strtoupper(trim($code));
  foreach (catalog() as $productKey => $p) {
    foreach ($p['groups'] as $g) {
      foreach ($g['items'] as $item) {
        if ($item['code'] === $code) {
          return ['productKey' => $productKey, 'productTitle' => $p['title'], 'groupName' => $g['name'], 'item' => $item];
        }
      }
    }
  }
  return null;
}

function flex_main_menu(): array {
  $buttons = [];
  foreach (catalog() as $key => $p) {
    $buttons[] = ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => $p['title'], 'text' => $key]];
  }
  $buttons[] = ['type' => 'button', 'style' => 'secondary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => 'สินค้าอื่นๆ', 'text' => 'สินค้าอื่น']];
  return [
    'type' => 'bubble',
    'hero' => ['type' => 'image', 'url' => 'https://zeroth-bronze-le9xjnni1y.edgeone.app/W8efnuvhJIiq85FTEW9qb-3CpBKDRyZHdflKnc0e8OW0TomUZmTHrOgsDDRf4LULxFBN0QByXfT68gvNrQ45ugnpn7aLhnG24okrREelbMXfTKnnrHmtD7y8AB4IzQWykCPUNF5rJUTpUxwFl42Qjw==.jpg', 'size' => 'full', 'aspectRatio' => '16:9', 'aspectMode' => 'cover'],
    'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'md', 'contents' => array_merge([['type' => 'text', 'text' => 'เมนูสินค้า', 'weight' => 'bold', 'size' => 'xl'], ['type' => 'text', 'text' => 'กดเลือกหมวด หรือพิมพ์รหัสสินค้า (เช่น NF1, DS4)', 'size' => 'sm', 'wrap' => true, 'color' => '#666666']], $buttons)]
  ];
}

function flex_welcome_menu(): array {
  return [
    'type' => 'bubble', 'size' => 'mega',
    'styles' => ['body' => ['backgroundColor' => '#FFF7E6'], 'footer' => ['backgroundColor' => '#FFF7E6']],
    'body' => [
      'type' => 'box', 'layout' => 'vertical', 'spacing' => 'md',
      'contents' => [
        ['type' => 'text', 'text' => 'ยินดีต้อนรับ 👋 เลือกเมนูด้านล่างได้เลย', 'size' => 'md', 'align' => 'center', 'wrap' => true, 'color' => '#6B5B4D'],
        ['type' => 'separator', 'margin' => 'md', 'color' => '#E8DCC8'],
        [
          'type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'margin' => 'md',
          'contents' => [
            ['type' => 'button', 'style' => 'primary', 'color' => '#F2C94C', 'action' => ['type' => 'message', 'label' => 'สั่งซื้อสินค้า', 'text' => 'เมนู']],
            ['type' => 'button', 'style' => 'secondary', 'action' => ['type' => 'message', 'label' => 'วิธีการสมัคร / วิธีสั่งซื้อ', 'text' => 'วิธีการสมัคร']],
            ['type' => 'button', 'style' => 'secondary', 'action' => ['type' => 'message', 'label' => 'แจ้งปัญหาการใช้งาน', 'text' => 'แจ้งปัญหา']]
          ]
        ]
      ]
    ]
  ];
}

function flex_other_products_menu(): array {
  $items = [
    ['title' => 'VIU', 'image' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/3/3b/Viu_logo.svg/512px-Viu_logo.svg.png', 'text' => 'VIU'],
    ['title' => 'Prime Video', 'image' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/1/11/Amazon_Prime_Video_logo.svg/512px-Amazon_Prime_Video_logo.svg.png', 'text' => 'PRIME'],
    ['title' => 'YOUKU', 'image' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/3/3e/Youku_logo.svg/512px-Youku_logo.svg.png', 'text' => 'YOUKU'],
    ['title' => 'YOUTUBE', 'image' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/b/b8/YouTube_Logo_2017.svg/512px-YouTube_Logo_2017.svg.png', 'text' => 'YOUTUBE']
  ];
  $bubbles = [];
  foreach ($items as $it) {
    $bubbles[] = [
      'type' => 'bubble', 'size' => 'mega',
      'hero' => ['type' => 'image', 'url' => $it['image'], 'size' => 'full', 'aspectRatio' => '16:9', 'aspectMode' => 'fit', 'backgroundColor' => '#FFFFFF'],
      'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'contents' => [['type' => 'text', 'text' => $it['title'], 'weight' => 'bold', 'size' => 'xl', 'align' => 'center'], ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => 'ดูตัวเลือกสินค้า', 'text' => $it['text']]]]]
    ];
  }
  return ['type' => 'flex', 'altText' => 'สินค้าเพิ่มเติม', 'contents' => ['type' => 'carousel', 'contents' => $bubbles]];
}

function flex_viu_options(): array {
  return ['type' => 'flex', 'altText' => 'VIU', 'contents' => ['type' => 'bubble', 'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'contents' => [['type' => 'text', 'text' => 'VIU แพ็กเกจ', 'weight' => 'bold'], ['type' => 'button', 'style' => 'primary', 'action' => ['type' => 'message', 'label' => '30 วัน 39.-', 'text' => 'VIU 30วัน 39']]]]]];
}
function flex_prime_options(): array {
  return ['type' => 'flex', 'altText' => 'PRIME', 'contents' => ['type' => 'bubble', 'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'contents' => [['type' => 'text', 'text' => 'PRIME แพ็กเกจ', 'weight' => 'bold'], ['type' => 'button', 'style' => 'primary', 'action' => ['type' => 'message', 'label' => '30 วัน 79.-', 'text' => 'PRIME 30วัน 79']]]]]];
}
function flex_youku_options(): array {
  return ['type' => 'flex', 'altText' => 'YOUKU', 'contents' => ['type' => 'bubble', 'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'contents' => [['type' => 'text', 'text' => 'YOUKU แพ็กเกจ', 'weight' => 'bold'], ['type' => 'button', 'style' => 'primary', 'action' => ['type' => 'message', 'label' => '30 วัน 49.-', 'text' => 'YOUKU 30วัน 49']]]]]];
}
function flex_youtube_options(): array {
  return ['type' => 'flex', 'altText' => 'YOUTUBE', 'contents' => ['type' => 'bubble', 'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'contents' => [['type' => 'text', 'text' => 'YOUTUBE แพ็กเกจ', 'weight' => 'bold'], ['type' => 'button', 'style' => 'primary', 'action' => ['type' => 'message', 'label' => '1 เดือน 129.-', 'text' => 'YOUTUBE 1เดือน 129']]]]]];
}

function flex_product(string $productKey): ?array {
  $cats = catalog();
  if (!isset($cats[$productKey])) return null;
  $p = $cats[$productKey];
  $bubbles = [];
  foreach ($p['groups'] as $g) {
    $contents = [['type' => 'text', 'text' => $p['title'], 'weight' => 'bold', 'size' => 'lg'], ['type' => 'text', 'text' => $g['name'], 'size' => 'sm', 'color' => '#666666'], ['type' => 'separator', 'margin' => 'md']];
    foreach ($g['items'] as $it) {
      $contents[] = ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => $it['code'] . ' ' . $it['label'], 'text' => $it['code']]];
    }
    $bubbles[] = ['type' => 'bubble', 'hero' => ['type' => 'image', 'url' => $p['image'], 'size' => 'full', 'aspectRatio' => '16:9', 'aspectMode' => 'cover'], 'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'md', 'contents' => $contents]];
  }
  return ['type' => 'carousel', 'contents' => $bubbles];
}

function flex_payment_options(): array {
  return [
    'type' => 'carousel',
    'contents' => [
      ['type' => 'bubble', 'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'md', 'contents' => [['type' => 'text', 'text' => 'PromptPay', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center'], ['type' => 'button', 'style' => 'primary', 'action' => ['type' => 'message', 'label' => 'ชำระผ่าน พร้อมเพย์', 'text' => 'ชำระผ่าน พร้อมเพย์']]]]],
      ['type' => 'bubble', 'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'md', 'contents' => [['type' => 'text', 'text' => 'TrueMoney', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center'], ['type' => 'button', 'style' => 'primary', 'action' => ['type' => 'message', 'label' => 'ชำระผ่าน TrueWallet', 'text' => 'ชำระผ่าน TrueWallet']]]]]
    ]
  ];
}

function flex_invoice_promptpay(string $productLine, int $price): array {
  return ['type' => 'bubble', 'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'contents' => [['type' => 'text', 'text' => '📋 ใบรายการสินค้า', 'weight' => 'bold'], ['type' => 'text', 'text' => "🛒 สินค้า: {$productLine}"], ['type' => 'text', 'text' => "ราคารวม: {$price} บาท"], ['type' => 'image', 'url' => BANK_QR_IMAGE_URL, 'size' => 'xl'], ['type' => 'text', 'text' => 'เลขบัญชี : ' . STORE_BANK_ACCOUNT_NO . ' ' . STORE_BANK_NAME, 'align' => 'center', 'weight' => 'bold']]], 'footer' => ['type' => 'box', 'layout' => 'vertical', 'contents' => [['type' => 'button', 'style' => 'primary', 'action' => ['type' => 'clipboard', 'label' => 'คัดลอกเลขบัญชี', 'clipboardText' => STORE_BANK_ACCOUNT_NO]]]]];
}

function flex_invoice_truewallet(string $productLine, int $price): array {
  return ['type' => 'bubble', 'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'contents' => [['type' => 'text', 'text' => '📋 ใบรายการสินค้า', 'weight' => 'bold'], ['type' => 'text', 'text' => "🛒 สินค้า: {$productLine}"], ['type' => 'text', 'text' => "ราคารวม: {$price} บาท"], ['type' => 'image', 'url' => WALLET_QR_IMAGE_URL, 'size' => 'xl'], ['type' => 'text', 'text' => 'เลขวอเลต : ' . STORE_WALLET_NO, 'align' => 'center', 'weight' => 'bold']]], 'footer' => ['type' => 'box', 'layout' => 'vertical', 'contents' => [['type' => 'button', 'style' => 'primary', 'action' => ['type' => 'clipboard', 'label' => 'คัดลอกวอเลต', 'clipboardText' => STORE_WALLET_NO]]]]];
}

/* =========================
   5) WEBHOOK ENTRY
   ========================= */
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  echo 'OK'; exit;
}

$body = file_get_contents('php://input') ?: '';
$signature = $_SERVER['HTTP_X_LINE_SIGNATURE'] ?? '';

if (VERIFY_SIGNATURE) {
  $hash = base64_encode(hash_hmac('sha256', $body, CHANNEL_SECRET, true));
  if (!hash_equals($hash, $signature)) {
    http_response_code(400); echo 'Bad signature'; exit;
  }
}

$data = json_decode($body, true);
$events = $data['events'] ?? [];
if (!is_array($events) || count($events) === 0) {
  echo 'OK'; exit;
}

header('Content-Type: text/plain; charset=utf-8');
echo 'OK';
if (function_exists('fastcgi_finish_request')) {
  @fastcgi_finish_request();
}
@ignore_user_abort(true);

foreach ($events as $event) {
  $type = $event['type'] ?? '';
  $userId = $event['source']['userId'] ?? '';
  $replyToken = $event['replyToken'] ?? '';

  if ($type === 'message') {
    $msgType = $event['message']['type'] ?? '';
    $messageId  = $event['message']['id'] ?? '';

    // ==========================================
    // CASE: ลูกค้าส่งรูปภาพ
    // ==========================================
    if ($msgType === 'image' && $replyToken !== '') {
      $bytes = ($messageId !== '') ? line_get_message_content($messageId) : null;
      if ($bytes === null) continue;

      // ตรวจสอบโหมดแจ้งปัญหา
      if ($userId !== '') {
        $st = support_get($userId);
        if (is_array($st) && (int)($st['step'] ?? 0) === 3) {
          support_clear($userId);
          line_reply($replyToken, [['type' => 'text', 'text' => '✅ ได้รับภาพหน้าจอแล้ว ทีมงานจะตรวจสอบและตอบกลับในแชทนี้ค่ะ งดเร่งตอบตามคิวค่ะ']]);
          continue;
        }
      }

      // --- เพิ่มการเช็คสลิปด้วย SlipOK ตรงนี้ตามเงื่อนไขหลักที่สั่ง ---
      $slipResultText = slipok_check_slip_bytes($bytes);
      if ($slipResultText !== null) {
        line_reply($replyToken, [
          ['type' => 'text', 'text' => $slipResultText],
          [
            'type' => 'flex', 'altText' => 'รับออเดอร์เรียบร้อย',
            'contents' => [
              'type' => 'bubble', 'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'contents' => [
                ['type' => 'text', 'text' => '✅ ระบบรับรายการเรียบร้อยเเละเเจ้งไปยังแอดมินแล้วค่ะ งดเร่ง', 'wrap' => true],
                ['type' => 'text', 'text' => 'เวลาทำการ: 10.00 – 00.00 น.', 'size' => 'sm', 'color' => '#888888']
              ]]
            ]
          ]
        ]);
        continue;
      }

      // รูปทั่วไปไม่ตอบ / ตอบเฉพาะรูปที่มี QR (กันเหนียวหากไม่ผ่าน SlipOK แต่อยากแจ้งเตือนปกติ)
      if (image_has_qr($bytes)) {
        line_reply($replyToken, [
          ['type' => 'flex', 'altText' => 'ใบยืนยันคำสั่งซื้อ', 'contents' => [
            'type' => 'bubble', 'body' => ['type' => 'box', 'layout' => 'vertical', 'contents' => [
              ['type' => 'text', 'text' => '✅ รับหลักฐานการชำระเงินแล้ว ระบบกำลังส่งต่อให้แอดมินตรวจสอบค่ะ งดเร่งนะคะ']
            ]]
          ]]
        ]);
      }
      continue;
    }

    // ==========================================
    // CASE: ข้อความตัวอักษร
    // ==========================================
    if ($msgType === 'text') {
      $textIn = trim((string)($event['message']['text'] ?? ''));
      if ($textIn === '') continue;
      $textUpper = strtoupper($textIn);

      if ($textIn === 'โปรไฟล์' || $textUpper === 'PROFILE' || $textIn === 'เมนู' || $textUpper === 'MENU') {
        line_reply($replyToken, [['type' => 'flex', 'altText' => 'เมนูสินค้า', 'contents' => flex_main_menu()]]);
        continue;
      }
      if ($textIn === 'วิธีการสมัคร' || $textUpper === 'HOWTO') {
        line_reply($replyToken, [['type' => 'text', 'text' => "วิธีสั่งซื้อ:\n1. พิมพ์คำว่า เมนู เพื่อเลือกสินค้า\n2. เลือกรหัสแพ็กเกจ\n3. เลือกช่องทางชำระเงิน โอนเงิน และส่งรูปสลิปเข้ามาได้เลยค่ะ"]]);
        continue;
      }
      if ($textIn === 'แจ้งปัญหาการใช้งาน' || $textIn === 'แจ้งปัญหา') {
        if ($userId === '') continue;
        support_set($userId, ['step' => 1, 'app' => '', 'issue' => '']);
        line_reply($replyToken, [['type' => 'text', 'text' => "กรุณาพิมพ์ “ชื่อแอพที่สมัคร” เช่น Netflix / iQIYI"]]);
        continue;
      }

      // ตรวจสอบสถานะขั้นตอนแจ้งปัญหา
      if ($userId !== '') {
        $st = support_get($userId);
        if (is_array($st)) {
          $step = (int)($st['step'] ?? 0);
          if ($step === 1) {
            $st['app'] = $textIn; $st['step'] = 2; support_set($userId, $st);
            line_reply($replyToken, [['type' => 'text', 'text' => "ตอนนี้พิมพ์ “ปัญหาการใช้งาน” ที่เจออธิบายสั้นๆ ได้เลยค่ะ"]]);
            continue;
          }
          if ($step === 2) {
            $st['issue'] = $textIn; $st['step'] = 3; support_set($userId, $st);
            line_reply($replyToken, [['type' => 'text', 'text' => "ขั้นตอนสุดท้าย: ส่ง “แคป/ภาพหน้าจอ” ที่มีปัญหาเข้ามาได้เลยค่ะ"]]);
            continue;
          }
          if ($step === 3) {
            line_reply($replyToken, [['type' => 'text', 'text' => "ระบบกำลังรอรูปภาพหน้าจอหลักฐานอยู่ค่ะ กรุณาส่งรูปได้เลย"]]);
            continue;
          }
        }
      }

      // เลือกช่องทางชำระเงิน
      if (str_contains($textIn, 'ชำระผ่าน')) {
        if ($userId === '') continue;
        $order = pending_order_get($userId);
        if (!$order) {
          line_reply($replyToken, [['type' => 'text', 'text' => 'ไม่พบรายการสั่งซื้อค้างอยู่ค่ะ กรุณาเลือกรหัสสินค้าใหม่นะคะ']]);
          continue;
        }
        $productLine = trim((string)($order['productTitle'] ?? '') . ' ' . (string)($order['label'] ?? ''));
        $price = (int)($order['price'] ?? 0);

        $contents = (str_contains($textIn, 'Wallet') || str_contains($textIn, 'วอเลต'))
          ? flex_invoice_truewallet($productLine, $price)
          : flex_invoice_promptpay($productLine, $price);

        line_reply($replyToken, [['type' => 'flex', 'altText' => 'ใบเสนอราคา', 'contents' => $contents]]);
        pending_order_clear($userId);
        continue;
      }

      // เลือกหมวดหมู่หลัก
      $cats = catalog();
      if (isset($cats[$textUpper])) {
        $flex = flex_product($textUpper);
        if ($flex) line_reply($replyToken, [['type' => 'flex', 'altText' => 'รายการแพ็กเกจ', 'contents' => $flex]]);
        continue;
      }

      if ($textIn === 'สินค้าอื่น' || $textIn === 'อื่นๆ') {
        line_reply($replyToken, [flex_other_products_menu()]);
        continue;
      }
      if ($textUpper === 'VIU') { line_reply($replyToken, [flex_viu_options()]); continue; }
      if ($textUpper === 'PRIME') { line_reply($replyToken, [flex_prime_options()]); continue; }
      if ($textUpper === 'YOUKU') { line_reply($replyToken, [flex_youku_options()]); continue; }
      if ($textUpper === 'YOUTUBE') { line_reply($replyToken, [flex_youtube_options()]); continue; }

      // การเลือกรหัสสินค้า (เช่น NF1, DS2)
      $found = find_by_code($textUpper);
      if ($found) {
        if ($userId !== '') {
          pending_order_set($userId, [
            'code' => (string)$found['item']['code'],
            'productTitle' => (string)$found['productTitle'],
            'groupName' => (string)$found['groupName'],
            'label' => (string)$found['item']['label'],
            'price' => (int)$found['item']['price']
          ]);
          line_reply($replyToken, [['type' => 'flex', 'altText' => 'เลือกช่องทางชำระเงิน', 'contents' => flex_payment_options()]]);
        }
        continue;
      }

      if (mb_stripos($textIn, 'สลิป') !== false || mb_stripos($textIn, 'โอน') !== false) {
        line_reply($replyToken, [['type' => 'text', 'text' => "หากโอนเงินแล้วรบกวนแนบรูปภาพสลิปเข้ามาในแชทได้เลยนะคะ\nทีมงานตอบและดำเนินการตามคิวค่ะ งดเร่งน้า"]]);
        continue;
      }
    }
  }
}
echo 'OK';
