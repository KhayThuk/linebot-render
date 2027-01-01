<?php
declare(strict_types=1);
function kt_configured(): bool {
    return (bool)preg_match('~^https://[a-z0-9-]+\.supabase\.co/?$~i', (string)getenv('SUPABASE_URL'))
        && (string)getenv('SUPABASE_SERVER_KEY') !== '';
}
function kt_request(string $method, array $query = [], ?array $body = null): array {
    if (!kt_configured()) return ['ok'=>false,'rows'=>[]];
    $key = (string)getenv('SUPABASE_SERVER_KEY');
    $url = rtrim((string)getenv('SUPABASE_URL'), '/') . '/rest/v1/khaythuk_subscriptions';
    if ($query) $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    $headers = ['apikey: '.$key, 'Accept: application/json'];
    if (str_starts_with($key, 'eyJ')) $headers[] = 'Authorization: Bearer '.$key;
    if ($method === 'POST') {
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Prefer: resolution=ignore-duplicates,return=minimal';
    }
    $ch = curl_init($url);
    $opts = [CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT=>3, CURLOPT_TIMEOUT=>8];
    if ($body !== null) $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $ok = $raw !== false && $code >= 200 && $code < 300;
    $rows = $ok && is_string($raw) ? json_decode($raw,true) : [];
    return ['ok'=>$ok,'rows'=>is_array($rows)?$rows:[]];
}
function kt_duration(array $item): ?int {
    $label = (string)($item['label'] ?? '');
    if (preg_match('/(\d+)\s*วัน/u', $label, $m)) return max(1,(int)$m[1]);
    if (preg_match('/(\d+)\s*เดือน/u', $label, $m)) return max(1,(int)$m[1])*30;
    if (preg_match('/รายปี|1\s*ปี/u', $label)) return 365;
    return null;
}
function kt_record_slip(string $userId, array $state, array $event): void {
    if (!kt_configured()) return; // ยังไม่ตั้งค่า: บอทเดิมทำงานต่อ
    $items = $state['items'] ?? [];
    if (!$items || $userId === '') { error_log('KhayThuk tracking: missing order snapshot'); return; }
    $eventId = (string)($event['webhookEventId'] ?? $event['message']['id'] ?? '');
    if ($eventId === '') { error_log('KhayThuk tracking: missing event ID'); return; }
    $profile = line_get_profile($userId) ?? [];
    $zone = new DateTimeZone('Asia/Bangkok');
    $seconds = isset($event['timestamp']) ? (int)floor((float)$event['timestamp']/1000) : time();
    if ($seconds <= 0) $seconds = time();
    $start = (new DateTimeImmutable('@'.$seconds))->setTimezone($zone);
    $lineName = trim((string)($profile['displayName'] ?? ''));
    if ($lineName === '') $lineName = $userId;
    $rows = [];
    foreach (array_values($items) as $i=>$item) {
        $days = kt_duration($item);
        $rows[] = [
            'record_id'=>hash('sha256',$userId.'|'.$eventId.'|'.$i),
            'line_user_id'=>$userId, 'line_name'=>$lineName,
            'product_code'=>(string)($item['code']??''), 'product_name'=>(string)($item['productTitle']??''),
            'package_label'=>(string)($item['label']??''), 'package_group'=>(string)($item['groupName']??''),
            'price'=>(int)($item['price']??0), 'duration_days'=>$days,
            'started_at'=>$start->format(DATE_ATOM),
            'expires_at'=>$days===null?null:$start->modify('+'.$days.' days')->format(DATE_ATOM),
            'payment_method'=>(string)($state['payment_method']??''),
            'payment_status'=>'qr_received_unverified'
        ];
    }
    $r=kt_request('POST',['on_conflict'=>'record_id'],$rows);
    if (!$r['ok']) error_log('KhayThuk tracking: Supabase insert failed; order not recorded');
}
