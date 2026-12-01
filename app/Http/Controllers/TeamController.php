<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\JobyJob;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Team page: Office adds and manages the company's TECH logins (owner decision
 * 2026-12-02). Each tech is linked to their Joby field worker so they see only
 * their own jobs. Never deletes a login: it is switched off (deactivated_at).
 * Office and super-admin logins stay in /admin > Users.
 */
class TeamController extends Controller
{
    public function index(Request $request): Response
    {
        $tenantId = $this->tenantId($request);
        $workers = JobyJob::knownFieldWorkers($tenantId);

        return Inertia::render('Team/Index', [
            'techs' => User::query()->where('tenant_id', $tenantId)->where('role', Role::Tech)->orderByRaw('deactivated_at is not null')->orderBy('name')->get()
                ->map(fn (User $u) => [
                    'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'active' => $u->isActive(),
                    'joby_field_worker_id' => $u->joby_field_worker_id,
                    'joby_label' => $u->joby_field_worker_id ? ($workers[$u->joby_field_worker_id] ?? 'Not seen in Joby yet') : null,
                ]),
            'workers' => collect($workers)->map(fn ($label, $id) => ['id' => $id, 'label' => $label])->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'min:12', 'max:255'],
            'joby_field_worker_id' => ['nullable', Rule::in(array_keys(JobyJob::knownFieldWorkers($tenantId)))],
        ]);

        User::create([
            'tenant_id' => $tenantId, 'role' => Role::Tech, 'name' => $data['name'], 'email' => Str::lower($data['email']),
            'password' => $data['password'], 'joby_field_worker_id' => $data['joby_field_worker_id'] ?? null,
        ]);

        return back()->with('success', "Added {$data['name']}. Give them their email and password to sign in.");
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $tech = User::query()->where('tenant_id', $tenantId)->where('role', Role::Tech)->findOrFail($id);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($tech->id)],
            'password' => ['nullable', 'string', 'min:12', 'max:255'],
            'joby_field_worker_id' => ['sometimes', 'nullable', Rule::in(array_keys(JobyJob::knownFieldWorkers($tenantId)))],
            'active' => ['sometimes', 'boolean'],
        ]);

        $tech->fill(collect($data)->only(['name', 'joby_field_worker_id'])->all());
        if (isset($data['email'])) {
            $tech->email = Str::lower($data['email']);
        }
        if (filled($data['password'] ?? null)) {
            $tech->password = $data['password'];
        }
        if (array_key_exists('active', $data)) {
            $tech->deactivated_at = $data['active'] ? null : ($tech->deactivated_at ?? now());
        }
        $tech->save();

        return back()->with('success', "Saved {$tech->name}.");
    }

    private function tenantId(Request $request): string
    {
        abort_unless($request->user()->canManageTeam(), 403);

        return (string) $request->user()->tenant_id;
    }
}
