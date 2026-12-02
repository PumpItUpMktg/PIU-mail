<?php

namespace App\Http\Controllers;

use App\Enums\SuppressionReason;
use App\Models\Brand;
use App\Models\Parcel;
use App\Models\Suppression;
use App\Models\Tenant;
use App\Models\User;
use App\Suppression\SuppressionList;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** The company's do-not-mail list. Tenant-scoped through the Suppression model. */
class SuppressionController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Suppression::class);
        $q = trim((string) $request->query('q', ''));

        $rows = Suppression::query()->with('brand:id,name', 'creator:id,name')
            ->when($q !== '', fn ($query) => $query->where('address', 'ilike', '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%'))
            ->latest()->paginate(50)->withQueryString()
            ->through(fn (Suppression $s) => [
                'id' => $s->id, 'address' => $s->address, 'brand' => $s->brand?->name ?? 'All brands',
                'reason' => $s->reason->label(), 'note' => $s->note, 'expires_on' => $s->expires_on?->toDateString(),
                'expired' => $s->expires_on !== null && $s->expires_on->lt(now()->startOfDay()),
                'matched' => $s->parcel_id !== null, 'source' => $s->source,
                'added_by' => $s->creator?->name, 'added_on' => $s->created_at?->toDateString(),
                'can_delete' => $request->user()->can('delete', $s),
            ]);

        return Inertia::render('Suppressions/Index', [
            'rows' => $rows,
            'q' => $q,
            'reasons' => SuppressionReason::options(),
            'brands' => Brand::query()->active()->orderBy('name')->get(['id', 'name']),
            'needsCompany' => $request->user()->tenant_id === null,
            'companies' => $request->user()->isSuperAdmin()
                ? Tenant::query()->orderBy('name')->get(['id', 'name']) : [],
        ]);
    }

    public function store(Request $request, SuppressionList $list): RedirectResponse
    {
        Gate::authorize('create', Suppression::class);
        $data = $request->validate([
            'parcel_id' => ['nullable', 'string', 'required_without:street'],
            'street' => ['nullable', 'string', 'max:120', 'required_without:parcel_id'],
            'zip' => ['nullable', 'digits:5', 'required_with:street'],
            'reason' => ['required', Rule::enum(SuppressionReason::class)],
            'brand_id' => ['nullable', 'string'],
            'note' => ['nullable', 'string', 'max:500'],
            'expires_on' => ['nullable', 'date', 'after:today'],
            'tenant_id' => ['nullable', 'string'],
        ]);

        [$tenantId, $brand] = $this->scope($request->user(), $data);
        $reason = SuppressionReason::from($data['reason']);
        $expires = isset($data['expires_on']) ? CarbonImmutable::parse($data['expires_on']) : null;

        try {
            $s = isset($data['parcel_id'])
                ? $list->addParcel($request->user(), $tenantId, Parcel::findOrFail($data['parcel_id']), $reason, $brand, $data['note'] ?? null, $expires)
                : $list->addAddress($request->user(), $tenantId, $data['street'], $data['zip'], $reason, $brand, $data['note'] ?? null, $expires);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['street' => $e->getMessage()]);
        }

        return back()->with('success', "Won't mail {$s->address}.");
    }

    public function import(Request $request, SuppressionList $list): RedirectResponse
    {
        Gate::authorize('create', Suppression::class);
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
            'brand_id' => ['nullable', 'string'],
            'tenant_id' => ['nullable', 'string'],
        ]);
        [$tenantId, $brand] = $this->scope($request->user(), $data);

        try {
            $result = $list->import($request->user(), $tenantId, (string) file_get_contents($data['file']->getRealPath()), $brand);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }

        $msg = "Imported {$result['added']} addresses.";
        if ($result['skipped'] !== []) {
            $msg .= ' Skipped '.count($result['skipped']).': '.implode('; ', array_slice($result['skipped'], 0, 5)).(count($result['skipped']) > 5 ? '…' : '');
        }

        return back()->with('success', $msg);
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $s = Suppression::findOrFail($id);
        Gate::authorize('delete', $s);
        $s->delete();

        return back()->with('success', "Removed {$s->address} from the do-not-mail list.");
    }

    /**
     * The company the entry belongs to (the user's own; super admins pick one)
     * and the optional brand, which must be that company's.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: string, 1: Brand|null}
     */
    private function scope(User $user, array $data): array
    {
        $tenantId = $user->tenant_id ?? ($user->isSuperAdmin() ? ($data['tenant_id'] ?? null) : null);
        abort_if($tenantId === null, 422, 'Pick a company.');

        $brand = null;
        if (! empty($data['brand_id'])) {
            $brand = Brand::query()->whereKey($data['brand_id'])->where('tenant_id', $tenantId)->first();
            abort_if($brand === null, 422, 'Pick one of the company\'s brands.');
        }

        return [$tenantId, $brand];
    }
}
