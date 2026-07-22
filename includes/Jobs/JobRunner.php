<?php

namespace Pixeldev\SquareWooSync\Jobs;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Registers the Action Scheduler hooks that execute background jobs.
 *
 * Each hook is enqueued with as_enqueue_async_action( $hook, $args, $group )
 * where $args are the job constructor arguments in positional order.
 *
 * Hook contract (hook -> group -> constructor signature):
 * - sws_run_product_import_chunk  -> square_imports          -> ProductImportJob($productItems, $dataToImport, $chunk_index = 0, $total_chunks = 1)
 * - sws_run_customer_import_chunk -> square_customers_import -> CustomerImportJob($customerIds, $importData = [], $chunk_index = 0, $total_chunks = 1)
 * - sws_run_customer_fetch        -> square_customers_import -> CustomerFetchJob($force = false)
 * - sws_run_product_export_chunk  -> square_exports          -> ProductExportJob($process_id, $post_ids)
 * - sws_run_order_sync            -> sws_orders              -> OrderSyncJob($order_id)
 * - sws_run_order_status_update   -> sws_orders              -> OrderStatusUpdateJob($order_id, $square_order_id)
 * - sws_run_inventory_after_sale  -> sws_orders              -> InventorySyncAfterSaleJob($order_id)
 * - sws_run_inventory_sync        -> square_imports          -> REST\InventorySyncController::run_sync() (no args)
 */
class JobRunner {

    /**
     * Wire every job hook to its job class.
     *
     * @return void
     */
    public static function register(): void {
        add_action('sws_run_product_import_chunk', static function ($productItems, $dataToImport, $chunk_index = 0, $total_chunks = 1) {
            (new ProductImportJob($productItems, $dataToImport, $chunk_index, $total_chunks))->handle();
        }, 10, 4);

        add_action('sws_run_customer_import_chunk', static function ($customerIds, $importData = [], $chunk_index = 0, $total_chunks = 1) {
            (new CustomerImportJob($customerIds, $importData, $chunk_index, $total_chunks))->handle();
        }, 10, 4);

        add_action('sws_run_customer_fetch', static function ($force = false) {
            (new CustomerFetchJob($force))->handle();
        }, 10, 1);

        add_action('sws_run_product_export_chunk', static function ($process_id, $post_ids) {
            (new ProductExportJob($process_id, $post_ids))->handle();
        }, 10, 2);

        add_action('sws_run_order_sync', static function ($order_id) {
            (new OrderSyncJob($order_id))->handle();
        }, 10, 1);

        add_action('sws_run_order_status_update', static function ($order_id, $square_order_id) {
            (new OrderStatusUpdateJob($order_id, $square_order_id))->handle();
        }, 10, 2);

        add_action('sws_run_inventory_after_sale', static function ($order_id) {
            (new InventorySyncAfterSaleJob($order_id))->handle();
        }, 10, 1);

        add_action('sws_run_inventory_sync', static function () {
            (new \Pixeldev\SquareWooSync\REST\InventorySyncController())->run_sync();
        }, 10, 0);
    }
}
