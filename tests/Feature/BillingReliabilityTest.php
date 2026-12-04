<?php

namespace Tests\Feature;

use App\Jobs\SyncPaidInvoiceHardwareJob;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\User;
use App\Services\NetworkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class BillingReliabilityTest extends TestCase
{
    use RefreshDatabase;

    private function seedActiveSubscription(string $dueDate = '2026-11-15'): array
    {
        $user = User::factory()->create(['role' => 'customer']);
        $package = Package::create([
            'name' => 'Home Basic 20 Mbps',
            'speed_mbps' => 20,
            'price' => 150000,
        ]);
        $lead = Lead::create([
            'package_id' => $package->id,
            'name' => 'Pelanggan Uji',
            'phone' => '081234567890',
            'address' => 'Jl. Test 1',
            'status' => 'aktif',
        ]);
        $customer = Customer::create([
            'user_id' => $user->id,
            'lead_id' => $lead->id,
            'customer_code' => 'CUST-' . uniqid(),
            'phone_number' => '081234567890',
            'address_installation' => 'Jl. Test 1',
            'is_isolated' => false,
        ]);
        $subscription = Subscription::create([
            'customer_id' => $customer->id,
            'package_id' => $package->id,
            'pppoe_username' => 'uji@net',
            'pppoe_password' => 'pass123',
            'status' => 'active',
            'installation_date' => '2026-11-01',
            'billing_due_date' => $dueDate,
        ]);

        return [$customer, $subscription];
    }

    public function test_generate_monthly_invoices_is_idempotent(): void
    {
        [, $subscription] = $this->seedActiveSubscription('2026-01-31');

        $this->artisan('billing:generate-monthly', ['--month' => '2026-02'])
            ->assertExitCode(0);

        $this->assertDatabaseCount('invoices', 1);
        $invoice = Invoice::first();
        $this->assertEquals('INV-202602-SUB' . $subscription->id, $invoice->invoice_number);
        $this->assertEquals('2026-02-28', $invoice->due_date->toDateString());
        $this->assertEquals(150000, (int) $invoice->amount);

        // Menjalankan ulang di bulan yang sama tidak boleh membuat duplikat
        $this->artisan('billing:generate-monthly', ['--month' => '2026-02'])
            ->assertExitCode(0);

        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_sync_paid_invoice_job_throws_when_mikrotik_activation_fails(): void
    {
        [, $subscription] = $this->seedActiveSubscription();
        $invoice = Invoice::create([
            'subscription_id' => $subscription->id,
            'invoice_number' => 'INV-RETRY-001',
            'amount' => 150000,
            'status' => 'paid',
            'due_date' => now()->toDateString(),
        ]);

        $networkMock = Mockery::mock(NetworkService::class);
        $networkMock->shouldReceive('enableCustomer')->once()->andReturn(false);

        $this->expectException(RuntimeException::class);

        (new SyncPaidInvoiceHardwareJob($invoice))->handle($networkMock);
    }

    public function test_daily_billing_defers_db_isolation_when_router_fails(): void
    {
        [$customer, $subscription] = $this->seedActiveSubscription();
        Invoice::create([
            'subscription_id' => $subscription->id,
            'invoice_number' => 'INV-OVERDUE-001',
            'amount' => 150000,
            'status' => 'unpaid',
            'due_date' => now()->subDays(2)->toDateString(),
        ]);

        $networkMock = Mockery::mock(NetworkService::class);
        $networkMock->shouldReceive('disableCustomer')->once()->andReturn(false);
        $this->app->instance(NetworkService::class, $networkMock);

        $this->artisan('billing:process-daily')->assertExitCode(0);

        $this->assertFalse((bool) $customer->fresh()->is_isolated);
        $this->assertEquals('active', $subscription->fresh()->status);
    }

    public function test_admin_updating_invoice_amount_clears_stale_doku_payment_url(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        [, $subscription] = $this->seedActiveSubscription();
        $invoice = Invoice::create([
            'subscription_id' => $subscription->id,
            'invoice_number' => 'INV-EDIT-001',
            'amount' => 150000,
            'status' => 'unpaid',
            'due_date' => now()->addDays(5)->toDateString(),
            'payment_url' => 'https://sandbox.doku.com/checkout-link-v2/old',
            'payment_expired_at' => now()->addHour(),
        ]);

        $response = $this->actingAs($admin)->put(route('admin.billing.update', $invoice), [
            'amount' => 200000,
            'due_date' => now()->addDays(10)->toDateString(),
            'status' => 'unpaid',
        ]);

        $response->assertRedirect(route('admin.billing.show', $invoice->id));
        $invoice->refresh();
        $this->assertEquals(200000, (int) $invoice->amount);
        $this->assertNull($invoice->payment_url);
        $this->assertNull($invoice->payment_expired_at);
    }
}
