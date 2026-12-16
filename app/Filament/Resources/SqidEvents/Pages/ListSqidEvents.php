<?php

namespace App\Filament\Resources\SqidEvents\Pages;

use App\Filament\Resources\SqidEvents\SqidEventResource;
use Filament\Resources\Pages\ListRecords;

class ListSqidEvents extends ListRecords
{
    protected static string $resource = SqidEventResource::class;
}
