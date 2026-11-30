# Relay 02: map + Target Areas

Goal: an Office or Tech user picks a home (a field find), the app suggests the
lookalike "cookie-cutter" homes around it, and the user saves them as a named
draft **Target Area** for a brand. Approval, suppression and the frequency cap
are relay 03; Lob sending is relay 04.

## Owner decisions (2026-11-30)

- **Frequency cap:** 90 days per address, per tenant **across all brands**;
  overridable per Target Area. Stored now (`frequency_cap_days`), enforced in relay 03.
- **Naming:** `{SUBDIVISION}-{COUNTY}-{YYMM}-{SEQ}`. With no subdivision, use
  the seed's main street name. YYMM = month created (NJ time). SEQ increments
  only within the same subdivision + county + month. County = full uppercase
  name without "County".

## Part 1: backend (done, PR #10)

| Piece | Where |
| ----- | ----- |
| Tables `target_areas`, `target_area_parcels` | `database/migrations/2026_11_30_000001_*` |
| Enums `TargetAreaStatus`, `SeedType` | `app/Enums` |
| Models `TargetArea` (tenant-scoped), `TargetAreaParcel` | `app/Models` |
| Name rules | `app/TargetAreas/NameGenerator` |
| Seed from parcel / map click / typed address | `app/TargetAreas/SeedResolver` |
| Lookalike scoring | `app/TargetAreas/LookalikeFinder` + `LookalikeCriteria`, config `piu.lookalike` |
| Create / rename / add / exclude homes | `app/TargetAreas/TargetAreaBuilder` |
| Permissions | `app/Policies/TargetAreaPolicy` |

### Lookalike score (0-100)

| Factor | Weight | Full marks | Half marks (tolerance) | Zero |
| ------ | -----: | ---------- | ---------------------- | ---- |
| Year built | 30 | same year | ±5 years | ±10 |
| Lot size (`calc_acre`) | 20 | same | ±30 % | ±60 % |
| Stories | 15 | same | ½-story apart | more |
| Exterior | 10 | same | — | different |
| Assessed value (`net_value`) | 15 | same | ±25 % | ±50 % |
| Proximity | 10 | next door | — | at the radius |

- Value is compared **only within the same municipality**; otherwise the factor is left out.
- A factor with missing data is left out, but the score is divided by at least
  60, so a home with no data cannot score high on proximity alone.
- Boosters: same style +5, same dwelling type +3 (capped at 100). Style is
  decoded for only ~13 % of homes, so it never decides a match.
- Defaults: radius 800 m, min score 60, max 250 homes, owner-occupied filter off.
  Residential only (`prop_class = 2`, single-family). The seed home itself is excluded.

## Part 2: the app (done, PR #11)

- Office/Tech login to the Inertia app (tenant resolved from the user; brand picker).
- Map (MapLibre GL + OpenFreeMap tiles, `PIU_MAP_STYLE_URL`): parcels as outlines fetched by
  viewport bbox from a JSON endpoint (residential only, capped per request,
  no owner data — there is none to send).
- Create flow: click a home or type an address → suggested lookalikes shown on
  the map, coloured by score → adjust radius / tolerances / owner-occupied →
  toggle homes in or out, add by clicking → subdivision (optional) + brand +
  notes → save draft. Shows the generated name before saving.
- Target Area list + detail (map, homes, CSV export of addresses only).
- Office: edit subdivision (renames), delete drafts.
- "Use my location" (phone GPS) picks the home the tech is standing at.

### Not yet / follow-ups
- Satellite imagery: needs a keyed tile provider (e.g. MapTiler); set
  `PIU_MAP_STYLE_URL` to its style URL. Spotting cookie-cutter homes is easier
  on aerial imagery.
- Address search matches the assessor's street line within a ZIP or the
  assessor's town name ("PARSIPPANY-TROY HILLS TWP"), not postal city names.
  Lob verification (relay 04) brings postal cities.
- A Target Area is created from one seed; re-running the lookalike search on a
  saved draft (changing the radius after saving) is not built yet.

## Out of scope here

Approval workflow, suppression lists, frequency-cap enforcement (relay 03);
Lob address verification and sending (relay 04); Joby seeds (relay 05).
