<?php

declare(strict_types=1);

namespace VeliraPay\WooCommerce;

use InvalidArgumentException;
use VeliraPay\WooCommerce\Api\ApiException;
use VeliraPay\WooCommerce\Api\Client;
use VeliraPay\WooCommerce\Api\Payload;
use VeliraPay\WooCommerce\Orders\WooCommerceOrder;
use VeliraPay\WooCommerce\Webhooks\Signature;
use WC_Admin_Settings;
use WC_Cart;
use WC_Order;
use WC_Payment_Gateway;
use WP_User;

defined('ABSPATH') || exit;

/**
 * The VeliraPay payment method: each order becomes an invoice the customer pays on VeliraPay's hosted page.
 */
final class Gateway extends WC_Payment_Gateway
{
    /**
     * The gateway's id, also the wc-api endpoint webhooks are posted to.
     */
    public const ID = 'velirapay';

    /**
     * The store currencies VeliraPay can bill in.
     */
    public const CURRENCIES = ['USD', 'EUR', 'GBP', 'CAD', 'AUD', 'CHF', 'TRY'];

    /**
     * The lowest price VeliraPay takes in each currency, about half a dollar, below which a payment is mostly network fees.
     */
    public const LOWEST_PRICES = ['USD' => '0.50', 'EUR' => '0.50', 'GBP' => '0.50', 'CAD' => '0.70', 'AUD' => '0.80', 'CHF' => '0.50', 'TRY' => '25.00'];

    /**
     * The prefix of an endpoint's signing secret.
     */
    private const SECRET_PREFIX = 'whsec_';

    /**
     * How many hours a request to create an invoice whose answer never came back is sent again under its idempotency key:
     * an hour inside the day VeliraPay keeps the key for, after which the same request would make a second invoice.
     */
    private const RESEND_HOURS = 23;

    /**
     * How many minutes after it was last sent such a request can no longer be running, so its invoice is looked up without
     * sending it again only from then on, and only then can finding none show that it made none.
     */
    private const UNANSWERED_MINUTES = 60;

    /**
     * How many pages of a hundred invoices are read looking for the invoice such a request made, before the checkout
     * stops rather than make another on a guess.
     */
    private const LOOKUP_PAGES = 3;

    /**
     * The fields of an invoice that carry the customer's billing details.
     */
    private const BILLING_FIELDS = ['customer_business_name', 'customer_tax_id', 'customer_address'];

    /**
     * The order meta keys the common VAT plugins keep a customer's VAT number under: WooCommerce EU VAT Number, the older
     * form of it, Aelia's EU VAT Assistant and Germanized, read in that order.
     */
    private const TAX_ID_META_KEYS = ['_billing_vat_number', '_vat_number', 'vat_number', '_billing_vat_id'];

    /**
     * How many seconds the coins on offer are remembered for.
     */
    private const ASSETS_CACHE_SECONDS = 600;

    /**
     * How many seconds a failure to read the coins on offer is remembered for, falling back on the lowest prices meanwhile.
     */
    private const ASSETS_FAILURE_SECONDS = 180;

    /**
     * How many seconds a checkout waits for the coins on offer.
     */
    private const ASSETS_TIMEOUT = 3;

    /**
     * Set the gateway up from its saved settings.
     */
    public function __construct()
    {
        $this->id = self::ID;
        $this->icon = Plugin::url('assets/icon.svg');
        $this->has_fields = false;
        $this->method_title = __('VeliraPay', 'velirapay-for-woocommerce');
        $this->method_description = __('Take Bitcoin, Ethereum, USDC and other coins. The customer picks a coin on VeliraPay\'s hosted invoice page and the order is marked paid once the payment confirms. Refunds are not automated: send the coins back from your own wallet and record the refund in the VeliraPay dashboard.', 'velirapay-for-woocommerce');
        $this->supports = ['products'];

        $this->init_form_fields();
        $this->init_settings();

        $this->title = $this->get_option('title');
        $this->description = $this->get_option('description');

        add_action('woocommerce_update_options_payment_gateways_'.$this->id, function (): void {
            $this->process_admin_options();
        });
    }

    /**
     * Define the settings form.
     */
    public function init_form_fields(): void
    {
        $this->form_fields = [
            'enabled' => [
                'title' => __('Enable/Disable', 'velirapay-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Enable VeliraPay', 'velirapay-for-woocommerce'),
                'default' => 'no',
            ],
            'title' => [
                'title' => __('Title', 'velirapay-for-woocommerce'),
                'type' => 'text',
                'description' => __('What the customer sees at checkout.', 'velirapay-for-woocommerce'),
                'default' => __('Crypto (VeliraPay)', 'velirapay-for-woocommerce'),
                'desc_tip' => true,
            ],
            'description' => [
                'title' => __('Description', 'velirapay-for-woocommerce'),
                'type' => 'textarea',
                'description' => __('Shown under the title at checkout.', 'velirapay-for-woocommerce'),
                'default' => __('Pay with Bitcoin, Ethereum, USDC or another coin. You will be sent to VeliraPay to pick a coin; the amount is then locked for 30 minutes while you pay. Crypto payments cannot be refunded automatically: contact us if you need one.', 'velirapay-for-woocommerce'),
                'desc_tip' => true,
            ],
            'testmode' => [
                'title' => __('Test mode', 'velirapay-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Use the test API key and test webhook secret', 'velirapay-for-woocommerce'),
                'description' => __('Test mode runs on the test networks: no real coins move. Switch the VeliraPay dashboard to test mode to create a test key and a test endpoint.', 'velirapay-for-woocommerce'),
                'default' => 'no',
            ],
            'live_api_key' => [
                'title' => __('Live API key', 'velirapay-for-woocommerce'),
                'type' => 'password',
                'description' => __('Starts with vp_live_. Create one in the VeliraPay dashboard under Developers → API keys.', 'velirapay-for-woocommerce'),
            ],
            'test_api_key' => [
                'title' => __('Test API key', 'velirapay-for-woocommerce'),
                'type' => 'password',
                'description' => __('Starts with vp_test_. Create one with the dashboard in test mode.', 'velirapay-for-woocommerce'),
            ],
            'webhook_url' => [
                'title' => __('Webhook URL', 'velirapay-for-woocommerce'),
                'type' => 'velirapay_webhook_url',
            ],
            'live_webhook_secret' => [
                'title' => __('Live webhook secret', 'velirapay-for-woocommerce'),
                'type' => 'password',
                'description' => __('The signing secret of your live endpoint, starting with whsec_. While you rotate it, list the old and the new one separated by a comma.', 'velirapay-for-woocommerce'),
            ],
            'test_webhook_secret' => [
                'title' => __('Test webhook secret', 'velirapay-for-woocommerce'),
                'type' => 'password',
                'description' => __('The signing secret of your test endpoint, starting with whsec_.', 'velirapay-for-woocommerce'),
            ],
        ];
    }

    /**
     * Render the webhook URL to register, with the steps to set the endpoint up.
     *
     * @param  array<string, mixed>  $data
     */
    public function generate_velirapay_webhook_url_html(string $key, array $data): string
    {
        $title = is_string($data['title'] ?? null) ? $data['title'] : '';
        $events = ['invoice.paid', 'invoice.voided', 'charge.payment_detected', 'charge.underpaid', 'charge.expired', 'charge.canceled', 'charge.late_payment', 'charge.refunded'];

        $steps = [
            __('Switch the VeliraPay dashboard to the mode you are setting up, live or test, and open Developers → Webhooks.', 'velirapay-for-woocommerce'),
            sprintf(
                /* translators: %s: event types */
                __('Add an endpoint with the URL above and tick these events: %s.', 'velirapay-for-woocommerce'),
                implode(', ', $events),
            ),
            __('Copy the endpoint\'s signing secret into the matching field below. Each mode has its own endpoint and secret.', 'velirapay-for-woocommerce'),
            __('Save these settings, then press Verify on the endpoint in the VeliraPay dashboard. Deliveries start only after verification succeeds.', 'velirapay-for-woocommerce'),
        ];

        $html = '<tr valign="top"><th scope="row" class="titledesc"><label for="'.esc_attr($this->get_field_key($key)).'">'.esc_html($title).'</label></th>';
        $html .= '<td class="forminp"><fieldset><legend class="screen-reader-text"><span>'.esc_html($title).'</span></legend>';
        $html .= '<input class="input-text regular-input" type="text" readonly id="'.esc_attr($this->get_field_key($key)).'" value="'.esc_attr($this->webhookUrl()).'" />';

        if (wp_parse_url(home_url(), PHP_URL_SCHEME) !== 'https') {
            $html .= '<p class="description" style="color:#b32d2e">'.esc_html__('This site\'s address starts with http://. VeliraPay only sends webhooks to https:// addresses on port 443, so the site has to answer on HTTPS at the URL above, without redirecting.', 'velirapay-for-woocommerce').'</p>';
        }

        $html .= '<ol class="description" style="margin-top:8px">';

        foreach ($steps as $step) {
            $html .= '<li>'.esc_html($step).'</li>';
        }

        return $html.'</ol></fieldset></td></tr>';
    }

    /**
     * Save nothing for the webhook URL: it is read from the site.
     */
    public function validate_velirapay_webhook_url_field(string $key, mixed $value): string
    {
        return '';
    }

    /**
     * Keep a live key only when it has the live prefix, and check a new one with VeliraPay.
     */
    public function validate_live_api_key_field(string $key, mixed $value): string
    {
        return $this->validateKey($key, $value, Client::LIVE_PREFIX);
    }

    /**
     * Keep a test key only when it has the test prefix, and check a new one with VeliraPay.
     */
    public function validate_test_api_key_field(string $key, mixed $value): string
    {
        return $this->validateKey($key, $value, Client::TEST_PREFIX);
    }

    /**
     * Keep the live secrets only when each has the secret prefix.
     */
    public function validate_live_webhook_secret_field(string $key, mixed $value): string
    {
        return $this->validatePrefixed($key, $value, self::SECRET_PREFIX, list: true);
    }

    /**
     * Keep the test secrets only when each has the secret prefix.
     */
    public function validate_test_webhook_secret_field(string $key, mixed $value): string
    {
        return $this->validatePrefixed($key, $value, self::SECRET_PREFIX, list: true);
    }

    /**
     * Offer the gateway only when it can create invoices for the store's currency, and, at checkout, when the total
     * reaches the currency's lowest price and a coin the account takes can pay it.
     */
    public function is_available(): bool
    {
        if (! $this->isSetUp()) {
            return false;
        }

        $due = $this->amountDue();

        if ($due === null || self::cents($due['amount']) <= 0) {
            return true;
        }

        $lowest = $this->lowestPayableAmount($due['currency']);

        return $lowest !== null && self::cents($due['amount']) >= self::cents($lowest);
    }

    /**
     * Determine if the gateway can take a payment at all, whatever the cart comes to, for the block checkout, whose script
     * compares the total with the smallest one payable as the cart changes. VeliraPay is asked which coins the account
     * takes only when there is something to pay, as at checkout.
     */
    public function canTakePayments(): bool
    {
        if (! $this->isSetUp()) {
            return false;
        }

        $due = $this->amountDue();

        return $due === null || self::cents($due['amount']) <= 0 || $this->lowestPayableAmount($due['currency']) !== null;
    }

    /**
     * Get the smallest total a customer can pay in a currency, such as "0.50": its lowest price, raised to the cheapest
     * coin the account takes when VeliraPay can say, or null when it bills in no such currency or the account takes no coin.
     */
    public function lowestPayableAmount(string $currency): ?string
    {
        $lowest = self::LOWEST_PRICES[$currency] ?? null;

        if ($lowest === null) {
            return null;
        }

        $assets = $this->assetsFor($currency);

        if ($assets === null) {
            return $lowest;
        }

        $cheapest = null;

        foreach ($assets as $asset) {
            if ($asset['accepted'] === false) {
                continue;
            }

            // A coin with a minimum of its own has no price while it cannot be priced, which is no reason to hide it.
            $price = max(self::cents($lowest), $asset['minimum_price'] === null ? 0 : self::cents($asset['minimum_price']));
            $cheapest = $cheapest === null ? $price : min($cheapest, $price);
        }

        return $cheapest === null ? null : number_format($cheapest / 100, 2, '.', '');
    }

    /**
     * Create the order's invoice and send the customer to its hosted page.
     *
     * @param  int  $order_id
     * @return array{result: string, redirect?: string}
     */
    public function process_payment($order_id): array
    {
        $order = wc_get_order($order_id);
        $client = $this->client();

        if (! $order instanceof WC_Order || $client === null) {
            wc_add_notice(__('This payment method is not set up yet. Please choose another one.', 'velirapay-for-woocommerce'), 'error');

            return ['result' => 'failure'];
        }

        try {
            $invoice = $this->invoiceFor($order, $client);
        } catch (InvalidArgumentException $exception) {
            wc_add_notice(self::customerNotice($exception->getMessage()), 'error');

            return ['result' => 'failure'];
        } catch (ApiException $exception) {
            wc_get_logger()->error(sprintf('Could not create an invoice for order #%s: %s', $order->get_order_number(), $exception->getMessage()), ['source' => Plugin::LOG_SOURCE]);
            $order->add_order_note(sprintf(
                /* translators: %s: error message */
                __('VeliraPay could not create an invoice: %s', 'velirapay-for-woocommerce'),
                $exception->getMessage(),
            ));
            wc_add_notice(self::refusalNotice($exception), 'error');

            return ['result' => 'failure'];
        }

        if (($invoice['status'] ?? null) === 'paid') {
            return ['result' => 'success', 'redirect' => $this->get_return_url($order)];
        }

        $hostedUrl = is_string($invoice['hosted_url'] ?? null) ? $invoice['hosted_url'] : '';

        return ['result' => 'success', 'redirect' => $hostedUrl !== '' ? $hostedUrl : $this->get_return_url($order)];
    }

    /**
     * Get an API client for the current mode, or null while the key for it is missing.
     */
    public function client(): ?Client
    {
        $apiKey = $this->apiKey();

        if ($apiKey === '') {
            return null;
        }

        return new Client($apiKey, Plugin::httpTransport(), Plugin::userAgent());
    }

    /**
     * Get a client with the key of the given mode, whichever mode the gateway works in now, or null when that mode has no key of its own.
     */
    public function clientOf(string $mode): ?Client
    {
        $apiKey = trim($this->get_option($mode === 'test' ? 'test_api_key' : 'live_api_key'));

        return Client::modeOf($apiKey) === $mode ? new Client($apiKey, Plugin::httpTransport(), Plugin::userAgent()) : null;
    }

    /**
     * Get the mode the gateway works in: "live" or "test".
     */
    public function mode(): string
    {
        return $this->get_option('testmode') === 'yes' ? 'test' : 'live';
    }

    /**
     * Get the current mode's key, or an empty string if the saved key cannot be used in that mode.
     */
    public function apiKey(): string
    {
        $mode = $this->mode();
        $apiKey = trim($this->get_option($mode === 'test' ? 'test_api_key' : 'live_api_key'));

        return Client::modeOf($apiKey) === $mode ? $apiKey : '';
    }

    /**
     * Get the webhook secrets of each mode, so a delivery is only believed about the mode whose secret signed it.
     *
     * @return array{live: list<string>, test: list<string>}
     */
    public function webhookSecrets(): array
    {
        return [
            'live' => Signature::parseSecrets($this->get_option('live_webhook_secret')),
            'test' => Signature::parseSecrets($this->get_option('test_webhook_secret')),
        ];
    }

    /**
     * Get the URL VeliraPay posts webhooks to, always on https, which VeliraPay requires whatever the site's address says.
     */
    public function webhookUrl(): string
    {
        return WC()->api_request_url(self::ID, true);
    }

    /**
     * Determine if the gateway is enabled, with a key for its mode and a store currency VeliraPay bills in.
     */
    private function isSetUp(): bool
    {
        return parent::is_available() && $this->apiKey() !== '' && in_array(get_woocommerce_currency(), self::CURRENCIES, true);
    }

    /**
     * Get what the customer is about to pay: the order on the order-pay page, the cart at checkout, or null anywhere else.
     *
     * @return array{amount: string, currency: string}|null
     */
    private function amountDue(): ?array
    {
        $orderPay = get_query_var('order-pay');
        $orderId = is_numeric($orderPay) ? (int) $orderPay : 0;

        if ($orderId > 0) {
            $order = wc_get_order($orderId);

            return $order instanceof WC_Order ? ['amount' => (string) $order->get_total(), 'currency' => $order->get_currency()] : null;
        }

        // WooCommerce only loads a cart on the storefront and its Store API, whatever its property's type says: not in the admin or cron.
        $cart = get_object_vars(WC())['cart'] ?? null;

        return $cart instanceof WC_Cart ? ['amount' => (string) $cart->get_total('edit'), 'currency' => get_woocommerce_currency()] : null;
    }

    /**
     * Get the coins on offer in a currency, whether the account takes each and the lowest price each can be paid at,
     * remembered for ten minutes, or null while VeliraPay cannot be asked.
     *
     * @return list<array{accepted: bool|null, minimum_price: string|null}>|null
     */
    private function assetsFor(string $currency): ?array
    {
        $client = $this->client();

        if ($client === null) {
            return null;
        }

        $cacheKey = $this->assetsCacheKey($currency);
        $cached = get_transient($cacheKey);

        if ($cached === 'unavailable') {
            return null;
        }

        if (is_array($cached)) {
            return self::payableCoins($cached);
        }

        try {
            $assets = self::payableCoins($client->listAssets($currency, self::ASSETS_TIMEOUT));
        } catch (ApiException) {
            set_transient($cacheKey, 'unavailable', self::ASSETS_FAILURE_SECONDS);

            return null;
        }

        set_transient($cacheKey, $assets, self::ASSETS_CACHE_SECONDS);

        return $assets;
    }

    /**
     * Determine if VeliraPay last told the checkout that the account takes no coin at all in a currency, from what the
     * checkout remembered, without asking again.
     */
    public function takesNoCoin(string $currency): bool
    {
        $cached = $this->apiKey() === '' ? false : get_transient($this->assetsCacheKey($currency));

        if (! is_array($cached)) {
            return false;
        }

        foreach (self::payableCoins($cached) as $coin) {
            if ($coin['accepted'] !== false) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get the transient the coins on offer in a currency are remembered in, keyed by the key itself, since which coins
     * are taken depends on its account.
     */
    private function assetsCacheKey(string $currency): string
    {
        return 'velirapay_assets_'.substr(hash('sha256', $this->apiKey()), 0, 16).'_'.$currency;
    }

    /**
     * Keep what a checkout needs to know of each coin: whether the account takes it, and the lowest price it can be paid at.
     *
     * @param  array<array-key, mixed>  $assets
     * @return list<array{accepted: bool|null, minimum_price: string|null}>
     */
    private static function payableCoins(array $assets): array
    {
        $coins = [];

        foreach ($assets as $asset) {
            if (is_array($asset)) {
                $minimum = $asset['minimum_price'] ?? null;

                $coins[] = [
                    'accepted' => is_bool($asset['accepted'] ?? null) ? $asset['accepted'] : null,
                    'minimum_price' => is_string($minimum) && is_numeric($minimum) ? $minimum : null,
                ];
            }
        }

        return $coins;
    }

    /**
     * Get an amount in hundredths, such as 4990 for "49.90".
     */
    private static function cents(string $amount): int
    {
        return is_numeric($amount) ? (int) round((float) $amount * 100) : 0;
    }

    /**
     * Strip the spaces and invisible characters VeliraPay trims from the ends of a text it stores, such as a no-break or
     * ideographic space, so an invoice is still recognised by the details it was asked for with.
     */
    private static function asStored(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $edge = '[\s\p{Z}\p{Cf}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{2800}\x{3164}\x{FFA0}\x{1D159}]';

        return preg_replace('/^'.$edge.'+|'.$edge.'+$/u', '', $value) ?? $value;
    }

    /**
     * Check that the total can be compared with the order's.
     *
     * @param  array<array-key, mixed>  $invoice
     */
    private static function hasInvoiceTotal(array $invoice): bool
    {
        return is_string($invoice['amount'] ?? null) && WooCommerceOrder::invoiceAmount($invoice['amount']) !== ''
            && is_string($invoice['currency'] ?? null) && $invoice['currency'] !== '';
    }

    /**
     * Get the order's open invoice, or create one. A paid invoice is answered too, unless it was already applied to the
     * order before the merchant opened it again: the customer then pays a new one.
     *
     * @return array<string, mixed>
     *
     * @throws ApiException
     * @throws InvalidArgumentException when a new invoice has neither a customer name nor an email.
     */
    private function invoiceFor(WC_Order $order, Client $client): array
    {
        // A request whose answer never came back may have made the order's invoice, which is found before another is asked for.
        if (WooCommerceOrder::invoiceCodeOf($order) === '') {
            $this->resolveAttempt($order);
        }

        $amount = WooCommerceOrder::orderAmount((string) $order->get_total());
        $currency = $order->get_currency();
        $code = WooCommerceOrder::invoiceCodeOf($order);
        $existing = $code !== '' ? $client->retrieveInvoice($code) : null;
        $status = $existing['status'] ?? null;

        if ($existing !== null && $status === 'paid') {
            Plugin::applyInvoice($order, $code, $existing);

            if (! Plugin::waitsForAnotherInvoice($order, $code, $existing)) {
                return $existing;
            }

            $order = WooCommerceOrder::current($order);
        }

        // Missing totals cannot tell us whether the order changed and its invoice should be voided.
        if ($existing !== null && $status === 'open' && (! self::hasInvoiceTotal($existing)
            || ! is_string($existing['hosted_url'] ?? null) || $existing['hosted_url'] === '')) {
            throw new ApiException('The VeliraPay API returned an incomplete checkout invoice.', 200);
        }

        $name = trim($order->get_formatted_billing_full_name());
        $email = $this->customerEmail($order);
        $billing = self::billingDetails($order);
        $customer = self::customerHash($name, $email, $billing);
        $sameAmount = WooCommerceOrder::invoiceAmount($existing['amount'] ?? null) === $amount && ($existing['currency'] ?? null) === $currency;

        // One made before who it was made out to was kept is reused while its amount matches, as it always was.
        if ($existing !== null && $status === 'open' && $sameAmount && in_array(WooCommerceOrder::invoiceCustomerOf($order), ['', $customer], true)) {
            Plugin::applyInvoice($order, $code, $existing);

            return $existing;
        }

        // Validate the replacement before voiding the order's current invoice.
        if ($name === '' && $email === '') {
            throw new InvalidArgumentException(esc_html__('please enter your billing name or email address to pay.', 'velirapay-for-woocommerce'));
        }

        if ($existing !== null && $status === 'open') {
            $kept = $this->voidOutdated($client, $order, $code, $existing, $sameAmount);

            if ($kept !== null) {
                return $kept;
            }
        }

        // An invoice that can no longer be paid is set aside before it is replaced, as an outdated one is before its void.
        if ($existing !== null && $status !== 'open') {
            if ($status === 'paid') {
                (new WooCommerceOrder($order))->rememberEvent(WooCommerceOrder::PAID_INVOICE_REPLACED.$code);
            }

            WooCommerceOrder::setInvoiceAside($order, $code);
        }

        // The invoice the new one replaces: the current one, or the one a replacement that failed to be created set aside.
        $superseded = WooCommerceOrder::supersededInvoiceCodesOf($order);
        $replaced = $code !== '' ? $code : ($superseded === [] ? '' : $superseded[array_key_last($superseded)]);

        $params = [
            'customer_name' => mb_substr($name !== '' ? $name : __('Customer', 'velirapay-for-woocommerce'), 0, 255),
            ...($email !== '' ? ['customer_email' => $email] : []),
            'amount' => $amount,
            'currency' => $currency,
            'memo' => mb_substr(sprintf(
                /* translators: 1: order number, 2: store name */
                __('Order #%1$s at %2$s', 'velirapay-for-woocommerce'),
                $order->get_order_number(),
                wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            ), 0, 500),
            'send_email' => false,
            ...self::returnAddresses($this->get_return_url($order), $order->get_checkout_payment_url()),
        ];

        $invoice = $this->createInvoiceWithBilling($order, $client, $params, self::withStateName($billing), $replaced);

        WooCommerceOrder::rememberInvoice($order, $invoice, $this->mode(), $customer);

        $order->add_order_note(sprintf(
            /* translators: 1: invoice number, 2: hosted page URL */
            __('VeliraPay invoice %1$s created: %2$s', 'velirapay-for-woocommerce'),
            is_scalar($invoice['number'] ?? null) ? (string) $invoice['number'] : '',
            is_scalar($invoice['hosted_url'] ?? null) ? (string) $invoice['hosted_url'] : '',
        ));

        return $invoice;
    }

    /**
     * Find the invoices the order's request whose answer never came back may have made, without sending it again, which
     * would make the invoice had it never reached VeliraPay. Each open one is set aside among the invoices the order
     * replaced, so news of it reaches the order without being taken for its own, and a paid one becomes the order's. The
     * request is forgotten once every invoice that fits it was read and some were found, or none was and it is known to
     * have made none; until then it is kept.
     *
     * @return list<array{id: non-empty-string, status: 'open'|'paid', ...<string, mixed>}> The open and paid invoices found, or none while the order has its own invoice.
     *
     * @throws ApiException when the invoices could not be read, or none fits within the pages read; the request is kept.
     */
    public function unansweredInvoices(WC_Order $order): array
    {
        $attempt = WooCommerceOrder::invoiceAttemptOf($order);

        if ($attempt === null || WooCommerceOrder::invoiceCodeOf($order) !== '') {
            return [];
        }

        [$found, $complete] = $this->invoicesFitting($order, $this->attemptClient($attempt), $attempt);

        if ($found === [] && ! $complete) {
            throw self::undecided();
        }

        $customer = $found === [] ? '' : $this->recoveredCustomer($order, $attempt['body']);

        foreach ($found as $invoice) {
            if ($invoice['status'] === 'open') {
                WooCommerceOrder::setInvoiceAside($order, $invoice['id'], $attempt['mode'], $customer);
            }
        }

        // Remembered after the open ones are set aside, since setting one aside clears the order's own.
        foreach ($found as $invoice) {
            if ($invoice['status'] === 'paid') {
                WooCommerceOrder::rememberInvoice($order, $invoice, $attempt['mode'], $customer);
            }
        }

        if ($complete && ($found !== [] || self::madeNothing($attempt))) {
            WooCommerceOrder::forgetInvoiceAttempt($order);
        }

        return $found;
    }

    /**
     * Get when the invoice of a request whose answer never came back may be looked up without sending it again: an hour
     * after it was last sent, once it can no longer be running.
     *
     * @param  array{key: string, mode: string, time: int, sent: int, replaced: string, body: string}  $attempt
     */
    public static function unansweredLookupDue(array $attempt): int
    {
        return $attempt['sent'] + self::UNANSWERED_MINUTES * MINUTE_IN_SECONDS;
    }

    /**
     * Settle the order's request to create an invoice whose answer never came back, making the invoice it made the order's.
     *
     * While VeliraPay keeps its idempotency key, the request is sent again exactly as it was: VeliraPay answers with the
     * invoice it made, or makes it now. Otherwise the invoice is looked for among the account's. It is taken as made out
     * to the customer, with billing details they may have corrected since, unless their email changed, which VeliraPay
     * sends the receipt to. A request known to have made none is forgotten, so the next one gets an idempotency key of its own.
     *
     * @throws ApiException when what the request did cannot be told yet, so that nothing is created on a guess; it is kept.
     */
    private function resolveAttempt(WC_Order $order): void
    {
        $attempt = WooCommerceOrder::invoiceAttemptOf($order);

        if ($attempt === null) {
            return;
        }

        $client = $this->attemptClient($attempt);

        if (self::keyHeld($attempt)) {
            $invoice = $this->resend($order, $client, $attempt);
        } else {
            $invoice = $this->earlierInvoice($order, $client, $attempt);

            if ($invoice === null && ! self::madeNothing($attempt)) {
                throw self::undecided();
            }
        }

        if ($invoice === null) {
            WooCommerceOrder::forgetInvoiceAttempt($order);

            return;
        }

        WooCommerceOrder::rememberInvoice($order, $invoice, $attempt['mode'], $this->recoveredCustomer($order, $attempt['body']));
    }

    /**
     * Keep an invoice recovered by checkout or polling unless the receipt address changed.
     */
    private function recoveredCustomer(WC_Order $order, string $body): string
    {
        $sent = self::decoded($body);
        $email = $this->customerEmail($order);

        return ($sent['customer_email'] ?? '') === $email
            ? self::customerHash(trim($order->get_formatted_billing_full_name()), $email, self::billingDetails($order))
            : self::customerHash(is_string($sent['customer_name'] ?? null) ? $sent['customer_name'] : '', is_string($sent['customer_email'] ?? null) ? $sent['customer_email'] : '', array_intersect_key($sent, array_flip(self::BILLING_FIELDS)));
    }

    /**
     * Get a client with the key of the mode an unanswered request was sent in, whatever mode the store is in now.
     *
     * @param  array{key: string, mode: string, time: int, sent: int, replaced: string, body: string}  $attempt
     *
     * @throws ApiException when that mode has no key of its own, so the request is neither sent again nor looked up in another mode.
     */
    private function attemptClient(array $attempt): Client
    {
        return $this->clientOf($attempt['mode']) ?? throw self::undecided();
    }

    /**
     * Determine if VeliraPay still keeps an unanswered request's idempotency key, so it can be sent again exactly as it was.
     *
     * @param  array{key: string, mode: string, time: int, sent: int, replaced: string, body: string}  $attempt
     */
    private static function keyHeld(array $attempt): bool
    {
        return $attempt['time'] > time() - self::RESEND_HOURS * HOUR_IN_SECONDS;
    }

    /**
     * Determine if finding no invoice of an unanswered request shows that it made none: VeliraPay no longer keeps its key,
     * which the customer's next try would otherwise send it again under, and it can no longer be running.
     *
     * @param  array{key: string, mode: string, time: int, sent: int, replaced: string, body: string}  $attempt
     */
    private static function madeNothing(array $attempt): bool
    {
        return ! self::keyHeld($attempt) && self::unansweredLookupDue($attempt) <= time();
    }

    /**
     * Send an unanswered request to create the order's invoice again, exactly as it was, under its idempotency key, and get
     * the invoice VeliraPay answers with, or null when it refused the request and so made nothing.
     *
     * When VeliraPay cannot say what the first request did, its invoice is looked for instead. Finding none shows that it
     * made none only then: any other conflict may be the first request still running.
     *
     * @param  array{key: string, mode: string, time: int, sent: int, replaced: string, body: string}  $attempt
     * @return array<string, mixed>|null
     *
     * @throws ApiException when VeliraPay could not be reached, refused the key or failed, so the request is sent again next time.
     */
    private function resend(WC_Order $order, Client $client, array $attempt): ?array
    {
        WooCommerceOrder::markInvoiceAttemptSent($order);

        try {
            return $this->send($client, $attempt['body'], $attempt['key']);
        } catch (ApiException $exception) {
            if ($exception->status === 422) {
                return null;
            }

            if (! $exception->isConflict()) {
                throw $exception;
            }

            $invoice = $this->earlierInvoice($order, $client, $attempt);

            if ($invoice === null && ! $exception->outcomeUnknown()) {
                throw self::undecided();
            }

            return $invoice;
        }
    }

    /**
     * Get a hash of who an invoice is made out to: the customer's name and email and their billing details, as the order gives them.
     *
     * @param  array<array-key, mixed>  $billing
     */
    private static function customerHash(string $name, string $email, array $billing): string
    {
        return sha1((string) wp_json_encode([$name, $email, $billing]));
    }

    /**
     * Get the order's billing details as VeliraPay's invoice takes them: the company, the billing address when it names a
     * country, and the customer's VAT number where a VAT plugin keeps one, each cut to the length VeliraPay allows.
     *
     * @return array{customer_business_name?: string, customer_tax_id?: string, customer_address?: array<string, string>}
     */
    private static function billingDetails(WC_Order $order): array
    {
        $text = static fn (mixed $value, int $length): string => mb_substr(trim(is_scalar($value) ? (string) $value : ''), 0, $length);
        $country = strtoupper($text($order->get_billing_country(), 2));

        $address = $country === '' ? [] : array_filter([
            'line1' => $text($order->get_billing_address_1(), 255),
            'line2' => $text($order->get_billing_address_2(), 255),
            'city' => $text($order->get_billing_city(), 120),
            'postal_code' => $text($order->get_billing_postcode(), 20),
            'state' => $text($order->get_billing_state(), 120),
            'country' => $country,
        ], static fn (string $part): bool => $part !== '');

        $taxId = '';

        foreach (self::TAX_ID_META_KEYS as $key) {
            $taxId = $text($order->get_meta($key), 64);

            if ($taxId !== '') {
                break;
            }
        }

        /**
         * Filters the customer's VAT number or tax ID sent with the order's VeliraPay invoice, for a store that keeps it elsewhere.
         *
         * @param  string  $taxId  The value found under a known VAT plugin's meta key, or an empty string.
         * @param  WC_Order  $order  The order being paid.
         */
        $taxId = $text(apply_filters('velirapay_customer_tax_id', $taxId, $order), 64);

        return array_filter([
            'customer_business_name' => $text($order->get_billing_company(), 255),
            'customer_tax_id' => $taxId,
            'customer_address' => $address,
        ], static fn (string|array $value): bool => $value !== '' && $value !== []);
    }

    /**
     * Give the state of a billing address by its name where WooCommerce keeps it under a code of its own, such as "TR34"
     * for Istanbul or "DE-BE" for Berlin: one with a digit in it, or starting with the country's code. Any other, such as
     * "CA", is the code addresses are written with. It is named only as the address is sent, since the name changes with
     * the language of the page and the customer's details would then seem to have changed.
     *
     * @param  array{customer_business_name?: string, customer_tax_id?: string, customer_address?: array<string, string>}  $billing
     * @return array{customer_business_name?: string, customer_tax_id?: string, customer_address?: array<string, string>}
     */
    private static function withStateName(array $billing): array
    {
        $country = $billing['customer_address']['country'] ?? '';
        $state = $billing['customer_address']['state'] ?? '';

        if (! isset($billing['customer_address']) || $state === '' || (preg_match('/\d/', $state) !== 1 && stripos($state, $country) !== 0)) {
            return $billing;
        }

        $states = WC()->countries->get_states($country);
        $name = is_array($states) && is_string($states[$state] ?? null) ? trim(html_entity_decode($states[$state], ENT_QUOTES, 'UTF-8')) : '';

        if ($name !== '') {
            $billing['customer_address']['state'] = mb_substr($name, 0, 120);
        }

        return $billing;
    }

    /**
     * Create the order's invoice with its billing details, leaving out what VeliraPay will not take: the details it
     * refused, then all of them if it refuses any again. They only go on the invoice and the receipt, so they never stop
     * the payment, and the order notes what was left out.
     *
     * @param  array<string, mixed>  $params
     * @param  array{customer_business_name?: string, customer_tax_id?: string, customer_address?: array<string, string>}  $billing
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    private function createInvoiceWithBilling(WC_Order $order, Client $client, array $params, array $billing, string $replaced): array
    {
        $sent = $billing;

        while (true) {
            try {
                return $this->createInvoice($order, $client, [...$params, ...$sent], $replaced);
            } catch (ApiException $exception) {
                if ($sent === [] || ! self::refusesOnlyBillingDetails($exception)) {
                    throw $exception;
                }

                $refused = array_map(static fn (string $field): string => explode('.', $field)[0], array_keys($exception->errors));
                $kept = $sent === $billing ? array_diff_key($sent, array_flip($refused)) : [];
                // A refusal that names none of the details sent leaves no telling which to drop.
                $kept = $kept === $sent ? [] : $kept;

                $order->add_order_note(sprintf(
                    /* translators: 1: the billing details left out, such as "VAT number, billing address", 2: what VeliraPay said about them */
                    __('VeliraPay did not take some of the billing details, so the invoice was made without these (%1$s): %2$s', 'velirapay-for-woocommerce'),
                    implode(', ', array_intersect_key(self::billingFieldNames(), array_diff_key($sent, $kept))),
                    $exception->getMessage(),
                ));

                $sent = $kept;
            }
        }
    }

    /**
     * Get what each billing detail is called in an order note, by its field.
     *
     * @return array<string, string>
     */
    private static function billingFieldNames(): array
    {
        return [
            'customer_business_name' => __('company', 'velirapay-for-woocommerce'),
            'customer_tax_id' => __('VAT number', 'velirapay-for-woocommerce'),
            'customer_address' => __('billing address', 'velirapay-for-woocommerce'),
        ];
    }

    /**
     * Determine if VeliraPay refused the invoice for its billing details alone, which it can then be made without.
     */
    private static function refusesOnlyBillingDetails(ApiException $exception): bool
    {
        if ($exception->status !== 422 || $exception->errors === []) {
            return false;
        }

        foreach (array_keys($exception->errors) as $field) {
            if (! in_array($field, self::BILLING_FIELDS, true) && ! str_starts_with($field, 'customer_address.')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get the pages the invoice's page offers the customer a way back to: the order-received page once they have paid,
     * the order's own checkout page until then, which works with an emptied cart, each left out where VeliraPay would refuse it.
     *
     * @return array{success_url?: string, cancel_url?: string}
     */
    private static function returnAddresses(string $successUrl, string $cancelUrl): array
    {
        return array_filter(['success_url' => $successUrl, 'cancel_url' => $cancelUrl], self::isPublicAddress(...));
    }

    /**
     * Determine if VeliraPay takes an address as a way back: https, without credentials, on a public host name.
     */
    private static function isPublicAddress(string $url): bool
    {
        $parts = wp_parse_url($url);

        if (! is_array($parts) || strlen($url) > 2048 || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || isset($parts['user'])) {
            return false;
        }

        $host = rtrim(strtolower(trim((string) ($parts['host'] ?? ''), '[]')), '.');

        if (! str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return false;
        }

        foreach (['.localhost', '.local', '.internal', '.home.arpa', '.lan'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get the email the invoice is made out to: the billing email, or, for an order without one, as one created in the
     * admin may be, the account email of the customer it is for.
     */
    private function customerEmail(WC_Order $order): string
    {
        $email = trim($order->get_billing_email());

        if ($email === '' && $order->get_customer_id() > 0) {
            $user = get_userdata($order->get_customer_id());
            $email = $user instanceof WP_User ? trim($user->user_email) : '';
        }

        return $email;
    }

    /**
     * Get what the customer is told when the invoice could not be created: what VeliraPay said about their email or the
     * amount, which they can do something about, or a general notice for anything else.
     */
    private static function refusalNotice(ApiException $exception): string
    {
        if ($exception->status === 422) {
            foreach (['customer_email', 'amount'] as $field) {
                $message = $exception->errors[$field][0] ?? '';

                if ($message !== '') {
                    return self::customerNotice($message);
                }
            }
        }

        return __('The crypto payment could not be started. Please try again or choose another payment method.', 'velirapay-for-woocommerce');
    }

    /**
     * Word a message for the customer at checkout, escaped.
     */
    private static function customerNotice(string $message): string
    {
        return sprintf(
            /* translators: %s: what stopped the payment, such as "Mail cannot be delivered to this address." */
            __('Crypto payment: %s', 'velirapay-for-woocommerce'),
            esc_html($message),
        );
    }

    /**
     * Ask VeliraPay for the order's invoice in a new attempt, recorded on the order before it is sent, so that a checkout
     * retried after an answer that never came back sends exactly this request again rather than another one.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    private function createInvoice(WC_Order $order, Client $client, array $params, string $replaced): array
    {
        $attempt = WooCommerceOrder::startInvoiceAttempt($order, $this->mode(), $replaced, Client::encode($params));

        try {
            return $this->send($client, $attempt['body'], $attempt['key']);
        } catch (ApiException $exception) {
            // Refused for what it asked, so VeliraPay made nothing and the next attempt asks in its own way.
            if ($exception->status === 422) {
                WooCommerceOrder::forgetInvoiceAttempt($order);
            }

            throw $exception;
        }
    }

    /**
     * Send a request to create an invoice, waiting out the same checkout submitted twice, whose first request still holds the key.
     *
     * @param  string  $body  The request's JSON, sent byte for byte, since VeliraPay only answers a key with the invoice it made for the same bytes.
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    private function send(Client $client, string $body, string $key): array
    {
        for ($try = 1; ; $try++) {
            try {
                $invoice = $client->createInvoice($body, $key);
                $sent = self::decoded($body);

                // A replay belongs to the original request, even if the order has changed since.
                if (! in_array($invoice['status'] ?? null, ['open', 'paid'], true) || ! self::hasInvoiceTotal($invoice)
                    || WooCommerceOrder::invoiceAmount($invoice['amount']) !== WooCommerceOrder::invoiceAmount($sent['amount'] ?? null)
                    || $invoice['currency'] !== ($sent['currency'] ?? null)) {
                    throw new ApiException('The VeliraPay API returned an invoice that does not match the checkout request.', 201);
                }

                return $invoice;
            } catch (ApiException $exception) {
                if (! $exception->isConflict() || $exception->outcomeUnknown() || $try >= 3) {
                    throw $exception;
                }

                sleep(1);
            }
        }
    }

    /**
     * Find the invoice an unanswered request made, paid since or still open, among the account's invoices, or null when
     * none fits it.
     *
     * @param  array{key: string, mode: string, time: int, sent: int, replaced: string, body: string}  $attempt
     * @return array<string, mixed>|null
     *
     * @throws ApiException when the invoices could not be read, more than one fits, or none fits within the pages read, so that nothing is created on a guess.
     */
    private function earlierInvoice(WC_Order $order, Client $client, array $attempt): ?array
    {
        [$found, $complete] = $this->invoicesFitting($order, $client, $attempt);

        if (count($found) > 1 || ($found === [] && ! $complete)) {
            throw self::undecided();
        }

        return $found[0] ?? null;
    }

    /**
     * Get the open and paid invoices among the account's that fit an unanswered request, and whether every invoice that
     * could fit it was read.
     *
     * The invoices are read without a status, so one paid while they are read is not missed, a page of a hundred at a
     * time. The request's own body tells its invoice: the exact customer name and email, the amount and currency, the memo
     * and the return addresses. An invoice the order already knows is never it.
     *
     * @param  array{key: string, mode: string, time: int, sent: int, replaced: string, body: string}  $attempt
     * @return array{0: list<array{id: non-empty-string, status: 'open'|'paid', ...<string, mixed>}>, 1: bool}
     *
     * @throws ApiException when the invoices could not be read.
     */
    private function invoicesFitting(WC_Order $order, Client $client, array $attempt): array
    {
        // Search the original text at VeliraPay, then compare the details as WordPress sanitizes them on the way back.
        $original = self::decoded($attempt['body']);
        $term = $original['customer_email'] ?? $original['customer_name'] ?? '';
        $sent = Payload::sanitize($original);
        $known = [WooCommerceOrder::invoiceCodeOf($order), ...WooCommerceOrder::supersededInvoiceCodesOf($order)];
        $found = [];
        $complete = false;

        for ($page = 1; $page <= self::LOOKUP_PAGES && ! $complete; $page++) {
            $listed = $client->invoicesMatching(is_string($term) ? $term : '', $page);
            $complete = count($listed) < Client::LISTED;

            foreach ($listed as $invoice) {
                if (! self::hasInvoiceTotal($invoice)) {
                    throw self::undecided();
                }

                if (WooCommerceOrder::invoiceAmount($invoice['amount']) !== WooCommerceOrder::invoiceAmount($sent['amount'] ?? null)) {
                    continue;
                }

                foreach (['currency', 'memo', 'success_url', 'cancel_url', 'customer_name', 'customer_email'] as $field) {
                    if (isset($sent[$field]) && ! array_key_exists($field, $invoice)) {
                        throw self::undecided();
                    }

                    if (self::asStored($invoice[$field] ?? null) !== self::asStored($sent[$field] ?? null)) {
                        continue 2;
                    }
                }

                $code = $invoice['id'] ?? null;
                $status = $invoice['status'] ?? null;

                if (! is_string($code) || $code === '' || in_array($code, $known, true) || ($found[$code]['status'] ?? null) === 'paid') {
                    continue;
                }

                // A new invoice can push the same match onto the next page, where its status may have changed.
                if ($status === 'void') {
                    unset($found[$code]);
                } elseif ($status === 'open' || $status === 'paid') {
                    /** @var array{id: non-empty-string, status: 'open'|'paid', ...<string, mixed>} $invoice */
                    $found[$code] = $invoice;
                }
            }
        }

        return [array_values($found), $complete];
    }

    /**
     * Get what stops a checkout while what an unanswered request to create its invoice did cannot be told.
     */
    private static function undecided(): ApiException
    {
        return new ApiException(esc_html__('VeliraPay may already hold an invoice for this order and it could not be told apart. Check the open invoices in the VeliraPay dashboard before the customer tries again.', 'velirapay-for-woocommerce'), 409);
    }

    /**
     * Decode a request body sent as JSON.
     *
     * @return array<array-key, mixed>
     */
    private static function decoded(string $body): array
    {
        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Void an outdated invoice or return the invoice a payment kept.
     *
     * @param  array<string, mixed>  $invoice  The invoice as the API last described it.
     * @param  bool  $sameAmount  Whether only the customer's details changed, the amount and currency still matching.
     * @return array<string, mixed>|null
     *
     * @throws ApiException when it could not be voided for another reason, so it is not left payable beside a new one.
     */
    private function voidOutdated(Client $client, WC_Order $order, string $code, array $invoice, bool $sameAmount): ?array
    {
        // A void's webhook can arrive before the API answers.
        WooCommerceOrder::setInvoiceAside($order, $code);

        try {
            $current = $client->voidOrRetrieveInvoice($code);
        } finally {
            if (($current['status'] ?? null) !== 'void') {
                WooCommerceOrder::restoreInvoice($order, $code, is_scalar($invoice['hosted_url'] ?? null) ? (string) $invoice['hosted_url'] : '');
            }
        }

        if ($current['status'] === 'void') {
            return null;
        }

        Plugin::applyInvoice($order, $code, $current);

        if ($current['status'] === 'paid') {
            return $current;
        }

        $order->add_order_note($sameAmount
            ? sprintf(
                /* translators: %s: invoice code */
                __('The customer\'s details on the order changed, but VeliraPay invoice %s already has a payment on its way, so it was kept with the details it was made out to.', 'velirapay-for-woocommerce'),
                $code,
            )
            : sprintf(
                /* translators: 1: invoice code, 2: order total and currency */
                __('The order now comes to %2$s, but VeliraPay invoice %1$s already has a payment on its way, so it was kept rather than replaced. Check the amount once it is paid.', 'velirapay-for-woocommerce'),
                $code,
                WooCommerceOrder::orderAmount((string) $order->get_total()).' '.$order->get_currency(),
            ));

        return $invoice;
    }

    /**
     * Keep a posted key only when it has its mode's prefix, and ask VeliraPay about a new one. The key is saved whatever
     * VeliraPay answers, with an error on the settings page when it refuses the key.
     */
    private function validateKey(string $key, mixed $value, string $prefix): string
    {
        $saved = $this->get_option($key);
        $apiKey = $this->validatePrefixed($key, $value, $prefix);

        if ($apiKey !== '' && $apiKey !== trim($saved)) {
            Plugin::forgetRefusals((string) Client::modeOf($apiKey));
            $this->checkKey($key, $apiKey);
        }

        return $apiKey;
    }

    /**
     * Ask VeliraPay about a key: the account, which needs no permission, tells a valid key from a revoked one or one
     * refused from this site's address, and the invoices list needs invoices:read. Whether it may create invoices only
     * shows when the checkout first tries, which the admin notices then report. A VeliraPay that cannot be reached is
     * not taken as a refusal.
     */
    private function checkKey(string $key, string $apiKey): void
    {
        $client = new Client($apiKey, Plugin::httpTransport(), Plugin::userAgent());

        try {
            $client->request('GET', 'account');
            $client->request('GET', 'invoices?per_page=1', expectList: true);
        } catch (ApiException $exception) {
            if ($exception->status === 0 || $exception->status === 429 || $exception->status >= 500) {
                return;
            }

            $this->settingsError(sprintf(
                /* translators: 1: field name, 2: VeliraPay's message */
                __('VeliraPay refused the %1$s: %2$s It was saved anyway; check it under Developers → API keys in the VeliraPay dashboard.', 'velirapay-for-woocommerce'),
                $this->fieldTitle($key),
                $exception->getMessage(),
            ));
        }
    }

    /**
     * Keep a posted value only when it, or each comma-separated item of it, has the expected prefix.
     */
    private function validatePrefixed(string $key, mixed $value, string $prefix, bool $list = false): string
    {
        $value = is_string($value) ? sanitize_text_field(wp_unslash($value)) : '';
        $items = $list ? Signature::parseSecrets($value) : [$value];

        foreach ($items as $item) {
            if ($item !== '' && ! str_starts_with($item, $prefix)) {
                $this->settingsError(sprintf(
                    /* translators: 1: field name, 2: expected prefix */
                    __('%1$s was not saved: it must start with %2$s.', 'velirapay-for-woocommerce'),
                    $this->fieldTitle($key),
                    $prefix,
                ));

                return $this->get_option($key);
            }
        }

        return $list ? implode(',', $items) : $value;
    }

    /**
     * Get a settings field's title, such as "Live API key".
     */
    private function fieldTitle(string $key): string
    {
        $field = $this->form_fields[$key] ?? null;

        return is_array($field) && is_string($field['title'] ?? null) ? $field['title'] : $key;
    }

    /**
     * Show an error on the settings screen; a REST update of the settings has no screen to show it on.
     */
    private function settingsError(string $message): void
    {
        if (class_exists(WC_Admin_Settings::class)) {
            WC_Admin_Settings::add_error($message);
        }
    }
}
