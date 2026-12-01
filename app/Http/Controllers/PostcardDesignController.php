<?php

namespace App\Http\Controllers;

use App\Enums\PostcardSize;
use App\Enums\Role;
use App\Models\Brand;
use App\Models\PostcardDesign;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** A company's postcard designs (per brand and size). Office manages; everyone can see. */
class PostcardDesignController extends Controller
{
    public function index(Request $request): Response
    {
        $designs = PostcardDesign::query()->with('brand:id,name')->orderByDesc('active')->orderBy('name')->get()
            ->map(fn (PostcardDesign $d) => [
                'id' => $d->id, 'name' => $d->name, 'brand' => $d->brand?->name, 'size' => $d->size->value,
                'front' => $d->front, 'back' => $d->back, 'active' => $d->active,
            ]);

        return Inertia::render('Designs/Index', [
            'designs' => $designs,
            'brands' => Brand::query()->orderBy('name')->get(['id', 'name', 'tenant_id']),
            'sizes' => collect(PostcardSize::cases())->map(fn (PostcardSize $s) => ['value' => $s->value, 'label' => $s->label().' · $'.number_format($s->price(), 3).'/card'])->values(),
            'canManage' => $request->user()->role !== Role::Tech,
            'companies' => $request->user()->isSuperAdmin() ? Tenant::query()->orderBy('name')->get(['id', 'name']) : [],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_if($request->user()->role === Role::Tech, 403);
        $data = $request->validate([
            'brand_id' => ['required', 'string'],
            'name' => ['required', 'string', 'max:80'],
            'size' => ['required', Rule::enum(PostcardSize::class)],
            'front' => ['required', 'string', 'max:500'],
            'back' => ['required', 'string', 'max:500'],
        ]);
        foreach (['front', 'back'] as $side) {
            if (! PostcardDesign::validArtwork(trim($data[$side]))) {
                return back()->withErrors([$side => 'Use a Lob template ID (tmpl_...) or an https:// link to a PDF or image.']);
            }
        }

        // Tenant-scoped: another company's brand is not found.
        $brand = Brand::find($data['brand_id']);
        if ($brand === null) {
            return back()->withErrors(['brand_id' => 'Pick one of your brands.']);
        }

        PostcardDesign::withoutGlobalScopes()->create([
            'tenant_id' => $brand->tenant_id, 'brand_id' => $brand->id, 'name' => $data['name'], 'size' => $data['size'],
            'front' => trim($data['front']), 'back' => trim($data['back']), 'created_by' => $request->user()->id,
        ]);

        return back()->with('success', "Saved design {$data['name']}.");
    }

    /** Turn a design on or off (designs used by mailings are kept, never deleted). */
    public function update(Request $request, string $id): RedirectResponse
    {
        abort_if($request->user()->role === Role::Tech, 403);
        $design = PostcardDesign::findOrFail($id);
        $design->update(['active' => (bool) $request->validate(['active' => ['required', 'boolean']])['active']]);

        return back()->with('success', ($design->active ? 'Turned on ' : 'Turned off ').$design->name.'.');
    }
}
