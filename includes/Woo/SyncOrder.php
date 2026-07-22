<?php

namespace Pixeldev\SquareWooSync\Woo;

if (! defined('ABSPATH')) {
    exit;
}

use Pixeldev\SquareWooSync\Logger\Logger;
use Pixeldev\SquareWooSync\REST\OrdersController;
use Pixeldev\SquareWooSync\Square\SquareHelper;
use Pixeldev\SquareWooSync\Common\Helpers;
use WC_Order;

/**
 * Handle order and inventory synchronisation between WooCommerce and Square.
 */
class SyncOrder
{
    /**
     * Register WordPress / WooCommerce hooks.
     *
     * @return void
     */
    public function init(): void
    {
        if (! class_exists('WooCommerce')) {
            return;
        }

        add_filter('woocommerce_order_actions',  [$this, 'add_square_sync_order_action'], 50, 2);
        add_action('woocommerce_order_action_squarewoosync_sync_order_to_square', [$this, 'handle_square_sync_order_action'], 10, 1);
        add_action('woocommerce_order_status_changed', [$this, 'create_square_order_after_woo_order'], 20, 4);
        add_action('woocommerce_order_status_changed', [$this, 'update_square_stock'], 10, 4);

        add_action('woocommerce_checkout_order_processed',            [$this, 'create_square_order_after_checkout_order'], 10, 1);
        add_action('woocommerce_store_api_checkout_order_processed',  [$this, 'create_square_order_after_checkout_order'], 10, 1);

        add_action('woocommerce_checkout_create_order', [$this, 'set_order_meta'], 10, 2);
    }

    /**
     * Add “Sync order to Square” to the order-actions dropdown.
     *
     * @param array<string,string> $actions Existing actions.
     * @param WC_Order             $order   Current order.
     * @return array<string,string>
     */
    public function add_square_sync_order_action(array $actions, $order): array
    {
        $actions['squarewoosync_sync_order_to_square'] = __('Sync order to Square', 'squarewoosync');
        return $actions;
    }

    /**
     * Manual order-action callback. Queues an async job if not already queued.
     *
     * @param WC_Order|int $order Order object or ID.
     * @return void
     */
    public function handle_square_sync_order_action($order): void
    {
        error_log('[SquareSync] Manual order sync action triggered');

        if (! $order instanceof WC_Order) {
            error_log('[SquareSync] Converting order parameter to WC_Order object');
            $order = wc_get_order($order);
            if (! $order) {
                error_log('[SquareSync] ERROR: Could not retrieve order object');
                return;
            }
        }

        $order_id = $order->get_id();
        error_log("[SquareSync] Processing manual sync for Order #{$order_id}");

        try {
            // Queue order sync job via Action Scheduler
            error_log("[SquareSync] Queueing order sync for Order #{$order_id}");
            as_enqueue_async_action('sws_run_order_sync', [$order_id], 'sws_orders');
            error_log("[SquareSync] Successfully queued order sync for Order #{$order_id}");

            $order->add_order_note(__('SquareSync: order scheduled for synchronisation with Square.', 'squarewoosync'));
            error_log("[SquareSync] Added order note to Order #{$order_id}");
        } catch (\Exception $e) {
            error_log("[SquareSync] ERROR: Failed to queue order sync for Order #{$order_id}: " . $e->getMessage());
            error_log("[SquareSync] Stack trace: " . $e->getTraceAsString());
            $order->add_order_note(__('SquareSync ERROR: Failed to queue order synchronisation. Check error logs.', 'squarewoosync'));
        }
    }

    /**
     * Save Square-related metadata at checkout.
     *
     * @param WC_Order             $order Order being created.
     * @param array<string,mixed>  $data  Raw checkout data.
     * @return void
     */
    public function set_order_meta(WC_Order $order, array $data): void
    {
        $order_locations = [];

        foreach ($order->get_items() as $item) {
            $product_id = $item->get_product_id();
            $locations  = get_post_meta($product_id, 'square_locations', true);

            if ($locations) {
                $order_locations = array_unique(array_merge(
                    $order_locations,
                    explode(',', $locations)
                ));
            }
        }

        if ($order_locations) {
            $order->update_meta_data('square_locations', implode(',', $order_locations));
        }

        if (function_exists('WC') && WC()->session) {
            // Capture pickup date and time from session
            $pickup_date = WC()->session->get('pickup_date', '');
            $pickup_time = WC()->session->get('pickup_time', '');

            \Pixeldev\SquareWooSync\Logger\DebugLogger::log(
                'PICKUP',
                'Saving pickup data from session to order',
                [
                    'order_id' => $order->get_id(),
                    'pickup_date' => $pickup_date,
                    'pickup_time' => $pickup_time,
                ],
                'info'
            );

            if (!empty($pickup_date)) {
                $order->update_meta_data('pickup_date', $pickup_date);
            }
            if (!empty($pickup_time)) {
                $order->update_meta_data('pickup_time', $pickup_time);
            }
        }

        $order->save();
    }

    /**
     * Schedule inventory sync when an order is refunded or cancelled.
     *
     * @param int         $order_id   Order ID.
     * @param string      $old_status Previous status.
     * @param string      $new_status New status.
     * @param WC_Order    $order      Order object.
     * @return void
     */
    public function update_square_stock(int $order_id, string $old_status = '', string $new_status = '', $order = null): void
    {
        $settings = get_option('square-woo-sync_settings', []);

        if (
            empty($settings['wooAuto']['isActive']) ||
            empty($settings['wooAuto']['stock'])
        ) {
            return;
        }

        if (
            in_array($old_status, ['processing', 'completed'], true) &&
            in_array($new_status, ['refunded', 'cancelled'], true)
        ) {
            // Schedule inventory sync job via Action Scheduler
            as_enqueue_async_action('sws_run_inventory_after_sale', [$order_id], 'sws_orders');
        }
    }

    /**
     * Push updated stock levels to Square for all linked items in an order.
     *
     * @param int $order_id Order ID whose stock should be synced.
     * @return void
     */
    public function sync_inventory_after_product_sold(int $order_id): void
    {
        $order     = wc_get_order($order_id);
        $settings  = get_option('square-woo-sync_settings', []);

        if (! $order) {
            return;
        }

        $uniqueProcessId      = wp_generate_uuid4();
        $has_linked_products  = false;
        $square_product_pairs = []; // [ square_id, woo_id ]

        foreach ($order->get_items() as $item) {
            $product = $item->get_product();

            if (! $product || ! $product->managing_stock()) {
                continue;
            }

            if ($product->is_type('variation')) {
                $parent    = wc_get_product($product->get_parent_id());
                $square_id = $parent ? $parent->get_meta('square_product_id') : null;
            } else {
                $square_id = $product->get_meta('square_product_id');
            }

            if (! $square_id) {
                continue;
            }

            $square_product_pairs[] = [
                'square_product_id' => $square_id,
                'woo_product_id'    => $product->get_id(),
            ];
            $has_linked_products = true;
        }

        if ($has_linked_products) {
            Logger::log('info', 'Initiating inventory sync from WooCommerce to Square');
            $order->add_order_note('Inventory sync started.');
        }

        $update_all_locations = ! empty($settings['wooAuto']['allLocationsStock']);
        $locations            = $update_all_locations ? [] : [$settings['location']];

        $after_locations = function ($locations) use (
            $square_product_pairs,
            $settings,
            $uniqueProcessId,
            $order
        ): void {
            SquareHelper::queue_request(
                '/catalog/batch-retrieve',
                'POST',
                ['object_ids' => array_column($square_product_pairs, 'square_product_id')],
                null,
                function ($resp) use ($square_product_pairs, $settings, $locations, $uniqueProcessId, $order): void {
                    $this->construct_inventory_changes($resp, $square_product_pairs, $settings, $locations, $uniqueProcessId);

                    // Log remaining stock.
                    $message = array_reduce(
                        $square_product_pairs,
                        static function (string $carry, array $pair): string {
                            $p      = wc_get_product($pair['woo_product_id']);
                            $stock  = $p ? $p->get_stock_quantity() : 0;
                            $name   = $p ? $p->get_name() : 'Unknown';
                            return $carry . sprintf('%s: %d; ', $name, $stock);
                        },
                        ''
                    );
                    $order->add_order_note("Inventory sync success. Stock remaining: {$message}");
                }
            );
        };

        if ($update_all_locations) {
            SquareHelper::queue_request('/locations', 'GET', [], null, function ($loc_resp) use ($after_locations) {
                if ($loc_resp['success']) {
                    $ids = array_column($loc_resp['data']['locations'], 'id');
                    $after_locations($ids);
                }
            });
        } else {
            $after_locations($locations);
        }
    }

    /**
     * Build and send inventory adjustments to Square.
     *
     * @param array<string,mixed>              $response            Square catalog response.
     * @param array<int,array<string,int>>     $square_product_ids  List of square/woo pairs.
     * @param array<string,mixed>              $settings            Plugin settings.
     * @param array<int,string>                $locations           Square location IDs.
     * @param string                           $uniqueProcessId     Log correlation ID.
     * @return void
     */
    private function construct_inventory_changes(
        array  $response,
        array  $square_product_ids,
        array  $settings,
        array  $locations,
        string $uniqueProcessId
    ): void {
        if (! $response['success'] || empty($response['data']['objects'])) {
            Logger::log('info', 'No valid objects returned from Square API.', ['process_id' => $uniqueProcessId]);
            return;
        }

        $changes          = [];
        $updated_products = [];

        foreach ($square_product_ids as $pair) {
            $square_id = $pair['square_product_id'];
            $woo_id    = $pair['woo_product_id'];
            $product   = wc_get_product($woo_id);

            if (! $product) {
                continue;
            }

            // Find matching variation in the Square response.
            foreach ($response['data']['objects'] as $sq_item) {
                foreach ($sq_item['item_data']['variations'] ?? [] as $variation) {
                    $match =
                        ($product->is_type('simple') && (
                            ($vid = $product->get_meta('square_variation_id')) ? $variation['id'] === $vid
                            : $variation['item_variation_data']['item_id'] === $square_id
                        )) ||
                        ($product->is_type('variation') && $variation['id'] === $square_id);

                    if (! $match) {
                        continue;
                    }

                    $qty = $product->get_stock_quantity();
                    if ($qty === null) {
                        continue;
                    }

                    foreach ($locations as $loc) {
                        $changes[] = [
                            'physical_count' => [
                                'quantity'         => (string) $qty,
                                'occurred_at'      => current_time('c'),
                                'location_id'      => $loc,
                                'catalog_object_id' => $variation['id'],
                                'state'            => 'IN_STOCK',
                            ],
                            'type' => 'PHYSICAL_COUNT',
                        ];

                        $updated_products[] = [
                            'product_id'     => $woo_id,
                            'product_name'   => $product->get_name(),
                            'location_id'    => $loc,
                            'stock_quantity' => $qty,
                        ];
                    }
                    break 2;
                }
            }
        }

        if (! $changes) {
            Logger::log('info', 'No valid inventory changes found to sync with Square.', ['process_id' => $uniqueProcessId]);
            return;
        }

        // When "Available" mode is on, the queued quantity is in Available units.
        // Add the current Square RESERVED_FOR_SALE per (catalog, location) so the
        // new IN_STOCK we push preserves the Available semantics across the roundtrip.
        if (Helpers::is_available_stock_enabled()) {
            $catalog_ids = [];
            $location_ids = [];
            foreach ($changes as $c) {
                $pc = $c['physical_count'] ?? [];
                if (!empty($pc['catalog_object_id'])) {
                    $catalog_ids[] = $pc['catalog_object_id'];
                }
                if (!empty($pc['location_id'])) {
                    $location_ids[] = $pc['location_id'];
                }
            }
            $reserved_map = Helpers::fetch_reserved_for_sale_map(new SquareHelper(), $catalog_ids, $location_ids);
            foreach ($changes as &$c) {
                $cid = $c['physical_count']['catalog_object_id'] ?? null;
                $lid = $c['physical_count']['location_id'] ?? null;
                if (!$cid || !$lid) {
                    continue;
                }
                $reserved = $reserved_map[$cid][$lid] ?? 0;
                if ($reserved > 0) {
                    $c['physical_count']['quantity'] = (string) ((float) $c['physical_count']['quantity'] + $reserved);
                }
            }
            unset($c);
        }

        $batches         = array_chunk($changes, 99);
        $product_batches = array_chunk($updated_products, 99);
        $total_batches   = count($batches);
        $completed       = 0;

        foreach ($batches as $i => $batch) {
            // Mark these items as originating from WooCommerce so the returning
            // Square webhook is skipped (prevents redundant round-trips).
            foreach ($batch as $change) {
                $catalogObjectId = $change['physical_count']['catalog_object_id'] ?? null;
                if ($catalogObjectId) {
                    set_transient('_from_woo_' . $catalogObjectId, true, 120);
                }
            }

            SquareHelper::queue_request(
                '/inventory/changes/batch-create',
                'POST',
                [
                    'idempotency_key' => wp_generate_uuid4(),
                    'changes'         => $batch,
                ],
                null,
                function ($resp) use (&$completed, $total_batches, $product_batches, $i, $uniqueProcessId): void {
                    if ($resp['success']) {
                        $details = array_map(
                            static fn($p) => "{$p['product_name']} (ID: {$p['product_id']}, Qty: {$p['stock_quantity']})",
                            $product_batches[$i]
                        );
                        Logger::log(
                            'success',
                            'Square inventory batch successfully updated. Products: ' . implode(', ', $details),
                            ['process_id' => $uniqueProcessId]
                        );
                    } else {
                        Logger::log(
                            'error',
                            'Failed to update Square inventory batch: ' . wp_json_encode($resp),
                            ['process_id' => $uniqueProcessId]
                        );
                    }
                }
            );
        }
    }

    /**
     * Background worker: create, pay and log a Square order corresponding to a Woo order.
     *
     * @param int $order_id Woo order ID.
     * @return void
     */
    public function create_order_in_background(int $order_id): void
    {
        $order = wc_get_order($order_id);

        if (
            ! $order ||
            (in_array($order->get_payment_method(), ['squaresync_credit', 'squaresync_cashapp'], true) && $order->get_total() > 0) ||
            get_transient("sws_order_processed_{$order_id}")
        ) {
            return;
        }

        // Prevent syncing orders that haven't been paid yet
        $order_status = $order->get_status();
        $invalid_statuses = ['failed', 'cancelled', 'pending-payment', 'refunded'];

        if (in_array($order_status, $invalid_statuses, true)) {
            Logger::log('info', "Skipping Square sync for Order #{$order_id} - order status is '{$order_status}'", [
                'order_id' => $order_id,
                'status' => $order_status
            ]);
            return;
        }

        set_transient("sws_order_processed_{$order_id}", true, 10 * MINUTE_IN_SECONDS);

        $process_id       = wp_generate_uuid4();
        $ordersController = new OrdersController();
        $square           = new SquareHelper();
        $location_id      = $ordersController->getLocationId($order);

        Logger::log('info', "Initiating order sync to Square for order #{$order_id}", ['process_id' => $process_id]);

        try {
            $square_customer_id = $ordersController->getOrCreateSquareCustomer($order, $square);

            if (isset($square_customer_id['error'])) {
                Logger::log('error', 'Square customer error: ' . $square_customer_id['error'], ['parent_id' => $process_id]);
                error_log("[SquareSync] Order #{$order_id}: Square customer creation/retrieval FAILED - " . json_encode($square_customer_id['error']));
            }

            $order_payload = $ordersController->prepareSquareOrderData($order, $square_customer_id, $location_id);
            $response      = $ordersController->createOrderInSquare($order_payload, $square);

            if (isset($response['error'])) {
                Logger::log('error', 'Square Orders API error: ' . $response['error'], ['parent_id' => $process_id]);
                error_log("[SquareSync] Order #{$order_id}: Square order creation FAILED - " . json_encode($response['error']));
                error_log("[SquareSync] Order #{$order_id}: Full Square API response: " . json_encode($response));

                // Add order note for visibility in WooCommerce admin
                $error_detail = is_array($response['error']) ? wp_json_encode($response['error']) : $response['error'];
                $order->add_order_note(
                    sprintf(
                        __('Square order sync failed: %s', 'squarewoosync'),
                        $error_detail
                    )
                );

                // Persist the failure so the Orders list "Square" column can show
                // "Failed" (with the reason) instead of a stuck "Queued".
                $order->update_meta_data('_square_sync_error', (string) $error_detail);
                $order->save();

                return;
            }

            $square_order    = $response['data']['order'] ?? [];
            $square_order_id = $square_order['id'] ?? null;
            if (! $square_order_id) {
                throw new \Exception('No Square order ID returned.');
            }

            /* Payments --------------------------------------------------------- */
            $tip_amount = $ordersController->extractTipAmount($order);

            $ordersController->payForOrder($square_order, $square, null, $location_id, $tip_amount);

            /* Persist meta ----------------------------------------------------- */
            $order->update_meta_data('square_data',     wp_json_encode(['order' => $response]));
            $order->update_meta_data('square_order_id', $square_order_id);
            $order->delete_meta_data('_square_sync_error');
            $order->save();

            do_action('squarewoosync_square_order_created', $square_order_id, $order_id);

            Logger::log('success', "Order and transaction created in Square for order #{$order_id}", ['parent_id' => $process_id]);
        } catch (\Throwable $e) {
            Logger::log('error', "Failed to create order in background for #{$order_id}: {$e->getMessage()}", ['parent_id' => $process_id]);

            // Persist the failure so the Orders list "Square" column reflects it.
            if ($order instanceof \WC_Order) {
                $order->update_meta_data('_square_sync_error', $e->getMessage());
                $order->save();
            }
        }
    }

    /**
     * Whether the Square payment gateway is enabled in its own settings.
     *
     * We deliberately read the stored gateway setting rather than
     * WC()->payment_gateways()->get_available_payment_gateways(). The latter
     * reflects request-context *availability*: it depends on the WC cart/session
     * and runs the woocommerce_available_payment_gateways filter (hooked by
     * WooCommerce core and many third-party plugins to hide gateways per
     * context). In status-change hooks — admin orders, cron, webhooks, or the
     * PayPal redirect return — that context is gone, so an enabled Square
     * gateway drops out of the "available" list and order sync was wrongly
     * skipped. Checking the enabled flag matches the intent expressed
     * throughout this class ("if the Square gateway is enabled...").
     *
     * @return bool
     */
    private function is_square_gateway_enabled(): bool
    {
        $gw = get_option('woocommerce_squaresync_credit_settings', []);
        return is_array($gw) && !empty($gw['enabled']) && 'yes' === $gw['enabled'];
    }

    /**
     * Auto-create Square order when Woo status changes (for admin-created orders).
     *
     * @param int        $order_id   Order ID.
     * @param string     $old_status Previous status.
     * @param string     $new_status New status.
     * @param WC_Order   $order      Order object.
     * @return void
     */
    public function create_square_order_after_woo_order(int $order_id, string $old_status = '', string $new_status = '', $order = null): void
    {
        $order = $order ?: wc_get_order($order_id);

        $square_credit_on = $this->is_square_gateway_enabled();
        $settings         = get_option('square-woo-sync_settings', []);

        // Check if order was created via any checkout method - these are handled by checkout hooks
        // EXCEPT for orders that were pending-payment (e.g., PayPal) and are now transitioning to a valid status
        $created_via = $order ? $order->get_created_via() : '';
        $checkout_methods = ['checkout', 'store-api', 'checkout-block', 'wc-api'];
        $is_checkout_order = in_array($created_via, $checkout_methods, true);
        // WooCommerce's pre-payment status slugs are 'pending' (awaiting payment)
        // and 'on-hold' (offline/authorize-only holds) — get_status() and this
        // hook's $old_status are stripped of the 'wc-' prefix, and there is no core
        // 'pending-payment' status. Redirect/off-site gateways (PayPal Payments,
        // etc.) sit in one of these until their callback returns, so we must match
        // both to recognise the later transition into a paid status. E.g. an
        // authorize-only PayPal order goes pending -> on-hold -> processing, and
        // the on-hold -> processing capture must not be treated as a plain checkout
        // order and skipped. ('pending-payment' kept for any custom status slug.)
        $was_pending_payment = in_array($old_status, ['pending', 'on-hold', 'pending-payment'], true);
        $already_synced = $order ? $order->get_meta('square_data') : false;

        // Allow checkout orders that were awaiting payment and haven't been synced yet
        // This handles redirect-based gateways like PayPal where payment confirmation comes later
        $is_delayed_payment_gateway = $is_checkout_order && $was_pending_payment && !$already_synced;

        // When a sync stage is configured (non-Square-gateway orders), checkout
        // orders are NOT skipped here: their checkout hook defers to this handler
        // so they sync when they transition INTO the configured stage (e.g. COD
        // reaches 'processing' only after checkout completes, after the checkout
        // hook has already fired).
        $stage_configured    = !$square_credit_on && !empty($settings['orders']['stage']);
        $skip_checkout_order = $is_checkout_order && !$is_delayed_payment_gateway && !$stage_configured;

        // Only sync once payment is actually complete. WooCommerce marks an order
        // paid (processing/completed, per wc_get_is_paid_statuses()) when the
        // gateway calls payment_complete(); pending and on-hold are NOT paid.
        // on-hold in particular covers offline gateways (BACS/cheque) and
        // authorize-only captures such as a PayPal authorization that has not been
        // captured yet. Because the sync marks the Square order paid via EXTERNAL
        // tender, creating it for an unpaid Woo order would record money that has
        // not been collected. A store that picks an explicit sync stage
        // (non-Square-gateway) opts out and syncs at its chosen status instead.
        $stage_match      = !$square_credit_on && !empty($settings['orders']['stage'])
            && $settings['orders']['stage'] === $new_status;
        $awaiting_payment = $order && !$stage_match && !$order->is_paid();

        if (
            ! $order ||
            $skip_checkout_order ||
            $awaiting_payment ||
            (in_array($order->get_payment_method(), ['squaresync_credit', 'squaresync_cashapp'], true) && $order->get_total() > 0) ||
            in_array($new_status, ['pending-release', 'draft', 'pending-payment', 'failed', 'cancelled', 'refunded'], true) ||
            $already_synced
        ) {
            return;
        }

        $order_total = $order->get_total();

        Logger::log('info', "Status change hook triggered for Order #{$order_id}", [
            'order_id' => $order_id,
            'old_status' => $old_status,
            'new_status' => $new_status,
            'order_total' => $order_total,
            'payment_method' => $order->get_payment_method(),
            'square_gateway_enabled' => $square_credit_on,
            'is_delayed_payment_gateway' => $is_delayed_payment_gateway
        ]);

        // If order used Square gateway for payment, let the gateway handle order creation
        // EXCEPT for $0 orders (WooCommerce doesn't use payment gateways for $0 orders)
        if (in_array($order->get_payment_method(), ['squaresync_credit', 'squaresync_cashapp'], true) && $order_total > 0) {
            Logger::log('info', "Skipping Order #{$order_id} - Square gateway will handle it (payment method: {$order->get_payment_method()}, total > 0)");
            return;
        }

        // If Square gateway is enabled, always sync orders (gateway handles Square payment orders, status change handles admin/other payment orders)
        // If Square gateway is NOT enabled, only sync if orders.enabled setting is true
        if (!$square_credit_on && empty($settings['orders']['enabled'])) {
            Logger::log('info', "Skipping Order #{$order_id} - order sync not enabled in settings", [
                'order_id' => $order_id,
                'square_gateway_enabled' => $square_credit_on,
                'orders_sync_enabled' => !empty($settings['orders']['enabled'])
            ]);
            return;
        }

        // Check stage requirement only if Square gateway is NOT enabled
        if (!$square_credit_on && !empty($settings['orders']['stage']) && $settings['orders']['stage'] !== $new_status) {
            Logger::log('info', "Skipping Order #{$order_id} - status '{$new_status}' doesn't match required stage '{$settings['orders']['stage']}'");
            return;
        }

        // Schedule the order sync job.
        $this->queue_order_sync_job($order);
    }

    /**
     * Queue the background job to sync a Woo order to Square.
     *
     * Centralises the queuing so every non-Square-gateway entry point (checkout +
     * status change) behaves the same.
     *
     * @param WC_Order $order Order to sync.
     * @return void
     */
    private function queue_order_sync_job(WC_Order $order): void
    {
        // Idempotency: never queue the same order twice (the checkout hook and a
        // status-change can both reach here for one order).
        if ($order->get_meta('_square_sync_queued')) {
            Logger::log('info', "Skipping Order #{$order->get_id()} - already queued for Square sync");
            return;
        }
        $order->update_meta_data('_square_sync_queued', time());

        $order->save();
        as_enqueue_async_action('sws_run_order_sync', [$order->get_id()], 'sws_orders');
    }

    /**
     * Auto-create Square order right after checkout (Store API or classic flow).
     *
     * @param WC_Order|int $order Order object or ID.
     * @return void
     */
    public function create_square_order_after_checkout_order($order): void
    {
        $order_id = is_object($order) ? $order->get_id() : absint($order);
        $order    = is_object($order) ? $order : wc_get_order($order_id);

        if (!$order) {
            Logger::log('error', "Order #{$order_id} not found in create_square_order_after_checkout_order");
            return;
        }

        // Skip if order uses Square payment gateway - it creates the Square order itself during payment processing
        // This prevents duplicate Square order creation when the gateway's process_payment() runs
        if (in_array($order->get_payment_method(), ['squaresync_credit', 'squaresync_cashapp'], true) && $order->get_total() > 0) {
            Logger::log('info', "Skipping Order #{$order_id} - Square payment gateway will handle Square order creation");
            return;
        }

        $order_total = $order->get_total();

        // Prevent syncing orders that haven't been paid yet. For redirect gateways
        // (e.g. PayPal) the order is still 'pending' when this checkout hook fires
        // — defer to create_square_order_after_woo_order(), which fires when the
        // gateway callback later moves the order into a paid status. Queuing here
        // would stamp the _square_sync_queued guard and block that later sync.
        // ($0 orders have nothing to pay, so 'pending' stays allowed for them.)
        $order_status = $order->get_status();
        $invalid_statuses = ['failed', 'cancelled', 'pending-payment', 'refunded'];
        if ($order_total > 0) {
            $invalid_statuses[] = 'pending';
        }

        if (in_array($order_status, $invalid_statuses, true)) {
            Logger::log('info', "Skipping Order #{$order_id} - order status is '{$order_status}' (not paid)", [
                'order_id' => $order_id,
                'status' => $order_status
            ]);
            return;
        }

        if (
            $order->get_meta('square_data') ||
            (in_array($order->get_payment_method(), ['squaresync_credit', 'squaresync_cashapp'], true) && $order->get_total() > 0)
        ) {
            Logger::log('info', "Skipping Order #{$order_id} - already synced or using Square gateway");
            return;
        }

        $square_credit_on = $this->is_square_gateway_enabled();
        $settings         = get_option('square-woo-sync_settings', []);

        // If a sync stage is configured (non-Square-gateway orders), don't create
        // the Square order at checkout when the order hasn't reached that stage
        // yet — defer to create_square_order_after_woo_order(), which fires when
        // the order transitions INTO the stage. At this point a COD order is still
        // 'pending'; WooCommerce moves it to 'processing'/'on-hold' afterwards.
        if (!$square_credit_on && !empty($settings['orders']['stage']) && $order->get_status() !== $settings['orders']['stage']) {
            Logger::log('info', "Deferring Order #{$order_id} - waiting for stage '{$settings['orders']['stage']}' (currently '{$order->get_status()}')", [
                'order_id' => $order_id,
            ]);
            return;
        }


        // If order used Square gateway for payment, let the gateway handle order creation
        // EXCEPT for $0 orders (WooCommerce doesn't use payment gateways for $0 orders)
        if (in_array($order->get_payment_method(), ['squaresync_credit', 'squaresync_cashapp'], true) && $order_total > 0) {
            Logger::log('info', "Skipping Order #{$order_id} - Square gateway will handle it (payment method: {$order->get_payment_method()}, total > 0)");
            return;
        }

        // If Square gateway is enabled, always sync orders (gateway handles Square payment orders, background job handles other payment methods)
        // If Square gateway is NOT enabled, only sync if orders.enabled setting is true
        if (!$square_credit_on && empty($settings['orders']['enabled'])) {
            Logger::log('info', "Skipping Order #{$order_id} - order sync not enabled in settings", [
                'order_id' => $order_id,
                'square_gateway_enabled' => $square_credit_on,
                'orders_sync_enabled' => !empty($settings['orders']['enabled'])
            ]);
            return;
        }

        // If Square gateway IS enabled, we always sync regardless of orders.enabled
        Logger::log('debug', "Order #{$order_id} will be synced to Square", [
            'order_id' => $order_id,
            'order_total' => $order_total,
            'payment_method' => $order->get_payment_method(),
            'square_gateway_enabled' => $square_credit_on,
            'orders_sync_enabled' => !empty($settings['orders']['enabled'])
        ]);

        // Schedule the order sync job.
        // queue_order_sync_job() guards against duplicate queuing.
        $this->queue_order_sync_job($order);
    }
}
