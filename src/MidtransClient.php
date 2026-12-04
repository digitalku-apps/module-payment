<?php

declare(strict_types=1);

namespace Digitalku\Modules\Payment;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Midtrans Snap + Core status API over Laravel's HTTP client (no SDK).
 *
 * The server key comes from Settings → Payment (stored encrypted) and is only
 * ever sent to Midtrans as Basic auth. Nothing here writes to the log; errors
 * become a PaymentException with a safe message (HTTP code and Midtrans' own
 * error text), which is report()ed.
 */
class MidtransClient
{
    public function serverKey(): string
    {
        return trim((string) setting('payment.midtrans.server_key', ''));
    }

    public function configured(): bool
    {
        return $this->serverKey() !== '';
    }

    public function production(): bool
    {
        return setting('payment.midtrans.mode', 'sandbox') === 'production';
    }

    public function snapUrl(): string
    {
        return (string) config('dk-payment.midtrans.'.$this->environment().'.snap');
    }

    public function statusUrl(string $orderId): string
    {
        return rtrim((string) config('dk-payment.midtrans.'.$this->environment().'.api'), '/').'/'.rawurlencode($orderId).'/status';
    }

    /**
     * Create a Snap transaction.
     *
     * @param  array<string, mixed>  $payload
     * @return array{token: string, redirect_url: string}
     */
    public function snap(array $payload): array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post($this->snapUrl(), $payload));
        $token = $response->json('token');
        $url = $response->json('redirect_url');
        if (! $response->successful() || ! is_string($token) || $token === '' || ! is_string($url) || $url === '') {
            $this->fail($response);
        }

        return ['token' => $token, 'redirect_url' => $url];
    }

    /**
     * The transaction as Midtrans knows it. ['status_code' => '404'] when Midtrans
     * has no transaction yet (the payer has not chosen a method in Snap).
     *
     * @return array<string, mixed>
     */
    public function status(string $orderId): array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get($this->statusUrl($orderId)));
        $body = $response->json();
        $body = is_array($body) ? $body : [];
        if ((string) ($body['status_code'] ?? '') === '404' || $response->status() === 404) {
            return ['status_code' => '404'];
        }
        if (! $response->successful() || ! is_string($body['transaction_status'] ?? null)) {
            $this->fail($response);
        }

        return $body;
    }

    /**
     * signature_key = sha512(order_id + status_code + gross_amount + server_key).
     *
     * @param  array<string, mixed>  $payload
     */
    public function validSignature(array $payload): bool
    {
        $key = $this->serverKey();
        $signature = $payload['signature_key'] ?? null;
        foreach (['order_id', 'status_code', 'gross_amount'] as $field) {
            if (! is_scalar($payload[$field] ?? null)) {
                return false;
            }
        }
        if ($key === '' || ! is_string($signature) || $signature === '') {
            return false;
        }
        $expected = hash('sha512', $payload['order_id'].$payload['status_code'].$payload['gross_amount'].$key);

        return hash_equals($expected, strtolower($signature));
    }

    private function environment(): string
    {
        return $this->production() ? 'production' : 'sandbox';
    }

    /** @param  callable(PendingRequest): Response  $call */
    private function send(callable $call): Response
    {
        if (! $this->configured()) {
            throw $this->report(new PaymentException(__('payment::payment.errors.not_configured')));
        }
        $http = Http::withBasicAuth($this->serverKey(), '')->acceptJson()->asJson()
            ->timeout((int) config('dk-payment.timeout', 30))->connectTimeout(10);
        try {
            return $call($http);
        } catch (ConnectionException) {
            throw $this->report(new PaymentException(__('payment::payment.errors.unreachable')));
        }
    }

    private function fail(Response $response): never
    {
        $messages = $response->json('error_messages') ?? $response->json('status_message') ?? '';
        $text = mb_strimwidth(implode('; ', array_map('strval', array_filter((array) $messages, 'is_scalar'))), 0, 300, '…');

        throw $this->report(new PaymentException(__('payment::payment.errors.api', ['code' => $response->status(), 'message' => $text !== '' ? $text : '—'])));
    }

    private function report(PaymentException $e): PaymentException
    {
        report($e);

        return $e;
    }
}
