<x-app-layout>
    <div class="py-10 bg-slate-950 min-h-screen">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="mb-6 flex flex-wrap items-center justify-between gap-4">
                <div>
                    <h2 class="text-2xl font-extrabold text-white">Log Aplikasi</h2>
                    <p class="text-slate-400 text-sm mt-1">50 baris terakhir dari berkas log lokal (maks. 64 KB terakhir).</p>
                </div>
                <div class="flex items-center gap-3">
                    <form action="{{ route('superadmin.maintenance.clearLogs') }}" method="POST">
                        @csrf
                        <button type="submit" class="px-4 py-2 rounded-lg text-xs font-bold bg-rose-600 hover:bg-rose-500 text-white">
                            Kosongkan Log
                        </button>
                    </form>
                    <a href="{{ route('superadmin.maintenance.index') }}" class="px-4 py-2 rounded-lg text-xs font-bold bg-slate-800 hover:bg-slate-700 text-slate-200">
                        Kembali
                    </a>
                </div>
            </div>

            @if (session('success'))
                <div class="mb-4 rounded-xl bg-emerald-950/60 p-4 border border-emerald-700 text-emerald-200 text-sm">
                    {{ session('success') }}
                </div>
            @endif

            <div class="bg-slate-900 rounded-xl border border-slate-800 p-6">
                @if (empty($logs))
                    <p class="text-slate-400 text-sm">
                        Tidak ada berkas log lokal. Jika aplikasi berjalan di container/cloud dengan <code class="text-amber-300">LOG_CHANNEL=stderr</code>, pantau log live melalui <code class="text-amber-300">fly logs</code>.
                    </p>
                @else
                    <pre class="text-xs text-slate-200 bg-slate-950 p-4 rounded-lg overflow-x-auto max-h-[70vh] leading-relaxed">@foreach ($logs as $line){{ $line }}
@endforeach</pre>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
