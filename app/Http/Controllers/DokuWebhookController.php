<?php

namespace App\Http\Controllers;

use App\Jobs\SyncPaidInvoiceHardwareJob;
use App\Models\Invoice;
use App\Services\DokuService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DokuWebhookController extends Controller
{
    public function __construct(private readonly DokuService $dokuService)
    {
    }

    /**
     * Handle incoming HTTP notification webhook from DOKU Checkout.
     */
    public function handleNotification(Request $request)
    {
        $payload = $request->all();
        Log::info('DOKU Webhook Received:', $payload);

        if (!$this->dokuService->isConfigured()) {
            Log::error('DOKU Webhook: DOKU Client ID or Secret Key is not configured in environment.');
            return response()->json(['message' => 'DOKU credentials are not configured'], 500);
        }

        if (!$this->dokuService->verifyWebhookSignature($request)) {
            Log::warning('DOKU Webhook: Invalid signature', [
                'client_id' => $request->header('Client-Id'),
                'request_id' => $request->header('Request-Id'),
                'invoice_number' => $request->input('order.invoice_number'),
            ]);
            return response()->json(['message' => 'Invalid signature'], 403);
        }

        $invoiceNumber = $request->input('order.invoice_number');
        if (empty($invoiceNumber)) {
            Log::warning('DOKU Webhook: Missing order.invoice_number in payload.');
            return response()->json(['message' => 'Missing invoice number'], 400);
        }

        $invoice = Invoice::where('invoice_number', $invoiceNumber)->first();
        if (!$invoice) {
            Log::warning('DOKU Webhook: Invoice not found for invoice_number ' . $invoiceNumber);
            return response()->json(['message' => 'Invoice not found'], 404);
        }

        // Idempotency: jika invoice sudah lunas, langsung return 200 OK
        if ($invoice->status === 'paid') {
            Log::info("DOKU Webhook: Invoice #{$invoice->invoice_number} is already paid. Skipping duplicate processing.");
            return response()->json(['message' => 'Already processed'], 200);
        }

        $transactionStatus = strtoupper((string) $request->input('transaction.status', ''));
        $orderStatus = strtoupper((string) $request->input('order.status', ''));
        $channelId = $request->input('channel.id') ?: 'doku';

        if ($transactionStatus === 'SUCCESS') {
            $reportedAmount = $request->input('order.amount');
            if ($reportedAmount !== null && (int) round((float) $reportedAmount) !== (int) round((float) $invoice->amount)) {
                Log::error('DOKU Webhook: Amount mismatch detected!', [
                    'invoice_number' => $invoice->invoice_number,
                    'expected_amount' => (int) round((float) $invoice->amount),
                    'reported_amount' => (int) round((float) $reportedAmount),
                ]);
                return response()->json(['message' => 'Amount mismatch'], 400);
            }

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

            if (!$markedPaid) {
                Log::info("DOKU Webhook: Invoice #{$invoice->invoice_number} was already marked paid concurrently. Skipping duplicate dispatch.");
                return response()->json(['message' => 'Already processed'], 200);
            }

            Log::info("DOKU Webhook: Invoice #{$invoice->invoice_number} successfully marked as PAID via {$channelId}.");

            SyncPaidInvoiceHardwareJob::dispatch($invoice->fresh());
            Log::info("DOKU Webhook: SyncPaidInvoiceHardwareJob dispatched for Invoice #{$invoice->invoice_number}.");
        } elseif ($orderStatus === 'ORDER_EXPIRED' || $transactionStatus === 'EXPIRED') {
            $invoice->update([
                'status' => 'unpaid',
                'payment_url' => null,
                'payment_expired_at' => null,
            ]);
            Log::info("DOKU Webhook: Invoice #{$invoice->invoice_number} expired; payment_url cleared.");
        } else {
            Log::info("DOKU Webhook: Invoice #{$invoice->invoice_number} status received (transaction: {$transactionStatus}, order: {$orderStatus}).");
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Notification processed successfully',
        ], 200);
    }
}
