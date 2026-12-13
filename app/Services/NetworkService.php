<?php

namespace App\Services;

use App\Models\NetworkAsset;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Ticket;
use Illuminate\Support\Facades\Log;
use RouterOS\Client;
use RouterOS\Config;
use RouterOS\Query;
use Throwable;

class NetworkService
{
    /**
     * Membuat koneksi Client RouterOS MikroTik
     *
     * @param array $customConfig Override konfigurasi host/user/pass jika router spesifik
     * @return Client
     */
    public function getClient(array $customConfig = []): Client
    {
        $host = $customConfig['host'] ?? config('services.mikrotik.host', '192.168.88.1');
        $user = $customConfig['user'] ?? config('services.mikrotik.user', 'admin');
        $pass = $customConfig['pass'] ?? config('services.mikrotik.pass', '');
        $port = (int) ($customConfig['port'] ?? config('services.mikrotik.port', 8728));
        $timeout = (int) ($customConfig['timeout'] ?? config('services.mikrotik.timeout', 3));
        $attempts = (int) ($customConfig['attempts'] ?? config('services.mikrotik.attempts', 1));

        $config = new Config([
            'host' => $host,
            'user' => $user,
            'pass' => $pass,
            'port' => $port,
            'timeout' => $timeout,
            'attempts' => $attempts,
        ]);

        return new Client($config);
    }

    /**
     * Mendapatkan konfigurasi koneksi router (IP, port, username, password)
     * Membaca dari objek router subscription/tiket dengan fallback ke .env
     */
    public function resolveRouterConfig(Subscription $subscription, ?Ticket $ticket = null): array
    {
        $config = [];
        $router = null;

        if ($subscription->router_id) {
            $router = $subscription->router ?? NetworkAsset::find($subscription->router_id);
        }

        if (!$router && $ticket && $ticket->router_id) {
            $router = $ticket->router ?? NetworkAsset::find($ticket->router_id);
        }

        if (!$router) {
            $customer = $subscription->customer;
            if ($customer) {
                $installationTicket = $customer->tickets()
                    ->whereNotNull('router_id')
                    ->latest()
                    ->with('router')
                    ->first();

                if ($installationTicket && $installationTicket->router) {
                    $router = $installationTicket->router;
                }
            }
        }

        if ($router) {
            if (!empty($router->ip_address)) {
                $envHost = config('services.mikrotik.host');
                if ($router->ip_address === '192.168.88.1' && !empty($envHost) && $envHost !== '192.168.88.1') {
                    $config['host'] = $envHost;
                } else {
                    $config['host'] = $router->ip_address;
                }
            }
            if (!empty($router->api_username)) {
                $config['user'] = $router->api_username;
            }
            if (!empty($router->api_password)) {
                $config['pass'] = $router->api_password;
            }
            if (!empty($router->api_port)) {
                $config['port'] = (int) $router->api_port;
            }
        }

        return $config;
    }

    /**
     * Mendaftarkan atau memperbarui akun PPPoE Secret langsung ke MikroTik (/ppp/secret)
     * beserta auto-provisioning profil paket (/ppp/profile).
     */
    public function addCustomer(Subscription $subscription, Ticket $ticket): bool
    {
        $username = $subscription->pppoe_username;
        $password = $subscription->pppoe_password;
        $macAddress = $ticket->device_mac ?? null;
        $package = $subscription->package ?? ($subscription->package_id ? Package::find($subscription->package_id) : null);
        $profile = $package?->name ?? 'default';
        $ip = $subscription->ip_address;
        $routerConfig = $this->resolveRouterConfig($subscription, $ticket);

        Log::info("MikroTik: Memulai pendaftaran PPPoE Secret untuk Subscription #{$subscription->id} ({$username})");

        if (empty($username) || empty($password)) {
            Log::warning("MikroTik [addCustomer]: Gagal mendaftarkan secret, username atau password kosong.", [
                'subscription_id' => $subscription->id,
            ]);
            return false;
        }

        try {
            $client = $this->getClient($routerConfig);

            // 1. Auto-provisioning Profil PPP jika belum terdaftar di MikroTik
            if (!empty($profile)) {
                $profilePrintQuery = (new Query('/ppp/profile/print'))
                    ->where('name', $profile);
                $existingProfile = $client->query($profilePrintQuery)->read();

                if (empty($existingProfile)) {
                    $addProfileQuery = (new Query('/ppp/profile/add'))
                        ->equal('name', $profile);

                    $speed = $package?->speed_mbps;
                    if (!empty($speed)) {
                        $addProfileQuery->equal('rate-limit', "{$speed}M/{$speed}M");
                    }

                    $client->query($addProfileQuery)->read();
                    Log::info("MikroTik [addCustomer]: Profil PPP '{$profile}' dibuat otomatis" . (!empty($speed) ? " (rate-limit: {$speed}M/{$speed}M)" : '') . '.');
                }
            }

            // 2. Cek apakah secret sudah terdaftar di MikroTik
            $printQuery = (new Query('/ppp/secret/print'))
                ->where('name', $username);
            $existing = $client->query($printQuery)->read();

            $customerName = $subscription->customer?->user?->name
                ?? $subscription->customer?->customer_code
                ?? 'Customer #' . $subscription->customer_id;
            $comment = "NetManager - {$customerName} (Ticket #{$ticket->id})";
            $isDisabled = ($subscription->status === 'isolated' || ($subscription->customer && $subscription->customer->is_isolated)) ? 'yes' : 'no';
            $cleanIp = !empty($ip) ? trim(explode('/', $ip)[0]) : null;

            if (!empty($existing) && isset($existing[0]['.id'])) {
                $setQuery = (new Query('/ppp/secret/set'))
                    ->equal('.id', $existing[0]['.id'])
                    ->equal('password', $password)
                    ->equal('service', 'pppoe')
                    ->equal('disabled', $isDisabled)
                    ->equal('comment', $comment);

                if (!empty($macAddress)) {
                    $setQuery->equal('caller-id', $macAddress);
                }
                if (!empty($profile)) {
                    $setQuery->equal('profile', $profile);
                }
                if (!empty($cleanIp)) {
                    $setQuery->equal('remote-address', $cleanIp);
                }

                $client->query($setQuery)->read();
                Log::info("MikroTik: PPPoE Secret {$username} diperbarui (disabled={$isDisabled}).");
            } else {
                $addQuery = (new Query('/ppp/secret/add'))
                    ->equal('name', $username)
                    ->equal('password', $password)
                    ->equal('service', 'pppoe')
                    ->equal('disabled', $isDisabled)
                    ->equal('comment', $comment);

                if (!empty($macAddress)) {
                    $addQuery->equal('caller-id', $macAddress);
                }
                if (!empty($profile)) {
                    $addQuery->equal('profile', $profile);
                }
                if (!empty($cleanIp)) {
                    $addQuery->equal('remote-address', $cleanIp);
                }

                $client->query($addQuery)->read();
                Log::info("MikroTik: PPPoE Secret {$username} ditambahkan (disabled={$isDisabled}, caller-id: " . ($macAddress ?? 'none') . ').');
            }

            return true;
        } catch (Throwable $e) {
            Log::error("MikroTik Exception [addCustomer]: Gagal mendaftarkan PPPoE secret: " . $e->getMessage(), [
                'subscription_id' => $subscription->id,
                'ticket_id' => $ticket->id,
                'username' => $username,
                'device_mac' => $macAddress,
            ]);
            return false;
        }
    }

    /**
     * Mengaktifkan kembali akses PPPoE pelanggan (Proses Aktivasi/Lunas)
     * - Set /ppp/secret disabled=no
     * - Hapus IP dari /ip/firewall/address-list ISOLIR (jika ada)
     */
    public function enableCustomer(Subscription $subscription): bool
    {
        $username = $subscription->pppoe_username;
        $ip = $subscription->ip_address;

        Log::info("MikroTik: Memulai aktivasi layanan untuk Subscription #{$subscription->id} ({$username})");

        if (empty($username)) {
            Log::warning("MikroTik [enableCustomer]: Username PPPoE kosong untuk Subscription #{$subscription->id}.");
            return false;
        }

        try {
            $client = $this->getClient($this->resolveRouterConfig($subscription));
            $isolationMode = (string) config('services.mikrotik.isolation_mode', 'disable');
            $package = $subscription->package ?? ($subscription->package_id ? Package::find($subscription->package_id) : null);
            $normalProfile = $package?->name ?? 'default';

            // 1. Aktifkan PPPoE Secret (disabled=no, dan pulihkan profile normal pada mode walled-garden)
            $printSecret = (new Query('/ppp/secret/print'))
                ->where('name', $username);
            $secrets = $client->query($printSecret)->read();

            foreach ($secrets as $secret) {
                if (isset($secret['.id'])) {
                    $enableQuery = (new Query('/ppp/secret/set'))
                        ->equal('.id', $secret['.id'])
                        ->equal('disabled', 'no');
                    if ($isolationMode === 'profile') {
                        $enableQuery->equal('profile', $normalProfile);
                    }
                    $client->query($enableQuery)->read();
                    Log::info("MikroTik: PPPoE Secret {$username} diaktifkan (mode={$isolationMode}, profile={$normalProfile}).");
                }
            }

            // Pada mode profile, putus sesi ISOLIR aktif agar pelanggan segera reconnect ke profile normal
            if ($isolationMode === 'profile') {
                $printActive = (new Query('/ppp/active/print'))
                    ->where('name', $username);
                foreach ($client->query($printActive)->read() as $session) {
                    if (isset($session['.id'])) {
                        $client->query((new Query('/ppp/active/remove'))->equal('.id', $session['.id']))->read();
                    }
                }
            }

            // 2. Hapus IP dari Address List ISOLIR jika ada
            if (!empty($ip)) {
                $cleanIp = trim(explode('/', $ip)[0]);
                $checkList = (new Query('/ip/firewall/address-list/print'))
                    ->where('list', 'ISOLIR');
                $entries = $client->query($checkList)->read();

                foreach ($entries as $entry) {
                    $entryAddress = isset($entry['address']) ? trim(explode('/', $entry['address'])[0]) : '';
                    if ($entryAddress === $cleanIp && isset($entry['.id'])) {
                        $removeList = (new Query('/ip/firewall/address-list/remove'))
                            ->equal('.id', $entry['.id']);
                        $client->query($removeList)->read();
                        Log::info("MikroTik: IP {$cleanIp} dihapus dari Address List ISOLIR.");
                    }
                }
            }

            // 3. Sinkronkan status database hanya setelah router berhasil diperbarui
            $subscription->update(['status' => 'active']);
            if ($subscription->customer) {
                $subscription->customer->update(['is_isolated' => false]);
            }

            Log::info("MikroTik: Aktivasi sukses untuk Subscription #{$subscription->id}.");
            return true;
        } catch (Throwable $e) {
            Log::error("MikroTik Exception [enableCustomer]: Gagal menghubungi router: " . $e->getMessage(), [
                'subscription_id' => $subscription->id,
                'username' => $username,
                'ip' => $ip,
            ]);
            return false;
        }
    }

    /**
     * Menonaktifkan akses PPPoE pelanggan (Proses Isolir)
     * - Set /ppp/secret disabled=yes
     * - Tendang sesi aktif via /ppp/active/remove
     * - Tambahkan IP statis ke /ip/firewall/address-list ISOLIR (jika ada)
     */
    public function disableCustomer(Subscription $subscription): bool
    {
        $username = $subscription->pppoe_username;
        $ip = $subscription->ip_address;

        Log::info("MikroTik: Memulai isolir/pemutusan untuk Subscription #{$subscription->id} ({$username})");

        if (empty($username)) {
            Log::warning("MikroTik [disableCustomer]: Username PPPoE kosong untuk Subscription #{$subscription->id}.");
            return false;
        }

        try {
            $client = $this->getClient($this->resolveRouterConfig($subscription));
            $isolationMode = (string) config('services.mikrotik.isolation_mode', 'disable');
            $isolationProfile = (string) config('services.mikrotik.isolation_profile', 'ISOLIR');

            // 1. Isolir PPPoE Secret (mode 'profile' -> pindah ke walled-garden ISOLIR; mode 'disable' -> disabled=yes)
            $printSecret = (new Query('/ppp/secret/print'))
                ->where('name', $username);
            $secrets = $client->query($printSecret)->read();

            foreach ($secrets as $secret) {
                if (isset($secret['.id'])) {
                    $disableQuery = (new Query('/ppp/secret/set'))
                        ->equal('.id', $secret['.id']);

                    if ($isolationMode === 'profile') {
                        $disableQuery->equal('profile', $isolationProfile)->equal('disabled', 'no');
                    } else {
                        $disableQuery->equal('disabled', 'yes');
                    }

                    $client->query($disableQuery)->read();
                    Log::info("MikroTik: PPPoE Secret {$username} diisolir (mode={$isolationMode}).");
                }
            }

            // 2. Putus sesi aktif PPPoE agar perubahan langsung berlaku
            $printActive = (new Query('/ppp/active/print'))
                ->where('name', $username);
            $activeSessions = $client->query($printActive)->read();

            foreach ($activeSessions as $session) {
                if (isset($session['.id'])) {
                    $kickQuery = (new Query('/ppp/active/remove'))
                        ->equal('.id', $session['.id']);
                    $client->query($kickQuery)->read();
                    Log::info("MikroTik: Sesi aktif PPPoE {$username} diputus (kicked).");
                }
            }

            // 3. Masukkan IP ke Address List ISOLIR jika ada
            if (!empty($ip)) {
                $cleanIp = trim(explode('/', $ip)[0]);
                $checkList = (new Query('/ip/firewall/address-list/print'))
                    ->where('list', 'ISOLIR');
                $existing = $client->query($checkList)->read();

                $alreadyInList = false;
                foreach ($existing as $entry) {
                    $entryAddress = isset($entry['address']) ? trim(explode('/', $entry['address'])[0]) : '';
                    if ($entryAddress === $cleanIp) {
                        $alreadyInList = true;
                        break;
                    }
                }

                if (!$alreadyInList) {
                    $addList = (new Query('/ip/firewall/address-list/add'))
                        ->equal('list', 'ISOLIR')
                        ->equal('address', $cleanIp)
                        ->equal('comment', 'Isolir Tagihan: ' . ($username ?? 'Customer #' . $subscription->customer_id));
                    $client->query($addList)->read();
                    Log::info("MikroTik: IP {$cleanIp} ditambahkan ke Address List ISOLIR.");
                }
            }

            // 4. Sinkronkan status database hanya setelah router berhasil mengisolir
            $subscription->update(['status' => 'isolated']);
            if ($subscription->customer) {
                $subscription->customer->update(['is_isolated' => true]);
            }

            Log::info("MikroTik: Isolir sukses untuk Subscription #{$subscription->id}.");
            return true;
        } catch (Throwable $e) {
            Log::error("MikroTik Exception [disableCustomer]: Gagal menghubungi router: " . $e->getMessage(), [
                'subscription_id' => $subscription->id,
                'username' => $username,
                'ip' => $ip,
            ]);
            return false;
        }
    }

    /**
     * Memutus sesi aktif PPPoE di MikroTik (/ppp/active/remove)
     */
    public function kickActiveSession(string $username, ?Subscription $subscription = null, ?Ticket $ticket = null): bool
    {
        if (empty($username)) {
            return false;
        }

        try {
            $routerConfig = $subscription ? $this->resolveRouterConfig($subscription, $ticket) : [];
            $client = $this->getClient($routerConfig);

            $printActive = (new Query('/ppp/active/print'))
                ->where('name', $username);
            $activeSessions = $client->query($printActive)->read();

            foreach ($activeSessions as $session) {
                if (isset($session['.id'])) {
                    $kickQuery = (new Query('/ppp/active/remove'))
                        ->equal('.id', $session['.id']);
                    $client->query($kickQuery)->read();
                    Log::info("MikroTik: Sesi aktif PPPoE {$username} diputus (kicked) via API.");
                }
            }

            return true;
        } catch (Throwable $e) {
            Log::warning("MikroTik [kickActiveSession]: Gagal memutus sesi aktif untuk {$username}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Cek status koneksi real-time (Uptime, IP, Caller-ID) langsung dari MikroTik
     */
    public function checkStatus(string $username, ?Subscription $subscription = null): array
    {
        try {
            $routerConfig = $subscription ? $this->resolveRouterConfig($subscription) : [];
            $client = $this->getClient($routerConfig);

            $query = (new Query('/ppp/active/print'))
                ->where('name', $username);
            $sessions = $client->query($query)->read();

            if (!empty($sessions)) {
                $session = $sessions[0];
                return [
                    'status' => 'online',
                    'uptime' => $session['uptime'] ?? '-',
                    'ip_address' => $session['address'] ?? '-',
                    'caller_id' => $session['caller-id'] ?? '-',
                ];
            }

            $querySecret = (new Query('/ppp/secret/print'))
                ->where('name', $username);
            $secrets = $client->query($querySecret)->read();

            if (!empty($secrets)) {
                $isDisabled = ($secrets[0]['disabled'] ?? 'false') === 'true' || ($secrets[0]['disabled'] ?? false) === true;
                return [
                    'status' => 'offline',
                    'state' => $isDisabled ? 'disabled' : 'enabled',
                    'profile' => $secrets[0]['profile'] ?? 'default',
                ];
            }

            return [
                'status' => 'not_found',
                'message' => 'PPPoE Secret tidak terdaftar di MikroTik',
            ];
        } catch (Throwable $e) {
            Log::error("MikroTik checkStatus error: " . $e->getMessage());
            return [
                'status' => 'router_offline',
                'error' => $e->getMessage(),
            ];
        }
    }
}
