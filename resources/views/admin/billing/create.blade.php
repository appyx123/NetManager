<x-app-layout>
    <div class="py-10 bg-slate-950 min-h-screen selection:bg-amber-500/30">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="mb-8 flex items-center justify-between gap-4">
                <div>
                    <h2 class="text-2xl font-extrabold text-white tracking-tight">Buat Tagihan Baru</h2>
                    <p class="text-slate-400 mt-1 text-sm">Terbitkan tagihan manual untuk langganan pelanggan.</p>
                </div>
                <a href="{{ route('admin.billing.index') }}" class="px-4 py-2 rounded-xl text-xs font-bold bg-slate-900 border border-slate-800 text-slate-300 hover:text-white">
                    Kembali
                </a>
            </div>

            <div class="bg-slate-900/80 backdrop-blur-sm rounded-2xl border border-slate-800 p-6 shadow-xl">
                <form action="{{ route('admin.billing.store') }}" method="POST" class="space-y-5">
                    @csrf

                    <div>
                        <label for="subscription_id" class="block text-xs font-bold uppercase tracking-wider text-slate-400 mb-2">Pelanggan &amp; Paket</label>
                        <select id="subscription_id" name="subscription_id" required
                            class="w-full px-4 py-3 bg-slate-950 text-slate-100 border border-slate-700 rounded-xl text-sm focus:ring-2 focus:ring-amber-500/50 focus:border-amber-500">
                            <option value="">-- Pilih Langganan --</option>
                            @foreach($subscriptions as $sub)
                                <option value="{{ $sub->id }}" data-price="{{ (int) ($sub->package?->price ?? 0) }}" @selected(old('subscription_id') == $sub->id)>
                                    {{ $sub->customer?->customer_code ?? 'SUB-' . $sub->id }} — {{ $sub->customer?->user?->name ?? 'Pelanggan' }} ({{ $sub->package?->name ?? 'Tanpa Paket' }} • Rp {{ number_format((float) ($sub->package?->price ?? 0), 0, ',', '.') }})
                                </option>
                            @endforeach
                        </select>
                        @error('subscription_id')
                            <p class="text-xs text-rose-400 mt-1">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label for="amount" class="block text-xs font-bold uppercase tracking-wider text-slate-400 mb-2">Nominal Tagihan (Rp)</label>
                            <input type="number" id="amount" name="amount" min="1" step="1" required value="{{ old('amount') }}"
                                class="w-full px-4 py-3 bg-slate-950 text-slate-100 border border-slate-700 rounded-xl text-sm focus:ring-2 focus:ring-amber-500/50 focus:border-amber-500">
                            @error('amount')
                                <p class="text-xs text-rose-400 mt-1">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="due_date" class="block text-xs font-bold uppercase tracking-wider text-slate-400 mb-2">Tanggal Jatuh Tempo</label>
                            <input type="date" id="due_date" name="due_date" required value="{{ old('due_date', now()->addDays(7)->toDateString()) }}"
                                class="w-full px-4 py-3 bg-slate-950 text-slate-100 border border-slate-700 rounded-xl text-sm focus:ring-2 focus:ring-amber-500/50 focus:border-amber-500">
                            @error('due_date')
                                <p class="text-xs text-rose-400 mt-1">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <div class="pt-2 flex justify-end gap-3">
                        <a href="{{ route('admin.billing.index') }}" class="px-5 py-2.5 rounded-xl text-xs font-bold bg-slate-800 text-slate-300 hover:bg-slate-700">
                            Batal
                        </a>
                        <button type="submit" class="px-6 py-2.5 rounded-xl text-xs font-bold bg-amber-500 hover:bg-amber-400 text-slate-950 shadow-lg">
                            Simpan Tagihan
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        document.getElementById('subscription_id')?.addEventListener('change', function () {
            const opt = this.options[this.selectedIndex];
            const price = opt?.getAttribute('data-price');
            const amountInput = document.getElementById('amount');
            if (price && Number(price) > 0 && amountInput && !amountInput.value) {
                amountInput.value = price;
            }
        });
    </script>
</x-app-layout>
