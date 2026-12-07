<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Term;
use App\Services\AnalyticsService;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Analitik kehadiran lintas periode (Super Admin; Admin Divisi hanya divisinya). */
class AnalyticsController extends Controller
{
    public function __invoke(Request $r, AnalyticsService $analytics)
    {
        $user = $r->user();
        $terms = Term::orderByDesc('starts_on')->get();
        $term = $terms->firstWhere('id', (int) $r->query('term_id')) ?? $terms->firstWhere('is_current', true) ?? $terms->first();

        return Inertia::render('analytics/index', [
            'terms' => $terms->map->only('id', 'name'),
            'term' => $term?->only('id', 'name'),
            'termTrend' => $analytics->terms($user),
            'cohorts' => $term ? $analytics->cohorts($user, $term) : [],
            'eventTypes' => $term ? $analytics->eventTypes($user, $term) : [],
            'arrivals' => $term ? $analytics->arrivals($user, $term) : [],
        ]);
    }
}
