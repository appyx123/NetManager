<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Models\Subscription;
use App\Services\WhatsappService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class GenerateMonthlyInvoices extends Command
{
    protected $signature = 'billing:generate-monthly
        {--month= : Target bulan dalam format YYYY-MM (default: bulan berjalan)}
        {--notify : Kirim notifikasi WhatsApp untuk setiap tagihan baru}';

    protected $description = 'Terbitkan tagihan bulanan otomatis secara idempoten untuk langganan aktif.';

    public function handle(WhatsappService $whatsappService): int
    {
        $monthOption = $this->option('month');
        try {
            $periodStart = $monthOption
                ? Carbon::createFromFormat('Y-m', $monthOption)->startOfMonth()
                : Carbon::today()->startOfMonth();
        } catch (Throwable) {
            $this->error('Format --month tidak valid. Gunakan format YYYY-MM (contoh: 2026-12).');
            return self::INVALID;
        }

        $year = $periodStart->year;
        $month = $periodStart->month;
        $daysInMonth = $periodStart->daysInMonth;
        $periodKey = $periodStart->format('Ym');
        $shouldNotify = (bool) $this->option('notify');

        $subscriptions = Subscription::with(['customer.user', 'customer.lead', 'package'])
            ->whereIn('status', ['active', 'isolated'])
            ->whereHas('customer')
            ->whereHas('package', fn ($q) => $q->where('price', '>', 0))
            ->get();

        $created = 0;
        $skipped = 0;

        foreach ($subscriptions as $subscription) {
            $alreadyBilled = Invoice::where('subscription_id', $subscription->id)
                ->whereYear('due_date', $year)
                ->whereMonth('due_date', $month)
                ->exists();

            if ($alreadyBilled) {
                $skipped++;
                continue;
            }

            $invoiceNumber = sprintf('INV-%s-SUB%d', $periodKey, $subscription->id);
            if (Invoice::where('invoice_number', $invoiceNumber)->exists()) {
                $skipped++;
                continue;
            }

            $dueDay = 10;
            if (!empty($subscription->billing_due_date)) {
                $dueDay = Carbon::parse($subscription->billing_due_date)->day;
            } elseif (!empty($subscription->installation_date)) {
                $dueDay = Carbon::parse($subscription->installation_date)->day;
            }

            $dueDate = Carbon::create($year, $month, min($dueDay, $daysInMonth));
            $amount = (float) $subscription->package->price;

            $invoice = Invoice::create([
                'subscription_id' => $subscription->id,
                'invoice_number' => $invoiceNumber,
                'amount' => $amount,
                'status' => 'unpaid',
                'due_date' => $dueDate->toDateString(),
            ]);

            $subscription->update(['billing_due_date' => $dueDate->toDateString()]);
            $created++;

            if ($shouldNotify && $subscription->customer) {
                try {
                    $customer = $subscription->customer;
                    $phone = $customer->phone_number ?? $customer->user?->phone_number ?? $customer->lead?->phone;
                    $name = $customer->user?->name ?? $customer->lead?->name ?? 'Pelanggan';
                    if ($phone) {
                        $whatsappService->sendInvoiceNotification(
                            $name,
                            $phone,
                            $invoice->invoice_number,
                            $invoice->amount,
                            $dueDate->translatedFormat('d F Y')
                        );
                    }
                } catch (Throwable $e) {
                    Log::error("GenerateMonthlyInvoices: Gagal kirim WA Invoice #{$invoice->invoice_number}: " . $e->getMessage());
                }
            }
        }

        $this->info("Generate tagihan periode {$periodStart->format('Y-m')} selesai: {$created} dibuat, {$skipped} dilewati.");
        return self::SUCCESS;
    }
}
