<x-app-layout>
    <div class="py-10 bg-slate-950 min-h-screen selection:bg-amber-500/30">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="mb-8 flex items-center justify-between gap-4">
                <div>
                    <h2 class="text-2xl font-extrabold text-white tracking-tight">Edit Tagihan {{ $invoice->invoice_number }}</h2>
                    <p class="text-slate-400 mt-1 text-sm">
                        {{ $invoice->subscription?->customer?->user?->name ?? 'Pelanggan' }} — {{ $invoice->subscription?->package?->name ?? 'Tanpa Paket' }}
                    </p>
                </div>
                <a href="{{ route('admin.billing.show', $invoice->id) }}" class="px-4 py-2 rounded-xl text-xs font-bold bg-slate-900 border border-slate-800 text-slate-300 hover:text-white">
                    Kembali
                </a>
            </div>

            <div class="bg-slate-900/80 backdrop-blur-sm rounded-2xl border border-slate-800 p-6 shadow-xl">
                <form action="{{ route('admin.billing.update', $invoice->id) }}" method="POST" class="space-y-5">
                    @csrf
                    @method('PUT')

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label for="amount" class="block text-xs font-bold uppercase tracking-wider text-slate-400 mb-2">Nominal Tagihan (Rp)</label>
                            <input type="number" id="amount" name="amount" min="1" step="1" required value="{{ old('amount', (int) $invoice->amount) }}"
                                class="w-full px-4 py-3 bg-slate-950 text-slate-100 border border-slate-700 rounded-xl text-sm focus:ring-2 focus:ring-amber-500/50 focus:border-amber-500">
                            @error('amount')
                                <p class="text-xs text-rose-400 mt-1">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="due_date" class="block text-xs font-bold uppercase tracking-wider text-slate-400 mb-2">Tanggal Jatuh Tempo</label>
                            <input type="date" id="due_date" name="due_date" required value="{{ old('due_date', optional($invoice->due_date)->format('Y-m-d')) }}"
                                class="w-full px-4 py-3 bg-slate-950 text-slate-100 border border-slate-700 rounded-xl text-sm focus:ring-2 focus:ring-amber-500/50 focus:border-amber-500">
                            @error('due_date')
                                <p class="text-xs text-rose-400 mt-1">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label for="status" class="block text-xs font-bold uppercase tracking-wider text-slate-400 mb-2">Status Pembayaran</label>
                            <select id="status" name="status" required
                                class="w-full px-4 py-3 bg-slate-950 text-slate-100 border border-slate-700 rounded-xl text-sm focus:ring-2 focus:ring-amber-500/50 focus:border-amber-500">
                                <option value="unpaid" @selected(old('status', $invoice->status) === 'unpaid')>Belum Lunas (Unpaid)</option>
                                <option value="paid" @selected(old('status', $invoice->status) === 'paid')>Lunas (Paid)</option>
                            </select>
                            @error('status')
                                <p class="text-xs text-rose-400 mt-1">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="paid_at" class="block text-xs font-bold uppercase tracking-wider text-slate-400 mb-2">Tanggal Bayar (Opsional)</label>
                            <input type="date" id="paid_at" name="paid_at" value="{{ old('paid_at', optional($invoice->paid_at)->format('Y-m-d')) }}"
                                class="w-full px-4 py-3 bg-slate-950 text-slate-100 border border-slate-700 rounded-xl text-sm focus:ring-2 focus:ring-amber-500/50 focus:border-amber-500">
                            @error('paid_at')
                                <p class="text-xs text-rose-400 mt-1">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <div class="pt-2 flex justify-end gap-3">
                        <a href="{{ route('admin.billing.show', $invoice->id) }}" class="px-5 py-2.5 rounded-xl text-xs font-bold bg-slate-800 text-slate-300 hover:bg-slate-700">
                            Batal
                        </a>
                        <button type="submit" class="px-6 py-2.5 rounded-xl text-xs font-bold bg-amber-500 hover:bg-amber-400 text-slate-950 shadow-lg">
                            Simpan Perubahan
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
