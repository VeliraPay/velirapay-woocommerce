<?php

declare(strict_types=1);

namespace VeliraPay\WooCommerce\Api;

use Closure;
use InvalidArgumentException;

defined('ABSPATH') || exit;

/**
 * Calls the VeliraPay API through an HTTP transport handed in, so it runs without WordPress in tests.
 */
final class Client
{
    /**
     * Where the API lives.
     */
    public const BASE_URL = 'https://api.velirapay.com';

    /**
     * How many seconds a request may take.
     */
    public const TIMEOUT = 15;

    /**
     * How many invoices a list asks for, the most the API gives at once.
     */
    public const LISTED = 100;

    /**
     * The prefix of a live API key.
     */
    public const LIVE_PREFIX = 'vp_live_';

    /**
     * The prefix of a test API key.
     */
    public const TEST_PREFIX = 'vp_test_';

    /**
     * Create a new client.
     *
     * @param  Closure(string, string, array<string, string>, string|null, int): array{status: int, body: string}  $transport  Sends one request, given the method, URL, headers, body and timeout.
     *
     * @throws InvalidArgumentException
     */
    public function __construct(
        private string $apiKey,
        private Closure $transport,
        private string $userAgent,
        private string $baseUrl = self::BASE_URL,
    ) {
        if (self::modeOf($apiKey) === null) {
            throw new InvalidArgumentException('A VeliraPay API key starts with vp_live_ or vp_test_.');
        }
    }

    /**
     * Get the mode a key works in from its prefix: "live", "test", or null for a key the API would refuse.
     */
    public static function modeOf(string $apiKey): ?string
    {
        return match (true) {
            str_starts_with($apiKey, self::LIVE_PREFIX) => 'live',
            str_starts_with($apiKey, self::TEST_PREFIX) => 'test',
            default => null,
        };
    }

    /**
     * Determine if the client works in test mode, on the test networks.
     */
    public function isTestMode(): bool
    {
        return self::modeOf($this->apiKey) === 'test';
    }

    /**
     * Create an invoice.
     *
     * @param  array<string, mixed>|string  $params  The invoice's details, or the JSON they were encoded to, sent byte for byte.
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    public function createInvoice(array|string $params, string $idempotencyKey): array
    {
        $invoice = $this->request('POST', 'invoices', $params, $idempotencyKey);

        if (! is_string($invoice['id'] ?? null) || $invoice['id'] === ''
            || ! is_string($invoice['hosted_url'] ?? null) || $invoice['hosted_url'] === '') {
            throw new ApiException('The VeliraPay API returned an incomplete checkout invoice.', 201);
        }

        return $invoice;
    }

    /**
     * Encode a request body as the client sends it.
     *
     * @param  array<string, mixed>  $body
     */
    public static function encode(array $body): string
    {
        return (string) wp_json_encode($body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Retrieve an invoice by its code.
     *
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    public function retrieveInvoice(string $code): array
    {
        $invoice = $this->request('GET', 'invoices/'.self::segment($code));

        if (($invoice['id'] ?? null) !== $code || ! in_array($invoice['status'] ?? null, ['open', 'paid', 'void'], true)) {
            throw new ApiException('The VeliraPay API did not return the requested invoice and its status.', 200);
        }

        if ($invoice['status'] === 'paid' && ! Payload::hasPaymentDetails($invoice)) {
            throw new ApiException('The VeliraPay API did not identify the charge that paid the invoice.', 200);
        }

        return $invoice;
    }

    /**
     * List a page of the invoices, of every status, whose number, customer name or customer email holds a term, newest
     * first, a hundred to a page.
     *
     * @return list<array<array-key, mixed>>
     *
     * @throws ApiException
     */
    public function invoicesMatching(string $search, int $page): array
    {
        $invoices = $this->request('GET', 'invoices?'.http_build_query(['search' => $search, 'per_page' => self::LISTED, 'page' => $page], '', '&', PHP_QUERY_RFC3986), expectList: true);

        // A shorter page ends the search, so dropping even one unreadable row could hide a paid invoice.
        $byCode = [];

        foreach ($invoices as $invoice) {
            if (! is_array($invoice) || ! is_string($invoice['id'] ?? null) || $invoice['id'] === ''
                || isset($byCode[$invoice['id']]) || ! in_array($invoice['status'] ?? null, ['open', 'paid', 'void'], true)
                || ($invoice['status'] === 'paid' && ! Payload::hasPaymentDetails($invoice))) {
                throw new ApiException('The VeliraPay API returned an unreadable invoice list.', 200);
            }

            $byCode[$invoice['id']] = $invoice;
        }

        return array_values($byCode);
    }

    /**
     * A 409 may mean an invoice was paid, already voided or still being paid.
     *
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    public function voidOrRetrieveInvoice(string $code): array
    {
        try {
            return $this->voidInvoice($code);
        } catch (ApiException $exception) {
            if (! $exception->isConflict()) {
                throw $exception;
            }

            return $this->retrieveInvoice($code);
        }
    }

    /**
     * Void an open invoice so it can no longer be paid.
     *
     * @return array<string, mixed>
     *
     * @throws ApiException
     */
    public function voidInvoice(string $code): array
    {
        $invoice = $this->request('POST', 'invoices/'.self::segment($code).'/void');

        if (($invoice['id'] ?? null) !== $code || ($invoice['status'] ?? null) !== 'void') {
            throw new ApiException('The VeliraPay API did not confirm that the invoice was voided.', 200);
        }

        return $invoice;
    }

    /**
     * List the coins on offer in the key's mode, priced in a currency: whether the account takes each, and the lowest
     * price each can be charged at.
     *
     * @param  int  $timeout  How many seconds to wait, shorter than usual where a page is waiting.
     * @return array<array-key, mixed>
     *
     * @throws ApiException
     */
    public function listAssets(string $currency, int $timeout = self::TIMEOUT): array
    {
        return $this->request('GET', 'assets?currency='.rawurlencode($currency), timeout: $timeout, expectList: true);
    }

    /**
     * Send a request and return the object the API answered with.
     *
     * @param  array<string, mixed>|string|null  $body  The body, or the JSON it was encoded to, sent byte for byte.
     * @param  int  $timeout  How many seconds the request may take.
     * @param  bool  $expectList  Require a JSON array, since an empty object must not end invoice recovery.
     * @return ($expectList is true ? list<mixed> : array<string, mixed>)
     *
     * @throws ApiException
     */
    public function request(string $method, string $path, array|string|null $body = null, ?string $idempotencyKey = null, int $timeout = self::TIMEOUT, bool $expectList = false): array
    {
        $headers = [
            'Authorization' => 'Bearer '.$this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => $this->userAgent,
        ];

        $encoded = is_array($body) ? self::encode($body) : $body;

        if ($encoded !== null) {
            $headers['Content-Type'] = 'application/json';
        }

        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        $url = rtrim($this->baseUrl, '/').'/v1/'.ltrim($path, '/');
        $response = ($this->transport)($method, $url, $headers, $encoded, $timeout);

        $answer = json_decode($response['body']);
        $decoded = $answer instanceof \stdClass ? Payload::sanitize((array) $answer) : [];

        if ($response['status'] < 200 || $response['status'] >= 300) {
            // Built before the throw, whose arguments are checked for escaping: fromResponse() escapes the API's message itself.
            $exception = ApiException::fromResponse($response['status'], $decoded);

            throw $exception;
        }

        $data = $decoded['data'] ?? null;

        $raw = $answer instanceof \stdClass ? ($answer->data ?? null) : null;

        if (! is_array($data) || ! ($expectList ? is_array($raw) : $raw instanceof \stdClass)) {
            throw new ApiException('The VeliraPay API answered without the expected object.', (int) $response['status']);
        }

        if ($expectList) {
            return array_values($data);
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * Make an object's code safe to put in a path.
     *
     * @throws InvalidArgumentException
     */
    private static function segment(string $code): string
    {
        if (trim($code) === '') {
            throw new InvalidArgumentException('An invoice code is required.');
        }

        return rawurlencode($code);
    }
}
