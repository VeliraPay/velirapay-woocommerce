<?php

declare(strict_types=1);

namespace VeliraPay\WooCommerce\Orders;

use VeliraPay\WooCommerce\Plugin;

defined('ABSPATH') || exit;

/**
 * Turns what VeliraPay says about an invoice into WooCommerce order transitions, for webhooks and for polling alike.
 */
final class StatusSync
{
    /**
     * The statuses of an order still waiting for its payment, the only ones a payment moves until its invoice is paid.
     */
    private const UNPAID_STATUSES = ['pending', 'failed', 'on-hold'];

    /**
     * The statuses of an order the customer can pay, which one the merchant opens again is put back to.
     */
    private const OPENED_STATUSES = ['pending', 'failed'];

    /**
     * The statuses of an order its paid invoice moves, as WooCommerce's payment_complete() does: those still waiting for
     * payment, and a cancelled one, which is brought back.
     */
    private const PAYABLE_STATUSES = [...self::UNPAID_STATUSES, 'cancelled'];

    /**
     * How many transfers to one charge are looked through when telling a topped-up short payment from an accepted one.
     */
    private const MOST_TRANSFERS = 20;

    /**
     * How a coin is named in a note where its code alone would not say which network it is on: by its ticker and network,
     * as VeliraPay's own lists do. Any other coin, including one added later, is named by its code.
     */
    private const COIN_NAMES = [
        'USDT' => 'USDT (Ethereum)',
        'USDC' => 'USDC (Ethereum)',
        'USDT_TRON' => 'USDT (Tron)',
        'USDT_BSC' => 'USDT (BNB Chain)',
        'USDC_BSC' => 'USDC (BNB Chain)',
        'USDC_BASE' => 'USDC (Base)',
        'ETH_BASE' => 'ETH (Base)',
        'USDT_ARBITRUM' => 'USDT (Arbitrum One)',
        'USDC_ARBITRUM' => 'USDC (Arbitrum One)',
        'ETH_ARBITRUM' => 'ETH (Arbitrum One)',
        'USDT_POLYGON' => 'USDT (Polygon)',
        'USDC_POLYGON' => 'USDC (Polygon)',
        'USDT_SOLANA' => 'USDT (Solana)',
        'USDC_SOLANA' => 'USDC (Solana)',
    ];

    /**
     * Apply a webhook event to the order the invoice was created for.
     *
     * @param  string  $event  The event type, such as "invoice.paid".
     * @param  array<array-key, mixed>  $data  The delivery's data: the invoice, or the charge and its transfer.
     */
    public function applyEvent(Order $order, string $event, array $data): void
    {
        $invoice = is_array($data['invoice'] ?? null) ? $data['invoice'] : [];
        $charge = is_array($data['charge'] ?? null) ? $data['charge'] : [];
        $transfer = is_array($data['transaction'] ?? null) ? $data['transaction'] : [];
        $payout = is_array($data['payout'] ?? null) ? $data['payout'] : [];

        $code = self::text($charge['code'] ?? null);
        $asset = self::coin($charge['asset'] ?? null);
        $due = self::amount($charge['asset_amount'] ?? null);
        $received = self::amount($charge['received_amount'] ?? null);
        $seen = self::amount($transfer['amount'] ?? $charge['asset_amount'] ?? null);

        if ($code !== '') {
            if ($event === 'charge.payment_detected' && $order->hasHandledEvent('closed-empty:'.$code)) {
                return;
            }

            $this->rememberCharge($order, $event, $code, $charge);
        }

        match ($event) {
            'invoice.paid' => $this->markPaid($order, $invoice),
            'invoice.voided' => $this->voided($order, $invoice),
            'invoice.viewed' => $order->addNote(__('The customer opened the VeliraPay invoice.', 'velirapay-for-woocommerce')),
            'charge.created' => $order->addNote(sprintf(
                /* translators: 1: coin, 2: amount, 3: charge code */
                __('The customer chose %1$s on VeliraPay: %2$s %1$s due at the locked rate (charge %3$s).', 'velirapay-for-woocommerce'),
                $asset,
                $due,
                $code,
            )),
            'charge.payment_detected' => $this->holdWhileUnpaid($order, sprintf(
                /* translators: 1: amount, 2: coin, 3: charge code */
                __('Payment of %1$s %2$s seen on chain, waiting for confirmations (charge %3$s).', 'velirapay-for-woocommerce'),
                $seen,
                $asset,
                $code,
            ), $code, detected: true),
            'charge.underpaid' => $this->holdWhileUnpaid($order, self::comesBack($order)
                ? sprintf(
                    /* translators: 1: amount received, 2: amount due, 3: coin, 4: charge code */
                    __('Underpaid: %1$s of %2$s %3$s received (charge %4$s). A top-up in time completes this cancelled order. Accepting a short or late payment in the VeliraPay dashboard, as required before a refund, brings it back on hold. Either way WooCommerce takes its stock again.', 'velirapay-for-woocommerce'),
                    $received,
                    $due,
                    $asset,
                    $code,
                )
                : sprintf(
                    /* translators: 1: amount received, 2: amount due, 3: coin, 4: charge code */
                    __('Underpaid: %1$s of %2$s %3$s received (charge %4$s). The customer can send the rest while the rate is locked. If you accept a short or late payment in the VeliraPay dashboard, this order stays on hold for you to fulfil or cancel.', 'velirapay-for-woocommerce'),
                    $received,
                    $due,
                    $asset,
                    $code,
                ), $code),
            'charge.paid' => $order->addNote(sprintf(
                /* translators: 1: charge code, 2: amount, 3: coin */
                __('Charge %1$s was paid: %2$s %3$s received.', 'velirapay-for-woocommerce'),
                $code,
                $received,
                $asset,
            )),
            'charge.expired' => $this->chargeClosed($order, $code, $charge, sprintf(
                /* translators: %s: charge code */
                __('Charge %s expired before it was paid. The customer can get a new quote on the invoice page.', 'velirapay-for-woocommerce'),
                $code,
            )),
            'charge.canceled' => $this->chargeClosed($order, $code, $charge, sprintf(
                /* translators: %s: charge code */
                __('Charge %s was canceled.', 'velirapay-for-woocommerce'),
                $code,
            )),
            'charge.late_payment' => ($charge['status'] ?? null) === 'paid'
                ? $order->addNote(sprintf(
                    /* translators: 1: amount, 2: coin, 3: charge code */
                    __('An additional payment of %1$s %2$s arrived on charge %3$s; it is added to the charge once confirmed.', 'velirapay-for-woocommerce'),
                    $seen,
                    $asset,
                    $code,
                ))
                : $this->holdWhileUnpaid($order, self::switchedCoin($charge).(self::comesBack($order)
                    ? sprintf(
                        /* translators: 1: amount, 2: coin, 3: charge code */
                        __('A late payment of %1$s %2$s arrived on charge %3$s. It has to be accepted in the VeliraPay dashboard, whether you keep it or refund it from your wallet, and accepting it brings this cancelled order back on hold, where WooCommerce takes its stock again: move it to Processing to fulfil it, or cancel it again once the payment is refunded.', 'velirapay-for-woocommerce'),
                        $seen,
                        $asset,
                        $code,
                    )
                    : sprintf(
                        /* translators: 1: amount, 2: coin, 3: charge code */
                        __('A late payment of %1$s %2$s arrived on charge %3$s. It has to be accepted in the VeliraPay dashboard, whether you keep it or refund it from your wallet. Accepting it does not mark this order paid: move the order to Processing to fulfil it, or cancel it once the payment is refunded.', 'velirapay-for-woocommerce'),
                        $seen,
                        $asset,
                        $code,
                    )), $code),
            'charge.refunded' => $this->noteRefund($order, $code, $asset, self::amount($charge['refunded_amount'] ?? null)),
            'payout.sent', 'payout.confirmed' => $this->notePayout($order, $event, $code, $asset, $payout),
            default => $order->addNote(sprintf(
                /* translators: %s: event type */
                __('VeliraPay event %s received.', 'velirapay-for-woocommerce'),
                $event,
            )),
        };
    }

    /**
     * Refund events carry the total so far, which an earlier delivery must never lower.
     */
    private function noteRefund(Order $order, string $code, string $asset, string $total): void
    {
        $prefix = 'refunded:'.$code.':';

        foreach ($order->handledEvents() as $event) {
            if (! str_starts_with($event, $prefix)) {
                continue;
            }

            // Compare whole digit counts first, then the decimals as text to keep every fraction of a coin.
            $previous = substr($event, strlen($prefix));
            $digits = strcspn($previous, '.') <=> strcspn($total, '.');
            if ($digits > 0 || ($digits === 0 && strcmp($previous, $total) >= 0)) {
                return;
            }
        }

        $order->addNote(sprintf(
            /* translators: 1: charge code, 2: amount, 3: coin */
            __('A refund was recorded on charge %1$s: %2$s %3$s refunded in total.', 'velirapay-for-woocommerce'),
            $code,
            $total,
            $asset,
        ));

        if ($code !== '') {
            $order->rememberEvent($prefix.$total);
        }
    }

    /**
     * A broadcast can arrive after its confirmation. A replacement transaction has its own hash.
     *
     * @param  array<array-key, mixed>  $payout
     */
    private function notePayout(Order $order, string $event, string $code, string $asset, array $payout): void
    {
        $txid = self::text($payout['payout_txid'] ?? null);
        $sent = self::text($payout['sent_amount'] ?? null);
        $confirmed = 'payout-confirmed:'.$code.':'.$txid;

        if ($order->hasHandledEvent($confirmed)) {
            return;
        }

        $order->addNote(match (true) {
            $event === 'payout.sent' && $sent === '' => sprintf(
                /* translators: 1: charge code, 2: transaction hash */
                __('Your share of charge %1$s is on its way in transaction %2$s.', 'velirapay-for-woocommerce'),
                $code,
                $txid,
            ),
            $event === 'payout.sent' => sprintf(
                /* translators: 1: charge code, 2: amount, 3: coin, 4: transaction hash */
                __('Your share of charge %1$s is on its way: %2$s %3$s in transaction %4$s.', 'velirapay-for-woocommerce'),
                $code,
                self::amount($sent),
                $asset,
                $txid,
            ),
            $sent === '' => sprintf(
                /* translators: %s: charge code */
                __('Your share of charge %s has reached your wallet.', 'velirapay-for-woocommerce'),
                $code,
            ),
            default => sprintf(
                /* translators: 1: charge code, 2: amount, 3: coin */
                __('Your share of charge %1$s has reached your wallet: %2$s %3$s.', 'velirapay-for-woocommerce'),
                $code,
                self::amount($sent),
                $asset,
            ),
        });

        if ($event === 'payout.confirmed' && $code !== '' && $txid !== '') {
            $order->rememberEvent($confirmed);
        }
    }

    /**
     * Apply a webhook event about an invoice the order used before it was replaced: money reaching it is held for the
     * merchant to sort out, never counted as the order's payment, unless it is the payment the order was opened again
     * after, a refund is noted, and anything else about it is left alone.
     *
     * @param  string  $event  The event type, such as "invoice.paid".
     * @param  array<array-key, mixed>  $data  The delivery's data: the invoice, or the charge and its transfer.
     */
    public function applySupersededEvent(Order $order, string $event, array $data): void
    {
        $invoice = is_array($data['invoice'] ?? null) ? $data['invoice'] : [];
        $charge = is_array($data['charge'] ?? null) ? $data['charge'] : [];
        $transfer = is_array($data['transaction'] ?? null) ? $data['transaction'] : [];
        $number = self::text($invoice['number'] ?? (is_array($charge['invoice'] ?? null) ? ($charge['invoice']['number'] ?? null) : null));
        $asset = self::coin($charge['asset'] ?? null);
        $seen = self::amount($event === 'charge.underpaid'
            ? ($charge['received_amount'] ?? null)
            : ($transfer['amount'] ?? $charge['asset_amount'] ?? null));

        match ($event) {
            'invoice.paid' => $this->wasApplied($order, $invoice) ? null : $this->holdForSupersededPayment($order, $invoice, $number),
            'charge.payment_detected', 'charge.underpaid', 'charge.late_payment' => $order->addNote(sprintf(
                /* translators: 1: amount, 2: coin, 3: charge code, 4: invoice number */
                __('A payment of %1$s %2$s reached charge %3$s of VeliraPay invoice %4$s, which this order used before it was replaced. Check it in the VeliraPay dashboard.', 'velirapay-for-woocommerce'),
                $seen,
                $asset,
                self::text($charge['code'] ?? null),
                $number,
            )),
            'charge.refunded' => $this->noteRefund($order, self::text($charge['code'] ?? null), $asset, self::amount($charge['refunded_amount'] ?? null)),
            default => null,
        };
    }

    /**
     * Hold the order for a replaced invoice that was paid, or note a second payment on an order already paid.
     *
     * @param  array<array-key, mixed>  $invoice
     */
    private function holdForSupersededPayment(Order $order, array $invoice, string $number): void
    {
        $charge = self::chargeWithStatus($invoice, 'paid');
        $paid = trim(WooCommerceOrder::invoiceAmount($invoice['amount'] ?? null).' '.self::text($invoice['currency'] ?? null));

        if (self::isSettled($order)) {
            $order->addNote(sprintf(
                /* translators: 1: invoice number, 2: charge code, 3: amount and currency */
                __('VeliraPay invoice %1$s, which this order used before it was replaced, was paid as well (charge %2$s, %3$s): the customer has paid twice. Refund the extra payment from your wallet and record it in the VeliraPay dashboard.', 'velirapay-for-woocommerce'),
                $number,
                $charge,
                $paid,
            ));

            return;
        }

        $this->hold($order, sprintf(
            /* translators: 1: invoice number, 2: charge code, 3: amount and currency */
            __('VeliraPay invoice %1$s, which this order used before it was replaced, was paid (charge %2$s, %3$s). The order was not marked paid: check the payment against the order, and void its current invoice once it is settled.', 'velirapay-for-woocommerce'),
            $number,
            $charge,
            $paid,
        ));
    }

    /**
     * Apply the invoice as the API describes it now, after polling it.
     *
     * @param  array<array-key, mixed>  $invoice  The invoice object from GET /v1/invoices/{id}.
     */
    public function applyInvoice(Order $order, array $invoice): void
    {
        try {
            match ($invoice['status'] ?? null) {
                'paid' => $this->markPaid($order, $invoice),
                'void' => $this->voided($order, $invoice),
                default => $this->holdIfUnderpaid($order, $invoice),
            };
        } catch (\RuntimeException $exception) {
            $code = self::text($invoice['code'] ?? $invoice['id'] ?? null);
            wc_get_logger()->error(sprintf('Invoice %s: %s', $code, $exception->getMessage()), ['source' => Plugin::LOG_SOURCE]);

            if (($invoice['status'] ?? null) === 'paid' && $order->status() === 'cancelled') {
                try {
                    $order->addNote(sprintf(
                        /* translators: %s: invoice code */
                        __('VeliraPay invoice %s is paid, but WooCommerce could not save the change to this cancelled order. Use "Check VeliraPay status" to try again.', 'velirapay-for-woocommerce'),
                        $code,
                    ));
                } catch (\RuntimeException $noteFailure) {
                    wc_get_logger()->error(sprintf('Invoice %s: %s', $code, $noteFailure->getMessage()), ['source' => Plugin::LOG_SOURCE]);
                }
            }
        }
    }

    /**
     * Determine if an order waits for the customer to pay again though its paid invoice was already applied to it, as one
     * the merchant opened again after that payment does.
     *
     * @param  array<array-key, mixed>  $invoice
     */
    public function waitsForAnotherInvoice(Order $order, array $invoice): bool
    {
        return in_array($order->status(), self::OPENED_STATUSES, true) && $this->wasApplied($order, $invoice);
    }

    /**
     * Determine if a paid invoice was already applied to the order, so applying it again changes nothing: its charge
     * completed the order, or the order was held for a payment the merchant accepted or for another total. Without that, as
     * when WooCommerce could not save the completion, the invoice still has the order to complete.
     *
     * @param  array<array-key, mixed>  $invoice
     */
    private function wasApplied(Order $order, array $invoice): bool
    {
        $charge = $this->payingCharge($order, $invoice);

        return self::wasCompletedBy($order, $charge)
            || ($this->wasAccepted($order, $charge, $invoice) && $order->hasHandledEvent('accepted:'.$charge))
            || (! self::covers($invoice, $order) && $order->hasHandledEvent('amount-mismatch:'.self::text($invoice['code'] ?? $invoice['id'] ?? null)));
    }

    /**
     * Determine if a charge completed the order before: it is remembered as having done so, or is the order's
     * transaction, which tells on an order that remembers no charge.
     */
    private static function wasCompletedBy(Order $order, string $charge): bool
    {
        return $charge !== '' && ($order->transactionId() === $charge || $order->hasHandledEvent('paid:'.$charge));
    }

    /**
     * Determine if the order is paid, rather than waiting for payment again with the date of an earlier one, which
     * WooCommerce keeps.
     */
    private static function isSettled(Order $order): bool
    {
        return $order->isPaid() && ! in_array($order->status(), self::UNPAID_STATUSES, true);
    }

    /**
     * Record the payment with the charge that paid the invoice, once, moving an order still waiting for payment, or a
     * cancelled one, as WooCommerce's payment_complete() does. An order the invoice no longer covers is held instead, in
     * any status, and one whose invoice was paid by accepting a short or late payment is held when it is one of those;
     * an order in any other status is only noted.
     *
     * @param  array<array-key, mixed>  $invoice
     */
    private function markPaid(Order $order, array $invoice): void
    {
        $charge = $this->payingCharge($order, $invoice);

        // An order put back to waiting for payment keeps the date of an earlier one, which this payment is not while it was made with another
        // transaction and never completed the order before.
        $waitsAgain = ! self::isSettled($order) && $charge !== '' && ! self::wasCompletedBy($order, $charge);

        if (($order->isPaid() && ! $waitsAgain) || $this->waitsForAnotherInvoice($order, $invoice)) {
            return;
        }

        $number = self::text($invoice['number'] ?? null);
        $saidAccepted = self::acceptedOn($invoice, $charge);

        if (! self::covers($invoice, $order)) {
            // Remembered like an event, so the webhook and every later poll note the mismatch once between them.
            $mismatch = 'amount-mismatch:'.self::text($invoice['code'] ?? $invoice['id'] ?? null);

            if ($order->hasHandledEvent($mismatch)) {
                return;
            }

            $note = sprintf(
                /* translators: 1: invoice number, 2: charge code, 3: invoice amount and currency, 4: order total and currency */
                __('VeliraPay invoice %1$s was paid (charge %2$s), but it was for %3$s and the order now comes to %4$s, so it was not marked paid. Check the payment before fulfilling the order.', 'velirapay-for-woocommerce'),
                $number,
                $charge,
                trim(WooCommerceOrder::invoiceAmount($invoice['amount'] ?? null).' '.self::text($invoice['currency'] ?? null)),
                trim(WooCommerceOrder::orderAmount($order->total()).' '.$order->currency()),
            );

            if ($order->status() === 'cancelled') {
                $this->holdCancelled($order, $note);
            } else {
                $this->hold($order, $note);
            }

            $order->rememberEvent($mismatch);

            return;
        }

        if ($this->wasAccepted($order, $charge, $invoice)) {
            // Noted once between the webhook and every later poll, as the mismatch is.
            if (! $order->hasHandledEvent('accepted:'.$charge)) {
                $note = match (true) {
                    $saidAccepted === true && ! $order->hasHandledEvent('late:'.$charge) => sprintf(
                        /* translators: 1: invoice number, 2: charge code */
                        __('VeliraPay invoice %1$s was paid by accepting a short or late payment on charge %2$s in the VeliraPay dashboard, so this order was not marked paid. Move it to Processing to fulfil it, or cancel it once the payment is refunded.', 'velirapay-for-woocommerce'),
                        $number,
                        $charge,
                    ),
                    $order->hasHandledEvent('late:'.$charge) => sprintf(
                        /* translators: 1: invoice number, 2: charge code */
                        __('VeliraPay invoice %1$s was paid by accepting the late payment on charge %2$s, so this order was not marked paid. Move it to Processing to fulfil it, or cancel it once the payment is refunded.', 'velirapay-for-woocommerce'),
                        $number,
                        $charge,
                    ),
                    default => sprintf(
                        /* translators: 1: invoice number, 2: charge code */
                        __('VeliraPay invoice %1$s was paid, but charge %2$s was last reported short and no top-up was seen since, so the short payment was most likely accepted and this order was not marked paid. Check the charge in the VeliraPay dashboard, then move the order to Processing to fulfil it, or cancel it once the payment is refunded.', 'velirapay-for-woocommerce'),
                        $number,
                        $charge,
                    ),
                };

                if ($order->status() === 'cancelled') {
                    $this->holdCancelled($order, $note);
                } else {
                    $this->holdWhileUnpaid($order, $note);
                }

                $order->rememberEvent('accepted:'.$charge);
            }

            return;
        }

        if (! in_array($order->status(), self::PAYABLE_STATUSES, true)) {
            $leftAlone = 'left-alone:'.self::text($invoice['code'] ?? $invoice['id'] ?? null);

            if (! $order->hasHandledEvent($leftAlone)) {
                $order->addNote(sprintf(
                    /* translators: 1: invoice number, 2: charge code, 3: order status */
                    __('VeliraPay invoice %1$s was paid (charge %2$s) while this order was %3$s, so its status was left alone.', 'velirapay-for-woocommerce'),
                    $number,
                    $charge,
                    $order->status(),
                ));
                $order->rememberEvent($leftAlone);
            }

            return;
        }

        $order->markPaid($charge, sprintf(
            /* translators: 1: invoice number, 2: charge code */
            __('VeliraPay invoice %1$s paid (charge %2$s).', 'velirapay-for-woocommerce'),
            $number,
            $charge,
        ));

        // Another payment method can overwrite the transaction, so the charge is remembered apart and never completes the order a second time.
        if ($charge !== '') {
            $order->rememberEvent('paid:'.$charge);
        }
    }

    /**
     * Remember what a charge event says about how the charge may come to be paid: by being accepted, after a late
     * payment, or after a short one that no top-up followed.
     *
     * @param  array<array-key, mixed>  $charge
     */
    private function rememberCharge(Order $order, string $event, string $code, array $charge): void
    {
        $transfers = is_array($charge['transactions'] ?? null) ? $charge['transactions'] : null;

        $marker = match (true) {
            // An empty closure can arrive before the detection of a transfer that never confirmed.
            in_array($event, ['charge.expired', 'charge.canceled'], true) && $transfers === [] => 'closed-empty:'.$code,
            // A charge that is closed, or short past its rate lock, becomes paid only when the merchant accepts it.
            $event === 'charge.late_payment' && ($charge['status'] ?? null) !== 'paid' => 'late:'.$code,
            // A test-mode simulation tops a charge up without announcing the transfer, so it says nothing either way.
            $event === 'charge.underpaid' && self::hasSimulatedTransfer($transfers ?? []) => null,
            // Counted against the transfers VeliraPay had counted, so a top-up seen later can be told apart.
            $event === 'charge.underpaid' => 'short:'.$code.':'.count(array_filter($transfers ?? [], static fn (mixed $transfer): bool => is_array($transfer) && ($transfer['credited'] ?? false) === true)),
            $event === 'charge.payment_detected' && $transfers !== null => 'seen:'.$code.':'.count($transfers),
            default => null,
        };

        if ($marker !== null && ! $order->hasHandledEvent($marker)) {
            $order->rememberEvent($marker);
        }
    }

    /**
     * Determine if a charge's transfers include one made up by the dashboard's "Simulate payment", in test mode.
     *
     * @param  array<array-key, mixed>  $transfers
     */
    private static function hasSimulatedTransfer(array $transfers): bool
    {
        foreach ($transfers as $transfer) {
            if (is_array($transfer) && str_starts_with(self::text($transfer['txid'] ?? null), 'simulated-')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if the charge was paid by the merchant accepting it rather than by the customer's payment covering it:
     * the invoice says so, or, where it does not say either way, a late payment reached the charge or it was last
     * reported short and no transfer was seen after.
     *
     * @param  array<array-key, mixed>  $invoice
     */
    private function wasAccepted(Order $order, string $charge, array $invoice = []): bool
    {
        if ($charge === '') {
            return false;
        }

        $said = self::acceptedOn($invoice, $charge);

        if ($said !== null) {
            return $said;
        }

        if ($order->hasHandledEvent('late:'.$charge)) {
            return true;
        }

        for ($counted = self::MOST_TRANSFERS; $counted >= 0; $counted--) {
            if (! $order->hasHandledEvent("short:{$charge}:{$counted}")) {
                continue;
            }

            for ($seen = $counted + 1; $seen <= self::MOST_TRANSFERS + 1; $seen++) {
                if ($order->hasHandledEvent("seen:{$charge}:{$seen}")) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Get the code of the charge that paid the invoice: a paid charge the customer's payment covered, ahead of one
     * the merchant accepted.
     *
     * @param  array<array-key, mixed>  $invoice
     */
    private function payingCharge(Order $order, array $invoice): string
    {
        $paid = self::chargesWithStatus($invoice, 'paid');

        foreach ($paid as $charge) {
            if (! $this->wasAccepted($order, $charge, $invoice)) {
                return $charge;
            }
        }

        return $paid[0] ?? '';
    }

    /**
     * Cancel the order of a voided invoice, unless the void is old news: delivered after the invoice was paid, whose
     * order was then held for the merchant, because they accepted the payment or the order's total had changed, or
     * left as it was; or already applied to an order the merchant has since opened again.
     *
     * @param  array<array-key, mixed>  $invoice
     */
    private function voided(Order $order, array $invoice): void
    {
        $code = self::text($invoice['code'] ?? $invoice['id'] ?? null);

        if ($order->hasHandledEvent('amount-mismatch:'.$code) || $order->hasHandledEvent('left-alone:'.$code)) {
            return;
        }

        foreach (is_array($invoice['charges'] ?? null) ? $invoice['charges'] : [] as $charge) {
            if (is_array($charge) && $order->hasHandledEvent('accepted:'.self::text($charge['code'] ?? $charge['id'] ?? null))) {
                return;
            }
        }

        if ($order->hasHandledEvent('void:'.$code)) {
            return;
        }

        $this->cancel($order, __('The VeliraPay invoice was voided and can no longer be paid.', 'velirapay-for-woocommerce'));
        $order->rememberEvent('void:'.$code);
    }

    /**
     * Cancel the order, unless it was paid after all.
     */
    private function cancel(Order $order, string $note): void
    {
        if ($order->isPaid() || $order->status() === 'cancelled') {
            $order->addNote($note);

            return;
        }

        $order->setStatus('cancelled', $note);
    }

    /**
     * Put the order on hold while a payment is confirming or short, keeping the note either way. A paid or cancelled order
     * only gets the note.
     *
     * @param  string  $detectedCharge  The charge a transfer was seen for, when that is why the order is held.
     */
    private function hold(Order $order, string $note, string $detectedCharge = ''): void
    {
        if (self::isSettled($order) || $order->status() === 'cancelled') {
            $order->addNote($note);

            return;
        }

        if ($order->status() === 'on-hold') {
            $order->addNote($note);

            if ($detectedCharge !== '' && ! self::isHeldFor($order, 'detected:'.$detectedCharge) && $this->hasOpenDetection($order)) {
                $order->rememberEvent('detected:'.$detectedCharge);
            }

            // Held for more than a transfer seen on chain, so the order stays held should that transfer never confirm.
            if ($detectedCharge === '' && ! self::isHeldFor($order, 'held')) {
                $order->rememberEvent('held');
            }

            return;
        }

        $order->setStatus('on-hold', $note);

        if ($detectedCharge !== '') {
            $order->rememberEvent('detected:'.$detectedCharge);
        }
    }

    /**
     * Bring a cancelled order whose invoice was paid back on hold rather than mark it paid, as one still waiting for
     * payment would be held. It is held for more than a transfer seen on chain, so it stays held should a transfer it
     * was held for before it was cancelled never confirm.
     */
    private function holdCancelled(Order $order, string $note): void
    {
        $order->setStatus('on-hold', $note);

        if (! $order->hasHandledEvent('held')) {
            $order->rememberEvent('held');
        }
    }

    /**
     * Note a charge that closed unpaid, sending an order held only for a transfer to it back to waiting for payment when
     * that transfer never confirmed: VeliraPay forgets a transfer the chain no longer knows, then closes the charge with
     * nothing paid to it. A charge that closed with a transfer still listed is a late payment, which keeps its hold.
     *
     * @param  array<array-key, mixed>  $charge
     */
    private function chargeClosed(Order $order, string $code, array $charge, string $note): void
    {
        $neverConfirmed = $code !== ''
            && ($charge['transactions'] ?? null) === []
            && $order->status() === 'on-hold'
            && self::isHeldFor($order, 'detected:'.$code)
            && ! self::isHeldFor($order, 'held')
            && ! $this->hasOpenDetection($order);

        if (! $neverConfirmed) {
            $order->addNote($note);

            return;
        }

        $order->setStatus('pending', sprintf(
            /* translators: %s: charge code */
            __('The payment seen on chain for charge %s never confirmed, and the charge has closed, so the order is waiting for payment again: the customer can pay on the invoice page.', 'velirapay-for-woocommerce'),
            $code,
        ));
    }

    /**
     * Get the sentence saying VeliraPay quoted the charge again in the coin the customer sent to its address, which TRX
     * and USDT on Tron share, followed by a space, or an empty string for a charge that was never switched.
     *
     * @param  array<array-key, mixed>  $charge
     */
    private static function switchedCoin(array $charge): string
    {
        $first = is_array($charge['switched_from'] ?? null) ? $charge['switched_from'] : [];
        $firstCoin = self::coin($first['asset'] ?? null);

        if ($firstCoin === '') {
            return '';
        }

        return sprintf(
            /* translators: 1: coin the customer sent, 2: coin the charge was first quoted in, 3: charge code, 4: amount now due, 5: amount first quoted */
            __('The customer sent %1$s instead of %2$s, so VeliraPay quoted charge %3$s again in %1$s: %4$s %1$s due instead of %5$s %2$s.', 'velirapay-for-woocommerce'),
            self::coin($charge['asset'] ?? null),
            $firstCoin,
            self::text($charge['code'] ?? null),
            self::amount($charge['asset_amount'] ?? null),
            self::amount($first['asset_amount'] ?? null),
        ).' ';
    }

    /**
     * Determine if the order was cancelled without being paid, so its invoice being paid brings it back.
     */
    private static function comesBack(Order $order): bool
    {
        return $order->status() === 'cancelled' && ! $order->isPaid();
    }

    /**
     * Put an order still waiting for payment on hold, and only note it on any other, a cancelled one included, or when the
     * news is of a charge that already completed the order or was accepted for it, before the merchant opened it again.
     *
     * @param  string  $charge  The charge the news is of.
     * @param  bool  $detected  Whether the order is held for a transfer seen to that charge.
     */
    private function holdWhileUnpaid(Order $order, string $note, string $charge = '', bool $detected = false): void
    {
        if (in_array($order->status(), self::UNPAID_STATUSES, true) && ! self::wasCompletedBy($order, $charge) && ! $order->hasHandledEvent('accepted:'.$charge)) {
            $this->hold($order, $note, $detected ? $charge : '');

            return;
        }

        $order->addNote($note);
    }

    /**
     * Put the order on hold when the open invoice has an underpaid charge, without repeating the note on each poll.
     *
     * @param  array<array-key, mixed>  $invoice
     */
    private function holdIfUnderpaid(Order $order, array $invoice): void
    {
        $charge = self::chargeWithStatus($invoice, 'underpaid');

        if ($charge === '' || ! in_array($order->status(), self::UNPAID_STATUSES, true)) {
            return;
        }

        // A hold for an unconfirmed transfer must survive that transfer disappearing once a short payment is known.
        if ($order->status() === 'on-hold' && (self::isHeldFor($order, 'held') || ! $this->hasOpenDetection($order))) {
            return;
        }

        $this->hold($order, sprintf(
            /* translators: %s: charge code */
            __('Charge %s is underpaid. Check it in the VeliraPay dashboard.', 'velirapay-for-woocommerce'),
            $charge,
        ));
    }

    /**
     * Determine if the invoice was for what the order comes to now, in the order's currency.
     *
     * @param  array<array-key, mixed>  $invoice
     */
    private static function covers(array $invoice, Order $order): bool
    {
        $amount = WooCommerceOrder::invoiceAmount($invoice['amount'] ?? null);

        return $amount !== ''
            && $amount === WooCommerceOrder::orderAmount($order->total())
            && strtoupper(self::text($invoice['currency'] ?? null)) === strtoupper($order->currency());
    }

    /**
     * Get what the invoice says about how one of its charges became paid: true when the merchant accepted a short or
     * late payment, false when the payment covered it, and null when the invoice does not say, as before VeliraPay did.
     *
     * @param  array<array-key, mixed>  $invoice
     */
    private static function acceptedOn(array $invoice, string $code): ?bool
    {
        foreach (is_array($invoice['charges'] ?? null) ? $invoice['charges'] : [] as $charge) {
            if (is_array($charge) && $code !== '' && self::text($charge['code'] ?? $charge['id'] ?? null) === $code && array_key_exists('accepted_at', $charge)) {
                return self::text($charge['accepted_at']) !== '';
            }
        }

        return null;
    }

    /**
     * Get the code of the invoice's first charge in a status, or an empty string.
     *
     * @param  array<array-key, mixed>  $invoice
     */
    private static function chargeWithStatus(array $invoice, string $status): string
    {
        return self::chargesWithStatus($invoice, $status)[0] ?? '';
    }

    /**
     * Get the codes of the invoice's charges in a status, in the order the invoice lists them.
     *
     * @param  array<array-key, mixed>  $invoice
     * @return list<string>
     */
    private static function chargesWithStatus(array $invoice, string $status): array
    {
        $codes = [];

        foreach (is_array($invoice['charges'] ?? null) ? $invoice['charges'] : [] as $charge) {
            if (is_array($charge) && ($charge['status'] ?? null) === $status) {
                // Webhooks name a charge by "code", the API by "id".
                $codes[] = self::text($charge['code'] ?? $charge['id'] ?? null);
            }
        }

        return $codes;
    }

    /**
     * Get a value as text, for a note.
     */
    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Get how a coin is named in a note, such as "USDT (Tron)" for USDT_TRON, or "BTC".
     */
    private static function coin(mixed $asset): string
    {
        $code = self::text($asset);

        return self::COIN_NAMES[$code] ?? $code;
    }

    /**
     * Get a coin amount as text without the trailing zeros webhooks carry, such as "0.0025" for "0.002500000000000000".
     */
    private static function amount(mixed $value): string
    {
        $amount = self::text($value);

        if (str_contains($amount, '.')) {
            $amount = rtrim(rtrim($amount, '0'), '.');
        }

        return $amount === '' ? '0' : $amount;
    }

    /**
     * Check whether another charge still needs this hold.
     */
    private function hasOpenDetection(Order $order): bool
    {
        $events = array_flip(self::eventsSincePaid($order));

        foreach ($events as $event => $index) {
            if (str_starts_with((string) $event, 'detected:') && ! isset($events['closed-empty:'.substr((string) $event, 9)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if the order is held for what an event or marker says, leaving out what held it before it was last paid.
     */
    private static function isHeldFor(Order $order, string $event): bool
    {
        return in_array($event, self::eventsSincePaid($order), true);
    }

    /**
     * Get the events and markers applied since the order was last paid, or held with its invoice paid: what was seen
     * before says nothing of an order the merchant has opened again since.
     *
     * @return list<string>
     */
    private static function eventsSincePaid(Order $order): array
    {
        $events = $order->handledEvents();

        for ($last = count($events) - 1; $last >= 0; $last--) {
            if (preg_match('/^(?:paid|accepted|amount-mismatch):/', $events[$last]) === 1) {
                return array_slice($events, $last + 1);
            }
        }

        return $events;
    }
}
