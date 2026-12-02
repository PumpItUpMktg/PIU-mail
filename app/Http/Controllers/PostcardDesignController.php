<?php

namespace App\Http\Controllers;

use App\Enums\PostcardSize;
use App\Enums\Role;
use App\Models\Brand;
use App\Models\PostcardDesign;
use App\Models\Tenant;
use App\Postcards\StarterDesign;
use Illuminate\Http\JsonResponse;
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
                'kind' => $d->kind, 'front' => $d->front, 'back' => $d->back, 'active' => $d->active,
            ]);

        return Inertia::render('Designs/Index', [
            'designs' => $designs,
            'brands' => Brand::query()->active()->orderBy('name')->get(['id', 'name', 'tenant_id', 'phone', 'website_url', 'primary_color']),
            'sample_street' => StarterDesign::SAMPLE_STREET,
            'sizes' => collect(PostcardSize::cases())->map(fn (PostcardSize $s) => ['value' => $s->value, 'label' => $s->label().' · $'.number_format($s->price(), 3).'/card'])->values(),
            'canManage' => $request->user()->role !== Role::Tech,
            'companies' => $request->user()->isSuperAdmin() ? Tenant::query()->orderBy('name')->get(['id', 'name']) : [],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_if($request->user()->role === Role::Tech, 403);
        $kind = $request->input('kind') === 'starter' ? 'starter' : 'artwork';
        $data = $request->validate([
            'brand_id' => ['required', 'string'],
            'name' => ['required', 'string', 'max:80'],
            'size' => ['required', Rule::enum(PostcardSize::class)],
        ] + ($kind === 'starter' ? self::starterRules() : [
            'front' => ['required', 'string', 'max:500'],
            'back' => ['required', 'string', 'max:500'],
        ]));

        // Tenant-scoped: another company's brand is not found.
        $brand = Brand::query()->active()->find($data['brand_id']);
        if ($brand === null) {
            return back()->withErrors(['brand_id' => 'Pick one of your brands.']);
        }

        if ($kind === 'artwork') {
            foreach (['front', 'back'] as $side) {
                if (! PostcardDesign::validArtwork(trim($data[$side]))) {
                    return back()->withErrors([$side => 'Use a Lob template ID (tmpl_...) or an https:// link to a PDF or image.']);
                }
            }
        }

        $design = new PostcardDesign([
            'tenant_id' => $brand->tenant_id, 'brand_id' => $brand->id, 'name' => $data['name'], 'size' => $data['size'],
            'kind' => $kind, 'created_by' => $request->user()->id,
        ] + ($kind === 'starter'
            ? ['starter' => self::starterFields($data)]
            : ['front' => trim($data['front']), 'back' => trim($data['back'])]));

        foreach (['front', 'back'] as $side) {
            if (strlen($design->artwork($side)) > StarterDesign::MAX_HTML) {
                return back()->withErrors(['body' => 'The text is too long for Lob; shorten it.']);
            }
        }
        $design->save();

        return back()->with('success', "Saved design {$data['name']}.");
    }

    /**
     * GET /designs/preview?brand_id=&size=&headline=... : the starter layout's
     * front + back HTML for the live preview (writes nothing).
     */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate(['brand_id' => ['required', 'string'], 'size' => ['required', Rule::enum(PostcardSize::class)]]
            + collect(self::starterRules())->map(fn ($r) => array_map(fn ($x) => $x === 'required' ? 'nullable' : $x, $r))->all());
        $brand = Brand::findOrFail($data['brand_id']);
        $size = PostcardSize::from($data['size']);
        $fields = self::starterFields($data);

        return response()->json([
            'front' => StarterDesign::html('front', $size, $fields, $brand, preview: true),
            'back' => StarterDesign::html('back', $size, $fields, $brand, preview: true),
            'inches' => StarterDesign::DIMENSIONS[$size->value],
        ]);
    }

    /** GET /designs/{id}/preview : a saved starter design. */
    public function show(string $id): JsonResponse
    {
        $design = PostcardDesign::findOrFail($id);
        abort_unless($design->isStarter(), 404);

        return response()->json([
            'front' => $design->artwork('front', preview: true),
            'back' => $design->artwork('back', preview: true),
            'inches' => StarterDesign::DIMENSIONS[$design->size->value],
        ]);
    }

    /** @return array<string, list<string>> */
    private static function starterRules(): array
    {
        $rules = [];
        foreach (StarterDesign::FIELDS as $field => $max) {
            $rules[$field] = [in_array($field, ['headline', 'phone'], true) ? 'required' : 'nullable', 'string', 'max:'.$max];
        }

        return $rules + [
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'photo_url' => ['nullable', 'url:https', 'max:500'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private static function starterFields(array $data): array
    {
        return collect(array_keys(StarterDesign::FIELDS))->merge(['color', 'photo_url'])
            ->mapWithKeys(fn ($k) => [$k => trim((string) ($data[$k] ?? ''))])->all();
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
