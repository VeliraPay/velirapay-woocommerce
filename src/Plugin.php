<?php

declare(strict_types=1);

namespace VeliraPay\WooCommerce;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Closure;
use VeliraPay\WooCommerce\Api\ApiException;
use VeliraPay\WooCommerce\Api\Client;
use VeliraPay\WooCommerce\Blocks\PaymentMethod;
use VeliraPay\WooCommerce\Orders\StatusSync;
use VeliraPay\WooCommerce\Orders\WooCommerceOrder;
use VeliraPay\WooCommerce\Orders\WooCommerceOrders;
use VeliraPay\WooCommerce\Webhooks\Handler;
use WC_Order;

defined('ABSPATH') || exit;

/**
 * Wires the gateway, the webhook receiver and the status sync into WordPress and WooCommerce.
 */
final class Plugin
{
    /**
     * The plugin's version, as in its header.
     */
    public const VERSION = '0.4.16';

    /**
     * The WP-Cron hook that polls pending orders.
     */
    public const SYNC_HOOK = 'velirapay_sync_pending_orders';

    /**
     * The WP-Cron hook that continues a pending-order snapshot.
     */
    public const SYNC_BATCH_HOOK = 'velirapay_sync_order_batch';

    /**
     * The option holding the remaining order IDs in the snapshot.
     */
    private const SYNC_QUEUE_OPTION = 'velirapay_sync_order_ids';

    /**
     * The WP-Cron hook that voids an invoice again, given the order ID, the invoice code and the attempt.
     */
    public const VOID_HOOK = 'velirapay_void_invoice';

    /**
     * How many minutes pass before each new attempt at a void that failed for a reason that may clear up.
     */
    private const VOID_RETRY_MINUTES = [1, 5, 15, 60];

    /**
     * The WP-Cron hook that applies the paid invoice a cancelled order's void found, given the order ID, once the
     * cancellation is through.
     */
    public const SETTLE_HOOK = 'velirapay_settle_paid_order';

    /**
     * The WP-Cron hook that looks up the invoices a request whose answer never came back made for a cancelled, trashed or
     * deleted order, and voids them, given the order ID and the try.
     */
    public const UNANSWERED_HOOK = 'velirapay_void_unanswered_invoice';

    /**
     * The order action that polls one order from its edit screen.
     */
    public const CHECK_STATUS_ACTION = 'velirapay_check_status';

    /**
     * The source every log entry is filed under.
     */
    public const LOG_SOURCE = 'velirapay';

    /**
     * How many days a pending order is polled for, matching how long VeliraPay retries a webhook.
     */
    private const SYNC_DAYS = 3;

    /**
     * The statuses of an order that waits for its payment. One another payment method failed on can still be paid with VeliraPay.
     */
    private const WAITING_STATUSES = ['pending', 'on-hold', 'failed'];

    /**
     * How many minutes past WooCommerce's hold stock window an order is kept while VeliraPay cannot be asked about it:
     * the 30-minute rate lock a customer may have started at the last moment, and an hour for the payment to confirm.
     */
    private const UNREACHABLE_GRACE_MINUTES = 90;

    /**
     * The transient saying VeliraPay could not be reached a moment ago, so the hold stock timer waits on it once a run.
     */
    private const UNREACHABLE_TRANSIENT = 'velirapay_api_unreachable';

    /**
     * The start of the transients holding what VeliraPay said refusing a mode's key, one per kind of request.
     */
    private const REFUSAL_TRANSIENT = 'velirapay_key_refused_';

    /**
     * The kinds of request a refusal is remembered for: reading invoices, creating or voiding them, and the requests that
     * need no permission, the coins on offer and the account.
     */
    private const REFUSAL_KINDS = ['get', 'post', 'key'];

    /**
     * The admin screens the plugin's notices show on: Plugins, WooCommerce's settings and its order lists.
     */
    private const NOTICE_SCREENS = ['plugins', 'woocommerce_page_wc-settings', 'woocommerce_page_wc-orders', 'edit-shop_order'];

    /**
     * The main plugin file.
     */
    private static string $file = '';

    /**
     * Register the hooks that run before WooCommerce is known to be active.
     */
    public static function boot(string $file): void
    {
        self::$file = $file;

        add_action('before_woocommerce_init', [self::class, 'declareCompatibility']);
        // Fired while plugins load, so it has to be listened for before then.
        add_action('woocommerce_blocks_loaded', [self::class, 'registerBlocksIntegration']);
        add_action('plugins_loaded', [self::class, 'init']);
        register_deactivation_hook($file, [self::class, 'deactivate']);
    }

    /**
     * Tell WooCommerce the plugin works with order tables and the block checkout.
     */
    public static function declareCompatibility(): void
    {
        if (class_exists(FeaturesUtil::class)) {
            FeaturesUtil::declare_compatibility('custom_order_tables', self::$file, true);
            FeaturesUtil::declare_compatibility('cart_checkout_blocks', self::$file, true);
        }
    }

    /**
     * Register everything else once WooCommerce has loaded.
     */
    public static function init(): void
    {
        if (! class_exists('WC_Payment_Gateway')) {
            add_action('admin_notices', [self::class, 'missingWooCommerceNotice']);

            return;
        }

        add_filter('woocommerce_payment_gateways', [self::class, 'registerGateway']);
        add_action('woocommerce_api_'.Gateway::ID, [self::class, 'receiveWebhook']);
        add_action('woocommerce_order_status_cancelled', [self::class, 'voidInvoiceOfCancelledOrder'], 10, 2);
        add_action('woocommerce_payment_complete', [self::class, 'voidInvoiceOfOrderPaidAnotherWay']);
        add_action('woocommerce_order_status_changed', [self::class, 'voidInvoiceOnPaidStatus'], 10, 4);
        add_action(self::VOID_HOOK, [self::class, 'retryVoid'], 10, 4);
        add_action(self::SETTLE_HOOK, [self::class, 'settlePaidOrder']);
        add_action(self::UNANSWERED_HOOK, [self::class, 'voidUnansweredInvoice'], 10, 2);
        add_action('woocommerce_before_trash_order', [self::class, 'voidInvoiceOfRemovedOrder'], 10, 2);
        add_action('woocommerce_before_delete_order', [self::class, 'voidInvoiceOfRemovedOrder'], 10, 2);
        add_action('wp_trash_post', [self::class, 'voidInvoiceOfTrashedPost']);
        add_action('woocommerce_privacy_before_remove_order_personal_data', [self::class, 'removePersonalData']);
        add_filter('woocommerce_cancel_unpaid_order', [self::class, 'keepOrderBeingPaid'], 10, 2);
        add_filter('woocommerce_order_actions', [self::class, 'addOrderAction'], 10, 2);
        add_action('woocommerce_order_action_'.self::CHECK_STATUS_ACTION, [self::class, 'checkStatus']);
        add_action('template_redirect', [self::class, 'syncOnOrderReceivedPage'], 10);
        add_action('init', [self::class, 'scheduleSync']);
        add_action(self::SYNC_HOOK, [self::class, 'syncPendingOrders']);
        add_action(self::SYNC_BATCH_HOOK, [self::class, 'syncOrderBatch']);
        add_action('admin_notices', [self::class, 'configurationNotices']);
        add_action('admin_init', [self::class, 'addPrivacyPolicyContent']);
    }

    /**
     * Suggest what the store's privacy policy should say about the plugin, under Settings → Privacy.
     */
    public static function addPrivacyPolicyContent(): void
    {
        if (! function_exists('wp_add_privacy_policy_content')) {
            return;
        }

        $paragraphs = [
            __('When a customer pays with crypto, this store sends VeliraPay (velirapay.com), its crypto payment processor, the available customer details (billing name, billing or account email, billing company, billing address and VAT number), the order total and currency, and the order number, to create an invoice the customer then pays on VeliraPay\'s hosted page.', 'velirapay-for-woocommerce'),
            __('In live mode, when a customer email address is available, VeliraPay sends the customer, on the store\'s behalf, a receipt when the payment confirms, a notice when it falls short, and a notice of each refund recorded.', 'velirapay-for-woocommerce'),
            sprintf(
                /* translators: %s: VeliraPay's privacy policy URL */
                __('VeliraPay\'s privacy policy: %s', 'velirapay-for-woocommerce'),
                'https://velirapay.com/privacy',
            ),
        ];

        wp_add_privacy_policy_content('VeliraPay for WooCommerce', '<p>'.implode('</p><p>', array_map('esc_html', $paragraphs)).'</p>');
    }

    /**
     * Forget an order's request for an invoice whose answer never came back when WooCommerce removes the order's personal
     * data, on an erasure request or under its retention settings, since the request carries the customer's name, email
     * and billing details.
     */
    public static function removePersonalData(mixed $order): void
    {
        if ($order instanceof WC_Order) {
            WooCommerceOrder::forgetInvoiceAttempt($order);
        }
    }

    /**
     * Stop polling when the plugin is deactivated.
     */
    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::SYNC_HOOK);
        wp_clear_scheduled_hook(self::SYNC_BATCH_HOOK);
        // Each of these carries its own arguments, which wp_clear_scheduled_hook() would have to name.
        wp_unschedule_hook(self::VOID_HOOK);
        wp_unschedule_hook(self::SETTLE_HOOK);
        wp_unschedule_hook(self::UNANSWERED_HOOK);
        delete_option(self::SYNC_QUEUE_OPTION);
    }

    /**
     * Add the gateway to WooCommerce's list.
     *
     * @param  array<int|string, mixed>  $gateways
     * @return array<int|string, mixed>
     */
    public static function registerGateway(array $gateways): array
    {
        $gateways[] = Gateway::class;

        return $gateways;
    }

    /**
     * Offer the gateway on the block checkout as well.
     */
    public static function registerBlocksIntegration(): void
    {
        if (! class_exists(AbstractPaymentMethodType::class)) {
            return;
        }

        add_action('woocommerce_blocks_payment_method_type_registration', static function (PaymentMethodRegistry $registry): void {
            $registry->register(new PaymentMethod);
        });
    }

    /**
     * Answer a webhook delivery posted to the WooCommerce API URL. The raw body is only checked against its signature,
     * which covers every byte of it; the handler sanitizes each field once it is decoded, with Payload::sanitize().
     */
    public static function receiveWebhook(): void
    {
        $payload = (string) file_get_contents('php://input');
        $response = self::webhookHandler()->handle($payload, self::signatureHeader());

        if ($response['status'] >= 400) {
            wc_get_logger()->warning(sprintf('Webhook answered with HTTP %d: %s', $response['status'], $response['body']), ['source' => self::LOG_SOURCE]);
        }

        status_header($response['status']);
        header('Content-Type: text/plain; charset=utf-8');
        echo esc_html($response['body']);
        exit;
    }

    /**
     * Get the handler webhook deliveries are answered by, with the gateway's current settings.
     */
    public static function webhookHandler(): Handler
    {
        $gateway = self::gateway();

        // Asked only for a delivery stored before VeliraPay said how a charge became paid, with the key of the delivery's mode; unreachable, or with no key to ask with, the delivery is refused and sent again.
        $currentInvoice = static function (string $code, string $mode) use ($gateway): ?array {
            $client = $gateway->clientOf($mode);

            try {
                return $client?->retrieveInvoice($code);
            } catch (ApiException) {
                return null;
            }
        };

        return new Handler(new WooCommerceOrders, new StatusSync, $gateway->mode(), $gateway->webhookSecrets(), $currentInvoice);
    }

    /**
     * Get the X-VeliraPay-Signature header the delivery came with, unslashed and sanitized, which leaves the
     * "t=<unix time>,v1=<hex>" VeliraPay sends as it is, or null without one.
     */
    public static function signatureHeader(): ?string
    {
        return isset($_SERVER['HTTP_X_VELIRAPAY_SIGNATURE']) && is_string($_SERVER['HTTP_X_VELIRAPAY_SIGNATURE'])
            ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_VELIRAPAY_SIGNATURE']))
            : null;
    }

    /**
     * Void the invoice of an order that was cancelled, so the customer cannot pay it any more, whatever payment method the
     * order was last tried with; those a request whose answer never came back may have made are looked up and voided from
     * WP-Cron.
     */
    public static function voidInvoiceOfCancelledOrder(int $orderId, mixed $order = null): void
    {
        $order = $order instanceof WC_Order ? $order : wc_get_order($orderId);

        if (! $order instanceof WC_Order) {
            return;
        }

        $code = WooCommerceOrder::invoiceCodeOf($order);

        if ($code !== '') {
            self::voidInvoice($order->get_id(), $code, $order, 1, WooCommerceOrder::invoiceModeOf($order));
        } elseif (WooCommerceOrder::invoiceAttemptOf($order) !== null) {
            wp_schedule_single_event(time(), self::UNANSWERED_HOOK, [$order->get_id(), 1]);
        }
    }

    /**
     * Void the invoice of an order paid with another payment method, so the customer cannot pay it a second time. It is
     * voided from WP-Cron, so the checkout that paid the order never waits on VeliraPay, and retried there.
     */
    public static function voidInvoiceOfOrderPaidAnotherWay(mixed $orderId, mixed $order = null): void
    {
        $order = $order instanceof WC_Order ? $order : (is_numeric($orderId) ? wc_get_order((int) $orderId) : false);

        if (! $order instanceof WC_Order || ! self::isPaidAnotherWay($order)) {
            return;
        }

        $code = WooCommerceOrder::invoiceCodeOf($order);

        // WordPress schedules the same event once, so a payment both of WooCommerce's hooks report voids it once.
        if ($code !== '' && ! (new WooCommerceOrder($order))->hasHandledEvent('void:'.$code)) {
            wp_schedule_single_event(time(), self::VOID_HOOK, self::voidArguments($order->get_id(), $code, 1, WooCommerceOrder::invoiceModeOf($order)));
        }
    }

    /**
     * Void the invoice of an order that enters a paid status with another payment method, as one the merchant marks paid
     * or one to be paid on delivery does without WooCommerce's payment_complete().
     */
    public static function voidInvoiceOnPaidStatus(mixed $orderId, mixed $from, mixed $to, mixed $order = null): void
    {
        $paid = wc_get_is_paid_statuses();

        if (in_array($to, $paid, true) && ! in_array($from, $paid, true)) {
            self::voidInvoiceOfOrderPaidAnotherWay($orderId, $order);
        }
    }

    /**
     * Void the invoice of an order still waiting for payment that is being trashed or deleted, whatever payment method it
     * was last tried with, so a payment to it is not left matching no order. It is voided from WP-Cron, so neither a single
     * removal nor a bulk one waits on VeliraPay, and retried there; a cancelled order's invoice was voided when it was
     * cancelled.
     */
    public static function voidInvoiceOfRemovedOrder(mixed $orderId, mixed $order = null): void
    {
        $order = $order instanceof WC_Order ? $order : (is_numeric($orderId) ? wc_get_order((int) $orderId) : false);

        if (! $order instanceof WC_Order || ! $order->has_status(self::WAITING_STATUSES)) {
            return;
        }

        $code = WooCommerceOrder::invoiceCodeOf($order);

        // WordPress schedules the same event once, so an order both of its trash hooks see is voided once.
        if ($code !== '') {
            wp_schedule_single_event(time(), self::VOID_HOOK, self::voidArguments($order->get_id(), $code, 1, WooCommerceOrder::invoiceModeOf($order)));
        } elseif (WooCommerceOrder::invoiceAttemptOf($order) !== null) {
            wp_schedule_single_event(time(), self::UNANSWERED_HOOK, [$order->get_id(), 1]);
        }
    }

    /**
     * Look up, from WP-Cron, the invoices a request whose answer never came back made for an order since cancelled or
     * trashed, without sending the request again, and void each while the order is still cancelled or in the trash; a
     * paid one is applied to the order as a cancelled order's paid invoice is. The look waits until an hour after the
     * request was last sent, when it can no longer be running, is tried again like a void when VeliraPay could not be
     * reached, was busy or failed, and is noted on the order when it cannot be told; a deleted order can no longer be
     * asked about, which is logged.
     */
    public static function voidUnansweredInvoice(mixed $orderId, mixed $try = 1): void
    {
        $order = is_int($orderId) ? wc_get_order($orderId) : false;
        $try = is_int($try) ? $try : 1;

        if (! $order instanceof WC_Order) {
            wc_get_logger()->warning(sprintf('Order #%s was deleted before VeliraPay could be asked whether a request whose answer never came back made an invoice for it. Check its open invoices in the VeliraPay dashboard.', is_scalar($orderId) ? (string) $orderId : ''), ['source' => self::LOG_SOURCE]);

            return;
        }

        $attempt = WooCommerceOrder::invoiceAttemptOf($order);

        if ($attempt === null || ! $order->has_status(['cancelled', 'trash']) || WooCommerceOrder::invoiceCodeOf($order) !== '') {
            return;
        }

        $due = Gateway::unansweredLookupDue($attempt);

        if ($due > time()) {
            wp_schedule_single_event($due, self::UNANSWERED_HOOK, [$order->get_id(), $try]);

            return;
        }

        try {
            $invoices = self::gateway()->unansweredInvoices($order);
        } catch (ApiException $exception) {
            $delay = self::VOID_RETRY_MINUTES[$try - 1] ?? null;

            if (self::isTemporary($exception) && $delay !== null) {
                wp_schedule_single_event(time() + $delay * MINUTE_IN_SECONDS, self::UNANSWERED_HOOK, [$order->get_id(), $try + 1]);

                return;
            }

            $order->add_order_note(sprintf(
                /* translators: %s: error message */
                __('The invoice a request whose answer never came back may have made for this order could not be looked up, so it was not voided: %s', 'velirapay-for-woocommerce'),
                $exception->getMessage(),
            ));

            return;
        }

        // A paid one, now the order's own, is refused and applied as a cancelled order's paid invoice is.
        foreach ($invoices as $invoice) {
            self::voidInvoice($order->get_id(), $invoice['id'], $order, 1, $attempt['mode']);
        }
    }

    /**
     * Void the invoice of an order trashed from the posts table's own list, which skips WooCommerce's trash hooks.
     */
    public static function voidInvoiceOfTrashedPost(mixed $postId): void
    {
        if (is_numeric($postId) && get_post_type((int) $postId) === 'shop_order') {
            self::voidInvoiceOfRemovedOrder((int) $postId);
        }
    }

    /**
     * Void an invoice from WP-Cron, or try again once VeliraPay could not be reached to void it, while its order is still
     * cancelled, trashed or paid with another payment method, and still names it, as its own or as one it set aside; an
     * order deleted since can no longer be asked, so its invoice is voided.
     */
    public static function retryVoid(mixed $orderId, mixed $code, mixed $attempt, mixed $mode = ''): void
    {
        if (! is_int($orderId) || ! is_string($code) || $code === '' || ! is_int($attempt)) {
            return;
        }

        $order = wc_get_order($orderId);

        if ($order instanceof WC_Order && ((! $order->has_status(['cancelled', 'trash']) && ! self::isPaidAnotherWay($order)) || ! in_array($code, [WooCommerceOrder::invoiceCodeOf($order), ...WooCommerceOrder::supersededInvoiceCodesOf($order)], true))) {
            return;
        }

        self::voidInvoice($orderId, $code, $order instanceof WC_Order ? $order : null, $attempt, is_string($mode) ? $mode : '');
    }

    /**
     * Apply the invoice of a cancelled order whose void found it paid, from WP-Cron, so the order is brought back after
     * its cancellation has run every listener rather than from inside it. The invoice is read again as it is now.
     */
    public static function settlePaidOrder(mixed $orderId): void
    {
        $order = is_int($orderId) ? wc_get_order($orderId) : false;

        if (! $order instanceof WC_Order || $order->get_payment_method() !== Gateway::ID || WooCommerceOrder::invoiceCodeOf($order) === '') {
            return;
        }

        if (self::sync($order) === null) {
            $order->add_order_note(sprintf(
                /* translators: %s: invoice code */
                __('VeliraPay invoice %s was found paid when this order was cancelled, but could not be read again to bring the order back. Use "Check VeliraPay status" once VeliraPay can be reached.', 'velirapay-for-woocommerce'),
                WooCommerceOrder::invoiceCodeOf($order),
            ));
        }
    }

    /**
     * Keep WooCommerce's hold stock timer from cancelling an order whose invoice a customer is paying: a charge inside
     * its rate lock, a transfer confirming or a short payment. The invoice is read with the key of the mode it was made
     * in, and one found paid is applied instead, unless it already was before the merchant opened the order again, which is
     * left to the timer. The filter only ever vetoes. An order whose mode has no key that can read the invoice is kept
     * while it may still be paid, and a test order once the store is back in live mode, or one made before its mode was
     * kept that the current key cannot read, is left to the timer.
     */
    public static function keepOrderBeingPaid(mixed $shouldCancel, mixed $order = null): mixed
    {
        if ($shouldCancel !== true || ! $order instanceof WC_Order || $order->get_payment_method() !== Gateway::ID) {
            return $shouldCancel;
        }

        $code = WooCommerceOrder::invoiceCodeOf($order);
        $mode = WooCommerceOrder::invoiceModeOf($order);

        if ($code === '' || ! self::settles($mode)) {
            return $shouldCancel;
        }

        $client = self::clientFor($order);

        if ($client === null) {
            return $mode === '' ? $shouldCancel : self::keepWithoutKey($order, $code, $mode, $shouldCancel);
        }

        if (get_transient(self::UNREACHABLE_TRANSIENT) !== false) {
            return self::mayStillBePaid($order) ? false : $shouldCancel;
        }

        try {
            $invoice = $client->retrieveInvoice($code);
        } catch (ApiException $exception) {
            if ($mode !== '' && in_array($exception->status, [401, 403, 404], true)) {
                return self::keepWithoutKey($order, $code, $mode, $shouldCancel);
            }

            if (! self::isTemporary($exception)) {
                return $shouldCancel;
            }

            // Asked once a run: the timer goes through every unpaid order, and each would wait as long again.
            set_transient(self::UNREACHABLE_TRANSIENT, 1, MINUTE_IN_SECONDS);

            return self::mayStillBePaid($order) ? false : $shouldCancel;
        }

        $status = $invoice['status'] ?? null;
        $paying = $status === 'open' ? self::hasPaymentInProgress($invoice) : false;

        if ($paying === null) {
            return self::mayStillBePaid($order) ? false : $shouldCancel;
        }

        if ($status === 'paid' || $paying) {
            self::applyInvoice($order, $code, $invoice);

            return $status === 'paid' && self::waitsForAnotherInvoice($order, $code, $invoice) ? $shouldCancel : false;
        }

        return $shouldCancel;
    }

    /**
     * Offer "Check VeliraPay status" on the edit screen of an order paid with VeliraPay.
     *
     * @param  array<string, string>  $actions
     * @return array<string, string>
     */
    public static function addOrderAction(array $actions, mixed $order = null): array
    {
        $order = $order instanceof WC_Order ? $order : ($GLOBALS['theorder'] ?? null);

        if ($order instanceof WC_Order && $order->get_payment_method() === Gateway::ID && WooCommerceOrder::invoiceCodeOf($order) !== '') {
            $actions[self::CHECK_STATUS_ACTION] = __('Check VeliraPay status', 'velirapay-for-woocommerce');
        }

        return $actions;
    }

    /**
     * Poll the order's invoice from its edit screen and note what came back.
     */
    public static function checkStatus(mixed $order): void
    {
        if (! $order instanceof WC_Order || $order->get_payment_method() !== Gateway::ID || WooCommerceOrder::invoiceCodeOf($order) === '' || ! current_user_can('edit_shop_orders')) {
            return;
        }

        $invoice = self::sync($order);

        if ($invoice === null) {
            $order->add_order_note(__('VeliraPay could not be asked about the invoice. Check the API key in the gateway settings and WooCommerce → Status → Logs.', 'velirapay-for-woocommerce'));

            return;
        }

        $order->add_order_note(sprintf(
            self::settles(WooCommerceOrder::invoiceModeOf($order))
                /* translators: 1: invoice number, 2: invoice status */
                ? __('VeliraPay invoice %1$s checked: it is %2$s.', 'velirapay-for-woocommerce')
                /* translators: 1: invoice number, 2: invoice status */
                : __('VeliraPay test invoice %1$s checked: it is %2$s. The store is in live mode now, so it was not applied to this order.', 'velirapay-for-woocommerce'),
            is_scalar($invoice['number'] ?? null) ? (string) $invoice['number'] : '',
            is_scalar($invoice['status'] ?? null) ? (string) $invoice['status'] : '',
        ));
    }

    /**
     * Poll the invoice when the customer lands on the order-received page, so a missed webhook does not show a pending order.
     */
    public static function syncOnOrderReceivedPage(): void
    {
        if (! is_wc_endpoint_url('order-received')) {
            return;
        }

        $orderId = get_query_var('order-received', 0);
        $order = is_numeric($orderId) && (int) $orderId > 0 ? wc_get_order((int) $orderId) : null;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce's order key in the link, not a nonce, shows the order is the visitor's.
        $key = isset($_GET['key']) && is_string($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';

        if (! $order instanceof WC_Order || $order->get_payment_method() !== Gateway::ID || ! hash_equals($order->get_order_key(), $key)) {
            return;
        }

        if (self::isWaitingToSettle($order)) {
            self::sync($order);
        }
    }

    /**
     * Make sure pending orders are polled every hour.
     */
    public static function scheduleSync(): void
    {
        if (wp_next_scheduled(self::SYNC_HOOK) === false) {
            wp_schedule_event(time(), 'hourly', self::SYNC_HOOK);
        }
    }

    /**
     * Poll the invoices of recent orders still waiting for payment.
     */
    public static function syncPendingOrders(): void
    {
        // Live orders are settled in either mode, so the live key alone is enough while the store is in test mode.
        if ((self::gateway()->client() === null && self::gateway()->clientOf('live') === null) || wp_next_scheduled(self::SYNC_BATCH_HOOK) !== false) {
            return;
        }

        if (get_option(self::SYNC_QUEUE_OPTION, []) === []) {
            $orderIds = wc_get_orders([
                'limit' => -1,
                'return' => 'ids',
                'orderby' => 'ID',
                'order' => 'ASC',
                'payment_method' => Gateway::ID,
                'status' => self::WAITING_STATUSES,
                'date_created' => '>'.(time() - self::SYNC_DAYS * DAY_IN_SECONDS),
            ]);

            update_option(self::SYNC_QUEUE_OPTION, is_array($orderIds) ? $orderIds : [], false);
        }

        self::syncOrderBatch();
    }

    /**
     * Poll at most fifty orders, spacing continuations by a minute to leave room under the API limit.
     */
    public static function syncOrderBatch(): void
    {
        $queued = get_option(self::SYNC_QUEUE_OPTION, []);
        $orderIds = is_array($queued) ? array_values(array_filter($queued, 'is_int')) : [];

        foreach (array_slice($orderIds, 0, 50) as $orderId) {
            $order = wc_get_order($orderId);

            if (! $order instanceof WC_Order || $order->get_payment_method() !== Gateway::ID) {
                continue;
            }

            if (self::isWaitingToSettle($order)) {
                self::sync($order);
            } else {
                self::settleUnansweredInvoice($order);
            }
        }

        $remaining = array_slice($orderIds, 50);

        if ($remaining === []) {
            delete_option(self::SYNC_QUEUE_OPTION);

            return;
        }

        update_option(self::SYNC_QUEUE_OPTION, $remaining, false);
        wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::SYNC_BATCH_HOOK);
    }

    /**
     * Warn when the store cannot use the gateway as it is set up.
     */
    public static function configurationNotices(): void
    {
        if (! current_user_can('manage_woocommerce') || ! self::isNoticeScreen()) {
            return;
        }

        $gateway = self::gateway();
        $currency = get_woocommerce_currency();

        if (! in_array($currency, Gateway::CURRENCIES, true)) {
            self::notice(sprintf(
                /* translators: 1: store currency, 2: supported currencies */
                __('VeliraPay cannot take payments in %1$s, so it is not offered at checkout. It supports %2$s; the store currency is under WooCommerce → Settings → General.', 'velirapay-for-woocommerce'),
                $currency,
                implode(', ', Gateway::CURRENCIES),
            ));
        }

        if ($gateway->enabled === 'yes' && $gateway->apiKey() === '') {
            self::notice(sprintf(
                /* translators: 1: "live" or "test", 2: settings page URL */
                __('VeliraPay is enabled but has no %1$s API key, so it is not offered at checkout. <a href="%2$s">Add one in its settings</a>.', 'velirapay-for-woocommerce'),
                $gateway->mode(),
                esc_url(admin_url('admin.php?page=wc-settings&tab=checkout&section='.Gateway::ID)),
            ));
        }

        if ($gateway->enabled === 'yes' && $gateway->takesNoCoin($currency)) {
            self::notice(sprintf(
                /* translators: %s: "live" or "test" */
                __('VeliraPay is not offered at checkout: your VeliraPay account takes no coin in %s mode yet. Add a payout address under Payment settings in the VeliraPay dashboard; the checkout asks again within ten minutes.', 'velirapay-for-woocommerce'),
                $gateway->mode(),
            ));
        }

        $refusals = [];

        foreach (self::REFUSAL_KINDS as $kind) {
            $refusal = get_transient(self::REFUSAL_TRANSIENT.$gateway->mode().'_'.$kind);

            if (is_string($refusal) && $gateway->apiKey() !== '') {
                $refusals[] = $refusal;
            }
        }

        foreach (array_unique($refusals) as $refusal) {
            self::notice(sprintf(
                /* translators: 1: "live" or "test", 2: VeliraPay's message */
                __('VeliraPay refused the %1$s API key: %2$s Check the key, its permissions and the addresses it may be used from under Developers → API keys in the VeliraPay dashboard.', 'velirapay-for-woocommerce'),
                $gateway->mode(),
                esc_html($refusal),
            ));
        }
    }

    /**
     * Explain that nothing works without WooCommerce.
     */
    public static function missingWooCommerceNotice(): void
    {
        if (current_user_can('activate_plugins') && self::isNoticeScreen()) {
            self::notice(__('VeliraPay for WooCommerce needs WooCommerce 8.3 or later to be installed and active.', 'velirapay-for-woocommerce'));
        }
    }

    /**
     * Get the gateway with its current settings.
     */
    public static function gateway(): Gateway
    {
        $gateways = WC()->payment_gateways()->payment_gateways();
        $gateway = $gateways[Gateway::ID] ?? null;

        return $gateway instanceof Gateway ? $gateway : new Gateway;
    }

    /**
     * Get the URL of a file in the plugin.
     */
    public static function url(string $path): string
    {
        return plugins_url($path, self::$file);
    }

    /**
     * Get the User-Agent API requests are sent with.
     */
    public static function userAgent(): string
    {
        return 'velirapay-woocommerce/'.self::VERSION;
    }

    /**
     * Get a transport that sends API requests through the WordPress HTTP API.
     *
     * A redirect is never followed: WordPress would send it the same headers, the API key among them, wherever it
     * points, and the client takes the 3xx it answers with as an error, as the other official libraries do.
     *
     * @return Closure(string, string, array<string, string>, string|null, int): array{status: int, body: string}
     */
    public static function httpTransport(): Closure
    {
        $transport = static function (string $method, string $url, array $headers, ?string $body, int $timeout): array {
            $userAgent = $headers['User-Agent'] ?? '';
            unset($headers['User-Agent']);

            $args = [
                'method' => $method,
                'headers' => $headers,
                'timeout' => $timeout,
                'redirection' => 0,
                'user-agent' => is_string($userAgent) ? $userAgent : '',
            ];

            if ($body !== null) {
                $args['body'] = $body;
            }

            $response = wp_remote_request($url, $args);

            if (is_wp_error($response)) {
                throw new ApiException('Could not reach the VeliraPay API: '.esc_html($response->get_error_message()), 0);
            }

            $status = (int) wp_remote_retrieve_response_code($response);
            $answer = wp_remote_retrieve_body($response);
            $authorization = $headers['Authorization'] ?? '';

            self::rememberRefusal($method, $url, is_string($authorization) ? $authorization : '', $status, $answer);

            return ['status' => $status, 'body' => $answer];
        };

        return $transport;
    }

    /**
     * Forget what VeliraPay said refusing a mode's key, once another key is saved for that mode.
     */
    public static function forgetRefusals(string $mode): void
    {
        foreach (self::REFUSAL_KINDS as $kind) {
            delete_transient(self::REFUSAL_TRANSIENT.$mode.'_'.$kind);
        }
    }

    /**
     * Remember a 401 or 403 VeliraPay answered a mode's key with, for the admin notices, until a request needing the same
     * permission succeeds: a key without invoices:write still reads invoices, and one without invoices:read still lists
     * the coins on offer. Any success ends a refusal of a request that needs no permission, since it shows the key is
     * valid and may be used from the store's address.
     */
    private static function rememberRefusal(string $method, string $url, string $authorization, int $status, string $body): void
    {
        $mode = Client::modeOf(str_starts_with($authorization, 'Bearer ') ? substr($authorization, 7) : '');

        if ($mode === null) {
            return;
        }

        $kind = preg_match('~/v1/invoices(?:/|$)~', (string) wp_parse_url($url, PHP_URL_PATH)) === 1 ? strtolower($method) : 'key';
        $transient = self::REFUSAL_TRANSIENT.$mode.'_'.$kind;

        if ($status === 401 || $status === 403) {
            $decoded = json_decode($body, true);
            $message = is_array($decoded) && is_string($decoded['message'] ?? null) ? sanitize_text_field($decoded['message']) : '';
            $message = $message !== '' ? $message : sprintf('HTTP %d', $status);

            set_transient($transient, $message, WEEK_IN_SECONDS);

            return;
        }

        if ($status < 200 || $status >= 300) {
            return;
        }

        foreach (array_unique([$transient, self::REFUSAL_TRANSIENT.$mode.'_key']) as $answered) {
            if (get_transient($answered) !== false) {
                delete_transient($answered);
            }
        }
    }

    /**
     * Poll the order's invoice with the key of the mode it was made in and apply its status, unless it is a test order
     * and the store is back in live mode, returning the invoice, or null when the API could not be asked.
     *
     * @return array<string, mixed>|null
     */
    private static function sync(WC_Order $order): ?array
    {
        $client = self::clientFor($order);
        $code = WooCommerceOrder::invoiceCodeOf($order);

        if ($client === null || $code === '') {
            return null;
        }

        try {
            $invoice = $client->retrieveInvoice($code);
        } catch (ApiException $exception) {
            wc_get_logger()->error(sprintf('Could not check invoice %s of order #%s: %s', $code, $order->get_order_number(), $exception->getMessage()), ['source' => self::LOG_SOURCE]);

            return null;
        }

        if (self::settles(WooCommerceOrder::invoiceModeOf($order))) {
            self::applyInvoice($order, $code, $invoice);
        }

        return $invoice;
    }

    /**
     * Apply what VeliraPay answered about an order's invoice to the order as it is now: a webhook may have completed it, or
     * checkout replaced its invoice, while VeliraPay was asked, and what was read before then no longer says so.
     *
     * @param  array<string, mixed>  $invoice
     */
    public static function applyInvoice(WC_Order $order, string $code, array $invoice): void
    {
        $current = WooCommerceOrder::current($order);

        if ($current->get_payment_method() === Gateway::ID && WooCommerceOrder::invoiceCodeOf($current) === $code) {
            (new StatusSync)->applyInvoice(new WooCommerceOrder($current), $invoice);
        }
    }

    /**
     * Determine if an order, as it is now, waits for the customer to pay again though its paid invoice was already
     * applied to it, as one the merchant opened again after that payment does.
     *
     * @param  array<string, mixed>  $invoice
     */
    public static function waitsForAnotherInvoice(WC_Order $order, string $code, array $invoice): bool
    {
        $current = WooCommerceOrder::current($order);

        return WooCommerceOrder::invoiceCodeOf($current) === $code && (new StatusSync)->waitsForAnotherInvoice(new WooCommerceOrder($current), $invoice);
    }

    /**
     * Look up, without sending it again, the invoices a request whose answer never came back made for an order still
     * waiting for payment, which the customer was never sent to, once an hour has passed since it was last sent: a paid
     * one is applied, unless it is a test invoice and the store is back in live mode, and each open one is voided, set
     * aside first so its void does not cancel the order. One that cannot be voided, with a payment on its way or
     * VeliraPay out of reach, becomes the order's own while the order has none.
     */
    private static function settleUnansweredInvoice(WC_Order $order): void
    {
        $attempt = WooCommerceOrder::invoiceAttemptOf($order);
        $client = $attempt === null ? null : self::gateway()->clientOf($attempt['mode']);

        if ($attempt === null || $client === null || ! $order->has_status(self::WAITING_STATUSES) || Gateway::unansweredLookupDue($attempt) > time()) {
            return;
        }

        try {
            $invoices = self::gateway()->unansweredInvoices($order);
        } catch (ApiException $exception) {
            wc_get_logger()->error(sprintf('Could not look up the invoice an unanswered request made for order #%s: %s', $order->get_order_number(), $exception->getMessage()), ['source' => self::LOG_SOURCE]);

            return;
        }

        foreach ($invoices as $invoice) {
            if ($invoice['status'] === 'paid') {
                if ($invoice['id'] === WooCommerceOrder::invoiceCodeOf($order) && self::settles($attempt['mode'])) {
                    self::applyInvoice($order, $invoice['id'], $invoice);
                }

                continue;
            }

            try {
                $current = $client->voidOrRetrieveInvoice($invoice['id']);
            } catch (ApiException) {
                $current = $invoice;
            }

            if ($current['status'] === 'void' || WooCommerceOrder::invoiceCodeOf($order) !== '') {
                continue;
            }

            WooCommerceOrder::restoreInvoice($order, $invoice['id'], is_scalar($invoice['hosted_url'] ?? null) ? (string) $invoice['hosted_url'] : '');

            if (self::settles($attempt['mode'])) {
                self::applyInvoice($order, $invoice['id'], $current);
            }
        }
    }

    /**
     * Get a client with the key of the mode the order's invoice was made in, or the current mode's for one made before
     * its mode was kept, or null when that mode has no key.
     */
    private static function clientFor(WC_Order $order): ?Client
    {
        $mode = WooCommerceOrder::invoiceModeOf($order);

        return $mode === '' ? self::gateway()->client() : self::gateway()->clientOf($mode);
    }

    /**
     * Determine if what VeliraPay says about an invoice of a mode is applied to its order: a live invoice's whatever
     * mode the store was switched to since, a test invoice's only while the store is in test mode, and, for an order
     * made before its mode was kept, what the current key reads.
     */
    private static function settles(string $mode): bool
    {
        return $mode !== 'test' || self::gateway()->mode() === 'test';
    }

    /**
     * Determine if an order is waiting for a payment its invoice can settle, so polling it may move it on.
     */
    private static function isWaitingToSettle(WC_Order $order): bool
    {
        return $order->has_status(self::WAITING_STATUSES)
            && WooCommerceOrder::invoiceCodeOf($order) !== ''
            && self::settles(WooCommerceOrder::invoiceModeOf($order));
    }

    /**
     * Determine if an order was paid with another payment method. One whose own VeliraPay invoice was paid, whether that
     * completed the order, held it or was only noted on it, was not, whatever method it was moved to since; what a paid
     * invoice the order replaced did says nothing of its own.
     */
    private static function isPaidAnotherWay(WC_Order $order): bool
    {
        $wrapped = new WooCommerceOrder($order);

        if ($wrapped->paysThroughGateway() || ! $wrapped->isPaid() || $order->has_status(self::WAITING_STATUSES)) {
            return false;
        }

        foreach (array_reverse($wrapped->handledEvents()) as $event) {
            if (str_starts_with($event, WooCommerceOrder::PAID_INVOICE_REPLACED)) {
                return true;
            }

            if (preg_match('/^(?:paid|accepted|amount-mismatch|left-alone):/', $event) === 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Keep an order from WooCommerce's hold stock timer while its invoice may still be paid, though the key of the mode it
     * was made in is missing or cannot read it, noting so once; a webhook can still settle it. An older one is left to the timer.
     */
    private static function keepWithoutKey(WC_Order $order, string $code, string $mode, mixed $shouldCancel): mixed
    {
        if (! self::mayStillBePaid($order)) {
            return $shouldCancel;
        }

        $marker = 'no-key:'.$code;
        $wrapped = new WooCommerceOrder($order);

        if (! $wrapped->hasHandledEvent($marker)) {
            $order->add_order_note(sprintf(
                /* translators: 1: invoice code, 2: "live" or "test" */
                __('VeliraPay invoice %1$s could not be read: the gateway settings hold no %2$s API key that can read it. The order is kept from the Hold stock timer while the customer may still be paying; check the %2$s API key.', 'velirapay-for-woocommerce'),
                $code,
                $mode,
            ));
            $wrapped->rememberEvent($marker);
        }

        return false;
    }

    /**
     * What a scheduled void is handed: the order, its invoice and the attempt, with the invoice's mode where the order kept it.
     *
     * @return array{0: int, 1: string, 2: int, 3?: string}
     */
    private static function voidArguments(int $orderId, string $code, int $attempt, string $mode): array
    {
        return $mode === '' ? [$orderId, $code, $attempt] : [$orderId, $code, $attempt, $mode];
    }

    /**
     * Void an order's invoice with the key of the mode it was made in, or the current mode's for one made before its mode
     * was kept, trying again from WP-Cron when VeliraPay could not be reached, was busy or failed, and noting the outcome
     * on the order, or in the log once the order is gone.
     */
    private static function voidInvoice(int $orderId, string $code, ?WC_Order $order, int $attempt, string $mode = ''): void
    {
        $client = $mode === '' ? self::gateway()->client() : self::gateway()->clientOf($mode);

        if ($client === null) {
            self::noteVoid($order, $code, sprintf(
                /* translators: 1: invoice code, 2: "live" or "test" */
                __('VeliraPay invoice %1$s could not be voided because there is no %2$s API key. Check it in the VeliraPay dashboard.', 'velirapay-for-woocommerce'),
                $code,
                $mode === '' ? self::gateway()->mode() : $mode,
            ));

            return;
        }

        try {
            $client->voidInvoice($code);
            self::rememberVoided($order, $code);
            self::noteVoid($order, $code, __('The VeliraPay invoice was voided; it can no longer be paid.', 'velirapay-for-woocommerce'));

            return;
        } catch (ApiException $exception) {
            if ($exception->isConflict()) {
                try {
                    self::explainUnvoidable($client, $order, $code, $mode);

                    return;
                } catch (ApiException $lookupFailure) {
                    $exception = $lookupFailure;
                }
            }

            $delay = self::VOID_RETRY_MINUTES[$attempt - 1] ?? null;

            if (self::isTemporary($exception) && $delay !== null) {
                wp_schedule_single_event(time() + $delay * MINUTE_IN_SECONDS, self::VOID_HOOK, self::voidArguments($orderId, $code, $attempt + 1, $mode));

                return;
            }

            self::noteVoid($order, $code, $exception->isNotFound()
                ? sprintf(
                    /* translators: %s: invoice code */
                    __('VeliraPay invoice %s could not be voided with the current API key: it belongs to the other mode or another account. Void it in the VeliraPay dashboard.', 'velirapay-for-woocommerce'),
                    $code,
                )
                : sprintf(
                    /* translators: %s: error message */
                    __('The VeliraPay invoice could not be voided: %s', 'velirapay-for-woocommerce'),
                    $exception->getMessage(),
                ));
        }
    }

    /**
     * Have the invoice VeliraPay refused to void because it was paid applied to an order that was never paid, from
     * WP-Cron once the cancellation is through, or say why an open one stays payable, with a short payment or one still
     * confirming, and on a cancelled order that was never paid, what its being paid does to it. A test invoice once the
     * store is back in live mode is only noted, and a voided one needs nothing said.
     *
     * @throws ApiException When the invoice cannot be read after the refused void.
     */
    private static function explainUnvoidable(Client $client, ?WC_Order $order, string $code, string $mode): void
    {
        $invoice = $client->retrieveInvoice($code);
        $status = $invoice['status'] ?? null;
        $canReopen = $order instanceof WC_Order && $order->has_status('cancelled') && $order->get_date_paid() === null
            && $order->get_payment_method() === Gateway::ID && self::settles($mode);

        // A recovered invoice was set aside before the void. Payment may have started while waiting for a retry.
        if ($canReopen && in_array($status, ['open', 'paid'], true) && WooCommerceOrder::invoiceCodeOf($order) === ''
            && WooCommerceOrder::invoiceModeOf($order) === $mode && in_array($code, WooCommerceOrder::supersededInvoiceCodesOf($order), true)) {
            WooCommerceOrder::restoreInvoice($order, $code, is_scalar($invoice['hosted_url'] ?? null) ? (string) $invoice['hosted_url'] : '');
        }

        if ($status === 'paid') {
            if (! $order instanceof WC_Order || (new WooCommerceOrder($order))->isPaid()) {
                return;
            }

            if (! self::settles($mode)) {
                $order->add_order_note(sprintf(
                    /* translators: %s: invoice code */
                    __('VeliraPay reports that test invoice %s was paid, but the store is in live mode now, so this order was not marked paid.', 'velirapay-for-woocommerce'),
                    $code,
                ));

                return;
            }

            if (WooCommerceOrder::invoiceCodeOf($order) !== $code || $order->get_payment_method() !== Gateway::ID) {
                self::noteVoid($order, $code, sprintf(
                    /* translators: %s: invoice code */
                    __('VeliraPay invoice %s was paid but is no longer the invoice for this order. Check the payment in the VeliraPay dashboard.', 'velirapay-for-woocommerce'),
                    $code,
                ));

                return;
            }

            wp_schedule_single_event(time(), self::SETTLE_HOOK, [$order->get_id()]);

            return;
        }

        if ($status === 'void') {
            self::rememberVoided($order, $code);
        }

        if ($status !== 'open') {
            return;
        }

        self::noteVoid($order, $code, $canReopen && WooCommerceOrder::invoiceCodeOf($order) === $code
            ? sprintf(
                /* translators: %s: invoice code */
                __('VeliraPay invoice %s could not be voided: a short payment, or one still confirming, keeps it payable. Check it in the VeliraPay dashboard, where a short payment has to be accepted before it can be refunded. Accepting a short payment brings this order back on hold, and a payment that completes the invoice brings it back to Processing; WooCommerce takes its stock again either way.', 'velirapay-for-woocommerce'),
                $code,
            )
            : sprintf(
                /* translators: %s: invoice code */
                __('VeliraPay invoice %s could not be voided: a short payment, or one still confirming, keeps it payable. Check it in the VeliraPay dashboard, where a short payment has to be accepted before it can be refunded.', 'velirapay-for-woocommerce'),
                $code,
            ));
    }

    /**
     * Note what became of an invoice's void on its order, or log it once the order was deleted.
     */
    private static function noteVoid(?WC_Order $order, string $code, string $note): void
    {
        if ($order instanceof WC_Order) {
            $order->add_order_note($note);

            return;
        }

        wc_get_logger()->warning(sprintf('Invoice %s of a deleted order: %s', $code, $note), ['source' => self::LOG_SOURCE]);
    }

    /**
     * Remember the invoice's void as applied to its order, so reading it as void never cancels the order once the merchant opens it again.
     */
    private static function rememberVoided(?WC_Order $order, string $code): void
    {
        if ($order instanceof WC_Order) {
            (new WooCommerceOrder($order))->rememberEvent('void:'.$code);
        }
    }

    /**
     * Determine if a failure may clear up on its own: VeliraPay was unreachable, busy or returned an unreadable answer.
     */
    private static function isTemporary(ApiException $exception): bool
    {
        return $exception->status === 0 || ($exception->status >= 200 && $exception->status < 300)
            || $exception->status === 429 || $exception->status >= 500;
    }

    /**
     * Determine if an order is young enough for a customer to still be paying it: inside WooCommerce's hold stock window,
     * plus a rate lock started at its end and the time the payment takes to confirm.
     */
    private static function mayStillBePaid(WC_Order $order): bool
    {
        $created = $order->get_date_created();
        $holdMinutes = get_option('woocommerce_hold_stock_minutes', 60);
        $holdMinutes = is_numeric($holdMinutes) ? (int) $holdMinutes : 60;

        return $created !== null && $created->getTimestamp() > time() - ($holdMinutes + self::UNREACHABLE_GRACE_MINUTES) * MINUTE_IN_SECONDS;
    }

    /**
     * A paid charge keeps stock until the invoice catches up. Null means the list was incomplete.
     *
     * @param  array<string, mixed>  $invoice
     */
    private static function hasPaymentInProgress(array $invoice): ?bool
    {
        if (! is_array($invoice['charges'] ?? null)) {
            return null;
        }

        $complete = true;

        foreach ($invoice['charges'] as $charge) {
            $status = is_array($charge) ? ($charge['status'] ?? null) : null;

            if (in_array($status, ['pending', 'underpaid', 'paid'], true)) {
                return true;
            }

            if (! in_array($status, ['expired', 'canceled'], true)) {
                $complete = false;
            }
        }

        return $complete ? false : null;
    }

    /**
     * Determine if the current admin screen is one the plugin's notices belong on.
     */
    private static function isNoticeScreen(): bool
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        return $screen !== null && in_array($screen->id, self::NOTICE_SCREENS, true);
    }

    /**
     * Print an admin notice.
     */
    private static function notice(string $message): void
    {
        echo '<div class="notice notice-warning"><p>'.wp_kses_post($message).'</p></div>';
    }
}
