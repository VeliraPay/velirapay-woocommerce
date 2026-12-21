<?php

declare(strict_types=1);

namespace VeliraPay\WooCommerce\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use VeliraPay\WooCommerce\Gateway;
use VeliraPay\WooCommerce\Orders\WooCommerceOrder;
use VeliraPay\WooCommerce\Plugin;
use VeliraPay\WooCommerce\Webhooks\Signature;
use WC_Order;

/**
 * An order whose invoice was made live goes on being settled with the live key and secret after the store is switched
 * to test mode, while the settings still hold them; a test order is never fulfilled once the store is back in live mode.
 *
 * The real gateway checks order 1042 out against VeliraPay's API kept in memory: a key reads, makes and voids the
 * invoices of its own mode alone and is told 404 for any other, and an invoice's code is unique across both modes, as
 * invoices.code is. Deliveries are shaped as QueueInvoiceWebhookDeliveries shapes them and handed to the handler
 * Plugin::receiveWebhook() answers them with.
 */
final class ModeSwitchTest extends TestCase
{
    private const LIVE_KEY = 'vp_live_example';

    private const TEST_KEY = 'vp_test_example';

    private const LIVE_SECRET = 'whsec_live_2b7Qf9LkXw3NcR8vT1mZ5pYs0HdJ4gUe6AoKiVbE';

    private const TEST_SECRET = 'whsec_test_9zY8xW7vU6tS5rQ4pO3nM2lK1jH0gF9eD8cB7aA6';

    /**
     * The invoices VeliraPay holds, by code, as GET /v1/invoices/{id} gives them.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $invoices = [];

    /**
     * The mode each invoice was made in, by code.
     *
     * @var array<string, string>
     */
    private array $modes = [];

    /**
     * The answer VeliraPay recorded for each idempotency key.
     *
     * @var array<string, array{status: int, body: string}>
     */
    private array $receipts = [];

    /**
     * What was asked of VeliraPay, with which mode's key, and what it answered, in order.
     *
     * @var list<string>
     */
    private array $asked = [];

    private WC_Order $order;

    private Gateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->order = new WC_Order(1042);
        $this->order->set_date_created(gmdate('c', time() - 61 * 60));
        $GLOBALS['velirapay_test_orders'] = [1042 => $this->order];

        // A store set up for both modes, as the settings page asks, and working in live mode.
        $gateway = (new ReflectionClass(Gateway::class))->newInstanceWithoutConstructor();
        $gateway->settings = [
            'testmode' => 'no',
            'live_api_key' => self::LIVE_KEY,
            'test_api_key' => self::TEST_KEY,
            'live_webhook_secret' => self::LIVE_SECRET,
            'test_webhook_secret' => self::TEST_SECRET,
        ];
        $this->gateway = $gateway;
        $GLOBALS['velirapay_test_gateway'] = $gateway;

        $GLOBALS['velirapay_test_http'] = fn (string $url, array $args): array => $this->answer($url, $args);
    }

    /**
     * The delivery the tests below send is one the store takes: in live mode it completes the order.
     */
    public function test_a_live_paid_delivery_completes_its_order_while_the_store_is_in_live_mode(): void
    {
        $code = $this->checkOut('live');
        $this->pay($code);

        $response = $this->receive($this->delivery('invoice.paid', 'live', $code), self::LIVE_SECRET);

        $this->assertSame(['status' => 200, 'body' => "Handled invoice.paid for invoice {$code}."], $response);
        $this->assertSame('processing', $this->order->get_status());
    }

    /**
     * The customer pays a live invoice while the store is switched to test mode. The delivery is signed with the live
     * secret the store still holds and names an order that says its invoice is a live one.
     */
    public function test_a_live_paid_delivery_completes_its_live_order_after_the_store_switched_to_test_mode(): void
    {
        $code = $this->checkOut('live');
        $this->switchTo('test');
        $this->pay($code);

        $response = $this->receive($this->delivery('invoice.paid', 'live', $code), self::LIVE_SECRET);

        $this->assertSame('live', WooCommerceOrder::invoiceModeOf($this->order));
        $this->assertSame('processing', $this->order->get_status(), $this->story($response));
    }

    /**
     * A customer inside the rate lock of a live invoice is still paying it, whatever mode the store was switched to since.
     */
    public function test_the_hold_stock_timer_keeps_a_live_order_a_customer_is_paying_after_the_store_switched_to_test_mode(): void
    {
        $code = $this->checkOut('live');
        $this->switchTo('test');
        $this->startPaying($code);
        $this->asked = [];

        $shouldCancel = Plugin::keepOrderBeingPaid(true, $this->order);

        $this->assertFalse($shouldCancel, $this->story());
        $this->assertContains("live key: GET invoices/{$code} → 200", $this->asked);
        $this->assertSame([], $this->askedWithTheTestKey());
    }

    /**
     * The paid delivery arrives, then WooCommerce's hold stock timer runs over the order. A paid order is never left
     * cancelled as unpaid.
     */
    public function test_a_live_order_paid_while_the_store_is_in_test_mode_is_not_cancelled_as_unpaid(): void
    {
        $code = $this->checkOut('live');
        $this->switchTo('test');
        $this->pay($code);

        $response = $this->receive($this->delivery('invoice.paid', 'live', $code), self::LIVE_SECRET);
        $this->holdStockTimerRuns();

        $this->assertSame('processing', $this->order->get_status(), $this->story($response));
    }

    /**
     * The ways the store asks VeliraPay about an order's invoice without a webhook.
     *
     * @return iterable<string, array{Closure(WC_Order): void}>
     */
    public static function polls(): iterable
    {
        yield 'the hourly poll' => [static function (WC_Order $order): void {
            Plugin::syncPendingOrders();
        }];

        yield 'Check VeliraPay status on the order' => [static function (WC_Order $order): void {
            Plugin::checkStatus($order);
        }];
    }

    /**
     * A webhook that never arrived is made up for by reading the invoice, with the key of the mode it was made in.
     *
     * @param  Closure(WC_Order): void  $poll
     */
    #[DataProvider('polls')]
    public function test_a_live_orders_paid_invoice_is_read_with_the_live_key_after_the_store_switched_to_test_mode(Closure $poll): void
    {
        $code = $this->checkOut('live');
        $this->switchTo('test');
        $this->pay($code);
        $this->asked = [];

        $poll($this->order);

        $this->assertContains("live key: GET invoices/{$code} → 200", $this->asked, $this->story());
        $this->assertSame([], $this->askedWithTheTestKey());
        $this->assertSame('processing', $this->order->get_status(), $this->story());
    }

    /**
     * The hourly poll goes on reading live orders while the store is in test mode with no test key saved.
     */
    public function test_the_hourly_poll_reads_live_orders_while_the_store_in_test_mode_has_only_its_live_key(): void
    {
        $code = $this->checkOut('live');
        $this->switchTo('test');
        $this->gateway->settings['test_api_key'] = '';
        $this->pay($code);

        Plugin::syncPendingOrders();

        $this->assertSame('processing', $this->order->get_status(), $this->story());
    }

    /**
     * Cancelling a live order whose payment was never heard of, with the store in test mode, finds its invoice paid
     * when the void is refused, and completes the order rather than leaving it cancelled: from WP-Cron, once the
     * cancellation has run every listener, never from inside it.
     */
    public function test_a_cancelled_live_order_whose_invoice_was_paid_is_completed_when_its_void_is_refused(): void
    {
        $code = $this->checkOut('live');
        $this->switchTo('test');
        $this->pay($code);
        $this->asked = [];

        $this->order->update_status('cancelled');
        Plugin::voidInvoiceOfCancelledOrder(1042, $this->order);

        $this->assertSame('cancelled', $this->order->get_status());
        $this->assertSame([[Plugin::SETTLE_HOOK, [1042]]], $this->scheduled());

        Plugin::settlePaidOrder(1042);

        $this->assertSame([
            "live key: POST invoices/{$code}/void → 409",
            "live key: GET invoices/{$code} → 200",
            "live key: GET invoices/{$code} → 200",
        ], $this->asked);
        $this->assertSame('processing', $this->order->get_status(), $this->story());
    }

    /**
     * A cancelled order is outside the recurring poll once its one-off recovery has run.
     */
    public function test_a_cancelled_order_records_a_failed_write_and_can_be_settled_by_checking_again(): void
    {
        $order = new class(1042) extends WC_Order
        {
            public bool $fail = true;

            public function payment_complete(mixed $transactionId = ''): bool
            {
                return ! $this->fail && parent::payment_complete($transactionId);
            }
        };
        $this->order = $order;
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $code = $this->checkOut('live');
        $this->pay($code);
        $order->update_status('cancelled');
        Plugin::voidInvoiceOfCancelledOrder(1042, $order);

        Plugin::settlePaidOrder(1042);

        $this->assertSame('cancelled', $order->get_status());
        $this->assertStringContainsString('could not save', implode(' ', $this->notes()));
        $this->assertStringContainsString('Check VeliraPay status', implode(' ', $this->notes()));

        $order->fail = false;
        Plugin::checkStatus($order);
        $this->assertSame('processing', $order->get_status());
    }

    /**
     * A paid invoice that cannot be read again when WP-Cron comes to apply it leaves a note saying how to bring the
     * order back, rather than a cancelled paid order nobody is told of.
     */
    public function test_a_paid_invoice_that_cannot_be_read_again_to_bring_its_cancelled_order_back_is_noted(): void
    {
        $code = $this->checkOut('live');
        $this->pay($code);
        $this->order->update_status('cancelled');
        Plugin::voidInvoiceOfCancelledOrder(1042, $this->order);
        $GLOBALS['velirapay_test_http'] = static fn (): array => self::json(503, ['message' => 'Service unavailable.']);

        Plugin::settlePaidOrder(1042);

        $this->assertSame('cancelled', $this->order->get_status());
        $this->assertSame(["VeliraPay invoice {$code} was found paid when this order was cancelled, but could not be read again to bring the order back. Use \"Check VeliraPay status\" once VeliraPay can be reached."], array_slice($this->notes(), 1));
    }

    /**
     * A paid order an admin cancels keeps its cancellation: its paid invoice has nothing left to apply, so nothing is
     * scheduled or noted.
     */
    public function test_cancelling_an_order_already_paid_leaves_it_cancelled(): void
    {
        $code = $this->checkOut('live');
        $this->pay($code);
        $this->receive($this->delivery('invoice.paid', 'live', $code), self::LIVE_SECRET);
        $notes = $this->notes();

        $this->order->update_status('cancelled');
        Plugin::voidInvoiceOfCancelledOrder(1042, $this->order);

        $this->assertSame([], $this->scheduled());
        $this->assertSame($notes, $this->notes());
    }

    /**
     * What happens to a live order whose live key is gone, or no longer reads it.
     *
     * @return iterable<string, array{string}>
     */
    public static function unusableLiveKeys(): iterable
    {
        yield 'no live key saved' => [''];
        yield 'a live key VeliraPay refuses' => ['vp_live_revoked'];
    }

    /**
     * Without a live key that can read its invoice, a live order is kept from the hold stock timer while the customer
     * may still be paying it, since its webhook can still complete it, and noted once; an older one is left to the timer.
     */
    #[DataProvider('unusableLiveKeys')]
    public function test_a_live_order_without_a_usable_live_key_is_kept_from_the_timer_only_while_it_may_still_be_paid(string $liveKey): void
    {
        $this->checkOut('live');
        $this->switchTo('test');
        $this->gateway->settings['live_api_key'] = $liveKey;

        $this->assertFalse(Plugin::keepOrderBeingPaid(true, $this->order), $this->story());
        $this->assertFalse(Plugin::keepOrderBeingPaid(true, $this->order));
        $this->assertCount(1, array_filter($this->notes(), static fn (string $note): bool => str_contains($note, 'no live API key that can read it')), $this->story());
        $this->assertSame([], $this->askedWithTheTestKey());

        $this->order->set_date_created(gmdate('c', time() - 151 * 60));

        $this->assertTrue(Plugin::keepOrderBeingPaid(true, $this->order));
    }

    /**
     * Whoever holds the test secret, which is handed around more freely than the live one, can write a test-mode
     * delivery naming a live order's invoice, whose code the customer sees in the invoice page's address. VeliraPay
     * never sends one, since no test invoice has that code.
     */
    public function test_a_test_delivery_never_completes_an_order_whose_invoice_was_made_live(): void
    {
        $code = $this->checkOut('live');
        $this->switchTo('test');
        $forged = $this->delivery('invoice.paid', 'test', $code, paid: true);

        $response = $this->receive($forged, self::TEST_SECRET);

        $this->assertSame(['status' => 200, 'body' => "Ignored: invoice {$code} was made in live mode."], $response);
        $this->assertSame('pending', $this->order->get_status(), $this->story($response));
        $this->assertSame('open', $this->invoices[$code]['status']);
    }

    /**
     * In live mode the same forged delivery changes nothing either.
     */
    public function test_a_test_delivery_about_a_live_order_changes_nothing_while_the_store_is_in_live_mode(): void
    {
        $code = $this->checkOut('live');
        $forged = $this->delivery('invoice.paid', 'test', $code, paid: true);

        $response = $this->receive($forged, self::TEST_SECRET);

        $this->assertSame(200, $response['status']);
        $this->assertSame('pending', $this->order->get_status(), $this->story($response));
    }

    /**
     * Nor does a live delivery about an order whose invoice was made in test mode.
     */
    public function test_a_live_delivery_never_completes_an_order_whose_invoice_was_made_in_test_mode(): void
    {
        $this->switchTo('test');
        $code = $this->checkOut('test');
        $forged = $this->delivery('invoice.paid', 'live', $code, paid: true);

        $response = $this->receive($forged, self::LIVE_SECRET);

        $this->assertSame(['status' => 200, 'body' => "Ignored: invoice {$code} was made in test mode."], $response);
        $this->assertSame('pending', $this->order->get_status(), $this->story($response));
    }

    /**
     * A test order paid after the store went back to live mode is never fulfilled by its delivery, only noted, once;
     * the delivery is not taken as handled, so it is applied if it is sent again once the store is in test mode.
     */
    public function test_a_test_orders_paid_delivery_is_only_noted_once_the_store_is_back_in_live_mode(): void
    {
        $this->switchTo('test');
        $code = $this->checkOut('test');
        $this->switchTo('live');
        $this->pay($code);
        $delivery = $this->delivery('invoice.paid', 'test', $code);

        $first = $this->receive($delivery, self::TEST_SECRET);
        $this->receive($delivery, self::TEST_SECRET);

        $this->assertSame(['status' => 200, 'body' => 'Ignored: the gateway is in live mode.'], $first);
        $this->assertSame('pending', $this->order->get_status(), $this->story($first));
        $this->assertSame(["VeliraPay reports that test invoice {$code} was paid, but the store is in live mode now, so this order was not marked paid."], array_slice($this->notes(), 1));

        $this->switchTo('test');

        $this->assertSame(200, $this->receive($delivery, self::TEST_SECRET)['status']);
        $this->assertSame('processing', $this->order->get_status(), $this->story());
    }

    /**
     * A test order already marked paid while the store was in test mode is not told it was not, when its delivery is
     * sent again or its void is refused after the store went back to live mode.
     */
    public function test_a_test_order_paid_before_the_store_went_back_to_live_mode_is_not_noted_as_unpaid(): void
    {
        $this->switchTo('test');
        $code = $this->checkOut('test');
        $this->pay($code);
        $delivery = $this->delivery('invoice.paid', 'test', $code);
        $this->receive($delivery, self::TEST_SECRET);
        $this->switchTo('live');
        $notes = $this->notes();

        $this->assertSame(200, $this->receive($delivery, self::TEST_SECRET)['status']);

        $this->order->update_status('cancelled');
        Plugin::voidInvoiceOfCancelledOrder(1042, $this->order);

        $this->assertSame($notes, $this->notes(), $this->story());
        $this->assertSame([], $this->scheduled());
    }

    /**
     * Nor do the hourly poll, Check VeliraPay status, the hold stock timer or the void of the order the timer cancels
     * fulfil it: the order is left to the timer, and what VeliraPay says of its invoice is only noted.
     */
    public function test_no_poll_or_void_fulfils_a_test_order_once_the_store_is_back_in_live_mode(): void
    {
        $this->switchTo('test');
        $code = $this->checkOut('test');
        $this->switchTo('live');
        $this->pay($code);
        $this->asked = [];

        Plugin::syncPendingOrders();
        $this->assertSame([], $this->asked);

        Plugin::checkStatus($this->order);
        $this->assertSame('pending', $this->order->get_status());

        $this->holdStockTimerRuns();

        $this->assertSame("test key: GET invoices/{$code} → 200", $this->asked[0] ?? null, $this->story());
        $this->assertSame('cancelled', $this->order->get_status(), $this->story());
        $this->assertSame([
            'VeliraPay test invoice INV-0001 checked: it is paid. The store is in live mode now, so it was not applied to this order.',
            'Unpaid order cancelled - time limit reached.',
            "VeliraPay reports that test invoice {$code} was paid, but the store is in live mode now, so this order was not marked paid.",
        ], array_slice($this->notes(), 1), $this->story());
    }

    /**
     * An order placed before its invoice's mode was kept is settled in the mode the store is in, as before: after the
     * switch its live delivery is ignored and the timer, asking with the test key, lets WooCommerce cancel it.
     */
    public function test_an_order_placed_before_its_mode_was_kept_is_settled_in_the_stores_current_mode(): void
    {
        $code = $this->checkOut('live');
        $this->order->delete_meta_data(WooCommerceOrder::INVOICE_MODE_META);
        $this->switchTo('test');
        $this->pay($code);
        $this->asked = [];

        $response = $this->receive($this->delivery('invoice.paid', 'live', $code), self::LIVE_SECRET);

        $this->assertSame(['status' => 200, 'body' => 'Ignored: the gateway is in test mode.'], $response);
        $this->assertSame('pending', $this->order->get_status());
        $this->assertTrue(Plugin::keepOrderBeingPaid(true, $this->order));
        $this->assertSame(["test key: GET invoices/{$code} → 404"], $this->asked);
    }

    /**
     * Cancelling a live order after the switch voids its invoice with the live key.
     */
    public function test_cancelling_a_live_order_after_the_store_switched_to_test_mode_voids_its_live_invoice(): void
    {
        $code = $this->checkOut('live');
        $this->switchTo('test');
        $this->asked = [];

        $this->order->update_status('cancelled');
        Plugin::voidInvoiceOfCancelledOrder(1042, $this->order);

        $this->assertContains("live key: POST invoices/{$code}/void → 200", $this->asked);
        $this->assertSame([], $this->askedWithTheTestKey());
        $this->assertSame('void', $this->invoices[$code]['status']);
    }

    /**
     * Check the order out through the real gateway in the mode the store is in, and get the code of the invoice it made.
     */
    private function checkOut(string $mode): string
    {
        $result = $this->gateway->process_payment(1042);
        $code = WooCommerceOrder::invoiceCodeOf($this->order);

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/'.$code], $result);
        $this->assertSame($mode, $this->modes[$code] ?? null);
        $this->assertSame($mode, WooCommerceOrder::invoiceModeOf($this->order));

        return $code;
    }

    /**
     * Tick or untick "Test mode" in the gateway's settings, which leaves both modes' keys and secrets saved.
     */
    private function switchTo(string $mode): void
    {
        $this->gateway->settings['testmode'] = $mode === 'test' ? 'yes' : 'no';

        $this->assertSame($mode, Plugin::gateway()->mode());
    }

    /**
     * Get what was asked of VeliraPay with the test key, which knows no live invoice.
     *
     * @return list<string>
     */
    private function askedWithTheTestKey(): array
    {
        return array_values(array_filter($this->asked, static fn (string $request): bool => str_starts_with($request, 'test key:')));
    }

    /**
     * Get the WP-Cron events scheduled so far, each as its hook and arguments.
     *
     * @return list<array{0: mixed, 1: mixed}>
     */
    private function scheduled(): array
    {
        $events = is_array($GLOBALS['velirapay_test_events'] ?? null) ? $GLOBALS['velirapay_test_events'] : [];

        return array_values(array_map(static fn (mixed $event): array => is_array($event) ? [$event[1] ?? null, $event[2] ?? null] : [null, null], $events));
    }

    /**
     * Get the notes on the order, oldest first.
     *
     * @return list<string>
     */
    private function notes(): array
    {
        return array_map(static fn (mixed $note): string => is_scalar($note) ? (string) $note : '', array_column(wc_get_order_notes(['order_id' => 1042]), 'content'));
    }

    /**
     * Hand a delivery to the handler Plugin::receiveWebhook() answers it with, and get its answer.
     *
     * @return array{status: int, body: string}
     */
    private function receive(string $payload, string $secret): array
    {
        return Plugin::webhookHandler()->handle($payload, Signature::header($payload, $secret));
    }

    /**
     * Run WooCommerce's hold stock timer over the order as wc_cancel_unpaid_orders() does: a pending order the filter
     * lets it cancel is cancelled, which fires the hook the plugin voids the invoice on.
     */
    private function holdStockTimerRuns(): void
    {
        if (! $this->order->has_status('pending') || Plugin::keepOrderBeingPaid(true, $this->order) !== true) {
            return;
        }

        $this->order->update_status('cancelled', 'Unpaid order cancelled - time limit reached.');
        Plugin::voidInvoiceOfCancelledOrder(1042, $this->order);
    }

    /**
     * Build the JSON of a delivery about an invoice, in a mode, as VeliraPay sends it.
     *
     * @param  bool  $paid  Say the invoice was paid in full whatever VeliraPay holds, as a made-up delivery would.
     */
    private function delivery(string $event, string $mode, string $code, bool $paid = false): string
    {
        $invoice = $this->invoices[$code];
        $charges = $paid
            ? [['id' => 'charge000001', 'status' => 'paid', 'asset' => 'BTC', 'paid_at' => '2026-12-01T10:00:00.000000Z', 'accepted_at' => null]]
            : (is_array($invoice['charges'] ?? null) ? $invoice['charges'] : []);

        return json_encode([
            'id' => '5f0c6f5e-8d1b-4a53-9a57-3c2b1d0e9f87',
            'event_id' => '9b1f7a3e-2c4d-4e8f-a6b0-1d2c3e4f5a6b',
            'event' => $event,
            'mode' => $mode,
            'created_at' => '2026-12-01T10:00:01.000000Z',
            'data' => ['invoice' => [
                'code' => $code,
                'number' => $invoice['number'] ?? null,
                'status' => $paid ? 'paid' : ($invoice['status'] ?? null),
                'amount' => $invoice['amount'] ?? null,
                'currency' => $invoice['currency'] ?? null,
                'customer_name' => $invoice['customer_name'] ?? null,
                'customer_email' => $invoice['customer_email'] ?? null,
                'memo' => $invoice['memo'] ?? null,
                'hosted_url' => $invoice['hosted_url'] ?? null,
                'success_url' => $invoice['success_url'] ?? null,
                'cancel_url' => $invoice['cancel_url'] ?? null,
                // A webhook names a charge by "code", the API by "id".
                'charges' => array_map(static fn (array $charge): array => [
                    'code' => $charge['id'] ?? null,
                    'status' => $charge['status'] ?? null,
                    'asset' => $charge['asset'] ?? null,
                    'paid_at' => $charge['paid_at'] ?? null,
                    'accepted_at' => $charge['accepted_at'] ?? null,
                ], array_values(array_filter($charges, 'is_array'))),
                'paid_at' => $paid ? '2026-12-01T10:00:00.000000Z' : ($invoice['paid_at'] ?? null),
            ]],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Have the customer pick a coin on the invoice's page, which starts a charge and its rate lock.
     */
    private function startPaying(string $code): void
    {
        $this->invoices[$code]['charges'] = [['id' => 'charge000001', 'status' => 'pending', 'asset' => 'BTC', 'paid_at' => null, 'accepted_at' => null]];
    }

    /**
     * Mark an invoice paid in full by a charge nobody had to accept.
     */
    private function pay(string $code): void
    {
        $this->invoices[$code]['status'] = 'paid';
        $this->invoices[$code]['paid_at'] = '2026-12-01T10:00:00.000000Z';
        $this->invoices[$code]['charges'] = [['id' => 'charge000001', 'status' => 'paid', 'asset' => 'BTC', 'paid_at' => '2026-12-01T10:00:00.000000Z', 'accepted_at' => null]];
    }

    /**
     * Answer a request as VeliraPay's API would, for the mode of the key it came with.
     *
     * @param  array<array-key, mixed>  $args
     * @return array{status: int, body: string}
     */
    private function answer(string $url, array $args): array
    {
        $method = is_string($args['method'] ?? null) ? $args['method'] : '';
        $path = substr((string) parse_url($url, PHP_URL_PATH), strlen('/v1/'));
        $headers = is_array($args['headers'] ?? null) ? $args['headers'] : [];
        $idempotencyKey = is_string($headers['Idempotency-Key'] ?? null) ? $headers['Idempotency-Key'] : '';
        $body = is_string($args['body'] ?? null) ? $args['body'] : '';

        $mode = match ($headers['Authorization'] ?? null) {
            'Bearer '.self::LIVE_KEY => 'live',
            'Bearer '.self::TEST_KEY => 'test',
            default => null,
        };

        $found = [];

        $answer = match (true) {
            $mode === null => self::json(401, ['message' => 'Invalid API key.']),
            $method === 'POST' && $path === 'invoices' => $this->create($mode, $idempotencyKey, $body),
            $method === 'GET' && $path === 'invoices' => self::json(200, ['data' => []]),
            $method === 'GET' && preg_match('~^invoices/([a-z0-9]+)$~', $path, $found) === 1 => $this->shown($mode, $found[1]),
            $method === 'POST' && preg_match('~^invoices/([a-z0-9]+)/void$~', $path, $found) === 1 => $this->voided($mode, $found[1]),
            default => self::json(404, ['message' => 'No such object.']),
        };

        $this->asked[] = sprintf('%s key: %s %s → %d', $mode ?? 'unknown', $method, $path, $answer['status']);

        return $answer;
    }

    /**
     * Create an invoice in the key's mode, or replay the answer its idempotency key was given before.
     *
     * @return array{status: int, body: string}
     */
    private function create(string $mode, string $idempotencyKey, string $body): array
    {
        if (isset($this->receipts[$mode.' '.$idempotencyKey])) {
            return $this->receipts[$mode.' '.$idempotencyKey];
        }

        $number = count($this->invoices) + 1;
        $code = sprintf('%sinvoice%04d', $mode, $number);
        $invoice = ['id' => $code, 'number' => sprintf('INV-%04d', $number), 'status' => 'open', 'hosted_url' => 'https://velirapay.com/i/'.$code, 'charges' => [], 'paid_at' => null];

        foreach ((array) json_decode($body, true) as $field => $value) {
            if (is_string($field) && $field !== 'send_email') {
                $invoice[$field] = $value;
            }
        }

        $this->invoices[$code] = $invoice;
        $this->modes[$code] = $mode;

        return $this->receipts[$mode.' '.$idempotencyKey] = self::json(201, ['data' => $invoice]);
    }

    /**
     * Give one invoice by its code to a key of its mode; to the other mode's key it does not exist.
     *
     * @return array{status: int, body: string}
     */
    private function shown(string $mode, string $code): array
    {
        return ($this->modes[$code] ?? null) === $mode
            ? self::json(200, ['data' => $this->invoices[$code]])
            : self::json(404, ['message' => 'No such object.']);
    }

    /**
     * Void an open invoice nobody is paying, for a key of its mode.
     *
     * @return array{status: int, body: string}
     */
    private function voided(string $mode, string $code): array
    {
        if (($this->modes[$code] ?? null) !== $mode) {
            return self::json(404, ['message' => 'No such object.']);
        }

        if ($this->invoices[$code]['status'] !== 'open' || $this->invoices[$code]['charges'] !== []) {
            return self::json(409, ['message' => 'Only open invoices without a payment on its way can be voided.']);
        }

        $this->invoices[$code]['status'] = 'void';

        return self::json(200, ['data' => $this->invoices[$code]]);
    }

    /**
     * Say what the store answered a delivery with, what it asked of VeliraPay and what became of the order, for a failed
     * assertion to show.
     *
     * @param  array{status: int, body: string}|null  $response
     */
    private function story(?array $response = null): string
    {
        $held = [];

        foreach ($this->invoices as $code => $invoice) {
            $held[] = sprintf('%s (%s, %s)', $code, $this->modes[$code], is_string($invoice['status']) ? $invoice['status'] : '');
        }

        return sprintf(
            "The delivery was answered: %s.\nAsked of VeliraPay: %s.\nVeliraPay holds: %s.\nThe store works in %s mode; the order is %s, says its invoice is a %s one, and was noted: %s.",
            $response === null ? 'none sent' : $response['status'].' '.$response['body'],
            implode('; ', $this->asked) ?: 'nothing',
            implode(', ', $held) ?: 'nothing',
            $this->gateway->mode(),
            $this->order->get_status(),
            WooCommerceOrder::invoiceModeOf($this->order) ?: 'unknown',
            implode(' | ', $this->notes()) ?: 'nothing',
        );
    }

    /**
     * Shape a JSON answer.
     *
     * @param  array<string, mixed>  $body
     * @return array{status: int, body: string}
     */
    private static function json(int $status, array $body): array
    {
        return ['status' => $status, 'body' => (string) json_encode($body)];
    }

    protected function tearDown(): void
    {
        unset(
            $GLOBALS['velirapay_test_orders'],
            $GLOBALS['velirapay_test_http'],
            $GLOBALS['velirapay_test_transients'],
            $GLOBALS['velirapay_test_notices'],
            $GLOBALS['velirapay_test_gateway'],
            $GLOBALS['velirapay_test_options'],
            $GLOBALS['velirapay_test_schedule'],
            $GLOBALS['velirapay_test_events'],
            $GLOBALS['velirapay_test_logs'],
        );

        parent::tearDown();
    }
}
