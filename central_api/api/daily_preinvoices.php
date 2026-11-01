<?php
header('Content-Type: application/json; charset=UTF-8');
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/OrderService.php';
check_api_key([UI_API_KEY]);
function daily_reply($code, $body) { http_response_code($code); echo json_encode($body, JSON_UNESCAPED_UNICODE); exit; }
try {
 $database = new Database(); $db = $database->getConnection();
 $db->query("SELECT 1 FROM daily_preinvoices LIMIT 1");
 if ($_SERVER['REQUEST_METHOD'] === 'GET') {
  $view = (($_GET['view'] ?? '') === 'stock_requests') ? 'stock_requests' : 'daily';
  $date = isset($_GET['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date']) ? $_GET['date'] : date('Y-m-d');
  if ($view === 'stock_requests') {
   $q = $db->prepare("SELECT draft_uuid AS id,business_date,customer_name,customer_phone,record_type,request_status,description,items_json,status,created_at,updated_at FROM daily_preinvoices WHERE record_type='stock_request' AND status='draft' AND request_status NOT IN ('completed','cancelled') ORDER BY CASE request_status WHEN 'available' THEN 0 WHEN 'contacted' THEN 1 ELSE 2 END,updated_at DESC,id DESC");
   $q->execute();
  } else {
   $q = $db->prepare("SELECT draft_uuid AS id,business_date,customer_name,customer_phone,record_type,request_status,description,items_json,status,created_at,updated_at FROM daily_preinvoices WHERE business_date=? AND record_type='daily_preinvoice' AND status='draft' ORDER BY updated_at DESC,id DESC");
   $q->execute([$date]);
  }
  $rows=$q->fetchAll(PDO::FETCH_ASSOC);
  foreach($rows as &$row){$row['items']=json_decode($row['items_json'],true) ?: []; unset($row['items_json']);}
  daily_reply(200,['success'=>true,'view'=>$view,'date'=>$date,'data'=>$rows]);
 }
 if($_SERVER['REQUEST_METHOD']!=='POST') daily_reply(405,['success'=>false,'message'=>'Method Not Allowed']);
 $in=json_decode(file_get_contents('php://input'),true);
 if(!is_array($in)) daily_reply(400,['success'=>false,'message'=>'JSON نامعتبر است.']);
 $action=$in['action']??'';
 if($action==='save'){
  $id=trim((string)($in['id']??'')); $customer=trim((string)($in['customer_name']??'')); $phone=trim((string)($in['customer_phone']??'')); $desc=trim((string)($in['description']??'')); $recordType=(($in['record_type']??'daily_preinvoice')==='stock_request')?'stock_request':'daily_preinvoice'; $items=$in['items']??[];
  if(strlen($phone)>64) daily_reply(422,['success'=>false,'message'=>'شماره تلفن بیش از حد طولانی است.']);
  if($recordType==='stock_request' && ($customer==='' || $phone==='')) daily_reply(422,['success'=>false,'message'=>'برای درخواست موجودی، نام و شماره تلفن مشتری الزامی است.']);
  if($id===''||strlen($id)>80||!is_array($items)||!count($items)) daily_reply(422,['success'=>false,'message'=>'شناسه و حداقل یک قلم کالا الزامی است.']);
  $clean=[];
  foreach($items as $it){
   $sku=trim((string)($it['sku']??'')); $qty=filter_var($it['quantity']??null,FILTER_VALIDATE_INT); $price=filter_var($it['price']??null,FILTER_VALIDATE_INT); $wid=filter_var($it['warehouse_id']??null,FILTER_VALIDATE_INT);
   if($sku===''||$qty===false||$qty<1||$price===false||$price<0||$wid===false||$wid<1) daily_reply(422,['success'=>false,'message'=>'یکی از اقلام، تعداد، قیمت یا انبار نامعتبر دارد.']);
   $clean[]=['sku'=>$sku,'name'=>(string)($it['name']??$sku),'quantity'=>$qty,'price'=>$price,'warehouse_id'=>$wid];
  }
  $q=$db->prepare("SELECT status FROM daily_preinvoices WHERE draft_uuid=?"); $q->execute([$id]); $old=$q->fetch(PDO::FETCH_ASSOC);
  if($old && $old['status']!=='draft') daily_reply(409,['success'=>false,'message'=>'این پیش‌فاکتور دیگر قابل ویرایش نیست.']);
  $json=json_encode($clean,JSON_UNESCAPED_UNICODE);
  if($old){
   $q=$db->prepare("UPDATE daily_preinvoices SET customer_name=?,customer_phone=?,record_type=?,description=?,items_json=?,request_status=IF(?='stock_request',IF(record_type='stock_request',request_status,'waiting_stock'),'waiting_stock'),updated_at=NOW() WHERE draft_uuid=? AND status='draft'");
   $q->execute([$customer,$phone,$recordType,$desc,$json,$recordType,$id]);
  } else {
   $q=$db->prepare("INSERT INTO daily_preinvoices(draft_uuid,business_date,customer_name,customer_phone,record_type,request_status,description,items_json,created_by) VALUES(?,?,?,?,?,?,?,?,?)");
   $q->execute([$id,date('Y-m-d'),$customer,$phone,$recordType,'waiting_stock',$desc,$json,isset($_SERVER['REMOTE_USER'])?substr((string)$_SERVER['REMOTE_USER'],0,100):null]);
  }
  daily_reply(200,['success'=>true,'message'=>$recordType==='stock_request'?'درخواست موجودی ذخیره شد.':'پیش‌فاکتور روزانه ذخیره شد.','id'=>$id,'record_type'=>$recordType]);
 }
 if($action==='delete'){
  $id=trim((string)($in['id']??'')); $q=$db->prepare("UPDATE daily_preinvoices SET status='deleted',updated_at=NOW() WHERE draft_uuid=? AND status='draft' AND (record_type='stock_request' OR business_date=?)");$q->execute([$id,date('Y-m-d')]);
  if(!$q->rowCount()) daily_reply(404,['success'=>false,'message'=>'مورد پیدا نشد یا قبلاً پردازش شده است.']);
  daily_reply(200,['success'=>true,'message'=>'مورد حذف شد.']);
 }
 if($action==='set_request_status'){
  $id=trim((string)($in['id']??'')); $next=(string)($in['request_status']??'');
  $allowed=['waiting_stock','available','contacted','completed','cancelled'];
  if($id===''||!in_array($next,$allowed,true)) daily_reply(422,['success'=>false,'message'=>'وضعیت درخواست نامعتبر است.']);
  $q=$db->prepare("UPDATE daily_preinvoices SET request_status=?,updated_at=NOW() WHERE draft_uuid=? AND record_type='stock_request' AND status='draft'");
  $q->execute([$next,$id]);
  if(!$q->rowCount()) {
   $check=$db->prepare("SELECT id FROM daily_preinvoices WHERE draft_uuid=? AND record_type='stock_request' AND status='draft' AND request_status=?");
   $check->execute([$id,$next]);
   if(!$check->fetchColumn()) daily_reply(404,['success'=>false,'message'=>'درخواست موجودی پیدا نشد.']);
  }
  daily_reply(200,['success'=>true,'message'=>'وضعیت درخواست به‌روزرسانی شد.']);
 }
 if($action==='finalize'){
  $ids=$in['ids']??[];
  $customerName=trim((string)($in['customer_name']??''));
  if(!is_array($ids)||!count($ids)) daily_reply(422,['success'=>false,'message'=>'حداقل یک پیش‌فاکتور انتخاب کنید.']);
  if($customerName==='') daily_reply(422,['success'=>false,'message'=>'نام فاکتور برای نهایی‌سازی الزامی است.']);
  if(mb_strlen($customerName,'UTF-8')>255) daily_reply(422,['success'=>false,'message'=>'نام فاکتور بیش از حد طولانی است.']);
  $ids=array_values(array_unique(array_filter(array_map(fn($v)=>substr(trim((string)$v),0,80),$ids))));
  if(!count($ids)) daily_reply(422,['success'=>false,'message'=>'شناسه‌های انتخاب‌شده معتبر نیستند.']);
  $placeholders=implode(',',array_fill(0,count($ids),'?'));
  $rows=[];
  try {
   $db->beginTransaction();
   $q=$db->prepare("SELECT * FROM daily_preinvoices WHERE draft_uuid IN ($placeholders) AND business_date=? AND record_type='daily_preinvoice' AND status='draft' FOR UPDATE");
   $q->execute(array_merge($ids,[date('Y-m-d')]));
   $rows=$q->fetchAll(PDO::FETCH_ASSOC);
   if(count($rows)!==count($ids)) throw new Exception('بعضی از پیش‌فاکتورهای انتخاب‌شده پیدا نشدند یا قبلاً پردازش شده‌اند؛ فهرست را تازه‌سازی کنید.');
   $items=[]; $descriptions=[];
   foreach($rows as $row) {
    $rowItems=json_decode($row['items_json'],true);
    if(!is_array($rowItems)||!count($rowItems)) throw new Exception('اقلام یکی از پیش‌فاکتورها معتبر نیستند: '.$row['draft_uuid']);
    foreach($rowItems as $item) {
     if(empty($item['sku']) || (int)($item['quantity']??0)<1 || !array_key_exists('price',$item) || (int)$item['price']<0 || (int)($item['warehouse_id']??0)<1) {
      throw new Exception('یکی از اقلام پیش‌فاکتور معتبر نیست: '.$row['draft_uuid']);
     }
     $items[]=$item;
    }
    $line=trim((string)($row['description']??''));
    if($line!=='') $descriptions[]=$line;
   }
   $update=$db->prepare("UPDATE daily_preinvoices SET status='finalizing',updated_at=NOW() WHERE draft_uuid=? AND status='draft'");
   foreach($rows as $row) {
    $update->execute([$row['draft_uuid']]);
    if($update->rowCount()!==1) throw new Exception('یکی از پیش‌فاکتورها هم‌زمان توسط کاربر دیگری پردازش شده است.');
   }
   $db->commit();
  } catch(Throwable $e) {
   if($db->inTransaction()) $db->rollBack();
   daily_reply(409,['success'=>false,'message'=>$e->getMessage()]);
  }
  $ordersCreated=false;
  try {
   $description='فاکتور تجمیعی روزانه | مشتری: '.$customerName.' | تاریخ: '.date('Y-m-d').' | تعداد پیش‌فاکتور: '.count($rows);
   if(count($descriptions)) $description.=' | توضیحات: '.implode('؛ ',array_values(array_unique($descriptions)));
   $service=new OrderService($db);
   $created=$service->createManualOrder(['description'=>$description,'customer_name'=>$customerName,'accounting_mode'=>'aggregated_order_proforma','items'=>$items]);
   $orderIds=$created['order_ids']??[];
   if(!count($orderIds)) throw new Exception('سرویس سفارش هیچ فاکتوری برنگرداند.');
   $ordersCreated=true;
   $db->beginTransaction();
   $finish=$db->prepare("UPDATE daily_preinvoices SET status='finalized',order_ids_json=?,finalized_at=NOW(),updated_at=NOW() WHERE draft_uuid=? AND status='finalizing'");
   foreach($rows as $row) $finish->execute([json_encode($orderIds,JSON_UNESCAPED_UNICODE),$row['draft_uuid']]);
   $db->commit();
   daily_reply(200,['success'=>true,'message'=>count($rows).' پیش‌فاکتور با نام «'.$customerName.'» تجمیع و نهایی شد.','customer_name'=>$customerName,'order_ids'=>$orderIds,'messages'=>$created['messages']??[],'results'=>[['success'=>true,'id'=>'batch','order_ids'=>$orderIds,'messages'=>$created['messages']??[]]]]);
  } catch(Throwable $e) {
   if($db->inTransaction()) $db->rollBack();
   if(!$ordersCreated) {
    $restore=$db->prepare("UPDATE daily_preinvoices SET status='draft',updated_at=NOW() WHERE status='finalizing' AND draft_uuid IN ($placeholders)");
    $restore->execute($ids);
   }
   error_log('[DailyPreinvoice] grouped finalize: '.$e->getMessage());
   daily_reply(500,['success'=>false,'message'=>$ordersCreated?'فاکتور ایجاد شد اما ثبت وضعیت پیش‌فاکتورها کامل نشد؛ برای جلوگیری از سفارش تکراری وضعیت در حال پردازش باقی مانده است و بررسی مدیر لازم است.':$e->getMessage()]);
  }
 }
 daily_reply(400,['success'=>false,'message'=>'عملیات نامعتبر است.']);
}catch(Throwable $e){error_log('[DailyPreinvoice API] '.$e->getMessage());daily_reply(500,['success'=>false,'message'=>'خطای سرور؛ مطمئن شوید جدول daily_preinvoices ساخته شده است.']);}
