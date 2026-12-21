<?php

declare(strict_types=1);

namespace VeliraPay\WooCommerce\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use VeliraPay\WooCommerce\Gateway;
use VeliraPay\WooCommerce\Orders\StatusSync;
use VeliraPay\WooCommerce\Orders\WooCommerceOrder;
use VeliraPay\WooCommerce\Orders\WooCommerceOrders;
use VeliraPay\WooCommerce\Plugin;
use VeliraPay\WooCommerce\Webhooks\Handler;
use VeliraPay\WooCommerce\Webhooks\Signature;
use WC_Order;
use WP_Error;

/**
 * An order has one payable invoice at most, whatever became of the answer to the request that made its first one.
 *
 * The real gateway pays order 1042 against VeliraPay's API kept in memory: idempotency keys as EnsureIdempotency keeps
 * them, each key's mode apart, and the invoices list as GET /v1/invoices gives it (a status, a search in the number and
 * the customer's name and email, newest first, a hundred a page at most). A key reads, makes and voids the invoices of
 * its own mode alone.
 */
final class OneInvoicePerOrderTest extends TestCase
{
    private const SECRET = 'whsec_live_2b7Qf9LkXw3NcR8vT1mZ5pYs0HdJ4gUe6AoKiVbE';

    /**
     * The memo the gateway gives the invoices of order 1042.
     */
    private const MEMO = 'Order #1042 at Example store';

    /**
     * The idempotency key of the order's first request for an invoice.
     */
    private const FIRST_KEY = 'woocommerce-order-1042-wc_order_example-1';

    /**
     * The invoices VeliraPay holds, oldest first.
     *
     * @var list<array<string, mixed>>
     */
    private array $invoices = [];

    /**
     * The mode each invoice was made in, by its code.
     *
     * @var array<string, string>
     */
    private array $modes = [];

    /**
     * The idempotency keys VeliraPay keeps, by mode and key, each with the body it was first sent with and the answer
     * recorded for it: a null status is a request that began and whose answer was never recorded, and 0 one still running.
     *
     * @var array<string, array{body: string, status: int|null, answer: string}>
     */
    private array $receipts = [];

    /**
     * The requests to create an invoice that reached VeliraPay, in order.
     *
     * @var list<array{mode: string, key: string, body: string}>
     */
    private array $posted = [];

    /**
     * What was asked of VeliraPay and what became of it, in order.
     *
     * @var list<string>
     */
    private array $asked = [];

    /**
     * What becomes of the next request that creates an invoice: "unsent" never reaches VeliraPay, "wire" is carried out and
     * recorded while its answer is lost on the way back, "server" is carried out by a server that fails before recording its
     * answer, and "running" is still being carried out when its answer is given up on.
     */
    private string $lose = '';

    /**
     * What happens at VeliraPay right after it next answers a list of invoices, before the store's next request.
     */
    private ?Closure $afterListing = null;

    /**
     * An email VeliraPay refuses an invoice for, as it does one whose domain cannot receive mail.
     */
    private string $refusedEmail = '';

    /**
     * The invoices whose next void VeliraPay is too busy for.
     *
     * @var list<string>
     */
    private array $busyVoids = [];

    private WC_Order $order;

    private Gateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->order = new WC_Order(1042);
        $GLOBALS['velirapay_test_orders'] = [1042 => $this->order];

        $gateway = (new ReflectionClass(Gateway::class))->newInstanceWithoutConstructor();
        $gateway->settings = ['live_api_key' => 'vp_live_example', 'live_webhook_secret' => self::SECRET];
        $this->gateway = $gateway;
        $GLOBALS['velirapay_test_gateway'] = $gateway;

        $GLOBALS['velirapay_test_http'] = fn (string $url, array $args): array|WP_Error => $this->answer($url, $args);
    }

    /**
     * The invoice was made, its answer never reached the store, and the buyer corrected the company before trying again.
     * The retry sends the first request again, as it was, under its key, and VeliraPay answers with that invoice, which
     * is the order's with the company it was made out to.
     */
    public function test_a_retry_with_a_corrected_company_after_a_lost_answer_leaves_one_payable_invoice(): void
    {
        $this->order->set_billing_company('Acme Gmbh');
        $this->lose = 'wire';

        $first = $this->gateway->process_payment(1042);
        $this->order->set_billing_company('Acme GmbH');
        $second = $this->gateway->process_payment(1042);

        $this->assertSame(['result' => 'failure'], $first);
        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/invoice00001'], $second);
        $this->assertSame(['invoice00001'], $this->payable(), $this->story());
        $this->assertSame([self::FIRST_KEY, self::FIRST_KEY], array_column($this->posted, 'key'));
    }

    /**
     * Cancelling the order accounts for every invoice made for it, the one whose answer was lost included.
     */
    public function test_cancelling_the_order_after_such_a_retry_leaves_no_invoice_of_it_payable(): void
    {
        $this->order->set_billing_company('Acme Gmbh');
        $this->lose = 'wire';
        $this->gateway->process_payment(1042);
        $this->order->set_billing_company('Acme GmbH');
        $this->gateway->process_payment(1042);

        $this->order->set_status('cancelled');
        Plugin::voidInvoiceOfCancelledOrder(1042, $this->order);

        $this->assertSame([], $this->payable(), $this->story());
    }

    /**
     * News of an invoice VeliraPay still takes payment for reaches the order, so a payment to it is never left matching nothing.
     */
    public function test_the_store_knows_every_invoice_of_the_order_that_can_still_be_paid(): void
    {
        $this->order->set_billing_company('Acme Gmbh');
        $this->lose = 'wire';
        $this->gateway->process_payment(1042);
        $this->order->set_billing_company('Acme GmbH');
        $this->gateway->process_payment(1042);

        $answers = [];

        foreach ($this->payable() as $code) {
            $answers[$code] = $this->deliver('invoice.viewed', $code, 'open');
        }

        $this->assertNotSame([], $answers);
        $this->assertSame([], array_filter($answers, static fn (string $answer): bool => str_starts_with($answer, 'Ignored')), $this->story());
    }

    /**
     * A day on, VeliraPay has forgotten the key and would carry the same request out again, so the store looks the
     * invoice up rather than send the request.
     */
    public function test_a_retry_after_the_idempotency_key_lapsed_leaves_one_payable_invoice(): void
    {
        $this->lose = 'wire';
        $first = $this->gateway->process_payment(1042);

        // EnsureIdempotency::TTL_HOURS later, with the order still pending and its details as they were.
        $this->receipts = [];
        $this->age(DAY_IN_SECONDS);
        $second = $this->gateway->process_payment(1042);

        $this->assertSame(['result' => 'failure'], $first);
        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/invoice00001'], $second);
        $this->assertSame(['invoice00001'], $this->payable(), $this->story());
        $this->assertCount(1, $this->posted);
    }

    /**
     * VeliraPay cannot say what the first request did, and the invoice it made, whose link the merchant passed on from the
     * dashboard, is paid while the store looks for it. The invoices are read once, without a status, so nothing paid
     * between two reads is missed, and the invoice found is the order's and pays it.
     */
    public function test_an_invoice_paid_while_the_store_looks_for_it_is_not_replaced(): void
    {
        $this->lose = 'server';
        $this->gateway->process_payment(1042);
        $this->afterListing = fn () => $this->pay(0);

        $this->gateway->process_payment(1042);

        $this->assertSame(['invoice00001'], $this->ofTheOrder(), $this->story());
        $this->assertSame('invoice00001', WooCommerceOrder::invoiceCodeOf($this->order));
        $this->assertSame([], array_filter($this->asked, static fn (string $asked): bool => str_contains($asked, '?status=')));

        Plugin::checkStatus($this->order);

        $this->assertTrue($this->order->is_paid());
    }

    public function test_a_paid_invoice_recovered_without_a_trailing_zero_is_not_replaced(): void
    {
        $this->lose = 'server';
        $this->gateway->process_payment(1042);
        $this->pay(0);
        $this->invoices[0]['amount'] = '49.9';

        $this->assertSame('success', $this->gateway->process_payment(1042)['result']);
        $this->assertTrue($this->order->is_paid());
        $this->assertSame(['invoice00001'], $this->ofTheOrder());
    }

    public function test_recovery_does_not_round_a_malformed_api_total_into_a_match(): void
    {
        $this->lose = 'server';
        $this->gateway->process_payment(1042);
        $this->pay(0);
        $this->invoices[0]['amount'] = '49.904';

        $this->assertSame(['result' => 'failure'], $this->gateway->process_payment(1042));
        $this->assertFalse($this->order->is_paid());
        $this->assertNotNull(WooCommerceOrder::invoiceAttemptOf($this->order));
        $this->assertCount(1, $this->invoices);
    }

    /**
     * Fields the store compares with the request it sent.
     *
     * @return iterable<string, array{string}>
     */
    public static function matchingFields(): iterable
    {
        foreach (['amount', 'currency', 'memo', 'success_url', 'cancel_url', 'customer_name'] as $field) {
            yield $field => [$field];
        }
    }

    /**
     * A partial search result must not turn a lost answer into a second request for payment.
     */
    #[DataProvider('matchingFields')]
    public function test_a_paid_invoice_missing_a_field_during_recovery_is_not_replaced(string $field): void
    {
        $this->lose = 'server';
        $this->gateway->process_payment(1042);
        $this->pay(0);
        $paid = $this->invoices[0];
        $this->assertArrayHasKey($field, $paid);
        unset($this->invoices[0][$field]);

        $this->assertSame(['result' => 'failure'], $this->gateway->process_payment(1042));
        $this->assertNotNull(WooCommerceOrder::invoiceAttemptOf($this->order));
        $this->assertCount(1, $this->invoices);

        $this->invoices[0] = $paid;
        $this->assertSame('success', $this->gateway->process_payment(1042)['result']);
        $this->assertTrue($this->order->is_paid());
        $this->assertSame(['invoice00001'], $this->ofTheOrder());
    }

    /**
     * The invoice the first request made was paid, from a link the merchant passed on, and a hundred newer paid invoices
     * match the same search: the store reads on to the next page and finds it there.
     */
    public function test_a_paid_invoice_behind_a_hundred_other_matches_is_not_replaced(): void
    {
        $this->lose = 'server';
        $this->gateway->process_payment(1042);
        $this->pay(0);

        foreach (range(1, 100) as $other) {
            $code = sprintf('other%07d', $other);
            $this->modes[$code] = 'live';
            $this->invoices[] = [
                'id' => $code,
                'number' => sprintf('INV-9%03d', $other),
                'status' => 'paid',
                'customer_name' => 'Grace Hopper',
                'customer_email' => 'grace@example.com',
                'amount' => '49.90',
                'currency' => 'EUR',
                'memo' => sprintf('Order #%d at Example store', 2000 + $other),
                'hosted_url' => 'https://velirapay.com/i/'.$code,
                'charges' => [['id' => sprintf('charge9%05d', $other), 'status' => 'paid', 'asset' => 'BTC', 'paid_at' => '2026-11-29T10:00:00Z', 'accepted_at' => null]],
            ];
        }

        $second = $this->gateway->process_payment(1042);

        $this->assertSame(['invoice00001'], $this->ofTheOrder(), $this->story());
        $this->assertSame('invoice00001', WooCommerceOrder::invoiceCodeOf($this->order));
        $this->assertTrue($this->order->is_paid());
        $this->assertSame(['result' => 'success', 'redirect' => $this->gateway->get_return_url($this->order)], $second);
    }

    /**
     * The API keeps spaces in a customer's name that WordPress removes from the response.
     */
    public function test_a_name_only_lookup_finds_a_paid_invoice_with_repeated_spaces(): void
    {
        $this->order = new class(1042) extends WC_Order
        {
            public function get_formatted_billing_full_name(): string
            {
                return 'Grace  Hopper';
            }
        };
        $this->order->set_billing_email('');
        $GLOBALS['velirapay_test_orders'] = [1042 => $this->order];
        $this->lose = 'server';
        $this->gateway->process_payment(1042);
        $this->pay(0);

        $result = $this->gateway->process_payment(1042);

        $this->assertSame(['invoice00001'], $this->ofTheOrder(), $this->story());
        $this->assertTrue($this->order->is_paid());
        $this->assertSame(['result' => 'success', 'redirect' => $this->gateway->get_return_url($this->order)], $result);
    }

    /**
     * The API trims an ideographic space from the end of a customer's name, which WordPress keeps in the request.
     */
    public function test_a_name_only_lookup_finds_a_paid_invoice_whose_name_the_api_trimmed(): void
    {
        $this->order = new class(1042) extends WC_Order
        {
            public function get_formatted_billing_full_name(): string
            {
                return "Grace Hopper\u{3000}";
            }
        };
        $this->order->set_billing_email('');
        $GLOBALS['velirapay_test_orders'] = [1042 => $this->order];
        $this->lose = 'server';
        $this->gateway->process_payment(1042);
        $this->pay(0);

        $this->gateway->process_payment(1042);

        $this->assertSame(['invoice00001'], $this->ofTheOrder(), $this->story());
        $this->assertTrue($this->order->is_paid());
    }

    /**
     * A request that never reached VeliraPay made nothing, so the retry makes the order's one invoice.
     */
    public function test_a_timeout_that_never_reached_velirapay_makes_one_invoice_on_the_retry(): void
    {
        $this->lose = 'unsent';

        $first = $this->gateway->process_payment(1042);
        $second = $this->gateway->process_payment(1042);

        $this->assertSame(['result' => 'failure'], $first);
        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/invoice00001'], $second);
        $this->assertSame(['invoice00001'], $this->ofTheOrder(), $this->story());
    }

    /**
     * Within a day and with nothing changed, the key alone brings the first invoice back.
     */
    public function test_a_retry_with_the_same_details_after_a_lost_answer_gets_the_first_invoice_back(): void
    {
        $this->lose = 'wire';

        $first = $this->gateway->process_payment(1042);
        $second = $this->gateway->process_payment(1042);

        $this->assertSame(['result' => 'failure'], $first);
        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/invoice00001'], $second);
        $this->assertSame(['invoice00001'], $this->ofTheOrder(), $this->story());
        $this->assertSame('invoice00001', WooCommerceOrder::invoiceCodeOf($this->order));
    }

    /**
     * With nothing else going on, an invoice VeliraPay cannot vouch for is found among the account's.
     */
    public function test_an_open_invoice_velirapay_cannot_vouch_for_is_found_rather_than_made_again(): void
    {
        $this->lose = 'server';

        $first = $this->gateway->process_payment(1042);
        $second = $this->gateway->process_payment(1042);

        $this->assertSame(['result' => 'failure'], $first);
        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/invoice00001'], $second);
        $this->assertSame(['invoice00001'], $this->ofTheOrder(), $this->story());
    }

    /**
     * A retry while the first request is still running finds no invoice yet, and makes none: only VeliraPay saying it
     * cannot vouch for the request, or a day passing, shows that finding nothing means nothing was made.
     */
    public function test_a_retry_while_the_first_request_is_still_running_makes_nothing(): void
    {
        $this->lose = 'running';
        $this->gateway->process_payment(1042);

        $second = $this->gateway->process_payment(1042);
        $this->finishRunning();
        $third = $this->gateway->process_payment(1042);

        $this->assertSame(['result' => 'failure'], $second);
        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/invoice00001'], $third);
        $this->assertSame(['invoice00001'], $this->ofTheOrder(), $this->story());
        $this->assertSame([self::FIRST_KEY], array_values(array_unique(array_column($this->posted, 'key'))));
    }

    /**
     * An invoice made out to the email the customer has since corrected would send the receipt to the wrong address, so
     * it is voided and replaced by one made out to the corrected email.
     */
    public function test_a_retry_with_a_corrected_email_after_a_lost_answer_replaces_the_invoice(): void
    {
        $this->order->set_billing_email('grace@exmaple.com');
        $this->lose = 'wire';
        $this->gateway->process_payment(1042);
        $this->order->set_billing_email('grace@example.com');

        $second = $this->gateway->process_payment(1042);

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/invoice00002'], $second);
        $this->assertSame(['invoice00002'], $this->payable(), $this->story());
        $this->assertSame('grace@example.com', $this->invoices[1]['customer_email'] ?? null);
        $this->assertSame(['invoice00001'], WooCommerceOrder::supersededInvoiceCodesOf($this->order));
    }

    /**
     * The request is sent again byte for byte, quotes and backslashes in the customer's details and all, even from a store
     * that strips the backslashes of the meta it gives back, as the posts table does.
     */
    public function test_a_retry_sends_the_first_request_again_byte_for_byte(): void
    {
        $this->order->set_billing_company('Acme "Back\slash" GmbH');
        $this->lose = 'wire';
        $this->gateway->process_payment(1042);

        $attempt = $this->order->get_meta(WooCommerceOrder::INVOICE_ATTEMPT_META);
        $this->order->update_meta_data(WooCommerceOrder::INVOICE_ATTEMPT_META, array_map(static fn (mixed $value): mixed => is_string($value) ? stripslashes($value) : $value, (array) $attempt));

        $second = $this->gateway->process_payment(1042);

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/invoice00001'], $second);
        $this->assertCount(2, $this->posted);
        $this->assertStringContainsString('Acme \"Back\\\\slash\" GmbH', $this->posted[0]['body']);
        $this->assertSame($this->posted[0]['body'], $this->posted[1]['body']);
    }

    /**
     * A request sent in live mode is sent again with the live key after the store was switched to test mode, so it never
     * makes a test invoice beside the live one; the order keeps the live invoice, which the test key cannot replace.
     */
    public function test_a_retry_after_the_store_switched_mode_asks_again_with_the_key_of_the_first_request(): void
    {
        $this->lose = 'wire';
        $this->gateway->process_payment(1042);

        $this->gateway->settings = [...$this->gateway->settings, 'testmode' => 'yes', 'test_api_key' => 'vp_test_example'];
        $second = $this->gateway->process_payment(1042);

        $this->assertSame(['result' => 'failure'], $second);
        $this->assertSame(['invoice00001'], $this->ofTheOrder(), $this->story());
        $this->assertSame('invoice00001', WooCommerceOrder::invoiceCodeOf($this->order));
        $this->assertSame('live', WooCommerceOrder::invoiceModeOf($this->order));
        $this->assertSame([['live', self::FIRST_KEY], ['live', self::FIRST_KEY]], array_map(static fn (array $posted): array => [$posted['mode'], $posted['key']], $this->posted));

        $this->gateway->settings['testmode'] = 'no';

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/invoice00001'], $this->gateway->process_payment(1042));
    }

    /**
     * A checkout abandoned after a lost answer leaves an invoice the customer was never sent to: cancelling the order finds
     * and voids it from WP-Cron, without sending the request again, once the request can no longer be running.
     */
    public function test_cancelling_an_order_abandoned_after_a_lost_answer_voids_the_invoice_it_made(): void
    {
        $this->lose = 'wire';
        $this->gateway->process_payment(1042);

        $this->order->set_status('cancelled');
        Plugin::voidInvoiceOfCancelledOrder(1042, $this->order);

        $this->assertIsInt(wp_next_scheduled(Plugin::UNANSWERED_HOOK, [1042, 1]));

        // WP-Cron takes an event off its list as it runs it.
        unset($GLOBALS['velirapay_test_events']);
        Plugin::voidUnansweredInvoice(1042, 1);

        $this->assertSame(['invoice00001'], $this->payable());
        $this->assertGreaterThan(time() + 50 * MINUTE_IN_SECONDS, wp_next_scheduled(Plugin::UNANSWERED_HOOK, [1042, 1]));

        $this->age(HOUR_IN_SECONDS);
        Plugin::voidUnansweredInvoice(1042, 1);

        $this->assertSame([], $this->payable(), $this->story());
        $this->assertSame(['invoice00001'], $this->ofTheOrder('void'));
        $this->assertCount(1, $this->posted);
    }

    /**
     * A recovered invoice can be paid while WP-Cron is waiting to retry its void.
     */
    public function test_a_recovered_invoice_paid_before_its_void_retry_settles_the_cancelled_order(): void
    {
        $this->lose = 'wire';
        $this->gateway->process_payment(1042);
        $this->age(HOUR_IN_SECONDS);
        $this->order->set_status('cancelled');
        $this->busyVoids = ['invoice00001'];
        Plugin::voidUnansweredInvoice(1042, 1);
        $this->assertIsInt(wp_next_scheduled(Plugin::VOID_HOOK, [1042, 'invoice00001', 2, 'live']));

        $this->pay(0);
        Plugin::retryVoid(1042, 'invoice00001', 2, 'live');

        $this->assertIsInt(wp_next_scheduled(Plugin::SETTLE_HOOK, [1042]));
        Plugin::settlePaidOrder(1042);
        $this->assertSame('processing', $this->order->get_status(), $this->story());
        $this->assertSame('invoice00001', WooCommerceOrder::invoiceCodeOf($this->order));
        $this->assertSame([], WooCommerceOrder::supersededInvoiceCodesOf($this->order));
    }

    /**
     * Trashing such an order does the same, so the removal itself never waits on VeliraPay.
     */
    public function test_trashing_an_order_abandoned_after_a_lost_answer_voids_the_invoice_it_made(): void
    {
        $this->lose = 'wire';
        $this->gateway->process_payment(1042);
        $this->age(HOUR_IN_SECONDS);

        Plugin::voidInvoiceOfRemovedOrder(1042, $this->order);
        $this->order->set_status('trash');

        $this->assertSame(['invoice00001'], $this->payable());
        $this->assertIsInt(wp_next_scheduled(Plugin::UNANSWERED_HOOK, [1042, 1]));

        Plugin::voidUnansweredInvoice(1042, 1);

        $this->assertSame([], $this->payable(), $this->story());
        $this->assertCount(1, $this->posted);
    }

    public function test_the_same_invoice_on_two_pages_is_one_match_and_its_payment_is_kept(): void
    {
        $this->lose = 'server';
        $this->gateway->process_payment(1042);

        $addInvoice = function (int $number): void {
            $code = sprintf('other%07d', $number);
            $this->modes[$code] = 'live';
            $this->invoices[] = [...$this->invoices[0], 'id' => $code, 'memo' => 'Another order'];
        };
        foreach (range(1, 99) as $number) {
            $addInvoice($number);
        }

        // A new invoice moves the last match on page one to the start of page two.
        $this->afterListing = function () use ($addInvoice): void {
            $this->pay(0);
            $addInvoice(100);
        };

        $result = $this->gateway->process_payment(1042);

        $this->assertSame('invoice00001', WooCommerceOrder::invoiceCodeOf($this->order));
        $this->assertTrue($this->order->is_paid());
        $this->assertSame(['result' => 'success', 'redirect' => $this->gateway->get_return_url($this->order)], $result);
    }

    /**
     * Behind three pages of other matches the invoice cannot be told to be missing, so nothing is made on a guess.
     */
    public function test_an_invoice_behind_three_pages_of_other_matches_makes_the_checkout_stop_rather_than_guess(): void
    {
        $this->lose = 'server';
        $this->gateway->process_payment(1042);

        foreach (range(1, 300) as $other) {
            $code = sprintf('other%07d', $other);
            $this->modes[$code] = 'live';
            $this->invoices[] = ['id' => $code, 'number' => sprintf('INV-9%03d', $other), 'status' => 'open', 'customer_name' => 'Grace Hopper', 'customer_email' => 'grace@example.com', 'amount' => '49.90', 'currency' => 'EUR', 'memo' => sprintf('Order #%d at Example store', 2000 + $other), 'charges' => []];
        }

        $this->assertSame(['result' => 'failure'], $this->gateway->process_payment(1042));
        $this->assertSame('', WooCommerceOrder::invoiceCodeOf($this->order));
        $this->assertSame([self::FIRST_KEY], array_values(array_unique(array_column($this->posted, 'key'))));
    }

    /**
     * The hourly check voids an invoice a lost answer left an hour ago, which the customer was never sent to, and the
     * order goes on waiting for payment: the void's news is about an invoice it replaced, which cancels nothing.
     */
    public function test_the_hourly_check_voids_an_invoice_the_customer_was_never_sent_to(): void
    {
        $this->lose = 'wire';
        $this->gateway->process_payment(1042);
        $this->age(HOUR_IN_SECONDS);

        Plugin::syncPendingOrders();
        $answer = $this->deliver('invoice.voided', 'invoice00001', 'void');

        $this->assertSame([], $this->payable(), $this->story());
        $this->assertSame('pending', $this->order->get_status());
        $this->assertSame('Handled invoice.voided for invoice invoice00001, which the order has replaced.', $answer);
        $this->assertCount(1, $this->posted);
    }

    /**
     * A request sent again an hour on may still be running when the hourly check comes round, about to make an invoice
     * the check would not find, so the check waits until an hour after it was last sent, and the customer's next try gets
     * that invoice.
     */
    public function test_the_hourly_check_leaves_a_request_sent_again_within_the_hour_alone(): void
    {
        $this->lose = 'unsent';
        $this->gateway->process_payment(1042);
        $this->age(HOUR_IN_SECONDS);
        $this->lose = 'running';
        $this->gateway->process_payment(1042);

        Plugin::syncPendingOrders();
        $this->finishRunning();
        $last = $this->gateway->process_payment(1042);

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/invoice00001'], $last);
        $this->assertSame(['invoice00001'], $this->payable(), $this->story());
        $this->assertSame([self::FIRST_KEY], array_values(array_unique(array_column($this->posted, 'key'))));
        $this->assertSame([], array_filter($this->asked, static fn (string $asked): bool => str_starts_with($asked, 'GET invoices ')));
    }

    /**
     * The hourly check finds nothing of a request that never reached VeliraPay, but keeps it while VeliraPay keeps its
     * key, so the customer's next try sends it again rather than another.
     */
    public function test_the_hourly_check_keeps_a_request_whose_key_still_holds_when_it_finds_nothing(): void
    {
        $this->lose = 'unsent';
        $this->gateway->process_payment(1042);
        $this->age(HOUR_IN_SECONDS);

        Plugin::syncPendingOrders();
        $second = $this->gateway->process_payment(1042);

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/invoice00001'], $second);
        $this->assertSame([self::FIRST_KEY], array_column($this->posted, 'key'), $this->story());
        $this->assertContains('GET invoices → 200', $this->asked);
    }

    /**
     * Cancelling the order while a request sent again may still be running waits until an hour after it was last sent,
     * then finds and voids the invoice it made.
     */
    public function test_cancelling_while_a_request_sent_again_may_still_be_running_voids_its_invoice_later(): void
    {
        $this->lose = 'unsent';
        $this->gateway->process_payment(1042);
        $this->age(HOUR_IN_SECONDS);
        $this->lose = 'running';
        $this->gateway->process_payment(1042);

        $this->order->set_status('cancelled');
        Plugin::voidInvoiceOfCancelledOrder(1042, $this->order);
        // WP-Cron takes an event off its list as it runs it.
        unset($GLOBALS['velirapay_test_events']);
        Plugin::voidUnansweredInvoice(1042, 1);
        $this->finishRunning();

        $this->assertSame(['invoice00001'], $this->payable());
        $this->assertGreaterThan(time() + 50 * MINUTE_IN_SECONDS, wp_next_scheduled(Plugin::UNANSWERED_HOOK, [1042, 1]));

        $this->age(HOUR_IN_SECONDS);
        Plugin::voidUnansweredInvoice(1042, 1);

        $this->assertSame([], $this->payable(), $this->story());
    }

    /**
     * A day on VeliraPay no longer keeps the key, but the request was sent again minutes ago and may still be running, so
     * finding no invoice shows nothing yet: the checkout stops rather than make a second, and the next try finds the first.
     */
    public function test_a_retry_a_day_on_makes_nothing_while_the_request_sent_again_may_still_be_running(): void
    {
        $this->lose = 'unsent';
        $this->gateway->process_payment(1042);
        $this->age(22 * HOUR_IN_SECONDS);
        $this->lose = 'running';
        $this->gateway->process_payment(1042);
        $this->age(2 * HOUR_IN_SECONDS, ['time']);

        $third = $this->gateway->process_payment(1042);
        $this->finishRunning();
        $fourth = $this->gateway->process_payment(1042);

        $this->assertSame(['result' => 'failure'], $third);
        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/invoice00001'], $fourth);
        $this->assertSame(['invoice00001'], $this->ofTheOrder(), $this->story());
    }

    /**
     * Customers the invoice search also finds.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function similarCustomers(): iterable
    {
        yield 'email contains the address' => ['grace@example.com', 'customer_email', 'othergrace@example.com'];
        yield 'name contains the full name' => ['', 'customer_name', 'Grace Hopper Smith'];
        yield 'same name but an email on a name-only request' => ['', 'customer_email', 'other@example.com'];
    }

    /**
     * Cancellation only voids invoices issued to the customer in the original request.
     */
    #[DataProvider('similarCustomers')]
    public function test_cancelling_a_lost_request_leaves_another_customers_invoice_payable(string $email, string $field, string $value): void
    {
        $this->order->set_billing_email($email);
        $this->lose = 'wire';
        $this->gateway->process_payment(1042);
        $other = $this->orphanOf(0);
        $this->invoices[1][$field] = $value;
        $this->age(HOUR_IN_SECONDS);
        $this->order->set_status('cancelled');

        Plugin::voidUnansweredInvoice(1042, 1);

        $this->assertSame([$other], $this->payable(), $this->story());
        $this->assertSame(['invoice00001'], WooCommerceOrder::supersededInvoiceCodesOf($this->order));
    }

    /**
     * Cancelling the order voids every open invoice that fits its lost request, one an earlier release left behind
     * included, and keeps each code so news of it reaches the order; a void VeliraPay was too busy for is tried again.
     */
    public function test_cancelling_voids_every_invoice_that_fits_the_lost_request(): void
    {
        $this->lose = 'wire';
        $this->gateway->process_payment(1042);
        $orphan = $this->orphanOf(0);
        $this->busyVoids = [$orphan];
        $this->age(HOUR_IN_SECONDS);

        $this->order->set_status('cancelled');
        Plugin::voidInvoiceOfCancelledOrder(1042, $this->order);
        Plugin::voidUnansweredInvoice(1042, 1);

        $this->assertSame([$orphan], $this->payable());
        $this->assertIsInt(wp_next_scheduled(Plugin::VOID_HOOK, [1042, $orphan, 2, 'live']));

        Plugin::retryVoid(1042, $orphan, 2, 'live');

        $this->assertSame([], $this->payable(), $this->story());
        $this->assertEqualsCanonicalizing(['invoice00001', $orphan], WooCommerceOrder::supersededInvoiceCodesOf($this->order));
        $this->assertSame('live', WooCommerceOrder::invoiceModeOf($this->order));
        $this->assertNull(WooCommerceOrder::invoiceAttemptOf($this->order));
    }

    /**
     * The hourly check voids every open invoice that fits the lost request, and the order goes on waiting for payment
     * with none of them its own.
     */
    public function test_the_hourly_check_voids_every_invoice_that_fits_the_lost_request(): void
    {
        $this->lose = 'wire';
        $this->gateway->process_payment(1042);
        $orphan = $this->orphanOf(0);
        $this->age(HOUR_IN_SECONDS);

        Plugin::syncPendingOrders();

        $this->assertSame([], $this->payable(), $this->story());
        $this->assertSame('pending', $this->order->get_status());
        $this->assertSame('', WooCommerceOrder::invoiceCodeOf($this->order));
        $this->assertEqualsCanonicalizing(['invoice00001', $orphan], WooCommerceOrder::supersededInvoiceCodesOf($this->order));
        $this->assertSame('live', WooCommerceOrder::invoiceModeOf($this->order));
    }

    /**
     * The hourly check makes a paid invoice that fits the lost request the order's own and completes the order with it,
     * and voids the open one beside it.
     */
    public function test_the_hourly_check_completes_the_order_with_a_paid_invoice_that_fits_the_lost_request(): void
    {
        $this->lose = 'wire';
        $this->gateway->process_payment(1042);
        $paid = $this->orphanOf(0);
        $this->pay(1);
        $this->age(HOUR_IN_SECONDS);

        Plugin::syncPendingOrders();

        $this->assertSame($paid, WooCommerceOrder::invoiceCodeOf($this->order));
        $this->assertSame('processing', $this->order->get_status());
        $this->assertSame([], $this->payable(), $this->story());
    }

    /**
     * The invoice can be paid while the hourly check is trying to void it.
     */
    public function test_the_hourly_check_settles_a_payment_between_listing_and_voiding_the_invoice(): void
    {
        $this->lose = 'wire';
        $this->gateway->process_payment(1042);
        $this->age(HOUR_IN_SECONDS);
        $this->afterListing = fn () => $this->pay(0);

        Plugin::syncPendingOrders();

        $this->assertSame('processing', $this->order->get_status(), $this->story());
        $this->assertSame('invoice00001', WooCommerceOrder::invoiceCodeOf($this->order));
    }

    /**
     * A voided invoice must stay set aside so the next poll cannot cancel the order.
     */
    public function test_the_hourly_check_leaves_an_invoice_voided_during_recovery_set_aside(): void
    {
        $this->lose = 'wire';
        $this->gateway->process_payment(1042);
        $this->age(HOUR_IN_SECONDS);
        $this->afterListing = function (): void {
            $this->invoices[0]['status'] = 'void';
        };

        Plugin::syncPendingOrders();

        $this->assertSame('', WooCommerceOrder::invoiceCodeOf($this->order), $this->story());
        $this->assertSame(['invoice00001'], WooCommerceOrder::supersededInvoiceCodesOf($this->order));
        $this->assertSame('pending', $this->order->get_status());
    }

    /**
     * An open invoice the hourly check could not void stays payable, so it becomes the order's own, in the mode it was
     * made in, for polling and a cancellation to reach.
     */
    public function test_an_invoice_the_hourly_check_could_not_void_becomes_the_orders_own(): void
    {
        $this->lose = 'wire';
        $this->gateway->process_payment(1042);
        $this->busyVoids = ['invoice00001'];
        $this->age(HOUR_IN_SECONDS);

        Plugin::syncPendingOrders();

        $this->assertSame(['invoice00001'], $this->payable());
        $this->assertSame('invoice00001', WooCommerceOrder::invoiceCodeOf($this->order));
        $this->assertSame([], WooCommerceOrder::supersededInvoiceCodesOf($this->order));
        $this->assertSame('live', WooCommerceOrder::invoiceModeOf($this->order));
    }

    /**
     * An invoice recovered by the hourly check must still be replaced if the receipt address changed.
     */
    public function test_a_corrected_email_replaces_an_invoice_the_hourly_check_could_not_void(): void
    {
        $this->order->set_billing_email('grace@exmaple.com');
        $this->lose = 'wire';
        $this->gateway->process_payment(1042);
        $this->busyVoids = ['invoice00001'];
        $this->age(HOUR_IN_SECONDS);
        $this->order->set_billing_email('grace@example.com');
        Plugin::syncPendingOrders();

        $result = $this->gateway->process_payment(1042);

        $this->assertSame(['invoice00002'], $this->payable(), $this->story());
        $this->assertSame('grace@example.com', $this->invoices[1]['customer_email']);
        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/invoice00002'], $result);
    }

    /**
     * A request VeliraPay refused for its email made nothing, so it is not sent again: once the customer corrects the
     * email, the next try asks under a key of its own.
     */
    public function test_a_request_refused_for_its_email_is_not_sent_again(): void
    {
        $this->refusedEmail = 'grace@exmaple.com';
        $this->order->set_billing_email('grace@exmaple.com');

        $first = $this->gateway->process_payment(1042);
        $this->order->set_billing_email('grace@example.com');
        $second = $this->gateway->process_payment(1042);

        $this->assertSame(['result' => 'failure'], $first);
        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/invoice00001'], $second);
        $this->assertSame([[self::FIRST_KEY, 'grace@exmaple.com'], ['woocommerce-order-1042-wc_order_example-2', 'grace@example.com']], $this->postedEmails());
        $this->assertSame(['invoice00001'], $this->payable());
    }

    /**
     * A request that never reached VeliraPay, sent again and refused for its email, made nothing either, so in the same
     * try it gives way to one made out to the email the customer corrected meanwhile.
     */
    public function test_a_request_sent_again_and_refused_for_its_email_gives_way_to_one_with_the_corrected_email(): void
    {
        $this->refusedEmail = 'grace@exmaple.com';
        $this->order->set_billing_email('grace@exmaple.com');
        $this->lose = 'unsent';

        $this->gateway->process_payment(1042);
        $this->order->set_billing_email('grace@example.com');
        $second = $this->gateway->process_payment(1042);

        $this->assertSame(['result' => 'success', 'redirect' => 'https://velirapay.com/i/invoice00001'], $second);
        $this->assertSame([[self::FIRST_KEY, 'grace@exmaple.com'], ['woocommerce-order-1042-wc_order_example-2', 'grace@example.com']], $this->postedEmails());
        $this->assertSame(['invoice00001'], $this->payable());
    }

    /**
     * WooCommerce removing the order's personal data takes its lost request with it, since the request carries the
     * customer's name, email and billing details.
     */
    public function test_removing_the_orders_personal_data_forgets_its_lost_request(): void
    {
        $this->lose = 'wire';
        $this->gateway->process_payment(1042);

        Plugin::removePersonalData($this->order);

        $this->assertSame('', $this->order->get_meta(WooCommerceOrder::INVOICE_ATTEMPT_META));
    }

    /**
     * Answer a request as VeliraPay's API would.
     *
     * @param  array<array-key, mixed>  $args
     * @return array{status: int, body: string}|WP_Error
     */
    private function answer(string $url, array $args): array|WP_Error
    {
        $method = is_string($args['method'] ?? null) ? $args['method'] : '';
        $path = substr((string) parse_url($url, PHP_URL_PATH), strlen('/v1/'));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $headers = is_array($args['headers'] ?? null) ? $args['headers'] : [];
        $key = is_string($headers['Idempotency-Key'] ?? null) ? $headers['Idempotency-Key'] : '';
        $mode = is_string($headers['Authorization'] ?? null) && str_starts_with($headers['Authorization'], 'Bearer vp_test_') ? 'test' : 'live';
        $body = is_string($args['body'] ?? null) ? $args['body'] : '';

        $answer = match (true) {
            $method === 'POST' && $path === 'invoices' => $this->create($mode, $key, $body),
            $method === 'GET' && $path === 'invoices' => $this->listed($mode, $query),
            $method === 'GET' && preg_match('~^invoices/[a-z0-9]+$~', $path) === 1 => $this->shown($mode, substr($path, strlen('invoices/'))),
            $method === 'POST' && preg_match('~^invoices/[a-z0-9]+/void$~', $path) === 1 => $this->voided($mode, substr($path, strlen('invoices/'), -strlen('/void'))),
            default => self::json(404, ['message' => 'No such object.']),
        };

        $this->asked[] = sprintf(
            '%s %s%s → %s',
            $method,
            $path,
            is_string($query['status'] ?? null) ? '?status='.$query['status'] : '',
            $answer instanceof WP_Error ? 'no answer' : $answer['status'].(str_contains($answer['body'], 'idempotency_outcome_unknown') ? ' idempotency_outcome_unknown' : ''),
        );

        return $answer;
    }

    /**
     * Create an invoice under an idempotency key, as EnsureIdempotency lets a request through: a key seen with another
     * body is refused, one whose request is still running is told so, one whose answer was never recorded cannot be
     * vouched for, and one that was answered is replayed.
     *
     * @return array{status: int, body: string}|WP_Error
     */
    private function create(string $mode, string $key, string $body): array|WP_Error
    {
        $lose = $this->lose;
        $this->lose = '';

        if ($lose === 'unsent') {
            return new WP_Error('cURL error 28: Connection timed out after 15001 milliseconds');
        }

        $this->posted[] = ['mode' => $mode, 'key' => $key, 'body' => $body];
        $receipt = $this->receipts[$mode.' '.$key] ?? null;

        if ($receipt !== null && $receipt['body'] !== $body) {
            return self::json(409, ['message' => 'This Idempotency-Key was already used for a different request.']);
        }

        if ($receipt !== null && $receipt['status'] === null) {
            return self::json(409, ['message' => 'A request with this Idempotency-Key was started and its answer was lost, so it may or may not have been carried out.', 'code' => 'idempotency_outcome_unknown']);
        }

        if ($receipt !== null && $receipt['status'] === 0) {
            return self::json(409, ['message' => 'A request with this Idempotency-Key is still being processed.']);
        }

        if ($receipt !== null) {
            return ['status' => $receipt['status'], 'body' => $receipt['answer']];
        }

        $fields = json_decode($body, true);

        // Refused before anything is saved, so the key is not kept.
        if ($this->refusedEmail !== '' && is_array($fields) && ($fields['customer_email'] ?? null) === $this->refusedEmail) {
            return self::json(422, ['message' => 'Mail cannot be delivered to this address.', 'errors' => ['customer_email' => ['Mail cannot be delivered to this address.']]]);
        }

        if ($lose === 'running') {
            $this->receipts[$mode.' '.$key] = ['body' => $body, 'status' => 0, 'answer' => ''];

            return new WP_Error('cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received');
        }

        $answer = $this->make($mode, $body);
        $this->receipts[$mode.' '.$key] = ['body' => $body, 'status' => $lose === 'server' ? null : 201, 'answer' => $answer];

        return match ($lose) {
            'server' => self::json(500, ['message' => 'Server Error']),
            'wire' => new WP_Error('cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received'),
            default => ['status' => 201, 'body' => $answer],
        };
    }

    /**
     * Make an invoice of a mode from a request's body, and get the answer that gives it.
     */
    private function make(string $mode, string $body): string
    {
        $code = sprintf('invoice%05d', count($this->invoices) + 1);
        $invoice = ['id' => $code, 'number' => sprintf('INV-%04d', count($this->invoices) + 1), 'status' => 'open', 'hosted_url' => 'https://velirapay.com/i/'.$code, 'charges' => []];

        foreach ((array) json_decode($body, true) as $field => $value) {
            if (is_string($field) && $field !== 'send_email') {
                $invoice[$field] = is_string($value) ? self::trimmed($value) : $value;
            }
        }

        $this->invoices[] = $invoice;
        $this->modes[$code] = $mode;

        return (string) json_encode(['data' => $invoice]);
    }

    /**
     * Carry out the requests still running, which then answer a repeat of their key as any other would.
     */
    private function finishRunning(): void
    {
        foreach ($this->receipts as $receipt => $kept) {
            if ($kept['status'] === 0) {
                $this->receipts[$receipt] = ['body' => $kept['body'], 'status' => 201, 'answer' => $this->make(explode(' ', $receipt)[0], $kept['body'])];
            }
        }
    }

    /**
     * List the invoices of a mode as GET /v1/invoices does: of one status when a known one is named, holding the search
     * text in their number or their customer's name or email, newest first, a page of a hundred at most.
     *
     * @param  array<array-key, mixed>  $query
     * @return array{status: int, body: string}
     */
    private function listed(string $mode, array $query): array
    {
        $status = is_string($query['status'] ?? null) && in_array($query['status'], ['open', 'paid', 'void'], true) ? $query['status'] : '';
        $search = is_string($query['search'] ?? null) ? self::trimmed($query['search']) : '';
        $perPage = max(1, min(100, is_numeric($query['per_page'] ?? null) ? (int) $query['per_page'] : 25));
        $page = max(1, is_numeric($query['page'] ?? null) ? (int) $query['page'] : 1);

        $matching = array_values(array_filter(array_reverse($this->invoices), function (array $invoice) use ($mode, $status, $search): bool {
            $searched = implode("\n", array_map(static fn (string $field): string => is_string($invoice[$field] ?? null) ? $invoice[$field] : '', ['number', 'customer_name', 'customer_email']));

            return is_string($invoice['id'] ?? null) && ($this->modes[$invoice['id']] ?? null) === $mode && ($status === '' || $invoice['status'] === $status) && ($search === '' || stripos($searched, $search) !== false);
        }));

        $answer = self::json(200, ['data' => array_slice($matching, ($page - 1) * $perPage, $perPage), 'meta' => ['current_page' => $page, 'per_page' => $perPage, 'total' => count($matching)]]);

        $then = $this->afterListing;
        $this->afterListing = null;

        if ($then !== null) {
            $then();
        }

        return $answer;
    }

    /**
     * Trim a string as the API trims everything it is sent, Unicode spaces included.
     */
    private static function trimmed(string $value): string
    {
        return preg_replace('/^[\s\x{00A0}\x{3000}]+|[\s\x{00A0}\x{3000}]+$/u', '', $value) ?? $value;
    }

    /**
     * Give one invoice of a mode by its code.
     *
     * @return array{status: int, body: string}
     */
    private function shown(string $mode, string $code): array
    {
        foreach ($this->invoices as $invoice) {
            if ($invoice['id'] === $code && $this->modes[$code] === $mode) {
                return self::json(200, ['data' => $invoice]);
            }
        }

        return self::json(404, ['message' => 'No such object.']);
    }

    /**
     * Void an open invoice of a mode.
     *
     * @return array{status: int, body: string}
     */
    private function voided(string $mode, string $code): array
    {
        foreach ($this->invoices as $index => $invoice) {
            if ($invoice['id'] !== $code || $this->modes[$code] !== $mode) {
                continue;
            }

            if (in_array($code, $this->busyVoids, true)) {
                $this->busyVoids = array_values(array_diff($this->busyVoids, [$code]));

                return self::json(503, ['message' => 'Service Unavailable']);
            }

            if ($invoice['status'] !== 'open') {
                return self::json(409, ['message' => 'Only open invoices without a payment on its way can be voided.']);
            }

            $this->invoices[$index]['status'] = 'void';

            return self::json(200, ['data' => $this->invoices[$index]]);
        }

        return self::json(404, ['message' => 'No such object.']);
    }

    /**
     * Mark an invoice paid in full by a charge nobody had to accept.
     */
    private function pay(int $index): void
    {
        $this->invoices[$index]['status'] = 'paid';
        $this->invoices[$index]['paid_at'] = '2026-11-29T10:00:00Z';
        $this->invoices[$index]['charges'] = [['id' => 'charge000001', 'status' => 'paid', 'asset' => 'BTC', 'paid_at' => '2026-11-29T10:00:00Z', 'accepted_at' => null]];
    }

    /**
     * Make the order's unanswered request older by some seconds, as if it were first sent, and last sent unless only the
     * first time is named, that much earlier.
     *
     * @param  list<'time'|'sent'>  $times
     */
    private function age(int $seconds, array $times = ['time', 'sent']): void
    {
        $attempt = (array) $this->order->get_meta(WooCommerceOrder::INVOICE_ATTEMPT_META);

        foreach ($times as $time) {
            $attempt[$time] = (is_int($attempt[$time] ?? null) ? $attempt[$time] : 0) - $seconds;
        }

        $this->order->update_meta_data(WooCommerceOrder::INVOICE_ATTEMPT_META, $attempt);
    }

    /**
     * Add an open live invoice VeliraPay holds for the order from a request the store never heard back from, made by an
     * earlier release of the plugin as a copy of one it made since, and get its code.
     */
    private function orphanOf(int $index): string
    {
        $code = sprintf('orphan%05d', $index + 1);
        $this->invoices[] = [...$this->invoices[$index], 'id' => $code, 'number' => 'INV-9001', 'status' => 'open', 'hosted_url' => 'https://velirapay.com/i/'.$code];
        $this->modes[$code] = 'live';

        return $code;
    }

    /**
     * Post a signed live delivery about an invoice to the webhook handler, as the store's endpoint would, and get its answer.
     */
    private function deliver(string $event, string $code, string $status): string
    {
        $payload = (string) json_encode(['id' => 'delivery-'.$event.$code, 'event_id' => 'event-'.$event.$code, 'event' => $event, 'mode' => 'live', 'data' => ['invoice' => ['code' => $code, 'status' => $status]]]);

        return (new Handler(new WooCommerceOrders, new StatusSync, 'live', ['live' => [self::SECRET], 'test' => []]))->handle($payload, Signature::header($payload, self::SECRET))['body'];
    }

    /**
     * Get the codes of the invoices VeliraPay holds for order 1042, oldest first.
     *
     * @return list<string>
     */
    private function ofTheOrder(?string $status = null): array
    {
        $codes = [];

        foreach ($this->invoices as $invoice) {
            if ($invoice['memo'] === self::MEMO && ($status === null || $invoice['status'] === $status) && is_string($invoice['id'])) {
                $codes[] = $invoice['id'];
            }
        }

        return $codes;
    }

    /**
     * Get the idempotency key and the customer email of each request to create an invoice that reached VeliraPay, in order.
     *
     * @return list<array{string, mixed}>
     */
    private function postedEmails(): array
    {
        return array_map(static function (array $posted): array {
            $body = json_decode($posted['body'], true);

            return [$posted['key'], is_array($body) ? $body['customer_email'] ?? null : null];
        }, $this->posted);
    }

    /**
     * Get the codes of the order's invoices a customer can still pay.
     *
     * @return list<string>
     */
    private function payable(): array
    {
        return $this->ofTheOrder('open');
    }

    /**
     * Say what was asked of VeliraPay and what it holds for the order now, for a failed assertion to show.
     */
    private function story(): string
    {
        $held = [];

        foreach ($this->invoices as $invoice) {
            if ($invoice['memo'] === self::MEMO && is_string($invoice['id']) && is_string($invoice['status'])) {
                $held[] = $invoice['id'].' '.$invoice['status'];
            }
        }

        return sprintf(
            "Asked: %s.\nVeliraPay holds for order 1042: %s.\nThe order names: %s; set aside: %s.",
            implode('; ', $this->asked),
            implode(', ', $held),
            WooCommerceOrder::invoiceCodeOf($this->order) ?: 'none',
            implode(', ', WooCommerceOrder::supersededInvoiceCodesOf($this->order)) ?: 'none',
        );
    }

    /**
     * Shape a JSON answer.
     *
     * @param  array<string, mixed>  $body
     * @return array{status: int, body: string}
     */
    private static function json(int $status, array $body): array
    {
        return ['status' => $status, 'body' => (string) json_encode($body)];
    }

    protected function tearDown(): void
    {
        unset(
            $GLOBALS['velirapay_test_orders'],
            $GLOBALS['velirapay_test_http'],
            $GLOBALS['velirapay_test_transients'],
            $GLOBALS['velirapay_test_notices'],
            $GLOBALS['velirapay_test_gateway'],
            $GLOBALS['velirapay_test_options'],
            $GLOBALS['velirapay_test_schedule'],
            $GLOBALS['velirapay_test_events'],
            $GLOBALS['velirapay_test_logs'],
        );

        parent::tearDown();
    }
}
