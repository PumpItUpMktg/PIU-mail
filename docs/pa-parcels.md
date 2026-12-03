# Pennsylvania parcels (eastern PA, free county data)

Owner decision 2026-12-03: build out PA "from Pike county south, and
Harrisburg east", free sources first; import Bucks and Montgomery too but keep
their use limited on our side until the data is sweetened from other sources.

## How it works

- **Counties** are registered by migration `2026_12_03_000001_add_pennsylvania`
  from `App\Support\PaCountyList` (`counties.state = PA`). Keys carry the state
  (`YORK PA`, `CUMBERLAND PA`) because NJ has a Cumberland County too. Target
  Area names therefore read e.g. `OAKHILL-YORKPA-2612-01`.
- **Source:** each county is one class in `app/Parcels/Pa/Counties/` (a
  `PaCounty`): its ArcGIS layer, an **allowlist of non-owner fields**, its id
  field, an optional `PaJoin` to the assessment table, and `columns()` mapping
  to our parcel columns. `PaParcelFeed` pages it through the same importer as
  NJ (`ParcelImporter`: split-on-failure, degraded outlines, stable upsert).
- **Privacy:** only allowlisted fields are requested (`outFields`), and
  `PaParcelFeed::map` drops anything else, plus anything matching
  `PaCounty::OWNER_FIELD_PATTERN`. Tests prove sentinel owner fields from a
  careless server never reach the database. Owner-occupied comes only from a
  homestead flag (a tax flag, not identity).
- **Upsert key:** `pcl_guid = PA:{county fips}:{county parcel id}` (ids stable
  across re-imports).
- **Classes:** mapped onto NJ MOD-IV so the single residential rule works:
  `prop_class '2'` + `dwell_units` (townhouse / twin / row / condo = 1 unit with
  a `dwelling_type`), `MH` mobile home (never a lookalike), `1` vacant, `3A`
  farm, `4A/4B/4C`, `15` exempt, `R` other residential not confirmed as one
  dwelling. Where a county doesn't say attached vs detached, `dwelling_type`
  stays null (unknown), never guessed.
- **Site ZIP:** the county's own site ZIP when it publishes one (Lehigh,
  Cumberland, Montgomery); otherwise the Census ZCTA (trigger, as in NJ).
  `piu.zcta.prefixes` now includes PA's 15-19: re-run `piu:load-zctas`.
- **Mailing switch:** `counties.mailing_enabled`. Off = homes show on the map and
  can go in a Target Area, but `Eligibility` marks them `county_off` (never
  booked) and `SendPostcard` cancels any card already booked. Toggle in
  /admin > Counties (takes effect at once).
- **Service area:** `config('piu.service_area')` = NJ + PA states and a box
  (Google address suggestions, map clicks, Joby matching).
- **Refresh:** `piu:import-pa-parcels --refresh` monthly (2nd, 03:41).

## Counties

| County | Source (host) | Join | Year built | Codes | Mailing |
|---|---|---|---|---|---|
| Berks | services3.arcgis.com (county open data) | CAMA residential, card 1 | yes | snippets of county PDF | **off** (licence: "may NOT be copied, redistributed, resold") |
| Bucks | services3.arcgis.com | — | no | snippets of BOA land-use report | **off** ("Not for commercial use or resale") |
| Chester | services.arcgis.com (county hub) | — | no | county item description | on |
| Cumberland | services1.arcgis.com | — | yes | layer text ("… (101)") | on |
| Dauphin | gis.dauphincounty.org | DC_ParcelCharacteristic (use code) | no | county lookup table DC_TAX_LANDUSE_CODES | on |
| Lehigh | services1.arcgis.com | assessment points on PIN | no | USELAND domain on layer | on |
| Montgomery | gis.montcopa.org | Assessment Data table, PARCEL = TAXPIN | yes | read from data (no list) | **off** (county web terms: non-commercial) |
| Northampton | gis.northamptoncounty.org | — | yes | county PDF (snippets) | on |
| York | arcweb1.ycpc.org | — | yes | LUC + STYLE domains on layer | on |

Dry run 2026-12-03 (live servers, first 200 rows each): every county returns
homes with addresses; source rows 104k (Cumberland) to 310k (Montgomery).

## Not covered yet

Philadelphia (OPA on `phl.carto.com`, not allowed in this environment; point
data), Lebanon, Schuylkill, Carbon, Luzerne, Pike (FEMA sweetening candidates),
Monroe, Delaware, Lackawanna, Lancaster (no free parcel source found). FEMA USA
Structures has addresses only for Montgomery and Cumberland; the National
Address Database adds nothing for PA beyond those two.

## Deploy

```bash
php artisan migrate
php artisan piu:load-zctas
php artisan piu:import-pa-parcels --dry-run
php artisan piu:import-pa-parcels
php artisan piu:sync-joby --full
```
