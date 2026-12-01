# Relay 04: sending postcards through Lob

Office turns an **approved** Target Area into a mailing (`{AREA}-S{n}`): pick
a postcard design and a mail date, see the cost, confirm. On the mail date the
app checks every address with Lob and sends a "Current Resident" postcard to
each deliverable, eligible home.

## Owner decisions (2026-12-01)

- **Sizes:** 4x6, 6x9 and 6x11, chosen per mailing (through the design).
- **Mail class:** USPS First Class only.
- **Lob plan:** Developer ($0/month, pay per card); revisit with volume.
- **Verify addresses before mailing:** every address, every mailing (Lob US
  verification). With the 90-day cap a home is never checked twice in 90 days.
- One key: `LOB_API_KEY` (`test_...` until going live, then `live_...`).

## Prices used for the cost estimate (Lob list, Developer, First Class)

| Size | Per card (print + postage) |
| ---- | ------------------------- |
| 4x6 | $0.909 |
| 6x9 | ~$1.03 |
| 6x11 | ~$1.29 |
| Address check | first 300/month free, then $0.05 |

Source: help.lob.com pricing details + AV pricing (checked 2026-11-30). They
live in `config/piu.php` (`lob.prices`) so they can be updated without code.

## Facts that shaped the design

- Lob's **Developer plan can't schedule** (`send_date`), so the app holds a
  mailing until its mail date and an hourly scheduled command hands it to Lob.
- **Test mode** (`test_` key): postcards are created and rendered (proof PDF)
  but never printed, mailed or billed; address checks return simulated
  results, so test mode never marks a home undeliverable from a simulation.
- Lob does not need a return address for postcards: it is part of the design.

## Status

Part 1 built (PR #15). Part 2 (tracking webhooks, returned mail) built (PR #16); see CLAUDE.md.

## What gets built

| Piece | Where |
| ----- | ----- |
| Lob HTTP client (verify, create postcard, fetch template), idempotent, key never logged | `App\Lob\LobClient` |
| Postcard designs per brand (size + Lob template IDs or https PDF/PNG URLs) | `postcard_designs`, page `/designs` |
| Create / cancel a mailing; recipients frozen from eligible homes | `App\Mailing\MailingPlanner`, area detail page |
| Sending: verify then create postcard, one job per home | `SendMailing`, `SendPostcard` jobs |
| Hourly hand-off of due mailings | `piu:dispatch-mailings` (scheduled) |
| End-to-end key check | `piu:check-lob` |

## Rules

- Only Office / super admin create or cancel mailings; the area must be approved.
- Recipients = homes **eligible on the mail date** (suppression + 90-day cap).
  Creating the mailing books them, so the cap blocks double-booking at once.
- Homes that Lob says are undeliverable, that fail, or whose mailing is
  cancelled do **not** count toward the cap.
- A mailing can be cancelled until it is handed to Lob.
- Each postcard is created with an `Idempotency-Key` (the recipient row), so a
  retried job never mails a home twice.

## Later (relay 04 part 2)

Delivery tracking through Lob webhooks (`LOB_WEBHOOK_SECRET`), returned-mail
handling, cancelling within Lob's cancellation window.
