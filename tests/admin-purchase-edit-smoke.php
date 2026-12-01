<?php
declare(strict_types=1);

$root=dirname(__DIR__);
$adminPath=$root.'/includes/class-mda-admin.php';
$admin=is_file($adminPath)?file_get_contents($adminPath):false;
if(false===$admin)throw new RuntimeException('Cannot read the admin source file.');

$handlerStart=strpos($admin,'public static function update_purchase_draft(): void {');
$handlerEnd=false===$handlerStart?false:strpos($admin,'public static function post_purchase(): void {',$handlerStart);
if(false===$handlerStart||false===$handlerEnd)throw new RuntimeException('Draft update handler is missing or misplaced.');
$handler=substr($admin,$handlerStart,$handlerEnd-$handlerStart);

$renderStart=strpos($admin,'public static function render_purchases(): void {');
$renderEnd=false===$renderStart?false:strpos($admin,'public static function record_sales_receipt(): void {',$renderStart);
if(false===$renderStart||false===$renderEnd)throw new RuntimeException('Purchase admin renderer is missing or misplaced.');
$render=substr($admin,$renderStart,$renderEnd-$renderStart);

$checks=array(
 'admin-post action is registered'=>false!==strpos($admin,"add_action('admin_post_mda_update_purchase_draft',array(__CLASS__,'update_purchase_draft'));"),
 'handler checks user capability'=>false!==strpos($handler,'self::guard();'),
 'handler checks request nonce'=>false!==strpos($handler,"check_admin_referer('mda_update_purchase_draft_'.\$id)"),
 'handler validates submitted arrays'=>false!==strpos($handler,'if(!is_array($rawLines))')&&false!==strpos($handler,'if(!is_array($rawCosts))'),
 'handler calls atomic draft service'=>false!==strpos($handler,'MDA_Purchase_Service::update_draft('),
 'handler redirects after processing'=>false!==strpos($handler,'wp_safe_redirect($url);exit;'),
 'draft edit form submits expected payload hash'=>false!==strpos($render,'name="expected_payload_hash"'),
 'draft edit form exposes line and ancillary rows'=>false!==strpos($render,'name="lines[')&&false!==strpos($render,'name="ancillary_costs['),
 'new-draft form is hidden while editing a draft'=>false!==strpos($render,'<?php if(!$draft): ?>')
);
foreach($checks as $label=>$passed){if(!$passed)throw new RuntimeException('Failed admin purchase edit wiring check: '.$label);}
echo 'Admin purchase edit wiring smoke: OK ('.count($checks).' assertions; static source inspection only).'.PHP_EOL;
