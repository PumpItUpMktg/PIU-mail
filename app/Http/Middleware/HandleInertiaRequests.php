<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => fn () => $request->user() ? [
                'name' => $request->user()->name,
                'role' => $request->user()->role->label(),
                'company' => $request->user()->tenant?->name,
                'isSuperAdmin' => $request->user()->isSuperAdmin(),
            ] : null,
            'flash' => fn () => ['success' => $request->session()->get('success')],
        ];
    }
}
