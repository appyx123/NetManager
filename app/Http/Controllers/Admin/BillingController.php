<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Services\NetworkService;
use App\Services\WhatsappService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class BillingController extends Controller
{
    // 1. Tampilkan Daftar Tagihan & Statistik
    public function index(Request $request)
    {
        $query = Invoice::with(['subscription.customer.user', 'subscription.package']);

        // Filter pencarian (No. Invoice, Nama Pelanggan, Kode Pelanggan)
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                  ->orWhereHas('subscription.customer.user', function ($u) use ($search) {
                      $u->where('name', 'like', "%{$search}%");
                  })
                  ->orWhereHas('subscription.customer', function ($c) use ($search) {
                      $c->where('customer_code', 'like', "%{$search}%");
                  });
            });
        }

        // Filter status (paid / unpaid)
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $invoices = $query->latest()->paginate(15)->withQueryString();

        // Total akumulasi pendapatan lunas (Semua Periode)
        $paidTotal = (float) Invoice::where('status', 'paid')->sum('amount');

        // Total lunas bulan ini (dengan fallback ke updated_at jika paid_at null)
        $paidThisMonth = (float) Invoice::where('status', 'paid')
            ->where(function ($q) {
                $q->where(function ($sub) {
                    $sub->whereNotNull('paid_at')
                        ->whereMonth('paid_at', now()->month)
                        ->whereYear('paid_at', now()->year);
                })->orWhere(function ($sub) {
                    $sub->whereNull('paid_at')
                        ->whereMonth('updated_at', now()->month)
                        ->whereYear('updated_at', now()->year);
                });
            })
            ->sum('amount');

        $unpaidTotal = (float) Invoice::where('status', 'unpaid')->sum('amount');
        $unpaidCount = (int) Invoice::where('status', 'unpaid')->count();
        $paidCount   = (int) Invoice::where('status', 'paid')->count();

        $stats = [
            'paid_total'      => $paidTotal,
            'paid_this_month' => $paidThisMonth,
            'unpaid_total'    => $unpaidTotal,
            'unpaid_count'    => $unpaidCount,
            'paid_count'      => $paidCount,
        ];

        return view('admin.billing.index', compact('invoices', 'stats'));
    }

    // 1b. Form Buat Tagihan Manual
    public function create()
    {
        $subscriptions = Subscription::with(['customer.user', 'package'])
            ->whereIn('status', ['active', 'isolated'])
            ->whereHas('customer')
            ->latest()
            ->get();

        return view('admin.billing.create', compact('subscriptions'));
    }

    // 1c. Simpan Tagihan Manual
    public function store(Request $request)
    {
        $validated = $request->validate([
            'subscription_id' => 'required|exists:subscriptions,id',
            'amount' => 'required|numeric|min:1',
            'due_date' => 'required|date',
        ]);

        $invoice = Invoice::create([
            'subscription_id' => $validated['subscription_id'],
            'invoice_number' => 'INV-' . now()->format('Ymd') . '-' . strtoupper(Str::random(6)),
            'amount' => $validated['amount'],
            'status' => 'unpaid',
            'due_date' => $validated['due_date'],
        ]);

        return redirect()->route('admin.billing.show', $invoice->id)
            ->with('success', "Tagihan {$invoice->invoice_number} berhasil dibuat.");
    }

    // 1d. Trigger Generate Tagihan Bulanan
    public function generateMonthly()
    {
        Artisan::call('billing:generate-monthly', ['--notify' => true]);
        $output = trim(Artisan::output());

        return back()->with('success', $output ?: 'Proses generate tagihan bulanan selesai.');
    }

    // 2. Tampilkan Detail Tagihan (Invoice)
    public function show(Invoice $invoice)
    {
        $invoice->load(['subscription.customer.user', 'subscription.package']);
        return view('admin.billing.show', compact('invoice'));
    }

    // 3. Konfirmasi Pembayaran Manual (Oleh Admin)
    public function markAsPaid(Request $request, Invoice $invoice)
    {
        if ($invoice->status === 'paid') {
            return back()->with('error', 'Tagihan ini sudah lunas.');
        }

        // 1. Eksekusi pembaruan status database secara atomik
        DB::transaction(function () use ($invoice) {
            $invoice->update([
                'status' => 'paid',
                'paid_at' => now(),
                'payment_method' => 'manual_admin',
            ]);

            if ($invoice->subscription) {
                $invoice->subscription->update(['status' => 'active']);
                if ($invoice->subscription->customer) {
                    $invoice->subscription->customer->update(['is_isolated' => false]);
                }
            }
        });

        // 2. Aktifkan Router MikroTik jika pelanggan sebelumnya terisolir (di luar DB transaction)
        if ($invoice->subscription) {
            try {
                app(NetworkService::class)->enableCustomer($invoice->subscription);
            } catch (Throwable $e) {
                Log::error("Admin markAsPaid: Gagal aktivasi router: " . $e->getMessage());
            }
        }

        // Kirim WhatsApp bukti pembayaran lunas
        if ($invoice->subscription && $invoice->subscription->customer) {
            try {
                $customer = $invoice->subscription->customer;
                $customerName = $customer->user?->name ?? 'Pelanggan';
                $customerPhone = $customer->phone_number ?? $customer->user?->phone_number ?? null;

                if ($customerPhone) {
                    WhatsappService::sendPaymentSuccess(
                        $customerName,
                        $customerPhone,
                        $invoice->invoice_number,
                        $invoice->amount
                    );
                }
            } catch (Throwable $e) {
                Log::error("Admin markAsPaid: Gagal kirim WA lunas: " . $e->getMessage());
            }
        }

        return back()->with('success', 'Tagihan berhasil ditandai LUNAS secara manual dan notifikasi WhatsApp telah dikirim.');
    }

    // Tampilkan Form Edit Tagihan
    public function edit(Invoice $invoice)
    {
        $invoice->load(['subscription.customer.user', 'subscription.package']);
        return view('admin.billing.edit', compact('invoice'));
    }

    // Simpan Perubahan Tagihan
    public function update(Request $request, Invoice $invoice)
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|min:0',
            'due_date' => 'required|date',
            'status' => 'required|in:unpaid,paid',
            'paid_at' => 'nullable|date',
        ]);

        $amountChanged = (float) $validated['amount'] !== (float) $invoice->amount;
        $data = [
            'amount' => $validated['amount'],
            'due_date' => $validated['due_date'],
            'status' => $validated['status'],
        ];

        // Jika diubah jadi lunas tapi tanggal bayar kosong, otomatis isi dengan hari ini
        if ($data['status'] === 'paid') {
            $data['paid_at'] = $validated['paid_at'] ?? $invoice->paid_at ?? now();
        } else {
            $data['paid_at'] = null;
        }

        // Reset link DOKU lama agar pelanggan tidak membayar nominal lama yang sudah berubah
        if ($amountChanged || $data['status'] === 'unpaid') {
            $data['payment_url'] = null;
            $data['payment_expired_at'] = null;
        }

        $invoice->update($data);

        return redirect()->route('admin.billing.show', $invoice->id)->with('success', 'Data tagihan berhasil diperbarui oleh Admin.');
    }
}