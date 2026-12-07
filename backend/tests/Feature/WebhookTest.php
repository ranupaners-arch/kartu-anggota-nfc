<?php

namespace Tests\Feature;

use App\Jobs\DeliverWebhook;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Term;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\CloseEvent;
use App\Services\WebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Webhook keluar: pengaturan, penandatanganan, pengiriman, dan percobaan ulang. */
class WebhookTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://93.184.216.34/hook';

    private Organization $org;

    private User $admin;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->org = Organization::create(['name' => 'HMPS', 'slug' => 'hmps']);
        $term = Term::create(['organization_id' => $this->org->id, 'name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'is_current' => true]);
        $this->admin = User::factory()->create(['organization_id' => $this->org->id, 'role' => 'super_admin']);
        $s = now();
        $this->event = Event::create(['organization_id' => $this->org->id, 'term_id' => $term->id, 'title' => 'Rapat', 'starts_at' => $s, 'ends_at' => $s->copy()->addHours(2),
            'checkin_opens_at' => $s->copy()->subMinutes(30), 'late_after' => $s->copy()->addMinutes(10), 'checkin_closes_at' => $s->copy()->addHour()]);
    }

    private function endpoint(array $events = ['event.closed'], bool $active = true): WebhookEndpoint
    {
        return WebhookEndpoint::create(['organization_id' => $this->org->id, 'url' => self::URL, 'secret' => 'whsec_test', 'events' => $events, 'active' => $active]);
    }

    public function test_super_admin_creates_webhook_and_secret_is_shown_once_and_stored_encrypted(): void
    {
        $res = $this->actingAs($this->admin)->post('/pengaturan/webhook', ['url' => self::URL, 'events' => ['scan.recorded', 'event.closed']]);
        $res->assertSessionHasNoErrors()->assertSessionHas('webhook_secret');

        $hook = WebhookEndpoint::firstOrFail();
        $this->assertSame(session('webhook_secret'), $hook->secret);
        $this->assertNotSame($hook->secret, $hook->getRawOriginal('secret'));
        $this->assertSame(['scan.recorded', 'event.closed'], $hook->events);
    }

    public function test_internal_and_non_https_addresses_are_rejected(): void
    {
        foreach (['https://10.0.0.5/x', 'https://127.0.0.1/x', 'https://169.254.169.254/latest', 'ftp://93.184.216.34/x', 'https://user:pw@93.184.216.34/x'] as $url) {
            $this->actingAs($this->admin)->post('/pengaturan/webhook', ['url' => $url, 'events' => ['event.closed']])->assertSessionHasErrors('url');
        }
        $this->assertDatabaseCount('webhook_endpoints', 0);
    }

    public function test_only_super_admin_can_manage_webhooks(): void
    {
        $divAdmin = User::factory()->create(['organization_id' => $this->org->id, 'role' => 'division_admin']);
        $this->actingAs($divAdmin)->post('/pengaturan/webhook', ['url' => self::URL, 'events' => ['event.closed']])->assertForbidden();
    }

    public function test_settings_tab_lists_endpoints_without_secret(): void
    {
        $this->endpoint();
        $this->actingAs($this->admin)->get('/pengaturan?tab=webhook')->assertOk()->assertInertia(fn ($p) => $p
            ->component('settings/index')->where('webhooks.endpoints.0.url', self::URL)->missing('webhooks.endpoints.0.secret'));
    }

    public function test_closing_event_delivers_signed_payload_to_subscribed_active_endpoints_only(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);
        $this->endpoint(['event.closed']);
        $this->endpoint(['scan.recorded']);
        $this->endpoint(['event.closed'], active: false);

        app(CloseEvent::class)->handle($this->event);

        Http::assertSentCount(1);
        Http::assertSent(function ($req) {
            $ts = (int) $req->header('X-Webhook-Timestamp')[0];

            return $req->url() === self::URL
                && $req->header('X-Webhook-Event')[0] === 'event.closed'
                && $req->header('X-Webhook-Signature')[0] === WebhookService::sign('whsec_test', $ts, $req->body())
                && json_decode($req->body(), true)['data']['event_id'] === $this->event->id;
        });
        $this->assertDatabaseHas('webhook_deliveries', ['event' => 'event.closed', 'status' => 'success', 'response_code' => 200, 'attempts' => 1]);
        $this->assertDatabaseCount('webhook_deliveries', 1);
    }

    public function test_failed_response_is_retried_then_marked_failed(): void
    {
        Http::fake(['*' => Http::response('err', 500)]);
        $delivery = app(WebhookService::class)->queue(
            tap($this->endpoint(), fn () => Queue::fake()),
            'event.closed', ['event_id' => 1],
        );
        Queue::assertPushed(DeliverWebhook::class);

        $job = new DeliverWebhook($delivery->id);
        try {
            $job->handle();
            $this->fail('Seharusnya melempar galat agar diulang.');
        } catch (\RuntimeException) {
        }
        $delivery->refresh();
        $this->assertSame([WebhookDelivery::PENDING, 1, 500], [$delivery->status, $delivery->attempts, $delivery->response_code]);

        $job->failed(null);
        $this->assertSame(WebhookDelivery::FAILED, $delivery->fresh()->status);
    }

    public function test_delivery_to_endpoint_that_became_internal_is_not_sent(): void
    {
        Http::fake();
        Queue::fake();
        $hook = $this->endpoint();
        $delivery = app(WebhookService::class)->queue($hook, 'event.closed', []);
        $hook->update(['url' => 'https://10.0.0.5/x']);
        (new DeliverWebhook($delivery->id))->handle();

        Http::assertNothingSent();
        $this->assertSame(WebhookDelivery::FAILED, $delivery->fresh()->status);
    }

    public function test_changing_an_endpoint_refreshes_the_cached_subscriptions(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);
        $hook = $this->endpoint(['event.closed']);
        $service = app(WebhookService::class);

        $service->dispatch($this->org->id, 'event.closed', []);
        $this->assertDatabaseCount('webhook_deliveries', 1);

        $hook->update(['active' => false]);
        $service->dispatch($this->org->id, 'event.closed', []);
        $this->assertDatabaseCount('webhook_deliveries', 1);

        $service->dispatch(null, 'event.closed', []); // kegiatan tanpa organisasi diabaikan
        $this->assertDatabaseCount('webhook_deliveries', 1);
    }
}
