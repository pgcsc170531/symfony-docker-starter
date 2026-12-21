# Edus School SaaS — Feature Catalogue (School Portal)

> A complete, multi-tenant school management platform. Every school gets its own
> private database and branded portal, covering admissions, academics, finance,
> store, results, approvals and a parent portal — all in one place.

---

## 1. Dashboard & Quick Setup

### 📊 Smart Dashboard
A single screen that tells you the health of your school at a glance — total
students, money invoiced vs. collected (outstanding debt), today's cash intake,
low-stock alerts, unpaid invoices and your SMS wallet balance. New schools are
greeted with a guided onboarding checklist.

### 🚀 6-Step Onboarding Wizard
Launch a new school in minutes. A step-by-step wizard takes you through identity
and logo, automatic class-structure generation (primary / secondary / tertiary
presets), the academic calendar, fee items and fee pricing — so you're ready to
operate on day one.

### 🎨 School Branding & Settings
Customise your school's identity: name, logo, hero image, colours and the public
website content that parents and visitors see on your own subdomain.

---

## 2. Admissions & Student Records

### 🎓 Student Registry
A searchable, filterable student directory with pagination, debtor/cleared
filters and split academic-vs-store debt badges. Drill into each student's
finance ledger and full profile (siblings, guardian, photo), edit details,
print ID cards, and export the whole directory to CSV.

### 📝 Admissions & Enrolment
A complete admission workflow: find or create the parent/guardian (with their
own login), register the child, auto-generate admission numbers and enrolment
records, apply discounts, and print a professional admission letter. Nigerian
state and LGA dropdowns are built in.

### ⚡ Bulk Enrolment
Onboard hundreds of students at once — either through a manual grid or by
uploading a 12-column CSV. The system matches class names automatically, creates
parent accounts and can auto-generate invoices for every new student. Families
are matched by phone number, so a second child uploaded in a separate file lands
under the same parent account instead of creating a duplicate.

### 📝 Online Applications (Public)
Parents apply on the school's own subdomain before they are customers: they
register with an email, add one child or several, pay the application fee by
transfer and watch the status. The office reviews each application, accepts it —
which creates the student — or sends it back with a reason. Accepted applicants
then follow the same application inside the parent portal without a second
account, and the application fee has its own report in Finance.

### 📈 Mass Promotion
End-of-session promotion in a few clicks: select students, promote them to the
next class, mark repeaters, and auto-bill each student for the new session.

---

## 3. Academic Structure & Administration

### 🗓️ Sessions & Terms
Manage academic sessions and terms with single-active enforcement — starting a
new session or term automatically deactivates the previous one, so billing and
results always point at the right period.

### 🔄 Term Rollover Wizard
Start the next term in one screen: create or pick the term, activate it, copy the
previous term's fee schedule with a live percentage preview, and bill the roll.
Earlier-term arrears are shown and never moved. A pupil already on the roll is
billed as **returning** — one-time new-intake items (uniform, books, ID card) are
never charged twice. Subject and form teachers carry over to the new term, and
HODs and Year Group Masters carry over into the new session. A term created in
error can be deleted when it is inactive, has no confirmed payment and no school
records.

### 📚 Classes (Smart Creator)
Create entire class levels in seconds: enter "JSS 1" and the number of arms and
the system generates `JSS 1A`, `JSS 1B`, `JSS 1C`… automatically.

### 📂 Year Groups
Group the arms of a level (e.g. all of JSS 1) under a single year group and
assign the classes into it — the foundation for form-teacher and year-group
workflows.

### 🏛️ Departments
Create academic departments (Sciences, Arts, Business, Islamic Studies…) to
organise subjects and define the span of control of each Head of Department.

### 📚 Subjects
Build your subject catalogue with codes and department assignment — the building
blocks of timetabling, teaching and results.

### 🗂️ Class Subjects
Decide which subjects each class offers per session, and tag them as **core** or
**elective** — so teachers only ever see the subjects that matter for each class.One subject can be assigned to many classes in a single pass.
### 🏅 Grading Scale
Define your own grading system (A1–F9, WAEC, NECO or custom) with score ranges,
points and remarks. Grades are applied consistently across entry, reports and
analytics.

### 👥 Staff Accounts
Create staff login accounts with role-based access (Principal, Bursar, Store
Keeper, Teacher) in seconds — one at a time, or the whole staff list from a CSV.
Each imported account gets a temporary password that must be changed at first
sign-in, and every user can update their own email and password without asking
an administrator.

### 🧑‍🏫 Staff Assignments
Assign staff to academic roles with one click each: **Form Teacher**, **HOD
(Department Head)**, **Year Group Master** and **Subject Teacher** — with smart
search and duplicate protection. A single teacher can be given several classes
at once.

---

## 4. Examinations, Results & Approvals

### 📝 Result Entry
A fast, friendly score-entry terminal for teachers. Each subject carries **two or
three CA tests** — the school sets the number once, in Settings — plus the exam
and, where relevant, a practical. Save drafts, submit for approval, download an
Excel template and bulk-import scores from it. Results lock after submission
until an authorised unlock. A blank score sheet can be printed for the class with
exactly the same columns and maxima as the screen.

### ✅ Multi-Stage Approval Workflow
A four-stage result sign-off that matches real school governance:
**Teacher → Form Teacher → HOD → Year Group Master**. Each level confirms,
approves or rejects; rejections automatically unlock the result for rework, and
HODs/Admins can unlock results for re-editing at any time.

### 📊 Reports & Analytics
A full reporting suite for every stakeholder:
- **Teacher mark sheets** — one class and subject with totals and grades.
- **Form Teacher broadsheets** — the whole class across all subjects, with
  averages and position.
- **HOD subject masters** — a subject across every arm, with class averages.
- **Year Group status boards** — approval progress for the entire year group.
- **Admin dashboard** — school-wide grade distribution (A1–F9) and averages.
- **Student/Parent result sheet** — individual results per term.

---

## 5. Finance & Billing

### 💳 Payments & Receipts
A complete payment engine: search a student, generate academic invoices, take
**cash** payments or generate **bank-transfer slips**, verify payment reference
codes, confirm with automatic SMS to the parent, and print receipts (including
walk-in store receipts).

### 🧾 Invoicing (Academic & Store Ledgers)
Two dedicated ledgers — **Academic Fees** and **Store Sales** — with status and
search filters, per-student invoice generation and detailed invoice views.

### 💰 Fee Schedule
A clear fee-schedule matrix showing what each class level pays per term, with
recurring vs. one-time totals. A level is priced once — the amount applies to
every arm of it, so JSS 1 does not need to be priced three times.

### 📮 Fee Reports & Debtors by Guardian
Collections, class-by-class totals, a payments register, reconciliation, a
fee-versus-expenses matrix, discounts and application fees — each exportable to
CSV or PDF. The debtors report lists **one row per family**, with the total owed
across all their children and a drafted reminder the bursar reads before sending.

### 📋 Fee Items & Structures
Define chargeable line items (tuition, books, uniform) and assign them with
amounts to classes and terms — the pricing engine that drives every invoice.

### 🎖️ Scholarships & Discounts
Create discount rules (e.g. "Staff Child") and assign them to students with
duplicate protection. Discounts are applied automatically at billing time.

### � Online Payments (Paystack)
Where the school enables it, a parent pays from the parent dashboard or the
invoice by card or bank transfer. The payment confirms itself, settles the bill
and the receipt is ready — and the bank-transfer slip flow stays available.

### 💰 Advance Payments (Family Credit)
Record money a family paid ahead, with proof of payment. Credit is drawn against
a bill at the payment terminal (one draw, one receipt); reversing a draw returns
the credit automatically.

### ↩️ Refunds
Online refund requests are approved and settled with a bank-transfer reference —
nothing is refunded silently.

### 📤 Fees Import
Bring opening balances in from a CSV, with batch history and duplicate protection.

### 📒 Daily Income Statement
A day-by-day cash book: every receipt with the pupil's name, admission number,
class, invoice and channel, and every expense with its sub-head (category),
description, payee and method — with daily and period totals. Advance draws are
not listed; the cash arrived when the advance was recorded.

### 💸 Expenses
Record day-to-day expenses with category, payee, payment method and an uploaded
receipt — record on one tab, read the register and totals on the other, with
search, category and date filters.

### 📈 Income & Expenditure
A date-range statement that splits income into academic fees vs. store and subtracts
expenses, so the school sees its true net position — surplus or deficit. Earned,
settled and received are shown side by side, and the income stream report
reconciles to the bank.

### 🎖️ Discount & Application Fee Reports
See what was waived by rule, class and state, and track every application fee by
status and channel.

### 💳 SMS Wallet
Top up your school's messaging credit wallet, track balance and transactions,
and submit proof of payment for approval.



---

## 6. Store & Point of Sale

### 📦 Store Inventory
Manage products with stock levels and optional class-level targeting, with CSV
bulk import and duplicate prevention.

### 🛒 Point of Sale
A full POS terminal: search a student, build a cart with class-relevant items,
then check out either as a **student charge** (added to their store ledger) or a
**walk-in cash sale** (instant payment with automatic stock deduction).

---

## 7. Communication & School Website

### 📅 School Calendar & Events
Manage the school calendar and events, including Excel import, flash-notice
flags, and one-click **notify** to push announcements to parents.

### 🌐 Public School Website
Every school gets its own public website on its own subdomain — home page, about,
admissions and contact — automatically rendered from your branding and content,
so prospective parents always see a professional face.

---

## 8. Parent Portal

### 🏠 Parent Dashboard
Give parents their own login to see their children's invoices, payments and
urgent school notices at a glance.

### 📅 Parent Calendar
Parents can view the school calendar month by month.

### 💳 Child Finance
Parents can view each child's fee ledger and pay via bank-transfer slip, with
ownership verified so each parent only sees their own children.

### 📝 Applications & Results
A parent follows every application they have submitted from the same portal —
status, any reason it was sent back, and what to do next — and reads each
child's released result card once the school publishes it.

---

## 9. Attendance, Behaviour & Welfare

### 🖋️ Daily Attendance Register
The form teacher marks every pupil present, absent, late or excused in one
tap-per-pupil pass. A mark changed after the register was saved is logged, so an
altered register can always be explained. "Times school opened" counts registers
actually taken — a day nobody marked is reported as missing, never counted as a
full house.

### 🎭 Behaviour Ratings
Rate each pupil per term against traits your school controls (readiness,
participation, conduct…). Traits can be hidden without deleting the ratings
already recorded, and an unrated pupil is printed as unrated rather than as a
zero.

### 💬 Form Teacher Remarks
A suggestion list drawn from the term's own marks and attendance, edited by the
teacher before it reaches the card. Nothing is auto-generated copy sent as-is.

---

## 10. Transcripts, Archive & Verification

### 📜 Transcripts & Batch Printing
A transcript collects every term a pupil has spent with the school on one page,
for the school they are moving to. A whole class can be printed in one pass at
the end of term, and every card issued is kept in an archive so a replacement is
never rebuilt by hand.

### 🔗 Documents That Verify Themselves
Report cards, fee statements, term summaries, performance packs, admission
letters and receipts carry a short code and a QR. A public verification page
confirms the document is genuine — the school, the class and the term, and
nothing about the pupil's marks — with no account needed.

### 📄 Admission Letter & School Documents
The provisional admission letter is an A4 PDF with the fee breakdown for the
entry class and term and your school documents appended. Rules, policies and
forms are published on your website and can be attached to the letter.

### 🔒 Share Links
A 30-day link to one child's card, for a family with no portal account, so the
office never hands a password to anybody.

---

*Everything runs in one secure, multi-tenant platform — each school isolated in
its own database, with role-based access for principals, bursars, teachers,
store keepers and parents.*
