<?php

namespace Nawasara\Keycloak\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Nawasara\Vault\Facades\Vault;

/**
 * Client Keycloak Admin REST API.
 *
 * Catatan soal penyusunan URL: `base_url` dan `realm` datang dari Vault, diisi
 * manusia, jadi trailing slash pasti muncul cepat atau lambat. Sejak Keycloak 25
 * server MENOLAK path yang tidak ternormalisasi — `https://host//realms/...`
 * dijawab `{"error":"missingNormalization"}` alih-alih dirapikan sendiri seperti
 * dulu. Gejalanya menyesatkan: pesannya muncul sebagai kegagalan mengambil admin
 * token, seolah kredensialnya salah, padahal kredensialnya benar.
 *
 * Karena itu kedua nilai dirapikan sekali di credentials(), bukan di tiap
 * pemanggil. Jangan hapus rtrim/trim itu tanpa memindahkannya ke tempat lain.
 */
class KeycloakClient
{
    protected ?string $baseUrl = null;
    protected ?string $realm = null;

    /** Group Vault tempat kredensial dibaca. Dipindah bersama realm — lihat forRealm(). */
    protected string $vaultGroup = 'keycloak';

    /**
     * Salinan client yang menunjuk realm lain, beserta kredensialnya.
     *
     * Mengembalikan clone, BUKAN mengubah $this. Kelas ini didaftarkan sebagai
     * singleton (lihat KeycloakServiceProvider::register), jadi mutasi akan
     * bocor ke setiap pemanggil lain dalam request yang sama — halaman User
     * pegawai bisa diam-diam menampilkan warga, tanpa error apa pun.
     *
     * Realm dan group Vault berpindah BERSAMAAN, dan memang harus begitu:
     * tiap realm punya client admin sendiri (client_id + secret berbeda), jadi
     * memindah realm tanpa memindah sumber kredensial hanya menghasilkan token
     * realm lama yang ditolak realm baru.
     *
     * Tanpa forRealm(), perilaku kelas ini persis seperti sebelumnya: realm
     * dan kredensial dibaca dari group Vault 'keycloak'.
     *
     *   $warga = app(KeycloakClient::class)->forRealm('ponorogo-citizen', 'keycloak-warga');
     *   $warga->getUsers();                       // realm warga
     *   app(KeycloakClient::class)->getUsers();   // tetap realm pegawai
     *
     * Catatan: credentials() memoise lewat `??=`, jadi menyetel $clone->realm
     * di sini membuat pembacaan Vault untuk realm dilewati — memang itu yang
     * diinginkan. baseUrl sengaja di-reset agar dibaca ulang dari group baru,
     * karena realm lain bisa saja berada di server Keycloak yang berbeda.
     */
    public function forRealm(string $realm, ?string $vaultGroup = null): static
    {
        $clone = clone $this;
        // Normalisasi sama dengan credentials() — lihat catatan kelas soal
        // missingNormalization. Realm dari pemanggil sama tidak tepercayanya
        // dengan realm dari Vault.
        $clone->realm = trim($realm, '/');

        if ($vaultGroup !== null) {
            $clone->vaultGroup = $vaultGroup;
            $clone->baseUrl = null;   // baca ulang dari group yang baru
        }

        return $clone;
    }

    protected function credentials(): array
    {
        $group = $this->vaultGroup;

        return [
            // base_url dan realm dirapikan di sini, sekali, supaya setiap
            // penyusun URL di bawah tidak perlu mengulang kehati-hatian yang
            // sama. Lihat catatan di normalize().
            'base_url' => $this->baseUrl ??= rtrim((string) Vault::get($group, 'base_url'), '/'),
            'realm' => $this->realm ??= trim((string) Vault::get($group, 'realm'), '/'),
            'client_id' => Vault::get($group, 'client_id'),
            'client_secret' => Vault::get($group, 'client_secret'),
        ];
    }

    /**
     * Cache key admin token — WAJIB memuat realm.
     *
     * Tanpa realm di key, token realm A dipakai untuk memanggil admin API
     * realm B. Tokennya sah (tanda tangan benar, belum kedaluwarsa), hanya
     * audience-nya salah — jadi gagalnya muncul sebagai 401/403 yang tampak
     * seperti client_secret keliru, dan waktu habis memeriksa kredensial yang
     * sebenarnya tidak bermasalah. Pola menyesatkan yang sama dengan
     * missingNormalization di catatan kelas.
     */
    protected function tokenCacheKey(): string
    {
        return 'keycloak_admin_token:'.$this->credentials()['realm'];
    }

    protected function getToken(): string
    {
        return Cache::remember($this->tokenCacheKey(), config('nawasara-keycloak.token_ttl', 55), function () {
            $creds = $this->credentials();

            $response = Http::asForm()->post(
                "{$creds['base_url']}/realms/{$creds['realm']}/protocol/openid-connect/token",
                [
                    'grant_type' => 'client_credentials',
                    'client_id' => $creds['client_id'],
                    'client_secret' => $creds['client_secret'],
                ]
            );

            if ($response->failed()) {
                throw new \RuntimeException('Failed to obtain Keycloak admin token: '.$response->body());
            }

            return $response->json('access_token');
        });
    }

    protected function adminUrl(string $path = ''): string
    {
        $creds = $this->credentials();
        return "{$creds['base_url']}/admin/realms/{$creds['realm']}{$path}";
    }

    protected function api()
    {
        return Http::withToken($this->getToken())
            ->acceptJson()
            ->timeout(15);
    }

    public function isConfigured(): bool
    {
        return Vault::has($this->vaultGroup, 'base_url')
            && Vault::has($this->vaultGroup, 'client_id')
            && Vault::has($this->vaultGroup, 'client_secret');
    }

    /**
     * Dipanggil dari Vault credential list — tombol "Test Connection".
     * Coba grab admin token (client_credentials flow). Sukses = realm
     * reachable + client_id/secret valid + service account ke-grant
     * proper roles untuk admin API.
     */
    /**
     * Varian testConnection() untuk group Vault `keycloak-warga`.
     *
     * Vault memanggil `Class@method` tanpa argumen, jadi group tidak dapat
     * dititipkan lewat parameter — perlu entry point sendiri per group.
     * Tanpa ini, tombol Test Connection pada group warga akan menguji
     * kredensial realm pegawai dan selalu hijau, seberapa pun salahnya isian.
     */
    public function testCitizenConnection(): array
    {
        return $this->forRealm(
            (string) Vault::get('keycloak-warga', 'realm'),
            'keycloak-warga',
        )->testConnection();
    }

    public function testConnection(): array
    {
        if (! $this->isConfigured()) {
            return ['success' => false, 'message' => 'Field Keycloak belum lengkap di Vault.'];
        }

        try {
            // Bypass cache supaya test selalu hit beneran ke Keycloak.
            // Key-nya per-realm — jangan buang cache realm lain yang tidak diuji.
            Cache::forget($this->tokenCacheKey());
            $token = $this->getToken();
            if (! $token) {
                return ['success' => false, 'message' => 'Token kosong dari Keycloak.'];
            }

            // Token didapat → coba call admin endpoint sederhana
            $response = $this->api()->get($this->adminUrl('/users/count'));
            if (! $response->successful()) {
                return ['success' => false, 'message' => 'Token valid tapi admin API ditolak: '.($response->json('error_description') ?? $response->body())];
            }

            $count = (int) $response->body();
            return ['success' => true, 'message' => "Connect ke Keycloak berhasil. Realm punya {$count} user."];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    // ─── Users ──────────────────────────────────────────

    public function getUsers(array $params = []): array
    {
        $defaults = [
            'first' => 0,
            'max' => config('nawasara-keycloak.users_per_page', 20),
        ];

        $response = $this->api()->get($this->adminUrl('/users'), array_merge($defaults, $params));

        return $response->successful() ? $response->json() : [];
    }

    public function getUserCount(array $params = []): int
    {
        $response = $this->api()->get($this->adminUrl('/users/count'), $params);

        return $response->successful() ? (int) $response->body() : 0;
    }

    public function getUser(string $id): ?array
    {
        $response = $this->api()->get($this->adminUrl("/users/{$id}"));

        return $response->successful() ? $response->json() : null;
    }

    public function enableUser(string $id): bool
    {
        return $this->api()->put($this->adminUrl("/users/{$id}"), ['enabled' => true])->successful();
    }

    public function disableUser(string $id): bool
    {
        return $this->api()->put($this->adminUrl("/users/{$id}"), ['enabled' => false])->successful();
    }

    public function resetPassword(string $id, string $password, bool $temporary = true): bool
    {
        return $this->api()->put($this->adminUrl("/users/{$id}/reset-password"), [
            'type' => 'password',
            'value' => $password,
            'temporary' => $temporary,
        ])->successful();
    }

    /**
     * Find a Keycloak user by exact username match.
     *
     * Returns the user representation array (with `id`, `attributes`, etc.)
     * or null if no exact match. Note: Keycloak's `/users` endpoint with
     * `username=foo` does a substring-or-exact lookup; we add `exact=true`
     * and then verify the username equals ours, because some Keycloak
     * versions still return partial matches even with the flag.
     */
    public function findUserByUsername(string $username): ?array
    {
        $users = $this->getUsers([
            'username' => $username,
            'exact' => 'true',
            'max' => 5,
        ]);

        foreach ($users as $u) {
            if (($u['username'] ?? null) === $username) {
                return $u;
            }
        }

        return null;
    }

    /**
     * Update arbitrary fields on a Keycloak user via PUT /users/{id}.
     *
     * Keycloak's update endpoint is full-replace on top-level fields, so
     * callers must pass through the full user representation. For attribute
     * merges (the common case), use {@see setUserAttribute()} which fetches
     * the existing user first, merges, then PUTs.
     */
    public function updateUser(string $id, array $data): bool
    {
        return $this->api()->put($this->adminUrl("/users/{$id}"), $data)->successful();
    }

    /**
     * Merge a single attribute into a user's `attributes` map.
     *
     * Keycloak stores user attributes as `attributes: {key: [value]}` — each
     * value is an array (multi-valued). This helper keeps the existing
     * attributes intact, sets/overrides just the named key, and PUTs the
     * full payload back. Pass null as value to remove the attribute.
     *
     * Examples:
     *   $client->setUserAttribute($id, 'kominfo_email', 'pringgo@kominfo.go.id');
     *   $client->setUserAttribute($id, 'kominfo_email', null); // remove
     *
     * Returns false if the user doesn't exist or the PUT failed.
     */
    public function setUserAttribute(string $id, string $key, ?string $value): bool
    {
        $user = $this->getUser($id);
        if (! $user) {
            return false;
        }

        $attributes = $user['attributes'] ?? [];

        if ($value === null) {
            unset($attributes[$key]);
        } else {
            // Keycloak expects array values for attributes (multi-valued
            // semantics). Single-string values are wrapped in a one-item array.
            $attributes[$key] = [$value];
        }

        return $this->updateUser($id, ['attributes' => $attributes]);
    }

    public function getUserGroups(string $id): array
    {
        $response = $this->api()->get($this->adminUrl("/users/{$id}/groups"));

        return $response->successful() ? $response->json() : [];
    }

    // ─── Groups ─────────────────────────────────────────
    //
    // Used by nawasara/workspace to keep the `workspace-pilot` group equal to
    // the pilot list (the Nextcloud door of the pilot gate). Needs the
    // service account's manage-users role for the write calls.

    /** Top-level group with exactly this name, or null. */
    public function findGroupByName(string $name): ?array
    {
        $response = $this->api()->get($this->adminUrl('/groups'), ['search' => $name, 'exact' => 'true', 'briefRepresentation' => 'true']);

        if (! $response->successful()) {
            throw new \RuntimeException("Gagal mencari grup Keycloak '{$name}': HTTP ".$response->status());
        }

        foreach ($response->json() ?? [] as $group) {
            if (($group['name'] ?? null) === $name) {
                return $group;
            }
        }

        return null;
    }

    /**
     * Every member of a group (paged internally).
     *
     * @return list<array{id: string, username: string}>
     */
    public function getGroupMembers(string $groupId, int $pageSize = 200): array
    {
        $members = [];
        $first = 0;

        do {
            $response = $this->api()->get($this->adminUrl("/groups/{$groupId}/members"), [
                'first' => $first, 'max' => $pageSize, 'briefRepresentation' => 'true',
            ]);

            // A failed page must not look like "the group is empty": the caller
            // would then add everyone again, or worse, conclude nobody is in.
            if (! $response->successful()) {
                throw new \RuntimeException('Gagal membaca anggota grup Keycloak: HTTP '.$response->status());
            }

            $page = $response->json() ?? [];
            foreach ($page as $u) {
                $members[] = ['id' => (string) $u['id'], 'username' => (string) ($u['username'] ?? '')];
            }
            $first += count($page);
        } while (count($page) === $pageSize);

        return $members;
    }

    public function addUserToGroup(string $userId, string $groupId): bool
    {
        return $this->api()->put($this->adminUrl("/users/{$userId}/groups/{$groupId}"))->successful();
    }

    public function removeUserFromGroup(string $userId, string $groupId): bool
    {
        return $this->api()->delete($this->adminUrl("/users/{$userId}/groups/{$groupId}"))->successful();
    }

    public function getUserRoleMappings(string $id): array
    {
        $response = $this->api()->get($this->adminUrl("/users/{$id}/role-mappings"));

        return $response->successful() ? $response->json() : [];
    }

    // ─── Sessions ───────────────────────────────────────

    public function getClientSessionStats(): array
    {
        $response = $this->api()->get($this->adminUrl('/client-session-stats'));

        return $response->successful() ? $response->json() : [];
    }

    public function getUserSessions(string $userId): array
    {
        $response = $this->api()->get($this->adminUrl("/users/{$userId}/sessions"));

        return $response->successful() ? $response->json() : [];
    }

    // ─── Credentials ────────────────────────────────────

    /**
     * Credential milik satu pengguna: password, otp, webauthn-passwordless
     * (passkey), recovery-authn-codes, dst.
     *
     * Admin API tidak mengirim isi rahasianya (secretData), hanya metadata:
     * id, type, userLabel, createdDate, credentialData. Meski begitu,
     * pemanggil yang meneruskannya ke luar WAJIB memakai daftar-izin —
     * credentialData passkey memuat id kredensial dan AAGUID perangkat.
     *
     * @return list<array<string, mixed>>
     */
    public function getUserCredentials(string $userId): array
    {
        $response = $this->api()->get($this->adminUrl("/users/{$userId}/credentials"));

        return $response->successful() ? (array) $response->json() : [];
    }

    public function deleteUserCredential(string $userId, string $credentialId): bool
    {
        return $this->api()->delete($this->adminUrl("/users/{$userId}/credentials/{$credentialId}"))->successful();
    }

    /**
     * Ganti nama tampilan credential (mis. "iPhone Dyah").
     *
     * ⚠️ Endpoint ini menerima badan TEKS POLOS, bukan JSON. Mengirim JSON
     * membuat tanda kutipnya ikut tersimpan sebagai bagian nama.
     */
    public function setCredentialLabel(string $userId, string $credentialId, string $label): bool
    {
        return Http::withToken($this->getToken())
            ->timeout(15)
            ->withBody($label, 'text/plain')
            ->put($this->adminUrl("/users/{$userId}/credentials/{$credentialId}/userLabel"))
            ->successful();
    }

    /**
     * Event login satu pengguna (butuh "Save events" menyala di realm).
     *
     * @param  array<string, mixed>  $params  mis. ['dateFrom' => '2026-08-01', 'max' => 100]
     * @return list<array<string, mixed>>
     */
    public function getUserEvents(string $userId, array $params = []): array
    {
        return $this->getEvents(array_merge($params, ['user' => $userId]));
    }

    public function logoutUser(string $userId): bool
    {
        return $this->api()->post($this->adminUrl("/users/{$userId}/logout"))->successful();
    }

    public function deleteSession(string $sessionId, bool $offline = false): bool
    {
        $status = $this->deleteSessionStatus($sessionId, $offline);

        return $status >= 200 && $status < 300;
    }

    /**
     * Akhiri satu sesi; memulangkan kode HTTP (0 bila tak terjangkau).
     *
     * `$offline = true` mengakhiri sesi OFFLINE dengan id itu (token
     * `offline_access`, bertahan sampai 30 hari), yang TIDAK ikut berakhir
     * saat sesi online-nya dihapus. 404 berarti sesinya memang sudah tidak
     * ada; pemanggil membedakannya dari kegagalan sungguhan.
     */
    public function deleteSessionStatus(string $sessionId, bool $offline = false): int
    {
        $url = $this->adminUrl('/sessions/'.rawurlencode($sessionId)).($offline ? '?isOffline=true' : '');

        try {
            return $this->api()->delete($url)->status();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Sesi online satu pengguna, MELEMPAR bila Keycloak tidak menjawab.
     *
     * Beda dari getUserSessions() yang memulangkan [] saat gagal: untuk
     * "Keluar dari semua perangkat lain", daftar kosong karena gagal tidak
     * boleh terbaca sebagai "tidak ada perangkat lain".
     *
     * @return list<array<string, mixed>>
     *
     * @throws \RuntimeException  kode = status HTTP (0 bila tak terjangkau)
     */
    public function getUserSessionsOrFail(string $userId): array
    {
        return $this->getOrFail("/users/{$userId}/sessions");
    }

    /**
     * Sesi offline satu pengguna pada satu klien, MELEMPAR bila gagal.
     *
     * Admin API hanya menyediakannya per klien (`$clientUuid` = id internal
     * klien, bukan clientId). Daftar sesi biasa tidak memuatnya: sesi offline
     * yang sesi online-nya sudah lewat SSO idle tidak terlihat di sana.
     * 404 = klien dengan uuid itu tidak ada (mis. dibuat ulang).
     *
     * @return list<array<string, mixed>>
     *
     * @throws \RuntimeException  kode = status HTTP
     */
    public function getUserOfflineSessions(string $userId, string $clientUuid): array
    {
        return $this->getOrFail("/users/{$userId}/offline-sessions/{$clientUuid}");
    }

    /**
     * id internal klien dari clientId-nya; null bila klien itu memang tidak
     * ada, MELEMPAR bila Keycloak tidak menjawab (supaya kegagalan sesaat
     * tidak di-cache sebagai "klien tidak ada").
     *
     * @throws \RuntimeException
     */
    public function findClientUuid(string $clientId): ?string
    {
        $match = collect($this->getOrFail('/clients', ['clientId' => $clientId]))
            ->first(fn ($c) => ($c['clientId'] ?? null) === $clientId);

        return is_string($match['id'] ?? null) ? $match['id'] : null;
    }

    /** @throws \RuntimeException  kode = status HTTP (0 bila tak terjangkau) */
    protected function getOrFail(string $path, array $query = []): array
    {
        try {
            $response = $this->api()->get($this->adminUrl($path), $query);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Keycloak tidak terjangkau.', 0, $e);
        }

        if (! $response->successful()) {
            throw new \RuntimeException('Keycloak menjawab HTTP '.$response->status().'.', $response->status());
        }

        return array_values(array_filter((array) $response->json(), 'is_array'));
    }

    // ─── Clients ────────────────────────────────────────

    public function getClients(array $params = []): array
    {
        $response = $this->api()->get($this->adminUrl('/clients'), $params);

        return $response->successful() ? $response->json() : [];
    }

    public function getClient(string $id): ?array
    {
        $response = $this->api()->get($this->adminUrl("/clients/{$id}"));

        return $response->successful() ? $response->json() : null;
    }

    public function getClientSecret(string $id): ?string
    {
        $response = $this->api()->get($this->adminUrl("/clients/{$id}/client-secret"));

        return $response->successful() ? $response->json('value') : null;
    }

    public function getClientRoles(string $id): array
    {
        $response = $this->api()->get($this->adminUrl("/clients/{$id}/roles"));

        return $response->successful() ? $response->json() : [];
    }

    public function getClientSessions(string $id): array
    {
        $response = $this->api()->get($this->adminUrl("/clients/{$id}/user-sessions"));

        return $response->successful() ? $response->json() : [];
    }

    public function createClient(array $data): bool
    {
        return $this->api()->post($this->adminUrl('/clients'), $data)->successful();
    }

    public function updateClient(string $id, array $data): bool
    {
        return $this->api()->put($this->adminUrl("/clients/{$id}"), $data)->successful();
    }

    public function deleteClient(string $id): bool
    {
        return $this->api()->delete($this->adminUrl("/clients/{$id}"))->successful();
    }

    public function regenerateClientSecret(string $id): ?string
    {
        $response = $this->api()->post($this->adminUrl("/clients/{$id}/client-secret"));

        return $response->successful() ? $response->json('value') : null;
    }

    public function enableClient(string $id): bool
    {
        return $this->api()->put($this->adminUrl("/clients/{$id}"), ['enabled' => true])->successful();
    }

    public function disableClient(string $id): bool
    {
        return $this->api()->put($this->adminUrl("/clients/{$id}"), ['enabled' => false])->successful();
    }

    // ─── Events ─────────────────────────────────────────

    public function getEvents(array $params = []): array
    {
        $defaults = [
            'first' => 0,
            'max' => config('nawasara-keycloak.events_per_page', 25),
        ];

        $response = $this->api()->get($this->adminUrl('/events'), array_merge($defaults, $params));

        return $response->successful() ? $response->json() : [];
    }

    public function getAdminEvents(array $params = []): array
    {
        $defaults = [
            'first' => 0,
            'max' => config('nawasara-keycloak.events_per_page', 25),
        ];

        $response = $this->api()->get($this->adminUrl('/admin-events'), array_merge($defaults, $params));

        return $response->successful() ? $response->json() : [];
    }
}
