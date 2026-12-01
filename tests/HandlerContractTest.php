<?php

declare(strict_types=1);

namespace VeliraPay\WooCommerce\Tests;

use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VeliraPay\WooCommerce\Orders\StatusSync;
use VeliraPay\WooCommerce\Tests\Support\FakeOrder;
use VeliraPay\WooCommerce\Tests\Support\FakeOrders;
use VeliraPay\WooCommerce\Webhooks\Handler;
use VeliraPay\WooCommerce\Webhooks\Signature;

/**
 * The deliveries VeliraPay sends today, as the server's contract corpus holds them in Fixtures/contract, about an invoice of 207.00 USD paid by charge charge000001.
 */
final class HandlerContractTest extends TestCase
{
    private const SECRET = 'whsec_live_2b7Qf9LkXw3NcR8vT1mZ5pYs0HdJ4gUe6AoKiVbE';

    /**
     * @return iterable<string, array{string}>
     */
    public static function deliveries(): iterable
    {
        foreach (glob(__DIR__.'/Fixtures/contract/webhook_*.json') ?: [] as $path) {
            yield basename($path, '.json') => [basename($path, '.json')];
        }
    }

    #[DataProvider('deliveries')]
    public function test_every_delivery_is_answered_and_applied_once_to_its_order(string $name): void
    {
        $order = self::order();
        $payload = self::payload($name);
        $delivery = self::decoded($payload);

        $response = self::handler($order)->handle($payload, Signature::header($payload, self::SECRET));

        $this->assertSame(200, $response['status']);
        $this->assertSame(match (true) {
            $delivery['event'] === 'webhook.verification' => 'Xq7Lm2Vt9Rb4Nc8Wd1Kf6Hs3Jp5Gz0Ya2Ue7Io4x',
            isset($delivery['test']) => 'Test delivery received.',
            default => sprintf('Handled %s for invoice invoice00001.', $delivery['event']),
        }, $response['body']);

        if (isset($delivery['event_id'])) {
            $this->assertContains($delivery['event_id'], $order->events);
            $this->assertSame('Already handled.', self::handler($order)->handle($payload, Signature::header($payload, self::SECRET))['body']);
        }
    }

    public function test_an_invoice_paid_by_accepting_a_payment_holds_its_order(): void
    {
        $order = self::order();
        $payload = self::payload('webhook_invoice_paid');

        self::handler($order)->handle($payload, Signature::header($payload, self::SECRET));

        $this->assertSame('on-hold', $order->status);
        $this->assertNull($order->transactionId);
        $this->assertStringContainsString('was paid by accepting a short or late payment on charge charge000001', implode("\n", $order->notes));
    }

    public function test_an_invoice_its_payment_covered_marks_its_order_paid(): void
    {
        $order = self::order();
        $payload = str_replace('"accepted_at": "2026-11-20T12:00:00.000000Z"', '"accepted_at": null', self::payload('webhook_invoice_paid'), $replaced);
        $this->assertSame(1, $replaced);

        self::handler($order)->handle($payload, Signature::header($payload, self::SECRET));

        $this->assertSame('processing', $order->status);
        $this->assertSame('charge000001', $order->transactionId);
    }

    public function test_a_payment_seen_on_chain_holds_its_order(): void
    {
        $order = self::order();
        $payload = self::payload('webhook_charge_payment_detected');

        self::handler($order)->handle($payload, Signature::header($payload, self::SECRET));

        $this->assertSame('on-hold', $order->status);
    }

    /**
     * An order of 207.00 USD paid through the gateway with the corpus's live invoice.
     */
    private static function order(): FakeOrder
    {
        return new FakeOrder('pending', '207.00', 'USD');
    }

    /**
     * A live handler that finds the order by the corpus's invoice and never has to read the invoice again, since every current delivery says how its charges were paid.
     */
    private static function handler(FakeOrder $order): Handler
    {
        return new Handler(new FakeOrders(['invoice00001' => $order]), new StatusSync, 'live', ['live' => [self::SECRET], 'test' => []], fn (string $code): array => throw new LogicException('A current delivery never has its invoice read again.'));
    }

    /**
     * Read a delivery of the corpus as it is on disk.
     */
    private static function payload(string $name): string
    {
        return (string) file_get_contents(__DIR__."/Fixtures/contract/{$name}.json");
    }

    /**
     * Decode what a delivery says about itself.
     *
     * @return array{event: string, event_id?: string, test?: bool}
     */
    private static function decoded(string $payload): array
    {
        /** @var array{event: string, event_id?: string, test?: bool} */
        return json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
    }
}
