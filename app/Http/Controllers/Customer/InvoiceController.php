<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Jobs\SyncPaidInvoiceHardwareJob;
use App\Models\Invoice;
use App\Services\DokuService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class InvoiceController extends Controller
{
    public function __construct(private readonly DokuService $dokuService)
    {
    }

    public function index()
    {
        $customer = Auth::user()->customer;
        $invoices = [];

        if ($customer) {
            $invoices = Invoice::with('subscription.customer')
                ->whereHas('subscription', function ($query) use ($customer) {
                    $query->where('customer_id', $customer->id);
                })
                ->latest()
                ->paginate(10);
        }

        return view('user.billing.index', compact('invoices'));
    }

    public function show(Invoice $invoice)
    {
        $invoice->load('subscription.customer.user');

        if ($invoice->subscription->customer->user_id !== Auth::id()) {
            abort(403, 'Akses Ditolak.');
        }

        $dokuCheckoutJsUrl = $this->dokuService->checkoutJsUrl();

        return view('user.billing.show', compact('invoice', 'dokuCheckoutJsUrl'));
    }

    public function print(Invoice $invoice)
    {
        $invoice->load('subscription.customer.user', 'subscription.customer.lead', 'subscription.package');

        if ($invoice->subscription->customer->user_id !== Auth::id()) {
            abort(403, 'Akses Ditolak.');
        }

        $backUrl = route('client.billing.show', $invoice);
        return view('billing.print', compact('invoice', 'backUrl'));
    }

    /**
     * Handle customer self-service payment via DOKU Checkout.
     */
    public function pay(Request $request, Invoice $invoice)
    {
        $invoice->load('subscription.customer.user', 'subscription.package');

        if ($invoice->subscription->customer->user_id !== Auth::id()) {
            abort(403, 'Akses Ditolak.');
        }

        if ($invoice->status === 'paid') {
            return back()->with('info', 'Tagihan ini sudah berstatus lunas.');
        }

        $hasActivePaymentUrl = !empty($invoice->payment_url)
            && ($invoice->payment_expired_at === null || $invoice->payment_expired_at->isFuture());

        if (!$hasActivePaymentUrl) {
            $customerUser = $invoice->subscription->customer->user ?? Auth::user();
            $customerProfile = $invoice->subscription->customer;

            $package = $invoice->subscription->package;
            $packagePrice = $package ? (int) $package->price : 0;
            $totalAmount = (int) $invoice->amount;
            $installationFee = $totalAmount > $packagePrice ? ($totalAmount - $packagePrice) : 0;

            $lineItems = [];
            if ($packagePrice > 0 && $installationFee > 0) {
                $lineItems[] = [
                    'name' => 'Paket: ' . ($package->name ?? 'Internet Service'),
                    'price' => $packagePrice,
                    'quantity' => 1,
                ];
                $lineItems[] = [
                    'name' => 'Biaya Instalasi / Pasang Baru',
                    'price' => $installationFee,
                    'quantity' => 1,
                ];
            } else {
                $lineItems[] = [
                    'name' => 'Langganan Internet: ' . ($package->name ?? 'Internet Service'),
                    'price' => $totalAmount,
                    'quantity' => 1,
                ];
            }

            $customerData = [
                'id' => $customerProfile->customer_code ?? ('CUST-' . $customerProfile->id),
                'name' => $customerProfile->name ?? $customerUser->name,
                'email' => $customerUser->email,
                'phone' => $customerProfile->phone_number ?? '',
                'address' => $customerProfile->address_installation ?? '',
            ];

            try {
                $result = $this->dokuService->createPayment(
                    $invoice,
                    $customerData,
                    $lineItems,
                    route('client.billing.show', $invoice)
                );

                $invoice->update([
                    'payment_url' => $result['payment_url'],
                    'payment_expired_at' => $result['expired_at'],
                ]);
            } catch (\Throwable $e) {
                return back()->with('error', 'Gagal memproses pembayaran DOKU: ' . $e->getMessage());
            }
        }

        return back()->with('payment_url', $invoice->payment_url);
    }

    /**
     * Sinkronisasi status transaksi langsung dari DOKU Orders API.
     */
    public function checkStatus(Request $request, Invoice $invoice)
    {
        $invoice->load('subscription.customer.user');

        if ($invoice->subscription->customer->user_id !== Auth::id()) {
            abort(403, 'Akses Ditolak.');
        }

        if ($invoice->status === 'paid') {
            return back()->with('info', 'Tagihan ini sudah berstatus lunas.');
        }

        try {
            $response = $this->dokuService->checkStatus($invoice->invoice_number);

            if ($response->status() === 404) {
                return back()->with('info', 'Transaksi belum tercatat di DOKU. Silakan klik Bayar Tagihan Sekarang.');
            }

            if (!$response->successful()) {
                $msg = $response->json('error.message') ?? ("HTTP {$response->status()}");
                return back()->with('error', 'Gagal memeriksa status dari DOKU: ' . $msg);
            }

            $transactionStatus = strtoupper((string) $response->json('transaction.status', ''));
            $orderStatus = strtoupper((string) $response->json('order.status', ''));
            $channelId = $response->json('channel.id') ?: 'doku';

            if ($transactionStatus === 'SUCCESS') {
                $markedPaid = DB::transaction(function () use ($invoice, $channelId): bool {
                    $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->first();
                    if (!$locked || $locked->status === 'paid') {
                        return false;
                    }

                    $locked->update([
                        'status' => 'paid',
                        'paid_at' => now(),
                        'payment_method' => strtolower($channelId),
                    ]);

                    return true;
                });

                if ($markedPaid) {
                    SyncPaidInvoiceHardwareJob::dispatch($invoice->fresh());
                }

                return back()->with('info', 'Pembayaran berhasil dikonfirmasi! Tagihan telah lunas.');
            }

            if ($orderStatus === 'ORDER_EXPIRED' || $transactionStatus === 'EXPIRED') {
                $invoice->update([
                    'status' => 'unpaid',
                    'payment_url' => null,
                    'payment_expired_at' => null,
                ]);

                return back()->with('error', 'Sesi pembayaran telah kedaluwarsa. Silakan lakukan pembayaran ulang.');
            }

            $displayStatus = $transactionStatus ?: ($orderStatus ?: 'MENUNGGU PEMBAYARAN');
            return back()->with('info', 'Status pembayaran di DOKU: ' . $displayStatus);
        } catch (\Throwable $e) {
            return back()->with('error', 'Gagal memeriksa status dari DOKU: ' . $e->getMessage());
        }
    }
}
