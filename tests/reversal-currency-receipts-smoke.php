<?php
/**
 * 0.22.2 regressions: voided documents in reports and cash balances, reversal limited to free-standing
 * journals, negative WooCommerce fees, per-currency year-end closing, and cash/bank-only receipts and refunds
 * with funds and currency checks.
 */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
foreach ( array( 'ledger', 'supply', 'journal', 'ledger-report', 'report', 'cash', 'party-ledger', 'sales', 'sales-receipt', 'sales-return' ) as $name ) {
	require_once dirname( __DIR__ ) . '/includes/class-mda-' . $name . '-service.php';
}

$db   = mda_test_database();
$cash = mda_account_id( $db, '1110' );
$cap  = mda_account_id( $db, '3900' );
$rent = mda_account_id( $db, '5210' );
$inv  = mda_account_id( $db, '1300' );

// 1. A voided expense disappears from P&L and cash balance (it used to be counted twice).
MDA_Journal_Service::post_manual( '2026-11-01', 'open', array( array( 'account_id' => $cash, 'debit_minor' => 1000000, 'credit_minor' => 0 ), array( 'account_id' => $cap, 'debit_minor' => 0, 'credit_minor' => 1000000 ) ), 'fix-open-0001', 'opening' );
$exp = MDA_Journal_Service::post_manual( '2026-11-02', 'rent', array( array( 'account_id' => $rent, 'debit_minor' => 300000, 'credit_minor' => 0 ), array( 'account_id' => $cash, 'debit_minor' => 0, 'credit_minor' => 300000 ) ), 'fix-rent-0001' );
MDA_Journal_Service::reverse( (int) $exp['document_id'], '2026-11-03', 'mistake' );
$pl = MDA_Report_Service::profit_and_loss( '2026-11-01', '2026-11-30' );
mda_assert( 0 === (int) ( $pl['totals']['IRR']['net_profit_minor'] ?? 0 ), 'voided expense does not change profit' );
$bal = 0;
foreach ( MDA_Cash_Service::balances() as $b ) {
	if ( '1110' === $b['account_code'] ) {
		$bal = (int) $b['balance_minor'];
	}
}
mda_assert( 1000000 === $bal, 'voided expense does not inflate cash balance' );

// 2. Subledger-backed documents cannot be voided with a bare mirror journal.
$db->exec( "INSERT INTO mda_documents (document_number,document_type,document_status,idempotency_key,payload_hash,currency_code,amount_scale,document_date,created_at,posted_at) VALUES ('X-REC','customer_receipt','posted','fix-rec-doc-0001','h','IRR',1,'2026-11-04','2026-11-04','2026-11-04')" );
$recDoc = (int) $db->lastInsertId();
mda_assert_throws( static fn() => MDA_Journal_Service::reverse( $recDoc, '2026-11-05', 'x' ), 'customer receipt cannot be voided manually', 'دفتر فرعی' );

// 5. Negative WooCommerce fee (discount) is spread over product lines and the sale posts.
$w = (int) $db->query( "SELECT id FROM mda_warehouses WHERE warehouse_code='MAIN'" )->fetchColumn();
$db->exec( "INSERT INTO mda_inventory_movements (product_id,variation_id,warehouse_id,movement_type,quantity_scaled,quantity_scale,unit_cost_minor,currency_code,source_type,source_id,idempotency_key,occurred_at) VALUES (300,0,$w,'opening',10000000,1000000,100,'IRR','test','1','fix-open-stock-1','2026-11-01'),(301,0,$w,'opening',10000000,1000000,100,'IRR','test','2','fix-open-stock-2','2026-11-01')" );
$db->exec( "INSERT INTO mda_product_cost_state (product_id,variation_id,warehouse_id,quantity_scaled,quantity_scale,average_cost_minor,currency_code,updated_at) VALUES (300,0,$w,10000000,1000000,100,'IRR','2026-11-01'),(301,0,$w,10000000,1000000,100,'IRR','2026-11-01')" );
$payload = array(
	'order_id' => 6101, 'currency' => 'IRR', 'date' => '2026-11-06', 'warehouse_id' => $w, 'channel' => 'website', 'idempotency_key' => 'wc-sale-6101-v1',
	'customer' => array( 'name' => 'D', 'phone' => '09120001111' ),
	'items' => array(
		array( 'order_item_id' => 1, 'product_id' => 300, 'variation_id' => 0, 'name' => 'A', 'quantity_scaled' => 1000000, 'quantity_scale' => 1000000, 'revenue_minor' => 3000, 'tax_minor' => 0 ),
		array( 'order_item_id' => 2, 'product_id' => 301, 'variation_id' => 0, 'name' => 'B', 'quantity_scaled' => 1000000, 'quantity_scale' => 1000000, 'revenue_minor' => 1000, 'tax_minor' => 0 ),
	),
	'shipping_minor' => 500, 'fees_minor' => 0, 'fee_discount_minor' => 401, 'tax_minor' => 0, 'total_minor' => 4099,
);
$sale = MDA_Sales_Service::post_order_payload( $payload );
$revs = $db->query( 'SELECT revenue_minor FROM mda_sales_lines WHERE sales_document_id=' . (int) $sale['sales_document_id'] . ' ORDER BY id' )->fetchAll( PDO::FETCH_COLUMN );
mda_assert( 3599 === array_sum( array_map( 'intval', $revs ) ), 'discount reduced product revenue exactly' );
mda_assert( array( 2699, 900 ) === array_map( 'intval', $revs ), 'discount spread in proportion to line revenue' );
mda_assert( 'duplicate' === ( MDA_Sales_Service::post_order_payload( $payload )['duplicate'] ? 'duplicate' : '' ), 'discounted sale stays idempotent' );
$neg = $payload;
$neg['order_id'] = 6102; $neg['idempotency_key'] = 'wc-sale-6102-v1'; unset( $neg['fee_discount_minor'] ); $neg['fees_minor'] = -401; $neg['customer'] = array( 'name' => 'E', 'phone' => '09120002222' );
mda_assert( ! MDA_Sales_Service::post_order_payload( $neg )['duplicate'], 'negative fees_minor is accepted as a discount' );

// 7. Receipts only into cash/bank, capped after returns; refunds check funds and currency.
$saleId = (int) $sale['sales_document_id'];
mda_assert_throws( static fn() => MDA_Sales_Receipt_Service::record( $saleId, 1000, $inv, 'cash', 'fix-rec-inventory-1', '2026-11-07' ), 'receipt into inventory account refused', 'گروه 11' );
$line = (int) $db->query( "SELECT id FROM mda_sales_lines WHERE sales_document_id=$saleId AND product_id=301" )->fetchColumn();
$ret  = MDA_Sales_Return_Service::post( $saleId, array( array( 'sales_line_id' => $line, 'quantity_scaled' => 1000000 ) ), 'fix-return-0000001', '2026-11-07' );
mda_assert_throws( static fn() => MDA_Sales_Receipt_Service::record( $saleId, 4099, $cash, 'cash', 'fix-rec-over-0001', '2026-11-07' ), 'receipt above balance after return refused' );
MDA_Sales_Receipt_Service::record( $saleId, 4099 - 900, $cash, 'cash', 'fix-rec-ok-00001', '2026-11-07' );
mda_assert( 0 === MDA_Sales_Receipt_Service::summary( $saleId )['receivable_minor'], 'receivable is zero after return and receipt' );
$line300 = (int) $db->query( "SELECT id FROM mda_sales_lines WHERE sales_document_id=$saleId AND product_id=300" )->fetchColumn();
$ret = MDA_Sales_Return_Service::post( $saleId, array( array( 'sales_line_id' => $line300, 'quantity_scaled' => 1000000 ) ), 'fix-return-0000002', '2026-11-07' );
mda_assert_throws( static fn() => MDA_Sales_Refund_Service::record( (int) $ret['return_id'], 900, $inv, 'cash', 'fix-refund-inv-0001', '2026-11-08' ), 'refund from inventory account refused', 'گروه 11' );
$db->exec( "INSERT INTO mda_accounts (account_code,account_name,account_type,parent_id,is_active,created_at,normal_balance,is_control,is_system,allow_manual_entry) SELECT '1121','بانک خالی','asset',id,1,'2026-11-01','debit',0,0,1 FROM mda_accounts WHERE account_code='1120'" );
$emptyBank = mda_account_id( $db, '1121' );
mda_assert_throws( static fn() => MDA_Sales_Refund_Service::record( (int) $ret['return_id'], 900, $emptyBank, 'bank', 'fix-refund-empty-01', '2026-11-08' ), 'refund from empty bank refused', 'کافی نیست' );
MDA_Sales_Refund_Service::record( (int) $ret['return_id'], 900, $cash, 'cash', 'fix-refund-cash-001', '2026-11-08' );

// 6. Year-end closing keeps IRR and IRT apart.
$sales = mda_account_id( $db, '4100' );
$ar    = mda_account_id( $db, '1200' );
MDA_Ledger_Service::post_document( array( 'document_type' => 'manual', 'idempotency_key' => 'fix-irt-income-01', 'document_date' => '2026-11-09', 'currency_code' => 'IRT' ), array( array( 'account_id' => $cash, 'debit_minor' => 700, 'credit_minor' => 0 ), array( 'account_id' => $sales, 'debit_minor' => 0, 'credit_minor' => 700 ) ) );
$period = MDA_Journal_Service::create_period( '1405', '2026-03-21', '2027-03-20' );
$closed = MDA_Journal_Service::close_period( $period );
mda_assert( 2 === count( $closed['closing_document_ids'] ), 'one closing document per currency' );
foreach ( array( 'IRR', 'IRT' ) as $cur ) {
	$left = (int) $db->query( "SELECT COALESCE(SUM(e.debit_minor-e.credit_minor),0) FROM mda_journal_entries e JOIN mda_documents d ON d.id=e.document_id JOIN mda_accounts a ON a.id=e.account_id WHERE a.account_type IN ('income','expense') AND d.currency_code='$cur'" )->fetchColumn();
	mda_assert( 0 === $left, "temporary accounts closed to zero in $cur" );
}
$irtClose = (int) $db->query( "SELECT COUNT(*) FROM mda_documents WHERE document_type='closing' AND currency_code='IRT'" )->fetchColumn();
mda_assert( 1 === $irtClose, 'IRT closing posted in IRT' );

echo "OK: voided documents in reports/cash, reversal guard, negative-fee discounts, cash-only receipts/refunds with funds checks and per-currency closing passed.\n";
