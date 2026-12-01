<?php
declare(strict_types=1);
if(!function_exists('apply_filters')){function apply_filters($h,$v,...$a){return $v;}}
define('ABSPATH',__DIR__.'/');
function sanitize_key($v){return preg_replace('/[^a-z0-9_\\-]/','',strtolower((string)$v));}
function sanitize_text_field($v){return trim(strip_tags((string)$v));}
function sanitize_textarea_field($v){return trim(strip_tags((string)$v));}
function wp_json_encode($v){return json_encode($v,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
function current_time($type){return '2026-11-16';}
function get_current_user_id(){return 1;}
final class MDA_Database {
 private static ?PDO $pdo=null;
 public static function connection():PDO {if(!self::$pdo){self::$pdo=new PDO('sqlite::memory:');self::$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);self::$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);self::$pdo->exec('PRAGMA foreign_keys=ON');}return self::$pdo;}
 public static function transaction(callable $callback){$db=self::connection();$db->beginTransaction();try{$result=$callback($db);$db->commit();return$result;}catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw$e;}}
}
foreach(array_map('basename',glob(dirname(__DIR__).'/database/migrations/*.sql')) as $file){$sql=file_get_contents(dirname(__DIR__).'/database/migrations/'.$file);if(false===$sql)throw new RuntimeException('Missing migration '.$file);MDA_Database::connection()->exec($sql);}
require_once dirname(__DIR__).'/includes/class-mda-ledger-service.php';require_once dirname(__DIR__).'/includes/class-mda-supply-service.php';require_once dirname(__DIR__).'/includes/class-mda-purchase-service.php';
$db=MDA_Database::connection();$now='2026-11-16 10:00:00';
$db->prepare("INSERT INTO mda_parties (party_code,display_name,is_supplier,created_at,updated_at) VALUES ('SUP-1','Supplier One',1,:n,:n)")->execute(array(':n'=>$now));
$db->exec("INSERT INTO mda_party_roles (party_id,role_key,created_at) VALUES (1,'supplier','$now')");
$warehouse=(int)$db->query("SELECT id FROM mda_warehouses WHERE warehouse_code='MAIN'")->fetchColumn();
$cash=(int)$db->query("SELECT id FROM mda_accounts WHERE account_code='1110'")->fetchColumn();$equity=(int)$db->query("SELECT id FROM mda_accounts WHERE account_code='3000'")->fetchColumn();
$db->prepare("INSERT INTO mda_documents (document_number,document_type,document_status,idempotency_key,payload_hash,currency_code,document_date,created_at,posted_at) VALUES ('TEST-OPENING-CASH','opening','posted','test-opening-cash-001','test-hash','IRR','2026-11-16',:n,:n)")->execute(array(':n'=>$now));$opening=(int)$db->lastInsertId();
$openEntry=$db->prepare('INSERT INTO mda_journal_entries (document_id,entry_number,account_id,debit_minor,credit_minor,memo,created_at) VALUES (:doc,:n,:account,:debit,:credit,:memo,:now)');
$openEntry->execute(array(':doc'=>$opening,':n'=>1,':account'=>$cash,':debit'=>1000,':credit'=>0,':memo'=>'Test opening cash',':now'=>$now));$openEntry->execute(array(':doc'=>$opening,':n'=>2,':account'=>$equity,':debit'=>0,':credit'=>1000,':memo'=>'Test opening equity',':now'=>$now));
$draft=MDA_Purchase_Service::create_draft(array(
 'supplier_party_id'=>1,'warehouse_id'=>$warehouse,'document_date'=>'2026-11-16','currency_code'=>'IRR','idempotency_key'=>'test-purchase-draft-001',
 'lines'=>array(array('product_id'=>77,'variation_id'=>0,'product_name_snapshot'=>'Test product','sku_snapshot'=>'SKU-77','quantity_scaled'=>2000000,'quantity_scale'=>1000000,'unit_cost_minor'=>100)),
 'ancillary_costs'=>array(array('cost_code'=>'shipping','description'=>'Inbound shipping','amount_minor'=>20))
));
$editable=MDA_Purchase_Service::create_draft(array(
 'supplier_party_id'=>1,'warehouse_id'=>$warehouse,'document_date'=>'2026-11-16','currency_code'=>'IRR','idempotency_key'=>'test-purchase-edit-001','notes'=>'Before edit',
 'lines'=>array(array('product_id'=>78,'variation_id'=>0,'product_name_snapshot'=>'Editable product','quantity_scaled'=>1000000,'quantity_scale'=>1000000,'unit_cost_minor'=>50))
));
$originalHash=(string)$db->query("SELECT payload_hash FROM mda_purchase_documents WHERE id=".(int)$editable)->fetchColumn();
$editData=array(
 'supplier_party_id'=>1,'warehouse_id'=>$warehouse,'document_date'=>'2026-11-17','currency_code'=>'IRR','idempotency_key'=>'test-purchase-edit-001','notes'=>'After edit',
 'lines'=>array(array('product_id'=>78,'variation_id'=>0,'product_name_snapshot'=>'Editable product','quantity_scaled'=>2000000,'quantity_scale'=>1000000,'unit_cost_minor'=>75)),
 'ancillary_costs'=>array(array('cost_code'=>'shipping','description'=>'Updated shipping','amount_minor'=>10))
);
$edited=MDA_Purchase_Service::update_draft($editable,$editData,$originalHash);
if(!empty($edited['duplicate']))throw new RuntimeException('Draft update was unexpectedly treated as a duplicate.');
$editedDraft=MDA_Purchase_Service::get($editable);
if($editedDraft['document_status']!=='draft'||(int)$editedDraft['subtotal_minor']!==150||(int)$editedDraft['ancillary_cost_minor']!==10||(int)$editedDraft['total_minor']!==160||$editedDraft['notes']!=='After edit'||(int)$editedDraft['lines'][0]['quantity_scaled']!==2000000||count($editedDraft['ancillary_costs'])!==1)throw new RuntimeException('Draft update did not replace header, lines and ancillary costs atomically.');
$retryEdit=MDA_Purchase_Service::update_draft($editable,$editData,$originalHash);
if(empty($retryEdit['duplicate']))throw new RuntimeException('Retrying the same draft update was not idempotent.');
$staleRejected=false;
try{MDA_Purchase_Service::update_draft($editable,array_merge($editData,array('notes'=>'Stale edit')),$originalHash);}catch(RuntimeException $e){$staleRejected=strpos($e->getMessage(),'تغییر کرده')!==false;}
if(!$staleRejected)throw new RuntimeException('A stale concurrent draft update was accepted.');
$db->exec("CREATE TRIGGER test_fail_draft_cost BEFORE INSERT ON mda_purchase_ancillary_costs WHEN NEW.purchase_id=".(int)$editable." BEGIN SELECT RAISE(ABORT,'forced draft edit failure'); END");
try{MDA_Purchase_Service::update_draft($editable,array_merge($editData,array('notes'=>'Must roll back','ancillary_costs'=>array(array('cost_code'=>'other','description'=>'Failing cost','amount_minor'=>1)))),$editedDraft['payload_hash']);throw new RuntimeException('Draft update failure did not roll back.');}catch(PDOException $expected){}
$db->exec('DROP TRIGGER test_fail_draft_cost');
$afterFailedEdit=MDA_Purchase_Service::get($editable);
if($afterFailedEdit['notes']!=='After edit'||(int)$afterFailedEdit['total_minor']!==160||(int)$afterFailedEdit['lines'][0]['quantity_scaled']!==2000000)throw new RuntimeException('Failed draft update left partial header or line changes.');
$posted=MDA_Purchase_Service::post($draft,100,$cash,'cash','test-purchase-payment-001');
if($posted['total_minor']!==220||$posted['paid_minor']!==100||$posted['payable_minor']!==120)throw new RuntimeException('Purchase totals or supplier payable are incorrect.');
$postedEditRejected=false;
try{MDA_Purchase_Service::update_draft($draft,array('supplier_party_id'=>1,'warehouse_id'=>$warehouse,'document_date'=>'2026-11-16','currency_code'=>'IRR','idempotency_key'=>'test-purchase-draft-001','lines'=>array(array('product_id'=>77,'variation_id'=>0,'product_name_snapshot'=>'Test product','quantity_scaled'=>2000000,'quantity_scale'=>1000000,'unit_cost_minor'=>100))),(string)$db->query("SELECT payload_hash FROM mda_purchase_documents WHERE id=".(int)$draft)->fetchColumn());}catch(RuntimeException $e){$postedEditRejected=strpos($e->getMessage(),'فقط پیش‌نویس')!==false;}
if(!$postedEditRejected)throw new RuntimeException('A posted purchase was editable.');
$stock=(int)$db->query("SELECT SUM(quantity_scaled) FROM mda_inventory_movements WHERE product_id=77")->fetchColumn();
if($stock!==2000000)throw new RuntimeException('Purchase receipt did not increase stock.');
$cost=$db->query("SELECT average_cost_minor,quantity_scaled FROM mda_product_cost_state WHERE product_id=77")->fetch();
if((int)$cost['average_cost_minor']!==110||(int)$cost['quantity_scaled']!==2000000)throw new RuntimeException('Weighted average cost calculation is incorrect.');
if((int)$db->query("SELECT COUNT(*) FROM mda_purchase_price_history WHERE product_id=77")->fetchColumn()!==1)throw new RuntimeException('Purchase price history was not recorded.');
if((int)$db->query("SELECT COUNT(*) FROM mda_purchase_payments WHERE purchase_id=".(int)$draft)->fetchColumn()!==1)throw new RuntimeException('Cash payment was not recorded.');
$journalQuery=$db->prepare("SELECT SUM(debit_minor) d,SUM(credit_minor) c FROM mda_journal_entries WHERE document_id=:id");$journalQuery->execute(array(':id'=>$posted['document_id']));$journal=$journalQuery->fetch();
if((int)$journal['d']!==220||(int)$journal['c']!==220)throw new RuntimeException('Purchase journal is not balanced.');
$again=MDA_Purchase_Service::post($draft,100,$cash,'cash','test-purchase-payment-001');
if(empty($again['duplicate'])||(int)$db->query("SELECT COUNT(*) FROM mda_inventory_movements WHERE source_id='".(int)$draft."'")->fetchColumn()!==1)throw new RuntimeException('Purchase posting is not idempotent.');
try{$db->exec("UPDATE mda_purchase_price_history SET unit_cost_minor=1 WHERE product_id=77");throw new RuntimeException('Purchase price history immutability failed.');}catch(PDOException $expected){}
try{$db->exec("DELETE FROM mda_purchase_payments WHERE purchase_id=".(int)$draft);throw new RuntimeException('Payment history immutability failed.');}catch(PDOException $expected){}
echo "OK: atomic purchase posting, stock receipt, supplier payable, cash payment, price history, weighted-average cost, idempotency and immutable history passed.\\n";
