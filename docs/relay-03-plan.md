# Relay 03: approval, suppression, frequency cap

Goal: nothing can be mailed unless Office approved the Target Area, and no
postcard ever goes to a home that asked not to be mailed or that the same
company mailed within the frequency cap. Lob sending itself is relay 04; this
relay builds the gates relay 04 must pass through.

## Decisions (owner-confirmed earlier)

- Frequency cap: 90 days per address, **per company (tenant) across all
  brands**, overridable per Target Area (`frequency_cap_days`).
- Tech creates Target Areas; **only Office (or super admin) approves and sends**.

## Assumptions made in this relay (flag if wrong)

1. **Approval flow:** Draft → *Submit for approval* (the creator or Office) →
   Pending → Office **Approves** (→ Approved, frozen) or **Sends back** with a
   reason (→ Draft). Office may approve a draft directly, without submitting
   it first. An approved area can be **archived**; nothing reopens an approved
   area (copy it instead, later).
2. Every status change is logged (`target_area_events`: who, what, when, note).
3. **Suppression list is per company**, across all brands by default; an
   entry may optionally be limited to one brand. Reasons: do not mail,
   existing customer, complaint, returned mail, other. An entry can expire
   (e.g. "existing customer until 2027-06").
4. **Anyone in the company can add** a suppression (a tech at the door hears
   "please don't mail me"); **only Office removes** one.
5. Suppressions match a home by parcel, or by normalized street + ZIP when
   typed without picking a parcel, so a typed entry still blocks the home.
6. **Frequency cap window:** a home is blocked if the same company has a
   mailing to it (any brand, not cancelled) within *cap days* before or after
   the planned mail date; the cap used is the Target Area's (default 90).
7. Mailing records (`mailings`, `mailing_recipients`) are created now so the
   cap has history to check; relay 04 fills them when it sends through Lob.
   Mailing names: `{AREA}-S{n}`.

## Status

Built in PR #13 (see CLAUDE.md "Approval, suppression, frequency cap").

## What gets built

| Piece | Where |
| ----- | ----- |
| Approval state machine + event log | `app/TargetAreas/Approval`, `target_area_events` |
| Suppression list | `suppressions`, `App\Suppression\*`, page `/suppressions` |
| Mailing history (for the cap) | `mailings`, `mailing_recipients` |
| Eligibility (who would actually be mailed, and why not) | `App\Mailing\Eligibility` |
| UI | detail page: status, Submit / Approve / Send back / Archive, history, mailing check; map preview marks blocked homes |

## Eligibility

For a Target Area and a planned mail date, every included home is one of:

- **eligible**
- **suppressed** (reason, which entry)
- **recently mailed** (by which mailing, on what date; any brand of the company)

The detail page shows the counts and the blocked homes; the CSV gains a
`status` column. Relay 04 sends only to `eligible`.
