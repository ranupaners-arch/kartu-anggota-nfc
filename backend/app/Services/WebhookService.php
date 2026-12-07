<?php

namespace App\Services;

use App\Jobs\DeliverWebhook;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Webhook keluar: catat pengiriman per tujuan lalu serahkan ke queue. */
class WebhookService
{
    public const EVENTS = [
        'scan.recorded' => 'Scan tercatat',
        'event.closed' => 'Kegiatan ditutup',
        'excuse.reviewed' => 'Izin diputuskan',
    ];

    public static function cacheKey(int $organizationId): string
    {
        return "webhooks:org:$organizationId";
    }

    /**
     * Kirim kejadian ke semua tujuan aktif organisasi yang berlangganan. Tidak pernah melempar galat ke pemanggil.
     * Daftar langganan di-cache (dihapus saat tujuan berubah) agar scan tidak menambah kueri bila tidak ada webhook.
     */
    public function dispatch(?int $organizationId, string $event, array $data): void
    {
        if (! $organizationId) {
            return;
        }
        try {
            $subs = Cache::remember(self::cacheKey($organizationId), 300, fn () => WebhookEndpoint::withoutGlobalScopes()
                ->where('organization_id', $organizationId)->where('active', true)->get(['id', 'events'])
                ->map(fn (WebhookEndpoint $e) => ['id' => $e->id, 'events' => $e->events])->all());
            $ids = collect($subs)->filter(fn ($s) => in_array($event, $s['events'], true))->pluck('id');
            if ($ids->isEmpty()) {
                return;
            }
            WebhookEndpoint::withoutGlobalScopes()->whereIn('id', $ids)->get()->each(fn (WebhookEndpoint $e) => $this->queue($e, $event, $data));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function queue(WebhookEndpoint $endpoint, string $event, array $data): WebhookDelivery
    {
        $uuid = (string) Str::uuid();
        $delivery = WebhookDelivery::create([
            'webhook_endpoint_id' => $endpoint->id, 'uuid' => $uuid, 'event' => $event,
            'payload' => ['id' => $uuid, 'event' => $event, 'created_at' => now()->toIso8601String(), 'data' => $data],
        ]);
        DeliverWebhook::dispatch($delivery->id)->afterCommit();

        return $delivery;
    }

    /** Tanda tangan: HMAC-SHA256 atas "{timestamp}.{body}". */
    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', "$timestamp.$body", $secret);
    }

    /**
     * Alamat harus https (http hanya di local/testing) dan tidak boleh mengarah ke jaringan internal.
     * Mengembalikan pesan galat, atau null bila aman.
     */
    public static function urlError(string $url): ?string
    {
        $p = parse_url($url);
        $scheme = $p['scheme'] ?? '';
        $host = trim($p['host'] ?? '', '[]');
        $httpOk = app()->environment(['local', 'testing']) && $scheme === 'http';
        if ($host === '' || (! $httpOk && $scheme !== 'https') || isset($p['user']) || isset($p['pass'])) {
            return 'Alamat harus https dan tanpa username/password.';
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if ($ips === []) {
            return 'Nama host tidak ditemukan.';
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return 'Alamat mengarah ke jaringan internal.';
            }
        }

        return null;
    }
}
