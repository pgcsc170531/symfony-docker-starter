# EDUS Marketing & Training Knowledge Base

Code-verified product reference for marketing and training content. Describe only
the shipped behaviour below; roadmap proposals and unimplemented concepts are
identified explicitly.

## Product at a glance

EDUS is a school operating system for Nigerian schools. The public site describes
one private portal per school and says each school has its own database. The tenant
product includes admissions, fee and payment operations, teaching and results,
school records, a store, and a parent portal.

## Roles and what they do

Tenant security is role-based, with some academic duties attached through staff
assignments:

| Role / assignment | Verified access |
|---|---|
| Tenant super administrator / proprietor | Inherits administrator access; school system settings, wallet and subscription are in the System section. |
| Administrator | Inherits bursar, store and teacher access; manages school administration and can access reports and results. |
| Bursar | Fee schedules, fees import, invoices, payment terminal and fee reports. |
| Store | Store inventory, POS and store-sales ledger. |
| Teacher | My Class, Result Entry and Reports. |
| HOD / Form Teacher / Year Group Master | Subject and class review work is based on the staff's department, class or year-group assignment; the approval stages are ordered. |
| Admission Officer | A narrow admission role; it does not inherit administrator or finance access. |
| Parent | Parent portal for linked children, bills, payments, receipts, applications and results. |

These are the roles in the current security hierarchy, not proposed Principal or
Vice Principal roles. `docs/architecture/PRINCIPAL-ROLE-DESIGN.md` is explicitly
a proposal, not a description of shipped capabilities.

## Verified workflows and capabilities

### Fees, invoices and payment

- The bursar can issue an academic invoice for an enrolled student from the active
  term's fee structure. The academic and store ledgers are kept separate.
- The parent can review invoices and receipts in the portal. When online payment is
  available, the invoice offers **Pay online**. The online attempt is verified by
  the server/provider before settlement; the return-to-browser URL alone is not
  treated as proof of payment.
- Parent bank-transfer payments can use Paystack Dedicated Virtual Accounts (DVA).
  The parent sees **Pay by transfer** and, when there is no active account, can
  choose **Create my transfer account** after giving explicit consent. The
  account is issued in the guardian's name and is intended for school payments,
  not as a wallet. A transfer matching the payment intent can settle the invoice;
  unmatched or differently sized credits are visible for assignment by the
  school.
- A DVA is only available when the gateway is configured and the school has a
  Paystack subaccount. Some provider business categories may require identity
  validation; the BVN is not stored, while only its final three digits are kept
  when validation is performed.
- Staff-side exact navigation labels include **Finance**, **Fee Schedule**,
  **Fees Import**, **Invoices**, **Payment Terminal**, **Verify Payments**,
  **Unmatched Transfers**, **Advance Payments**, **Refunds**, **Discounts** and
  **Payment Register**.
- Invoice actions include **Manage**, **Record payment**, **Get payment slip** and
  **Pay online**. Parent finance includes **Pay Now** or **Pay by transfer**,
  depending on the page and available payment methods.

### SMS and reminders

- SMS delivery is implemented through Termii in `NotificationService`.
- Verified event-triggered SMS categories are **enrollment**, **fees** (including
  a payment-confirmation message) and **calendar**. School notification toggles
  and the platform SMS wallet are checked.
- This is not a claim that EDUS sends scheduled fee-reminder SMS. The **Outstanding
  Fees** report can export a reminder CSV, and the bursar can open a prefilled
  **WhatsApp reminder** for a family. The template explicitly says the message
  opens in WhatsApp and is not sent automatically.
- Other exact reminder/report actions include **Export reminders**, **Call
  guardian**, **WhatsApp reminder**, and **Print**.

### Finance reports and exports

- **Payment Register** supports search, dates, class and method filters, and an
  **Export CSV** action. The CSV represents payment-register rows and current
  filters; it is not an immutable event history.
- **Outstanding Fees** groups debt by family and offers **Export reminders**.
  The CSV includes guardian, phone, pupil/children, outstanding amount and a
  prefilled message.
- Other available report labels include **Fee Reports**, **Daily Collections**,
  **Income Stream**, **Collections by Class**, **Outstanding Fees**,
  **Reconciliation**, **Online Payments**, **Class Fee Status**, **Expense
  Register**, **Income & Expenditure**, **Discount Report** and **Application
  Fees**.

### Results and broadsheets

- The subject teacher enters scores and can download a CSV template or import a
  CSV. Result submissions proceed through form-teacher confirmation, HOD approval
  and year-group final approval. The backend enforces the order.
- A Form Teacher can open **Reports** → **Form Teacher Broadsheet**, choose an
  assigned class/term, and review pupils' subject totals, grades and averages
  across the class.
- Other role-specific report cards include **Teacher Report**, **HOD Subject
  Master**, **Year Group Status**, **Admin Dashboard**, **School Performance** and
  **Marking Scheme** when the user's assignments/role allow them.
- **Report Archive** records issued report cards and transcripts with
  fingerprints. This is a report-document archive, not a financial activity log.

## Audit-log claim: not verified as a shipped feature

There is no discovered tenant **Audit Log** screen, audit-log entity/controller,
or audit-log CSV-export route in the inspected code. The name
`authority_action_log` appears in the Principal role design proposal, which says
that log would be part of a proposed feature. It must not be marketed as already
built or described as “tamper-proof.” Existing payment CSV exports and report
archive fingerprints do not establish that claim.

## Exact public CTA

On the public site at [edus.ng](https://edus.ng), the main CTA is **Try a Term**.
It opens the site's prefilled WhatsApp enquiry for trying EDUS for a full term.
The hero also offers **View Live Demo**; **Sign In** is a separate navigation
action. Keep the CTA label **Try a Term** rather than inventing a free-trial
guarantee.

## Tour and test evidence

The reusable tour manifests in `docs/tours/` use selectors grounded in current
Twig links, forms and labels. No checked-in Playwright spec/config/script was
found. The repository has role walkthrough instructions and run records in
`docs/playbooks/`; these describe using the VS Code integrated browser rather than
providing executable Playwright test files.

## Code and template references

- [Tenant roles and access rules](../config/packages/security.yaml)
- [Tenant navigation and sidebar labels](../templates/base.html.twig)
- [Invoice creation and academic/store ledger routes](../src/Controller/Tenant/InvoiceController.php)
- [Paystack online payment and DVA routes](../src/Controller/Tenant/OnlinePaymentController.php)
- [DVA issuance and consent rules](../src/Service/Payment/VirtualAccountService.php)
- [Termii SMS service](../src/Service/NotificationService.php)
- [Fee-report CSV routes](../src/Controller/Tenant/FeeReportController.php)
- [Payment Register UI](../templates/tenant/report/fees/payments.html.twig)
- [Outstanding Fees UI](../templates/tenant/report/fees/debtors.html.twig)
- [Result workflow role documentation](./results/RESULT-ENTRY-ROLES.md)
- [Reports hub](../templates/tenant/reports/hub.html.twig)
- [Form Teacher Broadsheet UI](../templates/tenant/reports/form_teacher_show.html.twig)
- [Public marketing navigation and CTA](../templates/landlord/home/_nav.html.twig)
- [Playwright walkthrough standard](./playbooks/AGENT-PLAYWRIGHT-STANDARD.md)
