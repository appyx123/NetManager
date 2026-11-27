<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Lead;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Ticket;
use App\Models\User;
use App\Services\NetworkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RouterOS\Client;
use RouterOS\Query;
use Tests\TestCase;

class PppoeNetworkServiceTest extends TestCase
{
    use RefreshDatabase;

    private function createCustomerHelper(string $code = 'CUST-001', bool $isIsolated = false): array
    {
        $user = User::factory()->create(['role' => 'customer']);
        $package = Package::create([
            'name' => 'Fast Fiber 25M',
            'speed_mbps' => 25,
            'price' => 250000,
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
            'customer_code' => $code,
            'phone_number' => '081234567890',
            'address_installation' => 'Jl. Test No. 1',
            'is_isolated' => $isIsolated,
        ]);

        return [$user, $package, $lead, $customer];
    }

    private function makeServiceWithFakeRouter(array $responsesByEndpoint, array &$executedEndpoints): NetworkService
    {
        $fakeClient = Mockery::mock(Client::class);
        $fakeClient->shouldReceive('query')
            ->andReturnUsing(function (Query $query) use ($responsesByEndpoint, &$executedEndpoints) {
                $endpoint = $query->getEndpoint();
                $executedEndpoints[] = $endpoint;

                $response = $responsesByEndpoint[$endpoint] ?? [];

                $reader = Mockery::mock();
                $reader->shouldReceive('read')->andReturn($response);

                return $reader;
            });

        $service = Mockery::mock(NetworkService::class)->makePartial();
        $service->shouldReceive('getClient')->andReturn($fakeClient);

        return $service;
    }

    public function test_add_customer_provisions_profile_and_pppoe_secret(): void
    {
        [$user, $package, $lead, $customer] = $this->createCustomerHelper('CUST-001', true);

        $subscription = Subscription::create([
            'customer_id' => $customer->id,
            'package_id' => $package->id,
            'pppoe_username' => 'testuser1@net',
            'pppoe_password' => 'secret123',
            'status' => 'isolated',
            'ip_address' => '10.10.10.55/32',
        ]);
        $ticket = Ticket::create([
            'customer_id' => $customer->id,
            'type' => 'installation',
            'status' => 'resolved',
            'subject' => 'Pasang Baru',
            'device_mac' => 'AA:BB:CC:DD:EE:FF',
        ]);

        $executed = [];
        $service = $this->makeServiceWithFakeRouter([
            '/ppp/profile/print' => [],
            '/ppp/profile/add' => [],
            '/ppp/secret/print' => [],
            '/ppp/secret/add' => [],
        ], $executed);

        $result = $service->addCustomer($subscription, $ticket);

        $this->assertTrue($result);
        $this->assertEquals([
            '/ppp/profile/print',
            '/ppp/profile/add',
            '/ppp/secret/print',
            '/ppp/secret/add',
        ], $executed);
    }

    public function test_disable_customer_disables_secret_and_kicks_active_session(): void
    {
        [$user, $package, $lead, $customer] = $this->createCustomerHelper('CUST-002', false);

        $subscription = Subscription::create([
            'customer_id' => $customer->id,
            'package_id' => $package->id,
            'pppoe_username' => 'client2@net',
            'pppoe_password' => 'pass456',
            'status' => 'active',
        ]);

        $executed = [];
        $service = $this->makeServiceWithFakeRouter([
            '/ppp/secret/print' => [['.id' => '*1A', 'name' => 'client2@net']],
            '/ppp/secret/set' => [],
            '/ppp/active/print' => [['.id' => '*9F', 'name' => 'client2@net']],
            '/ppp/active/remove' => [],
        ], $executed);

        $result = $service->disableCustomer($subscription);

        $this->assertTrue($result);
        $this->assertEquals('isolated', $subscription->fresh()->status);
        $this->assertTrue((bool) $customer->fresh()->is_isolated);
        $this->assertEquals([
            '/ppp/secret/print',
            '/ppp/secret/set',
            '/ppp/active/print',
            '/ppp/active/remove',
        ], $executed);
    }

    public function test_enable_customer_enables_secret_and_updates_db(): void
    {
        [$user, $package, $lead, $customer] = $this->createCustomerHelper('CUST-003', true);

        $subscription = Subscription::create([
            'customer_id' => $customer->id,
            'package_id' => $package->id,
            'pppoe_username' => 'client3@net',
            'pppoe_password' => 'pass789',
            'status' => 'isolated',
        ]);

        $executed = [];
        $service = $this->makeServiceWithFakeRouter([
            '/ppp/secret/print' => [['.id' => '*2B', 'name' => 'client3@net']],
            '/ppp/secret/set' => [],
        ], $executed);

        $result = $service->enableCustomer($subscription);

        $this->assertTrue($result);
        $this->assertEquals('active', $subscription->fresh()->status);
        $this->assertFalse((bool) $customer->fresh()->is_isolated);
        $this->assertEquals([
            '/ppp/secret/print',
            '/ppp/secret/set',
        ], $executed);
    }

    public function test_check_status_reads_online_session_from_mikrotik(): void
    {
        $executed = [];
        $service = $this->makeServiceWithFakeRouter([
            '/ppp/active/print' => [[
                'name' => 'activeuser@net',
                'uptime' => '2h15m',
                'address' => '10.10.10.99',
                'caller-id' => '11:22:33:44:55:66',
            ]],
        ], $executed);

        $status = $service->checkStatus('activeuser@net');

        $this->assertEquals('online', $status['status']);
        $this->assertEquals('2h15m', $status['uptime']);
        $this->assertEquals('10.10.10.99', $status['ip_address']);
        $this->assertEquals('11:22:33:44:55:66', $status['caller_id']);
    }
}
