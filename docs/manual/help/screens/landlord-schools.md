---
title: Schools
route: landlord_school, app_landlord_school
scope: landlord
roles: ROLE_SUPER_ADMIN
summary: Create a school, edit it, manage its Paystack settlement account and the per-school online payment switch.
---

# Schools

Open **Schools** in the landlord console for the list of tenants.

## Creating a school

**New school** registers the school, creates its database with a session, term, grading scale and the owner login, and starts a trial subscription when a trial plan exists.

## Editing a school

Open a school → **Edit school**.

- **Identity** — name, active flag, owner name/email and password.
- **Subdomain** is read-only: it is the school's address, already printed on documents.
- **Payments card** — the school's settlement bank details, its Paystack subaccount (`ACCT_…`) and our split (kept at 0 — the school receives its full fee).

## The per-school online payment switch

The Payments card carries **Online payment is ON/OFF for this school**.

- **Deactivate online payment** — no parent can pay this school online (school fees and the admission form fee), and the school's Paystack subaccount is set inactive. Bank transfer with proof of payment keeps working.
- **Reactivate online payment** — the flag returns to on and the subaccount is set active again. The school's own choice is preserved throughout.
- The card reports Paystack's own `active` flag; if Paystack did not confirm a change, toggle again to retry.

## Subaccount divergence

If the school changes its bank details after the subaccount was created, the card shows **Out of sync** — Paystack keeps paying the old account until you re-register the subaccount from the same card.

## Deleting a school

**Danger zone → Delete this school permanently** removes the record, its subscriptions and its database. It needs the subdomain typed to confirm. To stop a school temporarily, switch **School is active** off instead.
