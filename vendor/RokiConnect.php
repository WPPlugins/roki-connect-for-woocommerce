<?php

declare(strict_types=1);

/**
 * ROKI Connect - PHP client.
 *
 * Based on the client generated from openapi.yaml v3.0.0, with the refund-requests endpoint.
 * Client version 3.0.0, build 4f9c27b-refund-requests - compare the build against yours before
 * deciding whether your copy is current. No dependencies beyond ext-curl and ext-json.
 *
 *   $roki = new RokiConnect(getenv('ROKI_SECRET_KEY'));
 *   $payment = $roki->createPayment([
 *       'amount' => 150.00,
 *       'external_reference' => (string) $order->id,
 *       'name' => "Order #{$order->id}",
 *   ]);
 *   header('Location: ' . $payment['checkout_url']);
 *
 * The environment is the key: sk_test_ is sandbox, sk_live_ is production. Same routes.
 */
final class RokiConnect
{
    /**
     * This client's own version. Plain semver, and it must stay plain semver.
     *
     * Plugins compare this against a minimum with version_compare(), which reads semver build
     * metadata as an unknown prerelease - lower than the bare version. A VERSION of
     * '3.0.0+build.4f9c27b' makes version_compare('3.0.0+build.4f9c27b', '3.0.0', '>=') false, so the
     * WooCommerce and GiveWP plugins told the merchant to update an SDK that was already current,
     * in an admin notice that never went away. The fingerprint goes in BUILD instead.
     */
    public const VERSION = '3.0.0';

    /**
     * Fingerprint of the contract, the alias map and the generator templates this file came out of.
     *
     * Not a version and never compared as one: it does not order anything. It answers a different
     * question - are these two copies the same file? Different BUILD, different file. It rides
     * along in the User-Agent, which is free text nobody sorts.
     */
    public const BUILD = '4f9c27b-refund-requests';

    /** The openapi.yaml version this file was generated from. */
    public const API_VERSION = '3.0.0';

    private string $key;
    private string $base;
    private int $timeout;
    private bool $strict;
    private string $language;
    /** @var null|callable(list<string>, string, string): void */
    private $onWarnings;

    /**
     * @param bool $strict Reject unknown fields before sending. Leave this on: the API answers
     *                     201 to a misspelled field and ignores it, so a typo becomes a silent
     *                     bug in production instead of an error in development.
     * @param null|callable(list<string>, string, string): void $onWarnings
     *                     Called with (warnings, method, path) whenever the API reports it ignored
     *                     a field. Defaults to error_log. With $strict on, this firing means the
     *                     spec this SDK was generated from is ahead of the live API - regenerate.
     */
    public function __construct(
        string $secretKey,
        string $baseUrl = 'https://aura.roki.systems/api/connect/v1',
        int $timeoutSeconds = 30,
        bool $strict = true,
        string $language = 'en',
        ?callable $onWarnings = null
    ) {
        if ($secretKey === '') {
            throw new RokiException('Missing secret key. Read it from the environment, never hard-code it.');
        }
        if (str_starts_with($secretKey, 'pk_')) {
            throw new RokiException('That is a publishable key. Server calls need the sk_ secret key.');
        }
        $this->key = $secretKey;
        $this->base = rtrim($baseUrl, '/');
        $this->timeout = $timeoutSeconds;
        $this->strict = $strict;
        $this->language = $language;
        $this->onWarnings = $onWarnings;
    }

    /** True when this client is talking to the sandbox. */
    public function isSandbox(): bool
    {
        return str_starts_with($this->key, 'sk_test_');
    }

    /** Which merchant does this key belong to */
    public function getMerchant(): array
    {
        return $this->request(
            'GET',
            '/me',
            null,
            [],
            null,
            null
        );
    }

    /** List payments */
    public function listPayments(array $query = []): array
    {
        return $this->request(
            'GET',
            '/payments',
            null,
            $query,
            null,
            null
        );
    }

    /** Create a payment */
    public function createPayment(array $body, ?string $idempotencyKey = null): array
    {
        $this->guard($body, ['amount', 'external_reference', 'name', 'currency_code', 'description', 'metadata', 'success_url', 'cancel_url', 'expires_at', 'customer', 'lock_customer_fields', 'reusable', 'sales_tax_type', 'sales_tax_value', 'tip_enabled', 'tip_type', 'tip_value', 'tip_customer_selectable', 'tip_preset_percentages', 'tip_allow_custom', 'tip_min_amount', 'tip_max_amount', 'service_fee_enabled'], ['amount', 'external_reference', 'name'], 'createPayment');
        return $this->request(
            'POST',
            '/payments',
            $body,
            [],
            $idempotencyKey ?? $this->newIdempotencyKey(),
            null
        );
    }

    /** Retrieve a payment */
    public function getPayment(string|int $id): array
    {
        return $this->request(
            'GET',
            '/payments/' . rawurlencode((string) $id) . '',
            null,
            [],
            null,
            null
        );
    }

    /** Void a transaction */
    public function voidTransaction(string|int $transaction_id, array $body = []): array
    {
        $this->guard($body, ['reason'], [], 'voidTransaction');
        return $this->request(
            'POST',
            '/payments/' . rawurlencode((string) $transaction_id) . '/void',
            $body,
            [],
            null,
            null
        );
    }

    /** Submit a refund request for ROKI review (HTTP 202). */
    public function refundTransaction(string|int $transaction_id, array $body): array
    {
        $this->guard($body, ['amount', 'reason'], ['amount'], 'refundTransaction');
        return $this->request(
            'POST',
            '/payments/' . rawurlencode((string) $transaction_id) . '/refund',
            $body,
            [],
            null,
            null
        );
    }

    /** List the pending, applied and rejected refund requests for this transaction. */
    public function listRefundRequests(string|int $transaction_id): array
    {
        return $this->request(
            'GET',
            '/payments/' . rawurlencode((string) $transaction_id) . '/refund-requests',
            null,
            [],
            null,
            null
        );
    }

    /** Get receipt metadata */
    public function getReceipt(string|int $transaction_id): array
    {
        return $this->request(
            'GET',
            '/payments/' . rawurlencode((string) $transaction_id) . '/receipt',
            null,
            [],
            null,
            null
        );
    }

    /**
     * Download the receipt PDF
     *
     * Returns the raw application/pdf bytes, not an array: this route does not answer
     * JSON. Write them out with file_put_contents(), or send them to the browser behind a
     * Content-Type header of your own. The human-readable page is receipt_url, from getReceipt().
     */
    public function downloadReceipt(string|int $transaction_id): string
    {
        return $this->requestRaw(
            'GET',
            '/payments/' . rawurlencode((string) $transaction_id) . '/receipt/download',
            null,
            [],
            null,
            null
        );
    }

    /** List a customer's saved cards */
    public function listPaymentMethods(array $query = []): array
    {
        return $this->request(
            'GET',
            '/payment-methods',
            null,
            $query,
            null,
            null
        );
    }

    /** Revoke a saved card */
    public function revokePaymentMethod(string|int $payment_method_id): array
    {
        return $this->request(
            'DELETE',
            '/payment-methods/' . rawurlencode((string) $payment_method_id) . '',
            null,
            [],
            null,
            null
        );
    }

    /** Charge a saved card */
    public function chargeSavedCard(string|int $payment_method_id, array $body, ?string $idempotencyKey = null): array
    {
        $this->guard($body, ['amount', 'currency_code', 'external_reference', 'metadata'], ['amount'], 'chargeSavedCard');
        return $this->request(
            'POST',
            '/payment-methods/' . rawurlencode((string) $payment_method_id) . '/charge',
            $body,
            [],
            $idempotencyKey ?? $this->newIdempotencyKey(),
            null
        );
    }

    /** Charge a saved card (alias) */
    public function tokenCharge(array $body, ?string $idempotencyKey = null): array
    {
        $this->guard($body, ['payment_token', 'amount', 'currency_code', 'external_reference', 'metadata'], ['payment_token', 'amount'], 'tokenCharge');
        return $this->request(
            'POST',
            '/payments/token-charge',
            $body,
            [],
            $idempotencyKey ?? $this->newIdempotencyKey(),
            null
        );
    }

    /** Confirm an embedded-components payment */
    public function confirmEmbeddedPayment(array $body): array
    {
        $this->guard($body, ['amount', 'currency_code', 'payment_token', 'publishable_key', 'external_reference', 'success_redirect_url', 'failed_redirect_url', 'description', 'metadata', 'customer', 'locale'], ['amount', 'currency_code', 'payment_token', 'publishable_key'], 'confirmEmbeddedPayment');
        return $this->request(
            'POST',
            '/embed/confirm',
            $body,
            [],
            null,
            null
        );
    }

    /** Confirm an embedded checkout created by the server (obligations) */
    public function confirmEmbeddedCheckout(string|int $checkout_id, array $body): array
    {
        $this->guard($body, ['payment_token', 'publishable_key'], ['payment_token', 'publishable_key'], 'confirmEmbeddedCheckout');
        return $this->request(
            'POST',
            '/embed/checkouts/' . rawurlencode((string) $checkout_id) . '/confirm',
            $body,
            [],
            null,
            null
        );
    }

    /** Read the webhook endpoint of this key's environment */
    public function getWebhookEndpoint(): array
    {
        return $this->request(
            'GET',
            '/webhooks',
            null,
            [],
            null,
            null
        );
    }

    /** Create the webhook endpoint, or change its URL */
    public function upsertWebhookEndpoint(array $body, ?string $idempotencyKey = null): array
    {
        $this->guard($body, ['webhook_url'], ['webhook_url'], 'upsertWebhookEndpoint');
        return $this->request(
            'POST',
            '/webhooks',
            $body,
            [],
            $idempotencyKey ?? $this->newIdempotencyKey(),
            null
        );
    }

    /** Issue a new signing secret */
    public function rotateWebhookSecret(?string $idempotencyKey = null): array
    {
        return $this->request(
            'POST',
            '/webhooks/rotate-secret',
            null,
            [],
            $idempotencyKey ?? $this->newIdempotencyKey(),
            null
        );
    }

    /** Pause delivery */
    public function disableWebhookEndpoint(): array
    {
        return $this->request(
            'POST',
            '/webhooks/disable',
            null,
            [],
            null,
            null
        );
    }

    /** Resume delivery */
    public function enableWebhookEndpoint(): array
    {
        return $this->request(
            'POST',
            '/webhooks/enable',
            null,
            [],
            null,
            null
        );
    }

    /** Send a signed webhook.test ping */
    public function testWebhookEndpoint(): array
    {
        return $this->request(
            'POST',
            '/webhooks/test',
            null,
            [],
            null,
            null
        );
    }

    /** List recent delivery attempts */
    public function listWebhookDeliveries(array $query = []): array
    {
        return $this->request(
            'GET',
            '/webhooks/deliveries',
            null,
            $query,
            null,
            null
        );
    }

    /** Look up a customer's open obligations (Collections, Education) */
    public function listObligations(array $query = []): array
    {
        return $this->request(
            'GET',
            '/obligations',
            null,
            $query,
            null,
            null
        );
    }

    /** Read one obligation */
    public function getObligation(string|int $obligation_id): array
    {
        return $this->request(
            'GET',
            '/obligations/' . rawurlencode((string) $obligation_id) . '',
            null,
            [],
            null,
            null
        );
    }

    /** Create a payment locked to an obligation's amount */
    public function payObligation(string|int $obligation_id, array $body = [], ?string $idempotencyKey = null): array
    {
        $this->guard($body, ['mode', 'external_reference', 'amount'], [], 'payObligation');
        return $this->request(
            'POST',
            '/obligations/' . rawurlencode((string) $obligation_id) . '/pay',
            $body,
            [],
            $idempotencyKey ?? $this->newIdempotencyKey(),
            null
        );
    }

    /** Read the merchant's automatic-debit agreement */
    public function getAutomaticDebitAgreement(): array
    {
        return $this->request(
            'GET',
            '/automatic-debit/agreement',
            null,
            [],
            null,
            null
        );
    }

    /** Enrol a card for automatic debit (1.00 HNL + 3DS + void) */
    public function createAutomaticDebitAuthorization(array $body, ?string $idempotencyKey = null): array
    {
        $this->guard($body, ['customer', 'internal_reference', 'card_pan', 'card_expiry_month', 'card_expiry_year', 'card_cvv', 'scope', 'cap_per_charge', 'terms_accepted', 'signature', 'success_url', 'cancel_url'], ['customer', 'internal_reference', 'card_pan', 'card_expiry_month', 'card_expiry_year', 'card_cvv', 'scope', 'terms_accepted'], 'createAutomaticDebitAuthorization');
        return $this->request(
            'POST',
            '/automatic-debit/authorizations',
            $body,
            [],
            $idempotencyKey ?? $this->newIdempotencyKey(),
            null
        );
    }

    /** Read an enrolment */
    public function getAutomaticDebitAuthorization(string|int $authorization_id): array
    {
        return $this->request(
            'GET',
            '/automatic-debit/authorizations/' . rawurlencode((string) $authorization_id) . '',
            null,
            [],
            null,
            null
        );
    }

    /** Create a hold (authorize now, capture or release later) */
    public function createPaymentAuthorization(array $body, ?string $idempotencyKey = null): array
    {
        $this->guard($body, ['amount', 'currency_code', 'expires_at', 'success_url', 'cancel_url', 'description', 'customer'], ['amount', 'currency_code', 'expires_at', 'success_url', 'cancel_url'], 'createPaymentAuthorization');
        return $this->request(
            'POST',
            '/payment-authorizations',
            $body,
            [],
            $idempotencyKey ?? $this->newIdempotencyKey(),
            null
        );
    }

    /** Read a hold */
    public function getPaymentAuthorization(string|int $payment_authorization_id): array
    {
        return $this->request(
            'GET',
            '/payment-authorizations/' . rawurlencode((string) $payment_authorization_id) . '',
            null,
            [],
            null,
            null
        );
    }

    /** Capture the full authorized amount */
    public function capturePaymentAuthorization(string|int $payment_authorization_id): array
    {
        return $this->request(
            'POST',
            '/payment-authorizations/' . rawurlencode((string) $payment_authorization_id) . '/capture',
            null,
            [],
            null,
            null
        );
    }

    /** Release (void) an authorized hold */
    public function releasePaymentAuthorization(string|int $payment_authorization_id, array $body): array
    {
        $this->guard($body, ['reason', 'notes'], ['reason'], 'releasePaymentAuthorization');
        return $this->request(
            'POST',
            '/payment-authorizations/' . rawurlencode((string) $payment_authorization_id) . '/release',
            $body,
            [],
            null,
            null
        );
    }

    /** List recurring arrangements */
    public function listRecurring(array $query = []): array
    {
        return $this->request(
            'GET',
            '/recurring',
            null,
            $query,
            null,
            null
        );
    }

    /** Create a recurring arrangement on a saved card */
    public function createRecurring(array $body): array
    {
        $this->guard($body, ['payment_method_id', 'amount', 'currency_code', 'frequency', 'billing_day', 'description', 'external_reference'], ['payment_method_id', 'amount', 'currency_code', 'frequency'], 'createRecurring');
        return $this->request(
            'POST',
            '/recurring',
            $body,
            [],
            null,
            null
        );
    }

    /** Read a recurring arrangement */
    public function getRecurring(string|int $recurring_id): array
    {
        return $this->request(
            'GET',
            '/recurring/' . rawurlencode((string) $recurring_id) . '',
            null,
            [],
            null,
            null
        );
    }

    /** Cancel a recurring arrangement */
    public function cancelRecurring(string|int $recurring_id): array
    {
        return $this->request(
            'DELETE',
            '/recurring/' . rawurlencode((string) $recurring_id) . '',
            null,
            [],
            null,
            null
        );
    }

    /** Trigger a merchant-initiated charge (no 3DS) */
    public function chargeRecurring(string|int $recurring_id, array $body = [], ?string $idempotencyKey = null): array
    {
        $this->guard($body, ['amount'], [], 'chargeRecurring');
        return $this->request(
            'POST',
            '/recurring/' . rawurlencode((string) $recurring_id) . '/charge',
            $body,
            [],
            $idempotencyKey ?? $this->newIdempotencyKey(),
            null
        );
    }

    /** Create a locked sale session (mode 4, hosted fields) */
    public function createSaleSession(array $body, ?string $idempotencyKey = null): array
    {
        $this->guard($body, ['amount', 'currency_code', 'external_reference', 'description', 'metadata', 'expires_at', 'three_ds_return_url', 'customer'], ['amount', 'currency_code', 'external_reference', 'customer'], 'createSaleSession');
        return $this->request(
            'POST',
            '/sales/sessions',
            $body,
            [],
            $idempotencyKey ?? $this->newIdempotencyKey(),
            null
        );
    }

    /** Read a sale session's state */
    public function getSaleSession(string|int $session_id): array
    {
        return $this->request(
            'GET',
            '/sales/sessions/' . rawurlencode((string) $session_id) . '',
            null,
            [],
            null,
            null
        );
    }

    /**
     * Verify a webhook signature.
     *
     * $rawBody must be the exact bytes received. Re-encoding the parsed JSON changes key order,
     * spacing and number formatting, and the HMAC will never match.
     *
     * Header: ROKI-Signature: t={timestamp},v1={hex}
     */
    public static function verifyWebhook(string $rawBody, string $signatureHeader, string $signingSecret, int $toleranceSeconds = 300): bool
    {
        if (!preg_match('/t=(\d+)\s*,\s*v1=([a-f0-9]{64})/i', $signatureHeader, $m)) {
            return false;
        }
        [, $timestamp, $received] = $m;
        if ($toleranceSeconds > 0 && abs(time() - (int) $timestamp) > $toleranceSeconds) {
            return false;   // replay of an old, genuinely signed event
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $signingSecret);

        // hash_equals, not ===: a byte-by-byte comparison leaks the signature through timing.
        return hash_equals($expected, strtolower($received));
    }

    /** A key stable enough that a retry is the same payment, unique enough that two are not. */
    public function newIdempotencyKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    // ------------------------------------------------------------ internals

    /** @param array<string,mixed> $body */
    private function guard(array $body, array $known, array $required, string $operation): void
    {
        $missing = array_values(array_diff($required, array_keys($body)));
        if ($missing !== []) {
            throw new RokiException("{$operation}: missing required field(s): " . implode(', ', $missing));
        }
        if (!$this->strict || $known === []) {
            return;
        }
        foreach (array_keys($body) as $field) {
            if (in_array($field, $known, true)) {
                continue;
            }
            $hint = self::closest((string) $field, $known);
            $alias = RokiFieldAliases::MAP[$field] ?? null;
            $msg = "{$operation}: \"{$field}\" is not a field of this API, and ROKI would accept the "
                 . 'request and ignore it.';
            if ($alias !== null) {
                $msg .= " Coming from another gateway? {$alias}";
            } elseif ($hint !== null) {
                $msg .= " Did you mean \"{$hint}\"?";
            }
            throw new RokiException($msg);
        }
    }

    /**
     * El campo real mas parecido.
     *
     * La distancia de edicion sola no sirve aca: service_fee esta a 8 ediciones de
     * service_fee_enabled y es, de lejos, la equivocacion mas comun de este API. Un prefijo
     * compartido pesa mas que la distancia.
     *
     * @param list<string> $candidates
     */
    private static function closest(string $needle, array $candidates): ?string
    {
        foreach ($candidates as $c) {
            if (str_starts_with($c, $needle) || str_starts_with($needle, $c)) {
                return $c;
            }
        }
        $best = null;
        $bestScore = PHP_INT_MAX;
        foreach ($candidates as $c) {
            $d = levenshtein($needle, $c);
            if ($d < $bestScore) {
                $bestScore = $d;
                $best = $c;
            }
        }
        return $bestScore <= max(2, (int) floor(strlen($needle) / 3)) ? $best : null;
    }

    /**
     * The transport, with no opinion about what came back.
     *
     * Separated from request() because not every route answers JSON: the receipt download answers
     * application/pdf, and json_decode() on those bytes returns null, which used to surface as
     * "Non-JSON response" on a route that was working perfectly.
     *
     * @param array<string,mixed>|null $body
     * @param array<string,mixed> $query
     * @return array{status:int, contentType:string, body:string}
     */
    private function send(string $method, string $path, ?array $body, array $query, ?string $idempotencyKey, ?string $baseOverride): array
    {
        $url = ($baseOverride !== null ? rtrim($baseOverride, '/') : $this->base) . $path;
        $query = array_filter($query, static fn ($v) => $v !== null && $v !== '');
        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }

        $headers = [
            'Authorization: Bearer ' . $this->key,
            'Accept: application/json',
            'Accept-Language: ' . $this->language,
            'User-Agent: roki-connect-php/' . self::VERSION . '+build.' . self::BUILD,
        ];
        if ($idempotencyKey !== null) {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout),
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            // A timeout is not a failed payment: the payment may exist. Retry with the SAME
            // Idempotency-Key, or look it up by external_reference before creating another.
            throw new RokiException("Network error calling {$method} {$path}: {$err}", 0, null);
        }

        return ['status' => $status, 'contentType' => $type, 'body' => (string) $raw];
    }

    /**
     * @param array<string,mixed>|null $body
     * @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    private function request(string $method, string $path, ?array $body, array $query, ?string $idempotencyKey, ?string $baseOverride): array
    {
        ['status' => $status, 'body' => $raw] = $this->send($method, $path, $body, $query, $idempotencyKey, $baseOverride);

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RokiException("Non-JSON response from {$method} {$path} (HTTP {$status})", $status, null);
        }
        if ($status >= 400) {
            throw RokiException::fromResponse($status, $decoded, $method, $path);
        }

        // The API names the fields it ignored. Absent when the request was clean, so an empty
        // log is the proof your field names are right. The text is localised by Accept-Language:
        // surface it, never branch on it.
        if (isset($decoded['warnings']) && is_array($decoded['warnings']) && $decoded['warnings'] !== []) {
            $warnings = array_values(array_map('strval', $decoded['warnings']));
            if ($this->onWarnings !== null) {
                ($this->onWarnings)($warnings, $method, $path);
            } else {
                error_log("ROKI {$method} {$path} ignored fields: " . implode(' | ', $warnings));
            }
        }

        return $decoded;
    }

    /**
     * The exact bytes of a route the contract declares is not JSON.
     *
     * Failures on those routes still come back as JSON - a 404 for passing the numeric id instead
     * of the transaction_id UUID is the usual one - so they get decoded and reported like every
     * other call. Only the success path hands back bytes.
     *
     * @param array<string,mixed>|null $body
     * @param array<string,mixed> $query
     */
    private function requestRaw(string $method, string $path, ?array $body, array $query, ?string $idempotencyKey, ?string $baseOverride): string
    {
        ['status' => $status, 'body' => $raw] = $this->send($method, $path, $body, $query, $idempotencyKey, $baseOverride);

        if ($status >= 400) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                throw RokiException::fromResponse($status, $decoded, $method, $path);
            }
            throw new RokiException(
                "ROKI {$method} {$path} failed with {$status} and a body that is not JSON",
                $status,
                null
            );
        }

        return $raw;
    }
}

/** Every failure this client raises. */
class RokiException extends RuntimeException
{
    /** @var array<string,mixed>|null */
    public ?array $response;
    public int $status;

    public function __construct(string $message, int $status = 0, ?array $response = null)
    {
        parent::__construct($message);
        $this->status = $status;
        $this->response = $response;
    }

    /** @param array<string,mixed> $decoded */
    public static function fromResponse(int $status, array $decoded, string $method, string $path): self
    {
        $message = $decoded['message'] ?? $decoded['error'] ?? 'request failed';
        if ($status === 422 && isset($decoded['errors']) && is_array($decoded['errors'])) {
            $parts = [];
            foreach ($decoded['errors'] as $field => $msgs) {
                $parts[] = $field . ': ' . (is_array($msgs) ? implode(' ', $msgs) : (string) $msgs);
            }
            $message .= ' (' . implode('; ', $parts) . ')';
        }
        if ($status === 404) {
            $message .= '. A 404 here usually means the identifier is of the wrong kind: void, '
                      . 'refund and receipts take the transaction_id UUID, not the numeric payment id.';
        }
        if ($status === 401) {
            $message .= '. Check the key prefix: sk_test_ only works against sandbox data, '
                      . 'sk_live_ only against production.';
        }
        return new self("ROKI {$method} {$path} failed with {$status}: {$message}", $status, $decoded);
    }

    /** @return array<string,list<string>> Field-level validation errors, when the API sent them. */
    public function validationErrors(): array
    {
        return is_array($this->response['errors'] ?? null) ? $this->response['errors'] : [];
    }
}

/** Field names from other gateways, mapped to what ROKI actually calls them. */
final class RokiFieldAliases
{
    public const MAP = [
        'amount' => "In Stripe this is \"amount\"; in ROKI it is \"amount\". Same name, different unit: ROKI's amount is decimal units (1500.00 = L 1,500.00, minimum 0.01), so divide Stripe's integer by 100 before sending, and enforce your own ceiling because ROKI enforces no maximum and would silently create a...",
        'amount_cents' => "In Stripe this is \"amount_cents\"; in ROKI it is \"amount\". ROKI has no cents field anywhere: convert to decimal units and send amount; this is one of the few wrong names that fails loudly rather than silently, returning 422 'El campo amount es obligatorio.' because amount is required.",
        'currency' => "In Stripe this is \"currency\"; in ROKI it is \"currency_code\". POST /payments wants the ISO 4217 *numeric* code as a string ('340' = HNL), not the alphabetic one; the alphabetic form ('HNL') is accepted only on /payments/token-charge, /payment-methods/{id}/charge and /confirm, and the response echoes...",
        'payment_method_types' => "Stripe has \"payment_method_types\", ROKI has no equivalent. ROKI is card-only and the integration mode is chosen by which endpoint you call - POST /payments for hosted checkout, POST /embed/confirm for embedded card fields, POST /payment-methods/{id}/charge for a saved card - so drop the field entirely,...",
        'success_url' => "In Stripe this is \"success_url\"; in ROKI it is \"success_url\". Identical name on POST /payments, but the embedded-components endpoint POST /embed/confirm calls it success_redirect_url; only http/https is accepted (custom app schemes like myapp:// return 422), and a customer landing there is never proof of...",
        'cancel_url' => "In Stripe this is \"cancel_url\"; in ROKI it is \"cancel_url\". Same name on POST /payments; the embedded-components equivalent is failed_redirect_url on POST /embed/confirm, which means 'the charge failed', not 'the customer backed out', so the two are not interchangeable.",
        'customer_email' => "In Stripe this is \"customer_email\"; in ROKI it is \"customer.email\". In ROKI it lives inside the optional customer prefill object (customer.email, alongside name, phone, identity_number), it creates no customer record, it stays editable unless you also send lock_customer_fields: true, and it is echoed back...",
        'metadata' => "In Stripe and Mercado Pago this is \"metadata\"; in ROKI it is \"metadata\". Same name and same purpose - returned untouched on retrieval and in every webhook, never shown to the customer - but it must be a JSON object or you get 422 ('El campo metadata debe ser un array.'), and when you send none ROKI may return...",
        'client_reference_id' => "In Stripe this is \"client_reference_id\"; in ROKI it is \"external_reference\". ROKI's external_reference is required (max 191) and, despite the name, is NOT unique - two creates with the same value produce two separately payable links - so duplicate protection has to come from Idempotency-Key; you can filter by it...",
        'capture_method' => "Stripe has \"capture_method\", ROKI has no equivalent. ROKI has no authorize/capture split and no capture endpoint - every approved charge is captured immediately - so express reversal instead: try POST /payments/{transaction_id}/void (full amount only, before settlement) and fall back to POST...",
        'receipt_email' => "Stripe has \"receipt_email\", ROKI has no equivalent. ROKI never emails a receipt from the API: fetch GET /payments/{transaction_id}/receipt for the public receipt_url (or /receipt/download for the PDF) and deliver it yourself - and be aware customer.email only prefills the checkout form, it...",
        'setup_future_usage' => "Stripe has \"setup_future_usage\", ROKI has no equivalent. You cannot request card saving from the ROKI API at all - the customer must tick 'save my card' on ROKI's own checkout, after which the payment_method.saved webhook delivers an opaque pm_* that you charge later via POST...",
        'payment_intent' => "In Stripe this is \"payment_intent\"; in ROKI it is \"transaction_id\". ROKI splits this into two handles: the numeric id for GET /payments/{id}, and the UUID transaction_id - null until the payment is actually charged - which is what void, refund and receipts require; passing the numeric id to those routes...",
        'customer' => "Stripe has \"customer\", ROKI has no equivalent. ROKI has no Customer resource and no customer ids, so there is nothing to pass here - identify people by the data itself: send the inline customer prefill object (name, email, phone, identity_number) on POST /payments, and look up saved...",
        'description' => "In Stripe and Mercado Pago this is \"description\"; in ROKI it is \"description\". Same name but capped at 120 characters in ROKI, and it is not the label the customer sees at checkout - that is the required name field (max 191), which Stripe has no equivalent for, so a straight port leaves your checkout page unlabelled.",
        'statement_descriptor' => "Stripe and Mercado Pago have \"statement_descriptor\", ROKI has no equivalent. ROKI exposes no per-payment statement descriptor - it comes from the merchant's terminal configuration - so remove the field rather than sending it, because it would be silently ignored with a 201; name and description only affect what the...",
        'line_items' => "Stripe has \"line_items\", ROKI has no equivalent. ROKI takes one pre-computed total: sum the cart in your own backend and send amount in decimal units plus a single name label, keep the per-line breakdown in metadata for reconciliation, and use sales_tax_type/sales_tax_value when you need...",
        'mode' => "Stripe has \"mode\", ROKI has no equivalent. ROKI has no mode parameter and no subscription engine - POST /payments is always a one-time hosted checkout - so drive recurring billing from your own scheduler by calling POST /payments/token-charge with a saved payment_token each cycle,...",
        'url' => "In Stripe this is \"url\"; in ROKI it is \"checkout_url\". ROKI returns checkout_url on the 201 from POST /payments - redirect to the exact string returned and never hardcode, allow-list or pattern-match the domain or slug, because the live value (aura.roki.systems/pay/link/{12-char lowercase...",
        'amount_total' => "In Stripe this is \"amount_total\"; in ROKI it is \"total\". ROKI's total is authoritative and in decimal units (subtotal + sales_tax_amount + service_fee_amount) - read it back from the response instead of recomputing it, and remember a customer-selected tip is chosen at checkout, so the amount...",
        'expires_at' => "In Stripe this is \"expires_at\"; in ROKI it is \"expires_at\". Same name, completely different format: ROKI wants a string like '2026-08-13 18:00:00' (or ISO 8601) in Honduras local time UTC-6 with no offset marker and it must be in the future or you get 422 - passing a Unix timestamp, or parsing the...",
        'payment_method' => "In Stripe this is \"payment_method\"; in ROKI it is \"payment_token\". ROKI's saved cards carry the same pm_ prefix, which makes this the most convincing wrong guess in the migration: the field is payment_token in the body of POST /payments/token-charge (or the {payment_method_id} path segment of POST...",
        'application_fee_amount' => "Stripe has \"application_fee_amount\", ROKI has no equivalent. ROKI has no platform or marketplace fee field; its only fee flag is the boolean service_fee_enabled, which means something different - it passes ROKI's own processing costs to the customer by reverse calculation so the merchant nets amount...",
        'locale' => "In Stripe this is \"locale\"; in ROKI it is \"Accept-Language\". ROKI has no body field for this - send the Accept-Language: es|en header instead (Spanish is the default for a missing, empty or unsupported value) - but note its narrower reach: it localizes API and validation messages only, routing...",
        'items' => "Mercado Pago has \"items\", ROKI has no equivalent. ROKI has no line items at all - sum the cart in your own backend and send one amount, and if you need the breakdown preserved put it in metadata, which ROKI returns untouched on retrieval and in every webhook.",
        'unit_price' => "Mercado Pago has \"unit_price\", ROKI has no equivalent. Nothing per-unit exists in ROKI - multiply by quantity, sum every item, and send the result as amount (decimal units, minimum 0.01, no maximum enforced by the API, so cap it on your side).",
        'quantity' => "Mercado Pago has \"quantity\", ROKI has no equivalent. Fold quantity into the total before calling ROKI, and never leave the key in the body as a hopeful extra: ROKI silently ignores unknown fields and still returns 201, so the mistake is invisible.",
        'transaction_amount' => "In Mercado Pago this is \"transaction_amount\"; in ROKI it is \"amount\". The closest 1:1 match in the whole migration - also decimal units and not cents (150.50 = L 150.50), also required, minimum 0.01 - but ROKI may add sales tax, tip and service fee on top, so the authoritative charged figure is total in the...",
        'payer' => "In Mercado Pago this is \"payer\"; in ROKI it is \"customer\". ROKI customer accepts only name, email, phone and identity_number (no surname, no address), and it is only a PREFILL of the hosted checkout that the customer can still edit unless you also send lock_customer_fields: true.",
        'external_reference' => "In Mercado Pago this is \"external_reference\"; in ROKI it is \"external_reference\". Identical name but REQUIRED in ROKI (max 191) and explicitly NOT unique - sending it twice without an Idempotency-Key creates two separate payable payments - and it is filterable via GET /payments?external_reference=.",
        'notification_url' => "Mercado Pago has \"notification_url\", ROKI has no equivalent. ROKI webhooks are not per payment - register the endpoint URL and copy its signing secret once per environment at https://aura.roki.systems/merchant/connect/webhooks, then verify the ROKI-Signature HMAC-SHA256 over timestamp + \".\" +...",
        'back_urls' => "Mercado Pago has \"back_urls\", ROKI has no equivalent. There is no nested object in ROKI - the two flat top-level fields success_url and cancel_url replace it, and both accept only http/https (a custom app scheme like myapp://done returns 422, so mobile return trips need Universal Links / App...",
        'auto_return' => "Mercado Pago has \"auto_return\", ROKI has no equivalent. There is no switch to set - the ROKI hosted checkout always offers the return to success_url - and as in Mercado Pago the redirect is never proof of a charge, so treat it purely as UX and confirm server-side.",
        'init_point' => "In Mercado Pago this is \"init_point\"; in ROKI it is \"checkout_url\". The clean equivalent and the heart of the migration - ROKI returns it straight from POST /payments with no preference step, there is exactly one URL for both environments, and the slug is a bare 12-character lowercase string with no plink_...",
        'sandbox_init_point' => "Mercado Pago has \"sandbox_init_point\", ROKI has no equivalent. ROKI has no second URL - the environment is decided solely by the API key prefix (sk_test_ = sandbox, sk_live_ = production) over identical routes, so use checkout_url in both and just swap the key.",
        'preference_id' => "In Mercado Pago this is \"preference_id\"; in ROKI it is \"id\". ROKI has no preference object - POST /payments creates the payment itself - and the returned numeric id serves only GET /payments/{id}, so persist it, because the only other way back to a payment is paging GET /payments.",
        'payment_method_id' => "Mercado Pago has \"payment_method_id\", ROKI has no equivalent. The most dangerous false friend in this table - ROKI does have a payment_method_id, but it is a URL PATH PARAMETER carrying an opaque saved-card reference (pm_7k2n9xqf31ab), not a brand selector, and ROKI Connect offers no method selection...",
        'token' => "In Mercado Pago this is \"token\"; in ROKI it is \"payment_token\". Same architecture, but one ROKI name covers two non-interchangeable values: mode 2 sends the iframe SDK's tok_* to POST https://aura.roki.systems/api/connect/v1/embed/confirm alongside publishable_key (the old /api/connect/embed base now answers 308)...",
        'installments' => "Mercado Pago has \"installments\", ROKI has no equivalent. ROKI Connect exposes no installment plans whatsoever and there is no workaround - and because unknown fields are silently dropped, leaving installments in the body returns 201 while the customer is charged in full, so strip it out...",
        'currency_id' => "In Mercado Pago this is \"currency_id\"; in ROKI it is \"currency_code\". Top-level rather than per-item, and inconsistent inside ROKI itself: POST /payments requires the NUMERIC ISO 4217 code (\"340\" = HNL) while POST /payments/token-charge and the embed confirm accept the alphabetic \"HNL\" - and only currencies...",
        'expires' => "Mercado Pago has \"expires\", ROKI has no equivalent. ROKI has no on/off switch - simply send expires_at to set an expiry, or omit it entirely for a link with no expiry.",
        'expiration_date_to' => "In Mercado Pago this is \"expiration_date_to\"; in ROKI it is \"expires_at\". Must be in the future and is interpreted in Honduras time (UTC-6) with NO offset in the string in either direction, so parsing expires_at, created_at or paid_at as UTC shifts every value by six hours - enough to make a live link look...",
        'capture' => "Mercado Pago has \"capture\", ROKI has no equivalent. ROKI has no auth/capture split - every approved charge captures - so the reversal path replaces it: try POST /payments/{transaction_id}/void (full amount only, pre-settlement) and fall back to POST /payments/{transaction_id}/refund (full...",
        'binary_mode' => "Mercado Pago has \"binary_mode\", ROKI has no equivalent. Not configurable in ROKI - a payment is pending until it is charged, and in mode 2 a 3-D Secure challenge returns status: \"pending\" with an authentication_url the customer must complete, the final outcome arriving by webhook.",
        'status_detail' => "Mercado Pago has \"status_detail\", ROKI has no equivalent. ROKI returns only status (pending, paid, partially_refunded, refunded, voided, expired, disabled); decline detail arrives in a different shape entirely, as processor-passthrough IsoResponseCode plus a capitalized Errors[] array of {Code,...",
    ];
}
