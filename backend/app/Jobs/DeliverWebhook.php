<?php

namespace App\Jobs;

use App\Models\WebhookDelivery;
use App\Services\WebhookService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;

/** Kirim satu webhook; gagal diulang dengan jeda bertambah, lalu ditandai gagal. */
class DeliverWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public function __construct(public int $deliveryId) {}

    /** @return int[] */
    public function backoff(): array
    {
        return [30, 120, 600, 3600];
    }

    public function handle(): void
    {
        $delivery = WebhookDelivery::with('endpoint')->find($this->deliveryId);
        $endpoint = $delivery?->endpoint;
        if (! $delivery || $delivery->status === WebhookDelivery::SUCCESS) {
            return;
        }
        if (! $endpoint || ! $endpoint->active) {
            $delivery->update(['status' => WebhookDelivery::FAILED, 'error' => 'Tujuan dihapus atau dinonaktifkan.']);

            return;
        }
        if ($error = WebhookService::urlError($endpoint->url)) {
            $delivery->update(['status' => WebhookDelivery::FAILED, 'error' => $error]);

            return;
        }

        $body = json_encode($delivery->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ts = time();
        $delivery->increment('attempts');
        try {
            $res = Http::timeout(10)->withoutRedirecting()->withBody($body, 'application/json')->withHeaders([
                'User-Agent' => 'KartuAnggota-Webhook/1',
                'X-Webhook-Id' => $delivery->uuid,
                'X-Webhook-Event' => $delivery->event,
                'X-Webhook-Timestamp' => (string) $ts,
                'X-Webhook-Signature' => WebhookService::sign($endpoint->secret, $ts, $body),
            ])->post($endpoint->url);
        } catch (\Throwable $e) {
            $delivery->update(['response_code' => null, 'error' => str($e->getMessage())->limit(280)]);
            throw $e;
        }

        if ($res->successful()) {
            $delivery->update(['status' => WebhookDelivery::SUCCESS, 'response_code' => $res->status(), 'error' => null, 'delivered_at' => now()]);

            return;
        }
        $delivery->update(['response_code' => $res->status(), 'error' => 'Balasan '.$res->status()]);
        throw new \RuntimeException("Balasan {$res->status()}");
    }

    public function failed(?\Throwable $e): void
    {
        WebhookDelivery::whereKey($this->deliveryId)->where('status', '!=', WebhookDelivery::SUCCESS)->update(['status' => WebhookDelivery::FAILED]);
    }
}
