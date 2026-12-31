---
title: Online Applications (public /apply)
route: app_tenant_apply
scope: tenant
roles: ROLE_ADMIN, ROLE_ADMISSION_OFFICER
summary: What a parent sees on the public application page, and where the schools settings for it live.
---

# Online Applications — the public `/apply` page

Parents can create their own portal account and apply for a child from the school's public website.

## The parent flow

1. The parent opens the school's address and clicks **Apply**.
2. They register with their email (or sign in), then verify the email address.
3. They complete the guardian details, then the child's details and the class applied for.
4. They pay the **application fee** — online where the school accepts online payment, or by transferring to the school account and uploading the proof.
5. They submit. The application appears on their dashboard and in the school's queue.

**Apply is always reachable**, even when admissions are closed. The page shows when admissions are next open instead of a dead end.

## Turning applications on

Open **System → Settings → Application Mode** (owner login):

| Setting | What it does |
|---|---|
| Accept online applications | Opens or closes the application form |
| Applications open / close | Dates shown to parents |
| Application form fee | `0` makes the form free; otherwise payment comes before the form |
| A bursar must review every application | Recommended — submissions go to the queue for approval |
| Notify bursar / SMS parent | Controls the notifications sent on each step |

> The application fee can be paid online only when the school has online payment switched on AND Edus has not switched it off for the school. When online payment is off, the parent sees the transfer instructions and uploads a proof — the admission fee flow still works.

## Reviewing applications

Open **Admissions → Applications** (see [Admissions](help/admissions)). Confirm or reject the fee, then **Admit** the pupil — that creates the pupil record, the enrolment and the invoice.
