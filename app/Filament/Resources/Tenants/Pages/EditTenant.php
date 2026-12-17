<?php

namespace App\Filament\Resources\Tenants\Pages;

use App\Filament\Resources\Tenants\TenantResource;
use App\TargetAreas\AreaRules;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditTenant extends EditRecord
{
    protected static string $resource = TenantResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    /** Show today's values for any rule the company has not set. */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['area_rules'] = AreaRules::fromArray((array) ($data['area_rules'] ?? []))->toArray();

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['area_rules'] = AreaRules::normalize((array) ($data['area_rules'] ?? []));

        return $data;
    }
}
