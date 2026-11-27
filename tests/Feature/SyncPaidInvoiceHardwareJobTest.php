<?php

namespace Tests\Feature;

use App\Jobs\SyncPaidInvoiceHardwareJob;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\User;
use App\Services\DokuService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SyncPaidInvoiceHardwareJobTest extends TestCase
{
    use RefreshDatabase;

    private function createUnpaidInvoice(string $invoiceNumber = 'INV-TEST-001'): Invoice
    {
        $user = User::factory()->create(['role' => 'customer']);
        $package = Package::create([
            'name' => 'Test Pack 10M',
            'speed_mbps' => 10,
            'price' => 100000,
        ]);
        $lead = Lead::create([
            'package_id' => $package->id,
            'name' => 'Test Customer',
            'phone' => '081234567890',
            'address' => 'Jl. Test No. 1',
            'status' => 'aktif',
        ]);
        $customer = Customer::create([
            'user_id' => $user->id,
            'lead_id' => $lead->id,
            'customer_code' => 'CUST-' . uniqid(),
            'phone_number' => '081234567890',
            'address_installation' => 'Jl. Test No. 1',
        ]);
        $subscription = Subscription::create([
            'customer_id' => $customer->id,
            'package_id' => $package->id,
            'status' => 'isolated',
        ]);

        return Invoice::create([
            'subscription_id' => $subscription->id,
            'invoice_number' => $invoiceNumber,
            'amount' => 100000,
            'status' => 'unpaid',
            'due_date' => now()->addDays(7),
            'payment_url' => 'https://sandbox.doku.com/checkout-link-v2/sample',
            'payment_expired_at' => now()->addHour(),
        ]);
    }

    private function postSignedDokuWebhook(array $payload, ?string $overrideSignature = null)
    {
        $rawBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $requestId = 'req-' . uniqid();
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');
        $clientId = 'BRN-TEST-CLIENT';
        $secretKey = 'SK-TEST-SECRET';

        $signature = $overrideSignature ?? app(DokuService::class)->generateSignature(
            $requestId,
            $timestamp,
            '/doku/notification',
            $rawBody,
            $clientId,
            $secretKey
        );

        return $this->call(
            'POST',
            route('doku.notification'),
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_CLIENT_ID' => $clientId,
                'HTTP_REQUEST_ID' => $requestId,
                'HTTP_REQUEST_TIMESTAMP' => $timestamp,
                'HTTP_SIGNATURE' => $signature,
            ],
            $rawBody
        );
    }

    public function test_sync_paid_invoice_hardware_job_is_dispatched_via_doku_webhook(): void
    {
        Queue::fake();

        config([
            'services.doku.client_id' => 'BRN-TEST-CLIENT',
            'services.doku.secret_key' => 'SK-TEST-SECRET',
        ]);

        $invoice = $this->createUnpaidInvoice('INV-DOKU-001');

        $payload = [
            'order' => [
                'invoice_number' => $invoice->invoice_number,
                'amount' => 100000,
            ],
            'transaction' => [
                'status' => 'SUCCESS',
            ],
            'channel' => [
                'id' => 'VIRTUAL_ACCOUNT_BCA',
            ],
        ];

        $response = $this->postSignedDokuWebhook($payload);

        $response->assertStatus(200);

        Queue::assertPushed(SyncPaidInvoiceHardwareJob::class, function ($job) use ($invoice) {
            return $job->invoice->id === $invoice->id;
        });

        $invoice->refresh();
        $this->assertEquals('paid', $invoice->status);
        $this->assertEquals('virtual_account_bca', $invoice->payment_method);

        // Idempotency check: second webhook must not dispatch another job
        $secondResponse = $this->postSignedDokuWebhook($payload);
        $secondResponse->assertStatus(200);
        Queue::assertPushed(SyncPaidInvoiceHardwareJob::class, 1);
    }

    public function test_doku_webhook_rejects_invalid_signature(): void
    {
        Queue::fake();

        config([
            'services.doku.client_id' => 'BRN-TEST-CLIENT',
            'services.doku.secret_key' => 'SK-TEST-SECRET',
        ]);

        $invoice = $this->createUnpaidInvoice('INV-DOKU-002');

        $response = $this->postSignedDokuWebhook([
            'order' => ['invoice_number' => $invoice->invoice_number],
            'transaction' => ['status' => 'SUCCESS'],
        ], 'HMACSHA256=invalid-signature');

        $response->assertStatus(403);
        Queue::assertNothingPushed();
        $this->assertEquals('unpaid', $invoice->fresh()->status);
    }

    public function test_doku_webhook_clears_payment_url_on_order_expired(): void
    {
        config([
            'services.doku.client_id' => 'BRN-TEST-CLIENT',
            'services.doku.secret_key' => 'SK-TEST-SECRET',
        ]);

        $invoice = $this->createUnpaidInvoice('INV-DOKU-003');

        $response = $this->postSignedDokuWebhook([
            'order' => [
                'invoice_number' => $invoice->invoice_number,
                'status' => 'ORDER_EXPIRED',
            ],
            'transaction' => [
                'status' => 'EXPIRED',
            ],
        ]);

        $response->assertStatus(200);
        $invoice->refresh();
        $this->assertEquals('unpaid', $invoice->status);
        $this->assertNull($invoice->payment_url);
        $this->assertNull($invoice->payment_expired_at);
    }
}
