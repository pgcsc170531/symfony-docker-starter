---
title: Verifying a Document
route: app_tenant_verify, tenant_fee_report_verify, tenant_statement_verify, app_tenant_report_performance_verify
scope: tenant
roles: ROLE_ADMIN, ROLE_BURSAR, ROLE_TEACHER
summary: What the QR code and short code on every issued document prove — and what they never show.
---

# Verifying a Document

Every document Edus issues carries a short code and a QR in the footer. Anyone holding the paper can check it is genuine without an account — and without seeing the contents.

| Document | Open / scan | Confirms | Never shows |
|---|---|---|---|
| **Report card** | `/verify/<code>` | Issued by this school, for this pupil and term | Marks, grades, position |
| **Fee statement / term summary** | `/verify/fee-report/<code>` | Issued by this school, type, period, issue date | Any amount or balance |
| **Whole-school performance** | `/pv/<term>/<year-group>/<code>` | The pack is genuine for that term and year group | Individual pupils' results |

## Shared links are different

A **shared** report card or performance link (`/r/…`, `/p/performance…`) carries a random token that **expires and can be revoked**. The verification code on the printed footer is permanent, so a copy already filed with a bank or an inspector keeps validating after the share link has died.

## If a code does not resolve

- Check the code was typed correctly — codes deliberately have no `O`, `0`, `I` or `1` characters.
- If it still fails, the document was not issued by this school.

Verification pages are excluded from search engines and never cached.
