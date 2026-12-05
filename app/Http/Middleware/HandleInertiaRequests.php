<?php

namespace App\Http\Middleware;

use App\Services\InvoiceDraftBuilder;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => fn () => [
                'user' => $request->user() ? [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                    'email' => $request->user()->email,
                    'profile_photo_url' => $request->user()->profile_photo_url,
                    'two_factor_enabled' => ! is_null($request->user()->two_factor_secret),
                    'all_teams' => $request->user()->allTeams()
                        ->map(fn ($team) => [
                            'id' => $team->id,
                            'name' => $team->name,
                            'company_name' => $team->company_name,
                        ])
                        ->values(),
                ] : null,
                'currentTeam' => $request->user()?->currentTeam ? [
                    'id' => $request->user()->currentTeam->id,
                    'name' => $request->user()->currentTeam->name,
                    'company_name' => $request->user()->currentTeam->company_name,
                    'currency' => $request->user()->currentTeam->currency,
                    'emails' => $request->user()->currentTeam->emails,
                    'role' => $request->user()->teamRole($request->user()->currentTeam)?->key,
                    'permissions' => $request->user()->teamPermissions($request->user()->currentTeam),
                    'ai' => InvoiceDraftBuilder::isAvailableFor($request->user()->currentTeam),
                ] : null,
            ],
            'flash' => fn () => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                'info' => $request->session()->get('info'),
                'message' => $request->session()->get('message'),
                // The URL that undoes what `success` reports, such as the
                // restore route after a move to Trash. FlashMessages turns it
                // into a Restore button.
                'restore' => $request->session()->get('restore'),
            ],
            'emailDefaults' => fn () => config('app.invoice_email'),
        ];
    }
}
