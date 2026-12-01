<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

require_once dirname(__DIR__) . '/includes/class-mda-ledger-service.php';
require_once dirname(__DIR__) . '/includes/class-mda-supply-service.php';
require_once dirname(__DIR__) . '/includes/class-mda-settings.php';
require_once dirname(__DIR__) . '/includes/class-mda-sales-service.php';
require_once dirname(__DIR__) . '/includes/class-mda-public-api.php';
require_once dirname(__DIR__) . '/includes/class-mda-outbox-service.php';

$db = mda_test_database();

class WooCommerce {}

final class BridgeTestDate {
	public function date(string $format): string {
		return gmdate($format, strtotime('2026-11-16 10:00:00'));
	}
}

final class BridgeTestProduct {
	public function exists(): bool { return true; }
	public function get_sku(): string { return 'T-502'; }
}

final class WC_Order_Item_Product {
	private int $id = 0;
	private object $product;
	private float $quantity = 0;
	private int $subtotal = 0;
	private int $total = 0;
	private array $taxes = array();

	public function set_id(int $id): void { $this->id = $id; }
	public function set_product(object $product): void { $this->product = $product; }
	public function set_quantity(float $quantity): void { $this->quantity = $quantity; }
	public function set_subtotal(int $amount): void { $this->subtotal = $amount; }
	public function set_total(int $amount): void { $this->total = $amount; }
	public function set_taxes(array $taxes): void { $this->taxes = $taxes; }
	public function get_product(): object { return $this->product; }
	public function get_product_id(): int { return 502; }
	public function get_variation_id(): int { return 0; }
	public function get_name(): string { return 'Bridge product'; }
	public function get_quantity(): float { return $this->quantity; }
	public function get_total(): int { return $this->total; }
	public function get_total_tax(): int { return array_sum($this->taxes['total'] ?? array()); }
	public function get_taxes(): array { return $this->taxes; }
}

class WC_Order {
	private static int $next_id = 8100;
	private int $id;
	private string $status = 'pending';
	private string $currency = 'IRR';
	private array $meta = array();
	private array $items = array();
	private array $refunds = array();
	private int $total = 0;
	private int $totalTax = 0;

	public function __construct() { $this->id = self::$next_id++; }
	public function get_id(): int { return $this->id; }
	public function set_created_via(string $value): void {}
	public function set_currency(string $currency): void { $this->currency = $currency; }
	public function get_currency(): string { return $this->currency; }
	public function set_billing_first_name(string $value): void {}
	public function set_billing_phone(string $value): void {}
	public function set_billing_address_1(string $value): void {}
	public function set_payment_method(string $value): void {}
	public function set_payment_method_title(string $value): void {}
	public function update_meta_data(string $key, mixed $value): void { $this->meta[$key] = $value; }
	public function delete_meta_data(string $key): void { unset($this->meta[$key]); }
	public function get_meta(string $key, bool $single = true): mixed { return $this->meta[$key] ?? ''; }
	public function add_item(object $item): void {
		if (method_exists($item, 'set_id')) {
			$item->set_id(count($this->items) + 1);
		}
		$this->items[count($this->items) + 1] = $item;
	}
	public function add_order_note(string $note): void {}
	public function set_discount_total(int $amount): void {}
	public function set_shipping_total(int $amount): void {}
	public function set_cart_tax(int $amount): void { $this->totalTax = $amount; }
	public function set_shipping_tax(int $amount): void {}
	public function set_total_tax(int $amount): void { $this->totalTax = $amount; }
	public function set_total(int $amount): void { $this->total = $amount; }
	public function save(): int { return $this->id; }
	public function update_status(string $status, string $note = ''): void { $this->status = $status; }
	public function get_status(): string { return $this->status; }
	public function get_items(string $type = 'line_item'): array { return 'line_item' === $type ? $this->items : array(); }
	public function get_date_created(): BridgeTestDate { return new BridgeTestDate(); }
	public function get_created_via(): string { return 'persian_invoice_studio'; }
	public function get_billing_first_name(): string { return 'Buyer'; }
	public function get_billing_last_name(): string { return ''; }
	public function get_billing_phone(): string { return '09120000000'; }
	public function get_billing_email(): string { return ''; }
	public function get_total_tax(): int { return $this->totalTax; }
	public function get_total(): int { return $this->total; }
	public function get_refunds(): array { return $this->refunds; }
	public function get_qty_refunded_for_item(int $itemId): float { return 0; }
	public function add_refund(WC_Order_Refund $refund): void { $this->refunds[] = $refund; }
}

final class WC_Order_Refund {
	private static int $next_id = 9100;
	private int $id;
	private array $meta = array();
	public function __construct() { $this->id = self::$next_id++; }
	public function get_id(): int { return $this->id; }
	public function get_meta(string $key, bool $single = true): mixed { return $this->meta[$key] ?? ''; }
	public function update_meta_data(string $key, mixed $value): void { $this->meta[$key] = $value; }
	public function save(): int { return $this->id; }
}

final class WP_Error {
	public function get_error_message(): string { return 'mock error'; }
}

$GLOBALS['mda_bridge_orders'] = array();
function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
function wc_get_product_id_by_sku(string $sku): int { return 'T-502' === $sku ? 502 : 0; }
function wc_get_product(int $id): BridgeTestProduct|false { return 502 === $id ? new BridgeTestProduct() : false; }
function get_woocommerce_currency(): string { return 'IRR'; }
function wc_format_decimal(mixed $value, int $dp = 2): string { return number_format((float) $value, $dp, '.', ''); }
function wc_create_order(array $args = array()): WC_Order {
	$order = new WC_Order();
	$GLOBALS['mda_bridge_orders'][$order->get_id()] = $order;
	return $order;
}
function wc_get_order(int $id): WC_Order|false { return $GLOBALS['mda_bridge_orders'][$id] ?? false; }
function wc_get_orders(array $args): array {
	foreach ($GLOBALS['mda_bridge_orders'] as $order) {
		if ($order->get_meta('_pis_manual_document_id') === ($args['meta_query'][0]['value'] ?? null)) {
			return array($order);
		}
	}
	return array();
}
function wc_create_refund(array $args): WC_Order_Refund|WP_Error {
	$order = wc_get_order((int) $args['order_id']);
	if (! $order) {
		return new WP_Error();
	}
	$refund = new WC_Order_Refund();
	$order->add_refund($refund);
	return $refund;
}

require dirname(__DIR__) . '/includes/class-mda-invoice-bridge.php';

$invoice = array('id' => 'manual-bridge-1', 'type' => 'buyer_invoice', 'number' => 'INV-1', 'status' => 'issued');
$payload = array(
	'customer' => array('name' => 'Buyer'),
	'items' => array(array('name' => 'Bridge product', 'sku' => 'T-502', 'quantity' => 1, 'price' => 1000)),
	'discount' => 0,
	'shipping' => 0,
	'tax_rate' => 10,
);
$result = malidev_accounting_sync_manual_document($invoice, $payload);
if ('linked' !== $result['status'] || $result['order_id'] < 1 || 1 !== count($GLOBALS['mda_bridge_orders'])) {
	throw new RuntimeException('Manual sales invoice did not create and link a WooCommerce order.');
}
$order = wc_get_order($result['order_id']);
if (! $order || 'processing' !== $order->get_status() || 1 !== (int) MDA_Database::connection()->query("SELECT COUNT(*) FROM mda_integration_outbox WHERE event_key='wc-sale-{$result['order_id']}-v1'")->fetchColumn()) {
	throw new RuntimeException('Manual invoice order did not enter the normal accounting outbox.');
}
$again = malidev_accounting_sync_manual_document($invoice, $payload);
if ($again['order_id'] !== $result['order_id'] || 1 !== count($GLOBALS['mda_bridge_orders'])) {
	throw new RuntimeException('Retry created a duplicate WooCommerce invoice order.');
}
$proforma = $invoice;
$proforma['id'] = 'manual-bridge-proforma';
$proforma['type'] = 'proforma_invoice';
if ('skipped' !== malidev_accounting_sync_manual_document($proforma, $payload)['status'] || 1 !== count($GLOBALS['mda_bridge_orders'])) {
	throw new RuntimeException('Pro-forma was incorrectly posted as a sale.');
}
$credit = $invoice;
$credit['id'] = 'manual-bridge-credit';
$credit['type'] = 'credit_note';
$creditPayload = $payload;
$creditPayload['items'] = array(
	array('name' => 'Bridge product', 'sku' => 'T-502', 'quantity' => 0.5, 'price' => 1000),
	array('name' => 'Bridge product', 'sku' => 'T-502', 'quantity' => 0.5, 'price' => 1000),
);
$creditPayload['reference_order_id'] = $result['order_id'];
$creditResult = malidev_accounting_sync_manual_document($credit, $creditPayload);
$creditAgain = malidev_accounting_sync_manual_document($credit, $creditPayload);
if ('linked' !== $creditResult['status'] || $creditResult['order_id'] !== $result['order_id'] || $creditAgain['refund_id'] !== $creditResult['refund_id'] || 1 !== count($order->get_refunds())) {
	throw new RuntimeException('Credit note refund did not link or retry idempotently.');
}
try {
	malidev_accounting_sync_manual_document(array_merge($invoice, array('id' => 'bad-sku')), array_merge($payload, array('items' => array(array('name' => 'Unknown', 'sku' => 'MISSING', 'quantity' => 1, 'price' => 1000)))));
	throw new RuntimeException('A manual invoice with an unmapped SKU was accepted.');
} catch (RuntimeException $expected) {
	if (! str_contains($expected->getMessage(), 'SKU')) {
		throw $expected;
	}
}

echo "OK: optional invoice bridge creates idempotent WooCommerce sales, queues accounting, skips pro-formas and idempotently refunds split credit-note lines.\n";
