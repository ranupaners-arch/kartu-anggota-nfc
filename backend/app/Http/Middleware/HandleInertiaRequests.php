<?php

namespace App\Http\Middleware;

use App\Models\CardRequest;
use App\Models\Membership;
use App\Models\ProfileChange;
use App\Services\AttendanceService;
use App\Services\ExcuseService;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'appName' => config('app.name'),
            'auth' => $user ? [
                'user' => $user->only('id', 'name', 'email', 'role', 'division_id'),
                'organization' => $user->organization?->only('id', 'name'),
                'isSuperAdmin' => $user->isSuperAdmin(),
                'canViewDues' => $user->canViewDues(),
                'mustChangePassword' => (bool) $user->must_change_password,
            ] : null,
            // Badge jumlah pekerjaan di menu (dihitung hanya bila login).
            'navBadges' => fn () => $user?->isAdmin() ? [
                'excuses' => app(ExcuseService::class)->visibleTo($user)->where('status', 'pending')->count(),
                'reviews' => app(AttendanceService::class)->pendingReviewCount($user),
                // Pendaftar baru menunggu keputusan (hanya Super Admin yang mengelola anggota).
                'cardRequests' => $user->isSuperAdmin() ? CardRequest::where('status', 'pending')->count() : 0,
                'profileChanges' => $user->isSuperAdmin() ? ProfileChange::where('status', 'pending')->count() : 0,
                'applicants' => $user->isSuperAdmin() ? Membership::whereHas('term', fn ($t) => $t->where('is_current', true))->where('status', 'applicant')->count() : 0,
            ] : null,
            'flash' => fn () => ['status' => $request->session()->get('status'), 'webhook_secret' => $request->session()->get('webhook_secret')],
        ];
    }
}
