<?php

declare(strict_types=1);

// Every file of the plugin stops unless WordPress, which defines it, loaded it.
define('ABSPATH', dirname(__DIR__).'/');

require __DIR__.'/../vendor/autoload.php';

// The pure classes translate their order notes with WordPress's __(), which is all they need from it.
if (! function_exists('__')) {
    function __(string $text, string $domain = 'default'): string
    {
        return $text;
    }
}

// Checkout tests replace WordPress storage and HTTP without loading a store or reaching the network.
if (! class_exists('WC_Payment_Gateway')) {
    class WC_Payment_Gateway
    {
        public array $settings = [];

        public array $form_fields = [];

        public string $enabled = 'yes';

        public function get_option(string $key): string
        {
            return $this->settings[$key] ?? '';
        }

        public function get_return_url(WC_Order $order): string
        {
            return home_url('/checkout/order-received/'.$order->get_id().'/?key='.$order->get_order_key());
        }

        public function is_available(): bool
        {
            return $this->enabled === 'yes';
        }

        public function get_field_key(string $key): string
        {
            return 'woocommerce_velirapay_'.$key;
        }
    }
}

if (! class_exists('WC_Admin_Settings')) {
    class WC_Admin_Settings
    {
        public static function add_error(string $text): void
        {
            $GLOBALS['velirapay_test_settings_errors'][] = $text;
        }
    }
}

if (! class_exists('WC_Meta_Data')) {
    class WC_Meta_Data
    {
        public function __construct(private array $meta = []) {}

        public function __get(string $key): mixed
        {
            return $this->meta[$key] ?? null;
        }
    }
}

if (! class_exists('WP_User')) {
    class WP_User
    {
        public string $user_email = '';
    }
}

if (! class_exists('WC_Cart')) {
    class WC_Cart
    {
        private string $total = '0';

        public function get_total(string $context = 'view'): string
        {
            return $this->total;
        }

        public function set_total(string $value): void
        {
            $this->total = $value;
        }
    }
}

// WooCommerce's base class of the block checkout's payment methods.
if (! class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
    abstract class VeliraPayTestPaymentMethodType
    {
        protected $name = '';

        protected $settings = [];
    }

    class_alias(VeliraPayTestPaymentMethodType::class, 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType');
}

if (! class_exists('WC_Order')) {
    class WC_Order
    {
        /**
         * Every meta key's values, in the order they were added, as WooCommerce keeps several rows under one key.
         */
        private array $meta = [];

        private string $status = 'pending';

        private string $total = '49.90';

        private string $currency = 'EUR';

        private string $billingEmail = 'grace@example.com';

        private int $customerId = 0;

        private string $createdVia = 'checkout';

        private ?DateTime $dateCreated = null;

        private ?DateTime $datePaid = null;

        private string $transactionId = '';

        private string $paymentMethod = 'velirapay';

        public array $notes = [];

        public function __construct(private int $id = 0) {}

        public function get_id(): int
        {
            return $this->id;
        }

        public function get_order_number(): string
        {
            return (string) $this->id;
        }

        public function get_order_key(): string
        {
            return 'wc_order_example';
        }

        public function get_checkout_payment_url(): string
        {
            return home_url('/checkout/order-pay/'.$this->id.'/?pay_for_order=true&key='.$this->get_order_key());
        }

        public function get_formatted_billing_full_name(): string
        {
            return 'Grace Hopper';
        }

        public function get_billing_email(): string
        {
            return $this->billingEmail;
        }

        public function set_billing_email(string $email): void
        {
            $this->billingEmail = $email;
        }

        /**
         * The billing company and address, by WooCommerce's field names without the billing_ prefix.
         *
         * @var array<string, string>
         */
        private array $billing = [];

        public function set_billing_company(string $value): void
        {
            $this->billing['company'] = $value;
        }

        public function set_billing_address_1(string $value): void
        {
            $this->billing['address_1'] = $value;
        }

        public function set_billing_city(string $value): void
        {
            $this->billing['city'] = $value;
        }

        public function set_billing_postcode(string $value): void
        {
            $this->billing['postcode'] = $value;
        }

        public function set_billing_country(string $value): void
        {
            $this->billing['country'] = $value;
        }

        public function get_billing_company(): string
        {
            return $this->billing['company'] ?? '';
        }

        public function get_billing_address_1(): string
        {
            return $this->billing['address_1'] ?? '';
        }

        public function get_billing_address_2(): string
        {
            return $this->billing['address_2'] ?? '';
        }

        public function get_billing_city(): string
        {
            return $this->billing['city'] ?? '';
        }

        public function get_billing_postcode(): string
        {
            return $this->billing['postcode'] ?? '';
        }

        public function set_billing_state(string $value): void
        {
            $this->billing['state'] = $value;
        }

        public function get_billing_state(): string
        {
            return $this->billing['state'] ?? '';
        }

        public function get_billing_country(): string
        {
            return $this->billing['country'] ?? '';
        }

        public function get_customer_id(): int
        {
            return $this->customerId;
        }

        public function set_customer_id(int $id): void
        {
            $this->customerId = $id;
        }

        public function get_total(): string
        {
            return $this->total;
        }

        public function set_total(string $total): void
        {
            $this->total = $total;
        }

        public function get_currency(): string
        {
            return $this->currency;
        }

        public function set_currency(string $currency): void
        {
            $this->currency = $currency;
        }

        public function get_created_via(): string
        {
            return $this->createdVia;
        }

        public function set_created_via(string $value): void
        {
            $this->createdVia = $value;
        }

        public function get_date_created(): ?DateTime
        {
            return $this->dateCreated;
        }

        public function set_date_created(string $value): void
        {
            $this->dateCreated = new DateTime($value);
        }

        public function get_meta(string $key = '', bool $single = true): mixed
        {
            $values = $this->meta[$key] ?? [];

            if ($single) {
                return $values === [] ? '' : $values[0];
            }

            return array_map(static fn (mixed $value): WC_Meta_Data => new WC_Meta_Data(['key' => $key, 'value' => $value]), $values);
        }

        public function update_meta_data(string $key, mixed $value): void
        {
            $this->meta[$key] = [$value];
        }

        public function add_meta_data(string $key, mixed $value, bool $unique = false): void
        {
            $this->meta[$key][] = $value;
        }

        public function delete_meta_data(string $key): void
        {
            unset($this->meta[$key]);
        }

        public function delete_meta_data_value(string $key, mixed $value): void
        {
            $this->meta[$key] = array_values(array_filter($this->meta[$key] ?? [], static fn (mixed $kept): bool => $kept !== $value));

            if ($this->meta[$key] === []) {
                unset($this->meta[$key]);
            }
        }

        public function save(): int
        {
            return $this->id;
        }

        public function read_meta_data(bool $force = false): void {}

        public function get_status(): string
        {
            return $this->status;
        }

        public function set_status(string $status): void
        {
            $this->status = $status;
        }

        public function update_status(string $status, string $note = ''): bool
        {
            $this->status = $status;

            if ($note !== '') {
                $this->notes[] = $note;
            }

            return true;
        }

        // As WooCommerce does: only an order waiting for payment, or a cancelled one, is moved on, and it gets a payment date.
        public function payment_complete(string $transactionId = ''): bool
        {
            if (! in_array($this->status, ['on-hold', 'pending', 'failed', 'cancelled'], true)) {
                return false;
            }

            $this->transactionId = $transactionId;
            $this->datePaid ??= new DateTime;
            $this->status = 'processing';

            return true;
        }

        public function get_transaction_id(): string
        {
            return $this->transactionId;
        }

        public function has_status(string|array $status): bool
        {
            return in_array($this->status, (array) $status, true);
        }

        public function get_payment_method(): string
        {
            return $this->paymentMethod;
        }

        public function set_payment_method(string $method): void
        {
            $this->paymentMethod = $method;
        }

        public function is_paid(): bool
        {
            return in_array($this->status, ['processing', 'completed'], true);
        }

        public function get_date_paid(): ?DateTime
        {
            return $this->datePaid;
        }

        public function set_date_paid(string $value): void
        {
            $this->datePaid = new DateTime($value);
        }

        public function add_order_note(string $note): int
        {
            $this->notes[] = $note;

            return count($this->notes);
        }
    }
}

function wc_get_is_paid_statuses(): array
{
    return ['processing', 'completed'];
}

function wc_get_order(int $id): WC_Order|false
{
    return $GLOBALS['velirapay_test_orders'][$id] ?? false;
}

function clean_post_cache(int $id): void {}

function wc_get_order_notes(array $args): array
{
    $order = $GLOBALS['velirapay_test_orders'][$args['order_id'] ?? 0] ?? null;

    return $order instanceof WC_Order ? array_map(static fn (string $note): stdClass => (object) ['content' => $note], $order->notes) : [];
}

function wc_format_decimal(string $value, int $decimals): string
{
    return number_format((float) $value, $decimals, '.', '');
}

function wc_add_notice(string $message, string $type = 'success'): void
{
    $GLOBALS['velirapay_test_notices'][$type][] = ['notice' => $message, 'data' => []];
}

function wc_get_notices(string $type = ''): array
{
    return $GLOBALS['velirapay_test_notices'][$type] ?? [];
}

function get_bloginfo(string $show): string
{
    return 'Example store';
}

function wp_specialchars_decode(string $text, int $quoteStyle): string
{
    return html_entity_decode($text, $quoteStyle);
}

// As WordPress does, an entity already in the text is left as it is, so text escaped twice reads the same.
function esc_html(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8', false);
}

function wp_unslash(string|array $value): string|array
{
    return is_array($value) ? array_map('wp_unslash', $value) : stripslashes($value);
}

// As WordPress's _sanitize_text_fields() does: no tags, no line breaks or runs of whitespace, nothing around the text, and
// no percent-encoded octets.
function sanitize_text_field(mixed $text): string
{
    if (is_array($text) || is_object($text)) {
        return '';
    }

    $filtered = (string) $text;

    if (str_contains($filtered, '<')) {
        $filtered = strip_tags($filtered);
    }

    $filtered = trim((string) preg_replace('/[\r\n\t ]+/', ' ', $filtered));
    $found = false;

    while (preg_match('/%[a-f0-9]{2}/i', $filtered, $match) === 1) {
        $filtered = str_replace($match[0], '', $filtered);
        $found = true;
    }

    return $found ? trim((string) preg_replace('/ +/', ' ', $filtered)) : $filtered;
}

function esc_attr(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES);
}

function esc_html__(string $text, string $domain = 'default'): string
{
    return htmlspecialchars($text, ENT_QUOTES);
}

function esc_url(string $url): string
{
    return htmlspecialchars($url, ENT_QUOTES);
}

function wp_json_encode(mixed $value, int $flags = 0, int $depth = 512): string|false
{
    return json_encode($value, $flags, $depth);
}

// As WordPress does for a URL it stores: nothing a URL cannot hold, and only the protocols allowed.
function esc_url_raw(string $url, ?array $protocols = null): string
{
    $url = trim((string) preg_replace('~[^a-z0-9\-._\~:/?#\[\]@!$&\'()*+,;=%]~i', '', $url));

    return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), $protocols ?? ['http', 'https'], true) ? $url : '';
}

function wp_kses_post(string $text): string
{
    return $text;
}

function admin_url(string $path = ''): string
{
    return 'https://store.example/wp-admin/'.$path;
}

function current_user_can(string $capability): bool
{
    return true;
}

function home_url(string $path = ''): string
{
    return ($GLOBALS['velirapay_test_home'] ?? 'https://store.example').$path;
}

function wp_parse_url(string $url, int $component = -1): mixed
{
    return parse_url($url, $component);
}

function wc_get_logger(): object
{
    return new class
    {
        public function error(string $message, array $context): void
        {
            $GLOBALS['velirapay_test_logs'][] = $message;
        }

        public function warning(string $message, array $context): void
        {
            $GLOBALS['velirapay_test_logs'][] = $message;
        }
    };
}

function wp_remote_request(string $url, array $args): array|WP_Error
{
    return ($GLOBALS['velirapay_test_http'])($url, $args);
}

function is_wp_error(mixed $value): bool
{
    return $value instanceof WP_Error;
}

if (! class_exists('WP_Error')) {
    class WP_Error
    {
        public function __construct(private string $message = '') {}

        public function get_error_message(): string
        {
            return $this->message;
        }
    }
}

function wp_remote_retrieve_response_code(array $response): int
{
    return $response['status'];
}

function wp_remote_retrieve_body(array $response): string
{
    return $response['body'];
}

define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);
define('MINUTE_IN_SECONDS', 60);
define('WEEK_IN_SECONDS', 604800);

function wc_get_orders(array $args): array
{
    $orders = array_filter($GLOBALS['velirapay_test_orders'] ?? [], static function (WC_Order $order) use ($args): bool {
        if (isset($args['meta_key'])) {
            $values = array_map(static fn (WC_Meta_Data $meta): mixed => $meta->value, $order->get_meta($args['meta_key'], false));

            return in_array($args['meta_value'] ?? null, $values, true);
        }

        return $order->has_status($args['status']);
    });
    $result = ($args['return'] ?? null) === 'ids' ? array_keys($orders) : array_values($orders);

    return ($args['limit'] ?? -1) === -1 ? $result : array_slice($result, 0, $args['limit']);
}

/**
 * Keep each callback by its hook, for a test that fires the hooks the plugin registers.
 */
function add_action(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
{
    $GLOBALS['velirapay_test_hooks'][$hook][] = [$callback, $acceptedArgs];

    return true;
}

function add_filter(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
{
    return add_action($hook, $callback, $priority, $acceptedArgs);
}

/**
 * Pass a value through the filter a test set under $GLOBALS['velirapay_test_filters'][$hook], or leave it as it is.
 */
function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
{
    $filter = $GLOBALS['velirapay_test_filters'][$hook] ?? null;

    return $filter instanceof Closure ? $filter($value, ...$args) : $value;
}

function WC(): object
{
    return new class
    {
        public ?WC_Cart $cart;

        public object $countries;

        public function __construct()
        {
            $this->cart = $GLOBALS['velirapay_test_cart'] ?? null;

            // As WooCommerce does, it answers false for a country it keeps no states of.
            $this->countries = new class
            {
                public function get_states(string $country): array|false
                {
                    return $GLOBALS['velirapay_test_states'][$country] ?? false;
                }
            };
        }

        public function payment_gateways(): object
        {
            return new class
            {
                public function payment_gateways(): array
                {
                    return ['velirapay' => $GLOBALS['velirapay_test_gateway']];
                }
            };
        }

        public function api_request_url(string $request, ?bool $ssl = null): string
        {
            return ($ssl === true ? 'https' : 'http').'://store.example/wc-api/'.$request.'/';
        }
    };
}

function get_woocommerce_currency(): string
{
    return $GLOBALS['velirapay_test_currency'] ?? 'EUR';
}

function get_query_var(string $name, mixed $default = ''): mixed
{
    return $GLOBALS['velirapay_test_query_vars'][$name] ?? $default;
}

function absint(mixed $value): int
{
    return abs((int) $value);
}

function get_userdata(int $id): WP_User|false
{
    return $GLOBALS['velirapay_test_users'][$id] ?? false;
}

function get_option(string $name, mixed $default = false): mixed
{
    return $GLOBALS['velirapay_test_options'][$name] ?? $default;
}

function update_option(string $name, mixed $value, mixed $autoload = null): bool
{
    $GLOBALS['velirapay_test_options'][$name] = $value;

    return true;
}

function delete_option(string $name): bool
{
    unset($GLOBALS['velirapay_test_options'][$name]);

    return true;
}

function get_transient(string $name): mixed
{
    return $GLOBALS['velirapay_test_transients'][$name] ?? false;
}

function set_transient(string $name, mixed $value, int $expiration = 0): bool
{
    $GLOBALS['velirapay_test_transients'][$name] = $value;

    return true;
}

function delete_transient(string $name): bool
{
    unset($GLOBALS['velirapay_test_transients'][$name]);

    return true;
}

function wp_next_scheduled(string $hook, array $args = []): int|false
{
    foreach ($GLOBALS['velirapay_test_events'] ?? [] as [$timestamp, $scheduledHook, $scheduledArgs]) {
        if ($scheduledHook === $hook && $scheduledArgs === $args) {
            return $timestamp;
        }
    }

    return false;
}

// As WordPress does, the same hook with the same arguments is not scheduled twice within ten minutes.
function wp_schedule_single_event(int $timestamp, string $hook, array $args = []): bool
{
    foreach ($GLOBALS['velirapay_test_events'] ?? [] as [$scheduled, $scheduledHook, $scheduledArgs]) {
        if ($scheduledHook === $hook && $scheduledArgs === $args && abs($scheduled - $timestamp) < 600) {
            return false;
        }
    }

    $GLOBALS['velirapay_test_schedule'][$hook] = $timestamp;
    $GLOBALS['velirapay_test_events'][] = [$timestamp, $hook, $args];

    return true;
}

function wp_clear_scheduled_hook(string $hook, array $args = []): int
{
    unset($GLOBALS['velirapay_test_schedule'][$hook]);
    $GLOBALS['velirapay_test_events'] = array_values(array_filter($GLOBALS['velirapay_test_events'] ?? [], static fn (array $event): bool => $event[1] !== $hook || $event[2] !== $args));

    return 1;
}

function wp_unschedule_hook(string $hook): int
{
    unset($GLOBALS['velirapay_test_schedule'][$hook]);
    $GLOBALS['velirapay_test_events'] = array_values(array_filter($GLOBALS['velirapay_test_events'] ?? [], static fn (array $event): bool => $event[1] !== $hook));

    return 1;
}

function wp_add_privacy_policy_content(string $pluginName, string $policyText): void
{
    $GLOBALS['velirapay_test_privacy'][] = [$pluginName, $policyText];
}

function get_post_type(int $postId): string|false
{
    return isset($GLOBALS['velirapay_test_orders'][$postId]) ? 'shop_order' : false;
}

if (! class_exists('WP_Screen')) {
    class WP_Screen
    {
        public function __construct(public string $id = '') {}
    }
}

function get_current_screen(): ?WP_Screen
{
    return new WP_Screen($GLOBALS['velirapay_test_screen'] ?? 'woocommerce_page_wc-settings');
}
