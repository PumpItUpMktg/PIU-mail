<?php

namespace Database\Seeders;

use App\Models\Brand;
use App\Models\Tenant;
use App\Support\CurrentTenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/** First tenant: Pump It Up Marketing and its brands (idempotent). Only Sump Pump Gurus is active for now (2026-12-02). */
class TenantSeeder extends Seeder
{
    public function run(): void
    {
        $tenant = Tenant::firstOrCreate(['slug' => 'pump-it-up-marketing'], ['name' => 'Pump It Up Marketing']);

        app(CurrentTenant::class)->withoutScope(function () use ($tenant) {
            foreach (['Sump Pump Gurus', 'Trusted Mold Testing', 'ClearScale Water'] as $name) {
                Brand::firstOrCreate(['tenant_id' => $tenant->id, 'slug' => Str::slug($name)], ['name' => $name, 'archived_at' => $name === 'Sump Pump Gurus' ? null : now()]);
            }
            // Owner decision 2026-12-01: all Joby service types go to Sump Pump Gurus for now.
            $tenant->joby_default_brand_id ??= Brand::query()->where('tenant_id', $tenant->id)->where('slug', 'sump-pump-gurus')->value('id');
            $tenant->save();
        });
    }
}
