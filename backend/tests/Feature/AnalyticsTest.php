<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Division;
use App\Models\Event;
use App\Models\Member;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Term;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Analitik kehadiran: tren periode, angkatan, tipe kegiatan, jam kedatangan, dan pembatasan divisi. */
class AnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Term $term;

    private Division $humas;

    private Division $inti;

    private User $admin;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->org = Organization::create(['name' => 'HMPS', 'slug' => 'hmps']);
        $this->term = Term::create(['organization_id' => $this->org->id, 'name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'is_current' => true]);
        $this->humas = Division::create(['organization_id' => $this->org->id, 'name' => 'Humas']);
        $this->inti = Division::create(['organization_id' => $this->org->id, 'name' => 'Inti']);
        $this->admin = User::factory()->create(['organization_id' => $this->org->id, 'role' => 'super_admin']);
        $this->event = $this->makeEvent($this->term, 'Rapat', 'Rapat Rutin');
    }

    private function makeEvent(Term $term, string $title, string $type): Event
    {
        $s = now()->startOfHour();

        return Event::create(['organization_id' => $this->org->id, 'term_id' => $term->id, 'title' => $title, 'type' => $type,
            'starts_at' => $s, 'ends_at' => $s->copy()->addHour(), 'checkin_opens_at' => $s->copy()->subHour(),
            'late_after' => $s->copy()->addMinutes(10), 'checkin_closes_at' => $s->copy()->addHour(), 'closed_at' => $s->copy()->addHours(2)]);
    }

    private function attend(Event $e, Division $d, string $no, ?string $cohort, string $status, ?int $minutesFromStart = null): void
    {
        $m = Member::firstOrCreate(['organization_id' => $this->org->id, 'member_no' => $no], ['name' => $no, 'cohort' => $cohort]);
        Membership::firstOrCreate(['member_id' => $m->id, 'term_id' => $e->term_id], ['division_id' => $d->id, 'status' => 'active']);
        Attendance::create(['event_id' => $e->id, 'session_id' => $e->defaultSession()->id, 'member_id' => $m->id, 'status' => $status,
            'scanned_at' => $minutesFromStart === null ? null : $e->starts_at->copy()->addMinutes($minutesFromStart)]);
    }

    public function test_cohorts_event_types_and_arrivals_for_a_term(): void
    {
        $this->attend($this->event, $this->humas, 'A', '2024', 'hadir', -20);
        $this->attend($this->event, $this->humas, 'B', '2024', 'telat', 20);
        $this->attend($this->event, $this->inti, 'C', '2025', 'alpa');
        $this->attend($this->event, $this->inti, 'D', null, 'hadir', 5);
        $seminar = $this->makeEvent($this->term, 'Seminar', 'Seminar');
        $this->attend($seminar, $this->humas, 'A', '2024', 'alpa');

        $this->actingAs($this->admin)->get('/analitik')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('analytics/index')
            ->where('cohorts.0.label', '2025')->where('cohorts.0.rate', fn ($v) => (float) $v === 0.0)
            ->where('cohorts', fn ($rows) => collect($rows)->pluck('label')->sort()->values()->all() === ['2024', '2025', 'Tanpa angkatan'])
            ->where('eventTypes.0.label', 'Seminar')
            ->where('arrivals.1.count', 1)  // A: 20 menit sebelum
            ->where('arrivals.3.count', 1)  // D: 5 menit sesudah
            ->where('arrivals.4.count', 1)  // B: 20 menit sesudah
            ->where('arrivals', fn ($rows) => collect($rows)->sum('count') === 3)); // alpa tanpa scan tidak dihitung
    }

    public function test_term_trend_spans_terms_oldest_first(): void
    {
        $old = Term::create(['organization_id' => $this->org->id, 'name' => '2025', 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31', 'is_current' => false]);
        $this->attend($this->makeEvent($old, 'Rapat lama', 'Rapat Rutin'), $this->humas, 'A', '2024', 'alpa');
        $this->attend($this->event, $this->humas, 'A', '2024', 'hadir');

        $this->actingAs($this->admin)->get('/analitik')->assertInertia(fn (Assert $p) => $p
            ->where('termTrend.0.name', '2025')->where('termTrend.0.rate', fn ($v) => (float) $v === 0.0)
            ->where('termTrend.1.name', '2026')->where('termTrend.1.rate', fn ($v) => (float) $v === 100.0));
    }

    public function test_division_admin_only_sees_own_division(): void
    {
        $this->attend($this->event, $this->humas, 'A', '2024', 'hadir');
        $this->attend($this->event, $this->inti, 'B', '2025', 'alpa');
        $divAdmin = User::factory()->create(['organization_id' => $this->org->id, 'role' => 'division_admin', 'division_id' => $this->humas->id]);

        $this->actingAs($divAdmin)->get('/analitik')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('cohorts', 1)->where('cohorts.0.label', '2024')->where('termTrend.0.total', 1));
    }

    public function test_scanner_cannot_open_analytics(): void
    {
        $this->actingAs(User::factory()->create(['organization_id' => $this->org->id, 'role' => 'scanner']))->get('/analitik')->assertForbidden();
    }
}
