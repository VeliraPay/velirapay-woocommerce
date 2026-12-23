<?php

declare(strict_types=1);

namespace VeliraPay\WooCommerce\Orders;

defined('ABSPATH') || exit;

/**
 * What the status mapping needs from a WooCommerce order, so it can be tested without WordPress.
 */
interface Order
{
    /**
     * Get the order's status without the "wc-" prefix, such as "pending" or "on-hold".
     */
    public function status(): string;

    /**
     * Determine if the order has been paid for.
     */
    public function isPaid(): bool;

    /**
     * Get the transaction the order was last paid with, a charge's code or another gateway's own, or an empty string.
     */
    public function transactionId(): string;

    /**
     * Determine if the order is still to be paid through this gateway, rather than another payment method chosen since.
     */
    public function paysThroughGateway(): bool;

    /**
     * Get the mode the order's invoice was made in, "live" or "test", or an empty string for one made before that was kept.
     */
    public function invoiceMode(): string;

    /**
     * Get what the order comes to, such as "49.90".
     */
    public function total(): string;

    /**
     * Get the order's currency code, such as "EUR".
     */
    public function currency(): string;

    /**
     * Record the payment, with the charge that made it as the transaction id, and move the order on.
     */
    public function markPaid(string $transactionId, string $note): void;

    /**
     * Move the order to a status, with a note saying why.
     */
    public function setStatus(string $status, string $note): void;

    /**
     * Add a note for the merchant.
     */
    public function addNote(string $note): void;

    /**
     * Determine if a webhook event was already applied to the order.
     */
    public function hasHandledEvent(string $eventId): bool;

    /**
     * Remember that a webhook event was applied to the order.
     */
    public function rememberEvent(string $eventId): void;

    /**
     * Get the applied events and charge markers.
     *
     * @return list<string>
     */
    public function handledEvents(): array;
}
