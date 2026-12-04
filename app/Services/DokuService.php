<?php

namespace App\Services;

use App\Models\Invoice;
use Carbon\Carbon;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class DokuService
{
    public function baseUrl(): string
    {
        return config('services.doku.is_production', false)
            ? 'https://api.doku.com'
            : 'https://api-sandbox.doku.com';
    }

    public function checkoutJsUrl(): string
    {
        return config('services.doku.is_production', false)
            ? 'https://jokul.doku.com/jokul-checkout-js/v1/jokul-checkout-1.0.0.js'
            : 'https://sandbox.doku.com/jokul-checkout-js/v1/jokul-checkout-1.0.0.js';
    }

    public function isConfigured(): bool
    {
        return !empty(config('services.doku.client_id')) && !empty(config('services.doku.secret_key'));
    }

    /**
     * Generate HMAC-SHA256 signature sesuai spesifikasi DOKU Non-SNAP (Checkout / Orders API).
     */
    public function generateSignature(
        string $requestId,
        string $timestamp,
        string $targetPath,
        ?string $rawBody = null,
        ?string $clientId = null,
        ?string $secretKey = null
    ): string {
        $clientId = $clientId ?? (string) config('services.doku.client_id');
        $secretKey = $secretKey ?? (string) config('services.doku.secret_key');

        $lines = [
            "Client-Id:{$clientId}",
            "Request-Id:{$requestId}",
            "Request-Timestamp:{$timestamp}",
            "Request-Target:{$targetPath}",
        ];

        if ($rawBody !== null) {
            $digest = base64_encode(hash('sha256', $rawBody, true));
            $lines[] = "Digest:{$digest}";
        }

        $component = implode("\n", $lines);
        $hmac = base64_encode(hash_hmac('sha256', $component, $secretKey, true));

        return 'HMACSHA256=' . $hmac;
    }

    /**
     * Verifikasi signature webhook masuk dari DOKU.
     */
    public function verifyWebhookSignature(Request $request): bool
    {
        $expectedClientId = (string) config('services.doku.client_id');
        $secretKey = (string) config('services.doku.secret_key');

        if ($expectedClientId === '' || $secretKey === '') {
            return false;
        }

        $clientId = (string) $request->header('Client-Id', '');
        $requestId = (string) $request->header('Request-Id', '');
        $timestamp = (string) $request->header('Request-Timestamp', '');
        $signature = (string) $request->header('Signature', '');

        if ($clientId === '' || $requestId === '' || $timestamp === '' || $signature === '') {
            return false;
        }

        if (!hash_equals($expectedClientId, $clientId)) {
            return false;
        }

        // Proteksi replay attack: tolak webhook dengan timestamp di luar jendela ±5 menit
        try {
            $parsedTs = Carbon::parse($timestamp);
            if (abs(now()->timestamp - $parsedTs->timestamp) > 300) {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        $targetPath = '/' . ltrim($request->path(), '/');
        $expectedSignature = $this->generateSignature(
            $requestId,
            $timestamp,
            $targetPath,
            $request->getContent(),
            $clientId,
            $secretKey
        );

        return hash_equals($expectedSignature, $signature);
    }

    /**
     * Membuat sesi pembayaran DOKU Checkout dan mengembalikan payment_url & expired_at.
     */
    public function createPayment(Invoice $invoice, array $customerData, array $lineItems, string $callbackUrl): array
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('Konfigurasi DOKU (Client ID / Secret Key) belum diatur.');
        }

        $targetPath = '/checkout/v1/payment';
        $dueMinutes = max(1, (int) config('services.doku.payment_due_minutes', 60));

        $payload = [
            'order' => [
                'amount' => (int) $invoice->amount,
                'invoice_number' => $invoice->invoice_number,
                'currency' => 'IDR',
                'callback_url' => $callbackUrl,
                'line_items' => $lineItems,
            ],
            'payment' => [
                'payment_due_date' => $dueMinutes,
            ],
            'customer' => array_filter([
                'id' => $customerData['id'] ?? null,
                'name' => $customerData['name'] ?? 'Pelanggan',
                'email' => $customerData['email'] ?? null,
                'phone' => $customerData['phone'] ?? null,
                'address' => $customerData['address'] ?? null,
                'country' => 'ID',
            ], fn ($v) => $v !== null && $v !== ''),
        ];

        $rawBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $requestId = (string) Str::uuid();
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');
        $signature = $this->generateSignature($requestId, $timestamp, $targetPath, $rawBody);

        $response = Http::timeout(15)
            ->connectTimeout(5)
            ->withHeaders([
                'Client-Id' => config('services.doku.client_id'),
                'Request-Id' => $requestId,
                'Request-Timestamp' => $timestamp,
                'Signature' => $signature,
                'Accept' => 'application/json',
            ])
            ->withBody($rawBody, 'application/json')
            ->post($this->baseUrl() . $targetPath);

        if (!$response->successful()) {
            $errorMessage = $response->json('error.message')
                ?? $response->json('message.0')
                ?? $response->body();
            throw new RuntimeException("DOKU API error ({$response->status()}): {$errorMessage}");
        }

        $paymentUrl = $response->json('response.payment.url');
        if (empty($paymentUrl)) {
            throw new RuntimeException('DOKU API tidak mengembalikan payment.url.');
        }

        $expiredRaw = $response->json('response.payment.expired_date');
        $expiredAt = $this->parseExpiredDate($expiredRaw, $dueMinutes);

        return [
            'payment_url' => $paymentUrl,
            'expired_at' => $expiredAt,
            'raw' => $response->json(),
        ];
    }

    /**
     * Cek status transaksi langsung ke DOKU Orders API.
     */
    public function checkStatus(string $invoiceNumber): Response
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('Konfigurasi DOKU (Client ID / Secret Key) belum diatur.');
        }

        $targetPath = '/orders/v1/status/' . rawurlencode($invoiceNumber);
        $requestId = (string) Str::uuid();
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');
        $signature = $this->generateSignature($requestId, $timestamp, $targetPath);

        return Http::timeout(10)
            ->connectTimeout(5)
            ->withHeaders([
                'Client-Id' => config('services.doku.client_id'),
                'Request-Id' => $requestId,
                'Request-Timestamp' => $timestamp,
                'Signature' => $signature,
                'Accept' => 'application/json',
            ])
            ->get($this->baseUrl() . $targetPath);
    }

    private function parseExpiredDate(?string $expiredRaw, int $fallbackMinutes): Carbon
    {
        if (!empty($expiredRaw)) {
            try {
                // DOKU Checkout umumnya mengembalikan format YYYYMMDDHHmmss (UTC)
                if (preg_match('/^\d{14}$/', $expiredRaw)) {
                    return Carbon::createFromFormat('YmdHis', $expiredRaw, 'UTC')->setTimezone(config('app.timezone'));
                }

                return Carbon::parse($expiredRaw);
            } catch (\Throwable) {
                // Fallback ke durasi konfigurasi
            }
        }

        return now()->addMinutes($fallbackMinutes);
    }
}
