<?php
declare(strict_types=1);

/**
 * - เมนูสินค้า + เลือกแพ็กเกจด้วยปุ่ม (ส่งรหัสอัตโนมัติ) หรือพิมพ์รหัสเอง
 * - สรุปรายการ + ช่องทางชำระเงิน + QR PromptPay (ตามยอด)
 * - ดึงข้อมูลสินค้าจาก Supabase (PostgreSQL) อัตโนมัติเมื่อลูกค้าส่งสลิปผ่าน
 *
 * ไฟล์นี้วางที่: C:\xampp\htdocs\linebot\webhook.php
 */

date_default_timezone_set('Asia/Bangkok');

/* =========================
   1) CONFIG (ต้องใส่ให้ถูก)
   ========================= */
const CHANNEL_SECRET = '3d8bdb143a97c99bacafb623f699ae14';
const CHANNEL_ACCESS_TOKEN = 'LX9b8iaI15YuV89f0ReBdpZg2LEgzzfBykcMaMaZjxRdtUO+pWNYBDYtKy0khdYs9wJn/EC69WqYiqhSKghNxNY8GMSdE0byZBf3ITivOIrGbuIc4Zy+z2O/z6lRhdORElaQPGfRSLUB0ymy91hEvgdB04t89/1O/w1cDnyilFU=';

// ตั้งค่าการเชื่อมต่อฐานข้อมูล Supabase (PostgreSQL)
const DB_HOST = 'db.lkalzocmvmocsajbcpnh.supabase.co';
const DB_PORT = '5432';
const DB_NAME = 'postgres';
const DB_USER = 'postgres';
const DB_PASS = 'i49ufVIFty9f4b3';

// พร้อมเพย์ (เบอร์) สำหรับสร้าง QR
const PROMPTPAY_PHONE = '0828129100';
const STATIC_QR_IMAGE_URL = 'https://manager.line-scdn.net/0hqi1I6-1WLkYMMD-ClSVREV11ICt7HjcOYg1gZVVrCzZydhZTYgo8I0FVBHZJSAJbUTAgZlZCG3dAaRVMZTNgaUJ7EDBzZjRTTAozIFdFADBaXDMYTCY';

// ===== ใบเสนอราคา =====
const BANK_QR_IMAGE_URL   = 'https://img2.pic.in.th/line_oa_chat_260814_171707.jpg';
const WALLET_QR_IMAGE_URL = 'https://img2.pic.in.th/line_oa_chat_260212_193657.jpg';

const STORE_ACCOUNT_NAME     = 'นาย ธีรติกรณ์ ชุนรัตน';
const STORE_BANK_ACCOUNT_NO  = '1231634823';
const STORE_BANK_NAME        = 'กสิกรไทย';
const STORE_WALLET_NO        = '0801852952';

const BANK_TEXT = "ช่องทางการชำระเงิน\n5340706621 กรุงไทย\n1231634823 กสิกรไทย\n0801852952 วอเลต\nชื่อบัญชี ธีรติกรณ์ ชุนรัตน\n";

const VERIFY_SIGNATURE = true;

/* =========================
   1.5) DATABASE HELPER (ดึงสินค้าจาก Supabase)
   ========================= */
function get_db_connection(): ?PDO {
  try {
    $dsn = "pgsql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME;
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    return $pdo;
  } catch (PDOException $e) {
    log_debug("Database connection failed: " . $e->getMessage());
    return null;
  }
}

function fetch_and_consume_product(string $categoryName, string $duration): ?string {
  $pdo = get_db_connection();
  if (!$pdo) return null;

  try {
    $stmtCat = $pdo->prepare("SELECT id FROM \"Category\" WHERE LOWER(name) = LOWER(:name) LIMIT 1");
    $stmtCat->execute(['name' => trim($categoryName)]);
    $cat = $stmtCat->fetch();
    if (!$cat) return null;
    $categoryId = $cat['id'];

    $stmtProd = $pdo->prepare("
      SELECT id, \"digitalData\", title FROM \"Product\" 
      WHERE \"categoryId\" = :categoryId 
      AND (duration = :duration OR duration ILIKE :durationLike)
      LIMIT 1
    ");
    $stmtProd->execute([
      'categoryId' => $categoryId,
      'duration' => $duration,
      'durationLike' => "%{$duration}%"
    ]);
    $product = $stmtProd->fetch();

    if (!$product) return null;

    $productId = $product['id'];
    $digitalData = $product['digitalData'];

    $stmtDel = $pdo->prepare("DELETE FROM \"Product\" WHERE id = :id");
    $stmtDel->execute(['id' => $productId]);

    return (string)$digitalData;
  } catch (PDOException $e) {
    log_debug("Fetch product error: " . $e->getMessage());
    return null;
  }
}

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

function line_get_profile(string $userId): ?array {
  if ($userId === '') return null;
  $url = 'https://api.line.me/v2/bot/profile/' . rawurlencode($userId);
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_HTTPGET => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . CHANNEL_ACCESS_TOKEN],
    CURLOPT_TIMEOUT => 8,
  ]);
  $resp = curl_exec($ch);
  curl_close($ch);
  $j = json_decode((string)$resp, true);
  if (!is_array($j)) return null;
  return [
    'displayName' => (string)($j['displayName'] ?? ''),
    'pictureUrl'  => (string)($j['pictureUrl'] ?? ''),
  ];
}

/* =========================
   2.3) SUPPORT FLOW STATE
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
  $data = json_decode((string)@file_get_contents($path), true);
  return is_array($data[$userId] ?? null) ? $data[$userId] : null;
}
function support_set(string $userId, array $state): void {
  if ($userId === '') return;
  $path = support_store_path();
  $data = is_file($path) ? json_decode((string)@file_get_contents($path), true) : [];
  if (!is_array($data)) $data = [];
  $state['ts'] = time();
  $data[$userId] = $state;
  @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}
function support_clear(string $userId): void {
  if ($userId === '') return;
  $path = support_store_path();
  if (!is_file($path)) return;
  $data = json_decode((string)@file_get_contents($path), true);
  if (!is_array($data)) return;
  unset($data[$userId]);
  @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

/* =========================
   2.4) FLEX TEMPLATES
   ========================= */
function flex_profile_home(string $displayName, string $pictureUrl): array {
  $name = trim($displayName) !== '' ? $displayName : 'ลูกค้า';
  $pic  = trim($pictureUrl) !== '' ? $pictureUrl : 'https://dummyimage.com/200x200/ddd/000.png&text=USER';

  return [
    'type' => 'bubble',
    'size' => 'mega',
    'styles' => ['body' => ['backgroundColor' => '#1F1028'], 'footer' => ['backgroundColor' => '#1F1028']],
    'body' => [
      'type' => 'box', 'layout' => 'vertical', 'spacing' => 'md',
      'contents' => [
        ['type' => 'image', 'url' => $pic, 'size' => 'xxl', 'aspectMode' => 'cover', 'aspectRatio' => '1:1'],
        ['type' => 'text', 'text' => $name, 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'color' => '#F8EEDB'],
        ['type' => 'button', 'style' => 'primary', 'color' => '#F28C5B', 'action' => ['type' => 'message', 'label' => 'สั่งซื้อสินค้า', 'text' => 'เมนู']],
      ],
    ],
  ];
}

function flex_howto(): array {
  return [
    'type' => 'bubble', 'size' => 'mega',
    'styles' => ['body' => ['backgroundColor' => '#1F1028']],
    'body' => [
      'type' => 'box', 'layout' => 'vertical', 'spacing' => 'md',
      'contents' => [
        ['type' => 'text', 'text' => '🎃 วิธีการสมัคร / วิธีสั่งซื้อ 👻', 'weight' => 'bold', 'size' => 'xl', 'color' => '#F7E9D0'],
        ['type' => 'text', 'text' => '1) กด “สั่งซื้อสินค้า” หรือพิมพ์ เมนู\n2) เลือกแพ็กเกจ\n3) โอนเงินและส่งสลิป ระบบจะส่งรหัสให้ทันที', 'wrap' => true, 'color' => '#F5D7A8'],
      ],
    ],
  ];
}

function flex_support_info(): array {
  return [
    'type' => 'bubble', 'size' => 'mega',
    'styles' => ['body' => ['backgroundColor' => '#1F1028']],
    'body' => [
      'type' => 'box', 'layout' => 'vertical', 'spacing' => 'md',
      'contents' => [
        ['type' => 'text', 'text' => '👻 แจ้งปัญหาการใช้งาน', 'weight' => 'bold', 'size' => 'xl', 'color' => '#F7E9D0'],
        ['type' => 'text', 'text' => '1) ชื่อแอพ\n2) ปัญหาที่เจอ\n3) รูปภาพหน้าจอ', 'wrap' => true, 'color' => '#F5D7A8'],
      ],
    ],
  ];
}

function flex_support_netflix(): array {
  return [
    'type' => 'bubble',
    'body' => [
      'type' => 'box', 'layout' => 'vertical', 'spacing' => 'md',
      'contents' => [
        ['type' => 'text', 'text' => 'แจ้งปัญหา Netflix', 'weight' => 'bold', 'size' => 'lg'],
        ['type' => 'text', 'text' => 'กรุณาพิมพ์อาการที่พบ หรือกดปัญหาอื่นๆ ได้เลยครับ', 'wrap' => true, 'size' => 'sm'],
      ],
    ],
  ];
}

function match_netflix_issue_label(string $text): ?string {
  $t = mb_strtolower(trim($text), 'UTF-8');
  if ($t === '') return null;
  $map = [
    'เข้าใช้งานไม่ได้' => ['เข้าใช้งานไม่ได้', 'ล็อกอินไม่ได้', 'เข้าไม่ได้'],
    'รหัสผ่านไม่ถูกต้อง' => ['รหัสผ่านไม่ถูกต้อง', 'รหัสผิด'],
    'ถูกเด้งออกจากระบบ' => ['ถูกเด้งออกจากระบบ', 'เด้งออก'],
    'จอชน / ดูไม่ได้' => ['จอชน', 'ดูไม่ได้'],
  ];
  foreach ($map as $label => $keywords) {
    foreach ($keywords as $kw) {
      if (mb_stripos($t, mb_strtolower($kw, 'UTF-8'), 0, 'UTF-8') !== false) return $label;
    }
  }
  return null;
}

/* =========================
   2.5 & 2.6) LINE GET CONTENT & QR
   ========================= */
function line_get_message_content(string $messageId): ?string {
  if ($messageId === '') return null;
  $url = 'https://api-data.line.me/v2/bot/message/' . rawurlencode($messageId) . '/content';
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_HTTPGET => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . CHANNEL_ACCESS_TOKEN],
    CURLOPT_TIMEOUT => 20,
  ]);
  $bin = curl_exec($ch);
  $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  if ($bin === false || $http >= 300) return null;
  return (string)$bin;
}

function qr_decode_bytes(string $bytes): array {
  if ($bytes === '') return [];
  $tmp = tempnam(sys_get_temp_dir(), 'qr_');
  if ($tmp === false) return [];
  @file_put_contents($tmp, $bytes);
  $decoded = [];
  try {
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
      curl_close($ch);
      if (is_string($resp)) {
        $j = json_decode($resp, true);
        if (is_array($j)) {
          foreach ($j as $item) {
            foreach (($item['symbol'] ?? []) as $s) {
              $d = trim((string)($s['data'] ?? ''));
              if ($d !== '') $decoded[] = $d;
            }
          }
        }
      }
    }
  } finally {
    @unlink($tmp);
  }
  return array_values(array_unique($decoded));
}

function image_has_qr(string $bytes): bool {
  return count(qr_decode_bytes($bytes)) > 0;
}

/* =========================
   3) WELCOME & STATE STORAGE
   ========================= */
const WELCOME_COOLDOWN_SECONDS = 10800;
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
  $data = json_decode((string)@file_get_contents($path), true);
  if (!is_array($data) || !isset($data[$chatKey])) return false;
  return (time() - (int)$data[$chatKey]) < WELCOME_COOLDOWN_SECONDS;
}
function welcome_mark_sent(string $chatKey): void {
  $path = welcome_store_path();
  $data = is_file($path) ? json_decode((string)@file_get_contents($path), true) : [];
  if (!is_array($data)) $data = [];
  $data[$chatKey] = time();
  @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

function welcome_flex_message(): array {
  return [
    'type' => 'flex',
    'altText' => 'สวัสดีค่ะ ✨ เลือกเมนูที่ต้องการได้เลยค่ะ',
    'contents' => [
      'type' => 'bubble',
      'size' => 'mega',
      'styles' => ['body' => ['backgroundColor' => '#FFF9F6'], 'footer' => ['backgroundColor' => '#FFF0F5']],
      'body' => [
        'type' => 'box', 'layout' => 'vertical', 'spacing' => 'md', 'paddingAll' => '18px',
        'contents' => [
          ['type' => 'text', 'text' => 'สวัสดีค่ะ ยินดีต้อนรับสู่ร้านของเรา ✨', 'size' => 'sm', 'align' => 'center', 'wrap' => true, 'color' => '#8A5A6A'],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#FF496C', 'action' => ['type' => 'message', 'label' => '🛍️ รายการสินค้า', 'text' => 'เมนู']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#6C8CD5', 'action' => ['type' => 'message', 'label' => '📦 วิธีการสมัคร', 'text' => 'วิธีการสมัคร']],
          ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#F59E5B', 'action' => ['type' => 'message', 'label' => '🛠️ แจ้งปัญหาการใช้งาน', 'text' => 'แจ้งปัญหาการใช้งาน']],
        ],
      ],
    ],
  ];
}

function last_order_store_path(): string {
  $dir = __DIR__ . '/data';
  if (!is_dir($dir)) @mkdir($dir, 0777, true);
  return $dir . '/last_order.json';
}
function last_order_set(string $userId, float $amount): void {
  if ($userId === '') return;
  $path = last_order_store_path();
  $data = is_file($path) ? json_decode((string)@file_get_contents($path), true) : [];
  if (!is_array($data)) $data = [];
  $data[$userId] = $amount;
  @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

function pending_order_store_path(): string {
  $dir = __DIR__ . '/data';
  if (!is_dir($dir)) @mkdir($dir, 0777, true);
  return $dir . '/pending_order.json';
}
function pending_order_set(string $userId, array $order): void {
  if ($userId === '') return;
  $path = pending_order_store_path();
  $data = is_file($path) ? json_decode((string)@file_get_contents($path), true) : [];
  if (!is_array($data)) $data = [];
  $order['ts'] = (int)($order['ts'] ?? time());
  $data[$userId] = $order;
  @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}
function pending_order_get(string $userId): ?array {
  if ($userId === '') return null;
  $path = pending_order_store_path();
  if (!is_file($path)) return null;
  $data = json_decode((string)@file_get_contents($path), true);
  if (!is_array($data) || !isset($data[$userId]) || !is_array($data[$userId])) return null;
  $order = $data[$userId];
  if (((int)($order['ts'] ?? 0) > 0) && ((time() - (int)$order['ts']) > 86400)) {
    pending_order_clear($userId);
    return null;
  }
  return $order;
}
function pending_order_clear(string $userId): void {
  if ($userId === '') return;
  $path = pending_order_store_path();
  if (!is_file($path)) return;
  $data = json_decode((string)@file_get_contents($path), true);
  if (!is_array($data) || !isset($data[$userId])) return;
  unset($data[$userId]);
  @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

function awaiting_slip_store_path(): string {
  $dir = __DIR__ . '/data';
  if (!is_dir($dir)) @mkdir($dir, 0777, true);
  return $dir . '/awaiting_slip.json';
}
function awaiting_slip_set(string $userId, string $paymentMethod = '', array $orderData = []): void {
  if ($userId === '') return;
  $path = awaiting_slip_store_path();
  $data = is_file($path) ? json_decode((string)@file_get_contents($path), true) : [];
  if (!is_array($data)) $data = [];
  $data[$userId] = [
    'stage' => 'awaiting_slip',
    'payment_method' => $paymentMethod,
    'order' => $orderData,
    'ts' => time(),
  ];
  @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}
function awaiting_slip_get(string $userId): ?array {
  if ($userId === '') return null;
  $path = awaiting_slip_store_path();
  if (!is_file($path)) return null;
  $data = json_decode((string)@file_get_contents($path), true);
  if (!is_array($data) || !isset($data[$userId]) || !is_array($data[$userId])) return null;
  $state = $data[$userId];
  if (((int)($state['ts'] ?? 0) <= 0) || ((time() - (int)$state['ts']) > 86400)) {
    awaiting_slip_clear($userId);
    return null;
  }
  return $state;
}
function awaiting_slip_clear(string $userId): void {
  if ($userId === '') return;
  $path = awaiting_slip_store_path();
  if (!is_file($path)) return;
  $data = json_decode((string)@file_get_contents($path), true);
  if (!is_array($data) || !isset($data[$userId])) return;
  unset($data[$userId]);
  @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

/* =========================
   3.7) CART HELPERS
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

/* =========================
   5) CATALOG
   ========================= */
function catalog(): array {
  return [
    'NETFLIX' => [
      'title' => 'NETFLIX',
      'subtitle' => "ราคา Netflix 4K จอส่วนตัว",
      'image' => 'https://platform.theverge.com/wp-content/uploads/sites/2/chorus/uploads/chorus_asset/file/15844974/netflixlogo.0.0.1466448626.png',
      'groups' => [
        [
          'name' => 'มือถือ iPad คอม',
          'items' => [
            ['code' => 'NF1', 'label' => '7วัน 49฿',  'price' => 49],
            ['code' => 'NF2', 'label' => '30วัน 129฿', 'price' => 129],
          ],
        ],
        [
          'name' => 'ทีวีและอุปกรณ์ต่างๆ',
          'items' => [
            ['code' => 'NF3', 'label' => '7วัน 69฿',  'price' => 69],
            ['code' => 'NF4', 'label' => '30วัน 199฿', 'price' => 199],
          ],
        ],
        [
          'name' => 'จอเสริมส่วนตัวไม่ชน',
          'items' => [
            ['code' => 'NF5', 'label' => '7วัน 99฿',  'price' => 99],
            ['code' => 'NF6', 'label' => '30วัน 210฿', 'price' => 210],
          ],
        ],
      ],
    ],
    'IQIYI' => [
      'title' => 'IQIYI',
      'subtitle' => 'ราคา IQIYI',
      'image' => 'https://images-eds-ssl.xboxlive.com/image?url=4rt9.lXDC4H_93laV1_eHHFT949fUipzkiFOBH3fAiZZUCdYojwUyX2aTonS1aIwMrx6NUIsHfUHSLzjGJFxxtKW9JBQRXmiF9WwKoKZOyNbW1zhs1E97.OjVVvkkLXDMh9DjA2zTL7C9CrVFcZA61gJTRQOpqe8QQ4mpHEJCPU-',
      'groups' => [
        [
          'name' => 'แพ็กเกจ',
          'items' => [
            ['code' => 'IQ1', 'label' => '30วัน 49฿', 'price' => 49],
            ['code' => 'IQ2', 'label' => '30วัน 79฿', 'price' => 79],
          ],
        ],
      ],
    ],
    'DISNEY' => [
      'title' => 'Disney+',
      'subtitle' => 'Disney+',
      'image' => 'https://storage.googleapis.com/techsauce-prod/uploads/2018/11/Disney-Logo-700x464.jpg',
      'groups' => [
        [
          'name' => 'แพ็กเกจ',
          'items' => [
            ['code' => 'DS1', 'label' => '1วัน 39฿', 'price' => 39],
            ['code' => 'DS2', 'label' => '7วัน 69฿', 'price' => 69],
            ['code' => 'DS4', 'label' => '30วัน 149฿', 'price' => 149],
          ],
        ],
      ],
    ],
    'WETV' => [
      'title' => 'WETV',
      'subtitle' => 'WETV',
      'image' => 'https://s.isanook.com/hi/0/ud/317/1589347/file.jpg',
      'groups' => [
        [
          'name' => 'แพ็กเกจ',
          'items' => [
            ['code' => 'WE1', 'label' => '30วัน 49฿', 'price' => 49],
            ['code' => 'WE2', 'label' => '30วัน 79฿', 'price' => 79],
          ],
        ],
      ],
    ],
    'HBOMAX' => [
      'title' => 'HBO MAX',
      'subtitle' => 'HBO MAX',
      'image' => 'https://www.thumbsup.in.th/wp-content/uploads/2022/01/262427743_1364470070705092_4038507446999668489_n.png',
      'groups' => [
        [
          'name' => 'แพ็กเกจ',
          'items' => [
            ['code' => 'HB1', 'label' => '30วัน 99฿', 'price' => 99],
            ['code' => 'HB2', 'label' => '30วัน 139฿', 'price' => 139],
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
function flex_slip_received(string $deliveredContent = ''): array {
  $bodyContents = [
    ['type' => 'text', 'text' => '✅ ตรวจสอบสลิปสำเร็จ', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'color' => '#16A34A'],
    ['type' => 'separator', 'margin' => 'md', 'color' => '#BBF7D0'],
  ];

  if ($deliveredContent !== '') {
    $bodyContents[] = [
      'type' => 'box', 'layout' => 'vertical', 'margin' => 'md', 'paddingAll' => '14px', 'cornerRadius' => '12px', 'backgroundColor' => '#F0FDF4',
      'contents' => [
        ['type' => 'text', 'text' => '📦 ข้อมูลสินค้าของคุณ:', 'weight' => 'bold', 'size' => 'sm', 'color' => '#166534'],
        ['type' => 'text', 'text' => $deliveredContent, 'size' => 'sm', 'wrap' => true, 'color' => '#14532D', 'margin' => 'sm'],
      ],
    ];
  } else {
    $bodyContents[] = [
      'type' => 'text', 'text' => 'สินค้าในระบบหมดชั่วคราว แอดมินกำลังเติมสต็อกและจัดส่งให้ตามคิวค่ะ',
      'size' => 'sm', 'align' => 'center', 'wrap' => true, 'color' => '#334155',
    ];
  }

  return [
    'type' => 'bubble', 'size' => 'mega',
    'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'md', 'paddingAll' => '22px', 'contents' => $bodyContents],
    'footer' => ['type' => 'box', 'layout' => 'vertical', 'paddingAll' => '16px', 'contents' => [['type' => 'text', 'text' => 'ขอบคุณที่ใช้บริการค่ะ 💚', 'size' => 'sm', 'weight' => 'bold', 'align' => 'center', 'color' => '#16A34A']]],
  ];
}

function flex_main_menu(): array {
  $cats = catalog();
  $buttons = [];
  foreach ($cats as $key => $p) {
    $buttons[] = ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#F28C5B', 'action' => ['type' => 'message', 'label' => $p['title'], 'text' => $key]];
  }
  $buttons[] = ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'color' => '#A45EE5', 'action' => ['type' => 'message', 'label' => 'สินค้าอื่นๆ', 'text' => 'สินค้าอื่น']];

  return [
    'type' => 'bubble',
    'styles' => ['body' => ['backgroundColor' => '#1F1028']],
    'body' => [
      'type' => 'box', 'layout' => 'vertical', 'spacing' => 'md', 'paddingAll' => '18px',
      'contents' => array_merge([
        ['type' => 'text', 'text' => 'เมนูสินค้า', 'weight' => 'bold', 'size' => 'xl', 'color' => '#F7E9D0'],
        ['type' => 'text', 'text' => 'กดเลือกหมวด หรือพิมพ์รหัสสินค้า', 'size' => 'sm', 'wrap' => true, 'color' => '#D9C3E6'],
      ], $buttons),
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
      $contents[] = ['type' => 'button', 'style' => 'primary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => $label, 'text' => $it['code']]];
    }

    $bubbles[] = [
      'type' => 'bubble',
      'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'md', 'contents' => $contents],
    ];
  }

  return ['type' => 'carousel', 'contents' => $bubbles];
}

function payment_method_from_text(string $text): ?string {
  $t = mb_strtolower(trim($text), 'UTF-8');
  if (str_contains($t, 'พร้อมเพย์') || str_contains($t, 'promptpay') || str_contains($t, 'ธนาคาร')) return 'bank';
  if (str_contains($t, 'wallet') || str_contains($t, 'truemoney') || str_contains($t, 'วอเลต')) return 'wallet';
  return null;
}

function flex_continue_shopping(array $order): array {
  $items = pending_order_items($order);
  $total = cart_total($items);
  $summary = implode("\n", cart_product_lines($items));

  return [
    'type' => 'bubble', 'size' => 'mega',
    'styles' => ['body' => ['backgroundColor' => '#1F1028'], 'footer' => ['backgroundColor' => '#2B153A']],
    'body' => [
      'type' => 'box', 'layout' => 'vertical', 'spacing' => 'md', 'paddingAll' => '20px',
      'contents' => [
        ['type' => 'text', 'text' => 'ต้องการเลือกสินค้าเพิ่มหรือไม่?', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'color' => '#F7E9D0'],
        ['type' => 'text', 'text' => $summary, 'size' => 'sm', 'wrap' => true, 'color' => '#F3E9F7'],
        ['type' => 'text', 'text' => 'ยอดรวม: ' . $total . ' บาท', 'weight' => 'bold', 'color' => '#F28C5B'],
      ],
    ],
    'footer' => [
      'type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm',
      'contents' => [
        ['type' => 'button', 'style' => 'primary', 'color' => '#F28C5B', 'action' => ['type' => 'message', 'label' => 'เลือกสินค้าเพิ่ม', 'text' => 'เลือกสินค้าอื่นเพิ่มเติม']],
        ['type' => 'button', 'style' => 'primary', 'color' => '#A45EE5', 'action' => ['type' => 'message', 'label' => 'สรุปคำสั่งซื้อ', 'text' => 'สรุปคำสั่งซื้อ']],
      ],
    ],
  ];
}

function flex_payment_options(array $order): array {
  $total = cart_total(pending_order_items($order));
  return [
    'type' => 'bubble', 'size' => 'mega',
    'styles' => ['body' => ['backgroundColor' => '#1F1028'], 'footer' => ['backgroundColor' => '#2B153A']],
    'body' => [
      'type' => 'box', 'layout' => 'vertical', 'spacing' => 'md', 'paddingAll' => '20px',
      'contents' => [
        ['type' => 'text', 'text' => 'เลือกช่องทางชำระเงิน', 'weight' => 'bold', 'size' => 'xl', 'align' => 'center', 'color' => '#F7E9D0'],
        ['type' => 'text', 'text' => 'ยอดรวมทั้งหมด: ' . $total . ' บาท', 'weight' => 'bold', 'size' => 'lg', 'color' => '#F28C5B'],
      ],
    ],
    'footer' => [
      'type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm',
      'contents' => [
        ['type' => 'button', 'style' => 'primary', 'color' => '#7AD4A8', 'action' => ['type' => 'message', 'label' => 'ชำระผ่าน PromptPay', 'text' => 'ชำระผ่านพร้อมเพย์']],
        ['type' => 'button', 'style' => 'primary', 'color' => '#F28C5B', 'action' => ['type' => 'message', 'label' => 'ชำระผ่าน TrueMoney', 'text' => 'ชำระผ่าน TrueWallet']],
      ],
    ],
  ];
}

function flex_invoice_promptpay(string $productLine, int $price): array {
  return [
    'type' => 'bubble',
    'body' => [
      'type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm',
      'contents' => [
        ['type' => 'text', 'text' => '📋 ใบรายการสินค้า', 'weight' => 'bold', 'size' => 'xl', 'color' => '#1D4E89'],
        ['type' => 'text', 'text' => "🛒 ซื้อสินค้า : {$productLine}", 'wrap' => true, 'size' => 'md'],
        ['type' => 'text', 'text' => "ราคารวม: {$price} บาท", 'weight' => 'bold'],
        ['type' => 'image', 'url' => BANK_QR_IMAGE_URL, 'size' => 'xl'],
        ['type' => 'text', 'text' => STORE_BANK_ACCOUNT_NO . ' ' . STORE_BANK_NAME, 'weight' => 'bold', 'size' => 'lg'],
        ['type' => 'text', 'text' => '!! แจ้งสลิปทุกครั้งหลังโอน !!', 'color' => '#DC2626', 'weight' => 'bold'],
      ],
    ],
  ];
}

function flex_invoice_truewallet(string $productLine, int $price): array {
  return [
    'type' => 'bubble',
    'body' => [
      'type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm',
      'contents' => [
        ['type' => 'text', 'text' => '📋 ใบรายการสินค้า', 'weight' => 'bold', 'size' => 'xl', 'color' => '#F97316'],
        ['type' => 'text', 'text' => "🛒 ซื้อสินค้า : {$productLine}", 'wrap' => true, 'size' => 'md'],
        ['type' => 'text', 'text' => "ราคารวม: {$price} บาท", 'weight' => 'bold'],
        ['type' => 'image', 'url' => WALLET_QR_IMAGE_URL, 'size' => 'xl'],
        ['type' => 'text', 'text' => 'วอเลต : ' . STORE_WALLET_NO, 'weight' => 'bold', 'size' => 'lg'],
        ['type' => 'text', 'text' => '!! แจ้งสลิปทุกครั้งหลังโอน !!', 'color' => '#DC2626', 'weight' => 'bold'],
      ],
    ],
  ];
}

/* =========================
   7) WEBHOOK ENTRY
   ========================= */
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

header('Content-Type: text/plain; charset=utf-8');
echo 'OK';
if (function_exists('fastcgi_finish_request')) {
  @fastcgi_finish_request();
}
@ignore_user_abort(true);

foreach ($events as $event) {
  $type = $event['type'] ?? '';
  $userId = $event['source']['userId'] ?? '';
  $chatKey = chat_key($event);

  if (ENABLE_WELCOME && $type === 'follow' && $chatKey !== '') {
    if (!welcome_has_sent($chatKey)) {
      welcome_mark_sent($chatKey);
      line_reply($event['replyToken'], [ welcome_flex_message() ]);
    }
    continue;
  }

  // =========================
  // จัดการเมื่อลูกค้าส่งสลิป (ดึงสินค้าจาก Supabase)
  // =========================
  if ($type === 'message') {
    $msgType = $event['message']['type'] ?? '';
    if ($msgType === 'image') {
      $replyToken = $event['replyToken'] ?? '';
      $messageId  = $event['message']['id'] ?? '';
      $bytes = ($messageId !== '') ? line_get_message_content($messageId) : null;

      $slipState = ($userId !== '') ? awaiting_slip_get($userId) : null;
      $isWaitingSlip = is_array($slipState) && (($slipState['stage'] ?? '') === 'awaiting_slip');

      if ($isWaitingSlip && $bytes !== null && $replyToken !== '' && image_has_qr($bytes)) {
        $orderData = $slipState['order'] ?? [];
        $items = $orderData['items'] ?? [];
        
        $deliveredText = "";
        foreach ($items as $item) {
          $categoryName = $item['productTitle'] ?? '';
          $label = $item['label'] ?? '';
          preg_match('/(\d+วัน|\d+เดือน|1วัน)/u', $label, $match);
          $duration = $match[0] ?? $label;

          // ดึงข้อมูลสินค้าจากตาราง Product และ Category ใน Supabase
          $productData = fetch_and_consume_product($categoryName, $duration);
          if ($productData) {
            $deliveredText .= "📌 " . $categoryName . " (" . $label . ")\n" . $productData . "\n\n";
          }
        }

        line_reply($replyToken, [
          [
            'type' => 'flex',
            'altText' => 'ผลการตรวจสอบสลิปและสินค้า',
            'contents' => flex_slip_received(trim($deliveredText)),
          ],
        ]);

        awaiting_slip_clear($userId);
      }
      continue;
    }
  }

  if ($type !== 'message') continue;
  if (($event['message']['type'] ?? '') !== 'text') continue;

  $replyToken = $event['replyToken'] ?? '';
  $textIn = trim((string)($event['message']['text'] ?? ''));
  if ($replyToken === '' || $textIn === '') continue;

  $textUpper = strtoupper($textIn);

  if (ENABLE_WELCOME && $chatKey !== '' && !welcome_has_sent($chatKey)) {
    $noWelcomeKeywords = ['เมนู', 'MENU', 'สั่งซื้อสินค้า', 'วิธีการสมัคร', 'NETFLIX', 'IQIYI', 'DISNEY', 'WETV', 'HBOMAX', 'สินค้าอื่น'];
    if (in_array($textIn, $noWelcomeKeywords, true) || in_array($textUpper, $noWelcomeKeywords, true)) {
      welcome_mark_sent($chatKey);
    } else {
      welcome_mark_sent($chatKey);
      line_reply($replyToken, [ welcome_flex_message() ]);
      continue;
    }
  }

  if ($textIn === 'เมนู' || $textUpper === 'MENU') {
    line_reply($replyToken, [ ['type' => 'flex', 'altText' => 'เมนูสินค้า', 'contents' => flex_main_menu()] ]);
    continue;
  }

  $cats = catalog();
  if (isset($cats[$textUpper])) {
    $flex = flex_product($textUpper);
    if ($flex) {
      line_reply($replyToken, [ ['type' => 'flex', 'altText' => 'รายการแพ็กเกจ', 'contents' => $flex] ]);
    }
    continue;
  }

  $method = payment_method_from_text($textIn);
  if ($method !== null) {
    if ($userId === '') {
      line_reply($replyToken, [['type' => 'text', 'text' => 'กรุณาเลือกรหัสสินค้าก่อนนะคะ']]);
      continue;
    }
    $order = pending_order_get($userId);
    if (!$order) {
      line_reply($replyToken, [['type' => 'text', 'text' => 'ยังไม่พบรายการสั่งซื้อค่ะ']]);
      continue;
    }

    $items = pending_order_items($order);
    $productLine = implode("\n", cart_product_lines($items));
    $price = cart_total($items);

    $contents = ($method === 'wallet') ? flex_invoice_truewallet($productLine, $price) : flex_invoice_promptpay($productLine, $price);

    line_reply($replyToken, [ ['type' => 'flex', 'altText' => 'ใบเสนอราคา', 'contents' => $contents] ]);

    awaiting_slip_set($userId, $method, $order);
    pending_order_clear($userId);
    continue;
  }

  if ($textIn === 'เลือกสินค้าอื่นเพิ่มเติม') {
    $order = pending_order_get($userId);
    if ($order) {
      $order['stage'] = 'adding';
      pending_order_set($userId, $order);
      line_reply($replyToken, [ ['type' => 'flex', 'altText' => 'เลือกสินค้าเพิ่ม', 'contents' => flex_main_menu()] ]);
    }
    continue;
  }

  if ($textIn === 'สรุปคำสั่งซื้อ') {
    $order = $userId !== '' ? pending_order_get($userId) : null;
    if ($order) {
      line_reply($replyToken, [ ['type' => 'flex', 'altText' => 'เลือกช่องทางชำระเงิน', 'contents' => flex_payment_options($order)] ]);
    }
    continue;
  }

  if ($textIn === 'ยกเลิกรายการสินค้า') {
    if ($userId !== '') pending_order_clear($userId);
    line_reply($replyToken, [
      ['type' => 'text', 'text' => '❌ ยกเลิกรายการเรียบร้อยแล้วค่ะ'],
      ['type' => 'flex', 'altText' => 'เมนูสินค้า', 'contents' => flex_main_menu()]
    ]);
    continue;
  }

  $found = find_by_code($textUpper);
  if ($found) {
    if ($userId !== '') {
      $existing = pending_order_get($userId);
      $isAdding = is_array($existing) && (($existing['stage'] ?? '') === 'adding');
      $order = pending_order_add_item($userId, order_item_from_found($found));

      if ($isAdding) {
        line_reply($replyToken, [ ['type' => 'flex', 'altText' => 'เลือกช่องทางชำระเงิน', 'contents' => flex_payment_options($order)] ]);
      } else {
        line_reply($replyToken, [ ['type' => 'flex', 'altText' => 'จัดการตะกร้า', 'contents' => flex_continue_shopping($order)] ]);
      }
    }
    continue;
  }
}
echo 'OK';
