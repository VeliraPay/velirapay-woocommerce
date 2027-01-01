<?php

declare(strict_types=1);

namespace VeliraPay\WooCommerce\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VeliraPay\WooCommerce\Orders\StatusSync;
use VeliraPay\WooCommerce\Orders\WooCommerceOrder;
use WC_Order;

final class WooCommerceOrderTest extends TestCase
{
    #[DataProvider('settledStatuses')]
    public function test_delayed_payment_events_cannot_reopen_a_settled_order(string $status, bool $hasPaymentDate): void
    {
        $order = new WC_Order(1042);
        $order->set_status($status);

        if ($hasPaymentDate) {
            $order->set_date_paid('2026-11-01T12:00:00Z');
        }

        $wrapped = new WooCommerceOrder($order);
        $sync = new StatusSync;

        $sync->applyEvent($wrapped, 'charge.payment_detected', ['charge' => ['code' => 'charge123456', 'asset' => 'BTC']]);
        $sync->applyInvoice($wrapped, ['status' => 'void']);
        $sync->applyInvoice($wrapped, ['status' => 'paid', 'amount' => '49.90', 'currency' => 'EUR']);

        $this->assertSame($status, $order->get_status());
    }

    public function test_a_paid_invoice_completes_a_cancelled_order_without_a_payment_date_once(): void
    {
        $order = new WC_Order(1042);
        $order->set_status('cancelled');
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $invoice = ['code' => 'w7c2h5j9d3kx', 'number' => 'INV-0042', 'status' => 'paid', 'amount' => '49.90', 'currency' => 'EUR', 'charges' => [['id' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC']]];

        (new StatusSync)->applyInvoice(new WooCommerceOrder($order), $invoice);
        (new StatusSync)->applyInvoice(new WooCommerceOrder($order), $invoice);

        $this->assertSame('processing', $order->get_status());
        $this->assertNotNull($order->get_date_paid());
        $this->assertSame('z8x6c4v2b0nm', $order->get_transaction_id());
        $this->assertCount(1, wc_get_order_notes(['order_id' => 1042]));
    }

    /**
     * WooCommerce keeps the date and transaction of an earlier payment when an order goes back to waiting for one.
     */
    public function test_a_charge_completes_an_order_opened_again_after_a_payment_by_card(): void
    {
        $invoice = ['code' => 'w7c2h5j9d3kx', 'number' => 'INV-0042', 'status' => 'paid', 'amount' => '49.90', 'currency' => 'EUR', 'charges' => [['id' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC']]];

        foreach (['pending', 'failed'] as $status) {
            $order = new WC_Order(1042);
            $order->payment_complete('ch_card');
            $order->set_status($status);
            $GLOBALS['velirapay_test_orders'] = [1042 => $order];

            (new StatusSync)->applyInvoice(new WooCommerceOrder($order), $invoice);

            $this->assertSame('processing', $order->get_status(), $status);
            $this->assertSame('z8x6c4v2b0nm', $order->get_transaction_id());
        }

        unset($GLOBALS['velirapay_test_orders']);
    }

    /**
     * WooCommerce's payment_complete() answers true though the store refused the save, so the order is read again.
     */
    public function test_a_payment_the_store_did_not_save_is_not_taken_for_one(): void
    {
        $order = new WC_Order(1042);
        $GLOBALS['velirapay_test_orders'] = [1042 => new WC_Order(1042)];

        try {
            (new WooCommerceOrder($order))->markPaid('z8x6c4v2b0nm', 'Paid.');
            $this->fail('A payment that was not saved was taken for one.');
        } catch (\RuntimeException) {
            $GLOBALS['velirapay_test_orders'] = [1042 => $order];
            $this->assertSame([], wc_get_order_notes(['order_id' => 1042]));
        } finally {
            unset($GLOBALS['velirapay_test_orders']);
        }
    }

    /**
     * The date of an earlier payment reads back all the same, so the transaction tells that the new one was not saved.
     */
    public function test_a_payment_the_store_did_not_save_on_an_order_opened_again_is_not_taken_for_one(): void
    {
        $order = new WC_Order(1042);
        $order->payment_complete('ch_card');
        $order->set_status('pending');
        $GLOBALS['velirapay_test_orders'] = [1042 => clone $order];
        $wrapped = new WooCommerceOrder($order);

        (new StatusSync)->applyInvoice($wrapped, ['code' => 'w7c2h5j9d3kx', 'status' => 'paid', 'amount' => '49.90', 'currency' => 'EUR', 'charges' => [['id' => 'z8x6c4v2b0nm', 'status' => 'paid', 'accepted_at' => null]]]);

        $this->assertFalse($wrapped->hasHandledEvent('paid:z8x6c4v2b0nm'));
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $this->assertSame([], wc_get_order_notes(['order_id' => 1042]));
    }

    public function test_a_kept_request_for_an_invoice_reads_back_byte_for_byte(): void
    {
        $order = new WC_Order(1042);
        $body = '{"customer_business_name":"Acme \"Back\\\\slash\" GmbH","memo":"Ordre n°1042 à Café"}';

        $started = WooCommerceOrder::startInvoiceAttempt($order, 'test', 'oldinvoice12', $body);

        $this->assertSame($started, WooCommerceOrder::invoiceAttemptOf($order));
        $this->assertSame($body, $started['body']);
        $this->assertSame('woocommerce-order-1042-wc_order_example-1', $started['key']);
    }

    /**
     * @param  array<array-key, mixed>|string  $kept
     */
    #[DataProvider('malformedRequests')]
    public function test_a_malformed_request_for_an_invoice_is_not_read_back(array|string $kept): void
    {
        $order = new WC_Order(1042);
        $order->update_meta_data(WooCommerceOrder::INVOICE_ATTEMPT_META, $kept);

        $this->assertNull(WooCommerceOrder::invoiceAttemptOf($order));
    }

    /**
     * Remove the store double after each order.
     */
    protected function tearDown(): void
    {
        unset($GLOBALS['velirapay_test_orders'], $GLOBALS['velirapay_test_logs']);

        parent::tearDown();
    }

    /**
     * Orders whose payment must not be applied again.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function settledStatuses(): iterable
    {
        yield 'refunded' => ['refunded', false];
        yield 'cancelled after payment' => ['cancelled', true];
        yield 'custom fulfilment status' => ['shipped', true];
    }

    /**
     * Requests for an invoice kept in a shape the plugin never writes, which are not sent again under any key.
     *
     * @return iterable<string, array{array<array-key, mixed>|string}>
     */
    public static function malformedRequests(): iterable
    {
        $kept = ['key' => 'woocommerce-order-1042-wc_order_example-1', 'mode' => 'live', 'time' => 1764590400, 'sent' => 1764590400, 'replaced' => '', 'body' => bin2hex('{"amount":"49.90"}')];

        yield 'not a list of fields' => ['woocommerce-order-1042-wc_order_example-1'];
        yield 'no key' => [array_diff_key($kept, ['key' => true])];
        yield 'an empty key' => [[...$kept, 'key' => '']];
        yield 'an unknown mode' => [[...$kept, 'mode' => 'staging']];
        yield 'a time that is not a number' => [[...$kept, 'time' => 'yesterday']];
        yield 'no last send' => [array_diff_key($kept, ['sent' => true])];
        yield 'no replaced invoice' => [array_diff_key($kept, ['replaced' => true])];
        yield 'a body that is not hex' => [[...$kept, 'body' => '{"amount":"49.90"}']];
        yield 'a body of an odd length' => [[...$kept, 'body' => substr($kept['body'], 1)]];
    }
}
