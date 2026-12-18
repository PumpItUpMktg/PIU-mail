# CLAUDE.md

Guidance for Claude Code (and humans) working in this repository.

## What PIU-mail is

A standalone, multi-tenant SaaS for home-service contractors. It finds
lookalike "cookie-cutter" homes near a job, groups them into a named **Target
Area**, and sends "Current Resident" postcards through Lob. First tenant: Pump
It Up Marketing (brand Sump Pump Gurus first). v1 was **New Jersey only**, on
free state parcel data; **eastern Pennsylvania** was added 2026-12-03 (see below).

Relay plan: 01 foundation + NJ parcel import (**done**, see `docs/relay-01-closeout.md`) · 02 map + Target Areas ·
03 suppression + approval · 04 Lob sending + tracking · 05 Joby connector + attribution (built).

## Owner's working rule (2026-11-30)

**Keep the system as simple as possible.** If something costs a few dollars
more but makes the system better or simpler, the owner prefers it. **Never
decide on cost alone: show the costs (with sources) and let the owner
decide.** One provider beats a patchwork (e.g. all maps are Google).

## Parked follow-ups

The owner's parked items (e.g. **rotate the Joby API key** into admin > Tenants
and remove `JOBY_API_KEY`) are in `docs/follow-ups.md`. Mention them when
relevant; remove an item when done.

## Locked product decisions

- **Mail addressing:** "Current Resident" + street address, or "Jane Smith or
  Current Resident" when we hold a fresh owner name (see Owner names below).
  **Owner decision 2026-12-12 replaced the old "no names ever" rule:** owner
  names, phones and emails traced in Tracerfy are kept in `home_owners` (never
  on `parcels`) and pushed into Joby, where the team works them. Names still
  never come from the parcel data (NJ removed them under Daniel's Law). Joby
  client names are never stored: they are compared in memory for the owner
  check only. The field tech's first name exception (2026-12-01) stands.
- **Scope:** New Jersey (NJOGIS statewide *Parcels and MOD-IV Composite*) +
  eastern Pennsylvania (free county data, nine counties; see below).
- **Tenancy: tenant = company, brands underneath.** `tenants` (the company) →
  `brands` (tenant-scoped). Target Areas and mailings (later relays) belong to
  a tenant and **carry a `brand_id`**. Users belong to a tenant (except Super
  Admins, who have none) and see all brands in their tenant.
- **Brands hidden for now (owner decision 2026-12-02: "just use Sump Pump
  Gurus").** Brands stay in the model, but `brands.archived_at` archives one:
  it leaves every picker (`Brand::active()`), saving with it is refused, and a
  Joby rule pointing at it falls back to the default brand. The app shows
  brands at all only when a company in view has more than one active brand
  (`Brand::showInApp()` → shared prop `auth.showBrands`; pickers also hide
  with a single option). PIU's Trusted Mold Testing + ClearScale Water are
  archived (migration `2026_12_02_000002`); restore in /admin > Brands.
- **Roles** (`App\Enums\Role`):
  - `super_admin` — PIU staff, all tenants, no tenant of their own.
  - `office` — Office/Marketing within a tenant: approves Target Areas and sends.
  - `tech` — creates Target Areas and enters field notes; **cannot approve or send**.
- **Frequency cap (owner-confirmed 2026-11-30):** 90 days per address,
  enforced **per tenant across all brands** (a home never gets two of the same
  company's mailers in the window). Overridable per Target Area
  (`target_areas.frequency_cap_days`, null = `PIU_FREQUENCY_CAP_DAYS`).
  Enforced in relay 03 (`App\Mailing\Eligibility`).
- **Target Area seeds:** a manually entered address ("Field find") or a Joby
  job (connector in relay 05).
- **Naming** (built in relay 02):
  - Target Area: `{SUBDIVISION}-{COUNTY}-{YYMM}-{SEQ}`, e.g. `HERITAGEHILLS-MORRIS-2611-01`.
  - Each mailing appends `-S{n}`.
  - **Confirmed:** subdivision is tech-entered; Office can edit it (the name
    follows: same county + month, next free SEQ).
  - **Confirmed 2026-11-30** (`App\TargetAreas\NameGenerator`): no
    subdivision → the seed's main street name (`12 N Main St` → `MAIN`,
    `3 North St` → `NORTH`); YYMM = month created, in New Jersey time;
    SEQ is per tenant and increments only when the same subdivision + county +
    month already exists (soft-deleted areas count, so a name is never
    reused); county = full uppercase name without "County", spaces removed
    (`CAPEMAY`).
- **Data retention:** keep **every** non-owner attribute the source provides.
  Owner identity fields are excluded (below).

## Parcel data rules (hard)

- **Owner fields are never persisted anywhere** — not in columns,
  `source_attributes`, logs, import reports, or queued/failed job payloads:
  `OWNER_NAME`, `ST_ADDRESS`, `CITY_STATE`, `ZIP_CODE`, `ZIP5`, `ZIP_PLUS4`
  (`App\Parcels\OwnerFields`). They are read in memory only, inside
  `ParcelMapper::map()`, to compute `owner_occupied`, then stripped. Page jobs
  carry only `(report id, county, offset)` and fetch rows inside `handle()`.
  Source HTTP errors never include the response body. Tests enforce all of this.
- **Parcels are global reference data**, not tenant-scoped.
- Typed columns for queried fields + the full non-owner record in
  `source_attributes jsonb`, so fields can be promoted later without re-importing.
- **Upsert key:** `pcl_guid` when present, else `(pams_pin, county,
  site_address)`. `pams_pin` is NOT unique in the source. Re-imports update
  rows in place: **parcel IDs are stable** (Target Areas reference them).
- **All property classes are imported**; every app query / default view uses
  `Parcel::residential()` (`prop_class = 2`, `dwell_units <=
  PARCELS_RESIDENTIAL_MAX_DWELL`, default 1). Fallback if statewide volume is
  impractical: `NJ_PARCELS_IMPORT_CLASSES=2`.
- **Assessed values (`land_val`, `imprvt_val`, `net_value`) are only
  comparable within a single municipality** — NJ towns reassess in different
  years. The UI must never compare them across municipalities.
- **Site ZIP** comes from a spatial join of the parcel centroid to Census ZCTA
  polygons (`zctas`), because MOD-IV ZIP/city fields are the *owner's mailing*
  address. Postal city comes from Lob verification (relay 04).
- `deed_date` source is **YYMMDD** (reverse of MOD-IV's usual order); century
  pivot = most recent date not in the future.
- `yr_constr` is null for 0 or anything outside 1700..current year.
- `BLDG_DESC` is decoded by `BldgDescDecoder` (`{stories}S{exterior}{style}{garage}`).
  Real assessor data is loose (`1SF`, `2SF G2`, `2SF-L-2AG`, `1S F G1`), so
  separators are tolerated and style/garage are optional; stories + exterior
  are required. **Never guess**: only documented codes decode. Garages:
  `{n}AG`/`{n}UG`/`AG`/`UG`, plus **owner-confirmed `G{n}` = n-car garage and
  `G` = a garage, attachment unknown** (`garage_type = unknown`). `G1X`, `2CG`,
  `2BG`, `OB`, `POOL`, `COL` etc. stay undecoded (counted as `unknownTokens`),
  and `bldg_desc_raw` is always kept. After changing the decoder run `piu:redecode-bldg-desc` (no
  re-import). `BLDG_CLASS` stays raw (no official decode table located).
- **Owner-approved decoder extensions (2026-11-27):** (A) plain-word styles
  (`COLONIAL`, `RANCH`, `SPLIT LEVEL`, `CAPE COD`, ... see `STYLE_WORDS`; non-spec
  styles get 2-letter codes in `EXTRA_STYLES`); (B) reversed codes
  `{exterior}{stories}S` in their strict form only (`F2S`, `B2S`, `F1S`; not
  `F1G1S`/`F1SFG1`); (C) `parcels.dwelling_type` (`DwellingType`) from words
  like `SFD`, `1 FAMILY`, `TOWNHOUSE`, `CONDO` (never for OFFICE/COMMON...).
  Single-letter style codes only count inside a building code. Still
  undecoded on purpose: `1 F`, `2 F`, `1F`, `F`, `BH`, `TH`, `COL`, `FR HSE`.
- **Style is usually absent in Morris** (most homes are just `1SF`/`2SF`), so
  lookalike matching (relay 02) must not depend on style alone.
- `centroid` and `site_zip` are set by the `parcels_set_derived` trigger as a
  row is written. Never add follow-up `UPDATE parcels` passes: each one leaves
  a dead copy of every row (Morris measured 744 MB bloated vs 359 MB compact).
- `PCL_PBDATE` / `PCLLASTUPD` before 1900 are junk in the source (years like
  0144, 1899-12-30) and are stored as null.

## Live source facts (probed 2026-11-04)

- Layer `Parcels_Composite_NJ_WM/FeatureServer/0` (`Cad_parcel_mod4`),
  maxRecordCount 2000, objectIdField `OBJECTID`. Every expected field is
  present; extras: `OBJECTID`, `SHAPE__AREA`, `SHAPE__LENGTH`.
- `OWNER_NAME` is empty for every parcel (Daniel's Law). `ST_ADDRESS` is
  ~100% populated, so `owner_occupied` works (Morris: 137,246 true / 40,281
  false / 6 null).
- 3,481,240 parcels statewide; **403,260 have a blank `COUNTY` and none of
  them are class 2**, so the per-county import skipping them loses no homes.
- Each county has a single `PCL_PBDATE` (Union oldest: 2023-10-03).
- Morris: 177,533 parcels (152,289 class 2), 359 MB compact (~2.1 KB/row,
  geometry ~300 B, `source_attributes` ~960 B).
- **Statewide, all 21 counties loaded (2026-11-27):** 3,077,980 parcels (=
  NJOGIS total with a county), **2,542,604 class 2**, 5.92 GB, 258 without a
  ZIP, 0 degraded outlines. Details: `docs/relay-01-closeout.md`.
- **Decode gap:** residential stories+exterior 60.5%, **style 13%**. Many
  counties write plain words (`COLONIAL`, `RANCH`, `CAPE COD`, `SFD`, `CONDO`)
  or reversed codes (`F2S`, `B2S`); A/B/C above (approved 2026-11-27) cover the
  common ones. **Relay 02 lookalike matching must not
  depend on style**: use year built, lot size, stories/exterior, value
  within the municipality, proximity; style only as a booster.

## Target Areas (relay 02)

Backend in `app/TargetAreas/`; plan and status in `docs/relay-02-plan.md`.

- `target_areas` (tenant-owned, `BelongsToTenant`, soft deletes, carries
  `brand_id`, `seed_point` PostGIS point) and `target_area_parcels` (homes in
  the area: `score`, `distance_m`, `source` suggested|manual, `included`).
- `SeedResolver`: seed parcel from a parcel id, a map click (the home under
  the point, else the nearest home within 30 m) or a typed address (needs a
  ZIP or town; matched with `StreetNormalizer::key`).
- `LookalikeFinder` scores homes 0-100 within the radius (defaults in
  `config/piu.php` `lookalike`): year 30, lot 20, stories 15, exterior 10,
  value 15 (**same municipality only**), proximity 10. A tolerance scores half
  marks; twice it scores zero. Missing data drops a factor, but the
  denominator never falls below 60 (a home with no data can't win on
  proximity). Style (+5) and dwelling type (+3) are boosters only.
- `TargetAreaBuilder` creates a draft (name + seed + criteria + suggested
  homes) in one transaction and retries the next SEQ on a name clash.
- `TargetAreaPolicy`: tech creates and edits own drafts; office also edits the
  subdivision, approves (relay 03) and deletes drafts; super admin everything.
- **App** (Inertia, session login at `/login`, every route behind `auth`):
  `/` is the **Dashboard** (`DashboardController`, landing page after login,
  owner decision 2026-12-02): Office sees jobs ready to target, areas awaiting
  approval, drafts, scheduled mailings, postcards sent (30 d), leads + paid from
  postcards (90 d); a tech sees only their own jobs/areas plus drafts Office
  sent back (with the reason). `/?joby=` redirects to `/new?joby=`. Super
  admins get an **Administration** link (top right) to `/admin`.
  `/new` is the create map (pick a home by click / address / GPS, live
  lookalike preview with sliders, click homes to remove/add, save draft);
  `/target-areas` list; `/target-areas/{id}` detail (map, homes, rename for
  Office, notes, delete, CSV of "Current Resident" + address). Map JSON lives
  under `/api/*` (session auth, throttled): `parcels?bbox=` (residential
  outlines, max ~2.5 km viewport, 4,000 homes), `parcels/at`, `parcels/search`,
  `lookalikes` (preview, writes nothing). **Match groups** (`MatchGroups` in
  `Map.tsx`, on the create map and an editable area's detail page): Strong 85+
  / Good 70-84 / Weaker <70 / Won't be mailed / Added, each with All / None;
  the detail page sends `POST /target-areas/{id}/homes` with `parcel_ids[]`
  (changes only homes already in the area). Target Areas are looked up with
  `findOrFail` inside controllers (after the tenant is resolved), so another
  company's area is a 404.
- **All maps are Google** (owner decision 2026-11-30; no other map provider).
  `App\Maps\GoogleMaps`, one key `GOOGLE_MAPS_API_KEY`:
  - Map Tiles API: "Map" = `roadmap`, "Satellite" = hybrid (`satellite` +
    `layerRoadmap`). One session token per type, shared by all users, cached
    until a day before expiry (2 weeks); a refused type backs off 10 min.
    MapLibre draws them as raster layers on a blank built-in style (no
    third-party style). With no key / Google down: plain background + notice;
    homes still work. Google's copyright line (viewport endpoint) is always shown.
  - Places API (New) address autocomplete, proxied by our server
    (`/api/places/suggest`, `/api/places/pick`), New Jersey rectangle only.
    One search = one billing session (UUID from the browser, renewed after
    each pick); it ends with one Place Details Essentials call (field mask
    `location,formattedAddress`), which makes the suggestions free. Google's
    point is used once to find OUR parcel (`SeedResolver::fromPoint`, 60 m)
    and is never stored (Google's terms). Places results may only be shown on
    a Google map, which is why every map is Google. The assessor-record search
    stays as a fallback.
  - The key is in browser tile URLs: restrict it to Map Tiles API + Places API
    (New) and the app's website. Server calls send `Referer: APP_URL` so a
    website-restricted key works. Never log the key (it is in Google's URLs).
- **Map element:** needs an inline `position:absolute` style: `maplibre-gl.css`
  sets `position:relative` on it and a Tailwind class loses, collapsing the map to 0 px.
- **Ops:** the Laravel Cloud scheduler must be on; `piu:scheduler-heartbeat`
  runs every 15 min and `piu:status` reports it.

## Approval, suppression, frequency cap (relay 03)

Plan and assumptions in `docs/relay-03-plan.md`.

- **Approval** (`App\TargetAreas\Approval`): Draft → submit (creator or
  Office) → Pending → Office approves (frozen) or sends back with a required
  reason (→ Draft); Office may approve a draft directly; Approved → archive.
  Every change (and create / rename) is logged in `target_area_events`
  (`TargetAreaLog`). Routes: `POST /target-areas/{id}/{submit|approve|send-back|archive}`.
  Tech edits own drafts only; pending areas are Office-only; approved = frozen.
- **Suppression** (`suppressions`, `App\Suppression\SuppressionList`, page
  `/suppressions`): per company, all brands unless `brand_id` is set; reason
  enum `SuppressionReason`; optional `expires_on`; soft-deleted on removal.
  Anyone adds (incl. CSV `address,zip[,reason,note]`), only Office removes.
  Matches a home by `parcel_id` OR `address_key` (= `StreetNormalizer::key`
  + `|` + ZIP). A typed address is matched to a parcel by ZIP, then (postal
  ZIP ≠ ZCTA near boundaries) by parcels within 2 km of that ZIP's area.
- **Frequency cap** (`App\Mailing\Eligibility`): a home is blocked when the
  company (ANY brand) has a non-cancelled `mailing_recipients` row within cap
  days before or after the mail date (the area's cap, default 90). Suppression
  wins when both apply. Relay 04 must send only to `eligible` homes.
- `mailings` (`{AREA}-S{n}`) + `mailing_recipients` (tenant + mail_date
  denormalized for the cap lookup) exist now; relay 04 creates and sends them.
- Detail page shows eligible / suppressed / recently-mailed counts, per-home
  status, history and the allowed actions; the map preview colours blocked
  homes violet; the CSV has `status` + `status_detail`.

## Sending through Lob (relay 04)

Plan, prices and decisions in `docs/relay-04-plan.md`.

- **Owner decisions (2026-12-01):** sizes 4x6 / 6x9 / 6x11 chosen per mailing
  (via the design); **USPS First Class only**; Lob **Developer** plan ($0/mo,
  revisit with volume); **every address checked with Lob before every
  mailing**. One key `LOB_API_KEY` (`test_` = rendered, never printed/mailed/
  billed; `live_` = real). Prices for the estimate: `config/piu.php` `lob.prices`.
- `App\Lob\LobClient`: Basic auth (key as username), `Idempotency-Key` per
  recipient on postcard create, the key never in logs/errors (`LobException`
  carries Lob's message + status; `transient` = retry).
- `postcard_designs` (page `/designs`, Office manages): brand + size + front +
  back, each a Lob template ID `tmpl_…` or an https PDF/image URL. Return
  address lives in the artwork (Lob doesn't need one for postcards).
- **Starter design** (`kind = starter`, fields in `postcard_designs.starter`):
  `App\Postcards\StarterDesign` renders print-ready HTML for Lob from the brand
  (name, colour, return address) + headline / offer / back text / CTA / phone /
  website / optional https photo, at the size with 1/8" bleed (4x6 6.25x4.25,
  6x9 9.25x6.25, 6x11 11.25x6.25 in). Back: content on the left; the right
  3.6" (4x6) / 4.6" (6x9, 6x11) stays blank for Lob's address block + postage
  (a generous margin, not Lob's exact spec: confirm with a test proof). All
  text HTML-escaped; Helvetica/Arial; under Lob's 10,000-char HTML limit at
  max field lengths. `{street}` → Lob merge variable `{{street}}`, sent per
  home as `merge_variables.street` (site street without house number, title
  case). Live preview on /designs (`/designs/preview`, `/designs/{id}/preview`).
- `App\Mailing\MailingPlanner`: Office, approved area, brand's active design,
  mail date today..+60 days. Shows the cost first (`estimate`). Creating a
  mailing (`{AREA}-S{n}`, area row locked) **books** the homes eligible on the
  mail date into `mailing_recipients` (status `pending`), so the cap blocks
  double-booking at once. Cancel only before it goes to Lob.
- Lob's Developer plan **can't schedule** (`send_date`), so the app holds a
  mailing; `piu:dispatch-mailings` (hourly) or creation-for-today dispatches
  `SendMailing` → one `SendPostcard` per home (recipient id only): Lob US
  verification → live: undeliverable = not mailed, else Lob's standardized
  address + postal city + ZIP+4; test mode: simulated answers never block, our
  own address is used → create postcard ("Current Resident", First Class,
  `use_type: marketing`). Transient Lob errors retry (30s..30min), others mark
  the home `failed` with Lob's message. Mailing ends `sent` when nothing is pending.
- Recipient statuses: pending / submitted / undeliverable / failed /
  cancelled; **undeliverable, failed and cancelled don't count toward the cap**.
- `php artisan piu:check-lob [--proof=DESIGN_ID]`: key + mode, an address
  check, every design's Lob templates; `--proof` renders a test-mode postcard
  and prints Lob's preview link (refused with a live key).
- **Tracking (part 2):** `POST /webhooks/lob` (no login, CSRF-exempt,
  throttled). Lob signs it: `Lob-Signature` = hex HMAC-SHA256 of
  `"{Lob-Signature-Timestamp}.{raw body}"` with `LOB_WEBHOOK_SECRET`; refused
  if unsigned, wrong, or > 5 min old; 503 when the secret isn't set.
  `App\Lob\LobTracking` applies each Lob event once (`lob_events.event_id`
  unique) to the recipient with that `lob_postcard_id`: `tracking_status` moves
  forward only through mailed → in_transit → in_local_area →
  processed_for_delivery → re-routed; `returned_to_sender` always wins and
  **adds the home to the company's do-not-mail list for 365 days** (reason
  returned mail, source `lob`). Mailing page shows tracking counts + per home;
  `piu:check-lob` / `piu:status` show the webhook URL and the last event.
- Not built: cancelling a postcard inside Lob's own cancellation window.

## Owner names (Tracerfy) and neighbor leads in Joby (2026-12-12)

- **Flow:** Target Area > Owner names > "Download for Tracerfy" (CSV:
  `piu_parcel_id,address,city,state,zip`; included homes minus do-not-mail and
  county-off, plus the seed home so the owner check has a name). Office runs the
  trace on tracerfy.com (Advanced = 2 credits a lead), then uploads the results
  file. Or "Trace owners" does it through the API (next bullet).
  `App\Owners\TracerfyCsv::import` matches by `piu_parcel_id` only, accepts
  only that area's homes, keeps names, mailing address, phones (10 digits,
  deduped) and emails; a row with no name keeps what we had.
- **Trace owners (Tracerfy API, owner decision 2026-12-12):** `App\Owners\TracerfyTraces`.
  The panel shows homes to send (the download's homes minus homes with an owner
  name younger than 365 days), est. credits and the Tracerfy balance; Office
  presses Confirm with that count, else nothing happens. `SubmitTracerfyTrace`
  POSTs `/v1/api/trace/` (SPENDS CREDITS; `trace_type` `TRACERFY_TRACE_TYPE`,
  default advanced; never retried), `PollTracerfyTrace` reads `/v1/api/queues/`
  every `TRACERFY_POLL_SECONDS` (60) up to `TRACERFY_MAX_WAIT_HOURS` (6), then
  downloads the results CSV (no key sent to the CDN link), puts back
  `piu_parcel_id` by street + ZIP if Tracerfy dropped it, and imports like an
  upload. One active trace per company (`tracerfy_traces`). Key: per company in
  admin > Tenants (encrypted); `TRACERFY_API_KEY` only for
  `TRACERFY_FALLBACK_TENANT`. `TRACERFY_BASE_URL=https://mock.tracerfy.com` is
  practice mode: fake data, no credits, results counted but never saved.
  MUNI-coded towns are sent with their ZIP and a warning. Tracerfy's docs don't
  say misses are free; `credits_deducted` is recorded per run.
  The CSV is written by header key (`TracerfyCsv::toCsv`): rows read back from
  jsonb come with their keys re-sorted, so never write them by position. The
  file is named after the area. Job #286106 (AMY-MERCER-2612-01, 59 homes, 0
  matched) charged 0 credits, so misses look free on Advanced.
- **Review (owner decision 2026-12-12):** `home_owners.review_status` pending |
  approved | rejected. Every import (upload or trace) sets pending, re-traces
  too. Target Area > Owner names > "Review owner names"
  (`OwnerReviewController`, `/target-areas/{id}/owners`) lists the area's homes
  with owner, owner-occupied (`livesAt`), phone/email counts; owner-occupied
  pending names start ticked, the rest unticked. Saving approves the ticked and
  sets the area's other named homes aside. Only approved names go on postcards
  (`addresseeFor`) and into Joby (`NeighborPush`, counted as `not_approved`).
  Names saved before this change start as pending.
- **Corrections (owner decision 2026-12-12):** Edit on the review page
  (`PATCH /target-areas/{id}/owners/{parcelId}`) fixes the name, keeps/drops/adds
  phones and emails (`home_owners.dropped`), and picks `joby_phone` /
  `joby_email`. `HomeOwner::jobyPhone()` = chosen, else first kept mobile, else
  Tracerfy's primary, else first kept; `jobyEmail()` = chosen, else first kept.
  Joby gets one of each; the other kept ones go in the lead's `notes_internal`.
- **Second owner + second phone (2026-12-12, owner picks):** Tracerfy returns one
  name per home, so a spouse is typed on Edit (`second_first_name`,
  `second_last_name`; blank last = same last name). `displayName()`: "John &
  Jane Smith" / "John Smith & Jane Doe". Postcard uses it when "... or Current
  Resident" fits 40 chars, else the first owner alone. Joby lead name =
  `nameParts()` ("John & Jane" + "Smith"; "John Smith & Jane" + "Doe").
  Joby lead takes `phone`, `second_phone` and one `email` (no contacts
  endpoint): `jobyPhone2()` = chosen `joby_phone_2` (kept, not the first), else
  next kept mobile, else next kept. `NameCheck` counts either owner.
  A re-trace of an edited home (`edited_at`) keeps the name and choices and
  only adds new numbers/emails, not chosen.
- **Email check (ZeroBounce, owner picks 2026-12-12):** "Check emails" on Review
  owner names (Office, approved area) sends the kept emails of the area's named
  homes not checked in `ZEROBOUNCE_RECHECK_DAYS` (90) to ZeroBounce
  (`App\Owners\EmailChecks`, job `CheckOwnerEmails`, tries 1, batches of 100,
  recent-use data on). Only the confirm press spends credits (~1 per email,
  "unknown" free); the press must match the planned count. Results go in
  `home_owners.email_checks` {email: status, sub_status, active_in_days,
  checked_at}. invalid / spamtrap / do_not_mail are added to `dropped.emails`
  (tick back on Edit); catch-all and unknown are only tagged. `jobyEmail()`:
  the user's pick, else valid by most recent use, then catch-all, then
  unknown/unchecked. Saving Edit with the suggested email stores no pick. Key:
  per company in admin > Tenants (encrypted); `ZEROBOUNCE_API_KEY` only for
  `ZEROBOUNCE_FALLBACK_TENANT` (default: the Joby fallback tenant). Last run
  state is in the cache (`zerobounce:area:{id}`), not the database.
- **Phone check (owner decision 2026-12-15):** "Check phones" on Review owner
  names (`App\Owners\PhoneChecks`, job `CheckOwnerPhones`, tries 1). Order:
  (1) Tracerfy DNC scrub `POST /v2/api/dnc/scrub/` {phones} (1 credit = 2 cents
  each; federal + state DNC + known litigators), then `GET /v2/api/dnc/queue/{id}`
  until not pending, then the results CSV (phone, national_dnc, state_dnc,
  state_dnc_list, litigator, is_clean); (2) Twilio Lookup v2 line type
  (`Fields=line_type_intelligence`, 0.8 cents) on the DNC-clean numbers only;
  (3) line status (`Fields=line_status`, 0.7 cents, beta) on mobiles only.
  Rechecks: DNC after `PIU_DNC_RECHECK_DAYS` (31), line type/status after
  `PIU_PHONE_RECHECK_DAYS` (90). Results in `home_owners.phone_checks`
  {number: {dnc, line, status}}; run state in `target_areas.phone_check`
  (queued > sending > dnc > lines > done). The state is saved before the DNC
  list is sent, so it is never sent twice; a Twilio error stops the run and
  keeps what was saved. Not a real number (Twilio `valid` false) or a mobile
  with status inactive is added to `dropped.phones` (tick back on Edit).
  DNC/litigator numbers stay listed with a "Do not call" tag but NEVER go to
  Joby (not as phone, second phone or in the note), even if picked.
  `jobyPhone()`/`jobyPhone2()`: the pick, else `phoneRank()` = active mobile,
  mobile, home VoIP (fixedVoip), landline, app number (nonFixedVoip), other;
  unchecked numbers rank by Tracerfy's type; primary first within a rank.
  Twilio key: API key SID + secret (or Account SID + Auth Token) per company in
  admin > Tenants (encrypted); `TWILIO_API_KEY`/`TWILIO_API_SECRET` only for
  `TWILIO_FALLBACK_TENANT`. Both the Tracerfy and Twilio keys are needed to start.
  (4) Caller name (`Fields=caller_name`, 1 cent, US only, billed even when
  blank) on DNC-clean numbers that work, rechecked after 90 days, stored as
  `name` {name, type}. `HomeOwner::callerNameMatch()` compares it with both
  owners at read time (full / last / other / null for blank, "WIRELESS
  CALLER" or a place like "NEWARK NJ"; CNAM is cut at 15 characters). In
  `bestPhones()` an "other" name goes after every other number (still
  pickable); a match goes first within its rank. Never sent to Joby.
  (5) Reassigned number (`Fields=reassigned_number&LastVerifiedDate=Ymd`,
  2 cents, FCC database) only when the company's admin switch
  `tenants.twilio_reassigned` is on (or `TWILIO_REASSIGNED` for the fallback
  tenant), because Twilio must approve the account first; only when
  `traced_at` is 31+ days old (`PIU_REASSIGNED_AFTER_DAYS`), using `traced_at`
  as the date, rechecked after 31 days. A "yes" is set aside. A reassigned
  error stops only reassigned lookups for that run (`reassigned_error`).
- **Storage:** `home_owners` (tenant-scoped, one row per home). Chester PA towns
  come out as "MUNI 61"-style codes; the panel warns, and Office fixes the town
  in the file (follow-up to fix in PIU-mail).
- **Postcards:** `HomeOwner::addresseeFor`: "First Last or Current Resident"
  only when the owner's mailing address is the home (house no. + ZIP5 + street
  start; Tracerfy writes postal forms), the trace is under
  `PIU_OWNER_NAME_MAX_AGE_DAYS` (365) old, and the line fits Lob's 40
  characters; else "Current Resident". `mailing_recipients.addressee` keeps the
  line used.
- **Owner check:** `App\Owners\NameCheck`, set by `JobySync` and by
  `CheckJobyNames` after an upload; a badge on Joby jobs. A flag, never a block.
- **Add to Joby** (mailing page, Office, once per mailing, never test mode):
  `PushNeighborsToJoby` > `NeighborPush` adds each mailed home with an owner
  name and a phone or email as a Joby LEAD (source `JOBY_NEIGHBOR_SOURCE`,
  "Neighbor mailer"), with five Joby LEAD custom fields sent in the same
  `POST /leads` (`custom_fields`), keys in `piu.joby.neighbors.lead_fields`:
  mailing name, technician, original customer ("Name, street, Job 1234"),
  mail date, product (original job type). Same text in the lead's internal
  note. Skips homes already added, homes that are Joby customers (by address:
  parcel or street+ZIP key, never by name), no name, no contact. A 401/403 on
  leads stops the run. If Joby's answer lacks the fields, the mailing page says
  so (`custom_fields_kept`). Writes never retry on 5xx. Needs a key with
  `leads:create` only; nothing writes to Joby clients.
- Leads we add come back through the sync as `joby_jobs.neighbor_lead = true`
  and count as "neighbor follow-ups", not postcard responses.
- **Daniel's Law** (`SuppressionReason::DanielsLaw`, N.J.S.A. 56:8-166.1): a
  covered person's notice suppresses the home for every brand forever, deletes
  its `home_owners` row, and later uploads skip it. The business must stop
  disclosing within 10 business days of a notice.

## Text-in opt-in (owner decision 2026-12-15)

Owner picks: one toll-free Twilio number per company (all locations share it),
sender "Sump Pump Gurus", SMS terms on sumppumpgurus.com, single opt-in with a
confirmation text, a phone-only Joby lead when the phone matches no mailed home,
replies emailed, `ok_to_text` on Joby LEADS only.

- Postcard says "Text PUMP to <number>" (+ the disclosure). Twilio calls
  `POST /webhooks/twilio/sms` (`TwilioSmsWebhookController`): company = the one
  whose `tenants.sms_number` was texted; `X-Twilio-Signature` checked with that
  company's Auth Token (`tenants.twilio_auth_token`, else the secret of an AC…
  key, else `TWILIO_AUTH_TOKEN` for `TWILIO_FALLBACK_TENANT` only). The raw form
  body is used (Laravel trims fields). `TWILIO_SMS_WEBHOOK_URL` if the app sees
  another URL than Twilio signed (http/https is handled).
- `App\Sms\TextIn`: the whole text = a keyword (`sms_keywords`, blank = PUMP)
  signs the phone up and answers `piu.sms.confirmation` as TwiML. Stop words
  (Twilio's list) and stop wording ("stop texting", "remove me"… FCC 2025: any
  reasonable way) sign off; START/UNSTOP (YES only after a stop) sign back up;
  HELP/INFO are left to Twilio. Twilio answers its own STOP/HELP/START and
  blocks texts to stopped phones. Everything is kept word for word in
  `sms_messages` (unique `message_sid`: a resent webhook is ignored); one
  `sms_consents` row per company + phone holds the current status and the
  mailed home matched by traced phone (newest real mailing wins).
- Replies (and worded stops) are emailed to `sms_forward_email`
  (`TextInReplyMail`, queued; needs mail set up). Admin > Texts in lists all.
- `SyncTextInToJoby` (3 tries, not on a 4xx): every Joby lead with that phone
  (exact-match search, five ways of writing the number) gets `ok_to_text` =
  Yes/No (lead read first so its other custom fields are kept). Opted in with
  no lead: a new lead, source "Text-in", the matched home's address, owner name
  only if approved, mailer fields. Needs a Joby key with `leads:update`.
- Never stores anything Joby sends about the client (only lead ids).
- Draft SMS terms/privacy wording for the website: `docs/sms-terms-draft.md`.

## Automatic Target Areas (owner decision 2026-12-12, "go broad for now")
- **Which jobs:** a Joby job that is Done, in our service area, matched to a home,
  not hidden, with no Target Area yet, finished on or after the company's
  `tenants.auto_areas_since` (set by the migration, and for a new company when it
  is made), and PAID (`joby_jobs.revenue`, total minus balance) over
  `PIU_AUTO_AREA_MIN_PAID` ($750). Any job type for now; refine later.
- **Money check:** each `piu:sync-joby` run checks at most `per_run` (50) such jobs,
  one Joby invoice call each, oldest-checked first; a job under the line is
  looked at again every `recheck_hours` (6) for `check_days` (30), then dropped.
  `money_checked_at`, `auto_area_queued_at`, `auto_area_note` live on joby_jobs.
- **The area (CreateAutoTargetArea, queued, one at a time):** built like a hand-made
  one from the job's home and brand, then trimmed to the best
  `PIU_AUTO_AREA_MAX_HOMES` (50) mailable look-alikes (score, then nearest). Status
  Pending approval; creator is the job's tech if their login is linked to Joby
  (`users.joby_field_worker_id`), else the company's switched-off "Auto" login.
  `target_areas.auto_steps` holds job, paid, homes and the step states. No brand
  or no location: nothing is made, the reason goes in `auto_area_note`.
- **Then (PrepareAutoTargetArea):** starts a Tracerfy trace of the homes the
  confirm press would send (waits while another trace runs, gives up after
  `max_wait_hours` 12), then a ZeroBounce check of the kept emails, then (once
  the email check has finished, since both save the same owners) the phone
  check (Tracerfy DNC, then Twilio). Spending
  steps are started once and never retried; a step that can't run (no key,
  practice mode, nothing to send) is noted on the area for Office to run by hand.
- **Office:** the `owners` policy lets Office trace, check emails and review names
  on an automatic area while it is Pending approval (hand-made ones still only
  once Approved). Approve and schedule work as before. NOTHING is ever mailed
  automatically; only scheduling a mailing sends to Lob.

## Joby connector + attribution (relay 05)

Owner decisions 2026-12-01: inbox with one-click Target Areas (not automatic
drafts); 180-day attribution window; per-company encrypted keys; every Joby
service type goes to Sump Pump Gurus for now (tenant default brand, set by a
data migration + TenantSeeder; per-service-type rules optional).

- API: `https://api.joby.io/v1`, `Authorization: Bearer <key>`, public spec at
  `/v1/openapi.json`. Key scopes needed (read-only): `leads:read`,
  `invoices:read`, `settings:read`. `GET /leads?updated_since=&limit=1000`
  (newest first, `next_cursor` → `cursor`); `GET /lead_statuses` ("Done" =
  finished); `GET /invoices?lead_id=` (`total_price`, `remaining_balance`).
- **PRIVACY (hard):** Joby leads carry first/last name, phone, email, notes and
  custom fields. Nothing from them is stored except as below; the client's
  name is read in memory to set `joby_jobs.name_check` (owner, same last name,
  not the owner, no owner on file) and dropped. `App\Joby\JobyClient::safeLead` keeps only `LEAD_FIELDS`
  (id, number, status, job type, ad/job source, address, unit, city, state,
  ZIP, dates) plus `tech_first_name` (first word of
  `primary_field_worker_name`, owner-approved exception 2026-12-01); nothing
  else is stored or logged. Errors carry status + Joby's message only (key
  redacted). A test plants sentinels (incl. the tech's last name) and proves it.
- Keys: `tenants.joby_api_key` (`encrypted` cast, hidden, edited in admin >
  Tenants: blank keeps the saved key, never shown back). `JOBY_API_KEY` is a
  fallback for `JOBY_FALLBACK_TENANT` (default PIU) only. Tenant also holds
  `joby_default_brand_id`, `joby_brand_map` {job type: brand id},
  `joby_synced_until` (high-water), `joby_last_sync_at`, `joby_last_error`.
- `App\Joby\JobySync` (`piu:sync-joby`, every 10 min, `withoutOverlapping`):
  first run looks back 180 days, then from the high-water mark minus 10 min
  (upsert on `(tenant_id, joby_lead_id)`). `joby_jobs`: NJ jobs matched to our
  parcel (`SeedResolver::searchAddress` by ZIP), `done_at` when first seen Done,
  brand by rule → default. **Attribution** (once per job): the job's parcel (or
  street+ZIP key) has a `submitted` recipient of the same company (any brand)
  with mail_date in [created − 180 d, created] → `attribution=address`,
  `mailing_id` (latest); else ad/job source matching postcard/direct mail/mailer
  → `attribution=ad_source`. Attributed jobs keep `invoiced` / `revenue`
  (paid = total − remaining) fresh (seen jobs + 100 stalest per run).
- UI: `/joby` "Joby jobs" (tenant-scoped): **Ready to target** (Done, NJ, not
  used/hidden) with "Create Target Area" → `/new?joby={id}` opens the map with the
  home + brand picked; saving creates `seed_type=joby`, `joby_job_id=<Joby lead
  id>` and links the job; **From postcards** tab with revenue. Mailing page
  shows leads / paid / invoiced and revenue ÷ postcard cost.
- **Tech logins (owner decision 2026-12-02):** a tech sees only the Joby jobs
  assigned to them (`JobyJob::scopeVisibleTo`: `joby_jobs.field_workers`
  jsonb `[{id, first}]`, primary first, contains `users.joby_field_worker_id`;
  primary or helper). An unlinked tech sees none. Applies to every tab, hide /
  unhide and `/new?joby=`. Nav says "My jobs" for techs. **Team page** `/team`
  (`TeamController`, Office only; super admin uses /admin > Users, which has the
  same link field): add a tech (name, email, password >= 12, Joby field worker
  picked from workers seen on the company's jobs, `JobyJob::knownFieldWorkers`),
  edit, reset password, switch off/on (`users.deactivated_at`; never deleted).
  A switched-off login can't sign in and is signed out on its next request
  (`ResolveCurrentTenant`). Techs still can't approve or send.
- `piu:check-joby` (key source, statuses incl. "Done", jobs changed in 7 days,
  default brand); `piu:status` shows each company's last Joby sync or error.
- **Jobs with no home (owner decision 2026-12-15):** "tag them, don't include
  them in potential target areas, keep a log for admin, address later".
  `App\Joby\JobParcelMatcher` sets `joby_jobs.unmatched_reason` +
  `match_checked_at` whenever it looks a job up: `no_address` (address, ZIP or
  state blank), `out_of_area`, `no_homes_in_zip` (county not loaded),
  `number_not_found`, `street_differs` (labels: `JobyJob::UNMATCHED_REASONS`).
  Only indexed lookups on the job's ZIP. Unmatched jobs never reach the inbox,
  the dashboard or automatic Target Areas (all require `parcel_id`); the All
  jobs tab shows the reason. `JobySync::recheckUnmatched` looks up again
  `piu.joby.match_recheck.per_run` (25) unchecked or older-than-7-day misses
  per sync (tags old jobs, finds homes after a county loads), without touching
  `updated_at`. Admin > Tenancy > **Unmatched Joby jobs** lists them (all
  companies, filter by reason): "Check again" per job now; "Check all again"
  only clears `match_checked_at` so the sync works through them.

## Pennsylvania (added 2026-12-03)

Owner: "from Pike county south, and Harrisburg east"; free county data first;
import Bucks + Montgomery but limit their use until the data is sweetened.
Details, sources, licences and what's missing: `docs/pa-parcels.md`.

- Counties `BERKS PA`, `BUCKS PA`, `CHESTER PA`, `CUMBERLAND PA`, `DAUPHIN PA`,
  `LEHIGH PA`, `MONTGOMERY PA`, `NORTHAMPTON PA`, `YORK PA` (`App\Support\PaCountyList`;
  keys carry the state). `counties.state` / `parcels.state` (default NJ).
- One class per county in `app/Parcels/Pa/Counties/` (layer, **allowlisted
  non-owner fields**, id, optional assessment-table `PaJoin`, `columns()`), read by
  `PaParcelFeed` through the same `ParcelImporter`. `piu:import-pa-parcels
  [--county=] [--dry-run] [--refresh]`; monthly `--refresh` in the schedule.
- **Owner fields are never requested or stored** (same hard rule as NJ):
  `PaCounty::OWNER_FIELD_PATTERN` guards every definition and every response.
- Classes map onto MOD-IV (`2` + `dwell_units`, `MH`, `1`, `3A`, `4A-C`, `15`,
  `R`); attached-vs-detached is never guessed (`dwelling_type` null when unknown).
- Site ZIP: the county's own when published, else the ZCTA (trigger now keeps a
  ZIP the row already has). ZCTA prefixes include PA 15-19.
- **Per-county mailing switch** `counties.mailing_enabled` (/admin > Counties):
  off → `Eligibility::COUNTY_OFF`, never booked; `SendPostcard` cancels a card
  already booked. Off at launch: Bucks, Montgomery, Berks (licence wording).
- `config('piu.service_area')` (NJ + PA, box) drives Google address
  suggestions, map clicks and Joby matching (`ServiceArea`). Joby "Pennsylvania"
  / "Penn" normalise to PA.

## Laravel Cloud notes

- Queue and cache run on the **database** driver in production (no Redis
  attached). `retry_after` defaults to 1900s for database and redis queues so
  long import jobs are never re-run while still running.
- The queue worker needs `--timeout=1800`, and the app compute must not
  hibernate, or queued imports sit unprocessed. Its connection must be
  `database` (a worker left on `redis` silently processes nothing).
- The app runs in 512 MB. Parcel page responses are read as a stream and
  abandoned past `NJ_PARCELS_MAX_RESPONSE_MB` (16). Ocean's coastal parcels
  produced 132 MB pages that timed out, then OOM-killed the worker, then hit
  "ArcGIS error 400".
- **One source request per page job.** A page the source rejects writes nothing
  and queues the same offset at half size (down to 1 parcel); after a smaller
  page succeeds the size doubles back to the page size. Never narrow a page
  down inside a single job: the many slow failing requests outran the job
  timeout and the job was restarted from scratch ("attempts: 3").
- A single parcel the source cannot serve is fetched with a server-simplified
  outline (~5 m), then without an outline, and `parcels.geometry_note` records
  `simplified` / `unavailable` (null = full outline); the import report notes the
  counts. Nothing is skipped: if even the no-outline request fails, the county
  fails (that means the source is down, not one bad parcel).

## Stack

| Concern  | Choice |
| -------- | ------ |
| Language | PHP 8.3 |
| Framework | Laravel 13 |
| Database | Postgres + **PostGIS** (Laravel Cloud Serverless Postgres / Neon) |
| Queue / cache | Redis |
| Keys | ULID primary keys everywhere |
| Admin | Filament at `/admin` (super_admin only) |
| App UI | Inertia + React + TypeScript + Vite; MapLibre GL map (relay 02) |
| Tests | Pest, against **real PostGIS** (no SQLite) |
| Style | Pint |
| Hosting | Laravel Cloud |

## Database guard

There is **no SQLite fallback**. `config/database.php` defaults to `pgsql`
with no localhost host default, and `App\Support\DatabaseGuard` runs whenever
a connection opens: a non-Postgres driver, or no `DB_HOST`/`DB_URL` (e.g. no
database attached in Laravel Cloud), stops with a plain-English
`DatabaseNotConfiguredException`. `piu:check-postgis` reports the same message.

## Tenancy pattern

- `App\Models\Concerns\BelongsToTenant` adds `TenantScope` and fills
  `tenant_id` on create. Use it on every tenant-owned model.
- `App\Support\CurrentTenant` (request-scoped) holds the tenant. **Fail
  closed:** with no tenant and no bypass, scoped queries return nothing.
  Super admins bypass (`ResolveCurrentTenant` middleware). Cross-tenant code
  uses `CurrentTenant::withoutScope(fn () => ...)`.

## Commands

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
php artisan migrate --seed            # PostGIS extension, counties, PIU tenant + brands
php artisan piu:create-super-admin you@example.com "Your Name"

php artisan piu:check-postgis          # fails loudly if PostGIS is unavailable
php artisan piu:probe-nj-parcels       # Phase 0: live layer, field diff, owner-field counts, freshness
php artisan piu:load-zctas             # once: NJ ZCTA polygons from Census TIGERweb (or --file=)
php artisan piu:import-nj-parcels --county=MORRIS [--dry-run]
php artisan piu:import-nj-parcels      # all 21 counties, one job chain each
php artisan piu:import-pa-parcels [--county=york] [--dry-run] [--refresh]   # eastern PA (docs/pa-parcels.md)
php artisan piu:check-nj-parcels-freshness   # scheduled weekly
php artisan piu:parcel-stats --county=MORRIS --sample-bldg=60 --statewide-rows=N
php artisan piu:redecode-bldg-desc [--county=MORRIS]   # after decoder changes
php artisan piu:status                 # PostGIS, scheduler heartbeat, queue, counties, freshness
php artisan piu:reset-password you@example.com
php artisan piu:check-google-maps      # Google maps + address search end to end (names the setting to fix)
php artisan piu:check-lob [--proof=DESIGN_ID]   # Lob key, address check, design templates (+ test proof)
php artisan piu:dispatch-mailings      # hourly: hand mailings due today to Lob
php artisan piu:sync-joby [--tenant=slug] [--full]   # every 10 min; --full re-reads 180 days (after adding a field)
php artisan piu:check-joby             # Joby key, statuses, recent jobs per company

./vendor/bin/pest
./vendor/bin/pint
```

Tests need a Postgres with PostGIS: database `piu_mail_test` (see `phpunit.xml`).
CI runs them on the `postgis/postgis` service container.

## Owner-occupied and door delivery (owner decision 2026-12-15)
- `HomeOwner::livesAt` never compares city. Same house number, plus either the same ZIP with the street starting the same, or the same full street name (suffix, direction and unit dropped) with the same state and the same first 3 ZIP digits. Our site ZIP is the Census ZIP map's, so it can differ from the post office ZIP on the owner's mail (Buckingham PA 18912 vs Doylestown 18902).
- Before each live postcard, Lob's ZIP type, record type and carrier route type are saved on the recipient. A PO Box-only ZIP, or PO Box or general delivery, is held as `no_door_delivery`: not mailed, not charged, not counted toward the 90-day cap.

## SQID website visitors (owner decisions 2026-12-16 and 2026-12-17)
- Goal: website visitors that SQID (sqid.dev) identifies with a home address become mailer recipients. Owner picks: sumppumpgurus.com only to start; webhook "Once per visitor"; match each visitor to a home like Joby jobs; skip current Joby customers, do-not-mail and the 90-day cap; one "website visitors" Target Area per month, Pending approval, never auto-mailed; no Tracerfy/ZeroBounce; spend capped by the identification cap on the SQID SDK (SQID console), set by the owner.
- **Part 1 (built):** `POST /webhooks/sqid` (no login, CSRF-exempt) checks HTTP Basic auth against `SQID_WEBHOOK_USERNAME` / `SQID_WEBHOOK_PASSWORD` (SQID's only check; closed with 503 until both are set) and keeps each delivery whole in `sqid_events` (type, `sandbox`, `payload` jsonb, once per body hash) for the company `SQID_TENANT` (default `JOBY_FALLBACK_TENANT`). Nothing is matched, mailed or sent to Joby yet. Admin > Website visitors (SQID) shows each delivery; "View record" shows the whole JSON.
- **The webhook is the legacy event "Visitor identified" (`visitor.identification.created`):** SQID's console offered no other event to the owner. Its sections (context, traits, social, company, job, location, experience) are toggled on the endpoint. SQID's "Send test" is a fixed made-up sample (profile id `squid_uuid`, traits id `my-custom-id`, no address); admin badges it "Test sample".
- **Part 2 (built, owner "Build part 2" 2026-12-17):** `ProcessSqidVisitor` (queued, `$tries=1`) runs `App\Sqid\VisitorHomes` on each new delivery. Test samples and sandbox deliveries stop there. The home address comes from the delivery's `street_addresses[]` / `location` when present; otherwise one read-only identity lookup (`App\Sqid\SqidClient`, `GET {SQID_API_URL}/visitors/{visitorId}/identity`, Bearer `SQID_SDK_KEY` = the site's SDK key, not the account key). Whether a lookup costs credits is not documented; it is never retried. Field names (`street_address`, `region`/`state`, `postal_code`, `traits.mobile_phone`, `traits.phone_numbers[]`) are from SQID's identity docs and read tolerantly in `VisitorRecord`; **no real delivery with an address had been seen when this was built**, so check the first live one.
- Matching uses `JobParcelMatcher::matchAddress` (same as Joby jobs). Skipped: a Joby job at the home (`joby_customer`), not eligible per `Eligibility` with the default cap (`not_mailable`). The rest go to the open (Pending approval) `WEBVISITORS-{COUNTY}-{YYMM}-{SEQ}` area for that county, brand and month (seed type `website_visitor`, made by the "Auto" login, homes added with source manual). Once approved, the next visitor starts the next SEQ. Brand: `SQID_BRAND` (slug), else the company's Joby default brand, else its only active brand. Every delivery keeps its `outcome` + `outcome_note`; admin filter "No usable address" lists visitors with no visitor id, no address, a failed lookup or no matching home.
- **Look up again (owner "Build it", 2026-12-17):** a visitor is checked once, when its delivery arrives, and reads `SQID_SDK_KEY` then; one that arrived before the key was set keeps "SQID_SDK_KEY is not set". Admin > Website visitors (SQID) "Look up again" (live visitors with a visitor id and outcome `no_address` or `lookup_failed`) clears the result and reruns `VisitorHomes::process` now via `VisitorHomes::lookUpAgain` (one SQID identity lookup; credit cost unknown).
- **Target area rules (owner, 2026-12-17: one shared set per company, editable in admin):** `App\TargetAreas\AreaRules`, stored in `tenants.area_rules` (jsonb; empty = today's config values, so nothing changes until edited). Holds the Joby paid amount (default `piu.auto_areas.min_paid`), homes per area (50), radius (800 m), min score (60), each scoring factor's on/off + weight (`LookalikeFinder::WEIGHTS`) and tolerances, style/dwelling bonuses, owner-occupied only, frequency cap days (90), and which owner checks run by themselves on a Joby area (trace/emails/phones, all on) and on a visitor's look-alike area (`visitor_*`, all off). Used by Joby areas (`JobySync`, `AutoTargetAreas`; the chosen checks are copied into `auto_steps.checks` and `PrepareAutoTargetArea` skips the others), visitor areas, and as the map's starting values for hand-made areas (`TargetAreaBuilder` applies the brand's company rules and stores `frequency_cap_days` on the area). An area keeps the criteria it was made with. The finder's evidence floor is 60% of the weights in use (= 60 with today's weights). Admin > Tenants > Target area rules; at least one factor must stay on.
- **Look-alike neighbors of visitors (owner, 2026-12-17; second PR same day: visitor's home moves in, source panel, owner checks from the rules):** when a visitor's home is ADDED (new delivery, Look up again or Find home; not a repeat visit), `VisitorHomes` queues `CreateVisitorLookalikeArea` → `App\Sqid\VisitorLookalikes`: a new area seeded at the visitor's home (seed type `visitor_neighbors`, so it is never taken for the monthly visitors area; named from the street like a Joby area; "Auto" login), look-alikes found with the company's Target area rules (`AreaRules`: radius, weights, homes per area), best `homesPerArea()` mailable kept (`AutoTargetAreas::keepBest`), Pending approval. The visitor's own home then MOVES from the monthly area into it (the monthly area is soft-deleted if left empty; the visitor's deliveries point at the new area), so a repeat visit from that home is ALREADY_LISTED against the look-alike area. `auto_steps` = `{source: website_visitor, visited_at, home, town, homes, made_at, checks}`; the area page's "Made automatically from a website visitor…" panel reads it, and `PrepareAutoTargetArea` runs only the checks on in `AreaRules::visitorChecks()` (off by default; skipped ones say so). Queries on `TargetArea::withoutGlobalScopes()` must add `whereNull('deleted_at')` (that drops the soft-delete scope too). Nothing mailable nearby → no area, `lookalike_note` says so, and the home stays in the monthly area. Admin > Website visitors (SQID) shows the "Look-alikes" area and has "Make look-alike area" for an added visitor without one.
- **Visitor info on the owner record (owner, 2026-12-18: "make sure to include website visitors home and info for potential mailing"):** when a visitor's home is matched and listed (ADDED or ALREADY_LISTED), `App\Sqid\VisitorOwner` puts SQID's name (`VisitorRecord::name()`, identity first), all emails (`SqidEvent::emails()`) and the mobile on the home's `HomeOwner` (source `sqid`, mail address = the home, `traced_at` = visit, review pending like a Tracerfy name). An existing owner record keeps its name and only gains new phones/emails (a nameless one not edited by a person takes the visitor's name, pending). Daniel's Law homes get nothing. Review owner names shows "website visitor" instead of "traced". `App\Sqid\VisitorBackfill` (migration 2026_12_18_000001, all companies, safe to rerun) did this for earlier visitors and moved their homes into look-alike areas still Pending approval, with owner checks marked to run by hand (nothing spent).
- **Find home with Tracerfy (owner "build it using tracerfy", 2026-12-17; manual for now, automatic later only if results are good):** the first live visitor came with emails only and a city-level location. Admin > Website visitors (SQID) has a "Find home" button on live visitors with no usable address: pick one of the visitor's emails (`SqidEvent::emails()` collects every email-shaped value in the delivery and identity lookup, personal mailboxes first) and `App\Sqid\EmailLookups` sends it to Tracerfy's instant reverse email append (`EmailLookupClient`, `POST TRACERFY_EMAIL_LOOKUP_URL`, default FastAppend's `https://app.fastappend.com/v1/api/reverse-email-append/lookup/`, "a Tracerfy company"). Key: the company's Tracerfy key, or `TRACERFY_EMAIL_LOOKUP_KEY` if Tracerfy gives a separate one (Tracerfy's page doesn't say whether its key works there). Price per Tracerfy's page (read 2026-12-17): 20 cents a hit, misses free. Each lookup is kept in `sqid_email_lookups` (status found / not_found / failed, name, mailing address, credits, Tracerfy's whole answer incl. phones with DNC flags; phones are kept, not used). Never retried; an email already answered for a visitor is not sent again; only emails from the visitor's record can be sent. A found address runs through `VisitorHomes::useFoundAddress` (same matching, skips and monthly area; note prefixed "From Tracerfy:") only when SQID gave no usable address; outside NJ/PA it is kept as "Home not found".
- SQID pricing (sqid.dev/pricing, read 2026-12-16): Developer plan 1 credit = $0.25 per identified visitor; Identification Plus (mobile + home address) +1 credit only when a phone or address is found. Up to 5 sites, 1 webhook endpoint per site. No automatic retry is documented; SQID turns an endpoint off after 5 permanent (4xx) or 10 temporary (5xx/no answer) failures in a row.
- Visitor records hold names, work emails and (with Identification Plus) home addresses and phones: super admins only, never logged.
