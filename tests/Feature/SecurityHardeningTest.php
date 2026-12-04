<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\NetworkAsset;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Ticket;
use App\Models\User;
use App\Services\DokuService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_marketing_cannot_modify_or_convert_another_marketings_lead(): void
    {
        $mktA = User::factory()->create(['role' => 'marketing', 'is_active' => true]);
        $mktB = User::factory()->create(['role' => 'marketing', 'is_active' => true]);
        $pkg = Package::create(['name' => 'Paket 20M', 'speed_mbps' => 20, 'price' => 150000, 'installation_fee' => 100000]);
        $odp = NetworkAsset::create([
            'name' => 'ODP-SEC-1', 'type' => 'ODP', 'location' => 'Loc', 'brand' => 'ZTE',
            'is_active' => true, 'port_capacity' => 8, 'odp_available_ports' => 8,
        ]);

        $lead = Lead::create([
            'marketing_id' => $mktA->id,
            'package_id' => $pkg->id,
            'name' => 'Lead Milik A',
            'phone' => '0812000001',
            'address' => 'Jl. A',
            'status' => 'prospek',
        ]);

        $this->actingAs($mktB)->post(route('marketing.leads.survey', $lead))->assertStatus(403);
        $this->actingAs($mktB)->post(route('marketing.leads.convert', $lead), ['odp_id' => $odp->id])->assertStatus(403);
        $this->actingAs($mktB)->put(route('marketing.leads.update', $lead), [
            'name' => 'Dibajak', 'phone' => '0812000001', 'package_id' => $pkg->id,
        ])->assertStatus(403);
    }

    public function test_converted_customer_receives_random_strong_password_and_can_access_profile(): void
    {
        $mkt = User::factory()->create(['role' => 'marketing', 'is_active' => true]);
        $pkg = Package::create(['name' => 'Paket 20M', 'speed_mbps' => 20, 'price' => 150000, 'installation_fee' => 100000]);
        $odp = NetworkAsset::create([
            'name' => 'ODP-SEC-2', 'type' => 'ODP', 'location' => 'Loc', 'brand' => 'ZTE',
            'is_active' => true, 'port_capacity' => 8, 'odp_available_ports' => 8,
        ]);

        $lead = Lead::create([
            'marketing_id' => $mkt->id,
            'package_id' => $pkg->id,
            'name' => 'Pelanggan Aman',
            'email' => 'aman@example.test',
            'phone' => '0812000002',
            'address' => 'Jl. Aman',
            'status' => 'prospek',
        ]);

        $response = $this->actingAs($mkt)->post(route('marketing.leads.convert', $lead), ['odp_id' => $odp->id]);
        $generated = session('generated_credential');

        $this->assertNotNull($generated);
        $this->assertNotEquals('password', $generated['password']);
        $this->assertGreaterThanOrEqual(12, strlen($generated['password']));

        $customerUser = User::where('email', 'aman@example.test')->firstOrFail();
        $this->actingAs($customerUser)->get(route('profile.show'))->assertStatus(200);
    }

    public function test_unrelated_marketing_and_unassigned_technician_cannot_view_ktp(): void
    {
        $mktA = User::factory()->create(['role' => 'marketing', 'is_active' => true]);
        $mktB = User::factory()->create(['role' => 'marketing', 'is_active' => true]);
        $techUnassigned = User::factory()->create(['role' => 'technician', 'is_active' => true]);
        $pkg = Package::create(['name' => 'Paket 20M', 'speed_mbps' => 20, 'price' => 150000]);

        $lead = Lead::create([
            'marketing_id' => $mktA->id,
            'package_id' => $pkg->id,
            'name' => 'PII Owner',
            'phone' => '0812000003',
            'address' => 'Jl. PII',
            'status' => 'prospek',
            'ktp_image_path' => 'uploads/ktp/nonexistent.jpg',
        ]);

        $this->actingAs($mktB)->get(route('documents.ktp', $lead))->assertStatus(403);
        $this->actingAs($techUnassigned)->get(route('documents.ktp', $lead))->assertStatus(403);
        // Owner marketing passes auth (404 because file doesn't exist on disk)
        $this->actingAs($mktA)->get(route('documents.ktp', $lead))->assertStatus(404);
    }

    public function test_resolved_ticket_cannot_be_resubmitted(): void
    {
        $tech = User::factory()->create(['role' => 'technician', 'is_active' => true]);
        $ticket = Ticket::create([
            'technician_id' => $tech->id,
            'type' => 'repair',
            'status' => 'resolved',
            'subject' => 'Sudah Selesai',
        ]);

        $response = $this->actingAs($tech)->put(route('technician.process.update', $ticket), [
            'technical_notes' => 'Coba timpa ulang',
        ]);

        $response->assertRedirect(route('technician.process.index'));
        $response->assertSessionHas('error');
    }

    public function test_doku_webhook_rejects_amount_mismatch_and_stale_timestamp(): void
    {
        config([
            'services.doku.client_id' => 'BRN-SEC-01',
            'services.doku.secret_key' => 'SK-SEC-SECRET',
        ]);

        $user = User::factory()->create(['role' => 'customer']);
        $pkg = Package::create(['name' => 'Paket 20M', 'speed_mbps' => 20, 'price' => 150000]);
        $lead = Lead::create(['package_id' => $pkg->id, 'name' => 'U', 'phone' => '081', 'address' => 'A', 'status' => 'aktif']);
        $cust = Customer::create(['user_id' => $user->id, 'lead_id' => $lead->id, 'customer_code' => 'C-SEC', 'phone_number' => '081', 'address_installation' => 'A']);
        $sub = Subscription::create(['customer_id' => $cust->id, 'package_id' => $pkg->id, 'status' => 'isolated']);
        $inv = Invoice::create(['subscription_id' => $sub->id, 'invoice_number' => 'INV-SEC-1', 'amount' => 150000, 'status' => 'unpaid', 'due_date' => now()->addDays(5)]);

        $svc = app(DokuService::class);

        // 1. Valid signature but amount mismatch -> 400
        $rawMismatch = json_encode([
            'order' => ['invoice_number' => 'INV-SEC-1', 'amount' => 1000],
            'transaction' => ['status' => 'SUCCESS'],
        ], JSON_UNESCAPED_SLASHES);
        $nowTs = gmdate('Y-m-d\TH:i:s\Z');
        $sigMismatch = $svc->generateSignature('req-1', $nowTs, '/doku/notification', $rawMismatch, 'BRN-SEC-01', 'SK-SEC-SECRET');

        $this->call('POST', route('doku.notification'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_CLIENT_ID' => 'BRN-SEC-01',
            'HTTP_REQUEST_ID' => 'req-1',
            'HTTP_REQUEST_TIMESTAMP' => $nowTs,
            'HTTP_SIGNATURE' => $sigMismatch,
        ], $rawMismatch)->assertStatus(400);

        $this->assertEquals('unpaid', $inv->fresh()->status);

        // 2. Stale timestamp (>5 min old) -> 403
        $rawOk = json_encode([
            'order' => ['invoice_number' => 'INV-SEC-1', 'amount' => 150000],
            'transaction' => ['status' => 'SUCCESS'],
        ], JSON_UNESCAPED_SLASHES);
        $staleTs = now()->subMinutes(10)->utc()->format('Y-m-d\TH:i:s\Z');
        $sigStale = $svc->generateSignature('req-2', $staleTs, '/doku/notification', $rawOk, 'BRN-SEC-01', 'SK-SEC-SECRET');

        $this->call('POST', route('doku.notification'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_CLIENT_ID' => 'BRN-SEC-01',
            'HTTP_REQUEST_ID' => 'req-2',
            'HTTP_REQUEST_TIMESTAMP' => $staleTs,
            'HTTP_SIGNATURE' => $sigStale,
        ], $rawOk)->assertStatus(403);

        $this->assertEquals('unpaid', $inv->fresh()->status);
    }

    public function test_admin_manual_billing_actions_record_audit_logs(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $user = User::factory()->create(['role' => 'customer']);
        $pkg = Package::create(['name' => 'Paket 20M', 'speed_mbps' => 20, 'price' => 150000]);
        $lead = Lead::create(['package_id' => $pkg->id, 'name' => 'U', 'phone' => '081', 'address' => 'A', 'status' => 'aktif']);
        $cust = Customer::create(['user_id' => $user->id, 'lead_id' => $lead->id, 'customer_code' => 'C-AUD', 'phone_number' => '081', 'address_installation' => 'A']);
        $sub = Subscription::create(['customer_id' => $cust->id, 'package_id' => $pkg->id, 'status' => 'isolated']);
        $inv = Invoice::create(['subscription_id' => $sub->id, 'invoice_number' => 'INV-AUD-1', 'amount' => 150000, 'status' => 'unpaid', 'due_date' => now()->addDays(5)]);

        $this->actingAs($admin)->post(route('admin.billing.markAsPaid', $inv))->assertRedirect();

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $admin->id,
            'action' => 'invoice_marked_paid_manual',
        ]);
    }
}
