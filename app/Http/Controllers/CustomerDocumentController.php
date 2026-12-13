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

    private function streamDocument(?string $path, array $disks, string $missingMessage)
    {
        if (empty($path)) {
            abort(404, $missingMessage);
        }

        foreach (array_unique($disks) as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return Storage::disk($disk)->response($path);
            }
        }

        abort(404, $missingMessage);
    }

    /**
     * Tampilkan berkas KTP secara aman bagi user yang terotentikasi dan memiliki izin.
     */
    public function showKtp(Lead $lead)
    {
        $this->authorizeDocumentAccess($lead);

        return $this->streamDocument(
            $lead->ktp_image_path,
            [config('filesystems.private_disk', 'local'), 'local', 'public'],
            'Dokumen KTP tidak ditemukan pada lead ini.'
        );
    }

    /**
     * Tampilkan foto calon pelanggan secara aman bagi user yang terotentikasi dan memiliki izin.
     */
    public function showCustomerPhoto(Lead $lead)
    {
        $this->authorizeDocumentAccess($lead);

        return $this->streamDocument(
            $lead->customer_image_path,
            [config('filesystems.private_disk', 'local'), 'local', 'public'],
            'Foto calon pelanggan tidak ditemukan pada lead ini.'
        );
    }

    /**
     * Tampilkan foto rumah pelanggan secara aman (kompatibel dengan private bucket Backblaze B2 / S3).
     */
    public function showHousePhoto(Lead $lead)
    {
        $this->authorizeDocumentAccess($lead);

        return $this->streamDocument(
            $lead->house_image_path,
            [config('filesystems.public_disk', 'public'), 'public', 'local'],
            'Foto rumah tidak ditemukan pada lead ini.'
        );
    }
}
