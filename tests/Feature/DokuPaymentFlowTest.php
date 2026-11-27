<?php

namespace Tests\Feature;

use App\Jobs\SyncPaidInvoiceHardwareJob;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DokuPaymentFlowTest extends TestCase
{
    use RefreshDatabase;

    private function seedCustomerInvoice(): array
    {
        $user = User::factory()->create(['role' => 'customer']);
        $package = Package::create([
            'name' => 'Home 20M',
            'speed_mbps' => 20,
            'price' => 150000,
        ]);
        $lead = Lead::create([
            'package_id' => $package->id,
            'name' => 'Budi',
            'phone' => '081234567890',
            'address' => 'Jl. Merdeka 10',
            'status' => 'aktif',
        ]);
        $customer = Customer::create([
            'user_id' => $user->id,
            'lead_id' => $lead->id,
            'customer_code' => 'CUST-DOKU-01',
            'phone_number' => '081234567890',
            'address_installation' => 'Jl. Merdeka 10',
        ]);
        $subscription = Subscription::create([
            'customer_id' => $customer->id,
            'package_id' => $package->id,
            'status' => 'isolated',
        ]);
        $invoice = Invoice::create([
            'subscription_id' => $subscription->id,
            'invoice_number' => 'INV-FLOW-001',
            'amount' => 150000,
            'status' => 'unpaid',
            'due_date' => now()->addDays(7),
        ]);

        return [$user, $invoice];
    }

    public function test_customer_pay_generates_and_saves_doku_payment_url(): void
    {
        config([
            'services.doku.client_id' => 'BRN-TEST-CLIENT',
            'services.doku.secret_key' => 'SK-TEST-SECRET',
            'services.doku.is_production' => false,
        ]);

        Http::fake([
            'https://api-sandbox.doku.com/checkout/v1/payment' => Http::response([
                'message' => ['SUCCESS'],
                'response' => [
                    'payment' => [
                        'url' => 'https://sandbox.doku.com/checkout-link-v2/abc123',
                        'expired_date' => now()->addHour()->utc()->format('YmdHis'),
                    ],
                ],
            ], 200),
        ]);

        [$user, $invoice] = $this->seedCustomerInvoice();

        $response = $this->actingAs($user)
            ->post(route('client.billing.pay', $invoice));

        $response->assertRedirect();
        $response->assertSessionHas('payment_url', 'https://sandbox.doku.com/checkout-link-v2/abc123');

        $invoice->refresh();
        $this->assertEquals('https://sandbox.doku.com/checkout-link-v2/abc123', $invoice->payment_url);
        $this->assertNotNull($invoice->payment_expired_at);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://api-sandbox.doku.com/checkout/v1/payment'
                && $request->hasHeader('Client-Id', 'BRN-TEST-CLIENT')
                && str_starts_with((string) $request->header('Signature')[0], 'HMACSHA256=');
        });
    }

    public function test_customer_check_status_marks_invoice_paid_on_doku_success(): void
    {
        Queue::fake();

        config([
            'services.doku.client_id' => 'BRN-TEST-CLIENT',
            'services.doku.secret_key' => 'SK-TEST-SECRET',
            'services.doku.is_production' => false,
        ]);

        [$user, $invoice] = $this->seedCustomerInvoice();

        Http::fake([
            'https://api-sandbox.doku.com/orders/v1/status/INV-FLOW-001' => Http::response([
                'order' => ['invoice_number' => 'INV-FLOW-001'],
                'transaction' => ['status' => 'SUCCESS'],
                'channel' => ['id' => 'QRIS'],
            ], 200),
        ]);

        $response = $this->actingAs($user)
            ->post(route('client.billing.checkStatus', $invoice));

        $response->assertRedirect();
        $invoice->refresh();
        $this->assertEquals('paid', $invoice->status);
        $this->assertEquals('qris', $invoice->payment_method);

        Queue::assertPushed(SyncPaidInvoiceHardwareJob::class, 1);
    }
}
