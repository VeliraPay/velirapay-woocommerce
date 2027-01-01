<?php

declare(strict_types=1);

namespace VeliraPay\WooCommerce\Tests;

use PHPUnit\Framework\TestCase;
use VeliraPay\WooCommerce\Orders\StatusSync;
use VeliraPay\WooCommerce\Orders\WooCommerceOrder;
use VeliraPay\WooCommerce\Tests\Support\FakeOrder;
use VeliraPay\WooCommerce\Tests\Support\FakeOrders;
use VeliraPay\WooCommerce\Webhooks\Handler;
use VeliraPay\WooCommerce\Webhooks\Signature;

final class HandlerTest extends TestCase
{
    private const LIVE_SECRET = 'whsec_live_2b7Qf9LkXw3NcR8vT1mZ5pYs0HdJ4gUe6AoKiVbE';

    private const TEST_SECRET = 'whsec_test_9zY8xW7vU6tS5rQ4pO3nM2lK1jH0gF9eD8cB7aA6';

    public function test_a_paid_invoice_marks_its_order_paid_and_is_remembered(): void
    {
        $order = new FakeOrder('pending');
        $payload = self::payload('invoice.paid', 'live', ['invoice' => [
            'code' => 'w7c2h5j9d3kx',
            'number' => 'INV-0042',
            'status' => 'paid',
            'amount' => '49.90',
            'currency' => 'EUR',
            'charges' => [['code' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC', 'accepted_at' => null]],
        ]]);

        $response = $this->handler($order)->handle($payload, Signature::header($payload, self::LIVE_SECRET));

        $this->assertSame(200, $response['status']);
        $this->assertSame('Handled invoice.paid for invoice w7c2h5j9d3kx.', $response['body']);
        $this->assertSame('processing', $order->status);
        $this->assertSame('z8x6c4v2b0nm', $order->transactionId);
        $this->assertSame(['paid:z8x6c4v2b0nm', '9b1f7a3e-2c4d-4e8f-a6b0-1d2c3e4f5a6b'], $order->events);
    }

    public function test_a_charge_event_finds_the_order_through_its_invoice(): void
    {
        $order = new FakeOrder('pending');
        $payload = self::payload('charge.payment_detected', 'live', [
            'charge' => ['code' => 'k3v9x2m7q8wz', 'status' => 'pending', 'asset' => 'BTC', 'asset_amount' => '0.002500000000000000', 'invoice' => ['code' => 'w7c2h5j9d3kx', 'number' => 'INV-0042']],
            'transaction' => ['amount' => '0.002500000000000000'],
        ]);

        $response = $this->handler($order)->handle($payload, Signature::header($payload, self::LIVE_SECRET));

        $this->assertSame(200, $response['status']);
        $this->assertSame('on-hold', $order->status);
    }

    public function test_a_bad_signature_is_refused(): void
    {
        $order = new FakeOrder('pending');
        $payload = self::payload('invoice.paid', 'live', ['invoice' => ['code' => 'w7c2h5j9d3kx', 'status' => 'paid']]);

        $this->assertSame(400, $this->handler($order)->handle($payload, Signature::header($payload, 'whsec_other'))['status']);
        $this->assertSame(400, $this->handler($order)->handle($payload, null)['status']);
        $this->assertSame(400, $this->handler($order)->handle($payload, Signature::header($payload, self::LIVE_SECRET, time() - 600))['status']);
        $this->assertSame('pending', $order->status);
        $this->assertSame([], $order->events);
    }

    /**
     * A test secret is handed around more freely than a live one, so it cannot vouch for a live order.
     */
    public function test_a_live_delivery_signed_with_the_test_secret_is_refused(): void
    {
        $order = new FakeOrder('pending');
        $payload = self::payload('invoice.paid', 'live', ['invoice' => ['code' => 'w7c2h5j9d3kx', 'status' => 'paid', 'amount' => '49.90', 'currency' => 'EUR']]);

        $response = $this->handler($order)->handle($payload, Signature::header($payload, self::TEST_SECRET));

        $this->assertSame(400, $response['status']);
        $this->assertSame('pending', $order->status);
        $this->assertSame([], $order->events);
    }

    /**
     * A delivery stored before VeliraPay said how a charge became paid is read against the invoice as it is now, so an accepted short payment is held even then.
     */
    public function test_a_paid_delivery_that_does_not_say_how_is_checked_against_the_invoice_as_it_is_now(): void
    {
        $order = new FakeOrder('pending');
        $payload = self::payload('invoice.paid', 'live', ['invoice' => ['code' => 'w7c2h5j9d3kx', 'number' => 'INV-0042', 'status' => 'paid', 'amount' => '49.90', 'currency' => 'EUR', 'charges' => [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC']]]]);
        $asked = [];
        $now = function (string $code) use (&$asked): array {
            $asked[] = $code;

            return ['id' => 'w7c2h5j9d3kx', 'number' => 'INV-0042', 'status' => 'paid', 'amount' => '49.90', 'currency' => 'EUR', 'charges' => [['id' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC', 'accepted_at' => '2026-11-24T10:00:00.000000Z']]];
        };
        $handler = new Handler(new FakeOrders(['w7c2h5j9d3kx' => $order]), new StatusSync, 'live', ['live' => [self::LIVE_SECRET], 'test' => []], $now);

        $this->assertSame(200, $handler->handle($payload, Signature::header($payload, self::LIVE_SECRET))['status']);
        $this->assertSame(['w7c2h5j9d3kx'], $asked);
        $this->assertSame('on-hold', $order->status);
        $this->assertNull($order->transactionId);

        // One that says so is believed as it came.
        $said = new FakeOrder('pending');
        $payload = self::payload('invoice.paid', 'live', ['invoice' => ['code' => 'w7c2h5j9d3kx', 'status' => 'paid', 'amount' => '49.90', 'currency' => 'EUR', 'charges' => [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC', 'accepted_at' => null]]]]);
        $handler = new Handler(new FakeOrders(['w7c2h5j9d3kx' => $said]), new StatusSync, 'live', ['live' => [self::LIVE_SECRET], 'test' => []], fn (string $code): array => throw new \LogicException('Not asked.'));

        $handler->handle($payload, Signature::header($payload, self::LIVE_SECRET));
        $this->assertSame('processing', $said->status);
    }

    /**
     * A paid status alone cannot distinguish a full payment from an accepted short one.
     */
    public function test_a_paid_delivery_without_a_paying_charge_waits_for_a_complete_invoice(): void
    {
        $order = new FakeOrder('pending');
        $invoice = ['status' => 'paid', 'amount' => '49.90', 'currency' => 'EUR'];
        $payload = self::payload('invoice.paid', 'live', ['invoice' => ['code' => 'w7c2h5j9d3kx', ...$invoice, 'charges' => []]]);
        $signature = Signature::header($payload, self::LIVE_SECRET);
        $current = ['id' => 'w7c2h5j9d3kx', ...$invoice];
        $answers = [
            $current,
            $current + ['charges' => [['id' => 'k3v9x2m7q8wz', 'status' => 'paid']]],
            $current + ['charges' => [['id' => 'k3v9x2m7q8wz', 'status' => 'paid', 'accepted_at' => '2026-11-24T10:00:00.000000Z']]],
        ];
        $now = function () use (&$answers): ?array {
            return array_shift($answers);
        };
        $handler = new Handler(new FakeOrders(['w7c2h5j9d3kx' => $order]), new StatusSync, 'live', ['live' => [self::LIVE_SECRET], 'test' => []], $now);

        $missingCharge = $handler->handle($payload, $signature);
        $missingAcceptance = $handler->handle($payload, $signature);
        $this->assertSame(503, $missingCharge['status']);
        $this->assertSame(503, $missingAcceptance['status']);
        $this->assertSame('pending', $order->status);
        $this->assertSame([], $order->events);

        $this->assertSame(200, $handler->handle($payload, $signature)['status']);
        $this->assertSame('on-hold', $order->status);
        $this->assertNull($order->transactionId);
    }

    /**
     * While the invoice cannot be read, such a delivery changes nothing and is refused so VeliraPay sends it again, and the retry is handled once it can.
     */
    public function test_a_paid_delivery_that_does_not_say_how_waits_while_the_invoice_cannot_be_read(): void
    {
        $order = new FakeOrder('pending');
        $payload = self::payload('invoice.paid', 'live', ['invoice' => ['code' => 'w7c2h5j9d3kx', 'number' => 'INV-0042', 'status' => 'paid', 'amount' => '49.90', 'currency' => 'EUR', 'charges' => [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC']]]]);
        $answers = [null, ['id' => 'w7c2h5j9d3kx', 'number' => 'INV-0042', 'status' => 'paid', 'amount' => '49.90', 'currency' => 'EUR', 'charges' => [['id' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC', 'accepted_at' => null]]]];
        $now = function (string $code) use (&$answers): ?array {
            return array_shift($answers);
        };
        $handler = new Handler(new FakeOrders(['w7c2h5j9d3kx' => $order]), new StatusSync, 'live', ['live' => [self::LIVE_SECRET], 'test' => []], $now);

        $this->assertSame(503, $handler->handle($payload, Signature::header($payload, self::LIVE_SECRET))['status']);
        $this->assertSame('pending', $order->status);
        $this->assertSame([], $order->notes);

        $this->assertSame(200, $handler->handle($payload, Signature::header($payload, self::LIVE_SECRET))['status']);
        $this->assertSame('processing', $order->status);

        // With no API key to read the invoice with, it cannot be read either.
        $unasked = new FakeOrder('pending');
        $handler = new Handler(new FakeOrders(['w7c2h5j9d3kx' => $unasked]), new StatusSync, 'live', ['live' => [self::LIVE_SECRET], 'test' => []]);

        $this->assertSame(503, $handler->handle($payload, Signature::header($payload, self::LIVE_SECRET))['status']);
        $this->assertSame('pending', $unasked->status);
        $this->assertSame([], $unasked->events);
    }

    /**
     * An order since moved to another payment method is neither completed nor cancelled by news of its old invoice, which is noted on it as a replaced invoice's is.
     */
    public function test_news_of_an_invoice_whose_order_moved_to_another_payment_method_neither_completes_nor_cancels_it(): void
    {
        $order = new FakeOrder('pending');
        $order->throughGateway = false;
        $handler = new Handler(new FakeOrders(['w7c2h5j9d3kx' => $order]), new StatusSync, 'live', ['live' => [self::LIVE_SECRET], 'test' => []]);

        $void = self::payload('invoice.voided', 'live', ['invoice' => ['code' => 'w7c2h5j9d3kx', 'number' => 'INV-0042', 'status' => 'void']]);
        $this->assertSame(200, $handler->handle($void, Signature::header($void, self::LIVE_SECRET))['status']);
        $this->assertSame('pending', $order->status);

        $moved = new FakeOrder('pending');
        $moved->throughGateway = false;
        $handler = new Handler(new FakeOrders(['w7c2h5j9d3kx' => $moved]), new StatusSync, 'live', ['live' => [self::LIVE_SECRET], 'test' => []]);
        $paid = self::payload('invoice.paid', 'live', ['invoice' => ['code' => 'w7c2h5j9d3kx', 'number' => 'INV-0042', 'status' => 'paid', 'amount' => '49.90', 'currency' => 'EUR', 'charges' => [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC']]]]);

        $this->assertSame(200, $handler->handle($paid, Signature::header($paid, self::LIVE_SECRET))['status']);
        $this->assertSame('on-hold', $moved->status);
        $this->assertNull($moved->transactionId);
    }

    /**
     * A store that pasted one secret into both fields goes on working.
     */
    public function test_a_secret_saved_for_both_modes_signs_for_either(): void
    {
        $order = new FakeOrder('pending');
        $payload = self::payload('invoice.paid', 'live', ['invoice' => [
            'code' => 'w7c2h5j9d3kx', 'status' => 'paid', 'amount' => '49.90', 'currency' => 'EUR',
            'charges' => [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'accepted_at' => null]],
        ]]);
        $handler = new Handler(new FakeOrders(['w7c2h5j9d3kx' => $order]), new StatusSync, 'live', ['live' => [self::TEST_SECRET], 'test' => [self::TEST_SECRET]]);

        $this->assertSame(200, $handler->handle($payload, Signature::header($payload, self::TEST_SECRET))['status']);
        $this->assertSame('processing', $order->status);
    }

    public function test_a_test_delivery_from_the_dashboard_is_acknowledged_and_ignored(): void
    {
        $order = new FakeOrder('pending');
        $payload = '{"id":"3c9e1f7a-5b2d-4e8c-9a1f-7b3d5e9c1a2f","event":"charge.paid","test":true,"mode":"live","created_at":"2026-09-24T09:00:00.000000Z","data":{"charge":{"code":"testab12cd34","status":"paid","invoice":{"code":"w7c2h5j9d3kx"}}}}';

        $response = $this->handler($order)->handle($payload, Signature::header($payload, self::LIVE_SECRET));

        $this->assertSame(200, $response['status']);
        $this->assertSame('Test delivery received.', $response['body']);
        $this->assertSame('pending', $order->status);
        $this->assertSame([], $order->notes);
        $this->assertSame([], $order->events);
    }

    public function test_the_verification_challenge_is_answered_with_the_challenge(): void
    {
        $order = new FakeOrder('pending');
        $payload = '{"id":"0199f0c2-2b7a-7c0e-9d3a-5e8f1a2b3c4d","event":"webhook.verification","mode":"test","created_at":"2026-10-19T22:00:00.000000Z","data":{"challenge":"c4Lr9xT2mQ7vZ1"}}';

        $response = $this->handler($order)->handle($payload, Signature::header($payload, self::TEST_SECRET));

        $this->assertSame(['status' => 200, 'body' => 'c4Lr9xT2mQ7vZ1'], $response);
        $this->assertSame([], $order->notes);
    }

    public function test_an_unsigned_verification_challenge_is_refused(): void
    {
        $payload = '{"id":"0199f0c2-2b7a-7c0e-9d3a-5e8f1a2b3c4d","event":"webhook.verification","mode":"live","data":{"challenge":"c4Lr9xT2mQ7vZ1"}}';

        $response = $this->handler(new FakeOrder('pending'))->handle($payload, Signature::header($payload, 'whsec_someone_else'));

        $this->assertSame(400, $response['status']);
        $this->assertStringNotContainsString('c4Lr9xT2mQ7vZ1', $response['body']);
    }

    public function test_a_delivery_of_the_other_mode_is_acknowledged_and_ignored(): void
    {
        $order = new FakeOrder('pending');
        $payload = self::payload('invoice.paid', 'test', ['invoice' => ['code' => 'w7c2h5j9d3kx', 'status' => 'paid']]);

        $response = $this->handler($order)->handle($payload, Signature::header($payload, self::TEST_SECRET));

        $this->assertSame(200, $response['status']);
        $this->assertSame('Ignored: the gateway is in live mode.', $response['body']);
        $this->assertSame('pending', $order->status);
        $this->assertSame([], $order->events);
    }

    public function test_a_repeated_event_is_applied_once(): void
    {
        $order = new FakeOrder('pending');
        $payload = self::payload('charge.expired', 'live', ['charge' => ['code' => 'k3v9x2m7q8wz', 'status' => 'expired', 'invoice' => ['code' => 'w7c2h5j9d3kx']]]);
        $handler = $this->handler($order);

        $first = $handler->handle($payload, Signature::header($payload, self::LIVE_SECRET));
        $second = $handler->handle($payload, Signature::header($payload, self::LIVE_SECRET));

        $this->assertSame(200, $first['status']);
        $this->assertSame(200, $second['status']);
        $this->assertSame('Already handled.', $second['body']);
        $this->assertCount(1, $order->notes);
        $this->assertSame(['9b1f7a3e-2c4d-4e8f-a6b0-1d2c3e4f5a6b'], $order->events);
    }

    public function test_an_unknown_invoice_is_acknowledged_and_ignored(): void
    {
        $payload = self::payload('invoice.paid', 'live', ['invoice' => ['code' => 'unknown00000', 'status' => 'paid']]);
        $order = new FakeOrder('pending');

        $response = $this->handler($order)->handle($payload, Signature::header($payload, self::LIVE_SECRET));

        $this->assertSame(200, $response['status']);
        $this->assertSame('Ignored: no order in this store uses invoice unknown00000.', $response['body']);
        $this->assertSame('pending', $order->status());
        $this->assertSame([], $order->notes);
    }

    public function test_a_replaced_invoice_paid_after_all_holds_its_order_instead_of_completing_it(): void
    {
        $order = new FakeOrder('pending');
        $payload = self::payload('invoice.paid', 'live', ['invoice' => [
            'code' => 'old000000000',
            'number' => 'INV-0041',
            'status' => 'paid',
            'amount' => '49.90',
            'currency' => 'EUR',
            'charges' => [['code' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'BTC']],
        ]]);

        $response = $this->handler($order, superseded: ['old000000000' => $order])->handle($payload, Signature::header($payload, self::LIVE_SECRET));

        $this->assertSame(200, $response['status']);
        $this->assertSame('Handled invoice.paid for invoice old000000000, which the order has replaced.', $response['body']);
        $this->assertSame('on-hold', $order->status);
        $this->assertNull($order->transactionId);
        $this->assertSame(['VeliraPay invoice INV-0041, which this order used before it was replaced, was paid (charge z8x6c4v2b0nm, 49.90 EUR). The order was not marked paid: check the payment against the order, and void its current invoice once it is settled.'], $order->notes);
        $this->assertSame(['9b1f7a3e-2c4d-4e8f-a6b0-1d2c3e4f5a6b'], $order->events);
    }

    public function test_a_replaced_invoice_paid_after_the_order_was_paid_says_the_customer_paid_twice(): void
    {
        $order = new FakeOrder('processing');
        $payload = self::payload('invoice.paid', 'live', ['invoice' => ['code' => 'old000000000', 'number' => 'INV-0041', 'status' => 'paid', 'amount' => '49.90', 'currency' => 'EUR', 'charges' => [['code' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'BTC']]]]);

        $this->handler($order, superseded: ['old000000000' => $order])->handle($payload, Signature::header($payload, self::LIVE_SECRET));

        $this->assertSame('processing', $order->status);
        $this->assertCount(1, $order->notes);
        $this->assertStringContainsString('the customer has paid twice', $order->notes[0]);
    }

    /**
     * An order opened again after its invoice was paid has that invoice replaced, and its delivery can still be on its way.
     */
    public function test_a_replaced_invoice_that_already_paid_its_order_changes_nothing_when_its_delivery_comes_late(): void
    {
        $payload = self::payload('invoice.paid', 'live', ['invoice' => ['code' => 'old000000000', 'number' => 'INV-0041', 'status' => 'paid', 'amount' => '49.90', 'currency' => 'EUR', 'charges' => [['code' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'BTC']]]]);

        foreach (['pending', 'processing'] as $status) {
            $order = new FakeOrder($status);
            $order->events = ['paid:z8x6c4v2b0nm'];

            $this->handler($order, superseded: ['old000000000' => $order])->handle($payload, Signature::header($payload, self::LIVE_SECRET));

            $this->assertSame($status, $order->status);
            $this->assertSame([], $order->notes);
        }
    }

    public function test_a_refund_of_a_replaced_invoices_charge_is_noted_once_on_its_order(): void
    {
        $order = new FakeOrder('pending');
        $charge = ['code' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'BTC', 'refunded_amount' => '0.002500000000000000', 'invoice' => ['code' => 'old000000000', 'number' => 'INV-0041']];
        $payload = self::payload('charge.refunded', 'live', ['charge' => $charge]);

        foreach (range(1, 2) as $delivery) {
            $this->handler($order, superseded: ['old000000000' => $order])->handle($payload, Signature::header($payload, self::LIVE_SECRET));
        }

        $this->assertSame('pending', $order->status);
        $this->assertSame(['A refund was recorded on charge z8x6c4v2b0nm: 0.0025 BTC refunded in total.'], $order->notes);
    }

    public function test_a_late_payment_on_a_replaced_invoice_is_noted_on_its_order(): void
    {
        $order = new FakeOrder('pending');
        $payload = self::payload('charge.late_payment', 'live', [
            'charge' => ['code' => 'k3v9x2m7q8wz', 'status' => 'canceled', 'asset' => 'BTC', 'asset_amount' => '0.002500000000000000', 'invoice' => ['code' => 'old000000000', 'number' => 'INV-0041']],
            'transaction' => ['amount' => '0.002500000000000000'],
        ]);

        $this->handler($order, superseded: ['old000000000' => $order])->handle($payload, Signature::header($payload, self::LIVE_SECRET));

        $this->assertSame('pending', $order->status);
        $this->assertSame(['A payment of 0.0025 BTC reached charge k3v9x2m7q8wz of VeliraPay invoice INV-0041, which this order used before it was replaced. Check it in the VeliraPay dashboard.'], $order->notes);
    }

    public function test_the_void_of_a_replaced_invoice_leaves_its_order_alone(): void
    {
        $order = new FakeOrder('pending');
        $payload = self::payload('invoice.voided', 'live', ['invoice' => ['code' => 'old000000000', 'number' => 'INV-0041', 'status' => 'void']]);

        $response = $this->handler($order, superseded: ['old000000000' => $order])->handle($payload, Signature::header($payload, self::LIVE_SECRET));

        $this->assertSame(200, $response['status']);
        $this->assertSame('pending', $order->status);
        $this->assertSame([], $order->notes);
    }

    public function test_a_charge_without_an_invoice_is_acknowledged_and_ignored(): void
    {
        $payload = self::payload('charge.paid', 'live', ['charge' => ['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'invoice' => null]]);

        $response = $this->handler(new FakeOrder('pending'))->handle($payload, Signature::header($payload, self::LIVE_SECRET));

        $this->assertSame(200, $response['status']);
        $this->assertSame('Ignored: the delivery is not about an invoice.', $response['body']);
    }

    public function test_a_deliverys_fields_are_sanitized_before_they_reach_the_order(): void
    {
        $order = new FakeOrder('pending');
        $payload = json_encode([
            'id' => '5f0c6f5e-8d1b-4a53-9a57-3c2b1d0e9f87',
            'event_id' => "<b>9b1f7a3e</b>\n",
            'event' => 'invoice.paid',
            'mode' => 'live',
            'data' => ['invoice' => [
                'code' => 'w7c2h5j9d3kx',
                'number' => '<img src=x onerror=alert(1)>INV-0042',
                'status' => 'paid',
                'amount' => '49.90',
                'currency' => 'EUR',
                'charges' => [['code' => 'z8x6c4v2b0nm', 'status' => 'paid', 'accepted_at' => null]],
            ]],
        ], JSON_THROW_ON_ERROR);

        $response = $this->handler($order)->handle($payload, Signature::header($payload, self::LIVE_SECRET));

        $this->assertSame(200, $response['status']);
        $this->assertSame('processing', $order->status);
        $this->assertSame(['VeliraPay invoice INV-0042 paid (charge z8x6c4v2b0nm).'], $order->notes);
        $this->assertSame(['paid:z8x6c4v2b0nm', '9b1f7a3e'], $order->events);
    }

    public function test_a_signed_payload_that_is_not_a_delivery_is_refused(): void
    {
        $payload = '["invoice.paid"]';

        $response = $this->handler(new FakeOrder('pending'))->handle($payload, Signature::header($payload, self::LIVE_SECRET));

        $this->assertSame(400, $response['status']);
    }

    /**
     * Create a handler for a live-mode gateway holding one order, paid with invoice w7c2h5j9d3kx.
     *
     * @param  array<string, FakeOrder>  $superseded  Orders keyed by the code of an invoice they replaced.
     */
    private function handler(FakeOrder $order, array $superseded = []): Handler
    {
        return new Handler(new FakeOrders(['w7c2h5j9d3kx' => $order], $superseded), new StatusSync, 'live', ['live' => [self::LIVE_SECRET], 'test' => [self::TEST_SECRET]]);
    }

    /**
     * Build a delivery's JSON.
     *
     * @param  array<string, mixed>  $data
     */
    private static function payload(string $event, string $mode, array $data): string
    {
        return json_encode([
            'id' => '5f0c6f5e-8d1b-4a53-9a57-3c2b1d0e9f87',
            'event_id' => '9b1f7a3e-2c4d-4e8f-a6b0-1d2c3e4f5a6b',
            'event' => $event,
            'mode' => $mode,
            'created_at' => '2026-10-13T10:05:42.000000Z',
            'data' => $data,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public function test_a_failed_refund_note_keeps_the_delivery_retryable(): void
    {
        $order = new class(1042) extends \WC_Order
        {
            public bool $fail = true;

            public int $savedNotes = 0;

            /** @param array<string, mixed> $meta_data */
            public function add_order_note(mixed $note, mixed $is_customer_note = 0, mixed $added_by_user = false, mixed $meta_data = []): int
            {
                return $this->fail ? 0 : ++$this->savedNotes;
            }
        };
        $wrapped = new WooCommerceOrder($order);
        $handler = new Handler(new FakeOrders(['w7c2h5j9d3kx' => $wrapped]), new StatusSync, 'live', ['live' => [self::LIVE_SECRET], 'test' => []]);
        $payload = self::payload('charge.refunded', 'live', ['charge' => [
            'code' => 'z8x6c4v2b0nm', 'asset' => 'BTC', 'refunded_amount' => '0.001', 'invoice' => ['code' => 'w7c2h5j9d3kx'],
        ]]);
        $signature = Signature::header($payload, self::LIVE_SECRET);

        $this->assertSame(503, $handler->handle($payload, $signature)['status']);
        $this->assertSame([], $wrapped->handledEvents());
        $order->fail = false;
        $this->assertSame(200, $handler->handle($payload, $signature)['status']);
        $this->assertSame('Already handled.', $handler->handle($payload, $signature)['body']);
        $this->assertSame(1, $order->savedNotes);
    }

    public function test_a_failed_order_write_keeps_the_delivery_retryable(): void
    {
        $order = new class(1042) extends \WC_Order
        {
            public bool $fail = true;

            public function payment_complete(mixed $transactionId = ''): bool
            {
                return ! $this->fail && parent::payment_complete($transactionId);
            }
        };
        $order->update_meta_data(WooCommerceOrder::INVOICE_CODE_META, 'w7c2h5j9d3kx');
        $wrapped = new WooCommerceOrder($order);
        $handler = new Handler(new FakeOrders(['w7c2h5j9d3kx' => $wrapped]), new StatusSync, 'live', ['live' => [self::LIVE_SECRET], 'test' => []]);
        $payload = self::payload('invoice.paid', 'live', ['invoice' => [
            'code' => 'w7c2h5j9d3kx', 'number' => 'INV-0042', 'status' => 'paid', 'amount' => '49.90', 'currency' => 'EUR',
            'charges' => [['code' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC', 'accepted_at' => null]],
        ]]);
        $signature = Signature::header($payload, self::LIVE_SECRET);

        $this->assertSame(503, $handler->handle($payload, $signature)['status']);
        $this->assertSame([], $wrapped->handledEvents());
        $order->fail = false;
        $this->assertSame(200, $handler->handle($payload, $signature)['status']);
        $this->assertTrue($wrapped->isPaid());
    }
}
