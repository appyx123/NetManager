<x-app-layout>
    <div class="py-10 bg-slate-950 min-h-screen">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="mb-6 flex items-center justify-between gap-4">
                <div>
                    <h2 class="text-2xl font-extrabold text-white">Detail Audit Log #{{ $log->id }}</h2>
                    <p class="text-slate-400 text-sm mt-1">Rekaman aktivitas keamanan &amp; operasional sistem.</p>
                </div>
                <a href="{{ route('superadmin.audits.index') }}" class="px-4 py-2 rounded-lg text-xs font-bold bg-slate-800 hover:bg-slate-700 text-slate-200">
                    Kembali
                </a>
            </div>

            <div class="bg-slate-900 rounded-xl border border-slate-800 p-6 space-y-4 text-sm text-slate-200">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <span class="block text-xs uppercase text-slate-400">Waktu</span>
                        <span class="font-semibold">{{ $log->created_at?->format('d M Y H:i:s') ?? '-' }}</span>
                    </div>
                    <div>
                        <span class="block text-xs uppercase text-slate-400">Pengguna</span>
                        <span class="font-semibold">{{ $log->user?->name ?? 'Sistem / Terhapus' }}</span>
                    </div>
                    <div>
                        <span class="block text-xs uppercase text-slate-400">Aksi</span>
                        <span class="font-mono text-amber-300">{{ $log->action }}</span>
                    </div>
                    <div>
                        <span class="block text-xs uppercase text-slate-400">IP Address</span>
                        <span class="font-mono">{{ $log->ip_address ?? '-' }}</span>
                    </div>
                </div>

                <div>
                    <span class="block text-xs uppercase text-slate-400 mb-1">Deskripsi</span>
                    <p class="bg-slate-950 rounded-lg p-3 border border-slate-800">{{ $log->description ?? '-' }}</p>
                </div>

                @if (!empty($log->details))
                    <div>
                        <span class="block text-xs uppercase text-slate-400 mb-1">Detail Payload</span>
                        <pre class="text-xs bg-slate-950 rounded-lg p-4 border border-slate-800 overflow-x-auto text-slate-300">{{ json_encode($log->details, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                    </div>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
