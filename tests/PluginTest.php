<?php

declare(strict_types=1);

namespace VeliraPay\WooCommerce\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use VeliraPay\WooCommerce\Api\ApiException;
use VeliraPay\WooCommerce\Api\Client;
use VeliraPay\WooCommerce\Gateway;
use VeliraPay\WooCommerce\Orders\WooCommerceOrder;
use VeliraPay\WooCommerce\Plugin;
use VeliraPay\WooCommerce\Webhooks\Signature;
use WC_Cart;
use WC_Order;

final class PluginTest extends TestCase
{
    /**
     * The URL of each request the HTTP double answered.
     *
     * @var list<string>
     */
    private array $requests = [];

    /**
     * The orders in the store double, by ID.
     *
     * @var array<int, WC_Order>
     */
    private array $orders = [];

    /**
     * The method and path of each request the routing HTTP double answered.
     *
     * @var list<string>
     */
    private array $sent = [];

    /**
     * The order may have moved to another payment method since the action was offered.
     */
    public function test_a_stale_status_check_cannot_settle_an_order_using_another_gateway(): void
    {
        $order = $this->pendingOrder();
        $this->assertNotEmpty(Plugin::addOrderAction([], $order));
        $order->set_payment_method('cod');
        $this->answer(200, '{"data":{"id":"invoice1042","status":"paid","amount":"49.90","currency":"EUR","charges":[{"id":"charge1042","status":"paid","accepted_at":null}]}}');

        Plugin::checkStatus($order);

        $this->assertSame('pending', $order->get_status());
        $this->assertSame([], $this->requests);
    }

    /**
     * The webhook of the same payment can complete the order while a poll waits for VeliraPay's answer, and completing it
     * twice would send its emails, and run whatever ships it, twice.
     */
    public function test_a_poll_acts_on_the_order_as_it_is_once_velirapay_answered(): void
    {
        $paid = '{"data":{"id":"invoice1042","status":"paid","amount":"49.90","currency":"EUR","charges":[{"id":"charge1042","status":"paid","accepted_at":null}]}}';
        $void = '{"data":{"id":"invoice1042","status":"void","charges":[]}}';

        foreach (['the webhook completed it' => $paid, 'checkout replaced its invoice' => $void] as $case => $answer) {
            $polled = $this->pendingOrder();
            $current = $this->pendingOrder();
            $answer === $paid ? $current->set_status('completed') : WooCommerceOrder::rememberInvoice($current, ['id' => 'newinvoice'], 'live');
            $GLOBALS['velirapay_test_orders'] = [1042 => $polled];
            $GLOBALS['velirapay_test_http'] = static function () use ($current, $answer): array {
                $GLOBALS['velirapay_test_orders'] = [1042 => $current];

                return ['status' => 200, 'body' => $answer];
            };

            Plugin::checkStatus($polled);

            $this->assertSame('pending', $polled->get_status(), $case);
            $this->assertSame($answer === $paid ? 'completed' : 'pending', $current->get_status(), $case);
        }
    }

    /**
     * An order opened again after it was cancelled keeps its voided invoice until the customer pays it again.
     */
    public function test_an_order_opened_again_after_its_invoice_was_voided_is_not_cancelled_by_the_next_poll(): void
    {
        $order = $this->pendingOrder();
        $order->set_status('cancelled');
        $this->route(['POST invoices/invoice1042/void' => [200, '{"data":{"id":"invoice1042","status":"void","charges":[]}}'], 'GET invoices/invoice1042' => [200, '{"data":{"id":"invoice1042","status":"void","charges":[]}}']]);
        Plugin::voidInvoiceOfCancelledOrder(1042, $order);
        $order->set_status('pending');

        Plugin::syncPendingOrders();

        $this->assertContains('GET invoices/invoice1042', $this->sent);
        $this->assertSame('pending', $order->get_status());
    }

    /**
     * Its invoice may have been voided in the dashboard first, which VeliraPay answers a void with 409.
     */
    public function test_an_order_opened_again_whose_invoice_was_already_void_is_not_cancelled_by_the_next_poll(): void
    {
        $order = $this->pendingOrder();
        $order->set_status('cancelled');
        $this->route(['POST invoices/invoice1042/void' => [409, '{"message":"Only open invoices can be voided."}'], 'GET invoices/invoice1042' => [200, '{"data":{"id":"invoice1042","status":"void","charges":[]}}']]);
        Plugin::voidInvoiceOfCancelledOrder(1042, $order);
        $order->set_status('pending');

        Plugin::syncPendingOrders();

        $this->assertSame('pending', $order->get_status());
    }

    /**
     * An order another payment method failed on is still failed while VeliraPay is paid, and its webhook can be missed as any other.
     */
    public function test_a_failed_order_paid_with_velirapay_is_completed_by_the_next_poll(): void
    {
        $order = $this->pendingOrder();
        $order->set_status('failed');
        $this->answer(200, '{"data":{"id":"invoice1042","status":"paid","amount":"49.90","currency":"EUR","charges":[{"id":"charge1042","status":"paid","accepted_at":null}]}}');

        Plugin::syncPendingOrders();

        $this->assertSame('processing', $order->get_status());
        $this->assertSame('charge1042', $order->get_transaction_id());
    }

    public function test_polling_continues_past_fifty_orders_without_skipping_failed_or_changed_orders(): void
    {
        $orders = [];

        for ($id = 1; $id <= 53; $id++) {
            $order = new WC_Order($id);
            $order->update_meta_data(WooCommerceOrder::INVOICE_CODE_META, 'invoice'.$id);
            $orders[$id] = $order;
        }

        $GLOBALS['velirapay_test_orders'] = $orders;
        $gateway = (new ReflectionClass(Gateway::class))->newInstanceWithoutConstructor();
        $gateway->settings = ['live_api_key' => 'vp_live_example'];
        $GLOBALS['velirapay_test_gateway'] = $gateway;
        $requests = [];
        $GLOBALS['velirapay_test_http'] = static function (string $url) use (&$requests): array {
            $requests[] = basename($url);

            return ['status' => 503, 'body' => '{"message":"Try later."}'];
        };

        Plugin::syncPendingOrders();

        $this->assertCount(50, $requests);
        $this->assertSame('invoice50', $requests[49]);
        $this->assertSame([51, 52, 53], get_option('velirapay_sync_order_ids'));
        $this->assertGreaterThanOrEqual(time(), wp_next_scheduled(Plugin::SYNC_BATCH_HOOK));

        Plugin::syncPendingOrders();
        $this->assertCount(50, $requests);
        $orders[51]->set_status('completed');
        unset($orders[52]);
        $GLOBALS['velirapay_test_orders'] = $orders;
        wp_clear_scheduled_hook(Plugin::SYNC_BATCH_HOOK);

        Plugin::syncOrderBatch();

        $this->assertCount(51, $requests);
        $this->assertSame('invoice53', $requests[50]);
        $this->assertFalse(get_option('velirapay_sync_order_ids'));
        $this->assertFalse(wp_next_scheduled(Plugin::SYNC_BATCH_HOOK));
    }

    /**
     * Charges that mean a customer is paying the invoice: inside the rate lock, a transfer confirming, or short.
     *
     * @return iterable<string, array{string}>
     */
    public static function paymentsInProgress(): iterable
    {
        yield 'a charge awaiting payment or confirming' => ['pending'];
        yield 'a short payment' => ['underpaid'];
        yield 'a paid charge before the invoice catches up' => ['paid'];
    }

    #[DataProvider('paymentsInProgress')]
    public function test_the_hold_stock_timer_does_not_cancel_an_order_whose_invoice_is_being_paid(string $chargeStatus): void
    {
        $order = $this->pendingOrder();
        $this->answer(200, (string) json_encode(['data' => ['id' => 'invoice1042', 'status' => 'open', 'amount' => '49.90', 'currency' => 'EUR', 'charges' => [
            ['id' => 'oldcharge000', 'status' => 'expired', 'asset' => 'ETH'],
            ['id' => 'k3v9x2m7q8wz', 'status' => $chargeStatus, 'asset' => 'BTC'],
        ]]]));

        $this->assertFalse(Plugin::keepOrderBeingPaid(true, $order));
        $this->assertSame($chargeStatus === 'underpaid' ? 'on-hold' : 'pending', $order->get_status());
        $this->assertSame(['https://api.velirapay.com/v1/invoices/invoice1042'], $this->requests);
    }

    /**
     * Replies that cannot rule out a payment in progress.
     *
     * @return iterable<string, array{string}>
     */
    public static function unreadableInvoices(): iterable
    {
        yield 'no invoice' => ['{"data":{}}'];
        yield 'no charge list' => ['{"data":{"id":"invoice1042","status":"open"}}'];
        yield 'missing charge status' => ['{"data":{"id":"invoice1042","status":"open","charges":[{"id":"k3v9x2m7q8wz"}]}}'];
    }

    #[DataProvider('unreadableInvoices')]
    public function test_an_unreadable_invoice_leaves_a_recent_order_time_to_finish_paying(string $body): void
    {
        $order = $this->pendingOrder();
        $order->set_date_created(gmdate('c', time() - 70 * 60));
        $this->answer(200, $body);

        $this->assertFalse(Plugin::keepOrderBeingPaid(true, $order));
        $this->assertSame('pending', $order->get_status());

        $order->set_date_created(gmdate('c', time() - DAY_IN_SECONDS));
        $this->assertTrue(Plugin::keepOrderBeingPaid(true, $order));
    }

    public function test_the_hold_stock_timer_marks_an_order_paid_instead_of_cancelling_it_when_its_invoice_was_paid(): void
    {
        $order = $this->pendingOrder();
        $this->answer(200, '{"data":{"id":"invoice1042","number":"INV-0042","status":"paid","amount":"49.90","currency":"EUR","charges":[{"id":"k3v9x2m7q8wz","status":"paid","asset":"BTC"}]}}');

        $this->assertFalse(Plugin::keepOrderBeingPaid(true, $order));
        $this->assertSame('processing', $order->get_status());
    }

    /**
     * The order waits for a new payment, which its paid invoice cannot bring, so its stock is not held for it.
     */
    public function test_the_hold_stock_timer_cancels_an_order_opened_again_after_its_invoice_was_paid(): void
    {
        $order = $this->pendingOrder();
        $this->answer(200, '{"data":{"id":"invoice1042","number":"INV-0042","status":"paid","amount":"49.90","currency":"EUR","charges":[{"id":"k3v9x2m7q8wz","status":"paid","asset":"BTC"}]}}');
        $this->assertFalse(Plugin::keepOrderBeingPaid(true, $order));
        $order->set_status('pending');

        $this->assertTrue(Plugin::keepOrderBeingPaid(true, $order));

        $order->delete_meta_data(WooCommerceOrder::EVENTS_META);
        $this->assertTrue(Plugin::keepOrderBeingPaid(true, $order));
        $this->assertSame('pending', $order->get_status());
    }

    /**
     * An order held for its payment has no payment date, so its void, refused because the invoice was paid, applies the invoice again.
     */
    public function test_an_order_opened_again_after_its_payment_was_held_stays_cancelled_once_the_timer_cancels_it(): void
    {
        foreach (['accepted' => ['49.90', '"2026-12-28T10:00:00.000000Z"'], 'for another total' => ['39.90', 'null']] as $case => [$amount, $acceptedAt]) {
            unset($GLOBALS['velirapay_test_events']);
            $order = $this->pendingOrder();
            $this->route([
                'GET invoices/invoice1042' => [200, '{"data":{"id":"invoice1042","status":"paid","amount":"'.$amount.'","currency":"EUR","charges":[{"id":"charge1042","status":"paid","accepted_at":'.$acceptedAt.'}]}}'],
                'POST invoices/invoice1042/void' => [409, '{"message":"This invoice was already paid."}'],
            ]);
            Plugin::checkStatus($order);
            $this->assertSame('on-hold', $order->get_status(), $case);
            $order->set_status('pending');
            $notes = wc_get_order_notes(['order_id' => 1042]);

            $this->assertTrue(Plugin::keepOrderBeingPaid(true, $order), $case);
            $order->set_status('cancelled');
            Plugin::voidInvoiceOfCancelledOrder(1042, $order);
            $this->assertSame([[Plugin::SETTLE_HOOK, [1042]]], $this->scheduled(), $case);
            Plugin::settlePaidOrder(1042);

            $this->assertSame('cancelled', $order->get_status(), $case);
            $this->assertEquals($notes, wc_get_order_notes(['order_id' => 1042]), $case);
        }
    }

    /**
     * Checkout can replace the paid invoice while the timer waits for VeliraPay's answer, and the customer is then about to pay the new one.
     */
    public function test_the_hold_stock_timer_keeps_an_order_opened_again_whose_paid_invoice_was_just_replaced(): void
    {
        $order = $this->pendingOrder();
        $order->update_meta_data(WooCommerceOrder::EVENTS_META, ['paid:k3v9x2m7q8wz']);
        $current = clone $order;
        WooCommerceOrder::rememberInvoice($current, ['id' => 'newinvoice34'], 'live');
        $GLOBALS['velirapay_test_http'] = static function () use ($current): array {
            $GLOBALS['velirapay_test_orders'] = [1042 => $current];

            return ['status' => 200, 'body' => '{"data":{"id":"invoice1042","status":"paid","amount":"49.90","currency":"EUR","charges":[{"id":"k3v9x2m7q8wz","status":"paid","accepted_at":null}]}}'];
        };

        $this->assertFalse(Plugin::keepOrderBeingPaid(true, $order));
    }

    public function test_an_order_whose_completion_could_not_be_saved_is_kept_from_the_hold_stock_timer(): void
    {
        $order = new class(1042) extends WC_Order
        {
            public function payment_complete(mixed $transactionId = ''): bool
            {
                return false;
            }
        };
        $order->update_meta_data(WooCommerceOrder::INVOICE_CODE_META, 'invoice1042');
        $this->pendingOrder();
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $this->answer(200, '{"data":{"id":"invoice1042","status":"paid","amount":"49.90","currency":"EUR","charges":[{"id":"k3v9x2m7q8wz","status":"paid","accepted_at":null}]}}');

        $this->assertFalse(Plugin::keepOrderBeingPaid(true, $order));
        $this->assertSame('pending', $order->get_status());
    }

    /**
     * Invoices nobody is paying, and answers that never change.
     *
     * @return iterable<string, array{int, string}>
     */
    public static function nothingToWaitFor(): iterable
    {
        yield 'an open invoice whose quotes ran out' => [200, '{"data":{"id":"invoice1042","status":"open","charges":[{"id":"k3v9x2m7q8wz","status":"expired","asset":"BTC"}]}}'];
        yield 'an open invoice no coin was picked for' => [200, '{"data":{"id":"invoice1042","status":"open","charges":[]}}'];
        yield 'a voided invoice' => [200, '{"data":{"id":"invoice1042","status":"void","charges":[]}}'];
        yield 'an invoice of the other mode or account' => [404, '{"message":"No such object."}'];
        yield 'a revoked key' => [401, '{"message":"Invalid API key."}'];
        yield 'a key without the permission' => [403, '{"message":"This API key does not have the invoices:read permission."}'];
    }

    #[DataProvider('nothingToWaitFor')]
    public function test_the_hold_stock_timer_cancels_an_order_nobody_is_paying(int $status, string $body): void
    {
        $order = $this->pendingOrder();
        $this->answer($status, $body);

        $this->assertTrue(Plugin::keepOrderBeingPaid(true, $order));
        $this->assertSame('pending', $order->get_status());
    }

    public function test_while_the_api_cannot_be_reached_only_orders_young_enough_to_be_being_paid_are_kept(): void
    {
        update_option('woocommerce_hold_stock_minutes', '60');
        $young = $this->pendingOrder();
        $young->set_date_created(gmdate('c', time() - 149 * 60));
        $old = $this->pendingOrder(1043);
        $old->set_date_created(gmdate('c', time() - 151 * 60));
        $this->answer(503, '{"message":"Try later."}');

        $this->assertFalse(Plugin::keepOrderBeingPaid(true, $young));
        $this->assertTrue(Plugin::keepOrderBeingPaid(true, $old));
        $this->assertCount(1, $this->requests);
    }

    public function test_the_hold_stock_timer_is_left_alone_for_orders_it_would_not_cancel_or_that_are_not_paid_with_velirapay(): void
    {
        $other = $this->pendingOrder();
        $other->set_payment_method('cod');
        $unpaid = $this->pendingOrder(1043);
        $unpaid->delete_meta_data(WooCommerceOrder::INVOICE_CODE_META);
        $this->answer(200, '{"data":{"id":"invoice1042","status":"open","charges":[{"id":"k3v9x2m7q8wz","status":"pending","asset":"BTC"}]}}');

        $this->assertFalse(Plugin::keepOrderBeingPaid(false, $this->pendingOrder(1044)));
        $this->assertTrue(Plugin::keepOrderBeingPaid(true, $other));
        $this->assertTrue(Plugin::keepOrderBeingPaid(true, $unpaid));
        $this->assertSame([], $this->requests);
    }

    public function test_a_void_that_cannot_reach_the_api_is_tried_again_from_wp_cron_and_noted_only_when_it_gives_up(): void
    {
        $order = $this->pendingOrder();
        $order->set_status('cancelled');
        $this->route(['POST invoices/invoice1042/void' => [503, '{"message":"Service Unavailable"}']]);

        Plugin::voidInvoiceOfCancelledOrder(1042, $order);

        foreach ([2 => 1, 3 => 5, 4 => 15, 5 => 60] as $attempt => $minutes) {
            $at = wp_next_scheduled(Plugin::VOID_HOOK, [1042, 'invoice1042', $attempt]);
            $this->assertIsInt($at, "Attempt {$attempt}");
            $this->assertEqualsWithDelta(time() + $minutes * 60, $at, 5);
            $this->assertSame([], wc_get_order_notes(['order_id' => 1042]));

            Plugin::retryVoid(1042, 'invoice1042', $attempt);
        }

        $this->assertCount(5, $this->sent);
        $this->assertFalse(wp_next_scheduled(Plugin::VOID_HOOK, [1042, 'invoice1042', 6]));
        $this->assertSame(['The VeliraPay invoice could not be voided: Service Unavailable'], array_column(wc_get_order_notes(['order_id' => 1042]), 'content'));
    }

    public function test_a_retried_void_is_dropped_once_the_order_is_no_longer_cancelled_or_has_another_invoice(): void
    {
        $order = $this->pendingOrder();
        $this->route([]);

        Plugin::retryVoid(1042, 'invoice1042', 2);
        $order->set_status('cancelled');
        Plugin::retryVoid(1042, 'otherinvoice', 2);

        $this->assertSame([], $this->sent);
    }

    /**
     * A recovered invoice with payment in progress must still be found by the next payment event.
     */
    public function test_a_recovered_invoice_still_confirming_on_a_void_retry_stays_linked(): void
    {
        $order = $this->pendingOrder();
        $order->set_status('cancelled');
        WooCommerceOrder::setInvoiceAside($order, 'invoice1042', 'live');
        $this->route([
            'POST invoices/invoice1042/void' => [409, '{"message":"Conflict."}'],
            'GET invoices/invoice1042' => [200, '{"data":{"id":"invoice1042","status":"open","charges":[{"id":"charge1042","status":"pending","asset":"BTC"}]}}'],
        ]);

        Plugin::retryVoid(1042, 'invoice1042', 2, 'live');

        $this->assertSame('invoice1042', WooCommerceOrder::invoiceCodeOf($order));
        $this->assertSame([], WooCommerceOrder::supersededInvoiceCodesOf($order));
        $this->assertSame('cancelled', $order->get_status());
        $this->assertFalse(wp_next_scheduled(Plugin::SETTLE_HOOK, [1042]));
    }

    /**
     * A payment on an old invoice cannot be applied by polling its replacement.
     */
    public function test_a_paid_old_invoice_on_a_void_retry_leaves_the_replacement_alone(): void
    {
        $order = $this->pendingOrder();
        $order->set_status('cancelled');
        WooCommerceOrder::rememberInvoice($order, ['id' => 'newinvoice'], 'live');
        $this->route([
            'POST invoices/invoice1042/void' => [409, '{"message":"Conflict."}'],
            'GET invoices/invoice1042' => [200, '{"data":{"id":"invoice1042","status":"paid","amount":"49.90","currency":"EUR","charges":[{"id":"charge1042","status":"paid","accepted_at":null}]}}'],
        ]);

        Plugin::retryVoid(1042, 'invoice1042', 2, 'live');

        $this->assertSame('newinvoice', WooCommerceOrder::invoiceCodeOf($order));
        $this->assertFalse(wp_next_scheduled(Plugin::SETTLE_HOOK, [1042]));
        $this->assertSame(['VeliraPay invoice invoice1042 was paid but is no longer the invoice for this order. Check the payment in the VeliraPay dashboard.'], array_column(wc_get_order_notes(['order_id' => 1042]), 'content'));
    }

    /**
     * A failed status read after a refused void must still give a paid order a chance to settle.
     */
    public function test_a_failed_read_after_a_refused_void_is_retried_until_the_paid_order_is_recovered(): void
    {
        $order = $this->pendingOrder();
        $order->set_status('cancelled');
        $conflict = [409, '{"message":"Only open invoices without a payment on its way can be voided."}'];
        $this->route([
            'POST invoices/invoice1042/void' => $conflict,
            'GET invoices/invoice1042' => [503, '{"message":"Try again."}'],
        ]);

        Plugin::voidInvoiceOfCancelledOrder(1042, $order);

        $this->assertIsInt(wp_next_scheduled(Plugin::VOID_HOOK, [1042, 'invoice1042', 2]));
        $this->assertSame([], wc_get_order_notes(['order_id' => 1042]));
        $this->route([
            'POST invoices/invoice1042/void' => $conflict,
            'GET invoices/invoice1042' => [200, '{"data":{"id":"invoice1042","status":"paid","amount":"49.90","currency":"EUR","charges":[{"id":"charge1042","status":"paid","accepted_at":null}]}}'],
        ]);

        Plugin::retryVoid(1042, 'invoice1042', 2);

        $this->assertIsInt(wp_next_scheduled(Plugin::SETTLE_HOOK, [1042]));
        Plugin::settlePaidOrder(1042);
        $this->assertSame('processing', $order->get_status());
    }

    /**
     * A status read refused permanently needs a note because cancelled orders are outside the hourly poll.
     */
    public function test_a_permanently_unreadable_invoice_after_a_refused_void_is_noted(): void
    {
        $order = $this->pendingOrder();
        $order->set_status('cancelled');
        $this->route([
            'POST invoices/invoice1042/void' => [409, '{"message":"Conflict."}'],
            'GET invoices/invoice1042' => [403, '{"message":"Missing invoices:read."}'],
        ]);

        Plugin::voidInvoiceOfCancelledOrder(1042, $order);

        $this->assertSame(['The VeliraPay invoice could not be voided: Missing invoices:read.'], array_column(wc_get_order_notes(['order_id' => 1042]), 'content'));
        $this->assertSame([], $GLOBALS['velirapay_test_events'] ?? []);
    }

    public function test_a_void_refused_because_a_payment_keeps_the_invoice_payable_says_so(): void
    {
        $order = $this->pendingOrder();
        $order->set_status('cancelled');
        $this->route([
            'POST invoices/invoice1042/void' => [409, '{"message":"Only open invoices without a payment on its way can be voided."}'],
            'GET invoices/invoice1042' => [200, '{"data":{"id":"invoice1042","status":"open","charges":[{"id":"k3v9x2m7q8wz","status":"underpaid","asset":"BTC"}]}}'],
        ]);

        Plugin::voidInvoiceOfCancelledOrder(1042, $order);

        $this->assertSame(['VeliraPay invoice invoice1042 could not be voided: a short payment, or one still confirming, keeps it payable. Check it in the VeliraPay dashboard, where a short payment has to be accepted before it can be refunded. Accepting a short payment brings this order back on hold, and a payment that completes the invoice brings it back to Processing; WooCommerce takes its stock again either way.'], array_column(wc_get_order_notes(['order_id' => 1042]), 'content'));
        $this->assertSame([], $GLOBALS['velirapay_test_events'] ?? []);
    }

    public function test_a_void_refused_for_an_order_its_invoice_cannot_bring_back_does_not_say_it_would(): void
    {
        $trashed = $this->pendingOrder();
        $trashed->set_status('trash');
        $paid = $this->pendingOrder(1043);
        $paid->set_status('cancelled');
        $paid->set_date_paid('2026-11-01T10:00:00+00:00');
        $this->route([
            'POST invoices/invoice1042/void' => [409, '{"message":"Only open invoices without a payment on its way can be voided."}'],
            'GET invoices/invoice1042' => [200, '{"data":{"id":"invoice1042","status":"open","charges":[{"id":"k3v9x2m7q8wz","status":"underpaid","asset":"BTC"}]}}'],
            'POST invoices/invoice1043/void' => [409, '{"message":"Only open invoices without a payment on its way can be voided."}'],
            'GET invoices/invoice1043' => [200, '{"data":{"id":"invoice1043","status":"open","charges":[{"id":"m2q7w4e9r1ty","status":"underpaid","asset":"BTC"}]}}'],
        ]);

        Plugin::retryVoid(1042, 'invoice1042', 1);
        Plugin::voidInvoiceOfCancelledOrder(1043, $paid);

        $this->assertSame(['VeliraPay invoice invoice1042 could not be voided: a short payment, or one still confirming, keeps it payable. Check it in the VeliraPay dashboard, where a short payment has to be accepted before it can be refunded.'], array_column(wc_get_order_notes(['order_id' => 1042]), 'content'));
        $this->assertSame(['VeliraPay invoice invoice1043 could not be voided: a short payment, or one still confirming, keeps it payable. Check it in the VeliraPay dashboard, where a short payment has to be accepted before it can be refunded.'], array_column(wc_get_order_notes(['order_id' => 1043]), 'content'));
    }

    public function test_a_void_refused_because_the_invoice_is_already_settled_adds_no_note(): void
    {
        $order = $this->pendingOrder();
        $order->set_status('cancelled');
        $this->route([
            'POST invoices/invoice1042/void' => [409, '{"message":"Only open invoices without a payment on its way can be voided."}'],
            'GET invoices/invoice1042' => [200, '{"data":{"id":"invoice1042","status":"void","charges":[]}}'],
        ]);

        Plugin::voidInvoiceOfCancelledOrder(1042, $order);

        $this->assertSame([], wc_get_order_notes(['order_id' => 1042]));
    }

    public function test_an_invoice_of_the_other_mode_or_account_is_noted_without_retrying(): void
    {
        $order = $this->pendingOrder();
        $order->set_status('cancelled');
        $this->route([]);

        Plugin::voidInvoiceOfCancelledOrder(1042, $order);

        $this->assertSame(['VeliraPay invoice invoice1042 could not be voided with the current API key: it belongs to the other mode or another account. Void it in the VeliraPay dashboard.'], array_column(wc_get_order_notes(['order_id' => 1042]), 'content'));
        $this->assertSame([], $GLOBALS['velirapay_test_events'] ?? []);
    }

    /**
     * An invoice is voided with the key of the mode it was made in, so one made live is still closed after the store was switched to test mode, right away or from WP-Cron.
     */
    public function test_an_invoice_is_voided_in_the_mode_it_was_made_in_after_the_store_switched_modes(): void
    {
        $order = $this->pendingOrder();
        $order->update_meta_data(WooCommerceOrder::INVOICE_MODE_META, 'live');
        $order->set_status('cancelled');
        $gateway = (new ReflectionClass(Gateway::class))->newInstanceWithoutConstructor();
        $gateway->settings = ['live_api_key' => 'vp_live_example', 'test_api_key' => 'vp_test_example', 'testmode' => 'yes'];
        $GLOBALS['velirapay_test_gateway'] = $gateway;
        $keys = [];
        $GLOBALS['velirapay_test_http'] = function (string $url, array $args) use (&$keys): array {
            $key = is_array($args['headers'] ?? null) ? ($args['headers']['Authorization'] ?? null) : null;
            $key = is_string($key) ? $key : '';
            $keys[] = $key;

            return str_contains($key, 'vp_live_')
                ? ['status' => 200, 'body' => '{"data":{"id":"invoice1042","status":"void"}}']
                : ['status' => 404, 'body' => '{"message":"No such object."}'];
        };

        Plugin::voidInvoiceOfCancelledOrder(1042, $order);
        Plugin::retryVoid(1042, 'invoice1042', 2, 'live');

        $this->assertSame(['Bearer vp_live_example', 'Bearer vp_live_example'], $keys);
        $this->assertContains('The VeliraPay invoice was voided; it can no longer be paid.', array_column(wc_get_order_notes(['order_id' => 1042]), 'content'));
    }

    /**
     * A missing key for the invoice's mode leaves the void to the merchant.
     */
    public function test_a_missing_live_key_notes_the_failed_void_without_using_the_test_key(): void
    {
        $order = $this->pendingOrder();
        $order->set_status('cancelled');
        $order->update_meta_data(WooCommerceOrder::INVOICE_MODE_META, 'live');
        Plugin::gateway()->settings = ['testmode' => 'yes', 'test_api_key' => 'vp_test_example'];
        $this->route([]);

        Plugin::voidInvoiceOfCancelledOrder(1042, $order);

        $this->assertSame([], $this->sent);
        $this->assertSame(['VeliraPay invoice invoice1042 could not be voided because there is no live API key. Check it in the VeliraPay dashboard.'], array_column(wc_get_order_notes(['order_id' => 1042]), 'content'));
    }

    public function test_a_voided_invoice_is_noted(): void
    {
        $order = $this->pendingOrder();
        $order->set_status('cancelled');
        $this->route(['POST invoices/invoice1042/void' => [200, '{"data":{"id":"invoice1042","status":"void"}}']]);

        Plugin::voidInvoiceOfCancelledOrder(1042, $order);

        $this->assertSame(['The VeliraPay invoice was voided; it can no longer be paid.'], array_column(wc_get_order_notes(['order_id' => 1042]), 'content'));
    }

    /**
     * The invoice page offers a way back to pay with another method, and its invoice stays payable when that fails.
     */
    public function test_cancelling_an_order_last_tried_with_another_payment_method_voids_its_invoice(): void
    {
        $order = $this->pendingOrder();
        $order->set_payment_method('stripe');
        $order->set_status('cancelled');
        $this->route(['POST invoices/invoice1042/void' => [200, '{"data":{"id":"invoice1042","status":"void"}}']]);

        Plugin::voidInvoiceOfCancelledOrder(1042, $order);

        $this->assertSame(['POST invoices/invoice1042/void'], $this->sent);
        $this->assertSame(['The VeliraPay invoice was voided; it can no longer be paid.'], array_column(wc_get_order_notes(['order_id' => 1042]), 'content'));
    }

    public function test_cancelling_an_order_moved_to_another_payment_method_whose_invoice_was_paid_leaves_it_cancelled_with_a_note(): void
    {
        $order = $this->pendingOrder();
        $order->set_payment_method('stripe');
        $order->set_status('cancelled');
        $this->route([
            'POST invoices/invoice1042/void' => [409, '{"message":"This invoice was already paid."}'],
            'GET invoices/invoice1042' => [200, '{"data":{"id":"invoice1042","status":"paid","amount":"49.90","currency":"EUR","charges":[{"id":"charge1042","status":"paid","accepted_at":null}]}}'],
        ]);

        Plugin::voidInvoiceOfCancelledOrder(1042, $order);

        $this->assertSame('cancelled', $order->get_status());
        $this->assertSame(['VeliraPay invoice invoice1042 was paid but is no longer the invoice for this order. Check the payment in the VeliraPay dashboard.'], array_column(wc_get_order_notes(['order_id' => 1042]), 'content'));
        $this->assertSame([], $GLOBALS['velirapay_test_events'] ?? []);
    }

    /**
     * WooCommerce reports a payment by card both as a completed payment and as a new status, in the customer's checkout.
     */
    public function test_an_order_paid_with_another_payment_method_voids_its_invoice_once_from_wp_cron(): void
    {
        $order = $this->pendingOrder();
        $order->update_meta_data(WooCommerceOrder::INVOICE_MODE_META, 'live');
        $order->set_payment_method('stripe');
        $this->route(['POST invoices/invoice1042/void' => [200, '{"data":{"id":"invoice1042","status":"void"}}']]);
        Plugin::init();

        $order->payment_complete('ch_example');
        $this->fire('woocommerce_order_status_changed', 1042, 'pending', 'processing', $order);
        $this->fire('woocommerce_payment_complete', 1042, 'ch_example');

        $this->assertSame([], $this->sent);
        $this->assertSame([[Plugin::VOID_HOOK, [1042, 'invoice1042', 1, 'live']]], $this->scheduled());

        $this->fire(Plugin::VOID_HOOK, 1042, 'invoice1042', 1, 'live');

        $this->assertSame(['POST invoices/invoice1042/void'], $this->sent);
        $this->assertSame('processing', $order->get_status());
        $this->assertSame(['The VeliraPay invoice was voided; it can no longer be paid.'], array_column(wc_get_order_notes(['order_id' => 1042]), 'content'));

        unset($GLOBALS['velirapay_test_events']);
        $order->set_status('completed');
        $this->fire('woocommerce_order_status_changed', 1042, 'processing', 'completed', $order);
        $this->fire('woocommerce_payment_complete', 1042, 'ch_example');

        $this->assertSame([], $this->scheduled());
    }

    public function test_an_order_marked_paid_by_hand_with_another_payment_method_voids_its_invoice(): void
    {
        $order = $this->pendingOrder();
        $order->set_payment_method('bacs');
        $order->set_status('on-hold');
        Plugin::voidInvoiceOnPaidStatus(1042, 'pending', 'on-hold', $order);

        $this->assertSame([], $this->scheduled());

        $order->set_status('completed');
        Plugin::voidInvoiceOnPaidStatus(1042, 'on-hold', 'completed', $order);

        $this->assertSame([[Plugin::VOID_HOOK, [1042, 'invoice1042', 1]]], $this->scheduled());
    }

    /**
     * Payments an order can have got from VeliraPay: its method when it was paid, and the event remembered on it.
     *
     * @return iterable<string, array{string, string|null}>
     */
    public static function velirapayPayments(): iterable
    {
        yield 'paid, or a held one moved on by the merchant' => ['velirapay', null];
        yield 'paid, then moved to another method' => ['cod', 'paid:charge1042'];
        yield 'accepted, then moved to another method' => ['cod', 'accepted:charge1042'];
        yield 'held for its amount, then moved to another method' => ['cod', 'amount-mismatch:invoice1042'];
        yield 'noted on a custom status, then moved to another method' => ['cod', 'left-alone:invoice1042'];
    }

    #[DataProvider('velirapayPayments')]
    public function test_an_order_velirapay_was_paid_for_never_has_its_invoice_voided(string $method, ?string $event): void
    {
        $order = $this->pendingOrder();
        $order->payment_complete('charge1042');
        $order->set_payment_method($method);

        if ($event !== null) {
            $order->update_meta_data(WooCommerceOrder::EVENTS_META, [$event]);
        }

        $this->route([]);

        Plugin::voidInvoiceOnPaidStatus(1042, 'on-hold', 'processing', $order);
        Plugin::voidInvoiceOfOrderPaidAnotherWay(1042);
        Plugin::retryVoid(1042, 'invoice1042', 1);

        $this->assertSame([], $this->scheduled());
        $this->assertSame([], $this->sent);
    }

    /**
     * What VeliraPay was paid with an invoice the order replaced since says nothing of its current one, which the customer
     * could still pay.
     */
    public function test_an_order_opened_again_and_then_paid_by_card_voids_the_invoice_it_was_given_meanwhile(): void
    {
        $order = $this->pendingOrder();
        $order->update_meta_data(WooCommerceOrder::INVOICE_MODE_META, 'live');
        $this->route([
            'GET invoices/invoice1042' => [200, '{"data":{"id":"invoice1042","status":"paid","amount":"49.90","currency":"EUR","charges":[{"id":"charge1042","status":"paid","accepted_at":null}]}}'],
            'POST invoices' => [201, '{"data":{"id":"invoice1043","number":"INV-1043","status":"open","amount":"49.90","currency":"EUR","hosted_url":"https://velirapay.com/i/invoice1043","charges":[]}}'],
        ]);
        Plugin::gateway()->process_payment(1042);
        $this->assertSame('processing', $order->get_status());
        $order->set_status('pending');
        Plugin::gateway()->process_payment(1042);
        $this->assertSame('invoice1043', WooCommerceOrder::invoiceCodeOf($order));

        $order->set_payment_method('stripe');
        $order->payment_complete('ch_example');
        Plugin::voidInvoiceOfOrderPaidAnotherWay(1042);

        $this->assertSame([[Plugin::VOID_HOOK, [1042, 'invoice1043', 1, 'live']]], $this->scheduled());

        unset($GLOBALS['velirapay_test_events']);
        (new WooCommerceOrder($order))->rememberEvent('paid:charge1043');
        Plugin::voidInvoiceOfOrderPaidAnotherWay(1042);

        $this->assertSame([], $this->scheduled());
    }

    public function test_a_void_scheduled_for_a_paid_order_is_dropped_once_the_order_waits_for_payment_again(): void
    {
        $order = $this->pendingOrder();
        $order->set_payment_method('stripe');
        $order->payment_complete('ch_example');
        $order->set_status('pending');
        $this->route([]);

        Plugin::retryVoid(1042, 'invoice1042', 1);

        $this->assertSame([], $this->sent);
    }

    public function test_the_invoice_of_an_order_paid_another_way_with_a_payment_on_its_way_is_noted(): void
    {
        $order = $this->pendingOrder();
        $order->set_payment_method('stripe');
        $order->payment_complete('ch_example');
        $this->route([
            'POST invoices/invoice1042/void' => [409, '{"message":"A payment is on its way."}'],
            'GET invoices/invoice1042' => [200, '{"data":{"id":"invoice1042","status":"open","charges":[{"id":"charge1042","status":"underpaid"}]}}'],
        ]);

        Plugin::retryVoid(1042, 'invoice1042', 1);

        $this->assertSame('processing', $order->get_status());
        $this->assertSame(['VeliraPay invoice invoice1042 could not be voided: a short payment, or one still confirming, keeps it payable. Check it in the VeliraPay dashboard, where a short payment has to be accepted before it can be refunded.'], array_column(wc_get_order_notes(['order_id' => 1042]), 'content'));
    }

    public function test_the_privacy_policy_guide_says_what_is_sent_to_velirapay(): void
    {
        Plugin::addPrivacyPolicyContent();

        $this->assertSame([[
            'VeliraPay for WooCommerce',
            '<p>When a customer pays with crypto, this store sends VeliraPay (velirapay.com), its crypto payment processor, the available customer details (billing name, billing or account email, billing company, billing address and VAT number), the order total and currency, and the order number, to create an invoice the customer then pays on VeliraPay&#039;s hosted page.</p>'
            .'<p>In live mode, when a customer email address is available, VeliraPay sends the customer, on the store&#039;s behalf, a receipt when the payment confirms, a notice when it falls short, and a notice of each refund recorded.</p>'
            .'<p>VeliraPay&#039;s privacy policy: https://velirapay.com/privacy</p>',
        ]], $GLOBALS['velirapay_test_privacy'] ?? null);

        unset($GLOBALS['velirapay_test_privacy']);
    }

    public function test_the_signature_header_is_unslashed_and_sanitized_unchanged_and_still_verifies(): void
    {
        $payload = '{"id":"whd_1","event_id":"evt_1","event":"invoice.paid","mode":"live","data":{"invoice":{"code":"invoice1042"}}}';
        $timestamp = time();
        // Signed with the old and the new secret, as VeliraPay does for a day after a secret is rotated.
        $header = Signature::header($payload, 'whsec_old', $timestamp).',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec_new');
        // WordPress adds slashes to $_SERVER, as to $_GET and $_POST.
        $_SERVER['HTTP_X_VELIRAPAY_SIGNATURE'] = addslashes($header);

        $this->assertMatchesRegularExpression('/^t=\d+,v1=[0-9a-f]{64},v1=[0-9a-f]{64}$/', $header);
        $this->assertSame($header, Plugin::signatureHeader());
        $this->assertTrue(Signature::verify($payload, Plugin::signatureHeader(), ['whsec_new']));
        $this->assertTrue(Signature::verify($payload, Plugin::signatureHeader(), ['whsec_old']));

        unset($_SERVER['HTTP_X_VELIRAPAY_SIGNATURE']);

        $this->assertNull(Plugin::signatureHeader());
    }

    public function test_api_requests_never_follow_a_redirect_with_the_key(): void
    {
        $sent = [];
        $GLOBALS['velirapay_test_http'] = static function (string $url, array $args) use (&$sent): array {
            $sent[] = $args;

            return ['status' => 302, 'body' => ''];
        };
        $client = new Client('vp_live_example', Plugin::httpTransport(), Plugin::userAgent());

        try {
            $client->retrieveInvoice('invoice1042');
            $this->fail('No exception was thrown.');
        } catch (ApiException $exception) {
            $this->assertSame(302, $exception->status);
        }

        $this->assertCount(1, $sent);
        $this->assertSame(0, $sent[0]['redirection'] ?? null);
        $this->assertSame('Bearer vp_live_example', is_array($sent[0]['headers'] ?? null) ? ($sent[0]['headers']['Authorization'] ?? null) : null);
    }

    public function test_a_key_refused_while_the_store_runs_is_shown_until_the_same_kind_of_request_succeeds(): void
    {
        $this->pendingOrder();
        $client = new Client('vp_live_example', Plugin::httpTransport(), Plugin::userAgent());
        $this->route(['POST invoices' => [403, '{"message":"This API key does not have the invoices:write permission."}']]);

        try {
            $client->createInvoice(['amount' => '49.90'], 'key');
        } catch (ApiException) {
        }

        $this->assertStringContainsString('VeliraPay refused the live API key: This API key does not have the invoices:write permission.', $this->notices());

        // The hourly poll's reads succeed, but say nothing of what the checkout needs.
        $this->route(['GET invoices/invoice1042' => [200, '{"data":{"id":"invoice1042","status":"open","charges":[]}}']]);
        $client->retrieveInvoice('invoice1042');

        $this->assertStringContainsString('invoices:write', $this->notices());

        $this->route(['POST invoices' => [201, '{"data":{"id":"invoice1042","status":"open","hosted_url":"https://velirapay.com/i/invoice1042"}}']]);
        $client->createInvoice(['amount' => '49.90'], 'key');

        $this->assertStringNotContainsString('refused', $this->notices());
    }

    public function test_a_refused_invoice_read_is_shown_while_the_coins_on_offer_are_listed(): void
    {
        $this->pendingOrder();
        $client = new Client('vp_live_example', Plugin::httpTransport(), Plugin::userAgent());
        $this->route([
            'GET assets?currency=EUR' => [403, '{"message":"This API key may not be used from 203.0.113.9."}'],
            'GET invoices/invoice1042' => [403, '{"message":"This API key does not have the invoices:read permission."}'],
        ]);

        foreach ([static fn () => $client->listAssets('EUR'), static fn () => $client->retrieveInvoice('invoice1042')] as $request) {
            try {
                $request();
            } catch (ApiException) {
            }
        }

        $this->assertStringContainsString('may not be used from 203.0.113.9.', $this->notices());
        $this->assertStringContainsString('invoices:read', $this->notices());

        // The checkout lists the coins every ten minutes, which needs no permission, so it only ends a refusal of the key.
        $this->route(['GET assets?currency=EUR' => [200, '{"data":[{"id":"BTC","accepted":true,"minimum_price":"0.50"}]}']]);
        $client->listAssets('EUR');

        $this->assertStringNotContainsString('203.0.113.9', $this->notices());
        $this->assertStringContainsString('invoices:read', $this->notices());

        $this->route(['GET invoices/invoice1042' => [200, '{"data":{"id":"invoice1042","status":"open","charges":[]}}']]);
        $client->retrieveInvoice('invoice1042');

        $this->assertStringNotContainsString('refused', $this->notices());
    }

    public function test_notices_only_show_on_the_plugins_screen_and_woocommerce_settings_and_orders(): void
    {
        $this->pendingOrder();
        $GLOBALS['velirapay_test_currency'] = 'JPY';

        foreach (['plugins', 'woocommerce_page_wc-settings', 'woocommerce_page_wc-orders', 'edit-shop_order'] as $screen) {
            $GLOBALS['velirapay_test_screen'] = $screen;
            $this->assertStringContainsString('VeliraPay cannot take payments in JPY', $this->notices(), $screen);
        }

        foreach (['dashboard', 'edit-post', 'woocommerce_page_wc-admin'] as $screen) {
            $GLOBALS['velirapay_test_screen'] = $screen;
            $this->assertSame('', $this->notices(), $screen);
        }
    }

    /**
     * A saved key for another mode cannot create the invoice the checkout would ask for.
     */
    public function test_a_gateway_with_a_key_for_the_wrong_mode_is_not_offered_at_checkout(): void
    {
        $this->pendingOrder();
        $gateway = Plugin::gateway();
        $gateway->settings = ['live_api_key' => 'vp_test_example'];

        $this->assertFalse($gateway->is_available());
        $this->assertStringContainsString('has no live API key', $this->notices());
    }

    public function test_an_account_that_takes_no_coin_is_explained_when_checkout_found_so(): void
    {
        $this->pendingOrder();
        $gateway = Plugin::gateway();
        $cart = new WC_Cart;
        $cart->set_total('49.90');
        $GLOBALS['velirapay_test_cart'] = $cart;

        $this->assertStringNotContainsString('takes no coin', $this->notices());

        $this->answer(200, '{"data":[{"id":"BTC","accepted":false,"minimum_price":"0.50"},{"id":"ETH","accepted":false,"minimum_price":"0.50"}]}');
        $this->assertFalse($gateway->is_available());
        $this->assertStringContainsString('VeliraPay is not offered at checkout: your VeliraPay account takes no coin in live mode yet.', $this->notices());

        unset($GLOBALS['velirapay_test_transients']);
        $this->answer(200, '{"data":[{"id":"BTC","accepted":true,"minimum_price":"0.50"}]}');
        $this->assertTrue($gateway->is_available());
        $this->assertStringNotContainsString('takes no coin', $this->notices());

        unset($GLOBALS['velirapay_test_cart']);
    }

    /**
     * Statuses of an order whose invoice can still be paid.
     *
     * @return iterable<string, array{string}>
     */
    public static function unpaidStatuses(): iterable
    {
        yield 'pending' => ['pending'];
        yield 'on hold' => ['on-hold'];
        yield 'failed' => ['failed'];
    }

    #[DataProvider('unpaidStatuses')]
    public function test_trashing_an_unpaid_order_voids_its_invoice_from_wp_cron(string $status): void
    {
        $order = $this->pendingOrder();
        $order->set_status($status);
        $this->route(['POST invoices/invoice1042/void' => [200, '{"data":{"id":"invoice1042","status":"void"}}']]);

        Plugin::voidInvoiceOfRemovedOrder(1042, $order);
        // On the posts table, trashing through WooCommerce fires WordPress's own trash hook as well.
        Plugin::voidInvoiceOfTrashedPost(1042);

        $this->assertSame([], $this->sent);
        $this->assertCount(1, is_array($GLOBALS['velirapay_test_events'] ?? null) ? $GLOBALS['velirapay_test_events'] : []);
        $this->assertIsInt(wp_next_scheduled(Plugin::VOID_HOOK, [1042, 'invoice1042', 1]));

        $order->set_status('trash');
        Plugin::retryVoid(1042, 'invoice1042', 1);

        $this->assertSame(['POST invoices/invoice1042/void'], $this->sent);
        $this->assertSame(['The VeliraPay invoice was voided; it can no longer be paid.'], array_column(wc_get_order_notes(['order_id' => 1042]), 'content'));
    }

    #[DataProvider('unpaidStatuses')]
    public function test_trashing_an_unpaid_order_last_tried_with_another_payment_method_voids_its_invoice(string $status): void
    {
        $order = $this->pendingOrder();
        $order->set_payment_method('cod');
        $order->set_status($status);

        Plugin::voidInvoiceOfRemovedOrder(1042, $order);

        $this->assertSame([[Plugin::VOID_HOOK, [1042, 'invoice1042', 1]]], $this->scheduled());
    }

    public function test_deleting_an_unpaid_order_voids_its_invoice_once_it_is_gone(): void
    {
        $order = $this->pendingOrder();
        $this->route(['POST invoices/invoice1042/void' => [200, '{"data":{"id":"invoice1042","status":"void"}}']]);

        Plugin::voidInvoiceOfRemovedOrder(1042, $order);
        unset($GLOBALS['velirapay_test_orders']);
        Plugin::retryVoid(1042, 'invoice1042', 1);

        $this->assertSame(['POST invoices/invoice1042/void'], $this->sent);
        $this->assertSame(['Invoice invoice1042 of a deleted order: The VeliraPay invoice was voided; it can no longer be paid.'], $GLOBALS['velirapay_test_logs'] ?? null);
    }

    public function test_removing_an_order_that_cannot_be_paid_any_more_leaves_its_invoice_alone(): void
    {
        $paid = $this->pendingOrder();
        $paid->set_status('processing');
        $cancelled = $this->pendingOrder(1043);
        $cancelled->set_status('cancelled');

        Plugin::voidInvoiceOfRemovedOrder(1042, $paid);
        Plugin::voidInvoiceOfRemovedOrder(1043, $cancelled);
        Plugin::voidInvoiceOfTrashedPost(999);

        $this->assertSame([], $GLOBALS['velirapay_test_events'] ?? []);
    }

    /**
     * Create a pending order paid with VeliraPay through the checkout, with an invoice, and a live-mode gateway.
     */
    private function pendingOrder(int $id = 1042): WC_Order
    {
        $order = new WC_Order($id);
        $order->update_meta_data(WooCommerceOrder::INVOICE_CODE_META, 'invoice'.$id);
        $order->set_date_created(gmdate('c'));
        $this->orders[$id] = $order;
        $GLOBALS['velirapay_test_orders'] = $this->orders;

        $gateway = (new ReflectionClass(Gateway::class))->newInstanceWithoutConstructor();
        $gateway->settings = ['live_api_key' => 'vp_live_example'];
        $GLOBALS['velirapay_test_gateway'] = $gateway;

        return $order;
    }

    /**
     * Run what the plugin registered for a hook, each callback with as many arguments as it takes.
     */
    private function fire(string $hook, mixed ...$args): void
    {
        $hooks = is_array($GLOBALS['velirapay_test_hooks'] ?? null) ? $GLOBALS['velirapay_test_hooks'] : [];
        $this->assertIsArray($hooks[$hook] ?? null, "Nothing is registered for {$hook}.");

        foreach ($hooks[$hook] as $registered) {
            $this->assertTrue(is_array($registered) && is_callable($registered[0] ?? null) && is_int($registered[1] ?? null));
            $registered[0](...array_slice($args, 0, $registered[1]));
        }
    }

    /**
     * Get the hook and arguments of each event scheduled.
     *
     * @return list<array{mixed, mixed}>
     */
    private function scheduled(): array
    {
        $events = is_array($GLOBALS['velirapay_test_events'] ?? null) ? $GLOBALS['velirapay_test_events'] : [];

        return array_values(array_map(static fn (mixed $event): array => is_array($event) ? [$event[1] ?? null, $event[2] ?? null] : [null, null], $events));
    }

    /**
     * Get the admin notices the plugin prints for the store's configuration.
     */
    private function notices(): string
    {
        ob_start();
        Plugin::configurationNotices();

        return (string) ob_get_clean();
    }

    /**
     * Answer each request by its method and path, a 404 for any other, recording the method and path of each.
     *
     * @param  array<string, array{int, string}>  $answers
     */
    private function route(array $answers): void
    {
        $this->sent = [];
        $GLOBALS['velirapay_test_http'] = function (string $url, array $args) use ($answers): array {
            $route = (is_string($args['method'] ?? null) ? $args['method'] : '').' '.substr($url, strlen('https://api.velirapay.com/v1/'));
            $this->sent[] = $route;
            [$status, $body] = $answers[$route] ?? [404, '{"message":"No such object."}'];

            return ['status' => $status, 'body' => $body];
        };
    }

    /**
     * Answer every request the same way, recording each URL.
     */
    private function answer(int $status, string $body): void
    {
        $this->requests = [];
        $GLOBALS['velirapay_test_http'] = function (string $url) use ($status, $body): array {
            $this->requests[] = $url;

            return ['status' => $status, 'body' => $body];
        };
    }

    /**
     * Clear the store, scheduler and HTTP doubles after polling.
     */
    protected function tearDown(): void
    {
        unset(
            $GLOBALS['velirapay_test_orders'],
            $GLOBALS['velirapay_test_gateway'],
            $GLOBALS['velirapay_test_http'],
            $GLOBALS['velirapay_test_options'],
            $GLOBALS['velirapay_test_schedule'],
            $GLOBALS['velirapay_test_events'],
            $GLOBALS['velirapay_test_hooks'],
            $GLOBALS['velirapay_test_transients'],
            $GLOBALS['velirapay_test_logs'],
            $GLOBALS['velirapay_test_currency'],
            $GLOBALS['velirapay_test_screen'],
            $_SERVER['HTTP_X_VELIRAPAY_SIGNATURE'],
        );

        parent::tearDown();
    }
}
