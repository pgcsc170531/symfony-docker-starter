---
title: Students & Guardians
route: app_tenant_student, app_tenant_parent_index, app_tenant_parent_family, app_tenant_parent_edit, app_tenant_parent_children_add, app_tenant_parent_notices, app_tenant_parent_reset_login
scope: tenant
roles: ROLE_ADMIN, ROLE_BURSAR, ROLE_STORE, ROLE_ADMISSION_OFFICER
summary: The pupil directory, a pupil's profile, the guardians on file and their parent-portal logins.
---

# Students & Guardians

## The student directory

Open **Admissions → Students**.

- Filter by class or finance status (for example, only pupils who owe), or search by name or admission number.
- The **finance status** column shows Cleared or the exact outstanding amount.
- **Export** downloads the currently filtered list as a spreadsheet.
- Row actions: **View profile**, **Print letter**, **Finance**.

## A pupil's profile

The profile is the master record: personal and academic details, guardian contact, medical notes and the financial overview.

- **Edit profile** corrects any mistake (name spelling, date of birth, class).
- **Photo** uploads or replaces the passport picture.
- **ID Card** generates a printable identity card.
- **Pay now** jumps to the Payment Terminal for this pupil.
- **Full history** opens the pupil's ledger across all terms.

> A pupil's class matters: every invoice, register and result belongs to the class they sit in. Move a pupil to another class in the pupil form — never create a duplicate pupil.

## Guardians and families

Open **Admissions → Parents** (or **Guardians**).

- One guardian record can hold several children — a family pays and logs in once.
- **Family** shows the children linked to that guardian.
- **Reset login** re-issues a parent-portal password or sign-in link when the parent has forgotten theirs.
- **Notices** shows the messages sent to that guardian.

A pupil with no guardian linked cannot be contacted by reminders, and shows under **No guardian assigned** in the debtors report. Fix the pupil's guardian rather than the parent's account.

## Parent portal logins

| How the pupil came in | Username | Default password |
|---|---|---|
| Manually admitted with an email | The email address | `parent` |
| Quick Enrolment / bulk CSV import (no email) | Phone number + `@edus.ng`, e.g. `8036249925@edus.ng` | `12345678` |
| Applied online through `/apply` | Their own email | They chose it |

Tell every parent to change the password on first sign-in — a default password is a known password, and the portal shows a child's fees.
