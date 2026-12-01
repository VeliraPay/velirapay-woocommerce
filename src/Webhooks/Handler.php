<?php

declare(strict_types=1);

namespace VeliraPay\WooCommerce\Webhooks;

use Closure;
use VeliraPay\WooCommerce\Api\Payload;
use VeliraPay\WooCommerce\Orders\Order;
use VeliraPay\WooCommerce\Orders\OrderRepository;
use VeliraPay\WooCommerce\Orders\StatusSync;

defined('ABSPATH') || exit;

/**
 * Turns a webhook delivery into an order update and the HTTP answer VeliraPay should get.
 */
final class Handler
{
    /**
     * The event of the challenge an endpoint is sent when it is added or moved.
     */
    private const VERIFICATION_EVENT = 'webhook.verification';

    /**
     * Create a new handler.
     *
     * @param  string  $mode  The mode the gateway works in, "live" or "test". A delivery is applied in the mode its order's invoice was made in, a live one whatever the gateway's mode and a test one only while the gateway is in test mode; for an order made before its mode was kept, only in the gateway's mode.
     * @param  array{live: list<string>, test: list<string>}  $secrets  The endpoint secrets deliveries of each mode may be signed with.
     * @param  (Closure(string, string): (array<array-key, mixed>|null))|null  $currentInvoice  Reads an invoice, given its code and mode, as VeliraPay has it now, or null when it cannot be read; without one, no invoice can be read.
     */
    public function __construct(
        private OrderRepository $orders,
        private StatusSync $sync,
        private string $mode,
        private array $secrets,
        private ?Closure $currentInvoice = null,
    ) {}

    /**
     * Handle a delivery and get the status and plain-text body to answer with.
     *
     * @param  string  $payload  The raw request body.
     * @param  string|null  $signatureHeader  The X-VeliraPay-Signature header.
     * @return array{status: int, body: string}
     */
    public function handle(string $payload, ?string $signatureHeader): array
    {
        $signedFor = array_keys(array_filter($this->secrets, static fn (array $secrets): bool => Signature::verify($payload, $signatureHeader, $secrets)));

        if ($signedFor === []) {
            return self::answer(400, 'The signature is missing, invalid or too old.');
        }

        // Only the raw body is signed, so it is checked as it came and sanitized once decoded.
        $delivery = json_decode($payload, true);
        $delivery = is_array($delivery) ? Payload::sanitize($delivery) : null;
        $event = is_array($delivery) ? ($delivery['event'] ?? null) : null;

        if (! is_array($delivery) || ! is_string($event) || $event === '') {
            return self::answer(400, 'The payload is not a webhook delivery.');
        }

        // Sent when the endpoint is added or moved: VeliraPay sends it nothing else until it answers with the challenge.
        if ($event === self::VERIFICATION_EVENT) {
            $challenge = is_array($delivery['data'] ?? null) ? ($delivery['data']['challenge'] ?? null) : null;

            return is_string($challenge) ? self::answer(200, $challenge) : self::answer(400, 'The challenge is missing.');
        }

        if (($delivery['test'] ?? false) === true) {
            return self::answer(200, 'Test delivery received.');
        }

        // A test secret says nothing about a live order, whoever holds it, so the delivery's mode has to be the one its secret is for.
        $mode = $delivery['mode'] ?? null;

        if (! is_string($mode) || ! in_array($mode, $signedFor, true)) {
            return self::answer(400, 'The delivery was signed with the webhook secret of the other mode.');
        }

        $data = is_array($delivery['data'] ?? null) ? $delivery['data'] : [];
        $code = self::invoiceCode($data);

        if ($code === null) {
            return self::answer(200, 'Ignored: the delivery is not about an invoice.');
        }

        $order = $this->orders->findByInvoiceCode($code);
        $superseded = false;

        if ($order === null) {
            $order = $this->orders->findBySupersededInvoiceCode($code);
            $superseded = $order !== null;
        }

        // An order moved to another payment method is no longer this invoice's to complete or cancel: news of it is handled as a replaced invoice's is.
        if ($order !== null && ! $order->paysThroughGateway()) {
            $superseded = true;
        }

        // Acknowledged rather than refused: VeliraPay retries a refusal and switches the endpoint off after repeated ones,
        // and an invoice made outside the store is no error.
        if ($order === null) {
            return self::answer(200, sprintf('Ignored: no order in this store uses invoice %s.', $code));
        }

        // An invoice's code is unique across both modes, so VeliraPay never sends a delivery of the other mode about it.
        if ($order->invoiceMode() !== '' && $order->invoiceMode() !== $mode) {
            return self::answer(200, sprintf('Ignored: invoice %s was made in %s mode.', $code, $order->invoiceMode()));
        }

        $eventId = $delivery['event_id'] ?? $delivery['id'] ?? null;
        $eventId = is_string($eventId) && $eventId !== '' ? $eventId : null;

        // A live order is settled whatever mode the gateway was switched to since, a test one only while it is in test mode, and one made before its mode was kept only in the gateway's mode.
        if ($mode !== $this->mode && ($order->invoiceMode() === '' || $mode === 'test')) {
            if ($order->invoiceMode() !== '' && $event === 'invoice.paid' && ! $superseded && ! $order->isPaid() && ($eventId === null || ! $order->hasHandledEvent($eventId))) {
                $this->noteTestPaymentInLiveMode($order, $code);
            }

            return self::answer(200, sprintf('Ignored: the gateway is in %s mode.', $this->mode));
        }

        if ($eventId !== null && $order->hasHandledEvent($eventId)) {
            return self::answer(200, 'Already handled.');
        }

        // A delivery stored before VeliraPay said how a charge became paid cannot tell an accepted short payment from a
        // full one, so the invoice of an order it could complete is read as it is now. While it cannot be read the order is left as it is and the delivery
        // refused, so VeliraPay sends it again later rather than the order being fulfilled on a guess.
        if ($event === 'invoice.paid' && ! $superseded && ! self::saysHowItWasPaid($data['invoice'] ?? null)) {
            $current = $this->currentInvoice === null ? null : ($this->currentInvoice)($code, $mode);

            if ($current === null || ($current['status'] ?? null) !== 'paid') {
                return self::answer(503, sprintf('Invoice %s could not be read to see how it was paid. Send the delivery again later.', $code));
            }

            $data['invoice'] = $current;
        }

        if ($superseded) {
            $this->sync->applySupersededEvent($order, $event, $data);
        } else {
            $this->sync->applyEvent($order, $event, $data);
        }

        if ($eventId !== null) {
            $order->rememberEvent($eventId);
        }

        return self::answer(200, sprintf($superseded ? 'Handled %s for invoice %s, which the order has replaced.' : 'Handled %s for invoice %s.', $event, $code));
    }

    /**
     * Note once that a test order's invoice was paid after the gateway went back to live mode, which never fulfils it.
     * The event itself is not remembered, so the delivery is still applied if it is sent again once the gateway is in test mode.
     */
    private function noteTestPaymentInLiveMode(Order $order, string $code): void
    {
        $marker = 'test-paid-in-live-mode:'.$code;

        if ($order->hasHandledEvent($marker)) {
            return;
        }

        $order->addNote(sprintf(
            /* translators: %s: invoice code */
            __('VeliraPay reports that test invoice %s was paid, but the store is in live mode now, so this order was not marked paid.', 'velirapay-for-woocommerce'),
            $code,
        ));
        $order->rememberEvent($marker);
    }

    /**
     * Determine if an invoice names, for every charge that paid it, whether the merchant accepted the payment.
     */
    private static function saysHowItWasPaid(mixed $invoice): bool
    {
        foreach (is_array($invoice) && is_array($invoice['charges'] ?? null) ? $invoice['charges'] : [] as $charge) {
            if (is_array($charge) && ($charge['status'] ?? null) === 'paid' && ! array_key_exists('accepted_at', $charge)) {
                return false;
            }
        }

        return is_array($invoice);
    }

    /**
     * Get the code of the invoice the delivery is about: the invoice itself, or the one its charge pays.
     *
     * @param  array<array-key, mixed>  $data
     */
    private static function invoiceCode(array $data): ?string
    {
        $invoice = $data['invoice'] ?? null;

        if (! is_array($invoice) && is_array($data['charge'] ?? null)) {
            $invoice = $data['charge']['invoice'] ?? null;
        }

        $code = is_array($invoice) ? ($invoice['code'] ?? null) : null;

        return is_string($code) && $code !== '' ? $code : null;
    }

    /**
     * Shape an answer.
     *
     * @return array{status: int, body: string}
     */
    private static function answer(int $status, string $body): array
    {
        return ['status' => $status, 'body' => $body];
    }
}
