<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\RolePermission;
use App\Models\Subscription;
use App\Services\NetworkService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

class CustomerController extends Controller
{
    public function index(Request $request)
    {
        $query = Customer::whereHas('user', function ($q) {
            $q->where('role', 'customer');
        })->with(['user', 'subscriptions']);

        // Search by customer code, name, or phone number
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('customer_code', 'like', "%{$search}%")
                  ->orWhereHas('user', function ($userQuery) use ($search) {
                      $userQuery->where('name', 'like', "%{$search}%");
                  })
                  ->orWhere('phone_number', 'like', "%{$search}%");
            });
        }

        $customers = $query->paginate(15);
        return view('admin.customers.index', compact('customers'));
    }

    public function show(Customer $customer)
    {
        $customer->load(['user', 'subscriptions.package', 'lead', 'tickets']);
        return view('admin.customers.show', compact('customer'));
    }

    public function edit(Customer $customer)
    {
        return view('admin.customers.edit', compact('customer'));
    }

    public function update(Request $request, Customer $customer)
    {
        $validated = $request->validate([
            'phone_number' => 'required|string',
            'address_installation' => 'required|string',
            'coordinates' => 'nullable|string',
        ]);

        $customer->update($validated);

        return redirect()->route('admin.customers.show', $customer)->with('success', 'Data pelanggan berhasil diperbarui');
    }

    private function ensureCustomerPermission(string $permission): void
    {
        $user = Auth::user();
        if (!$user || $user->role === 'super_admin') {
            return;
        }
        if (RolePermission::where('role', $user->role)->exists() && !$user->hasPermission($permission)) {
            abort(403, 'Anda tidak memiliki izin untuk aksi pelanggan ini.');
        }
    }

    public function isolate(Request $request, Customer $customer)
    {
        if ($request->isMethod('get')) {
            return redirect()->route('admin.customers.show', $customer);
        }

        $this->ensureCustomerPermission('customers.isolate');

        $reason = $request->validate(['reason' => 'required|string'])['reason'];

        Subscription::where('customer_id', $customer->id)
            ->update(['status' => 'isolated']);

        $customer->update(['is_isolated' => true]);

        // Putus koneksi PPPoE & masukkan ke blacklist address-list MikroTik
        try {
            $networkService = app(NetworkService::class);
            foreach ($customer->subscriptions as $subscription) {
                $networkService->disableCustomer($subscription);
            }
        } catch (Throwable $e) {
            Log::error("CustomerController isolate: Gagal isolir router untuk Customer #{$customer->id}: " . $e->getMessage());
        }

        // Log activity
        $customerName = $customer->user?->name ?? $customer->customer_code;
        \App\Models\AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'isolate_customer',
            'description' => "Pelanggan {$customer->customer_code} ({$customerName}) diisolir. Alasan: {$reason}",
            'details' => [
                'reason' => $reason,
                'customer_id' => $customer->id,
                'customer_code' => $customer->customer_code,
            ],
        ]);

        return redirect()->route('admin.customers.show', $customer)->with('success', 'Pelanggan berhasil diisolir');
    }

    public function activate(Request $request, Customer $customer)
    {
        if ($request->isMethod('get')) {
            return redirect()->route('admin.customers.show', $customer);
        }

        $this->ensureCustomerPermission('customers.isolate');

        Subscription::where('customer_id', $customer->id)
            ->update(['status' => 'active']);

        $customer->update(['is_isolated' => false]);

        // Aktifkan kembali koneksi PPPoE di MikroTik
        try {
            $networkService = app(NetworkService::class);
            foreach ($customer->subscriptions as $subscription) {
                $networkService->enableCustomer($subscription);
            }
        } catch (Throwable $e) {
            Log::error("CustomerController activate: Gagal aktivasi router untuk Customer #{$customer->id}: " . $e->getMessage());
        }

        $customerName = $customer->user?->name ?? $customer->customer_code;
        \App\Models\AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'activate_customer',
            'description' => "Pelanggan {$customer->customer_code} ({$customerName}) diaktifkan kembali.",
            'details' => [
                'customer_id' => $customer->id,
                'customer_code' => $customer->customer_code,
            ],
        ]);

        return redirect()->route('admin.customers.show', $customer)->with('success', 'Pelanggan berhasil diaktifkan');
    }

    public function search(Request $request)
    {
        $query = $request->validate(['q' => 'required|string'])['q'];

        $customers = Customer::with(['user'])
            ->where('customer_code', 'like', "%{$query}%")
            ->orWhereHas('user', function ($q) use ($query) {
                $q->where('name', 'like', "%{$query}%");
            })
            ->get();

        return response()->json($customers);
    }
}
