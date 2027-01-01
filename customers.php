<?php
declare(strict_types=1);
require_once __DIR__.'/khaythuk_tracking.php';
date_default_timezone_set('Asia/Bangkok');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$user = (string)getenv('TRACKER_ADMIN_USER'); $pass=(string)getenv('TRACKER_ADMIN_PASSWORD');
if ($user==='' || strlen($pass)<12) {http_response_code(503); exit('ตั้งค่า TRACKER_ADMIN_USER และ TRACKER_ADMIN_PASSWORD ก่อน (อย่างน้อย 12 ตัวอักษร)');}
function basic_auth_credentials(): array {
  $name=(string)($_SERVER['PHP_AUTH_USER']??''); $pass=(string)($_SERVER['PHP_AUTH_PW']??'');
  if ($name!=='' || $pass!=='') return [$name,$pass];
  $header=(string)($_SERVER['HTTP_AUTHORIZATION']??'');
  if (stripos($header,'basic ')!==0) return ['',''];
  $decoded=base64_decode(trim(substr($header,6)),true);
  if ($decoded===false || !str_contains($decoded,':')) return ['',''];
  return explode(':',$decoded,2);
}
[$authUser,$authPass]=basic_auth_credentials();
if (!hash_equals($user,$authUser) || !hash_equals($pass,$authPass)) {
  header('WWW-Authenticate: Basic realm="KhayThuk Customers"'); http_response_code(401); exit('กรุณาเข้าสู่ระบบ');
}
function h($s):string{return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function fmt($s):string{return $s?(new DateTimeImmutable($s))->setTimezone(new DateTimeZone('Asia/Bangkok'))->format('d/m/Y H:i'):'ไม่ทราบ';}
$today=date('Y-m-d'); $date=(string)($_GET['date']??$today);
$d=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
if (!$d || $d->format('Y-m-d')!==$date){$date=$today;$d=new DateTimeImmutable($today);}
$status=(string)($_GET['status']??'today'); if(!in_array($status,['today','expired','soon','active','all','unknown'],true))$status='today';
$q=trim((string)($_GET['q']??''));
$page=max(0,min(999,(int)($_GET['page']??0)));
$params=['select'=>'record_id,line_user_id,line_name,product_code,product_name,package_label,package_group,price,duration_days,started_at,expires_at,payment_method,payment_status','order'=>'started_at.desc,record_id.asc','limit'=>51,'offset'=>$page*50];
$first=$d->format(DATE_ATOM);$next=$d->modify('+1 day')->format(DATE_ATOM);$soon=$d->modify('+4 days')->format(DATE_ATOM);
if($status==='today')$params['and']='(expires_at.gte.'.$first.',expires_at.lt.'.$next.')';
if($status==='expired')$params['expires_at']='lt.'.$first;
if($status==='soon')$params['and']='(expires_at.gte.'.$next.',expires_at.lt.'.$soon.')';
if($status==='active')$params['and']='(started_at.lt.'.$next.',expires_at.gte.'.$next.')';
if($status==='unknown')$params['expires_at']='is.null';
if($q!==''){
  // Quote filter literals; do not let punctuation alter the PostgREST expression.
  $pattern='"*'.str_replace(['\\','"','*','%','_'],['\\\\','\\"','\\*','\\%','\\_'],$q).'*"';
  $params['or']='(line_name.ilike.'.$pattern.',line_user_id.ilike.'.$pattern.',product_name.ilike.'.$pattern.',product_code.ilike.'.$pattern.',package_label.ilike.'.$pattern.')';
}
$res=kt_request('GET',$params); $rows=$res['rows']; $more=count($rows)>50;$rows=array_slice($rows,0,50);
function pageurl($n){return '?'.http_build_query(array_merge($_GET,['page'=>$n]));}
?>
<!doctype html><html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>KhayThuk | วันหมดอายุลูกค้า</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f3f6fb;color:#172a42;font:15px system-ui,sans-serif}header{background:#10243e;color:#fff;padding:24px max(24px,calc((100% - 1200px)/2))}header small{color:#b1c9e6}h1{margin:6px 0;font-size:26px}main{max-width:1200px;margin:auto;padding:24px}form{display:flex;flex-wrap:wrap;gap:14px;align-items:end;background:white;padding:18px;border-radius:12px;border:1px solid #dce4ef}label{display:grid;gap:7px;flex:1;min-width:150px}input,select,button,a.page{font:inherit;padding:10px;border-radius:8px;border:1px solid #bbc9da}button,a.page{background:#1956a7;color:white;text-decoration:none;border:0;cursor:pointer}article{background:#fff;border:1px solid #dce4ef;border-radius:12px;margin-top:20px;overflow:auto}table{border-collapse:collapse;width:100%;min-width:850px}th,td{text-align:left;padding:14px;border-bottom:1px solid #e5ebf3;vertical-align:top}th{background:#f8fafc;font-size:13px}small{color:#65748a}span.tag{display:inline-block;background:#fff2d9;color:#805100;padding:5px 8px;border-radius:6px;font-size:12px}.muted{color:#65748a;padding:20px}.notice{background:#fff2d9;border-radius:8px;padding:12px;margin:16px 0}.pages{display:flex;gap:12px;align-items:center;margin-top:16px}@media(max-width:600px){main{padding:12px}header{padding:20px}label{min-width:100%}}
</style></head><body><header><small>KhayThuk Premium</small><h1>วันหมดอายุลูกค้า</h1></header><main>
<form method="get"><label>ค้นหาชื่อ LINE หรือสินค้า<input name="q" value="<?=h($q)?>" placeholder="ชื่อ, Netflix, NF1"></label><label>เลือกวันที่<input type="date" name="date" value="<?=h($date)?>"></label><label>สถานะตามวันที่เลือก<select name="status"><?php foreach(['today'=>'หมดอายุวันนี้','expired'=>'หมดอายุก่อนวันที่เลือก','soon'=>'ใกล้หมดอายุ 3 วัน','active'=>'ยังไม่หมดอายุ','all'=>'ทั้งหมด','unknown'=>'ไม่ทราบวันหมดอายุ'] as $k=>$v):?><option value="<?=h($k)?>" <?=$k===$status?'selected':''?>><?=h($v)?></option><?php endforeach?></select></label><button>ค้นหา</button></form>
<div class="notice">เริ่มนับจากเวลารับรูปที่มี QR ตามระบบเดิม ไม่ใช่การยืนยันยอดโอนหรือการส่งมอบสินค้า</div>
<article><?php if(!$res['ok']):?><p class="muted">เชื่อมต่อฐานข้อมูลไม่สำเร็จ กรุณาตรวจสอบการตั้งค่า Supabase และ Render Logs</p><?php elseif(!$rows):?><p class="muted">ไม่พบรายการตามตัวกรอง</p><?php else:?><table><thead><tr><th>ลูกค้า LINE</th><th>สินค้า / แพ็กเกจ</th><th>ราคา</th><th>ช่องทาง</th><th>รับ QR</th><th>คาดว่าหมดอายุ</th><th>สถานะ</th></tr></thead><tbody><?php foreach($rows as $r):?><tr><td><b><?=h($r['line_name']?:$r['line_user_id'])?></b><br><small><?=h($r['line_user_id'])?></small></td><td><b><?=h($r['product_name'])?></b> <?=h($r['product_code'])?><br><small><?=h($r['package_label'])?> · <?=h($r['package_group'])?></small></td><td>฿<?=h($r['price'])?></td><td><?=h(($r['payment_method']??'')==='wallet'?'TrueMoney Wallet':(($r['payment_method']??'')==='promptpay'?'PromptPay':($r['payment_method']??'ไม่ระบุ')))?></td><td><?=h(fmt($r['started_at']))?></td><td><?=h(fmt($r['expires_at']))?></td><td><span class="tag">รับ QR ยังไม่ตรวจยอด</span></td></tr><?php endforeach?></tbody></table><?php endif?></article>
<div class="pages"><?php if($page>0):?><a class="page" href="<?=h(pageurl($page-1))?>">ก่อนหน้า</a><?php endif?><small>หน้า <?=$page+1?></small><?php if($more):?><a class="page" href="<?=h(pageurl($page+1))?>">ถัดไป</a><?php endif?></div></main></body></html>
