<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Term;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Analitik kehadiran lintas periode: tren per periode, per angkatan, per tipe kegiatan, dan jam kedatangan.
 * Persentase hadir = (hadir + telat) / seluruh catatan, sama dengan StatsService.
 * Admin Divisi hanya melihat anggota divisinya.
 */
class AnalyticsService
{
    private const PRESENT = "sum(case when attendances.status in ('hadir','telat') then 1 else 0 end)";

    /** Batas bawah (menit terhadap jam mulai sesi) tiap kelompok kedatangan, dan labelnya. */
    public const ARRIVAL_BUCKETS = [
        ['min' => null, 'max' => -30, 'label' => '> 30 mnt sebelum'],
        ['min' => -30, 'max' => -15, 'label' => '30–15 mnt sebelum'],
        ['min' => -15, 'max' => 0, 'label' => '15–0 mnt sebelum'],
        ['min' => 0, 'max' => 15, 'label' => '0–15 mnt sesudah'],
        ['min' => 15, 'max' => 30, 'label' => '15–30 mnt sesudah'],
        ['min' => 30, 'max' => null, 'label' => '> 30 mnt sesudah'],
    ];

    private function base(User $user): Builder
    {
        return Attendance::query()->whereNull('attendances.voided_at')
            ->join('events', 'events.id', '=', 'attendances.event_id')
            ->when($user->role === User::DIVISION_ADMIN, fn ($q) => $q->whereExists(fn ($e) => $e->from('memberships')
                ->whereColumn('memberships.member_id', 'attendances.member_id')->whereColumn('memberships.term_id', 'events.term_id')
                ->where('memberships.division_id', $user->division_id)));
    }

    private static function rate(int $total, int $present): ?float
    {
        return $total ? round($present / $total * 100, 1) : null;
    }

    /** Persentase hadir per periode (terbaru $limit periode), urut dari yang terlama. */
    public function terms(User $user, int $limit = 8): array
    {
        $rows = $this->base($user)->join('terms', 'terms.id', '=', 'events.term_id')
            ->selectRaw('terms.id, terms.name, terms.starts_on, count(*) as total, '.self::PRESENT.' as present')
            ->groupBy('terms.id', 'terms.name', 'terms.starts_on')->orderByDesc('terms.starts_on')->limit($limit)->get();

        return $rows->reverse()->values()->map(fn ($r) => [
            'id' => $r->id, 'name' => $r->name, 'total' => (int) $r->total, 'present' => (int) $r->present, 'rate' => self::rate((int) $r->total, (int) $r->present),
        ])->all();
    }

    /** Persentase hadir per angkatan pada satu periode; yang terendah di atas. */
    public function cohorts(User $user, Term $term): array
    {
        return $this->grouped($user, $term, 'members.cohort', fn ($q) => $q->join('members', 'members.id', '=', 'attendances.member_id'), 'Tanpa angkatan');
    }

    /** Persentase hadir per tipe kegiatan pada satu periode; yang terendah di atas. */
    public function eventTypes(User $user, Term $term): array
    {
        return $this->grouped($user, $term, 'events.type', fn ($q) => $q, 'Tanpa tipe');
    }

    private function grouped(User $user, Term $term, string $column, callable $join, string $emptyLabel): array
    {
        $q = $this->base($user)->where('events.term_id', $term->id);

        return $join($q)->selectRaw("$column as label, count(*) as total, ".self::PRESENT.' as present')
            ->groupBy($column)->get()
            ->map(fn ($r) => [
                'label' => $r->label ?: $emptyLabel, 'total' => (int) $r->total, 'present' => (int) $r->present, 'rate' => self::rate((int) $r->total, (int) $r->present),
            ])->sortBy('rate')->values()->all();
    }

    /**
     * Sebaran jam kedatangan yang hadir/telat terhadap jam mulai sesi (jam mulai kegiatan bila sesi tak punya jam).
     * Hanya catatan dengan waktu scan.
     */
    public function arrivals(User $user, Term $term): array
    {
        $offset = 'extract(epoch from (attendances.scanned_at - coalesce(event_sessions.starts_at, events.starts_at))) / 60';
        $cases = collect(self::ARRIVAL_BUCKETS)->map(fn ($b, $i) => 'sum(case when '.collect([
            $b['min'] !== null ? "$offset >= {$b['min']}" : null,
            $b['max'] !== null ? "$offset < {$b['max']}" : null,
        ])->filter()->implode(' and ').' then 1 else 0 end) as b'.$i)->implode(', ');

        $r = $this->base($user)->join('event_sessions', 'event_sessions.id', '=', 'attendances.session_id')
            ->where('events.term_id', $term->id)->whereNotNull('attendances.scanned_at')->whereIn('attendances.status', ['hadir', 'telat'])
            ->selectRaw($cases)->first();

        return collect(self::ARRIVAL_BUCKETS)->map(fn ($b, $i) => ['label' => $b['label'], 'count' => (int) ($r?->{'b'.$i} ?? 0)])->all();
    }
}
