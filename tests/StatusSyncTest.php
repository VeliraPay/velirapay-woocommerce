<?php

declare(strict_types=1);

namespace VeliraPay\WooCommerce\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VeliraPay\WooCommerce\Orders\StatusSync;
use VeliraPay\WooCommerce\Tests\Support\FakeOrder;

final class StatusSyncTest extends TestCase
{
    public function test_a_paid_invoice_completes_payment_with_the_paying_charge(): void
    {
        $order = new FakeOrder('pending');

        (new StatusSync)->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [
            ['code' => 'm2q7w4e9r1ty', 'status' => 'expired', 'asset' => 'ETH'],
            ['code' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC'],
        ])]);

        $this->assertSame('processing', $order->status);
        $this->assertSame('z8x6c4v2b0nm', $order->transactionId);
        $this->assertSame(['VeliraPay invoice INV-0042 paid (charge z8x6c4v2b0nm).'], $order->notes);
    }

    public function test_a_paid_invoice_is_not_applied_twice(): void
    {
        $order = new FakeOrder('completed');

        (new StatusSync)->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid')]);

        $this->assertSame('completed', $order->status);
        $this->assertNull($order->transactionId);
        $this->assertSame([], $order->notes);
    }

    public function test_a_paid_invoice_for_less_than_the_order_now_comes_to_holds_it(): void
    {
        $order = new FakeOrder('pending', total: '64.90');

        (new StatusSync)->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [
            ['code' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC'],
        ])]);

        $this->assertSame('on-hold', $order->status);
        $this->assertNull($order->transactionId);
        $this->assertSame(['VeliraPay invoice INV-0042 was paid (charge z8x6c4v2b0nm), but it was for 49.90 EUR and the order now comes to 64.90 EUR, so it was not marked paid. Check the payment before fulfilling the order.'], $order->notes);
    }

    public function test_a_paid_invoice_in_another_currency_holds_the_order(): void
    {
        $order = new FakeOrder('pending', currency: 'USD');

        (new StatusSync)->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid')]);

        $this->assertSame('on-hold', $order->status);
        $this->assertNull($order->transactionId);
    }

    public function test_a_one_cent_difference_holds_a_large_order_and_the_note_shows_both_exact_totals(): void
    {
        $order = new FakeOrder('pending', total: '1234567890123456.01');
        $invoice = [...self::invoice('paid'), 'amount' => '1234567890123456.00'];

        (new StatusSync)->applyInvoice($order, $invoice);

        $this->assertSame('on-hold', $order->status);
        $this->assertNull($order->transactionId);
        $this->assertStringContainsString('1234567890123456.00 EUR and the order now comes to 1234567890123456.01 EUR', $order->notes[0]);
    }

    public function test_a_paid_invoice_matches_a_total_however_it_is_written(): void
    {
        $order = new FakeOrder('pending', total: '49.9');

        (new StatusSync)->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid')]);

        $this->assertSame('processing', $order->status);
    }

    public function test_polling_a_paid_invoice_that_no_longer_covers_the_order_notes_it_once(): void
    {
        $order = new FakeOrder('pending', total: '64.90');
        $invoice = self::invoice('paid', [['id' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC']]);

        (new StatusSync)->applyInvoice($order, $invoice);
        (new StatusSync)->applyInvoice($order, $invoice);

        $this->assertSame('on-hold', $order->status);
        $this->assertNull($order->transactionId);
        $this->assertCount(1, $order->notes);
    }

    public function test_polling_a_paid_invoice_that_no_longer_covers_an_order_already_on_hold_still_notes_it(): void
    {
        $order = new FakeOrder('on-hold', total: '64.90');

        (new StatusSync)->applyInvoice($order, self::invoice('paid', [['id' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC']]));

        $this->assertSame('on-hold', $order->status);
        $this->assertCount(1, $order->notes);
        $this->assertStringContainsString('so it was not marked paid', $order->notes[0]);
    }

    public function test_a_mismatch_noted_by_the_webhook_is_not_noted_again_by_polling(): void
    {
        $order = new FakeOrder('pending', total: '64.90');

        (new StatusSync)->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid')]);
        (new StatusSync)->applyInvoice($order, ['id' => 'w7c2h5j9d3kx', ...self::invoice('paid')]);

        $this->assertCount(1, $order->notes);
    }

    public function test_a_voided_invoice_cancels_the_order(): void
    {
        $order = new FakeOrder('pending');

        (new StatusSync)->applyEvent($order, 'invoice.voided', ['invoice' => self::invoice('void')]);

        $this->assertSame('cancelled', $order->status);
        $this->assertSame(['The VeliraPay invoice was voided and can no longer be paid.'], $order->notes);
    }

    public function test_a_voided_invoice_leaves_a_paid_or_cancelled_order_alone(): void
    {
        $paid = new FakeOrder('processing');
        $cancelled = new FakeOrder('cancelled');

        (new StatusSync)->applyEvent($paid, 'invoice.voided', ['invoice' => self::invoice('void')]);
        (new StatusSync)->applyEvent($cancelled, 'invoice.voided', ['invoice' => self::invoice('void')]);

        $this->assertSame('processing', $paid->status);
        $this->assertSame('cancelled', $cancelled->status);
        $this->assertCount(1, $paid->notes);
        $this->assertCount(1, $cancelled->notes);
    }

    public function test_a_detected_payment_puts_the_order_on_hold(): void
    {
        $order = new FakeOrder('pending');

        (new StatusSync)->applyEvent($order, 'charge.payment_detected', [
            'charge' => self::charge('pending'),
            'transaction' => ['txid' => 'abc', 'amount' => '0.002500000000000000', 'confirmations' => 0],
        ]);

        $this->assertSame('on-hold', $order->status);
        $this->assertSame(['Payment of 0.0025 BTC seen on chain, waiting for confirmations (charge k3v9x2m7q8wz).'], $order->notes);
    }

    public function test_notes_name_a_token_by_its_ticker_and_network_and_keep_a_coin_they_do_not_know_by_its_code(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'charge.created', ['charge' => self::charge('pending', ['asset' => 'USDT_TRON', 'asset_amount' => '52.400000'])]);
        $sync->applyEvent($order, 'charge.created', ['charge' => self::charge('pending', ['asset' => 'ETH_BASE', 'asset_amount' => '0.0151'])]);
        $sync->applyEvent($order, 'charge.created', ['charge' => self::charge('pending', ['asset' => 'USDC_SOLANA', 'asset_amount' => '25.000000'])]);
        $sync->applyEvent($order, 'charge.created', ['charge' => self::charge('pending', ['asset' => 'NEWCOIN', 'asset_amount' => '3'])]);

        $this->assertSame([
            'The customer chose USDT (Tron) on VeliraPay: 52.4 USDT (Tron) due at the locked rate (charge k3v9x2m7q8wz).',
            'The customer chose ETH (Base) on VeliraPay: 0.0151 ETH (Base) due at the locked rate (charge k3v9x2m7q8wz).',
            'The customer chose USDC (Solana) on VeliraPay: 25 USDC (Solana) due at the locked rate (charge k3v9x2m7q8wz).',
            'The customer chose NEWCOIN on VeliraPay: 3 NEWCOIN due at the locked rate (charge k3v9x2m7q8wz).',
        ], $order->notes);
    }

    public function test_a_detected_payment_only_adds_a_note_once_on_hold_or_paid(): void
    {
        $held = new FakeOrder('on-hold');
        $paid = new FakeOrder('processing');

        (new StatusSync)->applyEvent($held, 'charge.payment_detected', ['charge' => self::charge('pending')]);
        (new StatusSync)->applyEvent($paid, 'charge.payment_detected', ['charge' => self::charge('pending')]);

        $this->assertSame('on-hold', $held->status);
        $this->assertSame('processing', $paid->status);
        $this->assertCount(1, $held->notes);
        $this->assertCount(1, $paid->notes);
    }

    /**
     * The events of a charge closing unpaid.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function closedCharges(): iterable
    {
        yield 'expired' => ['charge.expired', 'expired'];
        yield 'canceled' => ['charge.canceled', 'canceled'];
    }

    #[DataProvider('closedCharges')]
    public function test_an_order_held_for_a_payment_that_never_confirmed_waits_for_payment_again(string $event, string $status): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'charge.payment_detected', ['charge' => self::charge('pending', ['transactions' => [self::transfer('t1', false)]]), 'transaction' => self::transfer('t1', false)]);
        // VeliraPay forgets a transfer the chain no longer knows, then closes the charge with nothing paid to it.
        $sync->applyEvent($order, $event, ['charge' => self::charge($status, ['transactions' => []])]);

        $this->assertSame('pending', $order->status);
        $this->assertSame('The payment seen on chain for charge k3v9x2m7q8wz never confirmed, and the charge has closed, so the order is waiting for payment again: the customer can pay on the invoice page.', $order->notes[1]);
    }

    #[DataProvider('closedCharges')]
    public function test_a_delayed_detection_cannot_hold_an_order_after_the_charge_closed_empty(string $event, string $status): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;
        $detected = ['charge' => self::charge('pending', ['transactions' => [self::transfer('t1', false)]]), 'transaction' => self::transfer('t1', false)];

        $sync->applyEvent($order, $event, ['charge' => self::charge($status, ['transactions' => []])]);
        $sync->applyEvent($order, 'charge.payment_detected', $detected);
        $sync->applyInvoice($order, self::invoice('open', [['id' => 'k3v9x2m7q8wz', 'status' => $status, 'asset' => 'BTC']]));

        $this->assertSame('pending', $order->status);
        $this->assertCount(1, $order->notes);

        $detected['charge']['code'] = 'z8x6c4v2b0nm';
        $sync->applyEvent($order, 'charge.payment_detected', $detected);
        $this->assertSame('on-hold', $order->status);
    }

    public function test_a_charge_that_closed_with_a_late_payment_leaves_its_order_on_hold(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'charge.payment_detected', ['charge' => self::charge('pending', ['transactions' => [self::transfer('t1', false)]]), 'transaction' => self::transfer('t1', false)]);
        $sync->applyEvent($order, 'charge.expired', ['charge' => self::charge('expired', ['transactions' => [self::transfer('t1', false)]])]);

        $this->assertSame('on-hold', $order->status);
    }

    public function test_an_order_also_held_for_another_reason_stays_on_hold_when_the_detected_payment_never_confirms(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'charge.payment_detected', ['charge' => self::charge('pending', ['transactions' => [self::transfer('t1', false)]]), 'transaction' => self::transfer('t1', false)]);
        $sync->applySupersededEvent($order, 'invoice.paid', ['invoice' => ['code' => 'old000000000', 'number' => 'INV-0041', 'status' => 'paid', 'amount' => '49.90', 'currency' => 'EUR', 'charges' => [['code' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'BTC']]]]);
        $sync->applyEvent($order, 'charge.expired', ['charge' => self::charge('expired', ['transactions' => []])]);

        $this->assertSame('on-hold', $order->status);
    }

    public function test_a_detected_payment_on_an_order_already_on_hold_is_not_what_holds_it(): void
    {
        $order = new FakeOrder('on-hold');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'charge.payment_detected', ['charge' => self::charge('pending', ['transactions' => [self::transfer('t1', false)]]), 'transaction' => self::transfer('t1', false)]);
        $sync->applyEvent($order, 'charge.expired', ['charge' => self::charge('expired', ['transactions' => []])]);

        $this->assertSame('on-hold', $order->status);
    }

    public function test_an_underpaid_charge_puts_the_order_on_hold_with_what_was_received(): void
    {
        $order = new FakeOrder('pending');

        (new StatusSync)->applyEvent($order, 'charge.underpaid', ['charge' => self::charge('underpaid', ['received_amount' => '0.002000000000000000'])]);

        $this->assertSame('on-hold', $order->status);
        $this->assertSame(['Underpaid: 0.002 of 0.0025 BTC received (charge k3v9x2m7q8wz). The customer can send the rest while the rate is locked. If you accept a short or late payment in the VeliraPay dashboard, this order stays on hold for you to fulfil or cancel.'], $order->notes);
    }

    /**
     * Charges a late payment can reach without being counted.
     *
     * @return iterable<string, array{string}>
     */
    public static function closedOrShortCharges(): iterable
    {
        yield 'expired' => ['expired'];
        yield 'canceled' => ['canceled'];
        yield 'underpaid' => ['underpaid'];
    }

    #[DataProvider('closedOrShortCharges')]
    public function test_a_late_payment_puts_an_order_waiting_for_payment_on_hold(string $chargeStatus): void
    {
        foreach (['pending', 'failed', 'on-hold'] as $status) {
            $order = new FakeOrder($status);

            (new StatusSync)->applyEvent($order, 'charge.late_payment', ['charge' => self::charge($chargeStatus), 'transaction' => ['amount' => '0.001000000000000000']]);

            $this->assertSame('on-hold', $order->status, "A {$status} order");
            $this->assertSame(['A late payment of 0.001 BTC arrived on charge k3v9x2m7q8wz. It has to be accepted in the VeliraPay dashboard, whether you keep it or refund it from your wallet. Accepting it does not mark this order paid: move the order to Processing to fulfil it, or cancel it once the payment is refunded.'], $order->notes, "A {$status} order");
        }
    }

    public function test_a_late_payment_only_adds_a_note_to_a_cancelled_order_saying_accepting_it_brings_the_order_back(): void
    {
        $order = new FakeOrder('cancelled');
        $paid = new FakeOrder('cancelled');
        $paid->hasPaymentDate = true;

        (new StatusSync)->applyEvent($order, 'charge.late_payment', ['charge' => self::charge('expired'), 'transaction' => ['amount' => '0.001000000000000000']]);
        (new StatusSync)->applyEvent($paid, 'charge.late_payment', ['charge' => self::charge('expired'), 'transaction' => ['amount' => '0.001000000000000000']]);

        $this->assertSame('cancelled', $order->status);
        $this->assertSame(['A late payment of 0.001 BTC arrived on charge k3v9x2m7q8wz. It has to be accepted in the VeliraPay dashboard, whether you keep it or refund it from your wallet, and accepting it brings this cancelled order back on hold, where WooCommerce takes its stock again: move it to Processing to fulfil it, or cancel it again once the payment is refunded.'], $order->notes);
        $this->assertSame('cancelled', $paid->status);
        $this->assertStringContainsString('Accepting it does not mark this order paid', $paid->notes[0]);
    }

    public function test_a_late_payment_in_the_coin_a_charge_was_quoted_again_in_says_so_and_holds_the_order_until_accepting_it_pays_the_invoice(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'charge.created', ['charge' => self::charge('pending', ['asset' => 'TRX', 'asset_amount' => '166.333334000000000000'])]);
        $sync->applyEvent($order, 'charge.expired', ['charge' => self::charge('expired', ['asset' => 'TRX', 'asset_amount' => '166.333334000000000000', 'transactions' => []])]);
        // The customer sent USDT on Tron to the address, which TRX shares, so VeliraPay quoted the closed charge again in it.
        $sync->applyEvent($order, 'charge.late_payment', ['charge' => self::switchedCharge('expired'), 'transaction' => ['txid' => 'u1', 'amount' => '60.520000000000000000', 'confirmations' => 19]]);

        $this->assertSame('on-hold', $order->status);
        $this->assertSame('The customer sent USDT (Tron) instead of TRX, so VeliraPay quoted charge k3v9x2m7q8wz again in USDT (Tron): 60.52 USDT (Tron) due instead of 166.333334 TRX. A late payment of 60.52 USDT (Tron) arrived on charge k3v9x2m7q8wz. It has to be accepted in the VeliraPay dashboard, whether you keep it or refund it from your wallet. Accepting it does not mark this order paid: move the order to Processing to fulfil it, or cancel it once the payment is refunded.', $order->notes[2]);

        $sync->applyEvent($order, 'charge.paid', ['charge' => self::switchedCharge('paid', ['received_amount' => '60.520000000000000000'])]);
        $sync->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'USDT_TRON']])]);

        $this->assertSame('on-hold', $order->status);
        $this->assertNull($order->transactionId);
        $this->assertSame([
            'Charge k3v9x2m7q8wz was paid: 60.52 USDT (Tron) received.',
            'VeliraPay invoice INV-0042 was paid by accepting the late payment on charge k3v9x2m7q8wz, so this order was not marked paid. Move it to Processing to fulfil it, or cancel it once the payment is refunded.',
        ], array_slice($order->notes, 3));
    }

    public function test_a_late_payment_in_the_coin_a_charge_was_quoted_again_in_says_so_on_a_cancelled_order_before_what_accepting_it_does(): void
    {
        $order = new FakeOrder('cancelled');

        (new StatusSync)->applyEvent($order, 'charge.late_payment', ['charge' => self::switchedCharge('canceled'), 'transaction' => ['txid' => 'u1', 'amount' => '60.520000000000000000', 'confirmations' => 19]]);

        $this->assertSame('cancelled', $order->status);
        $this->assertSame(['The customer sent USDT (Tron) instead of TRX, so VeliraPay quoted charge k3v9x2m7q8wz again in USDT (Tron): 60.52 USDT (Tron) due instead of 166.333334 TRX. A late payment of 60.52 USDT (Tron) arrived on charge k3v9x2m7q8wz. It has to be accepted in the VeliraPay dashboard, whether you keep it or refund it from your wallet, and accepting it brings this cancelled order back on hold, where WooCommerce takes its stock again: move it to Processing to fulfil it, or cancel it again once the payment is refunded.'], $order->notes);
    }

    public function test_an_underpaid_charge_only_adds_a_note_to_a_cancelled_order_saying_what_paying_or_accepting_it_does(): void
    {
        $order = new FakeOrder('cancelled');

        (new StatusSync)->applyEvent($order, 'charge.underpaid', ['charge' => self::charge('underpaid', ['received_amount' => '0.002000000000000000'])]);

        $this->assertSame('cancelled', $order->status);
        $this->assertSame(['Underpaid: 0.002 of 0.0025 BTC received (charge k3v9x2m7q8wz). A top-up in time completes this cancelled order. Accepting a short or late payment in the VeliraPay dashboard, as required before a refund, brings it back on hold. Either way WooCommerce takes its stock again.'], $order->notes);
    }

    public function test_an_invoice_paid_by_accepting_a_late_payment_holds_the_order_instead_of_completing_it(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'charge.late_payment', ['charge' => self::charge('expired'), 'transaction' => ['amount' => '0.002500000000000000']]);
        $sync->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC']])]);
        $sync->applyInvoice($order, self::invoice('paid', [['id' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC']]));

        $this->assertSame('on-hold', $order->status);
        $this->assertNull($order->transactionId);
        $this->assertCount(2, $order->notes);
        $this->assertSame('VeliraPay invoice INV-0042 was paid by accepting the late payment on charge k3v9x2m7q8wz, so this order was not marked paid. Move it to Processing to fulfil it, or cancel it once the payment is refunded.', $order->notes[1]);
    }

    /**
     * The invoice says how its charge became paid, so the order is held even when no webhook about the short or late payment ever reached the store.
     */
    public function test_an_invoice_that_says_its_charge_was_accepted_holds_the_order_whatever_arrived_before(): void
    {
        $accepted = [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC', 'paid_at' => '2026-11-24T10:00:00.000000Z', 'accepted_at' => '2026-11-24T10:00:00.000000Z']];

        $byWebhook = new FakeOrder('pending');
        (new StatusSync)->applyEvent($byWebhook, 'invoice.paid', ['invoice' => self::invoice('paid', $accepted)]);

        $this->assertSame('on-hold', $byWebhook->status);
        $this->assertNull($byWebhook->transactionId);
        $this->assertSame(['VeliraPay invoice INV-0042 was paid by accepting a short or late payment on charge k3v9x2m7q8wz in the VeliraPay dashboard, so this order was not marked paid. Move it to Processing to fulfil it, or cancel it once the payment is refunded.'], $byWebhook->notes);

        $byPolling = new FakeOrder('pending');
        (new StatusSync)->applyInvoice($byPolling, self::invoice('paid', [['id' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC', 'accepted_at' => '2026-11-24T10:00:00.000000Z']]));

        $this->assertSame('on-hold', $byPolling->status);
        $this->assertNull($byPolling->transactionId);
    }

    /**
     * What the invoice says outweighs the guess made from earlier webhooks: a short payment topped up without the store seeing the top-up is a paid order.
     */
    public function test_an_invoice_that_says_the_payment_covered_its_charge_completes_the_order_despite_an_earlier_short_payment(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'charge.underpaid', ['charge' => self::charge('underpaid', ['received_amount' => '0.002000000000000000', 'transactions' => [self::transfer('t1', true)]])]);
        $sync->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC', 'accepted_at' => null]])]);

        $this->assertSame('processing', $order->status);
        $this->assertSame('k3v9x2m7q8wz', $order->transactionId);
    }

    /**
     * A void can be delivered after the payment that was accepted on its invoice, and must not cancel the order held for the merchant.
     */
    public function test_a_void_delivered_after_an_accepted_payment_leaves_the_order_on_hold(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC', 'accepted_at' => '2026-11-24T10:00:00.000000Z']])]);
        $sync->applyEvent($order, 'invoice.voided', ['invoice' => self::invoice('void', [['code' => 'k3v9x2m7q8wz', 'status' => 'expired', 'asset' => 'BTC', 'accepted_at' => null]])]);

        $this->assertSame('on-hold', $order->status);
        $this->assertCount(1, $order->notes);
    }

    /**
     * An order whose total changed is held when its invoice is paid, and a void delivered after that must not cancel it either.
     */
    public function test_a_void_delivered_after_a_payment_for_another_total_leaves_the_order_on_hold(): void
    {
        $order = new FakeOrder('pending', total: '59.90');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC', 'accepted_at' => null]])]);
        $this->assertSame('on-hold', $order->status);

        $sync->applyEvent($order, 'invoice.voided', ['invoice' => self::invoice('void', [['code' => 'k3v9x2m7q8wz', 'status' => 'expired', 'asset' => 'BTC', 'accepted_at' => null]])]);

        $this->assertSame('on-hold', $order->status);
        $this->assertCount(1, $order->notes);
    }

    public function test_an_invoice_paid_after_a_short_payment_with_no_top_up_holds_the_order(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'charge.payment_detected', ['charge' => self::charge('pending', ['transactions' => [self::transfer('t1', false)]]), 'transaction' => self::transfer('t1', false)]);
        $sync->applyEvent($order, 'charge.underpaid', ['charge' => self::charge('underpaid', ['received_amount' => '0.002000000000000000', 'transactions' => [self::transfer('t1', true)]])]);
        $sync->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC']])]);

        $this->assertSame('on-hold', $order->status);
        $this->assertNull($order->transactionId);
        $this->assertStringContainsString('the short payment was most likely accepted and this order was not marked paid', $order->notes[2]);
    }

    public function test_a_short_payment_topped_up_in_time_completes_the_order(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'charge.payment_detected', ['charge' => self::charge('pending', ['transactions' => [self::transfer('t1', false)]]), 'transaction' => self::transfer('t1', false)]);
        $sync->applyEvent($order, 'charge.underpaid', ['charge' => self::charge('underpaid', ['transactions' => [self::transfer('t1', true)]])]);
        $sync->applyEvent($order, 'charge.payment_detected', ['charge' => self::charge('underpaid', ['transactions' => [self::transfer('t1', true), self::transfer('t2', false)]]), 'transaction' => self::transfer('t2', false)]);
        $sync->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC']])]);

        $this->assertSame('processing', $order->status);
        $this->assertSame('k3v9x2m7q8wz', $order->transactionId);
    }

    public function test_a_top_up_reported_after_the_invoice_was_paid_completes_the_order_at_the_next_poll(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'charge.payment_detected', ['charge' => self::charge('pending', ['transactions' => [self::transfer('t1', false)]]), 'transaction' => self::transfer('t1', false)]);
        $sync->applyEvent($order, 'charge.underpaid', ['charge' => self::charge('underpaid', ['transactions' => [self::transfer('t1', true)]])]);
        // On Tron a transfer is credited as it is detected, so the top-up's detection can be delivered after the invoice is paid.
        $sync->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC']])]);

        $this->assertSame('on-hold', $order->status);

        $sync->applyEvent($order, 'charge.payment_detected', ['charge' => self::charge('underpaid', ['transactions' => [self::transfer('t1', true), self::transfer('t2', false)]]), 'transaction' => self::transfer('t2', false)]);
        $sync->applyInvoice($order, self::invoice('paid', [['id' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC']]));

        $this->assertSame('processing', $order->status);
        $this->assertSame('k3v9x2m7q8wz', $order->transactionId);
    }

    public function test_a_simulated_short_payment_topped_up_by_another_simulation_completes_the_order(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;

        // Simulate payment, in test mode, credits each made-up transfer at once, without announcing it as detected.
        $sync->applyEvent($order, 'charge.underpaid', ['charge' => self::charge('underpaid', ['transactions' => [self::transfer('simulated-q8w2e6r4t1y3', true)]])]);
        $sync->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC']])]);

        $this->assertSame('processing', $order->status);
        $this->assertSame('k3v9x2m7q8wz', $order->transactionId);
    }

    public function test_a_second_transfer_seen_before_the_charge_came_up_short_still_completes_the_order(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'charge.payment_detected', ['charge' => self::charge('pending', ['transactions' => [self::transfer('t1', false)]]), 'transaction' => self::transfer('t1', false)]);
        $sync->applyEvent($order, 'charge.payment_detected', ['charge' => self::charge('pending', ['transactions' => [self::transfer('t1', false), self::transfer('t2', false)]]), 'transaction' => self::transfer('t2', false)]);
        $sync->applyEvent($order, 'charge.underpaid', ['charge' => self::charge('underpaid', ['transactions' => [self::transfer('t1', true), self::transfer('t2', false)]])]);
        $sync->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC']])]);

        $this->assertSame('processing', $order->status);
    }

    public function test_an_invoice_paid_in_time_by_another_charge_completes_the_order_despite_an_accepted_late_payment(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'charge.late_payment', ['charge' => self::charge('expired'), 'transaction' => ['amount' => '0.002500000000000000']]);
        $sync->applyInvoice($order, self::invoice('paid', [
            ['id' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC'],
            ['id' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC'],
        ]));

        $this->assertSame('processing', $order->status);
        $this->assertSame('z8x6c4v2b0nm', $order->transactionId);
    }

    public function test_a_paid_invoice_completes_a_cancelled_order_as_it_would_a_pending_one(): void
    {
        $webhook = new FakeOrder('cancelled');
        $polled = new FakeOrder('cancelled');

        (new StatusSync)->applyEvent($webhook, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC']])]);
        (new StatusSync)->applyInvoice($polled, self::invoice('paid', [['id' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC']]));

        foreach (['webhook' => $webhook, 'polled' => $polled] as $path => $order) {
            $this->assertSame('processing', $order->status, "The {$path} order");
            $this->assertSame('z8x6c4v2b0nm', $order->transactionId, "The {$path} order");
            $this->assertSame(['VeliraPay invoice INV-0042 paid (charge z8x6c4v2b0nm).'], $order->notes, "The {$path} order");
        }
    }

    public function test_a_cancelled_order_completed_by_its_paid_invoice_is_completed_once(): void
    {
        $order = new FakeOrder('cancelled');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC']])]);
        $sync->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC']])]);
        $sync->applyInvoice($order, self::invoice('paid', [['id' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC']]));

        $this->assertSame('processing', $order->status);
        // The order's markPaid() notes every payment it is asked to complete.
        $this->assertSame(['VeliraPay invoice INV-0042 paid (charge z8x6c4v2b0nm).'], $order->notes);
    }

    public function test_an_invoice_paid_by_accepting_a_late_payment_holds_a_cancelled_order(): void
    {
        $order = new FakeOrder('cancelled');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'charge.late_payment', ['charge' => self::charge('expired'), 'transaction' => ['amount' => '0.002500000000000000']]);

        $this->assertSame('cancelled', $order->status);

        $sync->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC']])]);
        $sync->applyInvoice($order, self::invoice('paid', [['id' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC']]));

        $this->assertSame('on-hold', $order->status);
        $this->assertNull($order->transactionId);
        $this->assertCount(2, $order->notes);
        $this->assertSame('VeliraPay invoice INV-0042 was paid by accepting the late payment on charge k3v9x2m7q8wz, so this order was not marked paid. Move it to Processing to fulfil it, or cancel it once the payment is refunded.', $order->notes[1]);
    }

    public function test_polling_an_invoice_paid_by_accepting_a_short_payment_holds_a_cancelled_order(): void
    {
        $order = new FakeOrder('cancelled');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'charge.payment_detected', ['charge' => self::charge('pending', ['transactions' => [self::transfer('t1', false)]]), 'transaction' => self::transfer('t1', false)]);
        $sync->applyEvent($order, 'charge.underpaid', ['charge' => self::charge('underpaid', ['received_amount' => '0.002000000000000000', 'transactions' => [self::transfer('t1', true)]])]);
        $sync->applyInvoice($order, self::invoice('paid', [['id' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC']]));
        $sync->applyInvoice($order, self::invoice('paid', [['id' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC']]));

        $this->assertSame('on-hold', $order->status);
        $this->assertNull($order->transactionId);
        $this->assertCount(3, $order->notes);
        $this->assertStringContainsString('the short payment was most likely accepted and this order was not marked paid', $order->notes[2]);
    }

    public function test_a_paid_invoice_that_no_longer_covers_a_cancelled_order_holds_it_once(): void
    {
        $order = new FakeOrder('cancelled', total: '64.90');

        (new StatusSync)->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC']])]);
        (new StatusSync)->applyInvoice($order, ['id' => 'w7c2h5j9d3kx', ...self::invoice('paid', [['id' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC']])]);

        $this->assertSame('on-hold', $order->status);
        $this->assertNull($order->transactionId);
        $this->assertSame(['VeliraPay invoice INV-0042 was paid (charge z8x6c4v2b0nm), but it was for 49.90 EUR and the order now comes to 64.90 EUR, so it was not marked paid. Check the payment before fulfilling the order.'], $order->notes);
    }

    public function test_a_cancelled_order_held_for_an_accepted_payment_stays_held_when_a_transfer_seen_before_it_was_cancelled_never_confirms(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'charge.payment_detected', ['charge' => self::charge('pending', ['code' => 'm2q7w4e9r1ty', 'transactions' => [self::transfer('t1', false)]]), 'transaction' => self::transfer('t1', false)]);
        $order->status = 'cancelled';
        $sync->applyEvent($order, 'charge.late_payment', ['charge' => self::charge('expired'), 'transaction' => ['amount' => '0.002500000000000000']]);
        $sync->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC']])]);
        $sync->applyEvent($order, 'charge.expired', ['charge' => self::charge('expired', ['code' => 'm2q7w4e9r1ty', 'transactions' => []])]);

        $this->assertSame('on-hold', $order->status);
    }

    public function test_news_short_of_a_paid_invoice_never_moves_a_cancelled_order(): void
    {
        $order = new FakeOrder('cancelled');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'charge.payment_detected', ['charge' => self::charge('pending')]);
        $sync->applyEvent($order, 'charge.underpaid', ['charge' => self::charge('underpaid')]);
        $sync->applyInvoice($order, self::invoice('open', [['id' => 'k3v9x2m7q8wz', 'status' => 'underpaid', 'asset' => 'BTC']]));
        $sync->applySupersededEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC']])]);

        $this->assertSame('cancelled', $order->status);
        $this->assertNull($order->transactionId);
    }

    public function test_payment_updates_cannot_turn_a_custom_approval_status_into_a_payable_order(): void
    {
        $detected = new FakeOrder('awaiting-approval');
        $short = new FakeOrder('awaiting-approval');
        $sync = new StatusSync;
        $paid = self::invoice('paid', [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC', 'accepted_at' => null]]);

        $sync->applyEvent($detected, 'charge.payment_detected', ['charge' => self::charge('pending'), 'transaction' => self::transfer('t1', false)]);
        $sync->applyEvent($short, 'charge.underpaid', ['charge' => self::charge('underpaid', ['received_amount' => '0.001'])]);
        $sync->applyEvent($detected, 'invoice.paid', ['invoice' => $paid]);
        $sync->applyInvoice($short, $paid);

        foreach ([$detected, $short] as $order) {
            $this->assertSame('awaiting-approval', $order->status);
            $this->assertNull($order->transactionId);
            $this->assertCount(2, $order->notes);
        }
    }

    public function test_a_paid_invoice_only_notes_an_unpaid_order_in_a_custom_status(): void
    {
        $order = new FakeOrder('awaiting-approval');
        $sync = new StatusSync;

        $sync->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC']])]);
        $sync->applyInvoice($order, self::invoice('paid', [['id' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC']]));

        $this->assertSame('awaiting-approval', $order->status);
        $this->assertNull($order->transactionId);
        $this->assertSame(['VeliraPay invoice INV-0042 was paid (charge z8x6c4v2b0nm) while this order was awaiting-approval, so its status was left alone.'], $order->notes);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function noteOnlyEvents(): iterable
    {
        yield 'charge.created' => ['charge.created', ['charge' => self::charge('pending')], 'The customer chose BTC on VeliraPay: 0.0025 BTC due at the locked rate (charge k3v9x2m7q8wz).'];
        yield 'charge.paid' => ['charge.paid', ['charge' => self::charge('paid', ['received_amount' => '0.002500000000000000'])], 'Charge k3v9x2m7q8wz was paid: 0.0025 BTC received.'];
        yield 'charge.expired' => ['charge.expired', ['charge' => self::charge('expired')], 'Charge k3v9x2m7q8wz expired before it was paid. The customer can get a new quote on the invoice page.'];
        yield 'charge.canceled' => ['charge.canceled', ['charge' => self::charge('canceled')], 'Charge k3v9x2m7q8wz was canceled.'];
        yield 'charge.late_payment on a paid charge' => ['charge.late_payment', ['charge' => self::charge('paid'), 'transaction' => ['amount' => '0.001000000000000000']], 'An additional payment of 0.001 BTC arrived on charge k3v9x2m7q8wz; it is added to the charge once confirmed.'];
        yield 'charge.refunded' => ['charge.refunded', ['charge' => self::charge('paid', ['refunded_amount' => '0.000500000000000000'])], 'A refund was recorded on charge k3v9x2m7q8wz: 0.0005 BTC refunded in total.'];
        yield 'payout.sent' => ['payout.sent', ['charge' => self::charge('paid'), 'payout' => ['sent_amount' => '0.002425', 'payout_txid' => 'cc9a3e0b']], 'Your share of charge k3v9x2m7q8wz is on its way: 0.002425 BTC in transaction cc9a3e0b.'];
        yield 'payout.confirmed' => ['payout.confirmed', ['charge' => self::charge('paid'), 'payout' => ['sent_amount' => '0.002425', 'payout_txid' => 'cc9a3e0b']], 'Your share of charge k3v9x2m7q8wz has reached your wallet: 0.002425 BTC.'];
        yield 'payout.sent without a reported amount' => ['payout.sent', ['charge' => self::charge('paid'), 'payout' => ['sent_amount' => null, 'net_amount' => '0.0025', 'payout_txid' => 'cc9a3e0b']], 'Your share of charge k3v9x2m7q8wz is on its way in transaction cc9a3e0b.'];
        yield 'payout.confirmed without a reported amount' => ['payout.confirmed', ['charge' => self::charge('paid'), 'payout' => ['sent_amount' => null, 'net_amount' => '0.0025', 'payout_txid' => 'cc9a3e0b']], 'Your share of charge k3v9x2m7q8wz has reached your wallet.'];
        yield 'invoice.created' => ['invoice.created', ['invoice' => self::invoice('open')], 'VeliraPay event invoice.created received.'];
        yield 'invoice.sent' => ['invoice.sent', ['invoice' => self::invoice('open')], 'VeliraPay event invoice.sent received.'];
        yield 'invoice.viewed' => ['invoice.viewed', ['invoice' => self::invoice('open')], 'The customer opened the VeliraPay invoice.'];
        yield 'an event added later' => ['invoice.reminded', ['invoice' => self::invoice('open')], 'VeliraPay event invoice.reminded received.'];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('noteOnlyEvents')]
    public function test_other_events_only_add_a_note(string $event, array $data, string $note): void
    {
        $order = new FakeOrder('pending');

        (new StatusSync)->applyEvent($order, $event, $data);

        $this->assertSame('pending', $order->status);
        $this->assertSame([$note], $order->notes);
    }

    public function test_partial_refunds_delivered_out_of_order_never_lower_the_total_for_a_charge(): void
    {
        $order = new FakeOrder('processing');
        $sync = new StatusSync;

        foreach (['0.123456789012345677', '0.123456789012345679', '0.123456789012345678', '9.5', '9.500', '10', '9.75'] as $total) {
            $sync->applyEvent($order, 'charge.refunded', ['charge' => self::charge('paid', ['asset' => 'ETH', 'refunded_amount' => $total])]);
        }

        $sync->applyEvent($order, 'charge.refunded', ['charge' => self::charge('paid', ['code' => 'second', 'refunded_amount' => '0.00001'])]);

        $this->assertSame('processing', $order->status);
        $this->assertSame([
            'A refund was recorded on charge k3v9x2m7q8wz: 0.123456789012345677 ETH refunded in total.',
            'A refund was recorded on charge k3v9x2m7q8wz: 0.123456789012345679 ETH refunded in total.',
            'A refund was recorded on charge k3v9x2m7q8wz: 9.5 ETH refunded in total.',
            'A refund was recorded on charge k3v9x2m7q8wz: 10 ETH refunded in total.',
            'A refund was recorded on charge second: 0.00001 BTC refunded in total.',
        ], $order->notes);
    }

    public function test_a_delayed_payout_broadcast_does_not_report_a_confirmed_transfer_as_in_flight(): void
    {
        $order = new FakeOrder('completed');
        $sync = new StatusSync;
        $data = ['charge' => self::charge('paid'), 'payout' => ['sent_amount' => '0.002425', 'payout_txid' => 'cc9a3e0b']];

        $sync->applyEvent($order, 'payout.confirmed', $data);
        $sync->applyEvent($order, 'payout.sent', $data);
        $data['payout']['payout_txid'] = 'another';
        $sync->applyEvent($order, 'payout.sent', $data);

        $this->assertSame('completed', $order->status);
        $this->assertSame([
            'Your share of charge k3v9x2m7q8wz has reached your wallet: 0.002425 BTC.',
            'Your share of charge k3v9x2m7q8wz is on its way: 0.002425 BTC in transaction another.',
        ], $order->notes);
    }

    public function test_polling_a_paid_invoice_completes_payment(): void
    {
        $order = new FakeOrder('on-hold');

        (new StatusSync)->applyInvoice($order, self::invoice('paid', [['id' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC']]));

        $this->assertSame('processing', $order->status);
        $this->assertSame('z8x6c4v2b0nm', $order->transactionId);
    }

    public function test_polling_a_void_invoice_cancels_the_order(): void
    {
        $order = new FakeOrder('pending');

        (new StatusSync)->applyInvoice($order, self::invoice('void'));

        $this->assertSame('cancelled', $order->status);
    }

    /**
     * An order the merchant opened again after its invoice was voided waits for a new one, which the old void says nothing about.
     */
    public function test_a_void_already_applied_does_not_cancel_an_order_opened_again(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;
        $sync->applyInvoice($order, self::invoice('void'));
        $order->status = 'pending';

        $sync->applyInvoice($order, self::invoice('void'));
        $sync->applyEvent($order, 'invoice.voided', ['invoice' => self::invoice('void')]);

        $this->assertSame('pending', $order->status);

        $sync->applyInvoice($order, [...self::invoice('void'), 'code' => 'anotherinvoice']);

        $this->assertSame('cancelled', $order->status);
    }

    /**
     * An order paid with VeliraPay, then by card and opened again waits for a new payment, which its old charge is not though the card
     * payment took its place as the order's transaction.
     */
    public function test_a_charge_never_completes_the_same_order_twice(): void
    {
        $order = new FakeOrder('pending');
        $paid = self::invoice('paid', [['id' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC']]);
        (new StatusSync)->applyInvoice($order, $paid);
        $this->assertSame('processing', $order->status);

        $order->status = 'pending';
        $order->transactionId = 'ch_card';
        (new StatusSync)->applyInvoice($order, $paid);

        $this->assertSame('pending', $order->status);
        $this->assertSame('ch_card', $order->transactionId);
    }

    /**
     * Its old payment date must not have the void noted again by every check while it waits.
     */
    public function test_a_void_is_noted_once_on_an_order_waiting_again_after_an_earlier_payment(): void
    {
        $order = new FakeOrder('pending');
        $order->hasPaymentDate = true;

        foreach (range(1, 3) as $poll) {
            (new StatusSync)->applyInvoice($order, self::invoice('void'));
        }

        $this->assertCount(1, $order->notes);
        $this->assertSame('pending', $order->status);
    }

    /**
     * WooCommerce keeps an old payment date when an order goes back to waiting for payment and lets the customer pay it
     * again, unless it is this very payment the merchant moved it back from.
     */
    public function test_a_payment_completes_an_order_waiting_again_after_an_earlier_payment(): void
    {
        $paid = self::invoice('paid', [['id' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'USDC']]);

        foreach (['pending', 'failed'] as $status) {
            foreach (['ch_card' => 'processing', '' => 'processing', 'z8x6c4v2b0nm' => $status] as $transaction => $expected) {
                $order = new FakeOrder($status);
                $order->hasPaymentDate = true;
                $order->transactionId = (string) $transaction;

                (new StatusSync)->applyInvoice($order, $paid);

                $this->assertSame($expected, $order->status, "{$status} after {$transaction}");
            }
        }
    }

    /**
     * News of a payment that puts an order waiting for payment on hold.
     *
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function paymentsToHoldFor(): iterable
    {
        yield 'a payment confirming' => ['charge.payment_detected', ['charge' => self::charge('pending'), 'transaction' => self::transfer('t1', false)]];
        yield 'a short payment' => ['charge.underpaid', ['charge' => self::charge('underpaid', ['received_amount' => '0.001', 'transactions' => [self::transfer('t1', true)]])]];
        yield 'a late payment' => ['charge.late_payment', ['charge' => self::charge('expired', ['transactions' => [self::transfer('t1', false)]]), 'transaction' => self::transfer('t1', false)]];
    }

    /**
     * WooCommerce keeps the date of an earlier payment when the merchant opens an order again, which says nothing of the
     * payment on its way now.
     *
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('paymentsToHoldFor')]
    public function test_an_order_opened_again_is_held_for_a_new_payment_and_acted_on_once_it_is_paid(string $event, array $data): void
    {
        foreach (['pending', 'failed'] as $status) {
            foreach (['2026-11-24T10:00:00.000000Z' => 'on-hold', '' => 'processing'] as $acceptedAt => $expected) {
                $order = self::openedAgain($status);
                $sync = new StatusSync;

                $sync->applyEvent($order, $event, $data);
                $this->assertSame('on-hold', $order->status);

                $sync->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC', 'accepted_at' => $acceptedAt === '' ? null : $acceptedAt]])]);

                $this->assertSame($expected, $order->status);
                $this->assertCount(2, $order->notes);
                $this->assertSame($expected === 'processing' ? 'k3v9x2m7q8wz' : 'ch_card', $order->transactionId);
            }
        }
    }

    public function test_polling_a_short_payment_holds_an_order_opened_again(): void
    {
        $order = self::openedAgain();

        (new StatusSync)->applyInvoice($order, self::invoice('open', [['id' => 'k3v9x2m7q8wz', 'status' => 'underpaid', 'asset' => 'BTC']]));

        $this->assertSame('on-hold', $order->status);
        $this->assertSame(['Charge k3v9x2m7q8wz is underpaid. Check it in the VeliraPay dashboard.'], $order->notes);
    }

    public function test_a_payment_for_another_total_holds_an_order_opened_again(): void
    {
        $order = self::openedAgain();
        $order->total = '64.90';

        (new StatusSync)->applyInvoice($order, self::invoice('paid', [['id' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC', 'accepted_at' => null]]));

        $this->assertSame('on-hold', $order->status);
        $this->assertStringContainsString('the order now comes to 64.90 EUR', $order->notes[0]);
    }

    public function test_a_replaced_invoice_paid_after_all_holds_an_order_opened_again(): void
    {
        $order = self::openedAgain();

        (new StatusSync)->applySupersededEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC', 'accepted_at' => null]])]);

        $this->assertSame('on-hold', $order->status);
        $this->assertStringContainsString('The order was not marked paid', $order->notes[0]);
    }

    /**
     * What held the order before its earlier payment, and the transfer of that payment, do not hold it for the new one.
     */
    public function test_an_order_opened_again_and_held_for_a_payment_that_never_confirms_waits_for_payment_again(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;
        $sync->applyEvent($order, 'charge.payment_detected', ['charge' => self::charge('pending', ['code' => 'z8x6c4v2b0nm']), 'transaction' => self::transfer('t1', false)]);
        $sync->applyEvent($order, 'charge.underpaid', ['charge' => self::charge('underpaid', ['code' => 'z8x6c4v2b0nm'])]);
        $sync->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'BTC', 'accepted_at' => null]])]);
        $this->assertSame('processing', $order->status);
        $order->status = 'pending';

        $sync->applyEvent($order, 'charge.payment_detected', ['charge' => self::charge('pending'), 'transaction' => self::transfer('t2', false)]);
        $this->assertSame('on-hold', $order->status);
        $sync->applyEvent($order, 'charge.expired', ['charge' => self::charge('expired', ['transactions' => []])]);

        $this->assertSame('pending', $order->status);
    }

    /**
     * A paid order the merchant put on hold is not waiting for the transfer of another charge seen before it was paid.
     */
    public function test_a_paid_order_put_on_hold_by_the_merchant_is_not_sent_back_to_waiting_for_payment(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;
        $sync->applyEvent($order, 'charge.payment_detected', ['charge' => self::charge('pending'), 'transaction' => self::transfer('t1', false)]);
        $sync->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'z8x6c4v2b0nm', 'status' => 'paid', 'asset' => 'BTC', 'accepted_at' => null]])]);
        $order->status = 'on-hold';

        $sync->applyEvent($order, 'charge.expired', ['charge' => self::charge('expired', ['transactions' => []])]);

        $this->assertSame('on-hold', $order->status);
    }

    /**
     * News of the charge that already paid the order, or was accepted for it, can arrive after the merchant opened it again.
     *
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('paymentsToHoldFor')]
    public function test_late_news_of_the_charge_that_paid_an_order_does_not_hold_it_once_opened_again(string $event, array $data): void
    {
        foreach (['paid:k3v9x2m7q8wz', 'accepted:k3v9x2m7q8wz', null] as $remembered) {
            $order = self::openedAgain();
            $remembered === null ? $order->transactionId = 'k3v9x2m7q8wz' : $order->events[] = $remembered;

            (new StatusSync)->applyEvent($order, $event, $data);

            $this->assertSame('pending', $order->status, $remembered ?? 'the transaction');
            $this->assertCount(1, $order->notes);
        }
    }

    /**
     * The merchant raised the total of an order whose payment they had accepted, then opened it for the customer to pay.
     */
    public function test_an_accepted_payment_does_not_hold_an_order_opened_again_for_another_total(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;
        $paid = self::invoice('paid', [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC', 'accepted_at' => '2026-11-24T10:00:00.000000Z']]);
        $sync->applyInvoice($order, $paid);
        $this->assertSame('on-hold', $order->status);

        $order->total = '64.90';
        $order->status = 'pending';
        $sync->applyInvoice($order, $paid);

        $this->assertSame('pending', $order->status);
        $this->assertCount(1, $order->notes);
    }

    public function test_a_stale_void_poll_does_not_cancel_an_order_held_for_an_accepted_payment(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;
        $void = self::invoice('void', [['id' => 'k3v9x2m7q8wz', 'status' => 'expired', 'asset' => 'BTC', 'accepted_at' => null]]);
        $void['id'] = $void['code'];
        unset($void['code']);

        $sync->applyEvent($order, 'invoice.paid', ['invoice' => self::invoice('paid', [['code' => 'k3v9x2m7q8wz', 'status' => 'paid', 'asset' => 'BTC', 'accepted_at' => '2026-11-24T10:00:00.000000Z']])]);
        $sync->applyInvoice($order, $void);

        $this->assertSame('on-hold', $order->status);
        $this->assertCount(1, $order->notes);
    }

    public function test_polling_an_open_invoice_with_an_underpaid_charge_holds_the_order_once(): void
    {
        $order = new FakeOrder('pending');
        $invoice = self::invoice('open', [['id' => 'z8x6c4v2b0nm', 'status' => 'underpaid', 'asset' => 'USDC']]);

        (new StatusSync)->applyInvoice($order, $invoice);
        (new StatusSync)->applyInvoice($order, $invoice);

        $this->assertSame('on-hold', $order->status);
        $this->assertSame(['Charge z8x6c4v2b0nm is underpaid. Check it in the VeliraPay dashboard.'], $order->notes);
    }

    public function test_a_polled_short_payment_keeps_the_order_held_when_another_charge_closes_empty(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;
        $invoice = self::invoice('open', [['id' => 'z8x6c4v2b0nm', 'status' => 'underpaid', 'asset' => 'USDC']]);

        $sync->applyEvent($order, 'charge.payment_detected', ['charge' => self::charge('pending'), 'transaction' => self::transfer('t1', false)]);
        $sync->applyInvoice($order, $invoice);
        $sync->applyInvoice($order, $invoice);
        $sync->applyEvent($order, 'charge.expired', ['charge' => self::charge('expired', ['transactions' => []])]);

        $this->assertSame('on-hold', $order->status);
        $this->assertCount(3, $order->notes);
        $this->assertSame('Charge z8x6c4v2b0nm is underpaid. Check it in the VeliraPay dashboard.', $order->notes[1]);
    }

    public function test_polling_an_open_invoice_without_a_payment_changes_nothing(): void
    {
        $order = new FakeOrder('pending');

        (new StatusSync)->applyInvoice($order, self::invoice('open', [['id' => 'm2q7w4e9r1ty', 'status' => 'expired', 'asset' => 'ETH']]));

        $this->assertSame('pending', $order->status);
        $this->assertSame([], $order->notes);
    }

    /**
     * Build an order the merchant opened again after a payment by card, whose date and transaction WooCommerce keeps.
     */
    private static function openedAgain(string $status = 'pending'): FakeOrder
    {
        $order = new FakeOrder($status);
        $order->hasPaymentDate = true;
        $order->transactionId = 'ch_card';

        return $order;
    }

    /**
     * Build an invoice as a webhook or the API carries it.
     *
     * @param  list<array<string, string|null>>  $charges
     * @return array<string, mixed>
     */
    private static function invoice(string $status, array $charges = []): array
    {
        return [
            'code' => 'w7c2h5j9d3kx',
            'number' => 'INV-0042',
            'status' => $status,
            'amount' => '49.90',
            'currency' => 'EUR',
            'hosted_url' => 'https://velirapay.com/i/w7c2h5j9d3kx',
            'charges' => $charges,
        ];
    }

    /**
     * Build a transfer as a webhook carries it.
     *
     * @return array<string, mixed>
     */
    private static function transfer(string $txid, bool $credited): array
    {
        return ['txid' => $txid, 'amount' => '0.001000000000000000', 'confirmations' => $credited ? 3 : 0, 'required_confirmations' => 2, 'credited' => $credited];
    }

    /**
     * Build a charge as a webhook carries it.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private static function charge(string $status, array $attributes = []): array
    {
        return array_replace([
            'code' => 'k3v9x2m7q8wz',
            'status' => $status,
            'fiat_amount' => '49.90',
            'fiat_currency' => 'EUR',
            'asset' => 'BTC',
            'asset_amount' => '0.002500000000000000',
            'received_amount' => null,
            'refunded_amount' => '0',
            'switched_from' => null,
            'invoice' => ['code' => 'w7c2h5j9d3kx', 'number' => 'INV-0042'],
        ], $attributes);
    }

    /**
     * Build a charge first quoted in TRX that VeliraPay quoted again in USDT on Tron, the coin the customer sent, as a
     * webhook carries it.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private static function switchedCharge(string $status, array $attributes = []): array
    {
        return self::charge($status, array_replace([
            'asset' => 'USDT_TRON',
            'asset_amount' => '60.520000000000000000',
            'exchange_rate' => '0.860000000000000000',
            'network_surcharge' => '2.500000000000000000',
            'switched_from' => ['asset' => 'TRX', 'asset_amount' => '166.333334000000000000', 'exchange_rate' => '0.300000000000000000', 'switched_at' => '2026-11-14T12:05:49.000000Z'],
        ], $attributes));
    }

    public function test_an_empty_closure_keeps_the_other_charge_on_hold(): void
    {
        $order = new FakeOrder('pending');
        $sync = new StatusSync;

        foreach (['first', 'second'] as $code) {
            $sync->applyEvent($order, 'charge.payment_detected', ['charge' => self::charge('pending', ['code' => $code]), 'transaction' => self::transfer($code, false)]);
        }

        $sync->applyEvent($order, 'charge.expired', ['charge' => self::charge('expired', ['code' => 'first', 'transactions' => []])]);
        $this->assertSame('on-hold', $order->status);
        $sync->applyEvent($order, 'charge.expired', ['charge' => self::charge('expired', ['code' => 'second', 'transactions' => []])]);
        $this->assertSame('pending', $order->status);
    }

    public function test_replaced_invoice_notes_show_only_the_received_amount(): void
    {
        $order = new FakeOrder('pending');
        (new StatusSync)->applySupersededEvent($order, 'charge.underpaid', ['charge' => self::charge('underpaid', ['received_amount' => '0.001'])]);

        $this->assertStringContainsString('0.001 BTC', $order->notes[0]);
    }
}
