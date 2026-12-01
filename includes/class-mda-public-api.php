<?php
/**
 * Optional PHP integration surface for other MaliDev plugins.
 *
 * @package MaliDev_Accounting
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'malidev_accounting_api_version' ) ) {
	function malidev_accounting_api_version(): string {
		return '1.0.0';
	}
}

if ( ! function_exists( 'malidev_accounting_api_available' ) ) {
	function malidev_accounting_api_available(): bool {
		return class_exists( 'MDA_Database' ) && MDA_Database::is_available() && class_exists( 'MDA_Sales_Service' );
	}
}

if ( ! function_exists( 'malidev_accounting_post_sale' ) ) {
	/**
	 * Post a WooCommerce-backed sale payload to the immutable accounting ledger.
	 *
	 * @param array $payload The validated payload accepted by MDA_Sales_Service::post_order_payload().
	 * @return array{sales_document_id:int,document_number:string,accounting_document_id:int,duplicate:bool,cogs_total_minor?:int}
	 */
	function malidev_accounting_post_sale( array $payload ): array {
		if ( ! malidev_accounting_api_available() ) {
			throw new RuntimeException( 'سرویس حسابداری برای ثبت فروش در دسترس نیست.' );
		}
		return MDA_Sales_Service::post_order_payload( $payload );
	}
}

if ( ! function_exists( 'malidev_accounting_sync_manual_document' ) ) {
	/**
	 * Optional integration with order-less Persian Invoice Studio documents.
	 *
	 * @return array{status:string,order_id:int,refund_id?:int}
	 */
	function malidev_accounting_sync_manual_document( array $document, array $payload ): array {
		if ( ! malidev_accounting_api_available() || ! class_exists( 'MDA_Invoice_Bridge' ) ) {
			throw new RuntimeException( 'سرویس همگام‌سازی فاکتور دستی در دسترس نیست.' );
		}
		return MDA_Invoice_Bridge::sync( $document, $payload );
	}
}
