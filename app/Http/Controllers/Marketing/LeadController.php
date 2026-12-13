<?php

namespace App\Http\Controllers\Marketing;

use App\Http\Controllers\Controller; // Wajib import Base Controller
use App\Models\Lead;
use App\Models\User;
use App\Models\Ticket;
use App\Models\Customer;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Invoice;
use App\Models\NetworkAsset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use App\Services\WhatsappService;

class LeadController extends Controller
{
    // 1. INDEX: Menampilkan Daftar Prospek
    public function index()
    {
        $user = Auth::user();

        // Admin/SuperAdmin lihat semua, Marketing lihat miliknya sendiri
        if (in_array($user->role, ['admin', 'super_admin'])) {
            $leads = Lead::with(['package', 'odp'])->orderBy('created_at', 'desc')->paginate(15);
        } else {
            $leads = Lead::with(['package', 'odp'])->where('marketing_id', $user->id)->orderBy('created_at', 'desc')->paginate(15);
        }

        $odps = NetworkAsset::where('type', 'ODP')->where('is_active', true)->orderBy('name')->get();

        return view('marketing.leads.index', compact('leads', 'odps'));
    }

    // 2. CREATE: Form Input Baru
    public function create()
    {
        $packages = Package::where('is_active', true)->get();

        // PERUBAHAN PATH VIEW
        return view('marketing.leads.create', compact('packages'));
    }

    // 3. STORE: Simpan Data Baru
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string',
            'package_id' => 'required|exists:packages,id',
            'customer_type' => 'required|in:personal,business',
            'address' => 'required|string',
            'address_installation' => 'nullable|string',
            'village' => 'nullable|string',
            'district' => 'nullable|string',
            'city' => 'nullable|string',
            'ktp_image' => 'nullable|image|max:5120',
            'house_image' => 'nullable|image|max:5120',
            'customer_image' => 'nullable|image|max:5120',
        ]);

        $package = Package::find($request->package_id);
        $isAdminOverride = in_array(Auth::user()->role, ['admin', 'super_admin'], true);
        $installationFee = ($isAdminOverride && $request->filled('installation_fee'))
            ? (float) preg_replace('/[^0-9]/', '', (string) $request->installation_fee)
            : (float) ($package?->installation_fee ?? 0);

        $privateDisk = config('filesystems.private_disk', 'local');
        $publicDisk = config('filesystems.public_disk', 'public');
        $ktpPath = null;
        $housePath = null;
        $custPath = null;

        try {
            $ktpPath = $request->file('ktp_image') ? $request->file('ktp_image')->store('uploads/ktp', $privateDisk) : null;
            $housePath = $request->file('house_image') ? $request->file('house_image')->store('uploads/house', $publicDisk) : null;
            $custPath = $request->file('customer_image') ? $request->file('customer_image')->store('uploads/customer', $privateDisk) : null;

            $lead = DB::transaction(function () use ($request, $ktpPath, $housePath, $custPath, $installationFee) {
                return Lead::create([
                    'marketing_id' => Auth::id(),
                    'name' => $request->name,
                    'phone' => $request->phone,
                    'email' => $request->email,
                    'customer_type' => $request->customer_type,
                    'business_name' => $request->business_name,
                    'address_ktp' => $request->address_ktp,
                    'address_installation' => $request->address_installation ?? $request->address,
                    'emergency_name' => $request->emergency_name,
                    'emergency_phone' => $request->emergency_phone,
                    'emergency_relation' => $request->emergency_relation,
                    'address' => $request->address,
                    'rt_rw' => $request->rt_rw,
                    'village' => $request->village,
                    'district' => $request->district,
                    'city' => $request->city,
                    'province' => $request->province,
                    'postal_code' => $request->postal_code,
                    'landmark' => $request->landmark,
                    'coordinates' => $request->coordinates,
                    'package_id' => $request->package_id,
                    'installation_fee' => $installationFee,
                    'promo_code' => $request->promo_code,
                    'status' => 'prospek',
                    'source' => $request->source,
                    'survey_date' => $request->survey_date,
                    'installation_date' => $request->installation_date,
                    'preferred_time' => $request->preferred_time,
                    'notes_summary' => $request->notes_summary,
                    'notes_obstacle' => $request->notes_obstacle,
                    'notes_special' => $request->notes_special,
                    'ktp_image_path' => $ktpPath,
                    'house_image_path' => $housePath,
                    'customer_image_path' => $custPath,
                ]);
            });

            if ($request->ajax() || $request->wantsJson()) {
                session()->flash('success', 'Prospek berhasil disimpan!');
                return response()->json([
                    'success' => true,
                    'message' => 'Prospek berhasil disimpan!',
                    'redirect' => route('marketing.leads.index')
                ]);
            }

            return redirect()->route('marketing.leads.index')->with('success', 'Prospek berhasil disimpan!');
        } catch (\Throwable $e) {
            if ($ktpPath && Storage::disk($privateDisk)->exists($ktpPath)) Storage::disk($privateDisk)->delete($ktpPath);
            if ($housePath && Storage::disk($publicDisk)->exists($housePath)) Storage::disk($publicDisk)->delete($housePath);
            if ($custPath && Storage::disk($privateDisk)->exists($custPath)) Storage::disk($privateDisk)->delete($custPath);

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gagal menyimpan data prospek: ' . $e->getMessage()
                ], 500);
            }

            return back()->withInput()->with('error', 'Gagal menyimpan prospek: ' . $e->getMessage());
        }
    }

    private function authorizeLeadAccess(Lead $lead): void
    {
        if (!in_array(Auth::user()->role, ['admin', 'super_admin'], true) && $lead->marketing_id !== Auth::id()) {
            abort(403, 'Akses ditolak.');
        }
    }

    // 4. SHOW: Lihat Detail
    public function show(Lead $lead)
    {
        $this->authorizeLeadAccess($lead);

        // PERUBAHAN PATH VIEW
        return view('marketing.leads.show', compact('lead'));
    }

    // 5. EDIT: Form Edit
    public function edit(Lead $lead)
    {
        $this->authorizeLeadAccess($lead);

        if ($lead->status === 'aktif') {
            return back()->with('error', 'Data yang sudah menjadi pelanggan tidak dapat diubah.');
        }

        $packages = Package::where('is_active', true)->get();

        // PERUBAHAN PATH VIEW
        return view('marketing.leads.edit', compact('lead', 'packages'));
    }

    // 6. UPDATE: Simpan Perubahan
    public function update(Request $request, Lead $lead)
    {
        $this->authorizeLeadAccess($lead);

        if ($lead->status === 'aktif') {
            return back()->with('error', 'Data terkunci (sudah dikonversi menjadi pelanggan).');
        }

        $request->validate([
            'name' => 'required|string',
            'phone' => 'required|string',
            'package_id' => 'required|exists:packages,id',
            'status' => 'nullable|in:prospek,survey,batal',
            'ktp_image' => 'nullable|image|max:5120',
            'house_image' => 'nullable|image|max:5120',
            'customer_image' => 'nullable|image|max:5120',
        ]);

        $package = Package::find($request->package_id);
        $isAdminOverride = in_array(Auth::user()->role, ['admin', 'super_admin'], true);
        $installationFee = ($isAdminOverride && $request->filled('installation_fee'))
            ? (float) preg_replace('/[^0-9]/', '', (string) $request->installation_fee)
            : (float) ($package?->installation_fee ?? $lead->installation_fee ?? 0);

        $privateDisk = config('filesystems.private_disk', 'local');
        $publicDisk = config('filesystems.public_disk', 'public');
        $oldKtp = $lead->ktp_image_path;
        $oldHouse = $lead->house_image_path;
        $oldCust = $lead->customer_image_path;

        $newKtp = null;
        $newHouse = null;
        $newCust = null;

        try {
            if ($request->hasFile('ktp_image')) {
                $newKtp = $request->file('ktp_image')->store('uploads/ktp', $privateDisk);
            }
            if ($request->hasFile('house_image')) {
                $newHouse = $request->file('house_image')->store('uploads/house', $publicDisk);
            }
            if ($request->hasFile('customer_image')) {
                $newCust = $request->file('customer_image')->store('uploads/customer', $privateDisk);
            }

            DB::transaction(function () use ($request, $lead, $newKtp, $newHouse, $newCust, $oldKtp, $oldHouse, $oldCust, $installationFee, $privateDisk, $publicDisk) {
                $lead->update([
                    'name' => $request->name,
                    'phone' => $request->phone,
                    'email' => $request->email,
                    'customer_type' => $request->customer_type,
                    'business_name' => $request->business_name,
                    'emergency_name' => $request->emergency_name,
                    'emergency_phone' => $request->emergency_phone,
                    'emergency_relation' => $request->emergency_relation,
                    'address' => $request->address,
                    'address_ktp' => $request->address_ktp,
                    'address_installation' => $request->address_installation,
                    'rt_rw' => $request->rt_rw,
                    'village' => $request->village,
                    'district' => $request->district,
                    'city' => $request->city,
                    'province' => $request->province,
                    'postal_code' => $request->postal_code,
                    'landmark' => $request->landmark,
                    'coordinates' => $request->coordinates,
                    'package_id' => $request->package_id,
                    'installation_fee' => $installationFee,
                    'promo_code' => $request->promo_code,
                    'status' => $request->status ?? $lead->status, // Mengizinkan update status
                    'source' => $request->source,
                    'survey_date' => $request->survey_date,
                    'installation_date' => $request->installation_date,
                    'preferred_time' => $request->preferred_time,
                    'notes_summary' => $request->notes_summary,
                    'notes_obstacle' => $request->notes_obstacle,
                    'notes_special' => $request->notes_special,
                    'ktp_image_path' => $newKtp ?? $oldKtp,
                    'house_image_path' => $newHouse ?? $oldHouse,
                    'customer_image_path' => $newCust ?? $oldCust,
                ]);

                // Hapus file lama jika ada upload baru
                if ($newKtp && $oldKtp) {
                    foreach (array_unique([$privateDisk, 'local', 'public']) as $d) {
                        if (Storage::disk($d)->exists($oldKtp)) Storage::disk($d)->delete($oldKtp);
                    }
                }
                if ($newHouse && $oldHouse) {
                    foreach (array_unique([$publicDisk, 'public']) as $d) {
                        if (Storage::disk($d)->exists($oldHouse)) Storage::disk($d)->delete($oldHouse);
                    }
                }
                if ($newCust && $oldCust) {
                    foreach (array_unique([$privateDisk, 'local', 'public']) as $d) {
                        if (Storage::disk($d)->exists($oldCust)) Storage::disk($d)->delete($oldCust);
                    }
                }
            });

            if ($request->ajax() || $request->wantsJson()) {
                session()->flash('success', 'Data berhasil diperbarui.');
                return response()->json([
                    'success' => true,
                    'message' => 'Data berhasil diperbarui.',
                    'redirect' => route('marketing.leads.index')
                ]);
            }

            return redirect()->route('marketing.leads.index')->with('success', 'Data berhasil diperbarui.');
        } catch (\Throwable $e) {
            // Hapus file baru yang gagal disimpan
            if ($newKtp && Storage::disk($privateDisk)->exists($newKtp)) Storage::disk($privateDisk)->delete($newKtp);
            if ($newHouse && Storage::disk($publicDisk)->exists($newHouse)) Storage::disk($publicDisk)->delete($newHouse);
            if ($newCust && Storage::disk($privateDisk)->exists($newCust)) Storage::disk($privateDisk)->delete($newCust);

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gagal memperbarui data: ' . $e->getMessage()
                ], 500);
            }

            return back()->withInput()->with('error', 'Gagal memperbarui data: ' . $e->getMessage());
        }
    }

    // 7. DESTROY: Hapus Data
    public function destroy(Lead $lead)
    {
        if (Auth::user()->role !== 'admin' && Auth::user()->role !== 'super_admin' && $lead->marketing_id !== Auth::id()) {
            abort(403);
        }

        $privateDisk = config('filesystems.private_disk', 'local');
        $publicDisk = config('filesystems.public_disk', 'public');

        if ($lead->ktp_image_path) {
            foreach (array_unique([$privateDisk, 'local', 'public']) as $d) {
                if (Storage::disk($d)->exists($lead->ktp_image_path)) Storage::disk($d)->delete($lead->ktp_image_path);
            }
        }
        if ($lead->house_image_path) {
            foreach (array_unique([$publicDisk, 'public']) as $d) {
                if (Storage::disk($d)->exists($lead->house_image_path)) Storage::disk($d)->delete($lead->house_image_path);
            }
        }
        if ($lead->customer_image_path) {
            foreach (array_unique([$privateDisk, 'local', 'public']) as $d) {
                if (Storage::disk($d)->exists($lead->customer_image_path)) Storage::disk($d)->delete($lead->customer_image_path);
            }
        }

        $lead->delete();
        return redirect()->route('marketing.leads.index')->with('success', 'Data prospek dihapus permanen.');
    }

    // 8. SURVEY: Kirim Permintaan Survey Lapangan ke Teknisi
    public function requestSurvey(Request $request, Lead $lead)
    {
        $this->authorizeLeadAccess($lead);

        if ($lead->status === 'aktif') {
            return back()->with('error', 'Prospek ini sudah menjadi pelanggan aktif.');
        }

        Ticket::create([
            'lead_id' => $lead->id,
            'customer_id' => null,
            'technician_id' => null,
            'type' => 'survey',
            'status' => 'open',
            'subject' => 'Survey Lokasi: ' . $lead->name,
            'description' => 'Survey kelayakan jaringan dan rekomendasi port ODP untuk calon pelanggan ' . $lead->name . '. Paket: ' . ($lead->package->name ?? '-') . '. Alamat: ' . ($lead->address_installation ?? $lead->address),
            'survey_date' => now()->toDateString(),
            'notes' => $lead->notes_summary ?? null,
        ]);

        $lead->update(['status' => 'survey']);

        return back()->with('success', 'Permintaan survey berhasil dikirim! Tiket survey telah dibuat untuk teknisi.');
    }

    // 9. CONVERT: Jadi Pelanggan & Buat Tiket Instalasi dengan Validasi ODP
    public function convert(Request $request, Lead $lead)
    {
        return $this->convertToCustomer($request, $lead);
    }

    public function convertToCustomer(Request $request, Lead $lead)
    {
        $this->authorizeLeadAccess($lead);

        if ($lead->status === 'aktif') {
            return back()->with('error', 'Sudah menjadi pelanggan.');
        }

        $request->validate([
            'odp_id' => 'required|exists:network_assets,id',
            'odp_port' => 'nullable|string|max:50',
        ]);

        $odp = NetworkAsset::findOrFail($request->odp_id);

        // Validasi ketersediaan port ODP (Hard constraint)
        if ((int) $odp->odp_available_ports <= 0) {
            return back()->with('error', 'Kapasitas ODP target sudah penuh. Silakan pilih ODP lain atau lakukan ekspansi jaringan.');
        }

        try {
            DB::transaction(function () use ($lead, $request, $odp) {
                // Lock baris ODP untuk mencegah race condition konkurensi
                $lockedOdp = NetworkAsset::where('id', $odp->id)->lockForUpdate()->firstOrFail();
                if ((int) $lockedOdp->odp_available_ports <= 0) {
                    throw new \Exception('Kapasitas ODP target sudah penuh. Silakan pilih ODP lain atau lakukan ekspansi jaringan.');
                }

                // A. Buat Akun Login User dengan password acak kriptografis aman
                $uniqueId = 'CUST-' . strtoupper(Str::random(5));
                $password = Str::password(12, letters: true, numbers: true, symbols: false);

                $user = User::create([
                    'name' => $lead->name,
                    'email' => $lead->email ?? strtolower(str_replace(' ', '', $lead->name)) . rand(100, 999) . '@net.local',
                    'password' => Hash::make($password),
                    'role' => 'customer',
                    'is_active' => true,
                ]);

                // B. Buat Data Customer (Default: is_isolated = true untuk model Pasang Dulu Baru Bayar)
                $customer = Customer::create([
                    'user_id' => $user->id,
                    'lead_id' => $lead->id,
                    'customer_code' => $uniqueId,
                    'phone_number' => $lead->phone,
                    'address_installation' => $lead->address_installation ?? $lead->address,
                    'coordinates' => $lead->coordinates,
                    'is_isolated' => true,
                ]);

                // C. Update Status Lead dan Simpan Alokasi ODP
                $lead->update([
                    'status' => 'aktif',
                    'odp_id' => $lockedOdp->id,
                    'odp_port' => $request->odp_port ?? $lead->odp_port,
                ]);

                // D. Buat Tiket Langsung Terhubung ke Customer & ODP Target
                $customer->tickets()->create([
                    'lead_id' => $lead->id,
                    'odp_id' => $lockedOdp->id,
                    'odp_port' => $request->odp_port ?? $lead->odp_port,
                    'technician_id' => null, // Belum ada teknisi
                    'type' => 'installation',
                    'status' => 'open',
                    'subject' => 'Pasang Baru: ' . ($lead->package->name ?? 'Paket Kustom'),
                    'description' => 'Instalasi pelanggan baru ' . $lead->name . ' (ODP: ' . $lockedOdp->name . '). Paket: ' . ($lead->package->name ?? '-') . '. Alamat: ' . ($lead->address_installation ?? $lead->address),
                    'connection_type' => 'fiber',
                    'notes' => $lead->notes_summary ?? null,
                ]);

                // E. Pengurangan Kuota Port Otomatis (Pemesanan port)
                $lockedOdp->decrement('odp_available_ports');

                // F. Buat Subscription Awal (Status isolated: Menunggu Pembayaran & Selesai Pasang)
                $package = $lead->package ?? ($lead->package_id ? Package::find($lead->package_id) : null);
                $subscription = Subscription::create([
                    'customer_id'       => $customer->id,
                    'package_id'        => $lead->package_id,
                    'status'            => 'isolated',
                    'installation_date' => now()->toDateString(),
                    'billing_due_date'  => now()->addDays(7)->toDateString(),
                ]);

                // G. Buat Tagihan Perdana (Gabungan Biaya Paket + Biaya Instalasi)
                $packagePrice = $package ? (float) $package->price : 0;
                $installationFee = (float) ($lead->installation_fee ?? $package?->installation_fee ?? 0);
                $initialAmount = $packagePrice + $installationFee;

                Invoice::create([
                    'subscription_id' => $subscription->id,
                    'invoice_number'  => 'INV-' . strtoupper(Str::random(8)),
                    'amount'          => $initialAmount,
                    'status'          => 'unpaid',
                    'due_date'        => now()->addDays(7)->toDateString(),
                ]);

                session()->flash('generated_credential', [
                    'name' => $lead->name,
                    'phone' => $lead->phone,
                    'username' => $user->email,
                    'password' => $password,
                    'code' => $uniqueId,
                ]);

                // H. Otomatis Kirim Kredensial Login ke WhatsApp Pelanggan
                if (!empty($lead->phone)) {
                    try {
                        WhatsappService::sendAccountCreated(
                            $lead->name,
                            $lead->phone,
                            $uniqueId,
                            $user->email,
                            $password
                        );
                    } catch (\Throwable $e) {
                        Log::error("Gagal mengirim WhatsApp kredensial akun pelanggan baru ({$uniqueId}): " . $e->getMessage());
                    }
                }
            });
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('marketing.leads.index')->with('success', 'Konversi Berhasil! Akun Pelanggan telah dibuat dan kuota port ODP berhasil dipesan.');
    }
}
