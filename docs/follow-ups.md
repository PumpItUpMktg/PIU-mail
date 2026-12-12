# Follow-ups (parked by the owner)

Open items the owner chose to do later. Remove an item when it is done.

## Rotate the Joby API key (parked 2026-12-01)

The current read-only Joby key ("PIUMail") lives only in Laravel Cloud as
`JOBY_API_KEY` (the fallback for PIU). Joby shows a key once, so it can't be
copied into the company record. When convenient:

1. In Joby → Settings → Developer, create a new **read-only** key named
   `PIU-mail (read only)` with only **Read leads**, **Read clients**,
   **Read company setup** and **Read invoices**.
2. Paste it in PIU-mail admin → **Tenants** → Pump It Up Marketing → **Joby**
   (stored encrypted, never shown again).
3. Run `php artisan piu:check-joby`: it should say "key saved on the company".
4. Remove `JOBY_API_KEY` from the Laravel Cloud environment and redeploy.
5. Revoke the old key in Joby.

Never paste a key into chat or email.

## Go live with Lob

Swap `LOB_API_KEY` from `test_…` to `live_…`, run
`php artisan piu:check-lob --proof=<design id>` with the test key first to
approve the card, then do a small first mailing.

## Pennsylvania: sweeten the data, then switch mailing on (parked 2026-12-03)

PA parcels for nine counties come from free county data (`docs/pa-parcels.md`).
Mailing is OFF for **Bucks, Montgomery and Berks** (licence wording) until the
owner decides; switch a county on in /admin > Counties. Still to do:

- Counties with no free source yet: Philadelphia (needs host `phl.carto.com`),
  Lebanon, Schuylkill, Carbon, Luzerne, Pike, Monroe, Delaware, Lackawanna,
  Lancaster. FEMA USA Structures (building footprints) can be the base there.
- No year built in Lehigh, Chester, Dauphin, Bucks: lookalike scoring works
  without it, but matches are weaker.
- Twins/rows are not separated from detached homes in Dauphin, Chester (R-10),
  Montgomery and Northampton.
- Read the official code PDFs (hosts blocked here: ncpub.org, berkspa.gov,
  buckscountyboa.org, montgomerycountypa.gov) to confirm the Berks / Bucks /
  Northampton / Montgomery codes and style names.

## More brands for Joby jobs

All Joby service types go to Sump Pump Gurus for now. Add service type → brand
rules in admin → Tenants → Joby when other brands start using PIU-mail.

## Owner names and neighbor leads (2026-12-12)

- Chester PA town names: the parcel data has codes ("MUNI 61"). Map them to
  real town names so Tracerfy files and postcards use the town, not the code.
- Joby: make a new key that can create leads, and save it in admin > Tenants >
  Joby. Lead fields already made by the owner: lead_mailer_neighbor,
  lead_mailer_tech, lead_mailer_customer, lead_mailer_date, lead_mailer_product
  (override with JOBY_FIELD_*). The client_ fields made earlier are not used.
- Optional: add "Neighbor mailer" as an ad source in Joby.
- Tracerfy API ("Trace owners", 2026-12-12): save the Tracerfy key in admin >
  Tenants (or TRACERFY_API_KEY). Optional first run in practice mode
  (TRACERFY_BASE_URL=https://mock.tracerfy.com), then unset it.
- Tracerfy API: the docs don't say whether the results file keeps our
  piu_parcel_id column; PIU-mail matches by street + ZIP when it doesn't.
  Check "not matched" on the first real run.
- Unknown: whether Tracerfy bills a batch row that finds nobody. Compare
  credits_deducted with the homes sent after the first real API run.

