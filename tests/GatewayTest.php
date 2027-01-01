<?php

declare(strict_types=1);

namespace VeliraPay\WooCommerce\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use VeliraPay\WooCommerce\Blocks\PaymentMethod;
use VeliraPay\WooCommerce\Gateway;
use VeliraPay\WooCommerce\Orders\StatusSync;
use VeliraPay\WooCommerce\Orders\WooCommerceOrder;
use VeliraPay\WooCommerce\Orders\WooCommerceOrders;
use VeliraPay\WooCommerce\Plugin;
use VeliraPay\WooCommerce\Webhooks\Handler;
use VeliraPay\WooCommerce\Webhooks\Signature;
use WC_Cart;
use WC_Order;
use WP_User;

final class GatewayTest extends TestCase
{
    private const SECRET = 'whsec_live_2b7Qf9LkXw3NcR8vT1mZ5pYs0HdJ4gUe6AoKiVbE';

    /**
     * The method, URL and timeout of each request the HTTP double answered.
     *
     * @var list<array{mixed, string, mixed}>
     */
    private array $requests = [];

    /**
     * The method and path, and the idempotency key, of each request the routing HTTP double answered.
     *
     * @var list<array{string, string|null}>
     */
    private array $sent = [];

    public function test_an_invoice_inaccessible_to_the_current_key_stops_checkout_without_replacing_it(): void
    {
        $order = new WC_Order(1042);
        $order->update_meta_data(WooCommerceOrder::INVOICE_CODE_META, 'liveinvoice12');
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $requests = [];
        $GLOBALS['velirapay_test_http'] = static function (string $url, array $args) use (&$requests): array {
            $headers = is_array($args['headers'] ?? null) ? $args['headers'] : [];
            $requests[] = [$args['method'], $url, $headers['Authorization'] ?? null];

            return ['status' => 404, 'body' => '{"message":"No such object."}'];
        };
        $gateway = (new ReflectionClass(Gateway::class))->newInstanceWithoutConstructor();
        $gateway->settings = ['testmode' => 'yes', 'test_api_key' => 'vp_test_example'];

        $result = $gateway->process_payment(1042);

        $this->assertSame(['result' => 'failure'], $result);
        $this->assertSame([['GET', 'https://api.velirapay.com/v1/invoices/liveinvoice12', 'Bearer vp_test_example']], $requests);
        $this->assertSame('liveinvoice12', WooCommerceOrder::invoiceCodeOf($order));
    }

    public function test_checkout_keeps_the_cents_of_a_large_order_total(): void
    {
        $order = new WC_Order(1042);
        $order->set_total('1234567890123456.01');

        $this->assertSame('1234567890123456.01', $this->createdInvoiceBody($order)['amount']);
    }

    public function test_checkout_reuses_an_invoice_whose_amount_is_written_with_one_decimal_place(): void
    {
        $order = new WC_Order(1042);
        $order->update_meta_data(WooCommerceOrder::INVOICE_CODE_META, 'liveinvoice12');
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $this->route(['GET invoices/liveinvoice12' => [200, self::invoiceJson('liveinvoice12', 'open', '49.9')]]);

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/liveinvoice12'], $this->gateway()->process_payment(1042));
        $this->assertSame([['GET invoices/liveinvoice12', null]], $this->sent);
    }

    public function test_an_open_invoice_matching_the_order_is_reused(): void
    {
        $order = new WC_Order(1042);
        $order->update_meta_data(WooCommerceOrder::INVOICE_CODE_META, 'liveinvoice12');
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $GLOBALS['velirapay_test_http'] = static fn (): array => [
            'status' => 200,
            'body' => '{"data":{"id":"liveinvoice12","status":"open","amount":"49.90","currency":"EUR","hosted_url":"https://velirapay.com/i/liveinvoice12"}}',
        ];
        $gateway = (new ReflectionClass(Gateway::class))->newInstanceWithoutConstructor();
        $gateway->settings = ['live_api_key' => 'vp_live_example'];

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/liveinvoice12'], $gateway->process_payment(1042));
    }

    public function test_reusing_an_underpaid_invoice_holds_the_order_once_even_if_the_webhook_was_missed(): void
    {
        $order = new WC_Order(1042);
        $order->update_meta_data(WooCommerceOrder::INVOICE_CODE_META, 'liveinvoice12');
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $this->route([
            'GET invoices/liveinvoice12' => [200, '{"data":{"id":"liveinvoice12","status":"open","amount":"49.90","currency":"EUR","hosted_url":"https://velirapay.com/i/liveinvoice12","charges":[{"id":"charge1042","status":"underpaid"}]}}'],
        ]);
        $gateway = $this->gateway();

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/liveinvoice12'], $gateway->process_payment(1042));
        $this->assertSame('on-hold', $order->get_status());
        $this->assertSame('success', $gateway->process_payment(1042)['result']);
        $this->assertSame(['Charge charge1042 is underpaid. Check it in the VeliraPay dashboard.'], array_column(wc_get_order_notes(['order_id' => 1042]), 'content'));
    }

    /**
     * Ways a paid invoice was applied to its order before the merchant opened it again: what the charge says of its
     * acceptance, the invoice's total, and whether the order kept what was applied, as one completed before that was kept did not.
     *
     * @return iterable<string, array{string|null, string, bool}>
     */
    public static function appliedInvoices(): iterable
    {
        yield 'completed by it' => [null, '49.90', true];
        yield 'completed by it before its charge was remembered' => [null, '49.90', false];
        yield 'held for an accepted payment' => ['2026-12-28T10:00:00.000000Z', '49.90', true];
        yield 'held for another total' => [null, '39.90', true];
    }

    #[DataProvider('appliedInvoices')]
    public function test_an_order_opened_again_after_its_invoice_was_paid_gets_a_new_invoice(?string $acceptedAt, string $amount, bool $remembered): void
    {
        $paid = self::paidInvoiceJson('oldinvoice12', 'charge1042', $amount, $acceptedAt);

        foreach (['pending', 'failed'] as $status) {
            foreach (['49.90', '64.90'] as $total) {
                $this->sent = [];
                $order = $this->orderWithInvoice();
                $this->route([
                    'GET invoices/oldinvoice12' => [200, $paid],
                    'POST invoices' => [201, self::invoiceJson('newinvoice34', 'open', $total)],
                ]);
                $gateway = $this->gateway();

                $gateway->process_payment(1042);
                $this->assertSame($acceptedAt === null && $amount === '49.90' ? 'processing' : 'on-hold', $order->get_status());

                if (! $remembered) {
                    $order->delete_meta_data(WooCommerceOrder::EVENTS_META);
                }

                $order->set_total($total);
                $order->set_status($status);

                $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/newinvoice34'], $gateway->process_payment(1042));
                $this->assertSame('newinvoice34', WooCommerceOrder::invoiceCodeOf($order));
                $this->assertSame(['oldinvoice12'], WooCommerceOrder::supersededInvoiceCodesOf($order));
                $this->assertSame($status, $order->get_status());

                $this->deliver('invoice.paid', ['invoice' => ['code' => 'newinvoice34', 'number' => 'INV-0043', 'status' => 'paid', 'amount' => $total, 'currency' => 'EUR', 'charges' => [['code' => 'charge1043', 'status' => 'paid', 'accepted_at' => null]]]]);

                $this->assertSame('processing', $order->get_status());
                $this->assertSame('charge1043', $order->get_transaction_id());
            }
        }
    }

    /**
     * WooCommerce can fail to save a completion, by saying so or only by the order reading back as it was, also when what
     * was applied before no longer says what the invoice does now.
     */
    public function test_an_order_whose_completion_could_not_be_saved_never_gets_a_second_invoice(): void
    {
        $refusing = static fn (): WC_Order => new class(1042) extends WC_Order
        {
            public function payment_complete(mixed $transactionId = ''): bool
            {
                return false;
            }
        };
        $forgetting = static fn (): WC_Order => new class(1042) extends WC_Order
        {
            public function payment_complete(mixed $transactionId = ''): bool
            {
                $GLOBALS['velirapay_test_orders'] = [1042 => clone $this];

                return parent::payment_complete((string) $transactionId);
            }
        };

        foreach ([$refusing, $forgetting] as $store) {
            foreach ([[], ['amount-mismatch:oldinvoice12'], ['accepted:charge1042']] as $events) {
                $this->sent = [];
                $order = $this->orderWithInvoice($store());
                $order->update_meta_data(WooCommerceOrder::EVENTS_META, $events);
                $this->route(['GET invoices/oldinvoice12' => [200, self::paidInvoiceJson('oldinvoice12', 'charge1042')]]);

                $result = $this->gateway()->process_payment(1042);

                $this->assertSame(['result' => 'success', 'redirect' => $this->gateway()->get_return_url($order)], $result);
                $this->assertSame([['GET invoices/oldinvoice12', null]], $this->sent);
            }
        }
    }

    /**
     * An order opened again after a payment by card keeps its date, and a store that loses the completion can still keep
     * what is remembered on the order after it.
     */
    public function test_an_order_opened_again_whose_completion_could_not_be_saved_never_gets_a_second_invoice(): void
    {
        $stored = $this->orderWithInvoice();
        $stored->payment_complete('ch_card');
        $stored->set_status('pending');
        $order = new class(1042, $stored) extends WC_Order
        {
            public function __construct(int $id, private WC_Order $stored)
            {
                parent::__construct($id);
                parent::payment_complete('ch_card');
                $this->set_status('pending');
                $this->update_meta_data(WooCommerceOrder::INVOICE_CODE_META, 'oldinvoice12');
            }

            public function payment_complete(mixed $transactionId = ''): bool
            {
                $GLOBALS['velirapay_test_orders'] = [1042 => $this->stored];

                return parent::payment_complete((string) $transactionId);
            }

            public function save(): int
            {
                $this->stored->update_meta_data(WooCommerceOrder::EVENTS_META, (new WooCommerceOrder($this))->handledEvents());

                return parent::save();
            }
        };
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $this->route(['GET invoices/oldinvoice12' => [200, self::paidInvoiceJson('oldinvoice12', 'charge1042')]]);

        $this->assertSame('success', $this->gateway()->process_payment(1042)['result']);
        $this->assertSame([['GET invoices/oldinvoice12', null]], $this->sent);
        $this->assertSame('pending', $stored->get_status());

        $this->assertSame('success', $this->gateway()->process_payment(1042)['result']);
        $this->assertSame('processing', $stored->get_status());
        $this->assertSame('charge1042', $stored->get_transaction_id());
    }

    public function test_a_replacement_whose_creation_fails_leaves_no_voided_invoice_current_for_its_void_to_cancel_the_order(): void
    {
        $order = $this->orderWithOutdatedInvoice();
        $this->route([
            'GET invoices/oldinvoice12' => [200, self::invoiceJson('oldinvoice12', 'open', '49.90')],
            'POST invoices/oldinvoice12/void' => [200, self::invoiceJson('oldinvoice12', 'void', '49.90')],
            'POST invoices' => [500, '{"message":"Server Error"}'],
        ]);

        $this->assertSame(['result' => 'failure'], $this->gateway()->process_payment(1042));
        $this->assertSame('', WooCommerceOrder::invoiceCodeOf($order));
        $this->assertSame(['oldinvoice12'], WooCommerceOrder::supersededInvoiceCodesOf($order));

        // The void's own webhook, and the hourly poll, no longer take the voided invoice for the order's.
        $this->deliver('invoice.voided', ['invoice' => ['code' => 'oldinvoice12', 'number' => 'INV-0041', 'status' => 'void']]);
        Plugin::syncPendingOrders();

        $this->assertSame('pending', $order->get_status());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableCheckoutInvoices(): iterable
    {
        yield 'different amount' => [self::invoiceJson('newinvoice34', 'open', '49.89')];
        yield 'different currency' => [str_replace('EUR', 'USD', self::invoiceJson('newinvoice34', 'open', '49.90'))];
        yield 'already void' => [self::invoiceJson('newinvoice34', 'void', '49.90')];
        yield 'missing total' => ['{"data":{"id":"newinvoice34","status":"open","hosted_url":"https://velirapay.com/i/newinvoice34"}}'];
    }

    #[DataProvider('unusableCheckoutInvoices')]
    public function test_checkout_does_not_redirect_to_an_invoice_that_does_not_match_its_request(string $response): void
    {
        $order = new WC_Order(1042);
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $this->route(['POST invoices' => [201, $response]]);

        $this->assertSame(['result' => 'failure'], $this->gateway()->process_payment(1042));
        $this->assertSame('', WooCommerceOrder::invoiceCodeOf($order));
        $this->assertNotNull(WooCommerceOrder::invoiceAttemptOf($order));
    }

    public function test_an_incomplete_creation_reply_preserves_the_request_and_its_key_for_the_next_checkout(): void
    {
        $order = new WC_Order(1042);
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $this->route(['POST invoices' => [201, '{"data":{"id":"newinvoice34","status":"open"}}']]);

        $this->assertSame(['result' => 'failure'], $this->gateway()->process_payment(1042));
        $this->assertSame('', WooCommerceOrder::invoiceCodeOf($order));
        $this->assertNotNull(WooCommerceOrder::invoiceAttemptOf($order));

        $this->route([
            'POST invoices' => [201, self::invoiceJson('newinvoice34', 'open', '49.90')],
            'GET invoices/newinvoice34' => [200, self::invoiceJson('newinvoice34', 'open', '49.90')],
        ]);

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/newinvoice34'], $this->gateway()->process_payment(1042));
        $this->assertSame($this->sent[0], $this->sent[1]);
        $this->assertNull(WooCommerceOrder::invoiceAttemptOf($order));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function incompleteInvoices(): iterable
    {
        yield 'no status' => ['{"data":{"id":"oldinvoice12"}}'];
        yield 'no checkout link' => ['{"data":{"id":"oldinvoice12","status":"open","amount":"64.90","currency":"EUR"}}'];
        yield 'no amount' => ['{"data":{"id":"oldinvoice12","status":"open","currency":"EUR","hosted_url":"https://velirapay.com/i/oldinvoice12"}}'];
        yield 'no currency' => ['{"data":{"id":"oldinvoice12","status":"open","amount":"64.90","hosted_url":"https://velirapay.com/i/oldinvoice12"}}'];
    }

    #[DataProvider('incompleteInvoices')]
    public function test_an_incomplete_invoice_cannot_finish_checkout_or_be_replaced(string $reply): void
    {
        $order = $this->orderWithOutdatedInvoice();
        $this->route(['GET invoices/oldinvoice12' => [200, $reply]]);

        $this->assertSame(['result' => 'failure'], $this->gateway()->process_payment(1042));
        $this->assertSame('oldinvoice12', WooCommerceOrder::invoiceCodeOf($order));
        $this->assertSame(['GET invoices/oldinvoice12'], array_column($this->sent, 0));
    }

    public function test_an_unconfirmed_void_cannot_create_a_second_invoice(): void
    {
        $order = $this->orderWithOutdatedInvoice();
        $this->route([
            'GET invoices/oldinvoice12' => [200, self::invoiceJson('oldinvoice12', 'open', '49.90')],
            'POST invoices/oldinvoice12/void' => [200, self::invoiceJson('oldinvoice12', 'open', '49.90')],
            'POST invoices' => [201, self::invoiceJson('newinvoice34', 'open', '64.90')],
        ]);

        $this->assertSame(['result' => 'failure'], $this->gateway()->process_payment(1042));
        $this->assertSame('oldinvoice12', WooCommerceOrder::invoiceCodeOf($order));
        $this->assertCount(2, $this->sent);
    }

    public function test_the_attempt_after_a_failed_replacement_uses_the_same_idempotency_key(): void
    {
        $order = $this->orderWithOutdatedInvoice();
        $this->route([
            'GET invoices/oldinvoice12' => [200, self::invoiceJson('oldinvoice12', 'open', '49.90')],
            'POST invoices/oldinvoice12/void' => [200, self::invoiceJson('oldinvoice12', 'void', '49.90')],
            'POST invoices' => [500, '{"message":"Server Error"}'],
        ]);
        $this->gateway()->process_payment(1042);
        $this->route([
            'POST invoices' => [201, self::invoiceJson('newinvoice34', 'open', '64.90')],
            'GET invoices/newinvoice34' => [200, self::invoiceJson('newinvoice34', 'open', '64.90')],
        ]);

        $result = $this->gateway()->process_payment(1042);

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/newinvoice34'], $result);
        $this->assertSame('newinvoice34', WooCommerceOrder::invoiceCodeOf($order));
        $this->assertSame(['oldinvoice12'], WooCommerceOrder::supersededInvoiceCodesOf($order));
        $creations = array_values(array_filter($this->sent, static fn (array $request): bool => $request[0] === 'POST invoices'));
        $this->assertCount(2, $creations);
        $this->assertNotNull($creations[0][1]);
        $this->assertSame($creations[0][1], $creations[1][1]);
    }

    /**
     * Answer as VeliraPay does once a first request made the order's invoice and its answer was lost: every later request under that key is told the outcome is unknown, and one under another key makes a second invoice.
     *
     * @param  int  $held  How many invoices that fit the order VeliraPay lists: the one the lost request made, none, or more.
     * @param  int  $listing  The status the list of invoices answers with.
     * @param  bool  $paid  Whether the invoice the lost request made was paid before the customer tried again.
     */
    private function loseTheFirstAnswer(int $held = 1, int $listing = 200, bool $paid = false): void
    {
        $made = null;
        $firstKey = null;

        $GLOBALS['velirapay_test_http'] = function (string $url, array $args) use (&$made, &$firstKey, $held, $listing, $paid): array {
            $route = (is_string($args['method'] ?? null) ? $args['method'] : '').' '.substr($url, strlen('https://api.velirapay.com/v1/'));
            $headers = is_array($args['headers'] ?? null) ? $args['headers'] : [];
            $key = is_string($headers['Idempotency-Key'] ?? null) ? $headers['Idempotency-Key'] : null;
            $this->sent[] = [str_starts_with($route, 'GET invoices?') ? 'GET invoices?' : $route, $key];
            $asked = is_string($args['body'] ?? null) ? (array) json_decode($args['body'], true) : [];
            $invoice = fn (string $code): array => [...$asked, 'id' => $code, 'number' => 'INV-'.$code, 'status' => 'open', 'hosted_url' => 'https://velirapay.com/i/'.$code, 'charges' => []];

            if ($route === 'POST invoices' && $made === null) {
                $firstKey = $key;
                $made = [...$invoice('firstinvoice1'), ...($paid ? ['status' => 'paid', 'charges' => [['id' => 'charge000001', 'status' => 'paid', 'accepted_at' => null, 'paid_at' => '2026-11-27T10:00:00Z']]] : [])];

                return ['status' => 500, 'body' => '{"message":"Server Error"}'];
            }

            return match (true) {
                $route === 'POST invoices' && $key !== $firstKey => ['status' => 201, 'body' => (string) json_encode(['data' => $invoice('secondinvoice')])],
                $route === 'POST invoices' => ['status' => 409, 'body' => '{"message":"A request with this Idempotency-Key was started and its answer was lost.","code":"idempotency_outcome_unknown"}'],
                str_starts_with($route, 'GET invoices?') => ['status' => $listing, 'body' => (string) json_encode([
                    'data' => $made === null ? [] : array_slice([$made, [...$made, 'id' => 'otherinvoice']], 0, $held),
                ])],
                $route === 'GET invoices/firstinvoice1' => ['status' => 200, 'body' => (string) json_encode(['data' => $made])],
                default => ['status' => 404, 'body' => '{"message":"No such object."}'],
            };
        };
    }

    /**
     * An invoice made by a request whose answer was lost and paid before the customer tried again is the order's: no second invoice asks them to pay twice, and the order is paid.
     */
    public function test_an_invoice_whose_answer_was_lost_and_that_was_paid_since_is_not_made_again(): void
    {
        $order = new WC_Order(1042);
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $this->loseTheFirstAnswer(paid: true);

        $attempts = array_map(fn (int $attempt): array => $this->gateway()->process_payment(1042), [1, 2]);

        $this->assertSame(['result' => 'failure'], $attempts[0]);
        $this->assertSame('success', $attempts[1]['result']);
        $this->assertSame('firstinvoice1', WooCommerceOrder::invoiceCodeOf($order));
        $this->assertTrue($order->is_paid());
        $this->assertSame(['woocommerce-order-1042-wc_order_example-1'], array_values(array_unique(array_column(array_filter($this->sent, static fn (array $request): bool => $request[0] === 'POST invoices'), 1))));
    }

    /**
     * An invoice made by a request whose answer was lost is found again and becomes the order's, however often the customer tries: VeliraPay never holds two.
     */
    public function test_an_invoice_made_by_a_request_whose_answer_was_lost_is_found_rather_than_made_again(): void
    {
        $order = new WC_Order(1042);
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $this->loseTheFirstAnswer();

        $attempts = array_map(fn (int $attempt): array => $this->gateway()->process_payment(1042), [1, 2, 3]);
        $found = ['result' => 'success', 'redirect' => 'https://velirapay.com/i/firstinvoice1'];

        $this->assertSame([['result' => 'failure'], $found, $found], $attempts);

        $this->assertSame('firstinvoice1', WooCommerceOrder::invoiceCodeOf($order));
        $keys = array_column(array_filter($this->sent, static fn (array $request): bool => $request[0] === 'POST invoices'), 1);
        $this->assertSame(['woocommerce-order-1042-wc_order_example-1', 'woocommerce-order-1042-wc_order_example-1'], $keys);
    }

    /**
     * Only once VeliraPay holds no invoice for the order does the checkout go on under a second key, the same one every time.
     */
    public function test_a_key_whose_request_made_no_invoice_gives_way_to_a_second_key(): void
    {
        $order = new WC_Order(1042);
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $this->loseTheFirstAnswer(held: 0);

        $this->gateway()->process_payment(1042);

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/secondinvoice'], $this->gateway()->process_payment(1042));
        $this->assertSame('secondinvoice', WooCommerceOrder::invoiceCodeOf($order));
        $keys = array_column(array_filter($this->sent, static fn (array $request): bool => $request[0] === 'POST invoices'), 1);
        $this->assertSame(['woocommerce-order-1042-wc_order_example-1', 'woocommerce-order-1042-wc_order_example-1', 'woocommerce-order-1042-wc_order_example-2'], $keys);
    }

    /**
     * Ways the invoice an earlier request may have made cannot be told.
     *
     * @return iterable<string, array{int, int}>
     */
    public static function untellableInvoices(): iterable
    {
        yield 'the open invoices cannot be read' => [1, 503];
        yield 'more than one fits the order' => [2, 200];
    }

    /**
     * While the invoice an earlier request may have made cannot be told, nothing is created: the order stays pending with a note.
     */
    #[DataProvider('untellableInvoices')]
    public function test_nothing_is_created_while_an_earlier_invoice_cannot_be_told(int $held, int $listing): void
    {
        $order = new WC_Order(1042);
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $this->loseTheFirstAnswer($held, $listing);

        $this->gateway()->process_payment(1042);

        $this->assertSame(['result' => 'failure'], $this->gateway()->process_payment(1042));
        $this->assertSame('', WooCommerceOrder::invoiceCodeOf($order));
        $this->assertSame('pending', $order->get_status());
        $this->assertNotContains('woocommerce-order-1042-wc_order_example-2', array_column($this->sent, 1));
    }

    /**
     * Ways VeliraPay can refuse to void an outdated invoice.
     *
     * @return iterable<string, array{int, array{result: string, redirect?: string}}>
     */
    public static function refusedVoids(): iterable
    {
        yield 'a payment is on its way' => [409, ['result' => 'success', 'redirect' => 'https://velirapay.com/i/oldinvoice12']];
        yield 'VeliraPay cannot be reached' => [503, ['result' => 'failure']];
    }

    /**
     * @param  array{result: string, redirect?: string}  $result
     */
    #[DataProvider('refusedVoids')]
    public function test_an_outdated_invoice_that_could_not_be_voided_stays_the_orders_own(int $status, array $result): void
    {
        $order = $this->orderWithOutdatedInvoice();
        $this->route([
            'GET invoices/oldinvoice12' => [200, self::invoiceJson('oldinvoice12', 'open', '49.90')],
            'POST invoices/oldinvoice12/void' => [$status, '{"message":"Only open invoices without a payment on its way can be voided."}'],
        ]);

        $this->assertSame($result, $this->gateway()->process_payment(1042));
        $this->assertSame('oldinvoice12', WooCommerceOrder::invoiceCodeOf($order));
        $this->assertSame('https://velirapay.com/i/oldinvoice12', $order->get_meta(WooCommerceOrder::INVOICE_URL_META));
        $this->assertSame([], WooCommerceOrder::supersededInvoiceCodesOf($order));
        $this->assertNotContains('POST invoices', array_column($this->sent, 0));
    }

    /**
     * A 409 can also mean the invoice closed after checkout first read it.
     *
     * @return iterable<string, array{int, string, string, string, string}>
     */
    public static function invoicesAfterVoidConflict(): iterable
    {
        yield 'voided elsewhere' => [200, self::invoiceJson('oldinvoice12', 'void', '49.90'), 'newinvoice34', 'pending', 'https://velirapay.com/i/newinvoice34'];
        yield 'underpaid before the void' => [200, '{"data":{"id":"oldinvoice12","status":"open","amount":"49.90","currency":"EUR","hosted_url":"https://velirapay.com/i/oldinvoice12","charges":[{"id":"charge1042","status":"underpaid"}]}}', 'oldinvoice12', 'on-hold', 'https://velirapay.com/i/oldinvoice12'];
        yield 'paid before the void' => [200, '{"data":{"id":"oldinvoice12","number":"INV-0042","status":"paid","amount":"49.90","currency":"EUR","charges":[{"id":"charge1042","status":"paid","accepted_at":null}]}}', 'oldinvoice12', 'on-hold', 'https://store.example/checkout/order-received/1042/?key=wc_order_example'];
        yield 'status unavailable' => [503, '{"message":"Service unavailable."}', 'oldinvoice12', 'pending', ''];
    }

    /**
     * Settle the updated state before replacing an invoice or redirecting the customer to it.
     */
    #[DataProvider('invoicesAfterVoidConflict')]
    public function test_checkout_rechecks_an_outdated_invoice_after_a_409(int $status, string $body, string $code, string $orderStatus, string $redirect): void
    {
        $order = $this->orderWithOutdatedInvoice();
        $this->route([
            'GET invoices/oldinvoice12' => fn (): array => count($this->sent) === 1
                ? [200, self::invoiceJson('oldinvoice12', 'open', '49.90')]
                : [$status, $body],
            'POST invoices/oldinvoice12/void' => [409, '{"message":"Only open invoices without a payment on its way can be voided."}'],
            'POST invoices' => [201, self::invoiceJson('newinvoice34', 'open', '64.90')],
        ]);

        $result = $this->gateway()->process_payment(1042);

        $this->assertSame($redirect === '' ? ['result' => 'failure'] : ['result' => 'success', 'redirect' => $redirect], $result);
        $this->assertSame($orderStatus, $order->get_status());
        $this->assertSame($code, WooCommerceOrder::invoiceCodeOf($order));
        $this->assertSame($code === 'oldinvoice12' ? [] : ['oldinvoice12'], WooCommerceOrder::supersededInvoiceCodesOf($order));
        $this->assertSame($code === 'newinvoice34', in_array('POST invoices', array_column($this->sent, 0), true));
    }

    /**
     * Fields whose refusal the customer can act on, and how VeliraPay words it.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function refusalsTheCustomerCanFix(): iterable
    {
        yield 'an email that cannot receive mail' => ['customer_email', 'Mail cannot be delivered to this address. Check how it is spelled.'];
        yield 'an amount under the lowest price' => ['amount', 'Enter at least €0.50.'];
    }

    public function test_the_invoice_offers_the_way_back_to_the_order_and_its_checkout_page(): void
    {
        $this->assertSame(
            [
                'success_url' => 'https://store.example/checkout/order-received/1042/?key=wc_order_example',
                'cancel_url' => 'https://store.example/checkout/order-pay/1042/?pay_for_order=true&key=wc_order_example',
            ],
            array_intersect_key($this->createdInvoiceBody(), ['success_url' => true, 'cancel_url' => true]),
        );
    }

    /**
     * Store addresses VeliraPay refuses as a way back.
     *
     * @return iterable<string, array{string}>
     */
    public static function addressesVeliraPayRefuses(): iterable
    {
        yield 'plain http' => ['http://store.example'];
        yield 'localhost' => ['https://localhost:8443'];
        yield 'a local name' => ['https://store.local'];
        yield 'an IP address' => ['https://203.0.113.7'];
        yield 'a host name without a dot' => ['https://intranet'];
    }

    #[DataProvider('addressesVeliraPayRefuses')]
    public function test_a_store_address_velirapay_would_refuse_is_left_out_rather_than_failing_checkout(string $home): void
    {
        $GLOBALS['velirapay_test_home'] = $home;

        $body = $this->createdInvoiceBody();

        $this->assertArrayNotHasKey('success_url', $body);
        $this->assertArrayNotHasKey('cancel_url', $body);
    }

    #[DataProvider('refusalsTheCustomerCanFix')]
    public function test_a_refusal_the_customer_can_fix_is_shown_at_checkout(string $field, string $message): void
    {
        $order = new WC_Order(1042);
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $this->route(['POST invoices' => [422, (string) json_encode(['message' => $message, 'errors' => [$field => [$message], 'memo' => ['Too long <b>memo</b>.']]])]]);

        $this->assertSame(['result' => 'failure'], $this->gateway()->process_payment(1042));
        $this->assertSame(['Crypto payment: '.esc_html($message)], array_column(wc_get_notices('error'), 'notice'));
        $this->assertSame(['VeliraPay could not create an invoice: '.$message], array_column(wc_get_order_notes(['order_id' => 1042]), 'content'));
    }

    /**
     * Refusals and failures the customer cannot act on.
     *
     * @return iterable<string, array{int, string}>
     */
    public static function otherFailures(): iterable
    {
        yield 'another field' => [422, '{"message":"The selected currency is invalid.","errors":{"currency":["The selected currency is invalid."]}}'];
        yield 'a refused key' => [403, '{"message":"This API key does not have the invoices:write permission."}'];
        yield 'a server error' => [500, '{"message":"Server Error"}'];
    }

    #[DataProvider('otherFailures')]
    public function test_any_other_failure_shows_the_general_notice(int $status, string $body): void
    {
        $GLOBALS['velirapay_test_orders'] = [1042 => new WC_Order(1042)];
        $this->route(['POST invoices' => [$status, $body]]);

        $this->assertSame(['result' => 'failure'], $this->gateway()->process_payment(1042));
        $this->assertSame(['The crypto payment could not be started. Please try again or choose another payment method.'], array_column(wc_get_notices('error'), 'notice'));
    }

    public function test_the_invoice_carries_the_orders_billing_company_address_and_vat_number(): void
    {
        $order = new WC_Order(1042);
        $order->set_billing_company(' Acme GmbH ');
        $order->set_billing_address_1('Unter den Linden 1');
        $order->set_billing_city('Berlin');
        $order->set_billing_postcode('10117');
        $order->set_billing_country('de');
        $order->update_meta_data('_billing_vat_number', 'DE123456789');

        $body = $this->createdInvoiceBody($order);

        $this->assertSame('Acme GmbH', $body['customer_business_name']);
        $this->assertSame('DE123456789', $body['customer_tax_id']);
        $this->assertSame(['line1' => 'Unter den Linden 1', 'city' => 'Berlin', 'postal_code' => '10117', 'country' => 'DE'], $body['customer_address']);
    }

    public function test_an_address_without_a_country_is_left_out_and_a_filter_can_give_the_vat_number(): void
    {
        $order = new WC_Order(1042);
        $order->set_billing_address_1('Unter den Linden 1');
        $order->set_billing_city('Berlin');
        $GLOBALS['velirapay_test_filters'] = [
            'velirapay_customer_tax_id' => static fn (string $taxId, WC_Order $paid): string => $paid->get_id() === 1042 ? 'ATU12345678' : $taxId,
        ];

        $body = $this->createdInvoiceBody($order);

        $this->assertArrayNotHasKey('customer_address', $body);
        $this->assertArrayNotHasKey('customer_business_name', $body);
        $this->assertSame('ATU12345678', $body['customer_tax_id']);
    }

    /**
     * States as WooCommerce keeps them, and as the invoice gives them.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function billingStates(): iterable
    {
        yield 'a code with a digit' => ['TR', 'TR34', 'İstanbul'];
        yield 'a code starting with the country' => ['DE', 'DE-BE', 'Berlin'];
        yield 'one in lower case, its name with an entity' => ['MA', 'maxyz', 'Côte d’Azur'];
        yield 'a plain code' => ['US', 'CA', 'CA'];
        yield 'a code WooCommerce does not know' => ['TR', 'TR99', 'TR99'];
        yield 'a country WooCommerce keeps no states of' => ['FR', 'Zone 3', 'Zone 3'];
    }

    #[DataProvider('billingStates')]
    public function test_a_state_kept_under_woocommerces_own_code_goes_by_its_name(string $country, string $state, string $sent): void
    {
        $GLOBALS['velirapay_test_states'] = [
            'TR' => ['TR34' => 'İstanbul'],
            'DE' => ['DE-BE' => 'Berlin'],
            'MA' => ['maxyz' => 'Côte d&rsquo;Azur'],
            'US' => ['CA' => 'California'],
        ];
        $order = new WC_Order(1042);
        $order->set_billing_country($country);
        $order->set_billing_state($state);

        $this->assertSame(['state' => $sent, 'country' => $country], $this->createdInvoiceBody($order)['customer_address']);
    }

    /**
     * WooCommerce names its states in the language of the page, which says nothing of who the invoice is made out to.
     */
    public function test_an_open_invoice_is_reused_when_the_state_is_named_in_another_language(): void
    {
        $GLOBALS['velirapay_test_states'] = ['DE' => ['DE-BY' => 'Bayern']];
        $order = new WC_Order(1042);
        $order->set_billing_country('DE');
        $order->set_billing_state('DE-BY');
        $this->createdInvoiceBody($order);
        $GLOBALS['velirapay_test_states'] = ['DE' => ['DE-BY' => 'Bavaria']];
        $this->route(['GET invoices/newinvoice34' => [200, self::invoiceJson('newinvoice34', 'open', '49.90')]]);

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/newinvoice34'], $this->gateway()->process_payment(1042));
        $this->assertSame([['GET invoices/newinvoice34', null]], $this->sent);
    }

    /**
     * What VeliraPay refuses in each request, the billing details the last one carries, and what the order says was left out.
     *
     * @return iterable<string, array{list<list<string>>, list<string>, list<string>}>
     */
    public static function refusedBillingDetails(): iterable
    {
        yield 'the VAT number' => [[['customer_tax_id']], ['customer_business_name', 'customer_address'], ['VAT number']];
        yield 'the company' => [[['customer_business_name']], ['customer_tax_id', 'customer_address'], ['company']];
        yield 'a part of the address' => [[['customer_address.postal_code']], ['customer_business_name', 'customer_tax_id'], ['billing address']];
        yield 'the VAT number, then the address' => [[['customer_tax_id'], ['customer_address.state']], [], ['VAT number', 'company, billing address']];
        yield 'every detail' => [[['customer_business_name', 'customer_tax_id', 'customer_address']], [], ['company, VAT number, billing address']];
    }

    /**
     * @param  list<list<string>>  $refusals
     * @param  list<string>  $kept
     * @param  list<string>  $leftOut
     */
    #[DataProvider('refusedBillingDetails')]
    public function test_only_the_billing_details_velirapay_refuses_are_left_out(array $refusals, array $kept, array $leftOut): void
    {
        $order = new WC_Order(1042);
        $order->set_billing_company('Acme GmbH');
        $order->set_billing_postcode('10115');
        $order->set_billing_country('DE');
        $order->update_meta_data('_billing_vat_number', 'DE12345');
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $sent = [];
        $GLOBALS['velirapay_test_http'] = static function (string $url, array $args) use (&$sent, $refusals): array {
            $refused = $refusals[count($sent)] ?? null;
            $sent[] = self::sentRequest($args);

            return $refused !== null
                ? ['status' => 422, 'body' => (string) json_encode(['message' => 'Refused.', 'errors' => array_fill_keys($refused, ['Refused.'])])]
                : ['status' => 201, 'body' => self::invoiceJson('newinvoice34', 'open', '49.90')];
        };

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/newinvoice34'], $this->gateway()->process_payment(1042));
        $this->assertCount(count($refusals) + 1, $sent);

        $last = $sent[count($refusals)]['body'];
        $this->assertSame($kept, array_values(array_intersect(['customer_business_name', 'customer_tax_id', 'customer_address'], array_keys($last))));
        $this->assertSame(
            array_map(static fn (string $fields): string => "VeliraPay did not take some of the billing details, so the invoice was made without these ({$fields}): Refused.", $leftOut),
            array_slice(array_column(wc_get_order_notes(['order_id' => 1042]), 'content'), 0, -1),
        );
    }

    public function test_billing_details_velirapay_refuses_are_left_out_rather_than_failing_checkout(): void
    {
        $order = new WC_Order(1042);
        $order->set_billing_company('Acme GmbH');
        $order->set_billing_postcode('1011');
        $order->set_billing_country('DE');
        $order->update_meta_data('_billing_vat_number', '12/345/67890');
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $sent = [];
        $GLOBALS['velirapay_test_http'] = static function (string $url, array $args) use (&$sent): array {
            $request = self::sentRequest($args);
            $sent[] = $request;

            return array_key_exists('customer_tax_id', $request['body'])
                ? ['status' => 422, 'body' => (string) json_encode(['message' => 'This is not a VAT number used in Germany.', 'errors' => ['customer_tax_id' => ['This is not a VAT number used in Germany.'], 'customer_address.postal_code' => ['This is not a postal code used in Germany.']]])]
                : ['status' => 201, 'body' => self::invoiceJson('newinvoice34', 'open', '49.90')];
        };

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/newinvoice34'], $this->gateway()->process_payment(1042));
        $this->assertCount(2, $sent);
        $this->assertSame('Acme GmbH', $sent[1]['body']['customer_business_name'] ?? null);
        $this->assertArrayNotHasKey('customer_tax_id', $sent[1]['body']);
        $this->assertArrayNotHasKey('customer_address', $sent[1]['body']);
        $this->assertNotSame($sent[0]['key'], $sent[1]['key']);
        $this->assertContains('VeliraPay did not take some of the billing details, so the invoice was made without these (VAT number, billing address): This is not a VAT number used in Germany.', array_column(wc_get_order_notes(['order_id' => 1042]), 'content'));
    }

    public function test_the_first_request_for_an_orders_invoice_carries_its_first_attempts_key(): void
    {
        $GLOBALS['velirapay_test_orders'] = [1042 => new WC_Order(1042)];
        $sent = ['body' => [], 'key' => null];
        $GLOBALS['velirapay_test_http'] = static function (string $url, array $args) use (&$sent): array {
            $sent = self::sentRequest($args);

            return ['status' => 201, 'body' => self::invoiceJson('newinvoice34', 'open', '49.90')];
        };

        $this->gateway()->process_payment(1042);

        // Numbered rather than worked out from the details, so a retry with corrected details still asks under the same key.
        $this->assertSame('woocommerce-order-1042-wc_order_example-1', $sent['key']);
    }

    /**
     * A customer who goes back from the invoice page and corrects their email and company is sent to an invoice made out
     * to them, the first one voided, since VeliraPay sends the receipt to the invoice's email and prints its company.
     */
    public function test_a_retry_with_corrected_customer_details_replaces_the_open_invoice(): void
    {
        $order = new WC_Order(1042);
        $order->set_billing_email('grace@exmaple.com');
        $order->set_billing_company('Acme Gmbh');
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $bodies = [];
        $GLOBALS['velirapay_test_http'] = static function (string $url, array $args) use (&$bodies): array {
            $route = (is_string($args['method'] ?? null) ? $args['method'] : '').' '.substr($url, strlen('https://api.velirapay.com/v1/'));

            if ($route === 'POST invoices') {
                $bodies[] = self::sentRequest($args)['body'];

                return ['status' => 201, 'body' => self::invoiceJson(count($bodies) === 1 ? 'oldinvoice12' : 'newinvoice34', 'open', '49.90')];
            }

            return match ($route) {
                'GET invoices/oldinvoice12' => ['status' => 200, 'body' => self::invoiceJson('oldinvoice12', 'open', '49.90')],
                'POST invoices/oldinvoice12/void' => ['status' => 200, 'body' => self::invoiceJson('oldinvoice12', 'void', '49.90')],
                default => ['status' => 404, 'body' => '{"message":"No such object."}'],
            };
        };

        $this->gateway()->process_payment(1042);

        // Unchanged, a retry is sent back to the invoice the order has.
        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/oldinvoice12'], $this->gateway()->process_payment(1042));
        $this->assertCount(1, $bodies);

        $order->set_billing_email('grace@example.com');
        $order->set_billing_company('Acme GmbH');

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/newinvoice34'], $this->gateway()->process_payment(1042));
        $this->assertSame(['grace@example.com', 'Acme GmbH'], [$bodies[1]['customer_email'] ?? null, $bodies[1]['customer_business_name'] ?? null]);
        $this->assertSame('newinvoice34', WooCommerceOrder::invoiceCodeOf($order));
        $this->assertSame(['oldinvoice12'], WooCommerceOrder::supersededInvoiceCodesOf($order));
    }

    /**
     * An invoice with a payment on its way cannot be voided, so it is kept, made out as it was, and the order says why.
     */
    public function test_an_invoice_being_paid_is_kept_when_the_customer_corrects_their_details(): void
    {
        $order = new WC_Order(1042);
        $order->update_meta_data(WooCommerceOrder::INVOICE_CODE_META, 'oldinvoice12');
        $order->update_meta_data(WooCommerceOrder::INVOICE_CUSTOMER_META, 'made out to someone else');
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $this->route([
            'GET invoices/oldinvoice12' => [200, self::invoiceJson('oldinvoice12', 'open', '49.90')],
            'POST invoices/oldinvoice12/void' => [409, '{"message":"Only open invoices without a payment on its way can be voided."}'],
        ]);

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/oldinvoice12'], $this->gateway()->process_payment(1042));
        $this->assertSame('oldinvoice12', WooCommerceOrder::invoiceCodeOf($order));
        $this->assertNotContains('POST invoices', array_column($this->sent, 0));
        $this->assertSame(['The customer\'s details on the order changed, but VeliraPay invoice oldinvoice12 already has a payment on its way, so it was kept with the details it was made out to.'], array_column(wc_get_order_notes(['order_id' => 1042]), 'content'));
    }

    /**
     * Read the body and idempotency key of a request the HTTP double was given.
     *
     * @param  array<array-key, mixed>  $args
     * @return array{body: array<array-key, mixed>, key: string|null}
     */
    private static function sentRequest(array $args): array
    {
        $body = is_string($args['body'] ?? null) ? json_decode($args['body'], true) : null;
        $headers = is_array($args['headers'] ?? null) ? $args['headers'] : [];
        $key = $headers['Idempotency-Key'] ?? null;

        return ['body' => is_array($body) ? $body : [], 'key' => is_string($key) ? $key : null];
    }

    public function test_a_name_only_order_creates_an_invoice_without_requesting_email(): void
    {
        $order = new WC_Order(1042);
        $order->set_billing_email('');

        $body = $this->createdInvoiceBody($order);

        $this->assertSame('Grace Hopper', $body['customer_name']);
        $this->assertArrayNotHasKey('customer_email', $body);
        $this->assertFalse($body['send_email']);
    }

    public function test_missing_billing_details_leave_an_outdated_invoice_in_place_until_the_order_can_be_paid(): void
    {
        $order = new class(1042) extends WC_Order
        {
            public function get_formatted_billing_full_name(): string
            {
                return '';
            }
        };
        $order->set_billing_email('');
        $order->update_meta_data(WooCommerceOrder::INVOICE_CODE_META, 'oldinvoice12');
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $this->route([
            'GET invoices/oldinvoice12' => [200, self::invoiceJson('oldinvoice12', 'open', '59.90')],
            'POST invoices/oldinvoice12/void' => [200, self::invoiceJson('oldinvoice12', 'void', '59.90')],
            'POST invoices' => [201, self::invoiceJson('newinvoice34', 'open', '49.90')],
        ]);

        $this->assertSame(['result' => 'failure'], $this->gateway()->process_payment(1042));
        $this->assertSame(['GET invoices/oldinvoice12'], array_column($this->sent, 0));
        $this->assertSame('oldinvoice12', WooCommerceOrder::invoiceCodeOf($order));
        $this->assertSame(['Crypto payment: please enter your billing name or email address to pay.'], array_column(wc_get_notices('error'), 'notice'));

        $order->set_billing_email('grace@example.com');
        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/newinvoice34'], $this->gateway()->process_payment(1042));
        $this->assertSame('newinvoice34', WooCommerceOrder::invoiceCodeOf($order));
    }

    public function test_an_order_without_an_email_uses_its_customers_account_email(): void
    {
        $order = new WC_Order(1042);
        $order->set_billing_email('');
        $order->set_customer_id(7);
        $user = new WP_User;
        $user->user_email = 'ada@example.com';
        $GLOBALS['velirapay_test_users'] = [7 => $user];
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $bodies = [];
        $GLOBALS['velirapay_test_http'] = static function (string $url, array $args) use (&$bodies): array {
            $bodies[] = $args['body'] ?? null;

            return ['status' => 201, 'body' => self::invoiceJson('newinvoice34', 'open', '49.90')];
        };

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/newinvoice34'], $this->gateway()->process_payment(1042));
        $this->assertCount(1, $bodies);
        $this->assertIsString($bodies[0]);
        $this->assertStringContainsString('"customer_email":"ada@example.com"', $bodies[0]);
    }

    public function test_a_new_key_is_checked_with_velirapay_when_it_is_saved_and_saved_even_when_refused(): void
    {
        $gateway = $this->gateway();
        $gateway->form_fields = ['live_api_key' => ['title' => 'Live API key']];
        $this->route([
            'GET account' => [200, '{"data":{"id":"acct_1"}}'],
            'GET invoices?per_page=1' => [403, '{"message":"This API key does not have the invoices:read permission."}'],
        ]);

        $this->assertSame('vp_live_restricted', $gateway->validate_live_api_key_field('live_api_key', 'vp_live_restricted'));
        $this->assertSame(['GET account', 'GET invoices?per_page=1'], array_column($this->sent, 0));
        $this->assertSame(['VeliraPay refused the Live API key: This API key does not have the invoices:read permission. It was saved anyway; check it under Developers → API keys in the VeliraPay dashboard.'], $GLOBALS['velirapay_test_settings_errors'] ?? null);
    }

    public function test_a_revoked_key_is_reported_when_it_is_saved(): void
    {
        $gateway = $this->gateway();
        $gateway->form_fields = ['test_api_key' => ['title' => 'Test API key']];
        $this->route(['GET account' => [401, '{"message":"Invalid API key. Pass a live or test key as a bearer token."}']]);

        $gateway->validate_test_api_key_field('test_api_key', 'vp_test_revoked');

        $this->assertSame(['GET account'], array_column($this->sent, 0));
        $this->assertSame(['VeliraPay refused the Test API key: Invalid API key. Pass a live or test key as a bearer token. It was saved anyway; check it under Developers → API keys in the VeliraPay dashboard.'], $GLOBALS['velirapay_test_settings_errors'] ?? null);
    }

    public function test_a_key_is_not_checked_when_it_is_unchanged_or_velirapay_cannot_be_reached(): void
    {
        $gateway = $this->gateway();
        $this->route(['GET account' => [503, '{"message":"Service Unavailable"}']]);

        $gateway->validate_live_api_key_field('live_api_key', 'vp_live_example');
        $this->assertSame([], $this->sent);

        $gateway->validate_live_api_key_field('live_api_key', 'vp_live_other');
        $this->assertSame(['GET account'], array_column($this->sent, 0));
        $this->assertArrayNotHasKey('velirapay_test_settings_errors', $GLOBALS);
    }

    public function test_the_webhook_url_is_always_https(): void
    {
        $GLOBALS['velirapay_test_home'] = 'http://store.example';

        $this->assertSame('https://store.example/wc-api/velirapay/', $this->gateway()->webhookUrl());
    }

    public function test_the_settings_warn_a_site_not_served_over_https(): void
    {
        $gateway = $this->gateway();

        $GLOBALS['velirapay_test_home'] = 'http://store.example';
        $insecure = $gateway->generate_velirapay_webhook_url_html('webhook_url', ['title' => 'Webhook URL']);
        $GLOBALS['velirapay_test_home'] = 'https://store.example';
        $secure = $gateway->generate_velirapay_webhook_url_html('webhook_url', ['title' => 'Webhook URL']);

        $this->assertStringContainsString('value="https://store.example/wc-api/velirapay/"', $insecure);
        $this->assertStringContainsString('VeliraPay only sends webhooks to https:// addresses on port 443', $insecure);
        $this->assertStringNotContainsString('VeliraPay only sends webhooks to https:// addresses on port 443', $secure);
    }

    public function test_the_setup_instructions_include_both_events_that_can_release_a_hold(): void
    {
        $instructions = $this->gateway()->generate_velirapay_webhook_url_html('webhook_url', ['title' => 'Webhook URL']);

        $this->assertStringContainsString('charge.expired', $instructions);
        $this->assertStringContainsString('charge.canceled', $instructions);
    }

    public function test_the_method_is_not_offered_below_the_lowest_price_of_the_currency(): void
    {
        $this->answerAssets([['id' => 'BTC', 'accepted' => true, 'minimum_price' => '0.50']]);
        $gateway = $this->gateway();

        $this->assertFalse($this->availableFor($gateway, '0.49'));
        $this->assertTrue($this->availableFor($gateway, '0.50'));

        $GLOBALS['velirapay_test_currency'] = 'TRY';
        $this->answerAssets([['id' => 'BTC', 'accepted' => true, 'minimum_price' => '25.00']]);

        $this->assertFalse($this->availableFor($gateway, '24.99'));
        $this->assertTrue($this->availableFor($gateway, '25.00'));
    }

    public function test_the_method_is_not_offered_when_no_coin_the_account_takes_reaches_the_total(): void
    {
        $this->answerAssets([
            ['id' => 'BTC', 'accepted' => false, 'minimum_price' => '0.50'],
            ['id' => 'USDT', 'accepted' => true, 'minimum_price' => '9.27'],
        ]);
        $gateway = $this->gateway();

        $this->assertFalse($this->availableFor($gateway, '5.00'));
        $this->assertTrue($this->availableFor($gateway, '9.27'));
        $this->assertSame([['GET', 'https://api.velirapay.com/v1/assets?currency=EUR', 3]], $this->requests);
        $this->assertSame('9.27', $gateway->lowestPayableAmount('EUR'));
    }

    public function test_a_coin_without_a_price_yet_is_taken_as_payable(): void
    {
        $this->answerAssets([['id' => 'USDC', 'accepted' => true, 'minimum_price' => null]]);

        $this->assertTrue($this->availableFor($this->gateway(), '5.00'));
    }

    public function test_an_account_taking_no_coin_is_not_offered(): void
    {
        $this->answerAssets([['id' => 'BTC', 'accepted' => false, 'minimum_price' => '0.50']]);
        $gateway = $this->gateway();

        $this->assertFalse($this->availableFor($gateway, '100.00'));
        $this->assertNull($gateway->lowestPayableAmount('EUR'));
    }

    public function test_an_api_that_cannot_be_reached_falls_back_on_the_lowest_price_and_is_not_asked_again_at_once(): void
    {
        $this->answer(503, '{"message":"Try later."}');
        $gateway = $this->gateway();

        $this->assertTrue($this->availableFor($gateway, '5.00'));
        $this->assertTrue($this->availableFor($gateway, '6.00'));
        $this->assertFalse($this->availableFor($gateway, '0.30'));
        $this->assertCount(1, $this->requests);
    }

    public function test_the_order_pay_page_is_checked_against_the_order(): void
    {
        $order = new WC_Order(1042);
        $order->set_total('0.40');
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $GLOBALS['velirapay_test_query_vars'] = ['order-pay' => '1042'];
        $this->answerAssets([['id' => 'BTC', 'accepted' => true, 'minimum_price' => '0.50']]);

        $this->assertFalse($this->gateway()->is_available());

        $order->set_total('12.00');

        $this->assertTrue($this->gateway()->is_available());
    }

    public function test_without_a_cart_the_method_is_offered_without_asking_the_api(): void
    {
        $this->answerAssets([]);

        $this->assertTrue($this->gateway()->is_available());
        $this->assertSame([], $this->requests);
    }

    /**
     * Shipping or another item can lift the cart over the minimum once the page is open, which the script then follows.
     */
    public function test_the_block_checkout_loads_the_method_for_a_cart_still_below_the_minimum(): void
    {
        $this->answerAssets([['id' => 'BTC', 'accepted' => true, 'minimum_price' => '6.40']]);

        $this->assertFalse($this->availableFor($this->gateway(), '5.00'));
        $this->assertTrue((new PaymentMethod)->is_active());
    }

    public function test_the_block_checkout_leaves_out_a_gateway_that_can_take_no_payment(): void
    {
        $this->answerAssets([['id' => 'BTC', 'accepted' => false, 'minimum_price' => '0.50']]);
        $this->assertFalse($this->availableFor($this->gateway(), '100.00'));
        $this->assertFalse((new PaymentMethod)->is_active());

        $this->answerAssets([['id' => 'BTC', 'accepted' => true, 'minimum_price' => '0.50']]);
        $this->gateway()->enabled = 'no';
        $this->assertFalse((new PaymentMethod)->is_active());

        $this->gateway()->settings = [];
        $this->assertFalse((new PaymentMethod)->is_active());

        $this->gateway();
        $GLOBALS['velirapay_test_currency'] = 'JPY';
        $this->assertFalse((new PaymentMethod)->is_active());
    }

    public function test_the_block_checkout_does_not_ask_the_api_without_a_cart(): void
    {
        $this->answerAssets([]);
        $this->gateway();

        $this->assertTrue((new PaymentMethod)->is_active());
        $this->assertSame([], $this->requests);
    }

    public function test_an_unsupported_store_currency_is_not_offered(): void
    {
        $GLOBALS['velirapay_test_currency'] = 'JPY';

        $this->assertFalse($this->availableFor($this->gateway(), '1000'));
    }

    /**
     * Create a live-mode gateway with a key and make it the store's.
     */
    private function gateway(): Gateway
    {
        $gateway = (new ReflectionClass(Gateway::class))->newInstanceWithoutConstructor();
        $gateway->settings = ['live_api_key' => 'vp_live_example', 'live_webhook_secret' => self::SECRET];
        $GLOBALS['velirapay_test_gateway'] = $gateway;

        return $gateway;
    }

    /**
     * Pay order 1042 with the gateway and get the body of the request that created its invoice, as decoded.
     *
     * @return array<array-key, mixed>
     */
    private function createdInvoiceBody(?WC_Order $order = null): array
    {
        $order ??= new WC_Order(1042);
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];
        $body = null;
        $GLOBALS['velirapay_test_http'] = static function (string $url, array $args) use (&$body): array {
            $body = is_string($args['body'] ?? null) ? json_decode($args['body'], true) : null;

            $amount = is_array($body) && is_string($body['amount'] ?? null) ? $body['amount'] : '49.90';

            return ['status' => 201, 'body' => self::invoiceJson('newinvoice34', 'open', $amount)];
        };

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/newinvoice34'], $this->gateway()->process_payment(1042));
        $this->assertIsArray($body);

        return $body;
    }

    /**
     * Make an order, or order 1042, the store's, with an invoice made in live mode.
     */
    private function orderWithInvoice(WC_Order $order = new WC_Order(1042)): WC_Order
    {
        $order->update_meta_data(WooCommerceOrder::INVOICE_CODE_META, 'oldinvoice12');
        $order->update_meta_data(WooCommerceOrder::INVOICE_MODE_META, 'live');
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];

        return $order;
    }

    /**
     * Create order 1042, now coming to 64.90 EUR, whose invoice was raised for 49.90.
     */
    private function orderWithOutdatedInvoice(): WC_Order
    {
        $order = new WC_Order(1042);
        $order->set_total('64.90');
        $order->update_meta_data(WooCommerceOrder::INVOICE_CODE_META, 'oldinvoice12');
        $order->update_meta_data(WooCommerceOrder::INVOICE_URL_META, 'https://velirapay.com/i/oldinvoice12');
        $GLOBALS['velirapay_test_orders'] = [1042 => $order];

        return $order;
    }

    /**
     * Post a signed live delivery to the webhook handler, as the store's endpoint would.
     *
     * @param  array<string, mixed>  $data
     */
    private function deliver(string $event, array $data): void
    {
        $payload = (string) json_encode(['id' => 'delivery-'.$event, 'event_id' => 'event-'.$event, 'event' => $event, 'mode' => 'live', 'data' => $data]);

        (new Handler(new WooCommerceOrders, new StatusSync, 'live', ['live' => [self::SECRET], 'test' => []]))->handle($payload, Signature::header($payload, self::SECRET));
    }

    /**
     * Answer each request by its method and path, recording the method and path, and the idempotency key, of each.
     *
     * @param  array<string, array{int, string}|Closure(): array{int, string}>  $answers
     */
    private function route(array $answers): void
    {
        $GLOBALS['velirapay_test_http'] = function (string $url, array $args) use ($answers): array {
            $route = (is_string($args['method'] ?? null) ? $args['method'] : '').' '.substr($url, strlen('https://api.velirapay.com/v1/'));
            $headers = is_array($args['headers'] ?? null) ? $args['headers'] : [];
            $key = $headers['Idempotency-Key'] ?? null;
            $this->sent[] = [$route, is_string($key) ? $key : null];
            $answer = $answers[$route] ?? [404, '{"message":"No such object."}'];
            [$status, $body] = $answer instanceof Closure ? $answer() : $answer;

            return ['status' => $status, 'body' => $body];
        };
    }

    /**
     * Build an invoice as the API returns it.
     */
    private static function invoiceJson(string $code, string $status, string $amount): string
    {
        return (string) json_encode(['data' => [
            'id' => $code,
            'number' => 'INV-'.$code,
            'status' => $status,
            'amount' => $amount,
            'currency' => 'EUR',
            'hosted_url' => 'https://velirapay.com/i/'.$code,
            'charges' => [],
        ]]);
    }

    /**
     * Build an invoice one charge paid as the API returns it.
     */
    private static function paidInvoiceJson(string $code, string $charge, string $amount = '49.90', ?string $acceptedAt = null): string
    {
        return (string) json_encode(['data' => [
            'id' => $code,
            'number' => 'INV-'.$code,
            'status' => 'paid',
            'amount' => $amount,
            'currency' => 'EUR',
            'hosted_url' => 'https://velirapay.com/i/'.$code,
            'charges' => [['id' => $charge, 'status' => 'paid', 'accepted_at' => $acceptedAt]],
        ]]);
    }

    /**
     * Determine if the gateway is offered for a cart coming to a total.
     */
    private function availableFor(Gateway $gateway, string $total): bool
    {
        $cart = new WC_Cart;
        $cart->set_total($total);
        $GLOBALS['velirapay_test_cart'] = $cart;

        return $gateway->is_available();
    }

    /**
     * Answer every request with the coins on offer, forgetting any remembered before.
     *
     * @param  list<array<string, mixed>>  $assets
     */
    private function answerAssets(array $assets): void
    {
        unset($GLOBALS['velirapay_test_transients']);
        $this->answer(200, (string) json_encode(['data' => $assets, 'meta' => ['mode' => 'live']]));
    }

    /**
     * Answer every request the same way, recording the method, URL and timeout of each.
     */
    private function answer(int $status, string $body): void
    {
        $this->requests = [];
        $GLOBALS['velirapay_test_http'] = function (string $url, array $args) use ($status, $body): array {
            $this->requests[] = [$args['method'] ?? null, $url, $args['timeout'] ?? null];

            return ['status' => $status, 'body' => $body];
        };
    }

    /**
     * Remove the store and HTTP doubles after each checkout.
     */
    protected function tearDown(): void
    {
        unset(
            $GLOBALS['velirapay_test_orders'],
            $GLOBALS['velirapay_test_http'],
            $GLOBALS['velirapay_test_cart'],
            $GLOBALS['velirapay_test_currency'],
            $GLOBALS['velirapay_test_query_vars'],
            $GLOBALS['velirapay_test_transients'],
            $GLOBALS['velirapay_test_notices'],
            $GLOBALS['velirapay_test_gateway'],
            $GLOBALS['velirapay_test_options'],
            $GLOBALS['velirapay_test_schedule'],
            $GLOBALS['velirapay_test_events'],
            $GLOBALS['velirapay_test_logs'],
            $GLOBALS['velirapay_test_users'],
            $GLOBALS['velirapay_test_home'],
            $GLOBALS['velirapay_test_settings_errors'],
            $GLOBALS['velirapay_test_filters'],
            $GLOBALS['velirapay_test_states'],
        );

        parent::tearDown();
    }
}
