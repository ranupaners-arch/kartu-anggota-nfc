<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\WebhookEndpoint;
use App\Services\AuditLogger;
use App\Services\WebhookService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Pengaturan webhook keluar (Super Admin). */
class WebhookController extends Controller
{
    private function rules(): array
    {
        return [
            'url' => 'required|url:http,https|max:500',
            'events' => 'required|array|min:1',
            'events.*' => 'in:'.implode(',', array_keys(WebhookService::EVENTS)),
            'active' => 'boolean',
        ];
    }

    private function checkUrl(string $url): void
    {
        if ($error = WebhookService::urlError($url)) {
            throw ValidationException::withMessages(['url' => $error]);
        }
    }

    public function store(Request $r)
    {
        $d = $r->validate($this->rules());
        $this->checkUrl($d['url']);
        $secret = 'whsec_'.Str::random(40);
        $endpoint = WebhookEndpoint::create(['url' => $d['url'], 'events' => array_values($d['events']), 'active' => $r->boolean('active', true), 'secret' => $secret]);
        AuditLogger::log('webhook.created', 'webhook', $endpoint->id, ['url' => $endpoint->url]);

        return back()->with('status', 'Webhook ditambahkan.')->with('webhook_secret', $secret);
    }

    public function update(Request $r, WebhookEndpoint $webhook)
    {
        $d = $r->validate($this->rules());
        $this->checkUrl($d['url']);
        $webhook->update(['url' => $d['url'], 'events' => array_values($d['events']), 'active' => $r->boolean('active')]);
        AuditLogger::log('webhook.updated', 'webhook', $webhook->id, ['url' => $webhook->url]);

        return back()->with('status', 'Webhook disimpan.');
    }

    public function rotate(WebhookEndpoint $webhook)
    {
        $secret = 'whsec_'.Str::random(40);
        $webhook->update(['secret' => $secret]);
        AuditLogger::log('webhook.secret_rotated', 'webhook', $webhook->id);

        return back()->with('status', 'Rahasia diganti. Perbarui di penerima.')->with('webhook_secret', $secret);
    }

    public function test(WebhookEndpoint $webhook, WebhookService $webhooks)
    {
        $webhooks->queue($webhook, 'ping', ['message' => 'Uji webhook dari Kartu Anggota.']);

        return back()->with('status', 'Pengiriman uji diantrekan. Lihat hasilnya di riwayat.');
    }

    public function destroy(WebhookEndpoint $webhook)
    {
        $webhook->delete();
        AuditLogger::log('webhook.deleted', 'webhook', $webhook->id, ['url' => $webhook->url]);

        return back()->with('status', 'Webhook dihapus.');
    }
}
