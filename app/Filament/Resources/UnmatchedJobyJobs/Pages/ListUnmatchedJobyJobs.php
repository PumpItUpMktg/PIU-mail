<?php

namespace App\Filament\Resources\UnmatchedJobyJobs\Pages;

use App\Filament\Resources\UnmatchedJobyJobs\UnmatchedJobyJobResource;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;

class ListUnmatchedJobyJobs extends ListRecords
{
    protected static string $resource = UnmatchedJobyJobResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Cheap: only marks them; the Joby sync (every 10 minutes) looks them up a few at a time.
            Action::make('checkAllAgain')
                ->label('Check all again')
                ->icon(Heroicon::OutlinedArrowPath)
                ->requiresConfirmation()
                ->modalDescription('Every unmatched job is looked up again by the Joby sync, a few each run (every 10 minutes). Use it after loading a county.')
                ->action(function () {
                    $n = DB::table('joby_jobs')->whereNull('parcel_id')->whereNotNull('match_checked_at')->update(['match_checked_at' => null]);
                    Notification::make()->title("{$n} jobs will be checked again")->success()->send();
                }),
        ];
    }
}
