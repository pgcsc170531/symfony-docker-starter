---
title: Report Cards & Results Reports
route: app_tenant_reports_hub, app_tenant_report_student, app_tenant_report_teacher, app_tenant_report_form_teacher, app_tenant_report_hod, app_tenant_report_year_group, app_tenant_report_admin, app_tenant_report_class_print, app_tenant_report_broadsheet, app_tenant_report_performance, app_tenant_report_shared, app_tenant_report_archive, app_tenant_result_printing, app_tenant_term_remark
scope: tenant
roles: ROLE_ADMIN, ROLE_TEACHER, ROLE_HOD
summary: Every results report — teacher, form teacher, HOD, year group, broadsheet, performance pack and the pupil report card.
---

# Report Cards & Results Reports

Open **Teaching → Reports** (the reports hub).

## What each report answers

| Report | Question | Who opens it |
|---|---|---|
| **Teacher's mark sheet** | How did my class do in my subject? | Subject teacher |
| **Form teacher's sheet** | Is this class complete across all subjects? | Form teacher |
| **HOD's subject report** | How did my department perform across classes? | HOD |
| **Year-group status** | Which classes and subjects are still outstanding? | Year group master |
| **Administrator's overview** | How much of the school has finished entry? | Admin |
| **Pupil report** | This child's subjects, scores, grade, position, remark | Admin, form teacher, parent (own child) |
| **Class broadsheet** | Every pupil × every subject, with positions | Form teacher, admin |
| **Session transcript** | Full history across sessions, for transfer | Admin |
| **Whole-school performance** | Class and subject comparisons, with a shareable pack | Admin, proprietor |
| **Result printing** | Print or preview a class's result sheets | Admin, form teacher |

## The report card

1. Open the pupil's report and **preview** it — the preview and the printed card are the same document.
2. **Print / PDF** produces the A4 card.
3. **Email** it to the guardian, or **share** it as a link when the parent does not use the portal.
4. A shared link carries a token, expires and can be revoked from the same screen.

Each issued card carries a short code and a QR in the footer. Anyone holding the paper can open `/verify/<code>` to confirm the school issued it, for which pupil and term — without seeing any marks.

## Term remarks

Form teachers write each pupil's remark under **My Class → Term Remarks**. Remarks print on the card; write them before releasing results.

## Hiding position or attendance

The school's own preferences live in **System → Settings → Report card**. A school can hide class position for nursery/primary classes, or hide attendance. These are school settings, not per-card edits.
