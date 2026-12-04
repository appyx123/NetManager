<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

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
        $lastBackup = Cache::get('last_backup_at', 'Otomatis via cron server (/opt/backups)');

        $totalBytes = 0;
        foreach (glob(storage_path('logs/*.log')) ?: [] as $file) {
            if (is_file($file)) {
                $totalBytes += (int) filesize($file);
            }
        }
        $cacheSize = round($totalBytes / 1024 / 1024, 2) . ' MB';

        return view('superadmin.maintenance.index', compact('maintenanceMode', 'lastBackup', 'cacheSize'));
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
            'Backup database tidak dijalankan dari web worker. Backup otomatis harian berjalan via cron host server di /opt/backups.'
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
