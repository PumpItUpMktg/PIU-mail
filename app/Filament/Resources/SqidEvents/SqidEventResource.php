<?php

namespace App\Filament\Resources\SqidEvents;

use App\Filament\Concerns\SuperAdminOnly;
use App\Filament\Resources\SqidEvents\Pages\ListSqidEvents;
use App\Models\SqidEvent;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * Every SQID webhook delivery, as sent (read only). Part 1 of SQID: the
 * "View record" button shows the whole delivery, so the field names for the
 * home address can be read off a real (sandbox) delivery before part 2 maps them.
 */
class SqidEventResource extends Resource
{
    use SuperAdminOnly;

    protected static ?string $model = SqidEvent::class;

    protected static ?string $slug = 'website-visitors';

    protected static ?string $navigationLabel = 'Website visitors (SQID)';

    protected static ?string $modelLabel = 'website visitor';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static string|UnitEnum|null $navigationGroup = 'Tenancy';

    protected static ?int $navigationSort = 6;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes()->with('tenant');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('received_at', 'desc')
            ->columns([
                TextColumn::make('received_at')->label('Received')->dateTime('M j, Y g:i A', (string) config('piu.timezone'))->sortable(),
                TextColumn::make('tenant.name')->label('Company')->toggleable(),
                TextColumn::make('type')->label('Event')->badge()->searchable(),
                TextColumn::make('sandbox')->label('Kind')->badge()
                    ->formatStateUsing(fn (bool $state) => $state ? 'Sandbox test' : 'Live')
                    ->color(fn (bool $state) => $state ? 'gray' : 'success'),
                TextColumn::make('payload')->label('Record')->wrap()->limit(160)
                    ->state(fn (SqidEvent $e) => json_encode($e->payload['data'] ?? $e->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
            ])
            ->filters([
                TernaryFilter::make('sandbox')->label('Sandbox test'),
            ])
            ->recordActions([
                Action::make('viewRecord')
                    ->label('View record')
                    ->icon(Heroicon::OutlinedEye)
                    ->modalHeading(fn (SqidEvent $record) => $record->type)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(fn (SqidEvent $record) => new HtmlString(
                        '<pre style="white-space:pre-wrap;word-break:break-word;font-size:12px">'
                        .e((string) json_encode($record->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                        .'</pre>'
                    )),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListSqidEvents::route('/')];
    }
}
