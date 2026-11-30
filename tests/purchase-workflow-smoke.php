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
$editableDraft=MDA_Purchase_Service::create_draft(array('supplier_party_id'=>1,'warehouse_id'=>$warehouse,'document_date'=>'2026-11-16','currency_code'=>'IRR','idempotency_key'=>'test-editable-purchase-001','lines'=>array(array('product_id'=>78,'variation_id'=>0,'product_name_snapshot'=>'Original draft product','sku_snapshot'=>'SKU-78','quantity_scaled'=>1000000,'quantity_scale'=>1000000,'unit_cost_minor'=>50)),'ancillary_costs'=>array(array('cost_code'=>'shipping','description'=>'Original inbound shipping','amount_minor'=>10)),'notes'=>'Original draft'));
$editableBefore=MDA_Purchase_Service::get($editableDraft);$editableExpectedHash=(string)$editableBefore['payload_hash'];
$editableData=array('supplier_party_id'=>1,'warehouse_id'=>$warehouse,'document_date'=>'2026-11-17','currency_code'=>'IRR','lines'=>array(array('product_id'=>79,'variation_id'=>0,'product_name_snapshot'=>'Updated draft product','sku_snapshot'=>'SKU-79','quantity_scaled'=>2000000,'quantity_scale'=>1000000,'unit_cost_minor'=>60)),'ancillary_costs'=>array(array('cost_code'=>'shipping','description'=>'Updated inbound shipping','amount_minor'=>30)),'notes'=>'Updated draft notes');
$db->exec("CREATE TRIGGER test_fail_draft_edit_line BEFORE INSERT ON mda_purchase_lines WHEN NEW.product_id=79 BEGIN SELECT RAISE(ABORT,'forced draft edit failure'); END");
$draftEditRolledBack=false;try{MDA_Purchase_Service::update_draft($editableDraft,$editableData,$editableExpectedHash);}catch(PDOException $expected){$draftEditRolledBack=true;}
$db->exec('DROP TRIGGER test_fail_draft_edit_line');
$afterFailedDraftEdit=MDA_Purchase_Service::get($editableDraft);
if(!$draftEditRolledBack||(string)$afterFailedDraftEdit['payload_hash']!==$editableExpectedHash||(int)$afterFailedDraftEdit['total_minor']!==60||(int)$afterFailedDraftEdit['lines'][0]['product_id']!==78||(int)$afterFailedDraftEdit['ancillary_costs'][0]['amount_minor']!==10)throw new RuntimeException('Failed draft edit did not atomically preserve the original header, lines and ancillary costs.');
$draftEdit=MDA_Purchase_Service::update_draft($editableDraft,$editableData,$editableExpectedHash);$updatedEditable=MDA_Purchase_Service::get($editableDraft);
if(!empty($draftEdit['duplicate'])||(int)$draftEdit['total_minor']!==150||(int)$updatedEditable['subtotal_minor']!==120||(int)$updatedEditable['ancillary_cost_minor']!==30||(int)$updatedEditable['total_minor']!==150||count($updatedEditable['lines'])!==1||(int)$updatedEditable['lines'][0]['product_id']!==79||(int)$updatedEditable['lines'][0]['quantity_scaled']!==2000000||(int)$updatedEditable['lines'][0]['line_total_minor']!==120||count($updatedEditable['ancillary_costs'])!==1||(int)$updatedEditable['ancillary_costs'][0]['amount_minor']!==30||$updatedEditable['notes']!=='Updated draft notes')throw new RuntimeException('Draft edit did not replace the purchase lines, ancillary costs and totals correctly.');
$duplicateDraftEdit=MDA_Purchase_Service::update_draft($editableDraft,$editableData,$editableExpectedHash);
if(empty($duplicateDraftEdit['duplicate'])||(int)$db->query("SELECT COUNT(*) FROM mda_purchase_lines WHERE purchase_id=".(int)$editableDraft)->fetchColumn()!==1||(int)$db->query("SELECT COUNT(*) FROM mda_purchase_ancillary_costs WHERE purchase_id=".(int)$editableDraft)->fetchColumn()!==1)throw new RuntimeException('Repeating the same draft edit was not idempotent.');
$staleDraftData=$editableData;$staleDraftData['notes']='Stale overwrite';
$staleDraftRejected=false;try{MDA_Purchase_Service::update_draft($editableDraft,$staleDraftData,$editableExpectedHash);}catch(RuntimeException $expected){$staleDraftRejected=true;}
if(!$staleDraftRejected||MDA_Purchase_Service::get($editableDraft)['notes']!=='Updated draft notes')throw new RuntimeException('A stale draft edit overwrote a newer revision.');

$draft=MDA_Purchase_Service::create_draft(array(
 'supplier_party_id'=>1,'warehouse_id'=>$warehouse,'document_date'=>'2026-11-16','currency_code'=>'IRR','idempotency_key'=>'test-purchase-draft-001',
 'lines'=>array(array('product_id'=>77,'variation_id'=>0,'product_name_snapshot'=>'Test product','sku_snapshot'=>'SKU-77','quantity_scaled'=>2000000,'quantity_scale'=>1000000,'unit_cost_minor'=>100)),
 'ancillary_costs'=>array(array('cost_code'=>'shipping','description'=>'Inbound shipping','amount_minor'=>20))
));
$posted=MDA_Purchase_Service::post($draft,100,$cash,'cash','test-purchase-payment-001');
$postedPurchase=MDA_Purchase_Service::get($draft);$postedPayloadHash=(string)$postedPurchase['payload_hash'];$postedStockBefore=(int)$db->query("SELECT COALESCE(SUM(quantity_scaled),0) FROM mda_inventory_movements WHERE product_id=77")->fetchColumn();
$postedDraftEditRejected=false;try{MDA_Purchase_Service::update_draft($draft,$editableData,$postedPayloadHash);}catch(RuntimeException $expected){$postedDraftEditRejected=true;}
if(!$postedDraftEditRejected||(string)MDA_Purchase_Service::get($draft)['payload_hash']!==$postedPayloadHash||(int)$db->query("SELECT COALESCE(SUM(quantity_scaled),0) FROM mda_inventory_movements WHERE product_id=77")->fetchColumn()!==$postedStockBefore)throw new RuntimeException('A posted purchase was editable or its stock evidence changed.');

if($posted['total_minor']!==220||$posted['paid_minor']!==100||$posted['payable_minor']!==120)throw new RuntimeException('Purchase totals or supplier payable are incorrect.');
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
