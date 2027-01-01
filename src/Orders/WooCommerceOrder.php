<?php

declare(strict_types=1);

namespace VeliraPay\WooCommerce\Orders;

use Automattic\WooCommerce\Caches\OrderCache;
use VeliraPay\WooCommerce\Gateway;
use WC_Meta_Data;
use WC_Order;

defined('ABSPATH') || exit;

/**
 * A WooCommerce order, with the invoice and the webhook events it saw kept in its meta.
 */
final class WooCommerceOrder implements Order
{
    /**
     * The meta key holding the code of the invoice created for the order.
     */
    public const INVOICE_CODE_META = '_velirapay_invoice_code';

    /**
     * The meta key holding the codes of the invoices the order used before, one row each.
     */
    public const SUPERSEDED_INVOICE_CODE_META = '_velirapay_superseded_invoice_code';

    /**
     * The meta key holding the hosted page of that invoice.
     */
    public const INVOICE_URL_META = '_velirapay_invoice_url';

    /**
     * The meta key holding the mode that invoice was made in: "live" or "test".
     */
    public const INVOICE_MODE_META = '_velirapay_invoice_mode';

    /**
     * The meta key holding a hash of the customer details that invoice was made out to: name, email and billing details.
     */
    public const INVOICE_CUSTOMER_META = '_velirapay_invoice_customer';

    /**
     * The meta key holding the order's request to create an invoice whose answer never came back: its idempotency key, the
     * mode it was sent in, when it was first and last sent, the invoice it replaces and its exact body, encoded so that no
     * store changes a byte of it.
     */
    public const INVOICE_ATTEMPT_META = '_velirapay_invoice_attempt';

    /**
     * The meta key holding how many requests to create an invoice the order has made, so each gets an idempotency key of its own.
     */
    public const INVOICE_ATTEMPTS_META = '_velirapay_invoice_attempts';

    /**
     * The meta key holding the ids of the webhook events applied to the order.
     */
    public const EVENTS_META = '_velirapay_events';

    /**
     * What the marker of a paid invoice the order replaced starts with, before its code: what was remembered earlier is
     * not about the order's invoice.
     */
    public const PAID_INVOICE_REPLACED = 'paid-invoice-replaced:';

    /**
     * How many event ids are kept for deduplication.
     */
    private const EVENTS_KEPT = 100;

    /**
     * Wrap an order.
     */
    public function __construct(private WC_Order $order) {}

    /**
     * Read a fiat amount in exact cents, or return an empty string for an invalid invoice total.
     */
    public static function invoiceAmount(mixed $value): string
    {
        if (! is_numeric($value) || preg_match('/^(\d+)(?:\.(\d{1,2})0*)?$/D', (string) $value, $parts) !== 1) {
            return '';
        }

        $whole = ltrim($parts[1], '0');

        return ($whole === '' ? '0' : $whole).'.'.str_pad($parts[2] ?? '', 2, '0');
    }

    /**
     * Let WooCommerce round a store total only when it has fractions of a cent.
     */
    public static function orderAmount(string $total): string
    {
        $amount = self::invoiceAmount($total);

        return $amount === '' && is_numeric($total) ? wc_format_decimal($total, 2) : $amount;
    }

    /**
     * Get the code of the invoice created for an order, or an empty string.
     */
    public static function invoiceCodeOf(WC_Order $order): string
    {
        $code = $order->get_meta(self::INVOICE_CODE_META);

        return is_string($code) ? $code : '';
    }

    /**
     * Get the codes of the invoices an order used before, oldest first.
     *
     * @return list<string>
     */
    public static function supersededInvoiceCodesOf(WC_Order $order): array
    {
        $codes = [];
        $rows = $order->get_meta(self::SUPERSEDED_INVOICE_CODE_META, false);

        foreach (is_array($rows) ? $rows : [] as $row) {
            $code = $row instanceof WC_Meta_Data ? $row->value : null;

            if (is_string($code) && $code !== '' && ! in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * Remember the invoice created for an order, which settles the request that made it.
     *
     * @param  array<string, mixed>  $invoice
     */
    public static function rememberInvoice(WC_Order $order, array $invoice, string $mode = '', string $customer = ''): void
    {
        $previous = self::invoiceCodeOf($order);
        $code = is_scalar($invoice['id'] ?? null) ? (string) $invoice['id'] : '';

        // Kept so a payment that still reaches the old invoice is matched to the order rather than ignored.
        if ($previous !== '' && $previous !== $code && ! in_array($previous, self::supersededInvoiceCodesOf($order), true)) {
            $order->add_meta_data(self::SUPERSEDED_INVOICE_CODE_META, $previous);
        }

        $order->update_meta_data(self::INVOICE_CODE_META, $code);
        $order->update_meta_data(self::INVOICE_URL_META, is_scalar($invoice['hosted_url'] ?? null) ? (string) $invoice['hosted_url'] : '');

        // The mode it was made in, whose key is the one that can void it, whatever mode the store is switched to later.
        if ($mode !== '') {
            $order->update_meta_data(self::INVOICE_MODE_META, $mode);
        }

        // Who it was made out to, so a customer who corrects their details before paying gets an invoice that carries them.
        if ($customer !== '') {
            $order->update_meta_data(self::INVOICE_CUSTOMER_META, $customer);
        }

        $order->delete_meta_data(self::INVOICE_ATTEMPT_META);
        $order->save();
    }

    /**
     * Record a new request to create the order's invoice before it is sent, so that one whose answer never comes back
     * can be sent again exactly as it was, under its own idempotency key.
     *
     * @param  string  $body  The request's JSON, byte for byte.
     * @return array{key: string, mode: string, time: int, sent: int, replaced: string, body: string}
     */
    public static function startInvoiceAttempt(WC_Order $order, string $mode, string $replaced, string $body): array
    {
        $made = $order->get_meta(self::INVOICE_ATTEMPTS_META);
        $number = (is_numeric($made) ? (int) $made : 0) + 1;
        $attempt = ['key' => sprintf('woocommerce-order-%d-%s-%d', $order->get_id(), $order->get_order_key(), $number), 'mode' => $mode, 'time' => time(), 'sent' => time(), 'replaced' => $replaced];

        $order->update_meta_data(self::INVOICE_ATTEMPTS_META, (string) $number);
        $order->update_meta_data(self::INVOICE_ATTEMPT_META, [...$attempt, 'body' => bin2hex($body)]);
        $order->save();

        return [...$attempt, 'body' => $body];
    }

    /**
     * Note that the order's unanswered request to create an invoice is being sent again now, so its invoice is not looked
     * up while it may still be running.
     */
    public static function markInvoiceAttemptSent(WC_Order $order): void
    {
        $attempt = $order->get_meta(self::INVOICE_ATTEMPT_META);

        if (is_array($attempt)) {
            $order->update_meta_data(self::INVOICE_ATTEMPT_META, [...$attempt, 'sent' => time()]);
            $order->save();
        }
    }

    /**
     * Get the order's request to create an invoice whose answer never came back, with its body decoded, or null.
     *
     * @return array{key: string, mode: string, time: int, sent: int, replaced: string, body: string}|null
     */
    public static function invoiceAttemptOf(WC_Order $order): ?array
    {
        $attempt = $order->get_meta(self::INVOICE_ATTEMPT_META);

        if (! is_array($attempt)) {
            return null;
        }

        $key = $attempt['key'] ?? null;
        $mode = $attempt['mode'] ?? null;
        $time = $attempt['time'] ?? null;
        $sent = $attempt['sent'] ?? null;
        $replaced = $attempt['replaced'] ?? null;
        $body = is_string($attempt['body'] ?? null) && preg_match('/^(?:[0-9a-f]{2})*$/', $attempt['body']) === 1 ? hex2bin($attempt['body']) : false;

        if (! is_string($key) || $key === '' || ! in_array($mode, ['live', 'test'], true) || ! is_numeric($time) || ! is_numeric($sent) || ! is_string($replaced) || $body === false) {
            return null;
        }

        return ['key' => $key, 'mode' => $mode, 'time' => (int) $time, 'sent' => (int) $sent, 'replaced' => $replaced, 'body' => $body];
    }

    /**
     * Forget the order's unanswered request to create an invoice, once what it made is known, or when the order's
     * personal data, which its body carries, is removed.
     */
    public static function forgetInvoiceAttempt(WC_Order $order): void
    {
        $order->delete_meta_data(self::INVOICE_ATTEMPT_META);
        $order->save();
    }

    /**
     * Get the hash of the customer details the order's invoice was made out to, or an empty string for one made before it was kept.
     */
    public static function invoiceCustomerOf(WC_Order $order): string
    {
        $customer = $order->get_meta(self::INVOICE_CUSTOMER_META);

        return is_string($customer) ? $customer : '';
    }

    /**
     * Get the mode the order's invoice was made in, "live" or "test", or an empty string for one made before that was kept.
     */
    public static function invoiceModeOf(WC_Order $order): string
    {
        $mode = $order->get_meta(self::INVOICE_MODE_META);

        return in_array($mode, ['live', 'test'], true) ? $mode : '';
    }

    /**
     * Set the order's invoice aside as one it replaced, before it is voided or replaced: news of its void is then not
     * taken for the order's own, and polling leaves the order alone until a new invoice is remembered.
     *
     * @param  string  $mode  The mode it was made in, kept for an invoice the order never remembered, whose news is only applied in that mode, or an empty string.
     * @param  string  $customer  The customer hash to keep if a recovered invoice could not be voided.
     */
    public static function setInvoiceAside(WC_Order $order, string $code, string $mode = '', string $customer = ''): void
    {
        if (! in_array($code, self::supersededInvoiceCodesOf($order), true)) {
            $order->add_meta_data(self::SUPERSEDED_INVOICE_CODE_META, $code);
        }

        if ($mode !== '') {
            $order->update_meta_data(self::INVOICE_MODE_META, $mode);
        }

        if ($customer !== '') {
            $order->update_meta_data(self::INVOICE_CUSTOMER_META, $customer);
        }

        $order->delete_meta_data(self::INVOICE_CODE_META);
        $order->delete_meta_data(self::INVOICE_URL_META);
        $order->save();
    }

    /**
     * Make an invoice set aside the order's own again, after it could not be voided and so stays payable.
     */
    public static function restoreInvoice(WC_Order $order, string $code, string $url): void
    {
        $order->delete_meta_data_value(self::SUPERSEDED_INVOICE_CODE_META, $code);
        $order->update_meta_data(self::INVOICE_CODE_META, $code);
        $order->update_meta_data(self::INVOICE_URL_META, $url);
        $order->save();
    }

    /**
     * Read an order again as the store has it now, past what this request keeps of it, since another request may have
     * changed it meanwhile, or get it as it is when it can no longer be read.
     */
    public static function current(WC_Order $order): WC_Order
    {
        // Orders kept as posts are cached as those, and orders in tables of their own by WooCommerce.
        clean_post_cache($order->get_id());

        if (class_exists(OrderCache::class)) {
            wc_get_container()->get(OrderCache::class)->remove($order->get_id());
        }

        $current = wc_get_order($order->get_id());

        if (! $current instanceof WC_Order) {
            return $order;
        }

        $current->read_meta_data(true);

        return $current;
    }

    /**
     * {@inheritDoc}
     */
    public function status(): string
    {
        return $this->order->get_status();
    }

    /**
     * {@inheritDoc}
     */
    public function paysThroughGateway(): bool
    {
        return $this->order->get_payment_method() === Gateway::ID;
    }

    /**
     * {@inheritDoc}
     */
    public function invoiceMode(): string
    {
        return self::invoiceModeOf($this->order);
    }

    /**
     * {@inheritDoc}
     */
    public function isPaid(): bool
    {
        return $this->order->is_paid() || $this->order->get_date_paid() !== null || $this->order->has_status('refunded');
    }

    /**
     * {@inheritDoc}
     */
    public function transactionId(): string
    {
        return (string) $this->order->get_transaction_id();
    }

    /**
     * {@inheritDoc}
     */
    public function total(): string
    {
        return (string) $this->order->get_total();
    }

    /**
     * {@inheritDoc}
     */
    public function currency(): string
    {
        return $this->order->get_currency();
    }

    /**
     * {@inheritDoc}
     */
    public function markPaid(string $transactionId, string $note): void
    {
        $completed = $this->order->payment_complete($transactionId);
        $saved = self::current($this->order);

        // WooCommerce answers true though the store refused the save, which only reading the order again shows: by its
        // payment date, or by its transaction where it keeps the date of an earlier payment.
        if (! $completed || ($this->order->get_date_paid() !== null && $saved->get_date_paid() === null)
            || $saved->get_transaction_id() !== $this->order->get_transaction_id()) {
            throw new \RuntimeException('WooCommerce could not complete the payment.');
        }

        $this->order->add_order_note($note);
    }

    /**
     * {@inheritDoc}
     */
    public function setStatus(string $status, string $note): void
    {
        if (! $this->order->update_status($status, $note)) {
            throw new \RuntimeException('WooCommerce could not update the order status.');
        }
    }

    /**
     * {@inheritDoc}
     */
    public function addNote(string $note): void
    {
        if (! $this->order->add_order_note($note)) {
            throw new \RuntimeException('WooCommerce could not add the order note.');
        }
    }

    /**
     * {@inheritDoc}
     */
    public function hasHandledEvent(string $eventId): bool
    {
        return in_array($eventId, $this->handledEvents(), true);
    }

    /**
     * {@inheritDoc}
     */
    public function rememberEvent(string $eventId): void
    {
        $events = [...$this->handledEvents(), $eventId];

        $this->order->update_meta_data(self::EVENTS_META, array_slice($events, -self::EVENTS_KEPT));
        $this->order->save();
    }

    /**
     * Get the ids of the webhook events applied so far.
     *
     * @return list<string>
     */
    public function handledEvents(): array
    {
        $events = $this->order->get_meta(self::EVENTS_META);

        return is_array($events) ? array_values(array_filter($events, 'is_string')) : [];
    }
}
