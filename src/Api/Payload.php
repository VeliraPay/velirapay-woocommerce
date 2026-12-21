<?php

declare(strict_types=1);

namespace VeliraPay\WooCommerce\Api;

defined('ABSPATH') || exit;

/**
 * Sanitizes what VeliraPay sends, an API answer or a webhook delivery, as soon as it is decoded, before any of it reaches
 * an order note, the order's meta or a redirect.
 */
final class Payload
{
    /**
     * A paid invoice must identify the paying charge. A webhook must also say whether it was accepted by hand.
     */
    public static function hasPaymentDetails(mixed $invoice, bool $requireAcceptance = false): bool
    {
        if (! is_array($invoice) || ($invoice['status'] ?? null) !== 'paid' || ! is_array($invoice['charges'] ?? null)) {
            return false;
        }

        $paid = false;
        foreach ($invoice['charges'] as $charge) {
            if (! is_array($charge) || ($charge['status'] ?? null) !== 'paid') {
                continue;
            }

            $code = $charge['code'] ?? $charge['id'] ?? null;
            if (! is_string($code) || $code === '' || ($requireAcceptance && ! array_key_exists('accepted_at', $charge))) {
                return false;
            }

            $paid = true;
        }

        return $paid;
    }

    /**
     * Sanitize a decoded object: every string becomes plain text, one under a key ending in "_url" an http or https URL
     * (or nothing), and numbers, booleans and null are left as they are, so an amount or a flag means what it did.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    public static function sanitize(array $payload): array
    {
        $sanitized = [];

        foreach ($payload as $key => $value) {
            $sanitized[$key] = match (true) {
                $value instanceof \stdClass => self::sanitize((array) $value),
                is_array($value) => self::sanitize($value),
                is_string($value) && is_string($key) && str_ends_with($key, '_url') => esc_url_raw($value, ['https', 'http']),
                is_string($value) => sanitize_text_field($value),
                default => $value,
            };
        }

        return $sanitized;
    }
}
