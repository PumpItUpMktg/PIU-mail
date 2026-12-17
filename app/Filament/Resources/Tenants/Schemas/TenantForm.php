<?php

namespace App\Filament\Resources\Tenants\Schemas;

use App\Models\Brand;
use App\Models\Tenant;
use App\Sms\TextIn;
use App\TargetAreas\AreaRules;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Slider;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class TenantForm
{
    public static function configure(Schema $schema): Schema
    {
        $brands = fn (?Tenant $record) => $record
            ? Brand::withoutGlobalScopes()->active()->where('tenant_id', $record->id)->orderBy('name')->pluck('name', 'id')->all()
            : [];

        return $schema
            ->components([
                TextInput::make('name')
                    ->required(),
                TextInput::make('slug')
                    ->required(),
                Section::make('Tracerfy')
                    ->description('Tracerfy API key, used by "Trace owners" and the DNC step of "Check phones" (spends credits only when Office confirms or an automatic Target Area runs). Stored encrypted; never shown again. Leave blank to keep the current key.')
                    ->schema([
                        TextInput::make('tracerfy_api_key')
                            ->label('Tracerfy API key')
                            ->password()
                            ->autocomplete('off')
                            ->placeholder(fn (?Tenant $record) => $record && filled($record->tracerfy_api_key) ? '•••••••• saved' : 'Bearer token from tracerfy.com')
                            ->afterStateHydrated(fn (TextInput $component) => $component->state(null))
                            ->dehydrated(fn (?string $state) => filled($state)),
                    ]),
                Section::make('ZeroBounce')
                    ->description('ZeroBounce API key, used by "Check emails" on Review owner names (spends credits only when Office confirms or an automatic Target Area runs). Stored encrypted; never shown again. Leave blank to keep the current key.')
                    ->schema([
                        TextInput::make('zerobounce_api_key')
                            ->label('ZeroBounce API key')
                            ->password()
                            ->autocomplete('off')
                            ->placeholder(fn (?Tenant $record) => $record && filled($record->zerobounce_api_key) ? '•••••••• saved' : 'API key from zerobounce.net')
                            ->afterStateHydrated(fn (TextInput $component) => $component->state(null))
                            ->dehydrated(fn (?string $state) => filled($state)),
                    ]),
                Section::make('Twilio')
                    ->description('Twilio API key SID and secret (an Account SID and Auth Token also work), used by "Check phones" on Review owner names for line type, line status, caller name and (when turned on below) reassigned number (spends money only when Office confirms or an automatic Target Area runs). Stored encrypted; never shown again. Leave blank to keep the current values.')
                    ->schema([
                        TextInput::make('twilio_api_key')
                            ->label('Twilio API key SID (or Account SID)')
                            ->password()
                            ->autocomplete('off')
                            ->placeholder(fn (?Tenant $record) => $record && filled($record->twilio_api_key) ? '•••••••• saved' : 'SK… or AC…')
                            ->afterStateHydrated(fn (TextInput $component) => $component->state(null))
                            ->dehydrated(fn (?string $state) => filled($state)),
                        TextInput::make('twilio_api_secret')
                            ->label('Twilio API key secret (or Auth Token)')
                            ->password()
                            ->autocomplete('off')
                            ->placeholder(fn (?Tenant $record) => $record && filled($record->twilio_api_secret) ? '•••••••• saved' : 'Secret shown once by Twilio')
                            ->afterStateHydrated(fn (TextInput $component) => $component->state(null))
                            ->dehydrated(fn (?string $state) => filled($state)),
                        Toggle::make('twilio_reassigned')
                            ->label('Check reassigned numbers')
                            ->helperText('Turn on only after Twilio approves Reassigned Number for this account. Runs on phones traced 31 or more days ago, about 2 cents each.'),
                    ]),
                Section::make('Text-in (SMS)')
                    ->description('The toll-free Twilio number printed on postcards. A neighbor who texts the keyword is signed up for texts, gets the confirmation text and is marked ok_to_text = Yes on their Joby lead (a new "Text-in" lead if none has the phone). In Twilio, set the number\'s "A message comes in" webhook to POST '.url('/webhooks/twilio/sms').'. Twilio itself answers STOP and HELP.')
                    ->schema([
                        TextInput::make('sms_number')
                            ->label('Toll-free number')
                            ->placeholder('+18885550123')
                            ->unique(ignoreRecord: true)
                            ->dehydrateStateUsing(fn (?string $state) => filled($state) ? TextIn::e164($state) : null),
                        TextInput::make('sms_sender')
                            ->label('Sender name')
                            ->placeholder('Sump Pump Gurus')
                            ->maxLength(60)
                            ->helperText('Starts every reply, as registered with Twilio. Blank = the company name.'),
                        TextInput::make('sms_keywords')
                            ->label('Keywords')
                            ->placeholder('PUMP')
                            ->maxLength(120)
                            ->helperText('Comma list. The whole text must be the word (any case). Blank = PUMP.'),
                        TextInput::make('sms_forward_email')
                            ->label('Email replies to')
                            ->email()
                            ->helperText('Texts that aren\'t a keyword, STOP or HELP are emailed here.'),
                        TextInput::make('twilio_auth_token')
                            ->label('Twilio Auth Token')
                            ->password()
                            ->autocomplete('off')
                            ->placeholder(fn (?Tenant $record) => $record && filled($record->twilio_auth_token) ? '•••••••• saved' : 'From the Twilio console (checks each text is really from Twilio)')
                            ->helperText('Not needed if the Twilio key above is an Account SID (AC…) with its Auth Token.')
                            ->afterStateHydrated(fn (TextInput $component) => $component->state(null))
                            ->dehydrated(fn (?string $state) => filled($state)),
                    ]),
                Section::make('Target area rules')
                    ->description('One set of rules for this company\'s Target Areas: the ones made from a Joby job, the ones made around a website visitor\'s home, and the starting values of an area made by hand on the map. A change applies to areas made from now on; an existing area keeps the rules it was made with. Nothing is ever mailed by itself.')
                    ->schema([
                        Grid::make(3)->schema([
                            TextInput::make('area_rules.joby_min_paid')
                                ->label('Make an area for a Joby job paid over')
                                ->numeric()->minValue(0)->maxValue(1000000)->prefix('$')->required(),
                            TextInput::make('area_rules.homes_per_area')
                                ->label('Homes per area')
                                ->helperText('The best look-alikes that can be mailed. On the map it is the most homes suggested.')
                                ->numeric()->integer()->minValue(1)->maxValue(500)->required(),
                            TextInput::make('area_rules.frequency_cap_days')
                                ->label('Skip homes this company mailed within')
                                ->numeric()->integer()->minValue(1)->maxValue(730)->suffix('days')->required(),
                        ]),
                        Grid::make(2)->schema([
                            Slider::make('area_rules.radius_m')
                                ->label('Search radius (m)')
                                ->range(50, 5000)->step(50)->tooltips()->required(),
                            Slider::make('area_rules.min_score')
                                ->label('Minimum match score (0 to 100)')
                                ->range(0, 100)->step(1)->tooltips()->required(),
                        ]),
                        Fieldset::make('How alike a home must be')
                            ->schema([
                                ...self::factor('year', 'Year built', TextInput::make('area_rules.year_tolerance')->label('Half marks at')->numeric()->integer()->minValue(1)->maxValue(50)->suffix('years apart')->required()),
                                ...self::factor('lot', 'Lot size', TextInput::make('area_rules.lot_tolerance_pct')->label('Half marks at')->numeric()->integer()->minValue(1)->maxValue(200)->suffix('% apart')->required()),
                                ...self::factor('stories', 'Stories'),
                                ...self::factor('exterior', 'Exterior'),
                                ...self::factor('value', 'Assessed value (same town only)', TextInput::make('area_rules.value_tolerance_pct')->label('Half marks at')->numeric()->integer()->minValue(1)->maxValue(200)->suffix('% apart')->required()),
                                ...self::factor('proximity', 'Distance'),
                                Toggle::make('area_rules.style_bonus')->label('Same style: +5'),
                                Toggle::make('area_rules.dwelling_bonus')->label('Same dwelling type: +3'),
                                Toggle::make('area_rules.owner_occupied_only')->label('Owner-occupied homes only'),
                            ])
                            ->columns(3),
                        Fieldset::make('Owner checks that run by themselves on a Joby job\'s area')
                            ->schema([
                                Toggle::make('area_rules.joby_trace')->label('Trace owners (Tracerfy)'),
                                Toggle::make('area_rules.joby_emails')->label('Check emails (ZeroBounce)'),
                                Toggle::make('area_rules.joby_phones')->label('Check phones (DNC, then Twilio)'),
                            ])
                            ->columns(3),
                        Fieldset::make('Owner checks that run by themselves on a website visitor\'s look-alike area')
                            ->schema([
                                Toggle::make('area_rules.visitor_trace')->label('Trace owners (Tracerfy)'),
                                Toggle::make('area_rules.visitor_emails')->label('Check emails (ZeroBounce)'),
                                Toggle::make('area_rules.visitor_phones')->label('Check phones (DNC, then Twilio)'),
                            ])
                            ->columns(3),
                    ]),
                Section::make('Joby')
                    ->description('Joby API key: reads leads, invoices and settings; "Add to Joby" and text-in also create and update leads. Stored encrypted; never shown again. Leave blank to keep the current key.')
                    ->schema([
                        TextInput::make('joby_api_key')
                            ->label('Joby API key')
                            ->password()
                            ->autocomplete('off')
                            ->placeholder(fn (?Tenant $record) => $record && filled($record->joby_api_key) ? '•••••••• saved' : 'joby_live_…')
                            ->afterStateHydrated(fn (TextInput $component) => $component->state(null))
                            ->dehydrated(fn (?string $state) => filled($state)),
                        Select::make('joby_default_brand_id')
                            ->label('Brand for Joby jobs')
                            ->helperText('Every service type goes to this brand unless a rule below says otherwise.')
                            ->options($brands)
                            ->visible(fn (?Tenant $record) => $record !== null),
                        Repeater::make('joby_brand_rules')
                            ->label('Service type → brand (optional)')
                            ->schema([
                                TextInput::make('job_type')->label('Joby service type (exact)')->required(),
                                Select::make('brand_id')->label('Brand')->options($brands)->required(),
                            ])
                            ->columns(2)
                            ->default([])
                            ->afterStateHydrated(fn (Repeater $component, ?Tenant $record) => $component->state(
                                collect((array) ($record?->joby_brand_map ?? []))->map(fn ($brand, $type) => ['job_type' => $type, 'brand_id' => $brand])->values()->all()
                            ))
                            ->dehydrated(false)
                            ->saveRelationshipsUsing(fn (Tenant $record, ?array $state) => $record->forceFill([
                                'joby_brand_map' => collect($state ?? [])->filter(fn ($r) => filled($r['job_type'] ?? null) && filled($r['brand_id'] ?? null))
                                    ->mapWithKeys(fn ($r) => [trim($r['job_type']) => $r['brand_id']])->all(),
                            ])->save())
                            ->visible(fn (?Tenant $record) => $record !== null),
                        Placeholder::make('joby_status')
                            ->label('Last sync')
                            ->content(fn (?Tenant $record) => $record?->joby_last_error
                                ? 'FAILING: '.$record->joby_last_error
                                : ($record?->joby_last_sync_at?->diffForHumans() ?? 'not yet'))
                            ->visible(fn (?Tenant $record) => $record !== null),
                    ]),
            ]);
    }

    /**
     * One scoring factor: on/off and its weight, plus its tolerance if it has one.
     *
     * @return array<int, mixed>
     */
    private static function factor(string $key, string $label, ?TextInput $tolerance = null): array
    {
        return [
            Toggle::make("area_rules.{$key}_on")
                ->label($label)
                ->rules([fn (Get $get) => function (string $attribute, mixed $value, \Closure $fail) use ($get) {
                    if (collect(AreaRules::FACTORS)->doesntContain(fn (string $f) => (bool) $get("area_rules.{$f}_on"))) {
                        $fail('Turn on at least one way of comparing homes.');
                    }
                }]),
            Slider::make("area_rules.{$key}_weight")
                ->label('Weight')
                ->range(1, AreaRules::MAX_WEIGHT)->step(1)->tooltips()->required(),
            $tolerance ?? Group::make([]),
        ];
    }
}
