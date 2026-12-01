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

## Out-of-state addresses in the address search

The Google address box can suggest PA/NY/DE addresses near the NJ border;
those homes aren't in the parcel data. Option: show NJ addresses only and say
"PIU-mail covers New Jersey homes only". Adding Pennsylvania parcel data is a
separate project (sources and costs to research first).

## More brands for Joby jobs

All Joby service types go to Sump Pump Gurus for now. Add service type → brand
rules in admin → Tenants → Joby when other brands start using PIU-mail.
