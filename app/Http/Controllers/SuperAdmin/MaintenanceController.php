<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class MaintenanceController extends Controller
{
    private function latestLogPath(): ?string
    {
        $files = glob(storage_path('logs/laravel*.log')) ?: [];
        if (empty($files)) {
            return null;
        }

        usort($files, fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
        return $files[0];
    }

    public function index()
    {
        $maintenanceMode = app()->isDownForMaintenance();
        $lastBackup = Cache::get('last_backup_at', 'Dikelola otomatis (TiDB Cloud / backup terjadwal)');

        $totalBytes = 0;
        foreach (glob(storage_path('logs/*.log')) ?: [] as $file) {
            if (is_file($file)) {
                $totalBytes += (int) filesize($file);
            }
        }
        $cacheSize = round($totalBytes / 1024 / 1024, 2) . ' MB';

        $pendingJobsCount = 0;
        $failedJobs = collect();
        try {
            $pendingJobsCount = (int) DB::table('jobs')->count();
            $failedJobs = DB::table('failed_jobs')
                ->orderByDesc('failed_at')
                ->limit(20)
                ->get();
        } catch (Throwable) {
            // Tabel queue belum tersedia
        }

        return view('superadmin.maintenance.index', compact('maintenanceMode', 'lastBackup', 'cacheSize', 'pendingJobsCount', 'failedJobs'));
    }

    public function retryFailedJob(Request $request, string $uuid)
    {
        Artisan::call('queue:retry', ['id' => [$uuid]]);
        $output = trim(Artisan::output());

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'queue_retry_job',
            'description' => "SuperAdmin mencoba ulang failed job {$uuid}.",
            'ip_address' => $request->ip(),
            'details' => ['uuid' => $uuid],
        ]);

        return redirect()->back()->with('success', $output ?: "Job {$uuid} berhasil dimasukkan kembali ke antrean.");
    }

    public function retryAllFailedJobs(Request $request)
    {
        Artisan::call('queue:retry', ['id' => ['all']]);
        $output = trim(Artisan::output());

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'queue_retry_all',
            'description' => 'SuperAdmin mencoba ulang seluruh failed jobs.',
            'ip_address' => $request->ip(),
        ]);

        return redirect()->back()->with('success', $output ?: 'Seluruh failed jobs telah dijadwalkan ulang.');
    }

    public function flushFailedJobs(Request $request)
    {
        Artisan::call('queue:flush');

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'queue_flush_failed',
            'description' => 'SuperAdmin menghapus seluruh daftar failed jobs.',
            'ip_address' => $request->ip(),
        ]);

        return redirect()->back()->with('success', 'Seluruh daftar failed jobs telah dibersihkan.');
    }

    public function toggleMaintenanceMode(Request $request)
    {
        if (app()->isDownForMaintenance()) {
            Artisan::call('up');
            $output = trim(Artisan::output());
            return redirect()->back()->with('success', 'Mode pemeliharaan dinonaktifkan: ' . ($output ?: 'Aplikasi kembali online'));
        } else {
            $secret = Str::random(24);
            Artisan::call('down', [
                '--secret' => $secret,
            ]);
            $output = trim(Artisan::output());
            return redirect()->back()->with('success', "Mode pemeliharaan diaktifkan (Simpan URL bypass: /{$secret}): " . ($output ?: 'Aplikasi dalam pemeliharaan'));
        }
    }

    public function clearCache()
    {
        Artisan::call('optimize:clear');
        $output = trim(Artisan::output());
        return redirect()->back()->with('success', 'Cache berhasil dibersihkan: ' . ($output ?: 'optimize:clear sukses'));
    }

    public function optimizeDatabase()
    {
        Artisan::call('optimize');
        $output = trim(Artisan::output());
        return redirect()->back()->with('success', 'Optimasi selesai: ' . ($output ?: 'Konfigurasi & rute telah di-cache'));
    }

    public function backupDatabase()
    {
        return redirect()->back()->with(
            'info',
            'Backup database dikelola di level infrastruktur database (TiDB Cloud / jadwal backup server), bukan dari web worker.'
        );
    }

    public function viewLogs()
    {
        $logs = [];
        $logPath = $this->latestLogPath();
        if ($logPath && is_file($logPath)) {
            $maxBytes = 65536; // Baca maksimal 64 KB terakhir agar tidak OOM saat log besar
            $size = (int) filesize($logPath);
            $fp = fopen($logPath, 'rb');
            if ($fp !== false) {
                if ($size > $maxBytes) {
                    fseek($fp, -$maxBytes, SEEK_END);
                }
                $chunk = stream_get_contents($fp) ?: '';
                fclose($fp);
                $lines = array_values(array_filter(
                    preg_split('/\r\n|\r|\n/', $chunk) ?: [],
                    fn (string $line): bool => $line !== ''
                ));
                $logs = array_slice($lines, -50);
            }
        }
        return view('superadmin.maintenance.logs', compact('logs'));
    }

    public function clearLogs()
    {
        $logFiles = glob(storage_path('logs/*.log'));
        foreach ($logFiles as $file) {
            if (is_file($file)) {
                @file_put_contents($file, '');
            }
        }
        return redirect()->back()->with('success', 'Berkas log berhasil dikosongkan.');
    }
}
