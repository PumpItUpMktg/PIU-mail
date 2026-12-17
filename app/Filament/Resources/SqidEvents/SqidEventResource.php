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
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * Every SQID webhook delivery, as sent (read only), and what became of the
 * visitor's home (part 2): added to a website-visitors Target Area, or why
 * not. "No usable address" lists the visitors SQID gave no matching home for.
 * "View record" shows the whole delivery and any identity lookup.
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
        return parent::getEloquentQuery()->withoutGlobalScopes()->with(['tenant', 'targetArea']);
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
                TextColumn::make('kind')->label('Kind')->badge()
                    ->state(fn (SqidEvent $e) => $e->isTestSample() ? 'Test sample' : ($e->sandbox ? 'Sandbox test' : 'Live'))
                    ->color(fn (string $state) => $state === 'Live' ? 'success' : 'gray'),
                TextColumn::make('outcome')->label('Outcome')->badge()
                    ->formatStateUsing(fn (?string $state) => $state === null ? 'Waiting' : (SqidEvent::OUTCOMES[$state] ?? $state))
                    ->color(fn (?string $state) => match ($state) {
                        SqidEvent::ADDED => 'success',
                        SqidEvent::LOOKUP_FAILED, SqidEvent::NO_BRAND => 'danger',
                        SqidEvent::NO_ADDRESS, SqidEvent::NO_HOME, SqidEvent::NO_VISITOR_ID => 'warning',
                        default => 'gray',
                    })
                    ->description(fn (SqidEvent $e) => $e->outcome_note),
                TextColumn::make('street_address')->label('Home')->wrap()
                    ->state(fn (SqidEvent $e) => $e->street_address === null ? null : trim("{$e->street_address}, {$e->state} {$e->postal_code}"))
                    ->description(fn (SqidEvent $e) => $e->mobile_phone ? "Mobile {$e->mobile_phone}" : null)
                    ->searchable(),
                TextColumn::make('targetArea.name')->label('Target Area')->toggleable(),
                TextColumn::make('payload')->label('Record')->wrap()->limit(160)->toggleable(isToggledHiddenByDefault: true)
                    ->state(fn (SqidEvent $e) => json_encode($e->payload['data'] ?? $e->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
            ])
            ->filters([
                Filter::make('no_usable_address')->label('No usable address')
                    ->query(fn (Builder $q) => $q->whereIn('outcome', SqidEvent::NO_USABLE_ADDRESS)),
                SelectFilter::make('outcome')->label('Outcome')->options(SqidEvent::OUTCOMES),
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
                        .e((string) json_encode($record->identity === null ? $record->payload : ['delivery' => $record->payload, 'identity_lookup' => $record->identity], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                        .'</pre>'
                    )),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListSqidEvents::route('/')];
    }
}
