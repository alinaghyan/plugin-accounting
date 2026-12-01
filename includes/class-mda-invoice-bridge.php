<?php
defined( 'ABSPATH' ) || exit;

/** Optional adapter for order-less documents issued by Persian Invoice Studio. */
final class MDA_Invoice_Bridge {
	private const DOCUMENT_META = '_pis_manual_document_id';
	private const CREDIT_META   = '_pis_manual_credit_note_id';
	private const CREDIT_LOCK   = '_pis_manual_credit_sync_lock_';

	public static function sync( array $document, array $payload ): array {
		$id     = sanitize_text_field( (string) ( $document['id'] ?? '' ) );
		$type   = sanitize_key( (string) ( $document['type'] ?? '' ) );
		$number = sanitize_text_field( (string) ( $document['number'] ?? '' ) );
		if ( '' === $id || '' === $number || 'issued' !== (string) ( $document['status'] ?? '' ) ) {
			throw new InvalidArgumentException( 'اطلاعات سند دستی برای اتصال به حسابداری معتبر نیست.' );
		}
		if ( 'proforma_invoice' === $type ) {
			return array( 'status' => 'skipped', 'order_id' => 0 );
		}
		if ( ! in_array( $type, array( 'buyer_invoice', 'official_invoice', 'credit_note' ), true ) ) {
			throw new InvalidArgumentException( 'نوع سند دستی برای ثبت مالی پشتیبانی نمی‌شود.' );
		}
		if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'MDA_Outbox_Service' ) || ! function_exists( 'wc_get_order' ) ) {
			throw new RuntimeException( 'WooCommerce و سرویس حسابداری برای همگام‌سازی فاکتور دستی در دسترس نیستند.' );
		}
		if ( 'credit_note' === $type ) {
			return self::sync_credit_note( $document, $payload );
		}
		return self::sync_invoice( $document, $payload );
	}

	private static function sync_invoice( array $document, array $payload ): array {
		$existing = self::invoice_order( (string) $document['id'] );
		if ( $existing ) {
			MDA_Outbox_Service::enqueue_order( $existing );
			return array( 'status' => 'linked', 'order_id' => (int) $existing->get_id() );
		}
		$currency = strtoupper( (string) get_woocommerce_currency() );
		if ( ! in_array( $currency, array( 'IRR', 'IRT' ), true ) ) {
			throw new RuntimeException( 'برای ثبت فاکتور دستی، واحد پول فروشگاه باید IRR یا IRT باشد.' );
		}
		$amounts  = self::amounts( $payload );
		$customer = (array) ( $payload['customer'] ?? array() );
		$rawItems = (array) ( $payload['items'] ?? array() );
		if ( ! $rawItems ) {
			throw new InvalidArgumentException( 'فاکتور دستی باید دست‌کم یک ردیف کالا داشته باشد.' );
		}

		$items    = array();
		$subtotal = 0;
		foreach ( $rawItems as $row ) {
			$row  = (array) $row;
			$sku  = trim( sanitize_text_field( (string) ( $row['sku'] ?? '' ) ) );
			$qty  = (float) ( $row['quantity'] ?? 0 );
			$name = sanitize_text_field( (string) ( $row['name'] ?? '' ) );
			if ( '' === $sku || $qty <= 0 || '' === $name || ! function_exists( 'wc_get_product_id_by_sku' ) ) {
				throw new InvalidArgumentException( 'هر ردیف فاکتور باید نام، تعداد مثبت و SKU معتبر داشته باشد.' );
			}
			$product_id = (int) wc_get_product_id_by_sku( $sku );
			$product    = $product_id ? wc_get_product( $product_id ) : false;
			if ( ! $product || ! $product->exists() ) {
				throw new RuntimeException( 'SKU «' . $sku . '» به محصول فعالی در ووکامرس متصل نیست؛ فاکتور همگام نشد.' );
			}
			$raw_minor = self::minor( $qty * (float) ( $row['price'] ?? 0 ) );
			$subtotal  = self::safe_add( $subtotal, $raw_minor );
			$items[]   = array( 'product' => $product, 'quantity' => $qty, 'raw_minor' => $raw_minor, 'sku' => $sku );
		}

		$discount  = self::minor( (float) $amounts['discount'] );
		$shipping  = self::minor( (float) $amounts['shipping'] );
		$tax       = self::minor( (float) $amounts['tax'] );
		$total     = self::minor( (float) $amounts['total'] );
		$discounts = self::allocate( $discount, array_column( $items, 'raw_minor' ), $subtotal );
		$product_total = 0;
		foreach ( $items as $index => &$item ) {
			$item['net_minor'] = $item['raw_minor'] - $discounts[ $index ];
			$product_total     = self::safe_add( $product_total, $item['net_minor'] );
		}
		unset( $item );
		if ( self::safe_add( self::safe_add( $product_total, $shipping ), $tax ) !== $total ) {
			throw new RuntimeException( 'مبالغ فاکتور دستی با دقت واحد پول فروشگاه سازگار نیست؛ سفارش حسابداری ساخته نشد.' );
		}

		$tax_base       = self::safe_add( $product_total, $shipping );
		$product_tax    = $tax_base > 0 ? self::mul_div_round( $tax, $product_total, $tax_base ) : 0;
		$shipping_tax   = $tax - $product_tax;
		$line_taxes     = self::allocate( $product_tax, array_column( $items, 'net_minor' ), $product_total );
		$order          = wc_create_order( array( 'status' => 'pending', 'created_via' => 'persian_invoice_studio' ) );
		if ( is_wp_error( $order ) || ! $order instanceof WC_Order ) {
			throw new RuntimeException( is_wp_error( $order ) ? $order->get_error_message() : 'ساخت سفارش ووکامرس ناموفق بود.' );
		}
		$order->set_created_via( 'persian_invoice_studio' );
		$order->set_currency( $currency );
		$order->set_billing_first_name( sanitize_text_field( (string) ( $customer['name'] ?? '' ) ) );
		$order->set_billing_phone( sanitize_text_field( (string) ( $customer['phone'] ?? '' ) ) );
		$order->set_billing_address_1( sanitize_text_field( (string) ( $customer['address'] ?? '' ) ) );
		$order->set_payment_method( 'mda_invoice_studio' );
		$order->set_payment_method_title( 'فاکتور دستی' );
		$order->update_meta_data( self::DOCUMENT_META, (string) $document['id'] );
		$order->update_meta_data( '_mda_sales_warehouse_id', MDA_Settings::online_warehouse_id() );
		$order->update_meta_data( '_mda_manual_order', 'invoice_studio' );
		$order->update_meta_data( '_mda_created_by_user_id', (int) ( $document['created_by'] ?? 0 ) );

		foreach ( $items as $index => $line ) {
			$item = new WC_Order_Item_Product();
			$item->set_product( $line['product'] );
			$item->set_quantity( $line['quantity'] );
			$item->set_subtotal( $line['raw_minor'] );
			$item->set_total( $line['net_minor'] );
			$item->set_taxes( array( 'subtotal' => array( 0 => $line_taxes[ $index ] ), 'total' => array( 0 => $line_taxes[ $index ] ) ) );
			$order->add_item( $item );
		}
		if ( $shipping > 0 ) {
			$shipping_item = new WC_Order_Item_Shipping();
			$shipping_item->set_method_title( 'ارسال فاکتور دستی' );
			$shipping_item->set_method_id( 'manual' );
			$shipping_item->set_total( $shipping );
			$shipping_item->set_taxes( array( 'total' => array( 0 => $shipping_tax ) ) );
			$order->add_item( $shipping_item );
		}
		$order->set_discount_total( $discount );
		$order->set_shipping_total( $shipping );
		$order->set_cart_tax( $product_tax );
		$order->set_shipping_tax( $shipping_tax );
		$order->set_total_tax( $tax );
		$order->set_total( $total );
		$order->save();
		$order->add_order_note( 'سفارش از فاکتور دستی ' . sanitize_text_field( (string) $document['number'] ) . ' در افزونه Persian Invoice Studio ساخته شد.' );
		$order->update_status( 'processing', 'فاکتور دستی برای ثبت در حسابداری به سفارش ووکامرس تبدیل شد.' );
		MDA_Outbox_Service::enqueue_order( $order );
		return array( 'status' => 'linked', 'order_id' => (int) $order->get_id() );
	}

	private static function sync_credit_note( array $document, array $payload ): array {
		$order_id = (int) ( $payload['reference_order_id'] ?? 0 );
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Order ) {
			throw new RuntimeException( 'شماره مرجع برگشت به فاکتور متصل به سفارش ووکامرس پیدا نشد.' );
		}
		foreach ( $order->get_refunds() as $refund ) {
			if ( (string) $refund->get_meta( self::CREDIT_META, true ) === (string) $document['id'] ) {
				return array( 'status' => 'linked', 'order_id' => $order_id, 'refund_id' => (int) $refund->get_id() );
			}
		}
		$lock_key = self::CREDIT_LOCK . sanitize_key( (string) $document['id'] );
		if ( $order->get_meta( $lock_key, true ) ) {
			throw new RuntimeException( 'برای این برگشت یک تلاش نیمه‌تمام ثبت شده است. پیش از تلاش دوباره، برگشت‌های سفارش را در ووکامرس بررسی کنید تا برگشت تکراری ایجاد نشود.' );
		}
		$amounts = self::amounts( $payload );
		if ( self::minor( (float) $amounts['discount'] ) !== 0 || self::minor( (float) $amounts['shipping'] ) !== 0 ) {
			throw new RuntimeException( 'برگشت دستی با تخفیف یا ارسال باید توسط حسابدار بررسی شود.' );
		}
		$line_items = array();
		$expected   = 0;
		foreach ( (array) ( $payload['items'] ?? array() ) as $line ) {
			$line = (array) $line;
			$sku  = trim( sanitize_text_field( (string) ( $line['sku'] ?? '' ) ) );
			$qty  = (float) ( $line['quantity'] ?? 0 );
			if ( '' === $sku || $qty <= 0 ) {
				throw new InvalidArgumentException( 'هر ردیف برگشت باید SKU و تعداد مثبت داشته باشد.' );
			}
			$found = false;
			foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
				$product = $item->get_product();
				if ( ! $product || (string) $product->get_sku() !== $sku ) {
					continue;
				}
				$already_selected = (float) ( $line_items[ (int) $item_id ]['qty'] ?? 0 );
				$remaining = (float) $item->get_quantity() - abs( (float) $order->get_qty_refunded_for_item( $item_id ) ) - $already_selected;
				if ( $qty <= 0 || $qty > $remaining ) {
					continue;
				}
				$original_qty = (float) $item->get_quantity();
				$refund_total = self::minor( (float) $item->get_total() * $qty / $original_qty );
				$refund_tax   = self::minor( (float) $item->get_total_tax() * $qty / $original_qty );
				if ( self::minor( $qty * (float) ( $line['price'] ?? 0 ) ) !== $refund_total ) {
					throw new RuntimeException( 'مبلغ ردیف برگشت با مبلغ کالای فاکتور اصلی برابر نیست؛ بررسی دستی لازم است.' );
				}
				$taxes = array();
				foreach ( (array) ( $item->get_taxes()['total'] ?? array() ) as $rate_id => $tax_amount ) {
					$taxes[ $rate_id ] = self::minor( (float) $tax_amount * $qty / $original_qty );
				}
				$expected = self::safe_add( $expected, self::safe_add( $refund_total, array_sum( $taxes ) ) );
				if ( isset( $line_items[ (int) $item_id ] ) ) {
					$existing = $line_items[ (int) $item_id ];
					foreach ( $taxes as $rate_id => $tax_amount ) {
						$taxes[ $rate_id ] = self::safe_add( (int) ( $existing['refund_tax'][ $rate_id ] ?? 0 ), $tax_amount );
					}
					$refund_total = self::safe_add( (int) $existing['refund_total'], $refund_total );
					$qty          = (float) $existing['qty'] + $qty;
				}
				$line_items[ (int) $item_id ] = array( 'qty' => $qty, 'refund_total' => $refund_total, 'refund_tax' => $taxes );
				$found    = true;
				break;
			}
			if ( ! $found ) {
				throw new RuntimeException( 'SKU یا تعداد ردیف برگشت با فاکتور اصلی قابل تطبیق نیست.' );
			}
		}
		if ( ! $line_items || self::minor( (float) $amounts['total'] ) !== $expected ) {
			throw new RuntimeException( 'جمع برگشت دستی با مبلغ قابل برگشت سفارش برابر نیست؛ بررسی دستی لازم است.' );
		}
		$order->update_meta_data( $lock_key, gmdate( 'c' ) );
		$order->save();
		$result = wc_create_refund(
			array(
				'order_id'       => $order_id,
				'amount'         => $expected,
				'reason'         => 'برگشت از فروش ' . sanitize_text_field( (string) $document['number'] ),
				'refund_payment' => false,
				'restock_items'  => true,
				'line_items'     => $line_items,
			)
		);
		if ( is_wp_error( $result ) || ! $result instanceof WC_Order_Refund ) {
			throw new RuntimeException( is_wp_error( $result ) ? $result->get_error_message() : 'ساخت برگشت ووکامرس ناموفق بود.' );
		}
		$result->update_meta_data( self::CREDIT_META, (string) $document['id'] );
		$result->save();
		$order->delete_meta_data( $lock_key );
		$order->save();
		return array( 'status' => 'linked', 'order_id' => $order_id, 'refund_id' => (int) $result->get_id() );
	}

	private static function invoice_order( string $document_id ) {
		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'return'     => 'objects',
				'meta_query' => array( array( 'key' => self::DOCUMENT_META, 'value' => $document_id ) ),
			)
		);
		return $orders[0] ?? false;
	}

	private static function amounts( array $payload ): array {
		$subtotal = 0.0;
		foreach ( (array) ( $payload['items'] ?? array() ) as $item ) {
			$subtotal += (float) ( $item['quantity'] ?? 0 ) * (float) ( $item['price'] ?? 0 );
		}
		$discount = min( (float) ( $payload['discount'] ?? 0 ), $subtotal );
		$shipping = (float) ( $payload['shipping'] ?? 0 );
		$tax      = round( ( $subtotal - $discount + $shipping ) * (float) ( $payload['tax_rate'] ?? 0 ) / 100, 2 );
		return array( 'subtotal' => $subtotal, 'discount' => $discount, 'shipping' => $shipping, 'tax' => $tax, 'total' => $subtotal - $discount + $shipping + $tax );
	}

	private static function minor( float $amount ): int {
		if ( ! is_finite( $amount ) || $amount < 0 || abs( $amount - round( $amount ) ) > 0.00001 || $amount > PHP_INT_MAX ) {
			throw new InvalidArgumentException( 'مبلغ سند باید عدد صحیح در واحد پول فروشگاه باشد.' );
		}
		return (int) round( $amount );
	}

	private static function allocate( int $amount, array $weights, int $total ): array {
		$parts = array();
		$used  = 0;
		$last  = count( $weights ) - 1;
		foreach ( $weights as $index => $weight ) {
			$part     = $index === $last ? $amount - $used : ( $total > 0 ? self::mul_div_round( $amount, (int) $weight, $total ) : 0 );
			$parts[]  = $part;
			$used     = self::safe_add( $used, $part );
		}
		return $parts;
	}

	private static function mul_div_round( int $a, int $b, int $divisor ): int {
		if ( $a < 0 || $b < 0 || $divisor < 1 || ( $a > 0 && $b > intdiv( PHP_INT_MAX, $a ) ) ) {
			throw new OverflowException( 'محاسبه مبلغ فاکتور بیش از ظرفیت عدد صحیح است.' );
		}
		$product = $a * $b;
		$quotient = intdiv( $product, $divisor );
		$remainder = $product % $divisor;
		return $remainder >= intdiv( $divisor, 2 ) + ( $divisor % 2 ) ? $quotient + 1 : $quotient;
	}

	private static function safe_add( int $a, int $b ): int {
		if ( $b > 0 && $a > PHP_INT_MAX - $b ) {
			throw new OverflowException( 'جمع مبالغ فاکتور بیش از ظرفیت عدد صحیح است.' );
		}
		return $a + $b;
	}
}
