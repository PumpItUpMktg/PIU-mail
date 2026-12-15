<?php

namespace App\Filament\Resources\SmsMessages;

use App\Filament\Concerns\SuperAdminOnly;
use App\Filament\Resources\SmsMessages\Pages\ListSmsMessages;
use App\Models\SmsConsent;
use App\Models\SmsMessage;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** Every text that came in to a company's number, word for word, with what we answered (read only). */
class SmsMessageResource extends Resource
{
    use SuperAdminOnly;

    protected static ?string $model = SmsMessage::class;

    protected static ?string $navigationLabel = 'Texts in';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static string|UnitEnum|null $navigationGroup = 'Tenancy';

    protected static ?int $navigationSort = 5;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes()->with(['tenant', 'consent.parcel']);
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
                TextColumn::make('from_number')->label('From')->searchable(),
                TextColumn::make('kind')->badge()->color(fn (string $state) => match ($state) {
                    SmsMessage::OPT_IN => 'success',
                    SmsMessage::OPT_OUT => 'danger',
                    SmsMessage::REPLY => 'warning',
                    default => 'gray',
                }),
                TextColumn::make('body')->label('Text')->wrap()->limit(160)->searchable(),
                TextColumn::make('reply_body')->label('We answered')->wrap()->limit(80)->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('consent.status')->label('Texts now')
                    ->formatStateUsing(fn (?string $state) => $state === SmsConsent::OPTED_IN ? 'OK to text' : ($state === SmsConsent::OPTED_OUT ? 'Stopped' : '—')),
                TextColumn::make('consent.parcel.site_address')->label('Mailed home')->placeholder('no match'),
                TextColumn::make('consent.joby_error')->label('Joby')
                    ->state(fn (SmsMessage $m) => $m->consent === null ? null : ($m->consent->joby_error ?? ($m->consent->joby_synced_at ? 'Updated' : 'Waiting')))
                    ->wrap(),
            ])
            ->filters([
                SelectFilter::make('kind')->options([SmsMessage::OPT_IN => 'Opt-in', SmsMessage::OPT_OUT => 'Opt-out', SmsMessage::REPLY => 'Reply', SmsMessage::HELP => 'Help']),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListSmsMessages::route('/')];
    }
}
