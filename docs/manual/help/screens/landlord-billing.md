---
title: Landlord Billing & Subscriptions
route: landlord_subscription, landlord_payment_ledger, landlord_virtual_accounts, landlord_credit_request, app_landlord_dashboard
scope: landlord
roles: ROLE_SUPER_ADMIN
summary: Subscription registrations, invoices, reminders, the revenue ledger and dedicated accounts.
---

# Landlord Billing & Subscriptions

## The dashboard

The landlord dashboard summarises schools, subscriptions and money due.

## Subscription registrations

Open **Subscriptions → Pending / Registrations**.

- Each row shows the declared pupil count from the school, the counted roll, the variance and the invoice.
- Use the inline **Pupils counted** form to record the verified roll — a variance beyond tolerance can be invoiced separately (supplementary invoice, Standard plan only).
- **Invite** emails a term-registration link to a school that has not registered yet.

## Invoices and the revenue ledger

Open **Subscriptions → Invoices**.

- Search by school or reference, filter by status, and see collected vs outstanding totals.
- **Remind** sends the school a payment reminder.
- **Verify** activates the subscription for a manual/transfer payment. This is the same activation path the Paystack callback and webhook use.

## Payment ledger & dedicated accounts

- **Payment Ledger** — the platform's cash position, including cash held at Paystack and payouts to schools.
- **Dedicated Accounts** — the directory of Paystack virtual accounts issued to families, and which school owns each customer code.

## Credit requests

Open **Credit requests** to approve or reject requests for wallet/billing credit from schools.

> Payouts: run `php bin/console app:payments:payout` to send a school's accrued fees out of the Paystack balance to its registered bank account.
