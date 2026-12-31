---
title: Academic Structure
route: app_tenant_academic, app_tenant_session, app_tenant_term, app_tenant_classroom, app_tenant_year_group, app_tenant_department, app_tenant_subject, app_tenant_class_subject, app_tenant_grading_scale, app_tenant_behaviour_trait
scope: tenant
roles: ROLE_ADMIN, ROLE_HOD, ROLE_TEACHER
summary: Sessions and terms, classes and arms, departments and subjects, grading scale and behaviour traits.
---

# Academic Structure

Results, attendance and the report card all depend on this frame. Build it top to bottom and before the term starts.

## Sessions and terms

Open **Administration → Academic**.

- A **session** is an academic year (`2026/2027`); each session has its terms.
- **Exactly one term is active.** It is what the dashboard shows and what new invoices and registers attach to.
- At the end of a term, use the **rollover wizard** to create and activate the next term, copy the fee schedule and bill the roll.

## Classes and arms

Open **Administration → Classes**.

- Enter a level (`JSS 1`) and arms (`A, B`) to generate **JSS 1 A**, **JSS 1 B**.
- One class = one arm. Never create two classes with the same name.
- The order of classes drives the order in the fee matrix and reports.

## Year groups

Open **Administration → Year Groups**. A year group gathers the arms of one level (JSS 1 A + JSS 1 B = *JSS 1*). The year-group master approves results for the whole group and the performance report compares arms.

## Departments and subjects

1. **Departments** — Sciences, Languages, Humanities…
2. **Subjects** — name, short code, department; assign one **HOD** per department.
3. **Class subjects** — open **Teaching → Class Subjects** and mark each row *Core* or *Elective*. This is where a subject becomes teachable for a class.

## Grading scale

Open **Teaching → Grading Scale**. Each band carries a range, grade letter, grade points and remark.

- Bands must not overlap or leave a gap: a total in a gap prints no grade.
- Order the bands highest to lowest.

## Behaviour traits

Open **System → Settings → Behaviour Traits**. These are the qualities a form teacher rates each term. Use the move arrows to set the order printed on the report card.
