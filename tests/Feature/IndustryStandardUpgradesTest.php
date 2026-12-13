<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\User;
use App\Services\NetworkService;
use App\Services\WhatsappService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RouterOS\Client;
use RouterOS\Query;
use Tests\TestCase;

class IndustryStandardUpgradesTest extends TestCase
{
    use RefreshDatabase;

    private function seedCustomerWithInvoice(): array
    {
        $user = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $pkg = Package::create(['name' => 'Home Pro 50 Mbps', 'speed_mbps' => 50, 'price' => 250000, 'installation_fee' => 100000]);
        $lead = Lead::create(['package_id' => $pkg->id, 'name' => 'Uji Pro', 'phone' => '08123456789', 'address' => 'Jl. Industri 1', 'status' => 'aktif']);
        $cust = Customer::create([
            'user_id' => $user->id,
            'lead_id' => $lead->id,
            'customer_code' => 'CUST-STD-1',
            'phone_number' => '08123456789',
            'address_installation' => 'Jl. Industri 1',
            'is_isolated' => false,
        ]);
        $sub = Subscription::create([
            'customer_id' => $cust->id,
            'package_id' => $pkg->id,
            'pppoe_username' => 'prouser@net',
            'pppoe_password' => 'pass123',
            'status' => 'active',
        ]);
        $inv = Invoice::create([
            'subscription_id' => $sub->id,
            'invoice_number' => 'INV-STD-001',
            'amount' => 350000,
            'status' => 'paid',
            'due_date' => now()->addDays(7),
            'paid_at' => now(),
            'payment_method' => 'qris',
        ]);

        return [$user, $cust, $sub, $inv];
    }

    public function test_mikrotik_profile_isolation_mode_switches_profile_and_restores_on_enable(): void
    {
        config([
            'services.mikrotik.isolation_mode' => 'profile',
            'services.mikrotik.isolation_profile' => 'ISOLIR',
        ]);

        [, , $sub] = $this->seedCustomerWithInvoice();

        $captured = [];
        $fakeClient = Mockery::mock(Client::class);
        $fakeClient->shouldReceive('query')->andReturnUsing(function (Query $query) use (&$captured) {
            $endpoint = $query->getEndpoint();
            $captured[] = ['endpoint' => $endpoint, 'attributes' => $query->getQuery()];

            $resp = match ($endpoint) {
                '/ppp/secret/print' => [['.id' => '*10', 'name' => 'prouser@net']],
                '/ppp/active/print' => [['.id' => '*99', 'name' => 'prouser@net']],
                default => [],
            };

            $reader = Mockery::mock();
            $reader->shouldReceive('read')->andReturn($resp);
            return $reader;
        });

        $service = Mockery::mock(NetworkService::class)->makePartial();
        $service->shouldReceive('getClient')->andReturn($fakeClient);

        $this->assertTrue($service->disableCustomer($sub));
        $this->assertEquals('isolated', $sub->fresh()->status);

        $setOnIsolate = collect($captured)->firstWhere('endpoint', '/ppp/secret/set');
        $this->assertContains('=profile=ISOLIR', $setOnIsolate['attributes']);
        $this->assertContains('=disabled=no', $setOnIsolate['attributes']);

        $captured = [];
        $this->assertTrue($service->enableCustomer($sub->fresh()));
        $this->assertEquals('active', $sub->fresh()->status);

        $setOnEnable = collect($captured)->firstWhere('endpoint', '/ppp/secret/set');
        $this->assertContains('=profile=Home Pro 50 Mbps', $setOnEnable['attributes']);
        $this->assertContains('=disabled=no', $setOnEnable['attributes']);
        $this->assertNotNull(collect($captured)->firstWhere('endpoint', '/ppp/active/remove'));
    }

    public function test_invoice_print_enforces_owner_authorization_and_renders_receipt(): void
    {
        [$owner, , , $inv] = $this->seedCustomerWithInvoice();
        $otherCustomer = User::factory()->create(['role' => 'customer', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $this->actingAs($owner)
            ->get(route('client.billing.print', $inv))
            ->assertStatus(200)
            ->assertSee('KWITANSI')
            ->assertSee('INV-STD-001');

        $this->actingAs($otherCustomer)
            ->get(route('client.billing.print', $inv))
            ->assertStatus(403);

        $this->actingAs($admin)
            ->get(route('admin.billing.print', $inv))
            ->assertStatus(200)
            ->assertSee('PT. Mandiri Global Data');
    }

    public function test_whatsapp_cloud_api_driver_sends_meta_graph_payload(): void
    {
        config([
            'services.whatsapp.driver' => 'cloud_api',
            'services.whatsapp.cloud_api_url' => 'https://graph.facebook.com/v21.0',
            'services.whatsapp.cloud_phone_number_id' => '123456789',
            'services.whatsapp.cloud_access_token' => 'meta-cloud-secret',
        ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/123456789/messages' => Http::response(['messages' => [['id' => 'wamid.1']]], 200),
        ]);

        $ok = WhatsappService::send('081234567890', 'Halo Cloud API');

        $this->assertTrue($ok);
        Http::assertSent(function (Request $req): bool {
            return $req->url() === 'https://graph.facebook.com/v21.0/123456789/messages'
                && $req->hasHeader('Authorization', 'Bearer meta-cloud-secret')
                && $req['messaging_product'] === 'whatsapp'
                && $req['to'] === '6281234567890'
                && $req['text']['body'] === 'Halo Cloud API';
        });
    }

    public function test_superadmin_maintenance_shows_failed_jobs_and_can_flush(): void
    {
        $superAdmin = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);

        DB::table('failed_jobs')->insert([
            'uuid' => '11111111-2222-3333-4444-555555555555',
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => "RuntimeException: MikroTik timeout\n#0 test",
            'failed_at' => now(),
        ]);

        $this->actingAs($superAdmin)
            ->get(route('superadmin.maintenance.index'))
            ->assertStatus(200)
            ->assertSee('11111111-2222-3333-4444-555555555555')
            ->assertSee('MikroTik timeout');

        $this->actingAs($superAdmin)
            ->post(route('superadmin.maintenance.failedJobs.flush'))
            ->assertRedirect();

        $this->assertEquals(0, DB::table('failed_jobs')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'queue_flush_failed']);
    }

    public function test_private_documents_and_house_photo_stream_from_s3_object_storage(): void
    {
        Storage::fake('s3');
        config([
            'filesystems.private_disk' => 's3',
            'filesystems.public_disk' => 's3',
        ]);

        Storage::disk('s3')->put('uploads/ktp/ktp-b2.jpg', 'fake-ktp-bytes');
        Storage::disk('s3')->put('uploads/house/house-b2.jpg', 'fake-house-bytes');

        $mkt = User::factory()->create(['role' => 'marketing', 'is_active' => true]);
        $pkg = Package::create(['name' => 'Home 20M', 'speed_mbps' => 20, 'price' => 150000]);
        $lead = Lead::create([
            'marketing_id' => $mkt->id,
            'package_id' => $pkg->id,
            'name' => 'B2 Customer',
            'phone' => '0812000999',
            'address' => 'Jl. B2',
            'status' => 'prospek',
            'ktp_image_path' => 'uploads/ktp/ktp-b2.jpg',
            'house_image_path' => 'uploads/house/house-b2.jpg',
        ]);

        $this->actingAs($mkt)->get(route('documents.ktp', $lead))->assertStatus(200);
        $this->actingAs($mkt)->get(route('documents.house_photo', $lead))->assertStatus(200);
    }
}
