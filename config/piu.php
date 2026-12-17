<?php

return [
    'parcels' => [
        // NJOGIS "Parcels and MOD-IV Composite" hosted FeatureServer layer.
        'layer_url' => env('NJ_PARCELS_LAYER_URL', 'https://services2.arcgis.com/XVOqAjTOJ5P6ngMu/arcgis/rest/services/Parcels_Composite_NJ_WM/FeatureServer/0'),
        'page_size' => (int) env('NJ_PARCELS_PAGE_SIZE', 2000),
        'http_timeout' => (int) env('NJ_PARCELS_HTTP_TIMEOUT', 120),
        // A page response bigger than this is abandoned mid-download and the
        // page is fetched in smaller pieces (protects the worker's memory).
        'max_response_mb' => (int) env('NJ_PARCELS_MAX_RESPONSE_MB', 16),
        'county_field' => 'COUNTY',

        // PROP_CLASS whitelist for the importer. Empty = import every class
        // (the default: retain everything). Fallback if statewide all-class
        // volume proves impractical: set to "2" (residential only).
        'import_classes' => array_values(array_filter(array_map('trim', explode(',', (string) env('NJ_PARCELS_IMPORT_CLASSES', ''))))),

        // Default app filter: prop_class = 2 and dwell_units <= this.
        'residential_max_dwell' => (int) env('PARCELS_RESIDENTIAL_MAX_DWELL', 1),
    ],

    // Where we work: states whose homes the app shows, searches and mails,
    // and a box around them (Google address suggestions, map clicks).
    // NJ statewide + eastern PA (Pike south, Harrisburg/Cumberland east).
    'service_area' => [
        'states' => ['NJ', 'PA'],
        'box' => ['south' => 38.85, 'west' => -77.75, 'north' => 41.80, 'east' => -73.85],
    ],

    // Business timezone: Target Area names use the month the area was
    // created in New Jersey, not UTC.
    'timezone' => env('PIU_TIMEZONE', 'America/New_York'),

    // Owner-confirmed 2026-11-30: a home gets at most one mailer from the same
    // COMPANY (tenant) within this many days, across ALL of its brands.
    // Overridable per Target Area. Enforced in relay 03.
    'frequency_cap' => [
        'default_days' => (int) env('PIU_FREQUENCY_CAP_DAYS', 90),
        'scope' => 'tenant',
    ],

    // Lookalike-home defaults for a new Target Area (relay 02). Style is a
    // booster only: it is unknown for most homes.
    'lookalike' => [
        'radius_m' => (int) env('PIU_LOOKALIKE_RADIUS_M', 800),
        'year_tolerance' => 5,         // years
        'acreage_tolerance' => 0.30,   // +/- 30 %
        'value_tolerance' => 0.25,     // +/- 25 %, same municipality only
        'min_score' => 60,             // 0-100
        'max_homes' => 250,
        'owner_occupied_only' => false,
    ],

    // Lob (relay 04). One key: LOB_API_KEY (test_... until live). Prices are
    // Lob's Developer-plan list prices for First Class postcards, print +
    // postage included (help.lob.com pricing + AV pricing, checked
    // 2026-11-30); used only for the estimate shown before a mailing.
    'lob' => [
        'key' => env('LOB_API_KEY'),
        // Lob dashboard > Webhooks: the secret Lob signs deliveries with. URL: {APP_URL}/webhooks/lob
        'webhook_secret' => env('LOB_WEBHOOK_SECRET'),
        'mail_type' => 'usps_first_class',
        'prices' => [
            '4x6' => (float) env('LOB_PRICE_4X6', 0.909),
            '6x9' => (float) env('LOB_PRICE_6X9', 1.03),
            '6x11' => (float) env('LOB_PRICE_6X11', 1.29),
        ],
        'verification_price' => (float) env('LOB_PRICE_VERIFICATION', 0.05),
        'free_verifications' => 300, // per month
    ],

    // Joby (relay 05). Each company's key lives encrypted on its tenant
    // (admin > Tenants). JOBY_API_KEY is a temporary fallback for one company.
    'joby' => [
        'base_url' => 'https://api.joby.io/v1',
        'key' => env('JOBY_API_KEY'),
        'fallback_tenant' => env('JOBY_FALLBACK_TENANT', 'pump-it-up-marketing'),
        'done_status' => 'Done',
        'attribution_days' => (int) env('PIU_ATTRIBUTION_DAYS', 180),
        // Jobs with no home are looked up again this many per sync, every this many days.
        'match_recheck' => [
            'per_run' => (int) env('PIU_JOBY_MATCH_RECHECK_PER_RUN', 25),
            'days' => (int) env('PIU_JOBY_MATCH_RECHECK_DAYS', 7),
        ],
        // Mailed neighbors pushed into Joby as LEADS (owner decision 2026-12-12:
        // "Leads, we will follow up"). Needs a key that can create leads. The
        // tags are LEAD custom fields in Joby (keys the owner made 2026-12-12).
        'neighbors' => [
            'source' => env('JOBY_NEIGHBOR_SOURCE', 'Neighbor mailer'),
            'lead_fields' => [
                'neighbor' => env('JOBY_FIELD_NEIGHBOR', 'lead_mailer_neighbor'),   // the mailing's name
                'technician' => env('JOBY_FIELD_TECHNICIAN', 'lead_mailer_tech'),
                'customer' => env('JOBY_FIELD_CUSTOMER', 'lead_mailer_customer'),   // "Name, street, Job 1234"
                'mail_date' => env('JOBY_FIELD_MAIL_DATE', 'lead_mailer_date'),
                'product' => env('JOBY_FIELD_PRODUCT', 'lead_mailer_product'),      // original job's job type
            ],
        ],
    ],

    // Owner names from Tracerfy (owner decision 2026-12-12). A name is printed
    // ("Jane Smith or Current Resident") only when the owner lives at the home
    // and the trace is no older than this.
    'owners' => [
        'name_max_age_days' => (int) env('PIU_OWNER_NAME_MAX_AGE_DAYS', 365),
    ],

    // Tracerfy's API (owner decision 2026-12-12): "Trace owners" on a Target
    // Area sends its homes and saves the results. Each company saves its own key
    // in admin > Tenants; TRACERFY_API_KEY is a fallback for ONE company only.
    // Set TRACERFY_BASE_URL=https://mock.tracerfy.com for practice mode: fake
    // data, no credits, and nothing is saved as an owner name.
    'tracerfy' => [
        'base_url' => env('TRACERFY_BASE_URL', 'https://tracerfy.com'),
        'key' => env('TRACERFY_API_KEY'),
        'fallback_tenant' => env('TRACERFY_FALLBACK_TENANT', env('JOBY_FALLBACK_TENANT', 'pump-it-up-marketing')),
        'trace_type' => env('TRACERFY_TRACE_TYPE', 'advanced'),   // normal = 1 credit, advanced = 2, per home
        'credits_per_home' => ['normal' => 1, 'advanced' => 2],
        'poll_seconds' => (int) env('TRACERFY_POLL_SECONDS', 60),
        'max_wait_hours' => (int) env('TRACERFY_MAX_WAIT_HOURS', 6),
        // "Find home" on a website visitor (owner decision 2026-12-17): one
        // email to Tracerfy's instant reverse email append, which Tracerfy runs
        // on FastAppend's server (20 cents a hit, misses free, per Tracerfy's
        // page). Uses the company's Tracerfy key unless this key is set.
        'email_lookup_url' => env('TRACERFY_EMAIL_LOOKUP_URL', 'https://app.fastappend.com/v1/api/reverse-email-append/lookup/'),
        'email_lookup_key' => env('TRACERFY_EMAIL_LOOKUP_KEY'),
    ],

    // ZeroBounce email checks (owner decision 2026-12-12): "Check emails" on the
    // owner review page validates each kept email (1 credit each, unknown free;
    // recent-use data costs extra) and adds when the inbox was last used. Each
    // company saves its key in admin > Tenants; ZEROBOUNCE_API_KEY is a fallback
    // for ONE company only. An email checked within recheck_days isn't resent.
    // Auto Target Areas (owner decision 2026-12-12): every finished Joby job
    // with more than min_paid paid (all job types for now) gets a Target Area
    // of up to max_homes mailable look-alikes in Pending approval, then
    // Tracerfy and ZeroBounce run on it. Nothing is ever mailed by itself.
    'auto_areas' => [
        'min_paid' => (float) env('PIU_AUTO_AREA_MIN_PAID', 750),
        'max_homes' => (int) env('PIU_AUTO_AREA_MAX_HOMES', 50),
        'search_homes' => 200,   // look-alikes searched before keeping the best mailable ones
        'check_days' => 30,      // keep checking an unpaid finished job's money this long
        'recheck_hours' => 6,
        'per_run' => 50,         // jobs whose money is checked per Joby sync
        'wait_minutes' => 5,     // between looks while a trace runs or waits its turn
        'max_wait_hours' => 12,
    ],

    'zerobounce' => [
        'base_url' => env('ZEROBOUNCE_BASE_URL', 'https://api.zerobounce.net'),
        'key' => env('ZEROBOUNCE_API_KEY'),
        'fallback_tenant' => env('ZEROBOUNCE_FALLBACK_TENANT', env('JOBY_FALLBACK_TENANT', 'pump-it-up-marketing')),
        'activity_data' => (bool) env('ZEROBOUNCE_ACTIVITY_DATA', true),
        'batch_size' => 100,
        'recheck_days' => (int) env('ZEROBOUNCE_RECHECK_DAYS', 90),
    ],

    // "Check phones" (owner decision 2026-12-15): Tracerfy's DNC scrub first
    // (1 credit = 2 cents per phone; federal + state DNC and known litigators),
    // then Twilio Lookup on the clean numbers only: line type (0.8 cents) and,
    // for mobiles, line status (0.7 cents). Each company's Twilio API key SID +
    // secret (or Account SID + Auth Token) is saved in admin > Tenants;
    // TWILIO_API_KEY/SECRET only for TWILIO_FALLBACK_TENANT.
    'phone_checks' => [
        'twilio_base_url' => env('TWILIO_LOOKUP_BASE_URL', 'https://lookups.twilio.com'),
        'twilio_key' => env('TWILIO_API_KEY'),
        'twilio_secret' => env('TWILIO_API_SECRET'),
        'fallback_tenant' => env('TWILIO_FALLBACK_TENANT', env('JOBY_FALLBACK_TENANT', 'pump-it-up-marketing')),
        'dnc_recheck_days' => (int) env('PIU_DNC_RECHECK_DAYS', 31),     // DNC lists change; FTC rule is 31 days
        'recheck_days' => (int) env('PIU_PHONE_RECHECK_DAYS', 90),       // line type, status and caller name
        // Reassigned Number (FCC database, updated monthly): only once the trace is this old, and at most this often.
        'reassigned_after_days' => (int) env('PIU_REASSIGNED_AFTER_DAYS', 31),
        'reassigned_recheck_days' => (int) env('PIU_REASSIGNED_RECHECK_DAYS', 31),
        // TWILIO_REASSIGNED=true turns Reassigned Number on for the fallback tenant (others use the admin switch).
        'reassigned' => (bool) env('TWILIO_REASSIGNED', false),
        'cost_cents' => ['dnc' => 2.0, 'line' => 0.8, 'status' => 0.7, 'name' => 1.0, 'reassigned' => 2.0],  // for the confirm box only
        'wait_seconds' => 60,      // between looks at Tracerfy's DNC queue
        'max_wait_hours' => 6,     // then the run stops with a note (the DNC list is never resent)
    ],

    // SQID website visitor identification, part 1 (owner decision 2026-12-16).
    // SQID posts each identified visitor to POST /webhooks/sqid with HTTP
    // Basic auth (its only check): set the same username and password on the
    // SQID endpoint and here. Deliveries are kept as sent for SQID_TENANT.
    'sqid' => [
        'webhook_username' => env('SQID_WEBHOOK_USERNAME'),
        'webhook_password' => env('SQID_WEBHOOK_PASSWORD'),
        'tenant' => env('SQID_TENANT', env('JOBY_FALLBACK_TENANT', 'pump-it-up-marketing')),
        'max_body_kb' => (int) env('SQID_MAX_BODY_KB', 512),
        // Part 2: look up a visitor's full record (home address, mobile) with
        // the site's SDK key (SQID console > SDKs), not the account key.
        // Unset = use only what the webhook itself carries.
        'sdk_key' => env('SQID_SDK_KEY'),
        'api_url' => env('SQID_API_URL', 'https://app.asksquid.ai/api/v1'),
        // Brand for the website-visitors Target Areas (slug). Unset = the
        // company's Joby default brand, else its only active brand.
        'brand' => env('SQID_BRAND'),
    ],

    // Text-in opt-in (owner decision 2026-12-15): a neighbor texts PUMP to the
    // company's toll-free Twilio number printed on the postcard. Twilio calls
    // POST /webhooks/twilio/sms; the number, sender name, keywords, reply email
    // and Auth Token are set per company in admin > Tenants. TWILIO_AUTH_TOKEN
    // only for TWILIO_FALLBACK_TENANT. Twilio itself answers STOP and HELP.
    'sms' => [
        'auth_token' => env('TWILIO_AUTH_TOKEN'),
        // The exact URL set in Twilio, if the app sees another one behind its proxy.
        'webhook_url' => env('TWILIO_SMS_WEBHOOK_URL'),
        'keywords' => ['PUMP'],
        // Sent once to each phone that texts a keyword. :sender is the admin sender name.
        'confirmation' => env('PIU_SMS_CONFIRMATION', ':sender: You\'re signed up for texts about pump care and offers. Msg frequency varies. Msg & data rates may apply. Reply HELP for help, STOP to cancel.'),
        // Words that stop texts. Twilio's own list (blocked at Twilio too), plus START words that undo it.
        'stop_words' => ['STOP', 'STOPALL', 'UNSUBSCRIBE', 'CANCEL', 'END', 'QUIT', 'REVOKE', 'OPTOUT'],
        'start_words' => ['START', 'UNSTOP', 'YES'],
        'help_words' => ['HELP', 'INFO'],
        // Other wording that asks to stop (FCC 2025: any reasonable way counts). Counts as an opt-out.
        'stop_phrases' => ['stop texting', 'stop sending', 'stop messaging', 'stop contacting', "don't text", 'dont text', 'do not text',
            'no more texts', 'remove me', 'take me off', 'unsubscribe', 'opt out', 'leave me alone', 'wrong number'],
        'joby' => [
            'source' => env('JOBY_TEXTIN_SOURCE', 'Text-in'),
            'field' => env('JOBY_FIELD_OK_TO_TEXT', 'ok_to_text'),   // LEAD custom field the owner makes in Joby
            'yes' => 'Yes',
            'no' => 'No',
        ],
    ],

    // Where the create map opens. All map imagery is Google (services.google_maps).
    'map' => [
        'center' => [(float) env('PIU_MAP_CENTER_LAT', 40.86), (float) env('PIU_MAP_CENTER_LNG', -74.48)],
    ],

    'zcta' => [
        'layer_url' => env('ZCTA_LAYER_URL', 'https://tigerweb.geo.census.gov/arcgis/rest/services/TIGERweb/PUMA_TAD_TAZ_UGA_ZCTA/MapServer/1'),
        'page_size' => 200,
        // Two-digit ZIP prefixes to load: NJ 07/08, PA 15-19.
        'prefixes' => ['07', '08', '15', '16', '17', '18', '19'],
    ],

    // All 21 NJ counties: name (uppercase, no "County") => state+county FIPS.
    'nj_counties' => [
        'ATLANTIC' => '34001', 'BERGEN' => '34003', 'BURLINGTON' => '34005',
        'CAMDEN' => '34007', 'CAPE MAY' => '34009', 'CUMBERLAND' => '34011',
        'ESSEX' => '34013', 'GLOUCESTER' => '34015', 'HUDSON' => '34017',
        'HUNTERDON' => '34019', 'MERCER' => '34021', 'MIDDLESEX' => '34023',
        'MONMOUTH' => '34025', 'MORRIS' => '34027', 'OCEAN' => '34029',
        'PASSAIC' => '34031', 'SALEM' => '34033', 'SOMERSET' => '34035',
        'SUSSEX' => '34037', 'UNION' => '34039', 'WARREN' => '34041',
    ],
];
