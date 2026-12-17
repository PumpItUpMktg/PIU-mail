<?php

namespace App\Filament\Resources\Tenants\Pages;

use App\Filament\Resources\Tenants\TenantResource;
use App\TargetAreas\AreaRules;
use Filament\Resources\Pages\CreateRecord;

class CreateTenant extends CreateRecord
{
    protected static string $resource = TenantResource::class;

    /** A new company starts with today's Target Area rules. */
    protected function afterFill(): void
    {
        $this->data['area_rules'] = AreaRules::defaults();
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['area_rules'] = AreaRules::normalize((array) ($data['area_rules'] ?? []));

        return $data;
    }
}
