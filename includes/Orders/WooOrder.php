<?php

namespace Pixeldev\SquareWooSync\Orders;

use Pixeldev\SquareWooSync\Square\SquareHelper;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

class WooOrder
{
    public static function init_hooks()
    {
        add_action('woocommerce_order_status_completed', [__CLASS__, 'schedule_square_order_completion'], 10, 1);
        add_action('woocommerce_order_status_refunded', [__CLASS__, 'schedule_square_order_cancellation'], 10, 1);
        add_action('woocommerce_order_status_cancelled', [__CLASS__, 'schedule_square_order_cancellation'], 10, 1);

        // Handle partial/full refunds for non-Square gateway orders
        add_action('woocommerce_order_refunded', [__CLASS__, 'handle_wc_refund_created'], 10, 2);
    }

    /**
     * Schedules a background job to update the Square order to COMPLETED.
     */
    public static function schedule_square_order_completion($order_id)
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        $settings = get_option('square-woo-sync_settings', []);

        // Ensure statusSyncWooToSquare is enabled.
        if (
            empty($settings['orders']['statusSyncWooToSquare'])
            || $settings['orders']['statusSyncWooToSquare'] !== true
        ) {
            return;
        }

        // Retrieve the Square order ID from a custom meta key.
        $square_order_id = $order->get_meta('square_order_id');
        if (empty($square_order_id)) {
            return;
        }

        // Optional: add a note so the admin knows we're scheduling an update.
        $order->add_order_note(
            sprintf(
                'A background job has been scheduled to update Square order %s to COMPLETED (including fulfillments).',
                $square_order_id
            )
        );

        // Schedule the background job via Action Scheduler
        as_enqueue_async_action(
            'sws_run_order_status_update',
            [$order_id, $square_order_id],
            'sws_orders'
        );
    }

    /**
     * The scheduled action callback.
     * 1) Fetch the latest Square order (to get current version + fulfillments).
     * 2) Mark any incomplete fulfillments -> COMPLETED.
     * 3) Mark the order state -> COMPLETED.
     * 4) PUT to Square using the updated 'order' object.
     */
    public static function handle_scheduled_square_order_completion($order_id, $square_order_id)
    {
        $settings = get_option('square-woo-sync_settings', []);

        if (
            empty($settings['orders']['statusSyncWooToSquare'])
            || $settings['orders']['statusSyncWooToSquare'] !== true
        ) {
            return;
        }

        $wc_order = wc_get_order($order_id);
        if (!$wc_order) {
            return;
        }

        // Double-check order is still completed (could have changed since job was scheduled)
        if ($wc_order->get_status() !== 'completed') {
            $wc_order->add_order_note(
                sprintf(
                    'Skipped updating Square order %s - WooCommerce order status changed to "%s".',
                    $square_order_id,
                    $wc_order->get_status()
                )
            );
            return;
        }

        // 1) Fetch the latest Square order to get version + fulfillments
        $square_helper = new SquareHelper();
        $get_response = $square_helper->square_api_request("/orders/{$square_order_id}", 'GET');

        // If we failed to get the Square order details or no version found, add a note and stop.
        if (
            !$get_response['success']
            || empty($get_response['data']['order']['version'])
        ) {
            $error_msg = !empty($get_response['error']) ? $get_response['error'] : 'No version found in the Square order.';
            $wc_order->add_order_note(
                sprintf(
                    'Could not update Square order %s to COMPLETED. Error: %s',
                    $square_order_id,
                    $error_msg
                )
            );
            return;
        }

        // Pull out the version and fulfillments from the response
        $square_order_version = $get_response['data']['order']['version'];
        $fulfillments         = $get_response['data']['order']['fulfillments'] ?? [];

        // 2) Mark any incomplete fulfillments as COMPLETED
        // If no fulfillments exist, $fulfillments might be an empty array, which is fine.
        foreach ($fulfillments as &$fulfillment) {
            if (!isset($fulfillment['state']) || $fulfillment['state'] !== 'COMPLETED') {
                $fulfillment['state'] = 'COMPLETED';
            }
        }
        unset($fulfillment);

        // 3) Prepare the PUT body: set order state -> COMPLETED, include updated fulfillments, version, location, etc.
        $put_body = [
            'order' => [
                'state'         => 'COMPLETED',
                'version'       => $square_order_version,
                'location_id'   => $settings['location'] ?? '',
                'fulfillments'  => $fulfillments,
            ],
            'idempotency_key' => uniqid('sq_order_', true),
        ];

        // 4) Send the PUT request to update the Square order
        $put_response = $square_helper->square_api_request("/orders/{$square_order_id}", 'PUT', $put_body);

        if (!empty($put_response['success']) && $put_response['success'] === true) {
            $wc_order->add_order_note(
                sprintf(
                    'Square order %s has been updated to COMPLETED (fulfillments also marked COMPLETED).',
                    $square_order_id
                )
            );
        } else {
            $error_msg = !empty($put_response['error']) ? $put_response['error'] : 'Unknown error.';
            $wc_order->add_order_note(
                sprintf(
                    'Failed to fully update Square order %s. Error: %s',
                    $square_order_id,
                    $error_msg
                )
            );
        }
    }

    /**
     * Schedules a background job to cancel the Square order (if still in OPEN state).
     * Triggered when WooCommerce order is refunded or cancelled.
     */
    public static function schedule_square_order_cancellation($order_id)
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        $settings = get_option('square-woo-sync_settings', []);

        // Ensure statusSyncWooToSquare is enabled.
        if (
            empty($settings['orders']['statusSyncWooToSquare'])
            || $settings['orders']['statusSyncWooToSquare'] !== true
        ) {
            return;
        }

        // Retrieve the Square order ID from a custom meta key.
        $square_order_id = $order->get_meta('square_order_id');
        if (empty($square_order_id)) {
            return;
        }

        $order->add_order_note(
            sprintf(
                'Attempting to cancel Square order %s (will only succeed if order is not yet COMPLETED).',
                $square_order_id
            )
        );

        // Run cancellation synchronously for immediate feedback
        self::handle_scheduled_square_order_cancellation($order_id, $square_order_id);
    }

    /**
     * Handle WooCommerce refund creation.
     * Creates corresponding refund record in Square for non-Square gateway orders.
     *
     * @param int $order_id WooCommerce order ID
     * @param int $refund_id WooCommerce refund ID
     */
    public static function handle_wc_refund_created($order_id, $refund_id)
    {
        $order = wc_get_order($order_id);
        $refund = wc_get_order($refund_id);

        if (!$order || !$refund) {
            return;
        }

        $settings = get_option('square-woo-sync_settings', []);

        // Check if status sync is enabled
        if (
            empty($settings['orders']['statusSyncWooToSquare'])
            || $settings['orders']['statusSyncWooToSquare'] !== true
        ) {
            return;
        }

        // Skip if order was paid via Square gateway - the gateway's process_refund() handles it
        $payment_method = $order->get_payment_method();
        if (in_array($payment_method, ['squaresync_credit', 'squaresync_cashapp'], true)) {
            return; // Square gateway handles its own refunds
        }

        // Check if this order has a Square order (was synced to Square)
        $square_order_id = $order->get_meta('square_order_id');
        if (!$square_order_id) {
            return; // No Square order exists
        }

        // Get refund amount
        $refund_amount = abs($refund->get_total());
        if ($refund_amount <= 0) {
            return;
        }

        // Create unlinked refund record in Square
        $square_helper = new SquareHelper();
        self::create_partial_external_refund($order, $square_helper, $refund_amount, $refund_id);
    }

    /**
     * Create a partial unlinked refund record in Square for a specific amount.
     *
     * @param \WC_Order $wc_order The WooCommerce order
     * @param SquareHelper $square_helper Square API helper
     * @param float $refund_amount The refund amount (in store currency, not cents)
     * @param int $wc_refund_id The WooCommerce refund ID
     */
    private static function create_partial_external_refund($wc_order, $square_helper, $refund_amount, $wc_refund_id)
    {
        $settings = get_option('square-woo-sync_settings', []);
        $location_id = $settings['location'] ?? '';

        if (empty($location_id)) {
            $wc_order->add_order_note('Cannot create Square refund record - Square location not configured.');
            return;
        }

        $currency = $wc_order->get_currency();

        // Convert to smallest currency unit (cents)
        $decimals = wc_get_price_decimals();
        $factor = (int) pow(10, $decimals);
        $refund_amount_cents = (int) round($refund_amount * $factor);

        // Get the original payment method name for the source description
        $payment_method_title = $wc_order->get_payment_method_title() ?: $wc_order->get_payment_method() ?: 'External';
        $order_number = $wc_order->get_order_number(); // May differ from ID if using sequential order numbers

        // Create unlinked refund with EXTERNAL destination
        $refund_data = [
            'idempotency_key'   => wp_generate_uuid4(),
            'amount_money'      => [
                'amount'   => $refund_amount_cents,
                'currency' => $currency,
            ],
            'location_id'       => $location_id,
            'destination_id'    => 'EXTERNAL',
            'unlinked'          => true,
            'reason'            => sprintf('WooCommerce refund #%d for order #%s', $wc_refund_id, $order_number),
            'external_details'  => [
                'type'   => 'OTHER',
                'source' => sprintf('WooCommerce #%s (%s)', $order_number, $payment_method_title),
            ],
        ];

        $refund_response = $square_helper->square_api_request('/refunds', 'POST', $refund_data);

        if (!empty($refund_response['success']) && !empty($refund_response['data']['refund'])) {
            $refund = $refund_response['data']['refund'];
            $refund_status = $refund['status'] ?? 'UNKNOWN';
            $refund_id = $refund['id'] ?? '';

            // Store refund info
            $existing_refunds = get_post_meta($wc_order->get_id(), 'square_refunds', true);
            if (!is_array($existing_refunds)) {
                $existing_refunds = [];
            }
            $existing_refunds[] = [
                'refund_id'     => $refund_id,
                'wc_refund_id'  => $wc_refund_id,
                'amount'        => $refund_amount,
                'currency'      => $currency,
                'status'        => $refund_status,
                'reason'        => $refund_data['reason'],
                'created_at'    => current_time('mysql'),
                'source'        => 'external_partial_refund',
            ];
            update_post_meta($wc_order->get_id(), 'square_refunds', $existing_refunds);

            $wc_order->add_order_note(
                sprintf(
                    'Square unlinked refund created for WC refund #%d. Amount: %s, Status: %s, Square Refund ID: %s',
                    $wc_refund_id,
                    wc_price($refund_amount),
                    $refund_status,
                    $refund_id
                )
            );
        } else {
            $error_msg = $refund_response['error'] ?? 'Unknown error';
            if (is_array($error_msg)) {
                $error_msg = $error_msg['detail'] ?? json_encode($error_msg);
            }
            $wc_order->add_order_note(
                sprintf(
                    'Could not create Square refund record for WC refund #%d. Error: %s',
                    $wc_refund_id,
                    $error_msg
                )
            );
        }
    }

    /**
     * Handler for cancelling a Square order and refunding the payment.
     * Only cancels order if it's still in OPEN state.
     * Refunds payment if there's remaining unrefunded amount.
     */
    public static function handle_scheduled_square_order_cancellation($order_id, $square_order_id)
    {
        $settings = get_option('square-woo-sync_settings', []);

        if (
            empty($settings['orders']['statusSyncWooToSquare'])
            || $settings['orders']['statusSyncWooToSquare'] !== true
        ) {
            return;
        }

        $wc_order = wc_get_order($order_id);
        if (!$wc_order) {
            return;
        }

        // Double-check order is still refunded/cancelled
        $current_status = $wc_order->get_status();
        if (!in_array($current_status, ['refunded', 'cancelled'], true)) {
            $wc_order->add_order_note(
                sprintf(
                    'Skipped cancelling Square order %s - WooCommerce order status changed to "%s".',
                    $square_order_id,
                    $current_status
                )
            );
            return;
        }

        $square_helper = new SquareHelper();

        // Handle payment refund first (if order was paid via Square)
        self::maybe_refund_square_payment($wc_order, $square_helper);

        // Then handle order cancellation
        $get_response = $square_helper->square_api_request("/orders/{$square_order_id}", 'GET');

        if (
            !$get_response['success']
            || empty($get_response['data']['order'])
        ) {
            $error_msg = !empty($get_response['error']) ? $get_response['error'] : 'Could not retrieve Square order.';
            $wc_order->add_order_note(
                sprintf(
                    'Could not cancel Square order %s. Error: %s',
                    $square_order_id,
                    $error_msg
                )
            );
            return;
        }

        $square_order = $get_response['data']['order'];
        $current_state = $square_order['state'] ?? '';
        $square_order_version = $square_order['version'] ?? null;

        $wc_order->add_order_note(
            sprintf('Square order %s current state: %s', $square_order_id, $current_state ?: 'unknown')
        );

        // COMPLETED orders cannot be modified in Square
        if ($current_state === 'COMPLETED') {
            $wc_order->add_order_note(
                sprintf(
                    'Square order %s is already COMPLETED and cannot be cancelled.',
                    $square_order_id
                )
            );
            return;
        }

        if ($current_state === 'CANCELED') {
            $wc_order->add_order_note(
                sprintf(
                    'Square order %s is already CANCELED.',
                    $square_order_id
                )
            );
            return;
        }

        // Only OPEN orders can be cancelled
        if ($current_state !== 'OPEN') {
            $wc_order->add_order_note(
                sprintf(
                    'Square order %s has state "%s" - only OPEN orders can be cancelled.',
                    $square_order_id,
                    $current_state
                )
            );
            return;
        }

        // Check if order has payments (tenders) - Square won't allow cancellation if payments exist
        $tenders = $square_order['tenders'] ?? [];
        if (!empty($tenders)) {
            $wc_order->add_order_note(
                sprintf(
                    'Square order %s has %d payment(s) attached - Square does not allow cancelling orders with payments. The refund has been recorded separately.',
                    $square_order_id,
                    count($tenders)
                )
            );
            return;
        }

        // Prepare the PUT body to cancel the order
        $put_body = [
            'order' => [
                'state'       => 'CANCELED',
                'version'     => $square_order_version,
                'location_id' => $settings['location'] ?? '',
            ],
            'idempotency_key' => uniqid('sq_cancel_', true),
        ];

        // Send the PUT request to cancel the Square order
        $put_response = $square_helper->square_api_request("/orders/{$square_order_id}", 'PUT', $put_body);

        if (!empty($put_response['success']) && $put_response['success'] === true) {
            $wc_order->add_order_note(
                sprintf(
                    'Square order %s has been updated to CANCELED.',
                    $square_order_id
                )
            );
        } else {
            $error_msg = !empty($put_response['error']) ? $put_response['error'] : 'Unknown error.';
            $wc_order->add_order_note(
                sprintf(
                    'Failed to cancel Square order %s. Error: %s',
                    $square_order_id,
                    $error_msg
                )
            );
        }
    }

    /**
     * Refund the Square payment or create refund record for EXTERNAL payments.
     *
     * @param \WC_Order $wc_order The WooCommerce order
     * @param SquareHelper $square_helper Square API helper
     */
    private static function maybe_refund_square_payment($wc_order, $square_helper)
    {
        $settings = get_option('square-woo-sync_settings', []);

        // Respect the "auto-refund on cancel/refund" toggle.
        // Default ON to preserve the long-standing behaviour for existing stores.
        $auto_refund_enabled = !isset($settings['orders']['autoRefundOnCancel'])
            || $settings['orders']['autoRefundOnCancel'] === true;

        if (!$auto_refund_enabled) {
            $wc_order->add_order_note(
                'Auto-refund on cancel/refund is disabled in SquareSync settings - no Square refund was issued. Refund manually in WooCommerce if required.'
            );
            return;
        }

        $payment_method = $wc_order->get_payment_method();
        $is_square_gateway = in_array($payment_method, ['squaresync_credit', 'squaresync_cashapp'], true);

        // For non-Square gateway orders, create unlinked refund based on order total
        if (!$is_square_gateway) {
            // Check if this order has a Square order
            $square_order_id = $wc_order->get_meta('square_order_id');
            if (!$square_order_id) {
                return; // No Square order exists
            }

            // Create unlinked refund for the remaining unrefunded amount
            self::create_external_refund_from_order($wc_order, $square_helper);
            return;
        }

        // For Square gateway orders, get payment data and refund the actual payment
        $square_data = $wc_order->get_meta('square_data');
        if (!$square_data) {
            return;
        }

        $square_data = json_decode($square_data, true);
        $payment_id = $square_data['payment']['data']['payment']['id'] ?? null;

        if (!$payment_id) {
            $wc_order->add_order_note('No Square payment ID found in order data - skipping payment refund.');
            return;
        }

        // Fetch current payment status from Square
        $payment_response = $square_helper->square_api_request("/payments/{$payment_id}", 'GET');

        if (!$payment_response['success'] || empty($payment_response['data']['payment'])) {
            $wc_order->add_order_note(
                sprintf('Could not fetch Square payment %s for refund check.', $payment_id)
            );
            return;
        }

        $payment = $payment_response['data']['payment'];
        $payment_status = $payment['status'] ?? '';

        // Can only refund COMPLETED payments
        if ($payment_status !== 'COMPLETED') {
            $wc_order->add_order_note(
                sprintf('Square payment %s has status "%s" - cannot refund.', $payment_id, $payment_status)
            );
            return;
        }

        $total_amount = $payment['amount_money']['amount'] ?? 0;
        $currency = $payment['amount_money']['currency'] ?? $wc_order->get_currency();
        $refunded_amount = $payment['refunded_money']['amount'] ?? 0;
        $remaining_amount = $total_amount - $refunded_amount;

        if ($remaining_amount <= 0) {
            $wc_order->add_order_note(
                sprintf('Square payment %s has already been fully refunded.', $payment_id)
            );
            return;
        }

        // Optionally hold back the Square processing fee so the merchant is not
        // out of pocket for fees Square does not return on a refund.
        $fee_note = '';
        $exclude_fee = !empty($settings['orders']['autoRefundExcludeFee']);
        if ($exclude_fee) {
            $decimals = wc_get_price_decimals();
            $factor   = (int) pow(10, $decimals);

            // Prefer Square's actual processing fee. It is only populated once the
            // payment has settled (typically 1-2 business days), so it is often
            // absent on same-day cancellations.
            $fee_cents = 0;
            if (!empty($payment['processing_fee']) && is_array($payment['processing_fee'])) {
                foreach ($payment['processing_fee'] as $pf) {
                    $fee_cents += (int) ($pf['amount_money']['amount'] ?? 0);
                }
            }

            if ($fee_cents > 0) {
                $fee_source = 'actual Square fee';
            } else {
                // Fall back to a configurable flat estimate (percent of the
                // payment total + a fixed per-transaction amount).
                $percent     = isset($settings['orders']['autoRefundFeePercent'])
                    ? (float) $settings['orders']['autoRefundFeePercent'] : 2.6;
                $fixed       = isset($settings['orders']['autoRefundFeeFixed'])
                    ? (float) $settings['orders']['autoRefundFeeFixed'] : 0.30;
                $fixed_cents = (int) round($fixed * $factor);
                $fee_cents   = (int) round($total_amount * ($percent / 100)) + $fixed_cents;
                $fee_source  = sprintf('estimated fee (%s%% + %s)', $percent, wc_price($fixed));
            }

            // Never hold back more than the amount available to refund.
            $fee_cents = min($fee_cents, $remaining_amount);

            if ($fee_cents > 0) {
                $remaining_amount -= $fee_cents;
                $fee_note = sprintf(
                    ' Processing fee of %s withheld (%s).',
                    wc_price($fee_cents / $factor),
                    $fee_source
                );
            }

            if ($remaining_amount <= 0) {
                $wc_order->add_order_note(
                    sprintf(
                        'Square payment %s not refunded - after withholding the processing fee (%s) there is nothing left to refund.',
                        $payment_id,
                        $fee_source
                    )
                );
                return;
            }
        }

        // Refund the remaining amount
        $refund_data = [
            'idempotency_key' => wp_generate_uuid4(),
            'payment_id'      => $payment_id,
            'amount_money'    => [
                'amount'   => $remaining_amount,
                'currency' => $currency,
            ],
            'reason' => sprintf('WooCommerce order #%d %s', $wc_order->get_id(), $wc_order->get_status()),
        ];

        // Add version token if available
        if (!empty($payment['version_token'])) {
            $refund_data['payment_version_token'] = $payment['version_token'];
        }

        $refund_response = $square_helper->square_api_request('/refunds', 'POST', $refund_data);

        if (!empty($refund_response['success']) && !empty($refund_response['data']['refund'])) {
            $refund = $refund_response['data']['refund'];
            $refund_status = $refund['status'] ?? 'UNKNOWN';
            $refund_id = $refund['id'] ?? '';

            // Store refund info
            $existing_refunds = get_post_meta($wc_order->get_id(), 'square_refunds', true);
            if (!is_array($existing_refunds)) {
                $existing_refunds = [];
            }
            $existing_refunds[] = [
                'refund_id'  => $refund_id,
                'amount'     => $remaining_amount / 100, // Convert back to decimal
                'currency'   => $currency,
                'status'     => $refund_status,
                'reason'     => $refund_data['reason'],
                'created_at' => current_time('mysql'),
                'source'     => 'order_cancellation',
            ];
            update_post_meta($wc_order->get_id(), 'square_refunds', $existing_refunds);

            // Format amount for display
            $decimals = wc_get_price_decimals();
            $factor = (int) pow(10, $decimals);
            $display_amount = $remaining_amount / $factor;

            $wc_order->add_order_note(
                sprintf(
                    'Square payment %s refunded. Amount: %s, Status: %s, Refund ID: %s.%s',
                    $payment_id,
                    wc_price($display_amount),
                    $refund_status,
                    $refund_id,
                    $fee_note
                )
            );
        } else {
            $error_msg = $refund_response['error'] ?? 'Unknown error';
            if (is_array($error_msg)) {
                $error_msg = $error_msg['detail'] ?? json_encode($error_msg);
            }
            $wc_order->add_order_note(
                sprintf('Failed to refund Square payment %s. Error: %s', $payment_id, $error_msg)
            );
        }
    }

    /**
     * Create an unlinked refund record in Square for EXTERNAL payments.
     * This is a bookkeeping record for payments made outside Square.
     * Skips if refunds have already been tracked locally (via partial refunds).
     *
     * @param \WC_Order $wc_order The WooCommerce order
     * @param SquareHelper $square_helper Square API helper
     * @param array $payment The Square payment data
     */
    private static function create_external_refund_record($wc_order, $square_helper, $payment)
    {
        $settings = get_option('square-woo-sync_settings', []);
        $location_id = $settings['location'] ?? '';

        if (empty($location_id)) {
            $wc_order->add_order_note('Cannot create refund record - Square location not configured.');
            return;
        }

        $payment_id = $payment['id'] ?? '';
        $total_amount = $payment['amount_money']['amount'] ?? 0;
        $currency = $payment['amount_money']['currency'] ?? $wc_order->get_currency();

        // Check locally tracked Square refunds (includes partial refunds we've already created)
        $existing_refunds = get_post_meta($wc_order->get_id(), 'square_refunds', true);
        $locally_refunded = 0;
        if (is_array($existing_refunds)) {
            foreach ($existing_refunds as $ref) {
                // Convert stored amount back to cents for comparison
                $decimals = wc_get_price_decimals();
                $factor = (int) pow(10, $decimals);
                $locally_refunded += (int) round(($ref['amount'] ?? 0) * $factor);
            }
        }

        $remaining_amount = $total_amount - $locally_refunded;

        if ($remaining_amount <= 0) {
            $wc_order->add_order_note(
                sprintf('Square refunds already tracked for full order amount - skipping additional refund record.')
            );
            return;
        }

        // Get the original payment method name for the source description
        $payment_method = $wc_order->get_payment_method();
        $payment_method_title = $wc_order->get_payment_method_title() ?: $payment_method ?: 'External';
        $order_number = $wc_order->get_order_number(); // May differ from ID if using sequential order numbers

        // Create unlinked refund with EXTERNAL destination
        // This creates a record in Square for payments made outside Square
        $refund_data = [
            'idempotency_key'   => wp_generate_uuid4(),
            'amount_money'      => [
                'amount'   => $remaining_amount,
                'currency' => $currency,
            ],
            'location_id'       => $location_id,
            'destination_id'    => 'EXTERNAL',
            'unlinked'          => true,
            'reason'            => sprintf('WooCommerce order #%s %s', $order_number, $wc_order->get_status()),
            'external_details'  => [
                'type'   => 'OTHER',
                'source' => sprintf('WooCommerce #%s (%s)', $order_number, $payment_method_title),
            ],
        ];

        $refund_response = $square_helper->square_api_request('/refunds', 'POST', $refund_data);

        if (!empty($refund_response['success']) && !empty($refund_response['data']['refund'])) {
            $refund = $refund_response['data']['refund'];
            $refund_status = $refund['status'] ?? 'UNKNOWN';
            $refund_id = $refund['id'] ?? '';

            // Store refund info
            $existing_refunds = get_post_meta($wc_order->get_id(), 'square_refunds', true);
            if (!is_array($existing_refunds)) {
                $existing_refunds = [];
            }
            $existing_refunds[] = [
                'refund_id'  => $refund_id,
                'amount'     => $remaining_amount / 100,
                'currency'   => $currency,
                'status'     => $refund_status,
                'reason'     => $refund_data['reason'],
                'created_at' => current_time('mysql'),
                'source'     => 'external_unlinked_refund',
            ];
            update_post_meta($wc_order->get_id(), 'square_refunds', $existing_refunds);

            $decimals = wc_get_price_decimals();
            $factor = (int) pow(10, $decimals);
            $display_amount = $remaining_amount / $factor;

            $wc_order->add_order_note(
                sprintf(
                    'Square unlinked refund record created. Amount: %s, Status: %s, Refund ID: %s, Source: %s',
                    wc_price($display_amount),
                    $refund_status,
                    $refund_id,
                    $payment_method_title
                )
            );
        } else {
            $error_msg = $refund_response['error'] ?? 'Unknown error';
            if (is_array($error_msg)) {
                $error_msg = $error_msg['detail'] ?? json_encode($error_msg);
            }
            $wc_order->add_order_note(
                sprintf(
                    'Could not create Square refund record. Error: %s (Unlinked refunds may require Square account authorization)',
                    $error_msg
                )
            );
        }
    }

    /**
     * Create an unlinked refund record in Square based on WooCommerce order total.
     * Used for non-Square gateway orders where we don't have Square payment data.
     *
     * @param \WC_Order $wc_order The WooCommerce order
     * @param SquareHelper $square_helper Square API helper
     */
    private static function create_external_refund_from_order($wc_order, $square_helper)
    {
        $settings = get_option('square-woo-sync_settings', []);
        $location_id = $settings['location'] ?? '';

        if (empty($location_id)) {
            $wc_order->add_order_note('Cannot create refund record - Square location not configured.');
            return;
        }

        $currency = $wc_order->get_currency();
        $order_total = $wc_order->get_total();

        // Convert to smallest currency unit (cents)
        $decimals = wc_get_price_decimals();
        $factor = (int) pow(10, $decimals);
        $total_amount_cents = (int) round($order_total * $factor);

        // Check locally tracked Square refunds (includes partial refunds we've already created)
        $existing_refunds = get_post_meta($wc_order->get_id(), 'square_refunds', true);
        $locally_refunded = 0;
        if (is_array($existing_refunds)) {
            foreach ($existing_refunds as $ref) {
                $locally_refunded += (int) round(($ref['amount'] ?? 0) * $factor);
            }
        }

        $remaining_amount = $total_amount_cents - $locally_refunded;

        if ($remaining_amount <= 0) {
            $wc_order->add_order_note('Square refunds already tracked for full order amount - skipping additional refund record.');
            return;
        }

        // Get the original payment method name for the source description
        $payment_method_title = $wc_order->get_payment_method_title() ?: $wc_order->get_payment_method() ?: 'External';
        $order_number = $wc_order->get_order_number(); // May differ from ID if using sequential order numbers

        // Create unlinked refund with EXTERNAL destination
        $refund_data = [
            'idempotency_key'   => wp_generate_uuid4(),
            'amount_money'      => [
                'amount'   => $remaining_amount,
                'currency' => $currency,
            ],
            'location_id'       => $location_id,
            'destination_id'    => 'EXTERNAL',
            'unlinked'          => true,
            'reason'            => sprintf('WooCommerce order #%s %s', $order_number, $wc_order->get_status()),
            'external_details'  => [
                'type'   => 'OTHER',
                'source' => sprintf('WooCommerce #%s (%s)', $order_number, $payment_method_title),
            ],
        ];

        $refund_response = $square_helper->square_api_request('/refunds', 'POST', $refund_data);

        if (!empty($refund_response['success']) && !empty($refund_response['data']['refund'])) {
            $refund = $refund_response['data']['refund'];
            $refund_status = $refund['status'] ?? 'UNKNOWN';
            $refund_id = $refund['id'] ?? '';

            // Store refund info
            $existing_refunds = get_post_meta($wc_order->get_id(), 'square_refunds', true);
            if (!is_array($existing_refunds)) {
                $existing_refunds = [];
            }
            $existing_refunds[] = [
                'refund_id'  => $refund_id,
                'amount'     => $remaining_amount / $factor,
                'currency'   => $currency,
                'status'     => $refund_status,
                'reason'     => $refund_data['reason'],
                'created_at' => current_time('mysql'),
                'source'     => 'external_order_refund',
            ];
            update_post_meta($wc_order->get_id(), 'square_refunds', $existing_refunds);

            $display_amount = $remaining_amount / $factor;

            $wc_order->add_order_note(
                sprintf(
                    'Square unlinked refund created. Amount: %s, Status: %s, Refund ID: %s, Source: %s',
                    wc_price($display_amount),
                    $refund_status,
                    $refund_id,
                    $payment_method_title
                )
            );
        } else {
            $error_msg = $refund_response['error'] ?? 'Unknown error';
            if (is_array($error_msg)) {
                $error_msg = $error_msg['detail'] ?? json_encode($error_msg);
            }
            $wc_order->add_order_note(
                sprintf(
                    'Could not create Square refund record. Error: %s (Unlinked refunds may require Square account authorization)',
                    $error_msg
                )
            );
        }
    }
}
