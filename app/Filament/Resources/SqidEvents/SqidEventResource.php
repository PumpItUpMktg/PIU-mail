<?php

namespace App\Filament\Resources\SqidEvents;

use App\Filament\Concerns\SuperAdminOnly;
use App\Filament\Resources\SqidEvents\Pages\ListSqidEvents;
use App\Models\SqidEmailLookup;
use App\Models\SqidEvent;
use App\Sqid\EmailLookups;
use App\Sqid\SqidClient;
use App\Sqid\VisitorHomes;
use App\Sqid\VisitorLookalikes;
use App\TargetAreas\AreaRules;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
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
use InvalidArgumentException;
use UnitEnum;

/**
 * Every SQID webhook delivery, as sent (read only), and what became of the
 * visitor's home (part 2): added to a website-visitors Target Area, or why
 * not. "No usable address" lists the visitors SQID gave no matching home for.
 * "View record" shows the whole delivery and any identity lookup.
 *
 * An added visitor's look-alike neighbors get their own Pending-approval area
 * (VisitorLookalikes); "Make look-alike area" makes it for a visitor added
 * before that, or after a run found nothing.
 * "Look up again" reruns SQID's lookup and the matching for a visitor that
 * got no address (e.g. it arrived before SQID_SDK_KEY was set).
 * "Find home" (owner decision 2026-12-17, manual for now) sends one of the
 * visitor's emails to Tracerfy's email lookup; a found home goes through the
 * same matching. The Tracerfy column shows each lookup's result.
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
        return parent::getEloquentQuery()->withoutGlobalScopes()->with(['tenant', 'targetArea', 'lookalikeArea', 'emailLookups']);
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
                TextColumn::make('lookalikeArea.name')->label('Look-alikes')->toggleable()
                    ->description(fn (SqidEvent $e) => $e->lookalike_note)->placeholder('—'),
                TextColumn::make('tracerfy')->label('Tracerfy')->wrap()
                    ->state(fn (SqidEvent $e) => $e->emailLookups->isEmpty() ? null : $e->emailLookups->map(fn (SqidEmailLookup $l) => "{$l->email}: {$l->summary()}")->implode("\n"))
                    ->placeholder('—'),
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
                Action::make('lookUpAgain')
                    ->label('Look up again')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->visible(fn (SqidEvent $record) => ! $record->isTestSample() && ! $record->sandbox
                        && $record->visitor_id !== null && in_array($record->outcome, VisitorHomes::LOOK_AGAIN, true))
                    ->requiresConfirmation()
                    ->modalHeading('Look this visitor up in SQID again')
                    ->modalDescription('Runs SQID\'s identity lookup and the home matching again now, and replaces the outcome. SQID doesn\'t say whether a lookup costs a credit: check your SQID balance before and after.')
                    ->modalSubmitActionLabel('Look up again')
                    ->action(function (SqidEvent $record) {
                        $event = app(VisitorHomes::class)->lookUpAgain($record, SqidClient::fromConfig());
                        $note = Notification::make()->title(SqidEvent::OUTCOMES[$event->outcome] ?? (string) $event->outcome)->body($event->outcome_note);
                        ($event->outcome === SqidEvent::ADDED || $event->outcome === SqidEvent::ALREADY_LISTED ? $note->success() : $note->warning())->send();
                    }),
                Action::make('makeLookalikes')
                    ->label('Make look-alike area')
                    ->icon(Heroicon::OutlinedHomeModern)
                    ->visible(fn (SqidEvent $record) => VisitorLookalikes::eligible($record))
                    ->requiresConfirmation()
                    ->modalHeading('Make a look-alike area around this visitor\'s home')
                    ->modalDescription(fn (SqidEvent $record) => 'Finds up to '.AreaRules::forTenant($record->tenant)->homesPerArea().' look-alike homes within '.AreaRules::forTenant($record->tenant)->radiusM().' m that can be mailed and puts them in a new Target Area, Pending approval. Spends nothing; nothing is mailed until it is approved and a mailing is scheduled.')
                    ->modalSubmitActionLabel('Make area')
                    ->action(function (SqidEvent $record) {
                        $area = app(VisitorLookalikes::class)->create($record->id);
                        if ($area !== null) {
                            Notification::make()->title("Made {$area->name}")->body($area->members()->count().' homes, Pending approval.')->success()->send();

                            return;
                        }
                        Notification::make()->title('No area made')->body(SqidEvent::withoutGlobalScopes()->find($record->id)?->lookalike_note)->warning()->send();
                    }),
                Action::make('findHome')
                    ->label('Find home')
                    ->icon(Heroicon::OutlinedMagnifyingGlass)
                    ->visible(fn (SqidEvent $record) => ! $record->isTestSample() && ! $record->sandbox
                        && in_array($record->outcome, SqidEvent::NO_USABLE_ADDRESS, true) && self::emailsToTry($record) !== [])
                    ->modalHeading('Find this visitor\'s home with Tracerfy')
                    ->modalDescription('Sends one email to Tracerfy\'s email lookup. Tracerfy charges 20 cents when it finds a person and nothing when it doesn\'t. A home in our area goes into this month\'s website-visitors area, Pending approval.')
                    ->modalSubmitActionLabel('Look up')
                    ->schema(fn (SqidEvent $record) => [
                        Select::make('email')->label('Email')->required()
                            ->options(array_combine(self::emailsToTry($record), self::emailsToTry($record)))
                            ->default(self::emailsToTry($record)[0] ?? null)
                            ->helperText('Personal mailboxes are listed first: they are likelier to lead to a home.'),
                    ])
                    ->action(function (SqidEvent $record, array $data) {
                        try {
                            $lookup = app(EmailLookups::class)->run($record, (string) $data['email'], auth()->user());
                        } catch (InvalidArgumentException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }
                        $event = SqidEvent::withoutGlobalScopes()->find($record->id);
                        $title = match ($lookup->status) {
                            SqidEmailLookup::FOUND => 'Found: '.$lookup->summary(),
                            SqidEmailLookup::NOT_FOUND => 'Tracerfy found no one for this email (no charge)',
                            default => 'Lookup failed: '.$lookup->error,
                        };
                        $note = Notification::make()->title($title);
                        if ($lookup->status === SqidEmailLookup::FOUND) {
                            $note->body(SqidEvent::OUTCOMES[$event?->outcome] ?? $event?->outcome)->success();
                        } else {
                            $lookup->status === SqidEmailLookup::FAILED ? $note->danger() : $note->warning();
                        }
                        $note->send();
                    }),
                Action::make('viewRecord')
                    ->label('View record')
                    ->icon(Heroicon::OutlinedEye)
                    ->modalHeading(fn (SqidEvent $record) => $record->type)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(fn (SqidEvent $record) => new HtmlString(
                        '<pre style="white-space:pre-wrap;word-break:break-word;font-size:12px">'
                        .e((string) json_encode(self::record($record), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                        .'</pre>'
                    )),
            ]);
    }

    /**
     * The visitor's emails not yet answered by Tracerfy (found or not found).
     *
     * @return list<string>
     */
    public static function emailsToTry(SqidEvent $event): array
    {
        $answered = $event->emailLookups->whereIn('status', [SqidEmailLookup::FOUND, SqidEmailLookup::NOT_FOUND])->pluck('email')->all();

        return array_values(array_diff($event->emails(), $answered));
    }

    /** @return array<string, mixed> */
    private static function record(SqidEvent $record): array
    {
        $lookups = $record->emailLookups->map(fn (SqidEmailLookup $l) => [
            'email' => $l->email, 'result' => $l->summary(), 'credits_deducted' => $l->credits_deducted,
            'at' => $l->created_at?->timezone((string) config('piu.timezone'))->format('M j, Y g:i A'), 'tracerfy' => $l->response,
        ])->all();
        if ($record->identity === null && $lookups === []) {
            return (array) $record->payload;
        }

        return array_filter(['delivery' => $record->payload, 'identity_lookup' => $record->identity, 'tracerfy_email_lookups' => $lookups ?: null], fn ($v) => $v !== null);
    }

    public static function getPages(): array
    {
        return ['index' => ListSqidEvents::route('/')];
    }
}
