<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\Ticket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class CustomerDocumentController extends Controller
{
    private function authorizeDocumentAccess(Lead $lead): void
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();

        if (in_array($user->role, ['super_admin', 'admin'], true)) {
            return;
        }

        if ($user->role === 'marketing' && $lead->marketing_id === $user->id) {
            return;
        }

        if ($user->role === 'technician') {
            $hasAssignedTicket = Ticket::where('technician_id', $user->id)
                ->where(function ($q) use ($lead) {
                    $q->where('lead_id', $lead->id);
                    if ($lead->customer) {
                        $q->orWhere('customer_id', $lead->customer->id);
                    }
                })
                ->exists();
            if ($hasAssignedTicket) {
                return;
            }
        }

        if ($user->role === 'customer' && $user->customer?->lead_id === $lead->id) {
            return;
        }

        abort(403, 'Akses Ditolak. Anda tidak memiliki izin untuk melihat dokumen ini.');
    }

    /**
     * Tampilkan berkas KTP secara aman bagi user yang terotentikasi dan memiliki izin.
     */
    public function showKtp(Lead $lead)
    {
        $this->authorizeDocumentAccess($lead);

        if (empty($lead->ktp_image_path)) {
            abort(404, 'Dokumen KTP tidak ditemukan pada lead ini.');
        }

        // Cek disk local (penyimpanan privat baru)
        if (Storage::disk('local')->exists($lead->ktp_image_path)) {
            return response()->file(Storage::disk('local')->path($lead->ktp_image_path));
        }

        // Fallback backward-compatibility untuk file lama di disk public
        if (Storage::disk('public')->exists($lead->ktp_image_path)) {
            return response()->file(Storage::disk('public')->path($lead->ktp_image_path));
        }

        abort(404, 'File fisik KTP tidak ditemukan pada server.');
    }

    /**
     * Tampilkan foto calon pelanggan secara aman bagi user yang terotentikasi dan memiliki izin.
     */
    public function showCustomerPhoto(Lead $lead)
    {
        $this->authorizeDocumentAccess($lead);

        if (empty($lead->customer_image_path)) {
            abort(404, 'Foto calon pelanggan tidak ditemukan pada lead ini.');
        }

        // Cek disk local (penyimpanan privat)
        if (Storage::disk('local')->exists($lead->customer_image_path)) {
            return response()->file(Storage::disk('local')->path($lead->customer_image_path));
        }

        // Fallback backward-compatibility jika file lama berada di disk public
        if (Storage::disk('public')->exists($lead->customer_image_path)) {
            return response()->file(Storage::disk('public')->path($lead->customer_image_path));
        }

        abort(404, 'File fisik foto calon pelanggan tidak ditemukan pada server.');
    }
}
