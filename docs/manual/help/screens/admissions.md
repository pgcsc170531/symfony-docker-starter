---
title: Admissions
route: app_tenant_admission, app_tenant_admissions, app_tenant_application
scope: tenant
roles: ROLE_ADMIN, ROLE_ADMISSION_OFFICER
summary: The admission desk — new admissions, the online application queue, admission numbers and letters.
---

# Admissions

Admissions covers two flows: families who applied online, and families that arrive at the office.

## The online application queue

Open **Admissions → Applications**.

1. Filter by status (draft, awaiting payment, submitted, under review, admitted, declined) or search by pupil/guardian name or reference.
2. Open an application to review the guardian, child and fee.
3. **The application fee has its own step.** A transfer shows *Awaiting confirmation* until a staff member checks the proof and confirms it. You can also reject it with a reason, or waive it for a member of staff's child.
4. When the fee is settled, press **Admit**. This creates the pupil, the enrolment and the term invoice in one step.

> Do not admit before the fee is confirmed. Admission is what creates the pupil record and the invoice — admitting on a promise leaves a pupil in the books and a fee nobody is chasing.

## New Admission (walk-in family)

Open **Admissions → New Admission**.

1. **Identify the guardian first.** Search by phone; if they already have a child in the school, continue with that parent.
2. **Enter the pupil.** Name, date of birth, gender, class, origin and medical profile.
3. Complete the admission. Use **Register sibling (same parent)** to add another child without re-entering the parent.
4. **Generate the first bill.** Newly admitted pupils do not have an invoice until you press **Generate now** on the pupil profile (or it is generated on admission where the class has a fee schedule).
5. Take the parent to the **Payment Terminal** to record cash or print a slip.

> Phone numbers are stored without a leading zero in imports and SMS fields — `8036249925`, not `08036249925`.

## Admission numbers

Open **Admissions → Admission Numbers** to change the automatic numbering pattern (for example `ADM/{YEAR}/{SEQ}`). The number is generated when a pupil is admitted; you can edit a single pupil's number from their profile.

## Admission letters

Print the provisional admission letter from the pupil profile or directory. It is populated with the school logo, guardian, admission number and class.
