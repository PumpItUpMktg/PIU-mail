<?php

namespace App\Filament\Resources\UnmatchedJobyJobs;

use App\Filament\Concerns\SuperAdminOnly;
use App\Filament\Resources\UnmatchedJobyJobs\Pages\ListUnmatchedJobyJobs;
use App\Joby\JobySync;
use App\Models\JobyJob;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * Joby jobs that match no home, with the reason (owner decision 2026-12-15:
 * they stay out of the inbox and automatic Target Areas; fix them here later).
 * Read only; "Check again" looks the home up now.
 */
class UnmatchedJobyJobResource extends Resource
{
    use SuperAdminOnly;

    protected static ?string $model = JobyJob::class;

    protected static ?string $slug = 'unmatched-joby-jobs';

    protected static ?string $navigationLabel = 'Unmatched Joby jobs';

    protected static ?string $modelLabel = 'unmatched Joby job';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static string|UnitEnum|null $navigationGroup = 'Tenancy';

    protected static ?int $navigationSort = 6;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes()->whereNull('parcel_id')->with('tenant');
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
            ->defaultSort('joby_updated_at', 'desc')
            ->columns([
                TextColumn::make('tenant.name')->label('Company')->toggleable(),
                TextColumn::make('lead_number')->label('Job #')->searchable(),
                TextColumn::make('address')->label('Address')->state(fn (JobyJob $j) => $j->oneLineAddress())
                    ->searchable(['address', 'city', 'postal_code'])->wrap(),
                TextColumn::make('status')->toggleable(),
                TextColumn::make('job_type')->label('Service type')->toggleable(),
                TextColumn::make('unmatched_reason')->label('Why no home')->badge()
                    ->formatStateUsing(fn (?string $state) => JobyJob::UNMATCHED_REASONS[$state] ?? $state)
                    ->placeholder('Not checked yet')
                    ->color(fn (?string $state) => match ($state) {
                        JobyJob::STREET_DIFFERS, JobyJob::NUMBER_NOT_FOUND => 'warning',
                        JobyJob::NO_HOMES_IN_ZIP => 'info',
                        default => 'gray',
                    })->wrap(),
                TextColumn::make('match_checked_at')->label('Checked')->since((string) config('piu.timezone'))->placeholder('—')->sortable(),
                TextColumn::make('joby_updated_at')->label('Updated in Joby')->date('M j, Y', (string) config('piu.timezone'))->sortable(),
            ])
            ->filters([
                SelectFilter::make('unmatched_reason')->label('Why no home')->options(JobyJob::UNMATCHED_REASONS),
            ])
            ->recordActions([
                Action::make('checkAgain')
                    ->label('Check again')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->action(function (JobyJob $record) {
                        $found = app(JobySync::class)->rematch($record);
                        $note = Notification::make()->title($found
                            ? 'Home found: the job now counts for Target Areas'
                            : 'Still no home: '.(JobyJob::withoutGlobalScopes()->find($record->id)?->unmatchedLabel() ?? 'no reason'));
                        ($found ? $note->success() : $note->warning())->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListUnmatchedJobyJobs::route('/')];
    }
}
