---
title: Bulk Import (Quick Enrolment & CSV)
route: app_tenant_quick_enroll, app_tenant_fee_import, app_tenant_staff_import
scope: tenant
roles: ROLE_ADMIN, ROLE_BURSAR, ROLE_ADMISSION_OFFICER
summary: Bring a whole school in from a spreadsheet — pupils, fee schedules and staff.
---

# Bulk Import

For more than a handful of records, import a CSV instead of typing one by one.

## Quick Enrolment — pupils

Open **Admissions → Quick Enrolment**.

1. **Download the CSV template** and open it in Excel or Google Sheets. Do not rename or reorder the headers.
2. Fill one row per pupil:
   - **First name / Last name** (required), **Middle name** (optional), **Gender** (`M` or `F`).
   - **Date of birth** as `YYYY-MM-DD` — `2015-01-01`, not `1/1/2015`.
   - **Class name** exactly as it exists in the school (e.g. `JSS 1A`, not `JSS1 Gold`).
   - **Parent name / Parent phone** — used to create the guardian login.
   - **Admission number** can be left blank; Edus will generate one.
3. Choose the term and tick **Generate bills?** to invoice every pupil in the same pass.
4. Upload the file and process. The result screen reports every row imported and every row rejected with the reason.

> Rejected rows never stop the valid ones. Fix the rejected rows and upload just those again.

## Fee schedule import

Open **Finance → Fee Schedule → Import**. Use it to load a whole term's prices at once (the template is downloadable from the same screen). The import can be reversed from the same page if it was committed with the wrong figures.

Importing the same term twice creates a second schedule batch — check the previous batch first.

## Staff import

Open **Administration → Staff → Import** (or **Bulk import CSV**). Staff accounts need a name, email and role; the role decides which menus they see.

After any bulk import, check **Admissions → Students** and **Finance → Invoices** for the imported count before you announce the work as done.
