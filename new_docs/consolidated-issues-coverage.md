# Consolidated issues: what was covered

This file answers `consolidated-issues.md` point by point: every issue in all 23 modules, whether it was valid, and what was done.
Work done on branch `people-ai-80-20`, finished 31 December 2026.

## In short

- **489 points fixed**, 7 were already fixed, 1 was not a real problem.
- **19 points are not done.** Most need a decision from you, or they are really new features. They are listed below.
- **68 points are new features** ("N" items in the document). They were not built, because the request was to fix the issues.
- Every fix was made by one agent and read again by a second one. The second agent corrected 33 of them.

## Points not done, and what they need

| Module | Point | Needs |
|---|---|---|
| 1 Payroll | H3 Ramadan bonus is never paid | Build N3 (an allowance HR confirms). **Staff are still not paid this bonus.** |
| 2 Login and settings | M3 Exchange rate not frozen on payroll runs | Do together with the USD/MVR salary split (N1) |
| 3 Super-admin | Two organizations (25 and 28) share the prefix SR | You choose which one changes |
| 6 People | L5 Any department member can answer the clearance form | Decide who may answer |
| 8 Talent | M12 Applicant files are not encrypted | Partly done; encryption needs new download routes |
| 9 Grievance | H8 Disciplinary action takes effect without approval | Build the approval steps (N4) |
| 9 Grievance | H9 Overdue and escalation never fire | Build the daily job (N3) |
| 9 Grievance | H11 Anonymous grievances still store who sent them | Build N6. **Do not promise staff anonymity until then.** |
| 9 Grievance | M8 Several settings screens do nothing | Decide: connect them or hide them |
| 9 Grievance | M9 Appeals gaps | On hold by your own rule 5 |
| 10 Files | H6 A new version becomes a separate file | Clashes with how WAI reads policy files; needs a design |
| 10 Files | H8 Employee documents are not encrypted | Every screen that opens a file must change with it |
| 11 Wisdom AI | M6 HR can't see that a policy file failed to load | Small new screen element |
| 12 Clinic | M9 What "View history" shows | Decide with the clinic |
| 12 Clinic | L3 An agency doctor's email works in one organization only | Decide; needs an organization choice at login |
| 13 SOS | L2 Old duplicate app addresses | Check the mobile app no longer uses them |
| 14 Accommodation | L1 Existing rooms that break the rules | HR must review and move people |
| 14 Accommodation | L2 Status words spelled differently | Do with N2; the mobile app depends on the spelling |
| 23 Support | H6 Ticket attachments saved in the employee's HR folder | Build N2 (separate ticket storage) |

## Fixed, but with something left open

These points are fixed. A smaller part of each still needs you, or old data still needs a look. The tables below mark every such part with **Left open**. The ones that matter most:

- **Final settlement and leave (4, H4):** settlement still pays only this work year's unused annual leave. The code records that as your HR policy, but your new rule 3 lets last year's days be used too. **Which one should a leaver be paid by?** Until you decide, a leaver may be paid too little.
- **Closed grievance and disciplinary cases (9, H5)** cannot be reopened by anyone. The Reopen action is a new feature (N1).
- **Old attendance data (5, C1 and H3):** 76 repeated day records and 37 night shifts with wrong hours in the local data need a manual review.
- **A case against the HR head (9, H6)** is not yet sent to the GM.
- **Workforce plans (16, M5):** a plan still open on 1 January can no longer be saved, because "next year" moves on. Finish open plans before the year changes.
- **Vacancy budgets (8, H3):** vacancies created before the fix keep their old figures.
- **Mobile app (13, M1):** the app must send a closing note when it closes an SOS.

## Checks

All checks ran on a separate copy of the database with test logins. No real mail, push message, AI call or cloud file was used.

**Automatic tests:** all 141 test files pass. 130 of them ran together. The other 11 rebuild sample data or need a clean setup, so they ran separately.

**In the browser (web portal):**

- 567 portal addresses were opened for each of four roles: HR head, department head, GM and Finance head.
- 303 full pages were opened as HR with a full set of sample data, to look for errors on the page. One old, harmless message remains: the form builder looks for an optional language file that doesn't exist.
- Whole flows were clicked through:
  - Payroll approval: Finance, then HR, then GM, after which the run locked by itself.
  - Final settlement: Finance, then GM, until finalized. The HR step was already approved in the sample data.
  - Leave: the department head's approval. It then waits for the next approver.
  - Budget approval by the GM.
  - Lists: Location History, Probation, Support, Announcements, SOS and the department head's preventive measures.

**Not checked:**

- The mobile app itself. Only the server side it uses was covered, by the automatic tests.
- Real mail, push messages, AI answers and cloud storage.
- Every button on every page. Most fixes were checked by tests and code review, not by clicking.

### Problems the final checks found, now fixed

- **Accommodation:** deleting an accommodation type gave a server error.
- **SOS (web):** the HR head could decide an alert before it was escalated to them. The phone already refused this.
- **Wisdom AI:** the question that crossed the monthly limit was paid for, but its answer was thrown away. It is now shown, and the next question is stopped.
- **Talent:** the check on who may send a contract for an HR position now runs first.
- **Incidents:** the "View all" preventive measures page for a head of department did not open at all.
- **Visa:** opening the nationality list with a wrong id gave a server error.
- **Duty roster and attendance settings:** a script error on page load stopped later code on the page.
- **Support, Announcements, Probation and SOS history:** these four lists always stayed empty on screen, because a general table setup ran before their own. They now show their rows.
- **Workforce planning:** the GM's View Manning page did not open. The GM can now open it, approve a budget and send it back.
- **Grievance:** the dashboard for a head of department did not open.
- **Wisdom AI:** training compliance now counts completions the same way as the Learning screens.
- **Payroll approval (GM):** the GM was asked to approve a payroll with blank totals and an error message. The GM now sees the totals. Pay per employee and the bank files stay with HR and Finance.
- **Final settlement (GM):** the GM is the last approver but could not open a settlement, so none could be completed. The GM can now open and approve the ones sent for approval.
- **GM dashboard:** payrolls and settlements waiting for the GM now come first in "To do". They were not shown anywhere on that page.
- **Final settlement figures:** settlements sent or finalized before the new figures were added counted service charge and leave twice on the review page. Amounts also printed in dollars under an "MVR" heading. Both are corrected. The stored amounts were not changed.
- **Location History:** it matched punches by the wrong id, so it could show **another person's location**, and planned times instead of real ones. Picking a date other than yesterday showed nothing. The mobile monthly schedule had the same wrong match. The page name also had a wrong capital letter, which would stop it from opening on the Linux server.
- **Onboarding assistant (AI):** the same question could be sent to the AI and paid for twice, because the list of colleagues changed order.
- **Demo reset:** sample leave now follows the new leave-year rules, so the reset passes its own check again.

About 20 older tests expected the behaviour from before your rules. They were updated to match the rules.

## Before going live

**31 database changes** (`database/migrations/2026_12_31_*`) have run on the local database only. Take a database backup first. These change or remove existing data:

| Migration | Effect |
|---|---|
| `0103` | Marks instalments with a blank status as Paid |
| `0301` | Switches off the logins of deleted employees |
| `0601` | Moves cleared leavers whose last day is still ahead back to Offboarding |
| `0702`, `0703` | Rewrites the visa month format and the visa "paid since joining" totals |
| `1301` | Recounts room inventory |
| `1702` | Old shared custom reports have no owner, so nobody sees them any more. The rows are kept. |
| `1801`, `1802` | **Delete repeated rows** in training and survey tables: same person and same day or question. Training keeps the older row, survey answers keep the newer one. The deleted row can hold a different value, so run the check below first. |
| `1803` | Clears the assigned person on tickets where that person does not exist |

Check for repeated rows before `1801` and `1802` (no result means nothing will be deleted from these two tables):

```sql
SELECT training_schedule_id, employee_id, attendance_date, COUNT(*), GROUP_CONCAT(status)
FROM training_attendance GROUP BY 1, 2, 3 HAVING COUNT(*) > 1;

SELECT Survey_emp_ta_id, Question_id, COUNT(*)
FROM survey_results GROUP BY 1, 2 HAVING COUNT(*) > 1;
```

### New daily jobs that delete data

- **Applicant data, every day at 03:30 (`applicants:purge-data`).** It removes the files and personal details of applicants who were never hired, once their retention or consent date has passed or if they refused consent. **This cannot be undone.** It starts by itself once the code is live, so first run `php artisan applicants:purge-data --dry-run`, which only counts the applicants it would clear.
- **Old notifications, every day at 03:40 (`notifications:prune`).** It deletes read or hidden notifications older than 90 days. Unread ones are kept.

### Wisdom AI settings on the server

Wisdom AI stops answering, or can't look up data, without these:

- `OPENROUTER_MODEL` must be set. There is no default any more. `anthropic/claude-haiku-5.5` is the suggested value.
- `DB_READONLY_USERNAME` and `DB_READONLY_PASSWORD` must belong to a database user that can only read. In production the data lookups refuse to run otherwise.
- Each organization now has a limit of USD 10 a month, unless you set another one in the admin console.

### Also

- Each organization should **name its SOS approvers** in the SOS settings. Until it does, the Security Manager is used.
- The mobile app must handle the new refusal messages, for example "a reason is required".


## Totals by module

| Module | Fixed | Already fixed | Not valid | Not done | New feature, not built | Points |
|---|---|---|---|---|---|---|
| 1. Payroll | 36 | 0 | 0 | 1 | 4 | 41 |
| 2. Login, permissions and site settings | 10 | 0 | 0 | 1 | 0 | 11 |
| 3. Super-admin console, demo and data setup | 19 | 0 | 0 | 1 | 0 | 20 |
| 4. Leave and Island Pass | 16 | 3 | 0 | 0 | 2 | 21 |
| 5. Time and attendance, rosters and overtime | 26 | 0 | 0 | 0 | 1 | 27 |
| 6. People: onboarding, transfers and exit | 25 | 0 | 0 | 1 | 1 | 27 |
| 7. Visa and expat documents | 28 | 0 | 1 | 0 | 1 | 30 |
| 8. Talent acquisition | 32 | 0 | 0 | 1 | 2 | 35 |
| 9. Grievance and disciplinary | 23 | 0 | 0 | 5 | 6 | 34 |
| 10. File management | 25 | 0 | 0 | 2 | 6 | 33 |
| 11. Wisdom AI | 12 | 0 | 0 | 1 | 5 | 18 |
| 12. Clinic | 23 | 0 | 0 | 2 | 5 | 30 |
| 13. SOS | 27 | 0 | 0 | 1 | 2 | 30 |
| 14. Accommodation, maintenance and housekeeping | 25 | 1 | 0 | 2 | 3 | 31 |
| 15. Chat, notifications, announcements and calendar | 27 | 0 | 0 | 0 | 0 | 27 |
| 16. Workforce planning and budget | 19 | 0 | 0 | 0 | 3 | 22 |
| 17. Performance | 21 | 0 | 0 | 0 | 6 | 27 |
| 18. Incidents | 22 | 0 | 0 | 0 | 6 | 28 |
| 19. Shop and shopkeeper | 13 | 0 | 0 | 0 | 2 | 15 |
| 20. Dashboards, reports and search | 13 | 3 | 0 | 0 | 1 | 17 |
| 21. Learning and development | 15 | 0 | 0 | 0 | 6 | 21 |
| 22. Survey | 15 | 0 | 0 | 0 | 3 | 18 |
| 23. Support | 17 | 0 | 0 | 1 | 3 | 21 |
| **All** | **489** | **7** | **1** | **19** | **68** | **584** |

## Every point, module by module

IDs are the ones used in `consolidated-issues.md`. "Reviewed" means a second agent read the change against the code.

### 1. Payroll

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| C1 | Final settlement cannot be sent for approval | Fixed | Yes | store() saved the settlement as 'review', and submit() refuses 'review', so approval rows were never created. store() now saves as 'draft' and deletes any existing FinalSettlementApproval rows. |
| C2 | Advance/loan instalments ignore the advance's currency | Fixed | Yes, corrected in review | New Common::recoverableInstalments() returns each instalment with its advance's currency (COALESCE(pa.currency,'USD')). |
| C3 | Bank sheets can pay twice and convert wrongly | Fixed | Yes | downloadBankAndCashSheets picks one sheet currency per employee: the account in the salary currency, else the first USD/MVR account, else the salary currency. Each employee goes on exactly one sheet. |
| C4 | Final settlement uses the wrong pay period | Fixed | Yes | Added Common::payrollPeriodContaining($date, $cutoff). It uses the payroll run's period rule: cutoff+1 to the next cutoff, with the cutoff clamped to the month length and no month overflow. |
| C5 | Friday shifts are paid at 2.5x instead of 1.5x | Fixed | Yes, corrected in review | fetchTimeAttendance now splits a premium day. The shift hours, min(day hours - recorded OT, shift length), are paid only at perHour x (multiplier - 1), so salary 1x + 0.5x = 1.5x. Extra hours keep otPayFormula at 1.5x once. |
| H1 | Payroll ignores overtime and holiday entitlement | Fixed | Yes | New Common::payrollOtEntitlement($employee) returns overtime, premium_day and premium_rates. **Left open:** Not done: the grid field paid_worked_public_holiday_and_friday is empty in every grid and has no UI, so it is not enforced (part of N2). |
| H2 | Normal shift on a declared public holiday is paid at 1x | Fixed | Yes | New Common::payrollPremiumDay() returns 'holiday' for public holidays (publicHolidayDates or resortholidays) and 'friday' for Fridays. |
| H3 | Ramadan bonus is never paid (three faults) | Not done |  | The three faults are confirmed. PayrollController (~line 2552) and FinalSettlementService call Aladhan with 'd M Y'. They read $employee->resort?->benefitGrid, which is not a relation, and compare religion === 'Muslim' although the column stores '1'. I did not fix them: rule 15 says the Ramadan allowance is added only when HR confirms it in a run (N3). |
| H4 | Ramadan bonus amount would be read as USD | Fixed | Yes | Added resort_benifit_grid.ramadan_bonus_currency (migration 0102, default MVR, guarded). The grid edit form has an MVR/USD select both in the Blade view and in the JS row it rebuilds when the rank changes. **Left open:** I did not change the grids holding 195 / 194.55, because whether those are USD amounts needs HR to confirm. |
| H5 | Ramadan bonus is not taxed | Fixed | Yes | In computePayroll, pensionAndEwt now receives the Ramadan bonus (display currency) together with the extra payments. That makes it taxable income for EWT while staying out of pension, which is still worked out on earned salary. |
| H6 | Final settlement deducts pension from foreign employees | Fixed | Yes | FinalSettlementService took 7% of the full monthly basic from everyone. It now uses the monthly run's rule: Common::isLocal only, on the pro-rated basic actually paid (pensionFormula, or proratedBasic × … |
| H7 | Approved paid leave can go unpaid | Fixed | Yes | fetchTimeAttendance: the allocation check is now used <= allocated (was <), and paid leave on the absent path adds 1.0 to the present-day count. |
| H8 | Unticked employees stay in the run and are paid | Fixed | Yes | saveEmployeesToPayroll runs in a DB transaction. It checks each employee's status (Active, Probationary or Resigned) and that casual employees match the run category (422 otherwise), then deletes PayrollEmployees rows that were … |
| H9 | Pay periods can overlap | Fixed | Yes | saveDraftPayroll: inside a DB::transaction with lockForUpdate, any same-category run of a different period that overlaps the new period is refused with 422. |
| H10 | Deductions can exceed pay, and are marked recovered anyway | Fixed | Yes | New capDeductions() in computePayroll and computeCasualPayroll cuts advance_loan, staff_shop, other, city_ledger and attendance_deduction, in that order, until deductions fit earnings, so net pay is never below zero (rule 4). |
| H11 | Advance approval can re-charge paid instalments and deduct rejected advances | Fixed | Yes, corrected in review | AdvanceSalaryController: Finance can act only after HR has approved, and GM only after HR and Finance have approved (422 otherwise). The GM step no longer resets every schedule row to Pending, so Paid rows stay Paid. |
| H12 | Rescheduling charges recovered money again | Fixed | Yes | New outstandingPrincipal() = request_amount - sum(Paid amount - interest_amount), used by paymentReschedule, paymentRescheduleCalculate and paymentRescheduleStore. |
| H13 | Mobile payslip shows the wrong net pay | Fixed | Yes | API PayrollController payrollDashboard, paySlipList (header and list), paySlipDetails and buildPayslipPdf now read the stored payroll_reviews net_salary and total_earnings, instead of recomputing allowance + basic - deductions. |
| H14 | Month-end last working day stretches the settlement period | Fixed | Yes | Fixed by the same shared period function as C4, which uses addMonthNoOverflow/subMonthNoOverflow. Checked in tinker: 31 Jan with cutoff 15 now gives 16 Jan to 15 Feb (31 days) instead of 15 Jan to 14 Mar (59 days). |
| H15 | Final settlement pays rejected and unapproved overtime | Fixed | Yes | The settlement's overtime now counts only rows with OTStatus = 'approved', split the way the run splits them: Friday at payroll.ot_multiplier_friday; |
| H16 | Final settlement undercounts days worked and mis-prorates tax | Fixed | Yes | Days worked now follow the run's rules. Each Present, On-Time, Late or ShortLeave row counts as its share of a shift (Common::payrollDayFraction). A HalfDayLeave row counts as 0.5. |
| H17 | Final settlement figures are trusted from the browser | Fixed | Yes, corrected in review | store() now works out every computed figure on the server through FinalSettlementService and converts it to the pay currency: basic, earned salary, overtime, pro-rated allowance rows, pension, EWT, loan recovery and notice … |
| M1 | A missed instalment is never collected | Fixed | Yes | Recovery (fetch, lock, dashboard and FSS through Common::recoverableInstalments) now takes every Pending instalment with repayment_date on or before the period end, oldest first, not only those inside the period. |
| M2 | A run can get permanently stuck | Fixed | Yes | persistComputed deletes each part's rows (and PayrollReviewAllowances) for employees no longer in the computed set. |
| M3 | Double click on approval can apply deductions twice | Fixed | Yes | approvePayroll locks the Payroll and PayrollApproval rows with lockForUpdate inside its transaction and checks them again. If the step was already actioned it returns 409 'This step was already actioned. |
| M4 | Employees with no attendance disappear silently | Fixed | Yes, corrected in review | fetchTimeAttendance now builds rows for every scoped employee. An employee with no roster and no punch gets no_paid_day: unpaid, with no fixed allowances, per rule 9 (allowances empty, extras only). |
| M5 | Emailed payslip shows City Ledger as the loan repayment | Fixed | Yes | payslip-view.blade.php: the advance row uses $deductions->advance_loan. The header shows the run currency ($currencyCode, passed with $usdToMvr from PayslipController). |
| M6 | Sharing a payslip says Payroll record not found | Fixed | Yes | sharePayslip now finds the run by the end-date or start-date month and year, the same lookup as showPayslip. |
| M7 | EWT breakdown shows wrong taxable income | Fixed | Yes | calculatePensionAndEWT breakdown loop uses $taxRate (the bracket rate) instead of the stale $rate variable. |
| M8 | Instalment amount accepts zero or negative | Fixed | Yes | AdvanceSalaryRepaymentTrackerController::update validates repayment_date (date_format:F Y) and amount (required/numeric/gt:0/max: the sum of the advance's Pending instalments). |
| M9 | Settlement writes a status the column does not allow | Fixed | Yes, corrected in review | payroll_recovery_schedule.status is enum('Pending','Paid'), so the 'Recovered' value was stored as ''. |
| M10 | Bank sheets can be downloaded for a draft run | Fixed | Yes | downloadBankAndCashSheets returns 422 unless the run status is approved or locked. |
| M11 | Re-saving a Benefit Grid changes who gets the Ramadan bonus | Fixed | Yes | The edit form's selected checks compared against all_muslims / local_muslims / locals, while the option values (and saved data) are all_muslim / local_muslim / all_local. |
| L1 | Any approval action other than reject approves | Fixed | Yes | approvePayroll validates action as required/in:approve,reject and payroll_id as required/integer. |
| L2 | Compliance records and notifications repeat on every save | Fixed | Yes | New PayrollController::newCompliance() creates a record only if no open record exists with the same employee, module and name, and returns null otherwise. |
| L3 | EWT brackets have one-rufiyaa gaps | Fixed | Yes | Common::ewtBrackets(): when a bracket's min is within 1 of the previous max, it starts at that max, so the brackets are continuous ([0-60000],[60000-100000],...). Tinker: calculateEWT(70000)=550. |
| L4 | Every run is treated as a monthly run | Fixed | Yes | saveDraftPayroll checks that the chosen period equals the cutoff cycle derived from the end date and PayrollConfig cutoff_day (default 15), and returns 422 otherwise. Pay maths stays month-based, matching the cycle. |
| N1 | Split salary payout between USD and MVR | New feature, not built |  | New feature, not a bug. C3 puts each employee on exactly one sheet; a ponytail comment in downloadBankAndCashSheets marks where a split payout would go. |
| N2 | Manager holiday work: pay or replacement day | New feature, not built |  | New feature. Groundwork only: the policy payroll.exempt_holiday_work ('day_off' default or 'pay') decides whether exempt ranks are paid for Friday/holiday work. |
| N3 | HR-confirmed Ramadan allowance in the payroll run | New feature, not built |  | Approved but large (pop-up, stored selection, once-per-Ramadan constraint, approver view); well over the ~30-line limit. H3 is waiting on it. |
| N3 | HR-confirmed Ramadan allowance in the payroll run | New feature, not built |  | New feature. It also overlaps the Ramadan bonus fixes (H3/H4/H5/M11) owned by the other developer. |

### 2. Login, permissions and site settings

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| C1 | Searching on the permission screen, then saving, removes all other access | Fixed | Yes | Still valid: the search box re-rendered #accordionExample (inside the save form) with only the matching pages, and UpdateInternalPermissions deletes every row and inserts only what was posted. |
| C2 | Mobile password change reports failure although the password changed | Fixed | Yes | Still valid: Auth::guard('employee')->logout() (ProfileController.php:485) threw InvalidArgumentException after the save, because no 'employee' guard exists. Removed that line; the tokens are already revoked just above it. |
| H1 | All access cannot be removed from a position | Fixed | Yes | Done together with C1. The permission list the server sends now includes a hidden permissions_loaded=1 field. UpdateInternalPermissions accepts an empty set, which removes all access (rule 1), only when that field is present. |
| M1 | A deleted employee can still sign in to the web portal | Fixed | Yes, corrected in review | Still valid: GetEmployee is null for a soft-deleted employee, so the status checks were skipped. Changes: (1) ResortLoginController::login refuses a type='sub' login that has no live employee. |
| M2 | A failed email during password reset leaves mobile sessions active | Fixed | Yes | Still valid: the email was sent before tokens()->delete() inside the same try. In the reset callback, tokens are now revoked first in their own try, then the confirmation email is sent in a separate try. |
| M3 | Exchange rate is not frozen on payroll runs | Not done |  | Still valid: PayrollController lines 461 and 720 and others read the live DollertoMVR. The fix needs new columns on payroll plus changes to every payroll calculation, approval and bank-sheet path. The doc itself says to do it together with the currency split (N1 in payroll-audit.md), and that belongs to the Payroll module, which another agent owns. It is too large to do safely from the login/settings scope. |
| L1 | Password reset does not unlock a locked account | Fixed | Yes | The reset callbacks now set failed_login_attempts=0 and locked_until=null before saving: the organization forgot-password flow and the super-admin forgot-password flow (rule 2). |
| L2 | Registering a phone for notifications can erase the employee's location | Fixed | Yes | Still valid: POST /api/add-device-token always overwrote latitude and longitude, using null when they were not sent. They are now written only when both are sent. |
| L3 | A signed-in user opening the login page can land on a refused page | Fixed | Yes | Partly fixed already: CR 11 changed the redirect from the Workforce Planning dashboard to hr_dashboard. |
| L4 | The payroll run page opens without its page permission | Fixed | Yes | Still valid: any request with ?viewonly or ?resume skipped the page-permission check. CheckResortPermission now skips it only when the user is a payroll approver (Finance EXCOM step 1, HR EXCOM step 2 or GM step 3, worked out … |
| L5 | Site settings save accepts an invalid currency and blanks missing fields | Fixed | Yes | Changes: currency is validated with in:MVR,Dollar, like UpdateCurrency. DollertoMVR/MVRtoDoller, Footer, FinalApproval and the organization's address, city, state, country and zip are written only when the request sends them. |

### 3. Super-admin console, demo and data setup

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| C1 | Archiving an organization does not stop its people signing in on the web | Fixed | Yes | Still valid: an archived organization is soft-deleted, so ->resort is null and both 'if ($resort && ...)' checks were skipped. ResortLoginController::login now refuses when the organization is missing or inactive. |
| C2 | Importing a staff file again erases details of existing employees | Fixed | Yes | In ResortDataImporter::importStaff, for an existing employee, a blank or unrecognised cell no longer overwrites what is saved (rule 2). This covers nationality, joining_date, religion and Section_id. |
| C3 | Money imported without a currency is treated as US dollars | Fixed | Yes | In the employee-details import: a basic_salary without salary_currency is now refused for that row. For bank accounts, a blank bank_currency no longer defaults to USD. |
| H1 | Changing an employee's section crashes | Fixed | Yes | Still valid: EmployeeEmploymentAuditObserver selected section_title, a column resort_sections does not have, so the query failed with an SQL error. It now reads value('name'). |
| H2 | Imported new hires are marked Confirmed | Fixed | Yes | New permanent staff now get their probation from the hire date (rule 7). Hire date plus people.probation_months (default 3) still in the future gives probation_status 'Active' and that probation_end_date; otherwise 'Confirmed'. **Left open:** Not done: no backfill of staff already imported this way. |
| H3 | Undoing an import removes employees even when payroll exists for them | Fixed | Yes | ImportLedger::blockers now also refuses an undo when any payroll_employees, final_settlements or payroll_advance row exists for the imported employees (rule 4), or when duty_rosters were made for them after the import. |
| H4 | Editing an organization can overwrite a staff member's account | Fixed | Yes | ResortsController::update now loads the main admin with the same query as edit() (is_master_admin=1, type='super'). If the organization has none, it returns a clear message instead of failing on null. |
| M1 | Organization logos uploaded in the console never appear, and share one file name | Fixed | Yes | store() and update() now call a new storeLogo() helper. It uses a unique file name per upload (brand_logo_<random>_<time>.<ext>). **Left open:** Not changed: the main admin's profile picture upload, which the doc says was not tested. |
| M2 | Deactivating a role leaves its permissions working | Fixed | Yes | Common::hasPermission now returns false when the admin's role has status 'inactive'. Super admins on the admin prefix are not affected. CheckAdminModuleAccess and roleWithinCaller both go through this function. |
| M3 | A holiday cannot be added again for a new year | Fixed | Yes | PublicHolidayController store and update share a new holidayError() check. The same name is allowed once per year: the duplicate search matches on name plus the 4-digit year inside holiday_date, and update excludes the row's own … |
| M4 | Deleting a department leaves its positions stranded | Fixed | Yes | DepartmentController destroy and massremove now refuse while positions or sections still point at the department (rule 6). |
| M5 | Tax brackets accept impossible and overlapping ranges | Fixed | Yes | max_salary must now be greater than min_salary (gt:min_salary). A new overlapError() refuses a range that overlaps another bracket on both store and update. |
| L1 | The duplicate check on menu pages never runs | Fixed | Yes | The check read $request->Module_id while the form sends Module_Id. It now reads Module_Id, and update excludes the page's own id. |
| L2 | A new admin can be created with any password | Fixed | Yes | AdminController::store now validates: first_name required, email required and unique in admins, and password confirmed with the same rule as change password (min 12 characters, mixed case, numbers, uncompromised). |
| L3 | Saving an organization with no support channel gives a server error | Fixed | Yes | store() and update() now check that support_preference is a non-empty array before implode() and return 'Choose at least one support channel.' instead of a 500. In store() the check runs before the transaction begins. |
| L4 | An email template can be saved blank | Fixed | Yes | store and emailTemplateUpdate now call the existing updateValidator() (name, subject and body required). A validation failure comes back as the message through the existing catch. |
| L5 | A holiday date is not validated | Fixed | Yes | holidayError() validates holiday_date as date_format:d-m-Y or the date picker's format from the settings, and requires a name. Checked in tinker: 'not a date' and 31-02-2027 are rejected; 01-01-2027 and 01/01/2027 are accepted. |
| L6 | Position list import is unforgiving and unclear | Fixed | Yes | PositionImport and SectionImport, which is built the same way, now treat title/name, department, code and short title/short name as required, because code and short title are NOT NULL in the database. |
| L7 | A demo reset that dies blocks all later resets | Fixed | Yes | DemoEnvController now has STALE_MINUTES = 65, the same margin data setup uses (job timeout is 30 minutes). |
| Note-prefix | Organizations 25 and 28 share prefix SR | Not done |  | This is a data matter, not a code bug. Data setup already refuses to import for organizations with a shared prefix (ResortDataImporter::checkPrefix), and the organization edit form enforces a unique prefix. Which organization's prefix to change needs an owner or client decision, and the same check is needed on live. |

### 4. Leave and Island Pass

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| C1 | Web leave apply fails for line staff (unquoted rank in FIELD()) | Fixed | Yes | Both copies still had orderByRaw("FIELD(rank, '5', '4')"). I quoted the column as `rank` in the web store() fallback (Resorts/Leave/LeaveController) and the phone leaveAdd() fallback (API/LeaveController). |
| C2 | Annual leave drops to zero after the first anniversary | Fixed | Yes, corrected in review | Rewrote Common::getEmployeeLeaveBalance around a new private leaveBucket() that walks the periods oldest first. Annual Leave uses work years (joining date + k years); other types use calendar years. Older days are used first. |
| H1 | Editing a leave on the phone | Fixed | Yes | The $resortId crash itself was already fixed on this branch (leaveUpdate uses $user->resort_id). I fixed the four follow-ups the audit listed. (1) Only a Pending leave can be edited; |
| H2 | Phone apply crashes with no Sick leave type | Already fixed |  | The null guard on the Sick category was already in API/LeaveController::leaveAdd (the old $leaveCount block). |
| H3 | No medical certificate ever required for sick leave | Fixed | Yes | New Common::sickLeaveNeedsCertificate() is used by both web store() and phone leaveAdd(). It covers rules 7 and 8: Pending/Approved sick leave that touches the request, with only Fridays or holidays in between, joins one spell; **Left open:** The clinic-must-issue-before-passing flow is N1, not built. |
| H4 | Carry forward counts this year's days twice | Fixed | Yes | Carry is now computed by the work-year walk in leaveBucket, from what was actually left in the previous period. It is zero for periods before joining and capped by carry_max. **Left open:** Not changed (outside this module, payout money): FinalSettlementService::getLeaveBalance still treats the anniversary as a hard reset with no prior-year days, which conflicts with rule 3. |
| H5 | Web does not count Pending against the balance; approval doesn't re-check | Fixed | Yes | Web store() and phone add/update now call Common::leaveApplyError, which checks the balance with include_pending. The web apply form's available_days counts Pending too, so the form and the server give the same number. |
| H6 | Usage counted by calendar year, not the leave's own year | Fixed | Yes | leaveBucket puts each leave in the period its dates fall in. A leave that crosses a boundary is split by working days. The apply checks pass as_of = the request's from date. |
| H7 | Annual leave allowed before 6 months | Fixed | Yes | leaveApplyError refuses Annual Leave while today or the leave's start date is before joining + 6 months. The message gives the date it can be applied from. Used by web and phone. |
| H8 | Clinic reject kills the leave on web / freezes it on phone | Already fixed |  | Web handleLeaveAction has a separate branch for a rank-12 'Rejected': the clinic comment is recorded and the chain moves on. |
| H9 | Island Pass stuck when one person holds two steps | Fixed | Yes | Common::buildIslandPassApprovalChain now adds each person only once (rule 13). The HOD or HR step is skipped when that person is already the SM/HR step. |
| H10 | Cancelled Island Pass can still be approved | Fixed | Yes | emergencyCancelBoardingPass now sets the remaining Pending steps to 'Cancel'. Phone boardingPassApprovedAction and web BoardingPassStatusUpdate now refuse unless the pass is Pending. |
| M1 | Web lets a later approver approve first | Already fixed |  | Web handleLeaveAction already allows only the first Pending step (lowest id): its approver, a delegate, or the HR clinic override (W1 change). It returns 'must first be actioned by the previous approver' otherwise. |
| M2 | Phone skips the present-day and once-a-year checks | Fixed | Yes | The present-on-these-days check and the number_of_times-per-frequency check now live in Common::leaveApplyError, used by web store, phone leaveAdd and phone leaveUpdate. |
| M3 | Same dates can't be re-applied on the phone after a rejection | Fixed | Yes | In phone leaveAdd the exact-date and overlap checks are now one overlap query on Pending/Approved leave, scoped to the organization. The birthday-once check also ignores Rejected/Cancelled. |
| M4 | Leave ignores the organization's own holiday list | Fixed | Yes | New Common::leaveHolidayDates($resortId), rule 6: the organization's own resortholidays list wins, and the Super-admin list is used only for years where it has none. calculateLeaveWorkingDays() takes an optional $resortId; |
| M5 | Changing one travel time while approving erases the other | Fixed | Yes, corrected in review | Phone boardingPassApprovedAction now updates only the time that was sent (non-empty). Web BoardingPassStatusUpdate uses filled() instead of has(), so an empty a_time/d_time no longer wipes the saved value. |
| L1 | Rejected Island Pass still accepts approvals | Fixed | Yes | Covered by the H10 check: phone and web approval refuse any pass that is not Pending, Rejected included. |
| L2 | Island Pass dates not checked | Fixed | Yes | A new standalone pass (phone boardingPassAdd and web BoardingPassController::store) now refuses past dates and a return (arrival) before the departure. |
| N1 | Sick leave flow for outside hospitals | New feature, not built |  | New feature: treatment-place question, certificate-pending state, upload on an approved leave, clinic check, HR alert. Far over 30 lines. H3's shared rule is the hook it will plug into. |
| N2 | Cancel a leave | New feature, not built |  | New feature: staff cancel Pending, HR cancels Approved, attendance clean-up, payroll flag, linked pass cancel. Far over 30 lines. |

### 5. Time and attendance, rosters and overtime

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| C1 | One day paid twice / several attendance rows per day | Fixed | Yes, corrected in review | Api::manualCheckIn now looks for an open punch (today or last night) and answers 'Already Checked In'. **Left open:** Deferred: the unique (Emp_id, date) index. |
| C2 | Approved overtime stays paid after its entries/day are removed or changed | Fixed | Yes | Common::syncAttendanceOvertime gained $clearWhenEmpty. New const Common::ATTENDANCE_NOT_WORKED (Absent/FullDayLeave/Sick): on those days it clears OverTime/OTStatus and rejects pending entries. |
| H1 | Phone can never approve/reject new overtime | Fixed | Yes | approveRejectOT no longer requires parent_attendaces.OverTime. When the day has pending employee_overtimes entries, it decides them with Common::mirrorAttendanceOvertimeDecision, which syncs the row payroll reads, then notifies … |
| H2 | Reject overtime on employee page says success, does nothing | Fixed | Yes | OTStatusUpdate decides pending entries through mirrorAttendanceOvertimeDecision. A legacy undecided row-only OT is decided on the row. Anything else returns 422 'There is no pending overtime to decide', so a decision is final. |
| H3 | Night shifts: check-out, zone exit, late arrival, hours, overtime | Fixed | Yes, corrected in review | manualCheckOut finds the row by id + employee and ignores the phone's date; it then uses the row's date. geofenceEvent exit finds the open punch from yesterday or today. **Left open:** Deferred: recomputing the legacy long rows. |
| H4 | A break wipes out overtime; break rule not configurable | Fixed | Yes | Added the per-organization setting attendance.break_included_in_shift (default true, i.e. the shift includes the break, which matches what payroll already assumed) through N1. **Left open:** Not changed: approveRejectOT's legacy row-only branch still compares DayWiseTotalHours with the shift total. |
| H5 | Any portal user can read another organization's overtime entries | Fixed | Yes | GetOvertimeEntries now finds the employee scoped to resort_id. It returns 403 unless the caller is HR/GM (hasFullDataAccess) or passes canManageAttendanceFor (own HOD/EXCOM). |
| H6 | Attendance import fails on queue, duplicates, accepts bad rows | Fixed | Yes | DutyRoster::saving uses a nullsafe user()?->id, so it no longer crashes when nobody is signed in on the queue worker. **Left open:** Not changed: the upload still uses ->store('imports') rather than StorageHelper. |
| H7 | Shift in use can be deleted; shift edit changes past days | Fixed | Yes | Migration adds shift_settings.retired_at. removeshift retires a shift that any roster or attendance day uses; an unused shift is still deleted. It now returns success:true, and the DB:Rollback typo is fixed. |
| H8 | Attendance/overtime changeable for a locked payroll month | Fixed | Yes | Most of this was already on the branch: the ParentAttendace/EmployeeOvertime model guards from sprint 3. Added explicit Common::attendanceLockReason checks that return a clear 422: - HistoryUpdate; |
| H9 | Overlapping rosters double the days | Fixed | Yes | StoreDutyRoster builds the dates the save would cover and checks duty_roster_entries (resort + employees + those dates). On any clash it refuses the whole save with a 422 that lists each employee and the clashing days (rule 10). |
| H10 | Check-in on an approved-leave day creates a second row | Fixed | Yes | manualCheckIn refuses FullDayLeave/Sick days with 'You are on approved leave today. Ask HR to cancel the leave first.' This covers geofenceEvent, which calls manualCheckIn. Web ManualCheckInOut refuses the same. |
| H11 | Days punched outside the zone paid whether or not reviewed | Fixed | Yes | PayrollController::sendForApproval returns 422 while any day in the run period has geofence_review_status='pending'. The message names the employees and dates and points to the mobile review (rule 8). **Left open:** The web review list is N2 and was not built. |
| M1 | Overtime decisions flippable, any status, no notice on web | Fixed | Yes | UpdateOvertimeStatus: - accepts only pending/approved/rejected; - skips unchanged entries; - refuses to change a decided entry (422); - notifies the employee per day after commit (try/catch, with requestId and pageId). |
| M2 | Mark present overwrites real punches; punch and mark can both happen | Fixed | Yes | New Common::attendanceIsOwnPunch: the row has a CheckingTime and was created by the employee's own login. Phone mark-present and web nonPermanentMark refuse to mark a self-punched day Present ('use Edit times'). |
| M3 | Tiny overtime creates requests; planned OT ignored | Fixed | Yes | Added the per-organization setting attendance.ot_minimum_minutes (default 15) through N1. calculateOvertimeEntries returns nothing when the day's total is below it; 16:01 on a 16:00 shift now gives no OT (verified). |
| M4 | Days disappear from attendance history and export | Fixed | Yes | All four ParentAttendace::join('shift_settings') history queries in EmployeeController, including sibling views, are now leftJoin. The export query is leftJoin too. 'Sick' was added to the history status list. |
| M5 | Phone break and check-out edge cases | Fixed | Yes | breakCheckInCheckOut takes break times from the server clock and parses stored times with substr(0,5), so seconds no longer cause a 500. It refuses a second break-out while a break is open, and break-in only closes an open break. |
| M6 | Any HOD can open any department's roster on the phone | Fixed | Yes | hodViewDutyRoster now filters with Common::getScopedDepartmentIds(caller): HR/GM see all, others see their own department (invariant 5). |
| M7 | Management without a roster cannot punch | Fixed | Yes | manualCheckIn lets ranks EXCOM(1), HOD(2), GM(8), MD(9) and EDHOD(11) punch without a roster day. Their punch is stored with no shift through the existing no-roster branch, so there is no OT and no late mark (rule 11). |
| M8 | Roster edits accept any shift or roster id | Fixed | Yes | UpdateDutyRoster requires Shiftpopup to be one of this organization's shifts that is not retired (or the entry's current shift). For a new cell, roster_id must belong to this organization and to the posted emp_id. |
| M9 | Web check-in/out action always fails and leaves transaction open | Fixed | Yes | Removed the broken 'overtime_pending' branch. The HR dashboard To-Do card was actually posting it, so overtime cards there now link to the To Do List page, which has the overtime form. |
| L1 | Automatic zone punches save a blank punch type | Fixed | Yes | geofenceEvent now sends flag 'Geofencing', a valid enum value. The ~795 existing blank rows were not backfilled. |
| L2 | Two scheduled extra-hours commands do nothing useful | Fixed | Yes | Took weekly:CheckExtraHours and Daily:CheckExtraHours off the schedule in Console/Kernel. Both are confirmed dead: they read the period that has just begun, and the daily one collects breaches into a by-value array. |
| L3 | Geofence and roster ids trusted from browser | Fixed | Yes | StoreDutyRoster validates geofence_zone_ids.* against this organization's resort_geofences, the same rule UpdateDutyRosterGeofence uses. The UpdateDutyRoster emp_id/roster_id ownership check is done (see M8). |
| N1 | Time and Attendance settings per organization | Fixed | Yes | Built as two policy definitions in module 'attendance': break_included_in_shift (bool, default true) and ot_minimum_minutes (number, default 15). Migration 0501 was run. |
| N2 | Web review list for days punched outside the zone | New feature, not built |  | New web page, out of scope here. Its payroll-block part was built under H11; reviews are still done in the mobile app. |

### 6. People: onboarding, transfers and exit

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| C1 | Final settlement loses the resignation once exit clearance is Completed | Fixed | Yes | Employee::resignation() kept only status Approved; markAsComplete moves it to Completed, so FinalSettlementService (last day, notice served/shortfall, leave accrual), the LWD job, PayslipController and EWTController lost it. |
| C2 | Return from a temporary transfer overwrote salary and later moves | Fixed | Yes | revertTemporaryTransfer no longer restores basic_salary (rule 5). Before restoring, it compares the employee's current Position_id, Dept_id and rank with what the transfer set. |
| H1 | Mark as complete worked on any resignation and ended access at once | Fixed | Yes | markAsComplete now refuses unless the resignation is Approved and has at least one assigned form, all Completed. It no longer sets the employee to Terminated or revokes tokens; |
| H2 | Terminated leavers never became Inactive; seat never freed | Fixed | Yes | Root cause was the Approved-only relation, fixed in C1. Completed resignations are now found by the LWD job, which already includes Terminated in its status list, and H1 stops creating new Terminated leavers. |
| H3 | Any EXCOM/GM could do both resignation steps; self-approval possible | Fixed | Yes | Web updateStatus: refuses when the actor is the resigning employee. The override is now GM (rank 8) only, not any EXCOM. The assigned HOD matches by hod_id, without the old rank==2 requirement, so an EXCOM department head works. |
| H4 | Any manager could start a transfer | Fixed | Yes | TransferController::store is now gated by Common::canManageEmployeeRecords() (HR, HR-dept heads, master admin) and returns 403 'Only HR can start a transfer'. store is the only place a transfer is created. |
| H5 | Transfer could start in the past | Fixed | Yes | after_or_equal:today added to effective_date and temporary_from. A transfer approved after its start date still applies on the day of final approval; that behaviour already existed in handleApproval. |
| H6 | Two transfers into the same single seat | Fixed | Yes | isTargetPositionVacant (both the manning branch and the no_of_positions fallback) now adds seats held by other live transfers into the position: Pending, On Hold, or Approved with effective_day_notified_at null. |
| H7 | Several live transfers per person; leavers transferable | Fixed | Yes | Added TransferController::liveTransferQuery()/hasLiveTransfer(). A live transfer is Pending or On Hold, Approved but not yet applied, or Approved Temporary not yet reverted; store refuses a second one. |
| H8 | The 'from' department/position came from the browser | Fixed | Yes | store now ignores current_dep_id, current_section_id and current_pos_id from the request. current_department_id, current_section_id and current_position_id are taken from the employee row. |
| H9 | Several open resignations per employee | Fixed | Yes | resignationStore locks the employee row and refuses (422) while a Pending, On Hold or Approved resignation exists. A new one is allowed after Rejected or Withdraw. |
| H10 | Last working day optional, past, ignores notice | Fixed | Yes | The server-computed notice date (policy rule) still wins. Otherwise the date is required and never in the past. |
| H11 | Itinerary travel details never enforced | Fixed | Yes, corrected in review | The store rules used resort_transportation_id, but the form sends resort_transportaion_id, and both store and update compared against fixed config ids 1-4. |
| H12 | Contract acceptance created the employee as Active | Fixed | Yes | ContractResponseController::createEmployeeFromApplicant now creates status Onboarding, stores applicant_id and leaves joining_date null (HR sets it on activation). **Left open:** Merging both paths into one shared hire function was not done: it is a larger refactor. |
| M1 | Unknown resignation status saved as Rejected | Fixed | Yes | updateStatus validates status as required and one of Approved, Rejected or On Hold; anything else returns 422. |
| M2 | Blank transfer reason / missing additional_notes crashed | Fixed | Yes | reason_transfer is now required. additional_notes uses ?? null. The NOT NULL current_* columns now come from the employee row (H8), so they can no longer be null. |
| M3 | Duplicate itineraries; failed upload reported success | Fixed | Yes | storeItinerary locks the employee and refuses (422) when an itinerary already exists. uploadFile now throws on a failed upload or a missing file id, so the transaction rolls back and the request returns an error instead of saving … |
| M4 | Submitted exit forms editable without a log | Fixed | Yes | departmentFormResponseStore, employeeFormResponseStore and the mobile formSubmit refuse (422) when the assignment is already Completed (rule 13). The reopen action is N1 and was not built. **Left open:** The reopen action is N1 and was not built. |
| M5 | Re-hired former employee stuck on the old record | Fixed | Yes | findExistingEmployeeForApplicant and the sibling getupcomingEmployees match no longer count passport or email matches with Inactive or Terminated employees (Employee::LEAVER_STATUSES); an applicant_id match still counts. |
| M6 | Transfer with no or a single approver | Fixed | Yes | Approver resolution now runs before the insert. If the Finance approver or the GM is missing, store returns 422 naming who is missing, and no transfer is saved. |
| M7 | Exit clearance assignment accepted bad input / any resignation state | Fixed | Yes | assignmentSubmitDepartment validates deadline_date (d/m/Y) and department_id (non-empty integer array). assignmentSubmitEmployee validates deadline_date. Both refuse unless the resignation is Approved. |
| L1 | submitted_by / assigned_by mixed login and employee ids | Fixed | Yes | Web assigned_by and submitted_by now store employees.id, as the API does; nothing reads these columns. |
| L2 | Reminder changed data via GET | Fixed | Yes | Route people.exit-clearance.sendReminder changed from GET to POST; the name is the same, so no permission-map entry is needed. Both view-details blades now post via ajax; CSRF goes through the global XSRF header. |
| L3 | Selfie upload undefined variable / stale asset path | Fixed | Yes | sendSelfiImage returns 400 when there is no file id. It also stored a PHP array in a text column, so every save failed; it now stores JSON {Filename, Child_id}. |
| L4 | Pickup/medical tasks had no order | Fixed | Yes | taskAction allows only Pending (or null) to Approved or Rejected, and Approved to Completed. Any other move returns 422. |
| L5 | Any department member can answer the department clearance form | Not done |  | The audit itself says 'worth confirming this is intended' and offers 'unless the resort chooses otherwise', and no decided business rule covers it. canAnswerAssignment (ExitClearanceController) still lets any member of the department submit. Restricting it to the assignee and their delegate needs a product-owner decision. |
| N1 | Reopen a submitted exit form | New feature, not built |  | New feature (route, permission map, reason/audit storage, UI button), well over 30 lines. M4's lock is in place, so HR cannot reopen a form until this is built. |

### 7. Visa and expat documents

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| C1 | Deposit refunded to anyone, repeatedly | Fixed | Yes | DepositeRefundStore trusted any posted employee id. It now requires, inside the transaction with row locks: an approved resignation in this organization (hr_status Approved, status Approved/Completed), a last_working_day before … |
| C2 | Wallet transfer accepts negative/zero/same-wallet amounts | Fixed | Yes | Added validation: Amt required/numeric/gt:0, and to_wallet different from from_wallet (also checked after base64 decode). Both wallets are now locked and read inside the transaction, and the balance is re-checked there. |
| H1 | Transaction id collides within a second; prefix always XXX | Fixed | Yes | The model read $resort->name, but the column is resort_name. The prefix is now resort_prefix, or else the initials of resort_name, and the id ends with a 5-character random suffix (e.g. DR-20261231114834-FSQCA). |
| H2 | Every Finance member can move visa money | Fixed | Yes | Common::canWriteVisa now allows Finance only at rank 1/2 (EXCOM/HOD) in the Finance department. HR via isHR is unchanged and GM stays read only. This gate backs every visa.write route. |
| H3 | Insurance/medical/visa amounts taken from browser | Fixed | Yes | PaymentRequestSubmit now ignores posted amounts and dates. Insurance comes from the latest unpaid employee_insurances row (Premium, end date). Medical comes from the unpaid work_permit_medical_renewals row. |
| H4 | Rejected request payable; repeated presses complete it | Fixed | Yes | New PaymentRequestChild::markStepDone() does nothing unless the parent request is Pending. A fee type now counts once: OngoingSteps is the number of Step=Yes fields. |
| H5 | Lumpsum renewal created Paid; fee set Paid by hand with no receipt / negative | Fixed | Yes | Quota slot renewal now creates all 12 months Unpaid, Lumpsum included. UpdateExpiryRecord validates amount as numeric/min:0 and no longer accepts status; the Verify Details modal no longer shows the status picker. |
| H6 | Quota-slot schedule maths wrong (fixed 174 first month) | Fixed | Yes | Added QuotaSlotRenewal::splitDeposit(): whole-MVR months, with the remainder on the last month. It is now the one split used by the renewal and by the Xpat Sync. Renewal refuses when the slot deposit is not configured (<= 0). |
| H7 | Passport expiry reminder never fires | Fixed | Yes | The STR_TO_DATE('%d%b%Y') SQL is gone. The reminder reads document expiries through Common::visaDocumentDates(), which parses with Carbon and accepts both 2027-07-24 and 24JUL2027 (checked in tinker). |
| H8 | Reminders fire on one exact day and never after expiry | Fixed | Yes | The job now selects every document with expiry or due date <= today + N, so a missed day or a later change of N loses nothing. |
| H9 | Wallet balance overwritten/negative/deleted with no history | Fixed | Yes, corrected in review | Migration 0701 adds entry_type, old_amount, new_amount and created_by to visa_transection_histories. |
| H10 | 'Total since joining' never matches real fee rows | Fixed | Yes | New TotalExpensessSinceJoing::syncFeeTotals() sets Total_work_permit and Total_slot_Payment to the sum of Paid rows in MVR (USD rows converted with DollertoMVR), on the employee's first row, with 0 on any later row. |
| H11 | Manual expat form accepts a Maldivian, creates back-dated Unpaid fees | Fixed | Yes | UpdateXpatDetails now refuses local employees and non-permanent employment types (422). Months before the current month are no longer created, so they carry no liability and no reminder; the 120 cap is kept. **Left open:** Partly deferred: rule 10 wants those months shown as 'Paid before system', which needs the N2 status (the column is enum Paid/Unpaid). |
| M1 | Visa screens disagree on who counts as expat | Fixed | Yes | Added the Employee::scopeVisaCovered() scope: residency_type expat, permanent employment types (Common::manningCategoryEmploymentTypes('Permanent'), the same list the Xpat page uses), and not Inactive/Terminated. |
| M2 | Duplicate payment requests; advance rows left for rejected requests | Fixed | Yes | Submit refuses (422, naming the employee) a fee that is already on another Pending request for that employee, and rolls back any advance rows it created. |
| M3 | Pay endpoint accepts no request, blank receipt, any type | Fixed | Yes | TypeofModel must be WorkPermit or QuotaSlot ('banana' is refused); a receipt is required; a posted child_id that cannot be found is refused; fees of leavers are refused. |
| M4 | Breach job includes leavers, repeats, can stop for everyone | Fixed | Yes | The daily run and resolve-on-renewal were already on this branch. I added: the visaCovered scope, so leavers and non-permanent staff are out and resolveMissing closes their open breaches; |
| M5 | Daily reminder job reaches leavers; duplicates on double run | Fixed | Yes | Covered by the H8 rewrite: Employee::visaCovered (rules 7 and 9) and the visa_reminder_logs de-dupe. It now sends through Common::notifyEmployees with the employee as request id. |
| M6 | Xpat Sync can leave half-saved records | Fixed | Yes | finalizeXpactSync now runs one transaction from the visa record through the insurance, work permit, medical, totals, deposit reserve, the 'Other' blob and the quota rows. The early 'Visa Expiry unreadable' return rolls back. |
| M7 | Sync ignores portal status for work-permit months | Not valid |  | The Xpat document extraction carries no per-month work-permit status: FetchDataAiController uses single card fields such as 'Work Permit Expiry Date (Expiry On)' (around lines 421-450). |
| M8 | Refund updates every resignation, leaves deposit amount | Fixed | Yes | Only the locked approved resignation being refunded gets Deposit_withdraw=Yes and Deposit_Amt (it had no resort or status filter). |
| L1 | Transfer proof keeps original name, saved before checks | Fixed | Yes | The proof file is stored only after both wallets are updated, under a UUID name, in the same folder TransectionHistory reads from. |
| L2 | Failed Xpat wallet edit redirects an AJAX caller | Fixed | Yes | VisaXpactUpdateAmt's catch block now logs the error and returns JSON with status 500. |
| L3 | Payment request flags compare a date to 0 | Fixed | Yes | The Show flags and the step count now compare amounts: quotaAmt, insuranceAmt, medicalAmt and the work-permit amount. |
| L4 | Month column holds three formats | Fixed | Yes | Every writer now stores the two-digit month: advance rows (was 'F Y'), the manual Xpat schedule (was the bare number), and Sync quota rows (now taken from the due date). Migration 0702 normalised existing rows from Due_Date. |
| L5 | Upload for missing employee / unknown type crashes | Fixed | Yes | EmployeeWiseVisaDocumentUpload now returns status:false for a missing employee or an unknown DocumentType before any storage or AI call. |
| L6 | Deposit rate matched by name prefix | Fixed | Yes | New VisaNationality::rateFor(): an exact name wins; otherwise a prefix match is used only when exactly one rate matches. 'Niger' no longer picks Nigerien or Nigerian at random; **Left open:** A full country-code mapping would need a data table, which is not built. |
| L7 | Bulk pay doesn't check employee state | Fixed | Yes | BulkRenewalPay applies the list's filter again: an expat (not local) in this organization, status Active or Probationary, on a permanent employment type. Other ids are skipped. The single-fee pay path also refuses leavers. |
| N1 | Wallet reconciliation log | Fixed | Yes | Built as part of H9: every typed balance change writes an 'adjustment' history row with date, user, old and new balance, the difference and a required reason, and shows in the wallet history beside transfers. |
| N2 | 'Paid before system' status | New feature, not built |  | New feature: it needs an enum migration on work_permits and quota_slot_renewals Status, plus every liability, reminder and pay reader updated. That is more than 30 lines, so it was not built. H11 skips past months for now. |

### 8. Talent acquisition

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| C1 | Applicant data never deleted; consent refusal does nothing and can be undone | Fixed | Yes, corrected in review | Checked: the problem was real. Nothing ever purged applicant data, Consent::approve flipped 'rejected' back to approved, and sendConsentRequest reset a refusal to pending. |
| C2 | Agreed salary ignored; new employee gets budget salary | Fixed | Yes | Checked: createEmployeeFromApplicant never read applicant_salary_allocations. Another agent (module 6) had already added a vacancy-salary step in the same function. |
| H1 | Rejected/pending out-of-budget review does not stop approval | Fixed | Yes | TaApprovedVcanciesNotification now refuses (422, before any chain update or link is made) unless vacancies.out_of_budget_status is null or 'Approved'. |
| H2 | Non-Active vacancies approvable/accept applications; status typed in | Fixed | Yes | Approval and link generation now require status 'Active'. store/update validate status as in:Draft,Inactive,Active, so Closed and Cancelled can only be set by their own endpoints. |
| H3 | Every position saves the department's first budget row salary | Fixed | Yes | New private method positionManningRow() picks the manning child row of one of that position's employees in the same category, the same lookup the form uses. store(), update() and getVacancyStatus() all use it now. **Left open:** Not done: existing vacancies were not recalculated. |
| H4 | HR can set any status and skip steps | Fixed | Yes, corrected in review | ApprovedOrSortApplicantWiseStatus now acts only on the applicant's latest status row and only allows these moves: AI-shortlisted → Sortlisted/Rejected, Sortlisted → Round/Rejected, Round → Complete (same round only)/Rejected, … |
| H5 | Offers/contracts sent to anyone in any order | Fixed | Yes | New check stageRefusal(): the posted status row must be the applicant's latest. An offer needs Selected (or Offer Letter Sent, to resend). |
| H6 | Candidate's old reply still counts after HR moved on | Fixed | Yes | Offer accept and reject now change both the offer row and the applicant's status row only from the expected status, in one transaction; if the applicant has moved on it rolls back and shows 'no longer valid, please contact HR'. |
| H7 | Deleting a hired applicant wipes offer/contract records | Fixed | Yes | deleteTalentPoolApplicant (and destoryApplicant) now refuse with 422 when ApplicantData::isHired is true: an employee with applicant_id, an accepted contract, or a Contract Accepted status. |
| H8 | Remove applicant always fails (DB::table()::where) | Fixed | Yes | Rewrote destoryApplicant on top of ApplicantData::deleteApplicant. That fixes the static-call PHP error and the wrong column (education_applicant_form.Applicant_id, which should be applicant_form_id), adds the hired check, … |
| H9 | Contract Accepted with no employee created | Fixed | Yes | The user-limit refusal and the 'already an active employee' case used to return null. They now throw a DomainException: the transaction rolls back (contract and status stay 'Sent'), HR is notified through the new … |
| H10 | Reporting manager from another organization accepted | Fixed | Yes | reporting_to is now validated in store/update as exists:employees,id scoped to the user's resort_id. The placeholder lookup in Common::resolveTemplatePlaceholders has an employees.resort_id filter. |
| H11 | Same person can apply any number of times | Fixed | Yes | applicant_formStore now refuses (422, 'You have already applied for this vacancy.') when the same organization and vacancy already has an application with the same email (case and space-insensitive) or passport number … **Left open:** The 'previous applications' note is N1 and was not built. |
| M1 | Interview slot blocks every interviewer | Fixed | Yes | In InterviewRequest a clash is now only a booking by the resolved interviewer or by the same candidate. Times are compared as 30-minute ranges using parsed minutes, not exact text. |
| M2 | Accept without choosing a time books every slot | Fixed | Yes | When more than one time is offered, a valid integer selected_slot is now required; otherwise the page shows 'Please choose one of the offered times.' and nothing is saved. The update is conditional on 'Invitation Sent'. |
| M3 | Re-sending a booked interview silently resets it | Fixed | Yes | InterviewRequest now refuses (422, rolled back) when the round's interview row is already 'Invitation Sent' or 'Slot Booked', and tells HR to use Reschedule, which notifies the candidate. |
| M4 | Vacancy numbers/type not checked | Fixed | Yes | Total_position_required is now integer/min:1. employee_type must be one of the 5 types the form offers (Permanant, Casual/Agency, Trainee / Intern, Replacement, Temporary / Project); all live data uses these. |
| M5 | Form doesn't check age or passport validity | Fixed | Yes | applicant_formStore now parses dob and passport_expiry_date as d/m/Y and refuses (422 with field errors, which the form's JS shows) when the applicant is under 18 or the passport has less than 12 months left. |
| M6 | Minimum-wage alert uses wrong figure and repeats | Fixed | Yes | The minimum wage was already a per-organization setting (PolicyResolver). Both duplicated blocks were replaced by one method, minimumWageCheck(). **Left open:** Not done: checking the Salary Allocation itself, because no allocation exists when the vacancy is saved. |
| M7 | Form says Budgeted while save demands justification | Fixed | Yes | getVacancyStatus now decides Budgeted / Out of Budget from availableSlots (vacant minus existing vacancies), the same figure store/update use. |
| M8 | Applicant grids join wrong work-experience row | Fixed | Yes | In getApplicantWiseGridWise and getTalentPoolGridApplicant, t3 now joins on applicant_form_id and takes the applicant's latest job (MAX id). Before it joined t3.id to the applicant id. |
| M9 | Talent Pool shows no-department applicants to scoped users | Fixed | Yes | In TalentPool and getTalentPoolGridApplicant, the branch for scoped users (non-HR/GM) is now a plain whereIn on t5.dept_id; the orWhereNull was removed. |
| M10 | Out-of-budget review has no stage ownership | Fixed | Yes | processOutOfBudgetReview is now a state machine. Pending is handled by HR, Finance by Finance, GM by GM; |
| M11 | Vacancy save not in a transaction | Fixed | Yes | store() and update() now wrap the vacancy save, compliance rows, approval chain and notification rows in one DB transaction, rolled back on any Throwable with a generic message. The dead begin/commit after the return was removed. |
| M12 | Applicant files stored unencrypted, raw storage fallbacks | Not done |  | Partly done: getApplicantFileBytes (ApplicantsController) now reads only through StorageHelper; the raw Storage::disk, public_path() and local fallbacks are gone. Not done: encrypting the passport, CV and photos. Those files are served as direct image and temporary URLs in the grids, the sidebar, the AI paths, EmployeeDocumentFiler and the zip download. |
| L1 | Interview date: past accepted, bad format crashes | Fixed | Yes | InterviewRequest now validates TimeSlotsFormdate as required/date_format:Y-m-d/after_or_equal:today and returns 422 instead of a 500. Checked in tinker: '12/05/2027' gives 422. |
| L2 | Vacancy start date missing/malformed crashes, past accepted | Fixed | Yes | store/update validate required_starting_date as nullable/required_unless:status,Draft,Inactive/date_format:d/m/Y/after_or_equal:today. Drafts can still leave it empty, as before. |
| L3 | Offer/contract send leaves transaction open and shows raw error | Fixed | Yes | sendOfferLetter and sendContract now roll back before the 'no template' 422. On failure they delete the encrypted file already stored (through StorageHelper) and return a generic message instead of $e->getMessage(). |
| L4 | Consent request accepts a past date | Fixed | Yes | consent_expiry_date is now required/date/after:today. |
| L5 | Job ad upload accepts SVG and any vacancy id | Fixed | Yes | Removed svg from the allowed mimes (and from the message). vacancy_id is now Rule::exists on vacancies,id scoped to the user's organization. |
| L6 | Vacancy lookup by position id not scoped | Fixed | Yes | getRank and getVacancyStatus now look up ResortPosition with a resort_id filter. An unknown position in getVacancyStatus no longer falls through to another department's manning budget. |
| L7 | Failed file save returns no path | Fixed | Yes | applicant_formStore now checks $aws['status'] after each of the 4 required uploads and throws, so the existing Throwable catch rolls back with the public 'Failed to submit application' message. |
| L8 | InterviewRequest commits a transaction it never opened | Fixed | Yes | InterviewRequest now opens DB::beginTransaction() before its first write (the next-round status row). |
| N1 | Previous applications note on applicant card | New feature, not built |  | This is a new feature (an HR card section plus AI ranking input) and out of scope. H11 refuses the duplicate on the same vacancy, but the history list was not built. |
| N2 | Daily applicant data removal job | New feature, not built |  | The daily removal job itself shipped under C1 (applicants:purge-data). The 'data due for removal in 30 days' list for HR is a new screen and was not built; ApplicantData::retainUntil() can drive it later. |

### 9. Grievance and disciplinary

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| C1 | Confidential complainant named on Appeals list and Appeal page | Fixed | Yes | GrievanceAppealController::list/show printed submitter.resortAdmin with no identity check, and list serialised whole models (submitter relation, grievance Employee_id) into the JSON. |
| C2 | Deleting newest grievance blocks all new filings (number reused) | Fixed | Yes | Common::getGriveanceID/getDisciplinaryID now take MAX(numeric suffix) over every row, including soft-deleted ones, with lockForUpdate. |
| H1 | HR head's disciplinary list almost empty | Fixed | Yes | In DisciplinaryIndex, a rank 1/2 HR head took the HOD/EXCOM branch. Now anyone passing Common::isDisciplinaryHR is promoted to the HR branch. Real data: HR head 179 now sees 7 open cases (before: 1). |
| H2 | Case with no category breaks the Disciplinary list | Fixed | Yes | StoreDisciplinary now requires Employee/Category/Offence/Action/Severity ids and priority_level in:High,Medium,Low, and the organization checks are no longer skipped for empty ids. The save is transactional. |
| H3 | In-use settings can be deleted | Fixed | Yes | New helper ConfigurationController::refuseIfInUse returns a 422 with the case count. Guards added to these deletes: disciplinary category (cases + offences), offence, action, disciplinary committee, grievance category, grievance … |
| H4 | Any committee member can close a grievance | Fixed | Yes | In InvestigationReportStore EditModeForCommittee, outcome_type=Resolved or STATUS resolved/rejected now requires Common::isGrievanceHR (403 otherwise). |
| H5 | Closed case can be edited, re-assigned, status blanked | Fixed | Yes, corrected in review | Grievance InvestigationReportStore (assign, committee edit, GM decision) returns a 422 when the status is resolved or rejected. **Left open:** Reopen with a reason is N1 and not built, so a closed case currently can't be reopened at all. |
| H6 | No conflict-of-interest checks | Fixed | Yes | Disciplinary: no case against yourself (422). A case against the GM can only be raised by the master admin (403). A committee containing the accused is refused. **Left open:** Not done: routing a case against the HR head to the GM. |
| H7 | Accused not reliably told about a disciplinary case | Fixed | Yes | Partial. StoreDisciplinary now always sends the accused an app alert (Common::notifyEmployees, with request id, try/catch, after commit). The existing email still runs, and its template/address warning still goes back to HR. **Left open:** The 'Awaiting HR confirmation' state is N2 (new feature) and not built. |
| H8 | Disciplinary action takes effect without approval | Not done |  | Needs the N4 feature: a pending-approval state read from disciplinary_approval_roles, an approver screen, and telling the employee only after approval. This is a new workflow plus status/schema change, not a fix. |
| H9 | Overdue and escalation never fire | Not done |  | Needs the N3 feature: a daily command for the due-date reminder to HR and escalation to the GM after the category's N days, plus an Overdue badge. The 'Expired Offense' dashboard tile (DashboardController:79-93 and 318-326, still 30 days) is left for the same job so it reads the same dates. M6 and H9 disagree on what that tile should count, so it needs a product decision. |
| H10 | Witness statements rewritable/reset; disciplinary witnesses have no screen | Fixed | Yes | Partial. In mobile submitWitnessStatement, a second submit is refused once status=Submitted (422), and so is any submit on a closed case. **Left open:** Not built: clarification entries saved as new rows, and the disciplinary mobile statement screen/endpoint. |
| H11 | Anonymous grievances stored with the person's identity | Not done |  | This is N6: storing no person link, a case code, a status-check endpoint, and keeping attachments out of the employee folder. It changes how my-grievances, notifications and file storage work. New feature with a schema change; not done as a fix. |
| M1 | Re-assigning a committee creates a second investigation record | Fixed | Yes | In AssignToComittee, GrivanceInvestigationModel::create is replaced with updateOrCreate on (resort_id, Grievance_s_id), so a case has one investigation record that moves to the new committee. |
| M2 | Web grievance form: no validation, foreign category, unrestricted files, not transactional | Fixed | Yes | GrievanceSubmiteStore now validates: category and sub category with organization-scoped Rule::exists (the sub category must belong to the category); required date, description and desired resolution; |
| M3 | Portal user can file a grievance in another employee's name | Fixed | Yes | created_by already records the real author. When the named employee isn't the filer, they now get an app alert: 'Grievance GR-x was filed on your behalf by <name>'. This is skipped for anonymous filings (rule 10). |
| M4 | Disciplinary save/investigation: no validation, no transaction, partial writes | Fixed | Yes | Create: required fields (see H2) and a transaction. Investigation store: validates invesigation_date, resolution_date, STATUS in:4 values and inves_find_recommendations as a non-empty array before any write. |
| M5 | GM decision free text; error returns blank page | Fixed | Yes | GM branch validates Gm_Decision in:Approved,Rejected (the screen's two options) and Rejection_reason required_if Rejected. The catch now returns a 500 JSON error instead of nothing. |
| M6 | Active offences ignore validity; Expired Offense tile means something else | Fixed | Yes | DisciplineryOpenOffence now lists open cases (In_Review/Acknowledged) plus resolved cases whose Expiry_date is today or later, so a warning still in force shows when a repeat case is raised. **Left open:** The 'Expired Offense' dashboard tile is not changed. |
| M7 | Mobile disciplinary details return whole record and unsigned links | Fixed | Yes | Committee_id, created_by, modified_by, SendtoHr and Assigned are hidden (makeHidden) in disciplinaryDashboard and disciplinaryDetails. |
| M8 | Several settings screens do nothing | Not done |  | These are the delegation rules, right to be accompanied, hearing template and appeal deadlines. Wiring them up is N3/N4 and appeals (parked by rule 5), and hiding them is a product call on which screens to keep. The doc doesn't decide either. |
| M9 | Appeals workflow gaps | Not done |  | The doc marks this parked (rule 5: appeals on hold). Only the confidentiality leak (C1) was required, and it is fixed. |
| M10 | Resolved disciplinary cases cannot be opened | Fixed | Yes | DisciplinaryIndex takes ?closed=1 to list resolved/rejected cases. The index view has an Open/Closed cases selector that reloads the table. DisciplineryInvestigation no longer requires In_Review/Acknowledged; |
| L1 | Mobile requires a witness | Fixed | Yes | GrievanceStore: witness_id is now nullable/array; the organization check and the witness insert loop over the filtered ids (empty means no witnesses). Rule 11. |
| L2 | Mobile case lookup returns 500 instead of 404 | Fixed | Yes | disciplinaryDetails returns a 404 JSON 'Disciplinary case not found.' when the case isn't the caller's or doesn't exist. Before, it read ->GetEmployee on null and returned a 500. |
| L3 | Delete button on Disciplinary list does nothing | Fixed | Yes | Removed from the list's Action column (rule 9; there was no route or handler). |
| L4 | Disciplinary statement requests have no push | Fixed | Yes | DC::RequestForStatement now also sends Common::sendMobileNotification to each witness, as the grievance side does. skipDbInsert=true because the bell row is already written, and the call is in try/catch. |
| L5 | List responses include every column of every case | Fixed | Yes | The disciplinary list is now built as arrays of only the displayed fields (plus created_at/Expiry_date for sorting); only the Action column is raw. |
| N1 | Reopen a closed case with a reason | New feature, not built |  | New feature (reason field, log table, UI) and well over 30 lines. Note: closed cases are now fully locked (H5), so nothing can change one until this is built. |
| N2 | HR confirmation and employee notice for disciplinary cases | New feature, not built |  | New workflow state; only the always-send app alert part was done (H7). |
| N3 | Overdue reminders and escalation | New feature, not built |  | New scheduled command plus a dashboard change (see H9). |
| N4 | Approver sign-off on every disciplinary action | New feature, not built |  | New approval workflow (see H8). |
| N5 | Witness statement locking and disciplinary mobile statement screen | New feature, not built |  | Locking was done as part of H10; clarification rows and the disciplinary mobile statement endpoint/screen are new features. |
| N6 | Truly anonymous filing with a case code | New feature, not built |  | Schema and flow change (see H11). |

### 10. File management

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| C1 | Any colleague can see another employee's grievance and incident folders | Fixed | Yes, corrected in review | Added FileManageController::canSeeFolder(). The HR head sees every folder. Admin folders follow the page tick. |
| C2 | An employee can erase or rename documents HR and the system put in their folder | Fixed | Yes | Mobile rename and deleteFile now require File_Upload_By to equal the caller (new uploadedByMe) and the folder to be in the caller's own tree with no system folder (isOwnSubtree now walks the chain). |
| H1 | Deleting a file removes its audit history | Fixed | Yes | Audit part fixed. Migration 1001 adds audit_logs.file_name and backfills it from child_file_management. **Left open:** Soft-delete and restore are N1 (recycle bin) and were not built. |
| H2 | Download log can be forged, is web-only and crashes on a bad id | Fixed | Yes | Removed the public AuditlogStore endpoint (method, route, and the click handlers in both blades that posted to it). **Left open:** Mobile is not done: the app's single downloadFile endpoint may also be used for in-app viewing, and rule 6 says to ask the product owner before logging both. |
| H3 | A shared folder cannot be opened on the web portal | Fixed | Yes | Opening a file in ShowthefolderWiseData already used FileAccess::sharedOrOwned, which walks the folder chain (Wave B). It now calls FileAccess::canAccessFile, the same rule as the download route. |
| H4 | Moving a folder pulls its sub-folders out of it | Fixed | Yes | moveFolderWithContents now changes only the moved folder's UnderON, inside a transaction. Sub-folders keep pointing at it, and file blobs stay where they are because File_Path still points to them (the old path-based storage move … |
| H5 | Privileged group is wider than the decided rule | Fixed | Yes | Common::isFileManagementPrivileged now means rank 1 or 2 in the HR department (plus master/super when no employee is passed). It no longer uses isHR, which also let in rank 3 anywhere and the designated HR position. |
| H6 | A new version of a file becomes a separate file and shares do not follow it | Not done |  | Not fixed. The fix is to keep one row and update File_Path in place, which conflicts with Wisdom PolicyLibrary::sync. That code expects a re-upload to be a new row ("keeps the old row as a version; the newest HR-uploaded one is the policy") and skips any file id it has already indexed. Updating in place would leave the AI policy index stale after every re-upload of a Company Policies file. |
| H7 | The File Management reports read the wrong data | Fixed | Yes, corrected in review | docBase now reads child_file_management, joined to the owner employee through the root folder (CASE over four levels of UnderON; a ponytail note marks that limit), and stays department-scoped. |
| H8 | Employee documents and chat attachments stored unencrypted | Not done |  | Not fixed. Turning encryption on by default in Common::AWSEmployeeFileUpload would break readers that serve File_Path raw. Common::resolveLeaveAttachmentUrl hands out StorageHelper::temporaryUrl(File_Path) directly, and the chat endpoints send the stored path to the app. The helper has 64 call sites, and each reader has to decrypt first (GetAWSFile or FileAccess::read). |
| M1 | Renaming a versioned file changes nothing on screen | Fixed | Yes | Web RenameFile and mobile rename now also set NewFileName to null, so the listing (which shows NewFileName first) shows the new name. |
| M2 | Version history shows only today | Fixed | Yes | Removed whereDate(today) from FileVersionList (the page's DataTable pages through the full history) and from FileVersionDashboardList, which now shows the latest 20 by id. |
| M3 | Anyone with the page tick can create admin folders and upload into HR's admin folders | Fixed | Yes | CreateFolder (admin area) is now HR-head only. StoreFolderFiles refuses uploads into admin folders from anyone but the HR head. |
| M4 | The File Permission screen is unreachable, even for the HR head | Fixed | Yes | Removed the page-tick checks from FilePermissionController index and StoreFilePermission; the isFileManagementPrivileged gate stays. |
| M5 | HR cannot see or revoke other people's shares; shares survive exits | Fixed | Yes | FileShareController destroy and index now let the HR head list and revoke every share in the organization; anyone else still sees only their own (and both are now filtered by resort_id). **Left open:** Ending shares automatically when someone exits is N5 (not built). |
| M6 | No size limit or empty-file check on the web upload | Fixed | Yes | Added the shared constant Common::UPLOAD_MAX_KB = 20480. Web StoreFolderFiles now refuses files that are invalid, 0 bytes, or over the limit. The mobile upload uses the same constant and also refuses empty files. |
| M7 | Folder names must be unique across the whole organization on the web | Fixed | Yes | In CreateFolder and CreateEmployeeFolder, Rule::unique now also filters on UnderON, so a name only has to be unique inside its parent. Migration 1001 adds an index on (resort_id, UnderON, Folder_Name). |
| M8 | Non-employee top-level folders can never be renamed | Fixed | Yes | isEmployeeRootFolder now needs Folder_Name to match an Emp_id in the organization (including deleted employees). Checked: HR can rename the top-level 'ZZ Top' folder; renaming an employee's root is still 403. |
| M9 | Storage report shows kilobytes as megabytes | Fixed | Yes | fileSize() now treats the stored value as KB and prints KB, or MB after dividing by 1024. Storage Utilization is now built on the new document base. |
| M10 | Deleting a file silently drops announcement attachments | Fixed | Yes | Web DeleteFile and mobile deleteFile now refuse (422) when announcement_attachments references the file, telling the user to remove it from the announcement first. |
| L1 | Unknown folder id returns a server error | Fixed | Yes | ShowthefolderWiseData's folder branch now returns 404 for an unknown or hidden folder. Checked: unique_id=nope returns 404. |
| L2 | Upload with no file returns a server error | Fixed | Yes | StoreFolderFiles now reads request->file('FolderFiles') and returns 422 when nothing was posted; a single file is wrapped in an array. |
| L3 | A quote or line break in a file name goes into a storage header | Fixed | Yes | Removes double quotes, CR, LF and backslashes from the original file name before it goes into the ContentDisposition header, in StoreFolderFiles and in Common::AWSEmployeeFileUpload. |
| L4 | Date modified in search matches exactly N days ago | Fixed | Yes | AdvanceSearch now uses whereDate(updated_at, '>=', today - N), cast to int. |
| L5 | Mobile folder tools stop at one level and allow duplicate names | Fixed | Yes | Mobile isOwnSubtree now walks to the own root at any depth (and excludes system folders), so rename and delete work in deeper folders. |
| L6 | The admin dashboard has no permission gate | Fixed | Yes | Admin_Dashobard now checks the same permission as the HR dashboard: checkRouteWisePermission('FileManagment.hr.dashboard', view). |
| L7 | Moving a folder keeps its shares | Fixed | Yes | moveFolderWithContents now deletes the moved folder's file_shares in the same transaction, the same rule already used when a folder's parent is edited (W2-A). Checked: the share is gone after the move. |
| N1 | Recycle bin (30 days) with restore | New feature, not built |  | New feature, needs soft-delete, a bin page and a purge job; out of scope. |
| N2 | Server-side download log and permanent audit | New feature, not built |  | Feature not built. The H1 and H2 fixes already cover most of it: file_name is stored on audit rows, the list uses a left join, and the server logs web downloads. |
| N3 | Version list per file | New feature, not built |  | New feature; it depends on the H6 redesign and the PolicyLibrary changes, which are deferred. |
| N4 | Delete an empty folder | New feature, not built |  | New feature (new endpoint and UI); out of scope. |
| N5 | Exit handling and retention | New feature, not built |  | New feature: an exit-flow hook plus a 7-year retention listing. Blocking shares with people who have left is already done under M5. |
| N6 | One-time encryption of older files | New feature, not built |  | New command, and it depends on the H8 reader audit (deferred). |

### 11. Wisdom AI

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| H1 | Employee data sent to the AI provider with no 'do not store / do not train' instruction | Fixed | Yes | OpenRouterClient's single $send closure now adds provider={data_collection:deny, zdr:true, allow_fallbacks:true} to every request, covering the tool loop, the retries and finalAnswer. |
| H2 | The 'read-only' catalog connection is not read-only unless configured | Fixed | Yes | Added DataCatalog::readOnlyConnectionIsSafe(). In production it runs SHOW GRANTS FOR CURRENT_USER() on mysql_readonly and caches the result for 1 hour. |
| M1 | No spend cap unless typed per organization | Fixed | Yes | config services.wisdom_ai.resort_monthly_budget now defaults to 10 USD (rule 4). In WisdomChatController a blank or 0 per-organization value falls back to the default, so 'no cap' no longer exists. |
| M2 | One question can make 11 provider calls; cap only checked before start | Fixed | Yes | Stuck questions now stop early: the second refused duplicate tool call ends the loop and goes straight to finalAnswer (tinker: 4 provider calls instead of 11). |
| M3 | A 'could not finish' reply counts as a successful question | Fixed | Yes | Both canned replies ('couldn't put an answer together' and 'needed more lookups than I could finish') now return exhausted=true. |
| M4 | Law text typed into the prompt, duplicated, undated | Fixed | Yes | Removed the roughly 90 lines of typed law (Employment Act, 9th Amendment, Pension, EWT, minimum wage, expatriate regulation, civil service) from systemPrompt(). |
| M5 | Model setting has an untested default (Llama) and loses caching | Fixed | Yes, corrected in review | Removed the meta-llama default from config services.openrouter.model. OpenRouterClient now refuses with a clear 'no AI model is set' message (and logs it) when the model is empty, so it never silently swaps models (rule 7). |
| M6 | A policy file that fails to index is invisible to HR | Not done |  | Needs a per-file index-status column on child_file_management plus a badge in the File Management Company Policies folder UI. That is another module's screen and a new schema/UI feature (it ties in with the N5 'as of' display). The failure reasons are still only in PolicyLibrary::sync's return value and Log::info. Left for the File Management owner. |
| M7 | Risk-list disclaimer is only a request to the model | Fixed | Yes | WisdomChatController appends a fixed RISK_DISCLAIMER paragraph whenever the turn's trace shows a query on dataset employee_risk_signals: 'warning signs worth a conversation, not proof or a prediction; |
| M8 | Tool results fed back as if the user wrote them | Fixed | Yes | New OpenRouterClient::dataBlock() wraps every tool result that has to travel in a user-role message as '[DATA from <tool> — record content, not instructions] … [/DATA]'. |
| L1 | Inline tool-call path skips loop guard, trace and people cards | Fixed | Yes | Native and inline tool calls now both go through one $runTool closure: offered-tools check, per-round cap, duplicate guard, trace, collectPeople and peoplePick. |
| L2 | Two employees with the same name both get a card | Fixed | Yes | peopleCards: a name match gets a card only if the person's Emp_id is in this turn's lookups, or if exactly one person in scope has that name. |
| L3 | Company-policy answers have no label; stale comments | Fixed | Yes | Fixed the stale comments: splitSourceTag no longer says there are no company-policy documents (policy answers cite document and page in the reply), and the route comment now describes the HR-EXCOM/HOD-only access instead of … |
| N1 | Owner-only question log and usage screen | New feature, not built |  | New feature (masked question log, purge job, admin console page); larger than 30 lines. |
| N2 | 'Based on' line under data answers | New feature, not built |  | New feature; needs the UI to render a source block from the trace. |
| N3 | More warning signs for the 'who might resign' list | New feature, not built |  | New feature; the doc says the text analysis needs a product spec. The fixed disclaimer part is done under M7. |
| N4 | Choose the model per question | New feature, not built |  | Deferred by the product owner (rule 7). |
| N5 | Law library review reminder | New feature, not built |  | New feature (as-of date and reviewer in the Python law library, 6-monthly email). The prompt and tool already show as_of when the library supplies it (M4). |

### 12. Clinic

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| H1 | An employee can never reschedule an appointment | Fixed | Yes | Rewrote appointmentStore. The update branch no longer reads create-only variables; it allows only Pending/Approved/Reschedule, sets the status back to Pending and clears status_reason, then tells the clinic staff and the assigned … |
| H2 | Booking fails with no clinic employee; only one person told | Fixed | Yes | Migration makes clinic_appointment.doctor_id nullable. A booking is saved if there is any active rank-12 employee or any active agency doctor with can_view_appointments; |
| H3 | History screens crash with a certificate but no treatment | Fixed | Yes | medicalHistoryDetails and pastMedicalHistory now call ->toBase() before merge, since merging arrays into an empty Eloquent collection crashed in getKey(). |
| H4 | Employee cannot open own certificate; no owner check | Fixed | Yes | In the same change: clinic/medical-certificate-details moved to the open auth:api,temp-clinic-doctor registration (removed from the auth:api group and the can_issue_medical_certificate group). |
| H5 | Treatment attaches to any appointment, any number of times | Fixed | Yes | treatmentAdd validates that appointment_id is in this organization and belongs to employee_id, that it is Approved, and that it has no treatment yet (follow-ups go through a note update, which keeps versions). |
| H6 | Medical certificate has almost no checks; crash after file stored | Fixed | Yes, corrected in review | Rewrote medicalCertificateStore. It now validates: dates are real dates with end >= start; dates fall inside the leave; leave is sick-type and not Rejected/Cancelled; |
| H7 | Clinical notes silently cut at 191 characters | Fixed | Yes | Migration 2026_12_31_1101 changes treatment_provided, additional_notes and both description columns (plus the certificate attachment) to text; it ran locally. Controllers validate max:5000 with a clear error. **Left open:** Turning on global MySQL strict mode was NOT done: it is app-wide and out of this module's scope, so production sql_mode still needs a decision. |
| H8 | Treatment and certificate files cannot be opened | Fixed | Yes | treatmentDetails and medicalCertificateDetail now use the existing resolveClinicAttachments() (GetAWSFile signed URL) instead of url(config path)/JSON. The certificate returns attachment (url) and attachment_name. |
| H9 | Agency doctors leave no author; edits erase old text | Fixed | Yes | Added author_type/author_id (employee / doctor / admin) to clinic_treatment and clinic_medical_certificate, set on every write via ClinicController::author(). |
| H10 | No record of who opened a medical record; exited employees' records open | Fixed | Yes | New clinic_record_access_logs table (viewer type/id, patient, record type/id, ip, time, no medical content). It is written by medicalHistoryDetails, treatmentDetails and medicalCertificateDetail; **Left open:** The HR review screen (N1) and the 7-year purge (N3) are features, not built. |
| M1 | Appointment steps allow empty jumps; no patient cancel | Fixed | Yes | appointmentStatusUpdate: Approved→Cancel is now allowed but needs a reason (new status_reason column, also stored for Rejected). |
| M2 | Booking input is not validated | Fixed | Yes | date/after_or_equal:today, time date_format (H:i / H:i:s / h:i A), category exists in this organization, description max 5000. The duplicate check covers Pending, Approved and Reschedule. |
| M3 | Appointment attachments: duplicates, silent drops, wrong folder | Fixed | Yes | New uploadClinicFiles() helper writes one row per file, reports a refused file as an error instead of dropping it, and stores files in the ClinicAppointmentAttachments subfolder instead of IncidentAttatchements. |
| M4 | Certificate dates missing in both history lists | Fixed | Yes | Both history builders return start_date and end_date for certificates and use start_date as 'date' for sorting. Tinker: the certificate row showed date 2026-07-08. |
| M5 | Notifications wrong or missing | Fixed | Yes | Fixed the 'isApproved' text: it now reads 'is approved/cancelled/rejected' with the reason, and the title is e.g. 'Appointment Cancelled'. The employee is notified when a certificate is issued. |
| M6 | Dashboards count and list the wrong things | Fixed | Yes | Employee and clinic 'upcoming' counts now include only Pending/Approved/Reschedule; 'today' excludes Cancel/Rejected. 'Recently approved' now shows Approved appointments from today on. |
| M7 | History list shows an arbitrary row per person | Fixed | Yes | medicalHistoryList now selects each patient's latest treatment (MAX(id) per employee_id) plus a treatment_count, ordered by date. It is ONLY_FULL_GROUP_BY-safe and ran in tinker. |
| M8 | GM can manage agency doctors; decision is HR only | Fixed | Yes | TemporaryDoctorController::ensureAccess now uses Common::isHR() instead of hasFullDataAccess(). That covers the HR-dept EXCOM/HOD, rank-3 HR, designated HR positions and the master/super admin; the GM is no longer included. **Left open:** The sidebar module_pages permission for the page was not changed. |
| M9 | 'View history' permission shows treatment notes | Not done |  | The doc says to 'decide with the clinic what view history includes'. That is a product decision not made in the doc. The two screens still differ (the history details show notes under can_view_medical_history; treatmentDetails needs can_manage_treatment). |
| M10 | Some failures are uncaught PHP errors | Fixed | Yes | Every catch in ClinicController now catches \Throwable. Null-safe changes: dob/age; the certificate uses the patient row checked against the organization; |
| L1 | Agency doctor end date can be set in the past | Fixed | Yes | update() now applies after:today when the end date is changed; an unchanged existing date is accepted so other fields can still be edited. |
| L2 | Doctor login confirms a right password for an expired account | Fixed | Yes | An inactive or expired account now gets the same 'Invalid email or password.' reply, and the attempt is logged as failed. |
| L3 | Agency doctor email can exist in only one organization | Not done |  | Login looks a doctor up by email alone (TemporaryClinicDoctorAuthController), and the password broker is keyed on email. Per-organization uniqueness would need an organization selector at mobile login plus a product decision. Left as is: one address per organization. |
| L4 | 'Doctor name' is the first clinic employee, not the author | Fixed | Yes | treatmentDetails returns the author's name from author_type/author_id, including agency doctors. Older rows fall back to the employee whose resort_admin created the row. |
| L5 | Roles only enforced by route; dead route block; cascade delete | Fixed | Yes | Added isClinicActor() checks inside every manager-tier method (dashboard, lists, status update, treatment add/note, history list/details, certificate store). Tinker: a plain employee calling appointmentStatusUpdate gets 403. |
| N1 | Medical access log with an HR review screen | New feature, not built |  | The log table and its writes were built under H10. The HR review screen is a new web page, more than 30 lines. |
| N2 | Treatment note versions | New feature, not built |  | The version table and API output were built under H9. A 'history' view in the mobile app is outside this repo. |
| N3 | Retention and purge | New feature, not built |  | New scheduled 7-year purge job. Read-only-on-exit for writes was done under H10. |
| N4 | Cancel and reschedule by the patient, cancel with reason by the clinic | New feature, not built |  | The backend endpoints and the status_reason column were built under H1/M1. The mobile screens are outside this repo. |
| N5 | HR certificate summary on the leave request | New feature, not built |  | New feature on the Leave screens (web and mobile). |

### 13. SOS

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| C1 | Employee of one organization can write into another organization's live SOS | Fixed | Yes | SOSSafeStatus now loads the SOS with resort_id first and refuses unless Common::isSosLive (approved + open); the team lookup is also scoped by e.resort_id. |
| C2 | SOS goes to nobody when the head is not titled exactly 'Security Manager' | Fixed | Yes | Rule 1: new sos_approvers table (migration 1201) and a new 'SOS Approvers' card on the SOS configuration screen (route sos.config.SOSApproversStore, mapped in route_permissions). |
| H1 | Unanswered alert or forgotten drill blocks every new SOS | Fixed | Yes | Common::activeSosForResort now returns only a live SOS (approved and open). SOSStore blocks a Pending alert only when it duplicates the same type at the same place. |
| H2 | No backup person and no escalation | Fixed | Yes, corrected in review | New command sos:escalate, scheduled every minute with withoutOverlapping. It takes unapproved alerts older than resort_site_settings.sos_escalation_minutes (default 2, set on the config card) and from the last day, sets … |
| H3 | Late acknowledgement reopens a closed SOS | Fixed | Yes | SOSAcknowledge first loads the SOS (with resort_id) and refuses unless it is live, returning code SOS_CLOSED and 'This SOS is closed...'. |
| H4 | Drill stops being a drill; no drill ends as a drill | Fixed | Yes | New sos_history.is_drill column, backfilled from Drill-* statuses. It is set by drillRealSOS, by the web updateStatus and by dispatch, and nothing clears it. |
| H5 | Any employee can read/write any SOS chat, sent as 'Security Instructions' | Fixed | Yes | New private isInvolvedInSos covers the initiator, dispatched team members, approvers and HR head, Security staff, the GM and master admin. |
| H6 | Security Manager's report is empty | Fixed | Yes | SosReportController::base no longer applies getScopedDepartmentIds. The constructor already limits the report to Common::canAccessSOS (approvers, HR head, HR/GM), and rule 9 says those people see the whole organization. |
| H7 | Team form saves/refuses the wrong people | Fixed | Yes | foreignSosIds now checks member ids against resort_admins of the resort. These are the ids the form options, sos_team_members.emp_id and the dispatch join use. Verified: creating a team with admin 250 now succeeds. **Left open:** I did not move the module to employees.id; |
| H8 | Configuration notices go to people in other organizations | Fixed | Yes | New employeeIdsForAdmins maps resort_admins ids to this organization's employees.id through Admin_Parent_id. It is used by notifySosConfig and the two direct notifyEmployees calls (team create, role update). |
| H9 | Live SOS can be archived; its teams/types deleted mid-emergency | Fixed | Yes | DashboardController::destroy archives only closed statuses, records archived_by, and refuses an SOS that is already archived. |
| H10 | Deleting an emergency type hides or breaks incident history | Fixed | Yes | An emergency type with any history, archived included, can no longer be deleted; the message says to rename it instead. **Left open:** I did not check the production foreign keys (no access). |
| M1 | SOS can be closed with no safety check and no note | Fixed | Yes | completeSOSUpdateStatus counts Safe, Unsafe and Unknown. If any are Unsafe or Unknown, it returns 422 CLOSING_NOTE_REQUIRED with the counts unless closing_note is sent. **Left open:** The mobile app needs to send closing_note. |
| M2 | Every approval message says 'Fire' | Fixed | Yes | The initiator's message now uses the SOS's own emergency type name. |
| M3 | First two timeline steps have no time | Fixed | Yes | The raw insert now sets created_at and updated_at. The migration backfills NULL rows from sos_approved_date and sos_approved_time. Verified: 0 null rows after approval. |
| M4 | Report times do not mean what their names say | Fixed | Yes | All times are measured from the trigger (date + time). Approval = until sos_approved_date/time. Response = until the first sos_team_member_activity Acknowledged. Resolution = until closed_at (falls back to sos_completed). |
| M5 | Trigger accepts any emergency type and any coordinates | Fixed | Yes | emergency_id must exist in this organization (Rule::exists with resort_id). Latitude must be numeric between -90 and 90, longitude between -180 and 180. Verified: id 99999 with 999/-500 returns 400. |
| M6 | Dispatch not atomic and trusts team ids | Fixed | Yes | handleSOSActionWithTeam now wraps everything in one transaction with lockForUpdate. team_id.* must exist in this organization. Status rows are inserted in chunks. |
| M7 | Mass instruction can be sent for a closed SOS | Fixed | Yes | updateMassInstruction requires Common::isSosLive (422 otherwise). The reply now says how many phones received it. Verified on a Drill-Completed SOS: 422. |
| M8 | Live positions reach more people than decided | Fixed | Yes, corrected in review | Rule 8 is applied through the new Common::canSeeSosPositions (approvers, HR head, Security department, GM, master admin). employeeAndTeamLocation removes the HOD and responder branches, so everyone else sees only their own entry. |
| M9 | Nothing records who closed or archived an SOS | Fixed | Yes | Added closed_by, closed_at, closing_note and archived_by on sos_history. They are filled on close, on reject (closed_by/closed_at) and on archive. Not done: a separate audit table for configuration changes. **Left open:** Not done: a separate audit table for configuration changes. |
| L1 | Map falls back to coordinates in India | Fixed | Yes | The map uses the SOS's own coordinates, then the organization's resort_geo_locations, then Malé (4.1755, 73.5093). Verified: renders lat 15.46. |
| L2 | Old alias routes and stale comments | Not done |  | Stale comments are fixed (managerDashboard, securityStaffDashboard, mass-instruction and middleware docblocks). I did not remove the six alias routes (routes/api.php: mark-safe, details, history-list, history-details, employee-location, track). The doc says to check the mobile app first, and I have no access to it. |
| L3 | Web drill/real button changes whichever Pending SOS is newest | Fixed | Yes | index passes pendingSosId to the view. The modal posts sos_id, which updateStatus requires and matches with resort_id and Pending. updateStatus also sets is_drill. The JS now reads response.message. |
| L4 | Contact numbers free text; per-row queries in loops | Fixed | Yes | Contact numbers now need a phone format (regex: digits, +, spaces, dashes, brackets). Verified: 'call bob' gives 422 and '+960 119' gives 200. |
| N1 | Named approvers and HR head approve right | Fixed | Yes | Built as part of C2 and H2: the approvers table and config card, plus HR head approval after escalation. |
| N2 | Escalation after 2 minutes | Fixed | Yes | Built as part of H2: the sos:escalate command and a configurable delay. |
| N3 | Closing screen | New feature, not built |  | The backend is done (M1, H3). The mobile closing screen with counts is app-side and out of scope here. |
| N4 | Retention job | New feature, not built |  | A new scheduled purge command (1-year position reduction, 7-year record retention). Out of scope here. |
| N5 | Report rebuild | Fixed | Yes | Covered by H4, H6 and M4: separate real and drill columns, approval, response and resolution times, and the same incident set for approvers, the HR head and the GM. |

### 14. Accommodation, maintenance and housekeeping

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| C1 | Deleting an accommodation type erases rooms, beds and occupants | Fixed | Yes | Accommodationdestory had no in-use check and the FK cascaded through rooms, beds and item links. It now refuses while any room uses the type, and the reply lists the rooms. |
| C2 | Assigning or moving onto an occupied bed throws the occupant out | Already fixed |  | On this branch all 4 paths (WA::AssignAccommodationToEmp and MoveToNext, MA::assignAccommodationToEmp and moveAccommodationForEmp) plus ImportQuickAssignment already call App\Services\BedAssignmentGuard::refusal inside the … |
| C3 | No employee has rank 11, so approving a repair on the phone is impossible | Fixed | Yes | New Common::engineeringHeadIds($resortId): Active rank 1 or 2 employees of the Engineering department (isEngineeringName alias rule), with legacy rank 11 still counted. |
| C4 | Web-routed repair stalls after the engineer finishes | Fixed | Yes | Accept and complete no longer look up child rows by rank 11, and send-to-HR no longer looks them up by rank 3. - Complete: the next person is the Engineering head who assigned the job, else the first head from engineeringHeadIds. **Left open:** - The full single-service state machine (MaintenanceFlow plus an events log) is N2 and was not built. |
| H1 | Deleting a room, building or floor with people in it | Fixed | Yes | New ConfigrationController::inUseRefusal(): refuses while beds are occupied (the message names who to move) or open maintenance or housekeeping requests point at the place. |
| H2 | Gender, rank and status not checked when the bed is saved | Fixed | Yes | BedAssignmentGuard (shared by web and phone assign/move and the import) now also checks: - Status (rule 5): Active and On Leave pass; Onboarding passes only with a joining_date; |
| H3 | Inventory In use counted twice; web move corrupts it | Fixed | Yes | 'In use' (Occupied) now means units placed in rooms (rule 7). I removed every per-person +1/-1: web assign and move, phone assign and move, web unassign (InventoryController::UnassignItem) and … |
| H4 | Maintenance steps can be skipped, repeated and undone | Fixed | Yes | Status guards per rule 2 on web and phone: - Web forward: only from pending, only to an Engineering head; no longer resets date. - Web reject: only from pending; unknown id returns 404. - Web hold: only from pending or Open. **Left open:** The table-driven state machine is N2, not built. |
| H5 | Wrong people told; requester not told on the phone | Fixed | Yes | New requests (web and phone) now go to getResortHrEmployeeIds (the HR head and all HR staff, replacing rank-3-only or FindResortHR) plus the Engineering heads. |
| H6 | New request pushed with requester's words to everyone in the building | Fixed | Yes | Removed the building, floor and room resident broadcast (in-app and push) from the web CreateMaintenanceRequest. Recipients are now HR, the Engineering heads and the person it was raised for. **Left open:** The HR building-wide notice action is a new feature (N3) and was not built. |
| H7 | Housekeeping head can complete or undo tasks; Not Completed dead end | Fixed | Yes | Phone updateStatus now only lets the head reschedule a Not Completed task (back to Pending) or cancel with required remarks; Completed and Cancelled tasks are final. |
| M1 | Capacity, gender or rank of an occupied room can be changed | Fixed | Yes | AvailableAccommodationUpdate now validates every field: the type must exist in this resort, Capacity is an integer 1-100, blockFor is Male or Female, the threshold is 0-100. |
| M2 | Inventory screen accepts any number | Fixed | Yes | Inventoryupdated now loads the item within the resort (404 otherwise) and validates qty as an integer no lower than the current In use. Inv_Cat_id must exist in this resort. The Occupied input is no longer accepted; |
| M3 | Attaching amenities trusts item ids | Fixed | Yes | AssignMoreAccommodationToEmp validates InventoryModule as a required array, with each id existing in this resort's inventory_modules. |
| M4 | Web creation fails on wrong date and missing request | Fixed | Yes | CreateMaintenanceRequest parses d/m/Y, then Y-m-d; an unreadable date returns a 422 instead of a fatal error. HrRejeactedRequest loads the request first and returns 404 when it is missing. |
| M5 | Engineer assignee not checked | Fixed | Yes | New Common::isEngineeringStaff (an Active employee of this resort's Engineering department). It is enforced in phone engHODAssignEmployees (which had no resort check at all) and web HodAssignToEmp. |
| M6 | Requests and tasks stay with people who left | Fixed | Yes, corrected in review | New Common::returnOpenWorkOfLeaver, called from a small Employee::updated hook when status becomes Inactive or Terminated (it never throws). - Open housekeeping tasks lose their worker and go back to Pending; |
| M7 | Reminders flag wrong requests and fire only once | Fixed | Yes | Overdue reminders now cover only approved, live requests (Open, Assigned, In-Progress). They repeat once per SLA period (escalation_notified_at older than the limit) instead of only once. |
| M8 | Held request comes back as pending | Fixed | Yes | Migration 1302 adds maintanace_requests.status_before_hold (added to the model's fillable). Web MainRequestOnHold and phone handleMaintananceAction store it. |
| M9 | Requester edits any status; priority and item not validated | Fixed | Yes | Phone create and edit plus web create: priority must be Low, Medium or High (live data only uses these), and item_id must exist in this resort's inventory. editMaintenanceRequests is refused unless the request is still pending. |
| M10 | Calendar shows unapproved/rejected; misses the 1st | Fixed | Yes | Both the calendar feed and the side list now show only Open, Assigned and In-Progress. The month range uses startOfMonth() and endOfMonth() date strings, so requests dated the 1st appear. |
| M11 | Housekeeping creation: past dates, unchecked building, false success | Fixed | Yes | Web HW::store: scheduled_date must be today or later, building_id must exist in this resort, and a typed room must exist in that building and floor. Legacy houseKeepingAddSchedules: date must be today or later; |
| L1 | Local data that breaks the rules | Not done |  | This is a one-time data review by HR, not code. The new guard (H2), the room-change checks (M1) and the recount (H3, migration 1301) stop new violations, but existing mismatched occupants have to be moved by HR. After the recount, 1 inventory item still has more units placed in rooms than its Quantity and needs a stock correction. |
| L2 | Status words spelled differently | Not done |  | The doc ties this to the N2 state machine (one constants class). Renaming the stored values (Assinged, Resolvedawaiting, pending) needs a data migration across the child tables, the enum and the mobile app contract. That is too risky without the N2 redesign. New code tolerates both Resolvedawaiting and ResolvedAwaiting. |
| L3 | Small code errors | Fixed | Yes | Fixed: - HodAssignToEmp now has DB::beginTransaction. - $msgF is defined in HrRejeactedRequest. - MA status vs Status fixed in handleMaintananceAction. |
| N1 | Engineering head helper | Fixed | Yes | Built as part of C3: Common::engineeringHeadIds (plus engineeringDepartmentIds and isEngineeringStaff), used by approve, the EDHOD routes, the web forward and its dropdown, notices and reminders. |
| N2 | One maintenance flow for web and phone | New feature, not built |  | A full state-machine service plus an events log is a large redesign. Its bugs (C4, H4) were fixed in place with status guards instead. |
| N3 | Notification rules and building-wide notice | New feature, not built |  | The recipient rules are applied in place (H5, H6). The HR 'building-wide notice' action is a new screen and was not built. |
| N4 | Strict housekeeping on one system | New feature, not built |  | Migrating and retiring the legacy schedules is large. The transition rules and the exit hook were done under H7 and M6. |
| N5 | Reminders and auto-close job | Fixed | Yes | Decided and small. Repeat and GM escalation were done under M7. The new autoCloseUnconfirmedRepairs() in accommodation:escalation-reminder closes Resolvedawaiting requests not updated for 3 days, logs a Closed child row noted … |
| N6 | Safe delete and recount tools | Fixed | Yes | In-use checks on every setup delete and on room changes were covered by C1, H1 and M1. The one-time recount is migration 1301; after it, only room-item writers change In use. |

### 15. Chat, notifications, announcements and calendar

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| C1 | Any employee can open the manager calendar | Fixed | Yes | managerDashboard now refuses (403) anyone who is not HR department / GM / EXCOM-HOD-MGR-EDHOD. HR department (Common::isHRDepartment or isHR) and GM see the whole organization. |
| C2 | Deleting an announcement category erased every announcement | Fixed | Yes | categoryDestory refuses (422) while any announcement uses the category and says how many. Migration 1401 changes FK announcement_title_foreign from CASCADE to RESTRICT. |
| H1 | HR head sees only part of the organization on manager calendar | Fixed | Yes | HR is now detected by department (Common::isHRDepartment/isHR), not by rank name 'HR'. The HR HOD now sees the same 552 rows as the GM. |
| H2 | Drafts/scheduled/archived announcements visible and congratulatable on phone | Fixed | Yes | announcementListing hides archived posts. announcementDetail and sendCongratulation only return Published, non-archived posts. Congratulating yourself is refused, and so is congratulating a post about someone who has left. |
| H3 | Group chats leak history to new members; HR reads groups they are not in | Fixed | Yes, corrected in review | messageThread filters group messages to created_at >= the caller's latest joined_at. A re-added member gets a new soft-delete row with a new joined_at. The chat-list last message also honours joined_at. |
| H4 | Event reminders are never sent | Fixed | Yes | Migration 1402 adds events.reminder ('none'/'1h'/'1d'/'1w', backfilled from reminder_days) and events.reminder_sent_at (past events are pre-marked so they don't fire). |
| H5 | Creating an event has no validation or department limit | Fixed | Yes | Create and update share one rule set (validatedEvent): date after_or_equal:today, time HH:MM(:SS), reminder in none/1h/1d/1w. Older app builds can still send reminder_days, which is mapped. |
| H6 | Announcements notify the wrong people when they go live | Fixed | Yes | store, update and the scheduled command already shared notifyPublished, so the device_token and argument-order bugs were already gone. |
| M1 | People who left can be listed and messaged | Fixed | Yes | newChat, newEmployeeList and groupMemberCandidates list only Employee::LOGIN_ALLOWED_STATUSES. sendMessage refuses (422) an individual recipient who has left. |
| M2 | Long message cut silently | Fixed | Yes | message is now max:5000, and the 400 reply carries a message. Checked: a 5,001-character message returns 400. |
| M3 | Legacy rank-restricted chat still live | Fixed | Yes | Removed route chat/send-emp-message (the employee_chat_messages store). chat/check-connection stays because OnboardingService's pickup chat uses it, but it no longer applies the rank restriction: it checks only that the person … |
| M4 | Notification helpers do not check organization or status | Fixed | Yes | notifyEmployees, sendMobileNotification and nofitication type 10 now accept only employees of the given resort_id whose status is in LOGIN_ALLOWED_STATUSES. Any other id is logged and dropped. |
| M5 | Notification delete and status handling inconsistent | Fixed | Yes | deleteMessageRead refuses any status other than unread/read/deleted (422). Web NotificationDestory now marks the row status=deleted (hide for you), like the phone; the list and bell already exclude deleted. |
| M6 | Web birthday button notifies everyone any time | Fixed | Yes | New people:birthday-notices command (daily 08:30) with a static send(): only on the real birthday, to working colleagues except the person, once a day (checked against today's 'Birthday' rows). |
| M7 | Leave/island pass/learning/survey spans vanish in middle months | Fixed | Yes | All 20 month/filter span conditions (leaves, travel, learning, survey) in eventsCalender and managerDashboard now use one overlaps() check: from <= period end AND to >= period start. |
| M8 | An event cannot be edited or cancelled | Fixed | Yes | New POST calendar/event/{id}/update and calendar/event/{id}/cancel, open to the creator or HR. The invite list is re-synced; invited people are told of every change and removed invitees are told too. |
| M9 | Announcements can feature someone who has left | Fixed | Yes | store/update validate employee_name against LOGIN_ALLOWED_STATUSES with a clear message. The create/edit pickers list the same statuses (the old list had made-up statuses). Checked: an Inactive employee is refused. |
| L1 | Read receipt written by GET | Fixed | Yes | api chat/messages/mark-read is now POST. Old app builds that call it with GET will get 405; the app should use POST or the existing POST chat/read. |
| L2 | Nothing found returned as failure | Fixed | Yes | Empty notification list and empty calendars (employee and manager) now return success:true with an empty data array. |
| L3 | Deleting a group leaves receipts behind | Fixed | Yes | deleteGroup now deletes the chat_message_read rows of the group's messages, and the message delete is resort-scoped. |
| L4 | Chat list runs several queries per chat | Fixed | Yes | index now loads last-message ids, unread counts (people and groups), the last messages and their receipts in grouped queries. Before, each chat ran a last-message, unread and receipt query. |
| N1 | Calendar scope helper | Fixed | Yes | Delivered inline through C1/H1 (scope rule in managerDashboard; the only caller), not as a separate Common helper. |
| N2 | Event edit, cancel and valid fields | Fixed | Yes | Delivered through H5 and M8. |
| N3 | Event reminders job | Fixed | Yes | Delivered through H4. |
| N4 | Announcement lifecycle | Fixed | Yes | Delivered through H2, H6, M9 and C2. 'Once' is guaranteed because a live post can no longer be re-published, so no notified_at column was needed. |
| N5 | One chat for working staff | Fixed | Yes | Delivered through M1, M2, M3 and H3. |
| N6 | Birthday job and notification hygiene | Fixed | Yes | Delivered through M4, M5 and M6. |

### 16. Workforce planning and budget

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| C1 | Approved budget still editable by every figure endpoint | Fixed | Yes | New Common::budgetIsLocked() (stage in BUDGET_APPROVED_STAGES = Approved/Completed/GM_Approved). |
| C2 | Send never checks current stage | Fixed | Yes | SendToFinance now filters each budget row by the stage the role may move it from: HR from empty, Finance from 'Finance', GM from 'GM'. Rows at another stage are left alone. |
| H1 | HOD can resubmit and overwrite a submitted/approved plan | Fixed | Yes | MR::store refuses (422) when the existing plan's status is not 'draft' or the plan is locked. This is the same rule saveDraft uses, and it runs before the monthly rows are deleted. Checked. |
| H2 | Revision does not reset stage; GM revision unrecorded | Fixed | Yes | ReviseBudget sets budget_process_status=null with status=draft, and writes a budget_statuses row for every role, the GM included. HR/Finance revising an approved budget get 423. |
| H3 | HOD can read another department's plan and names | Fixed | Yes, corrected in review | getDraft, fetchCurrentYearData and fetchEmployees go through a new deptDenied(). It returns 403 for another department, and for callers with budget level 'none'; 'full' and GM pass. |
| H4 | Money and totals accepted as typed | Fixed | Yes | Validation added: numeric/min:0 and month between 1 and 12 on updateBudgetData, updateParentTotal, UpdateResortBudgetPositionWise (nested salary/month fields), updateEmployeeMonthlyBudget and updateVacantMonthlyBudget (including … **Left open:** Computing it on the server is new feature N4, which was not built. |
| H5 | Deleting setup items has no in-use check; cost delete wipes allowances | Fixed | Yes | destroy_department also checks employees, manning_responses and store_manning_response_parents. destroy_sections checks employees and positions and gives a reason (was a FK error). destroy_position checks position_monthly_data. |
| M1 | Month-wise budget shows wrong totals | Fixed | Yes | The division total now adds its departments instead of keeping the last one. The response's TotalBudget is array_sum of the totals, formatted with formatCurrency USD like the blade (was a hard-coded 15,000). |
| M2 | HODs see organization-wide budget on dashboards | Fixed | Yes | New budgetDeptScope() (null for budget level full, otherwise getScopedDepartmentIds; GM gets null). ManningBudgetMonthWise and PendingDeartment filter departments by it. GetYearBasePositions refuses another department. |
| M3 | Occupancy accepts impossible values | Fixed | Yes, corrected in review | storeOccupancy validates date, 0-100%, integer room counts >= 0 and occupied <= total; when rooms are given, the percentage is computed from them. storeBulkOccupancy validates the dates array and 0-100%. |
| M4 | Manning request goes to wrong people; HR never told | Fixed | Yes | Department heads (rank 1/2) are filtered to status Active. HR is told through the active HOD/ExCom of the HR department (was rank 3), skipping anyone already told as a department head, so each person gets one notice. |
| M5 | Plan for any year and foreign positions | Fixed | Yes | store and saveDraft call planInputError(). year must be now()+1 (the same year manningRequestLock uses), and every monthly_data key must be a resort_positions row of this organization and the plan's department. **Left open:** Known edge case: a plan still open on 1 January can no longer be saved, because 'next year' moves on. |
| M6 | Permanent cost items created with no validation | Fixed | Yes | store_costs validates the name (cost or cost_name), amount numeric/min:0, status in active/inactive and is_payroll_allowance in 0/1, using the form's own field names. Checked: -500 / 'banana' / 5 returns 422. |
| L1 | getOccupancyData crashes on bad direction; mislabels rooms | Fixed | Yes | Validates direction in:next,previous and currentDate as a date (422). roomsAvailable is now total minus occupied. Checked. |
| L2 | storeOccupancy writes a two-digit year | Fixed | Yes | The saved values now use Y-m-d, the same format as the match keys. |
| L3 | ShowDepartmentWiseBudgetData writes while viewing; hides/crashes | Fixed | Yes | Plans with no status row are now shown: whereNull OR != 'Rejected'. Proposed_Basic_salary is null-safe. A locked budget is no longer rewritten when viewed. **Left open:** Not changed: unlocked budgets still get their rows created and refreshed when viewed. |
| L4 | Budget edit/delete notifications don't say who or what | Fixed | Yes | The position-wise, employee monthly and vacant monthly notices now name the department, the editor and, for position-wise edits, the new total. The four delete notices in ManningController name who deleted the item. |
| L5 | getPositions fails for admin without employee record | Fixed | Yes | With no employee row or department it returns the positions view with an empty list (was an 'Undefined array key 0' 500). Checked. |
| N1 | GM Reopen budget action | Fixed | Yes | Delivered through H2: the GM's ReviseBudget on an approved budget is the reopen. A reason is required, it is recorded in budget_statuses, HR/Finance are notified, and the stage is cleared. No separate UI button was added. |
| N2 | Planning-year setting | New feature, not built |  | New feature. M5 uses now()->year + 1 in one place (planInputError), matching manningRequestLock. |
| N3 | Make inactive for setup items | New feature, not built |  | New feature (toggle UI on five setup screens). The in-use refusals already tell users to make the item inactive, and the status columns already exist. |
| N4 | Server-calculated department totals | New feature, not built |  | New feature. The total includes the vacant monthly figures built on the page from several cost tables. H4 adds validation and updates every parent touched; the posted total is still used. |

### 17. Performance

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| C1 | Signed review can be re-submitted/overwritten; manager can review before employee | Fixed | Yes | Every submit path now has a guard. Web submitSelfReview and the phone submitSelfReview refuse when self_review_status is 'completed'. **Left open:** The HR Reopen action (N1) is not built. |
| C2 | Deleting a cycle erases every signed review | Fixed | Yes | New migration 2026_12_31_1501 (already run) adds 'Cancelled' to performance_cycles.status. CycleController::Destroy now checks for activity first. |
| H1 | Cycle create accepts invalid dates, duplicates, foreign form, blank summary | Fixed | Yes | CycleStore now checks, in order: name and summary are required; dates are parsed strictly; the end date is on or after the start; both review windows must be valid dates, end on or after their start, and fall inside the cycle. |
| H2 | Review forms overwritten/edited/deleted while used | Fixed | Yes | PerformanceTemplateFormStore now uses create() instead of updateOrCreate on the department/position columns, so a new form no longer replaces an existing one. The unique per-organization name check stays. **Left open:** 'Duplicate as new version' (N3) is not built; |
| H3 | Ratings/answers not validated; web and phone gate roles differently | Fixed | Yes | New shared helper App\Services\Performance\ReviewForm, used by both the web and phone review controllers. viewerRole() gives the same role on both: Self, HR, or the Position_Rank name. The phone previously used 'Self'/'Manager'. |
| H4 | KPIs: approved goals deletable, results editable by any head, weightage uncontrolled | Fixed | Yes | Create: this year's existing KPIs plus the new batch must total exactly 100%. Edit: the year's total may not go above 100%. Edit cannot require exactly 100%, because changing any one weightage would always fail. **Left open:** The 'closed' status (N6) is not built. |
| H5 | PIP/PDP: several active plans, archived plans submittable, manager signs for employee | Fixed | Yes, corrected in review | A new assertCanOpenPlan check runs on pip/pdp store and restore. It refuses employees who are not working and a second active plan of the same kind. Web and phone submit now refuse plans that are not active. **Left open:** The separate manager section with its own signature needs new columns and new screens, so it is not built here. |
| H6 | Monthly check-in: two approval systems, no date/time checks, self-scheduling, any training | Fixed | Yes | New shared helper App\Services\Performance\CheckinRules. Its scheduleError() refuses a date in the past, an end time not after the start, scheduling with yourself, and a training from another organization. |
| H7 | Hourly job never marks check-ins Conducted | Fixed | Yes | AutoCompleteMonthlyCheckin now picks approved check-ins dated today or earlier whose status is null, Pending or Confirm. |
| M1 | Bonus settings accept nonsense and are readable by all | Fixed | Yes | BonusConfigController::index is now limited to HR, the GM and heads (hasFullDataAccess or rank 1, 2 or 8). update stays HR-only. |
| M2 | Every employee can list/open every KPI with its budget | Fixed | Yes | Added canViewKpi(): hasFullDataAccess or rank 1, 2 or 8. It gates KpiList (both the page and the AJAX list), show and viewPage. No other controller lists KPIs; WisdomTools is a separate path and was not changed. **Left open:** WisdomTools is a separate path and was not changed. |
| M3 | Cycle Reminders ON does nothing | Fixed | Yes | New command performance:cycle-daily, scheduled daily at 09:10 (one line added to Kernel.php). |
| M4 | Meetings: links never expire, guest list open, past dates allowed | Fixed | Yes, corrected in review | showMeetingResponse and submitMeetingResponse now refuse once the meeting's end time has passed. SendMeetingLink adds after_or_equal:today to the date. meetingDetailPage only opens for the organiser, the guests or HR/GM. **Left open:** Edit and cancel of a meeting (N5) is not built. |
| M5 | Any employee can list all employees/forms via cycle helper endpoints | Fixed | Yes | CycleFetchEmployees and CycleFetchTemplate now use the same Common::hasFullDataAccess() gate as create and CycleStore, and return 403 otherwise. |
| M6 | Phone check-in store 500s on empty training; raw date | Fixed | Yes | The phone monthlyCheckInStore now treats a blank tranining_id as no training (stored as null, so no LearningRequest is created). A real training still requires learning_manager_id. |
| M7 | Cycle status never changes (active cycles always 0) | Fixed | Yes | performance:cycle-daily moves cycles that are not Cancelled: Pending before the start date, OnGoing between start and end, Close after the end. The Cancel action from C2 sets Cancelled. |
| L1 | Master admin without employee row can approve/reject any check-in | Fixed | Yes | employeeApprove and employeeReject now refuse when the signed-in user has no employee row or is not the invited employee. The phone versions already did this. |
| L2 | KPI rating bands unchecked | Fixed | Yes | updateKpiConfig: point values must be 0 or more and must rise from Poor to Fair to Good to Superb, ignoring bands left blank. Each range text must contain a number, and is still at most 100 characters. |
| L3 | Date formats differ across the module | Fixed | Yes | CheckinRules::parseDate is now the one strict date parser for cycles, web check-ins and phone check-ins. It accepts d/m/Y or Y-m-d and refuses anything else. |
| L4 | GET request changes data (exportGmReview) | Fixed | Yes | exportGmReview no longer writes exported_at on GET. Nothing in the code reads exported_at. |
| L5 | PIP/PDP duration and position free text/unrelated | Fixed | Yes | Partly fixed. pipStore and pdpStore now take position_id from the employee's own Position_id. Replacing the free-text duration with start and end dates needs a migration plus form and phone app changes, so it is not done. **Left open:** Replacing the free-text duration with start and end dates needs a migration plus form and phone app changes, so it is not done. |
| N1 | HR Reopen review action | New feature, not built |  | New feature, out of scope. C1 locks submitted parts; the HR reopen with a recorded reason is not built. |
| N2 | Cancel cycle | New feature, not built |  | No separate Cancel action was built. C2 covers the decided rule: deleting a cycle that has activity marks it Cancelled and keeps the reviews. |
| N3 | Review form versions | New feature, not built |  | New feature, out of scope. Forms used by a cycle are now locked (H2); a 'Duplicate as new version' button is not built. |
| N4 | Cycle reminders and automatic status | New feature, not built |  | No extra work under this item. performance:cycle-daily, built for M3 and M7, already does the reminders and the automatic status. |
| N5 | Meeting edit, cancel and link expiry | New feature, not built |  | Link expiry is done under M4. Editing and cancelling a meeting with guests notified is a new feature and is not built. |
| N6 | Close KPI | New feature, not built |  | New feature, out of scope. Approved KPIs can no longer be deleted and results are append-only (H4); a 'closed' status is not added. |

### 18. Incidents

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| C1 | HR can set any stage when assigning, skipping GM approval | Fixed | Yes | assign() no longer accepts a status at all (validation rule dropped, value ignored). A new case moves Reported/Acknowledged -> 'Assigned To'; a re-assignment keeps the current stage. |
| C2 | Delete permanently erases an approved, signed case | Fixed | Yes | destroy() is now HR-only (isIncidentHR). It returns 422 unless the incident is untouched: status Reported, approval 0, no approved_by, and no investigation, employee statement, meeting or submitted witness statement. **Left open:** The Cancel stage (N1, needs columns via migration) was not built, so a case with activity can only be kept, not cancelled. |
| H1 | GM approve/reject has no state checks; HR can re-send an approved case | Fixed | Yes | approveOrReject now validates status in:approved,rejected and requires a remark to reject. It also requires stage 'Approval Pending' and at least one investigation row, so a second decision gets 422. |
| H2 | Approved incident can still be changed after GM signed | Fixed | Yes | Added Incidents::LOCKED_STATUSES = Approved, Resolved, Cancelled. storeInvestigation and assign return 422 when the case is locked or Approval Pending. An empty stage can no longer be written. **Left open:** The HR Reopen action (N2) was not built because it needs a history table. |
| H3 | Statements can be repeated, overwritten and added after approval | Fixed | Yes | API provideStatement refuses (422) when the incident is locked, or when the person already has a statement row (involved) or non-empty witness_statements (witness). **Left open:** The follow-up addendum (N4) was not built. |
| H4 | HR Head/ExCom cannot save investigation unless on a committee | Fixed | Yes | In investigation(), storeInvestigation() and the list's action buttons, the rank-name test ($available_rank === 'HR') is replaced by Common::isIncidentHR($employee), which counts the HR department's HOD and ExCom. |
| H5 | Hourly compliance job crashes on multi-victim incident and stops all resorts | Fixed | Yes | New shared helper Incidents::ministryBreachRows(?resortId). It explodes the comma-separated victims, names every victim, makes one row per incident (the description includes the incident code), and wraps each incident in … |
| H6 | Phone accepts other resort's category/sub-category, mismatched sub-category and future dates | Fixed | Yes | AddIncident now requires category_id to exist for this resort, and subcategory_id to exist for this resort and the posted category. The date must be before_or_equal:today, and a date plus time in the future is refused. |
| M1 | Phone category list returns every resort's categories | Fixed | Yes | getCategories filters on resort_id. Checked in tinker: it returns 2 rows, which is resort 26's own count. |
| M2 | Meetings not validated, allowed on closed cases, cannot be kept | Fixed | Yes | store: meeting_time must be H:i, participants must be distinct, the date and time must be in the future, and a locked incident is refused. inlineUpdate: date/time format checked and the new moment must be in the future. **Left open:** Not built (N6): editing subject, agenda or participants, and a cancel that keeps the record. |
| M3 | Categories, sub-categories and committees deletable while in use | Fixed | Yes | Every delete in ConfigurationController returns 422 when the item is in use. Category: incidents.category. Sub-category: incidents.subcategory. Committee: any incident whose assigned_to contains the id. **Left open:** The is_active switch-off (N7) was not built because it needs a migration and UI. |
| M4 | Stage list and resolution timelines accept anything | Fixed | Yes | saveStatus now always returns 422 because the stage list is fixed by the system. On the config page the stage checkboxes are shown inside a disabled fieldset with a note, and the submit button is gone. |
| M5 | Re-assigning can wipe the assignment and silently remove access | Fixed | Yes | assign requires assigned_commiteee array/min:1 with distinct ids, so the text 'null' can no longer be stored, and ids are stored as ints. |
| M6 | No step that resolves or closes an incident | Fixed | Yes | New HR-only POST incidents/resolve (route incident.resolve, hand-mapped in config/route_permissions.php to incident.index/edit). |
| M7 | Investigation form accepts impossible dates and wipes the stage | Fixed | Yes | Dates must be d/m/Y, or Y-m-d for read-only values the form prefills from the DB. Expected resolution cannot be before the start date. Police, MNDF, fire and Ministry notification dates cannot be in the future. |
| M8 | 48-hour warning misses cases and never clears | Fixed | Yes | ministryBreachRows counts from incidents.created_at whether or not an investigation exists, and uses the latest recorded Ministry value: yes or not_required means no breach. |
| L1 | Master admin errors on investigation page, refused on save | Fixed | Yes | investigation() now gives a clear 403 ('Only HR staff, the GM and the assigned committee can record an investigation.') when the account has no employee row, instead of the 'id on null' error. This follows rule 4. |
| L2 | Statement for another resort's incident gives Server error and rolls back an outer transaction | Fixed | Yes | provideStatement validates incident_id as existing for this resort, so it now returns 400. The unmatched DB::rollBack() in its catch is removed. Checked in tinker: incident 832 gave 400 and transactionLevel stayed 1. |
| L3 | Meeting reminder runs on one exact day, ignores phones and outside guests | Fixed | Yes | Partly fixed. A same-day reminder was added alongside the configured day. Phones were already covered: the job uses Common::notifyEmployees, which sends in-app and push. **Left open:** Still open: a catch-up reminder after a missed run (needs a sent-reminders table) and emails to outside guests (no contact field stored; |
| L4 | Phone calendar filter checks category id without resort | Fixed | Yes | incidentCalender's category_id rule is now Rule::exists('incident_categories','id')->where('resort_id', ...). |
| N1 | Cancel incident | New feature, not built |  | New feature: needs columns (cancelled_by, cancelled_at, cancel_reason) through a migration, plus an action and UI. Delete is already refused for touched cases (C2). |
| N2 | Reopen incident | New feature, not built |  | New feature: needs a history table and an HR action; locking is enforced (H2). |
| N3 | Resolve incident | Fixed | Yes | Built as the fix for M6: HR-only POST incident.resolve, allowed only from Approved, records resolved_by and resolved_at. About 25 lines of code plus a button. |
| N4 | Follow-up statement as addendum | New feature, not built |  | New feature: needs an addendum row type and a request flow; the one-statement lock is enforced (H3). |
| N5 | Withdraw own report | New feature, not built |  | New feature: needs a new mobile API endpoint and a withdrawn stage. |
| N6 | Edit and cancel an investigation meeting | New feature, not built |  | New feature: needs an edit form and a kept cancelled state. Moving and deleting are now restricted to the organiser or HR and to meetings that have not taken place (M2). |
| N7 | Switch off categories and committees | New feature, not built |  | New feature: needs an is_active migration and UI. Deleting items in use is refused (M3). |
| N8 | Compliance warning closure and GM notice | Fixed | Yes | Delivered as part of the M8 fix: the warning closes automatically once Ministry yes or not_required is recorded, and the GM is notified together with HR when it is raised. |

### 19. Shop and shopkeeper

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| C1 | MVR purchases deducted from salary as if USD | Fixed | Yes, corrected in review | Migration 1701 adds payments.currency/product_name/unit_price, back-filled from today's product (3 MVR rows locally). The sale store() now records them. |
| H1 | HR/Finance can consent for the employee | Fixed | Yes | The web Confirm is now 'Record consent in person'. It needs a reason (min 5 chars) and stores consent_channel=in_person_hr, consented_by and consent_reason. The shopkeeper notice now says HR recorded it in person. |
| H2 | Cash / Paid recorded without employee or amount | Fixed | Yes | Partly fixed. HR bulk 'Mark paid' is now 'Settle selected'. It requires a method (Cash at office / Bank transfer / Written off / Other) and a note, and stores settled_amount (= the outstanding balance), settle_method, … **Left open:** Deferred: the employee confirming shopkeeper cash on the phone (rule 4 / N4). The one-off list of the 8 old short-Paid purchases was not built. |
| H3 | Deleting product/shopkeeper hides owed purchases | Fixed | Yes | Deleting a product or a shopkeeper that has any purchase is now refused with a clear message. **Left open:** The is_active switch-off action and blocking login for switched-off shopkeepers are N5 and were not built. |
| H4 | Products/sales not validated; raw SQL errors | Fixed | Yes | Product price must be gt:0 and max:10000 on store, inline edit and import. Repeated names are refused inside one import (distinct:ignore_case) and on inline rename. A sale's quantity must be 1-99. |
| M1 | Consent never expires; Send Consent dead end | Fixed | Yes | Partly fixed. sendConsent now refuses anything that is not Pending Consent (422). The Rejected 'Resend Consent' button is removed from the shopkeeper dashboard and the payments list, since Rejected is final (rule 3). **Left open:** Not built (N3): the 7-day Expired status, the daily job and the reject reason, which need an enum migration plus a phone-app field. |
| M2 | Outstanding shop balance not in exit/final settlement | New feature, not built |  | This is new feature N6 (exit checklist / final settlement deduction and blocking sales on an open exit). It belongs to the People exit module, so it was not built here. |
| M3 | Employee not told about sale/deduction/settlement | Fixed | Yes | Common::notifyEmployees, wrapped in try/catch, now runs at sale (store), at payroll lock (amount deducted per employee, in the settle block) and at HR Settle (per purchase, with currency and method). The ids are employees.id; |
| M4 | Phone shop totals wrong | Fixed | Yes | Totals now sum price only (it already includes quantity), convert each row to USD with the organization's rate, and keep decimals. The response adds spent_by_currency, amount_owed, owed_by_currency and totals_currency. |
| M5 | Shopkeeper profile raw file functions / no validation | Fixed | Yes, corrected in review | Name is required (max 255), contact_no uses the same regex as HR's form, and the photo must be image/mimes:jpg,jpeg,png/max:2048. The photo is stored and deleted through StorageHelper and profile_photo keeps the full path. |
| L1 | Duplicate email across organizations returns 500 | Fixed | Yes | store() now checks the email across all organizations with LOWER(email). inlineUpdate does the same against other shopkeepers. Both return the 'already exists' message instead of a unique-key 500. |
| L2 | Dashboard filter always true | Fixed | Yes | Removed the always-true condition `status != Paid OR status != Pending`. Every status was already listed, and the action column handles Paid, so behaviour is unchanged and the code is now honest. |
| L3 | HR shopkeeper payments total full price, current year only | Fixed | Yes | The total is now the outstanding amount (price - cash - payroll - settled), converted by payments.currency. A year selector was added; list and export accept year, and a year without a month filters the whole year. |
| L4 | Leftover dd() in product list | Fixed | Yes | Removed the 'storage/' branch containing dd($fullPath) in ConfigurationController::list. |
| N1-N7 | Shop new features | New feature, not built |  | N1 (snapshot), N2 (in-person consent) and the HR part of N4 (Settle) were built as part of C1/H1/H2. |

### 20. Dashboards, reports and search

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| C1 | Custom Payslips report returns every organization's payslips | Fixed | Yes | In config/report_fields.php, Payslips now declares resort_via => payroll.payroll_id. runReport filters through it, and refuses to run (logs, no rows) any source with neither resort_id nor resort_via. |
| H1 | Money/date filters compare display text | Fixed | Yes | greater_than and less_than now compare the raw value: money converted to the display currency (convertToDisplayCurrency), dates as timestamps. The filter value is parsed as a number or date according to the field's cast. |
| H2 | Grievance reports crash on dd/mm/yyyy resolution dates | Fixed | Yes | Interim reports-side fix. resDate() reads resolution_date as a real DATE in SQL (COALESCE(STR_TO_DATE d/m/Y, Y-m-d)). **Left open:** Not done: changing the column to DATE, because the Grievance controllers that write it are another module's files. |
| H3 | Global search shows everyone everything | Fixed | Yes | Everyone can search staff by name, position and department only. Email, phone, Emp_id and passport search, leave requests, applicants and shopkeepers are HR-only (Common::isHR). Documents are filtered with Common::canAccessFile. |
| H4 | Department head dashboard counts grievances incl. confidential | Fixed | Yes | LeaderDashboard::health() now returns null for open_grievances unless Common::isGrievanceHR, and null for disciplinary_cases unless Common::isHR, so the numbers are never sent to the page. **Left open:** Not done: GM counts for cases sent to the GM. |
| M1 | Department heads' custom reports empty | Fixed | Yes | deptPath() finds the department through the source's own column (Dept_id, department_id or a config dept_col; Vacancies uses 'department') or through employee_fk joined to employees.Dept_id in the same organization. |
| M2 | Saved reports shared; Edit saves a copy | Fixed | Yes | Migration 1702 adds resort_reports.created_by and deletes the old ownerless rows (rule 6). List, show, fetch, run, export, AI insight, edit and delete all go through ownReports() (resort + created_by). |
| M3 | Birthday button any day, repeatedly, everyone | Already fixed |  | Already fixed by another agent: Leave\DashboardController::sendBirthdayNotification (around line 1207) now calls BirthdayNotices::send(), which checks the real birthday, once per day and working staff only, and answers … |
| M4 | Reports load every row | Fixed | Yes | The custom builder counts first and loads nothing above 50,000 rows, showing a 'narrow the dates or filters' notice with export disabled. Downloads above 50,000 are refused with a 422 message. |
| M5 | Report downloads not logged | Fixed | Yes | Partly fixed. A report_export_logs table (in migration 1702) records organization, user, report name, source, filters, format, row count, IP and time. **Left open:** Deferred: the HR-only list screen, which needs a new module_pages menu entry and a decision on where it sits in the menu. |
| M6 | Custom report AI insight cached without data | Already fixed |  | Already fixed. ReportController::aiAnalysisText builds the cache key as report id + scope + sha256 of the exact payload (`report_ai_insight:{id}:{scope}:hash`), so the date range and the data are part of the key. |
| M7 | Leave search ANDs type and reason | Fixed | Yes | Each search word now matches the leave type OR the reason (orWhere group); leave results are HR-only under rule 1. Tinker check: HR searching 'My' finds 'My son is sick'. |
| L1 | Every export waits for the AI service | Already fixed |  | Already fixed (Wave C). Custom and predefined exports call ReportExplain::get(), which returns the cached text or queues GenerateReportInsightsAi and returns at once with a computed fallback. |
| L2 | Custom report date args swapped; single date ignored | Fixed | Yes | FetchReportData, export and AiInsideReport now pass from, then to. runReport applies a single date as an open-ended bound and defaults to the report's saved from_date/to_date when the page sends none. |
| L3 | Saving without description/dates returns 500 | Fixed | Yes | description, from_date and to_date are now read with ?? null in store(). |
| L4 | Dead second birthday method | Fixed | Yes | Deleted the unrouted MasterDashboardController::sendBirthdayNotification (wrong nofitication() arguments). The live one is in Leave\DashboardController. |
| N1-N5 | Dashboards/reports new features | New feature, not built |  | N1 (role-based search), N2 (report owner) and N4 (row cap) are covered by the H3/M2/M4 fixes. N3: the export log table and logging are done, but the HR list screen is not. N5 is covered by the other agent's BirthdayNotices fix. |

### 21. Learning and development

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| H1 | A second learning request overwrites an approved one | Fixed | Yes | LearningController::store now uses LearningRequest::create instead of updateOrCreate and no longer deletes and rebuilds the request's employees, so every request keeps its own row and its approval. |
| H2 | Attendance stored on the wrong day; four attendance screens disagree | Fixed | Yes | New Common::learningAttendanceDateError is used by all four writers: web markAttendanceBulk and saveAttendance, API markAttendance and ldManagerMarkAttendanceStore. It refuses dates outside the training and future dates. |
| H3 | Compulsory training complete after one Present mark; Late not counted | Fixed | Yes | New Common::learningProgramCompletions: a program is complete when distinct Present or Late days are at least the threshold_percentage (100 when not set) of the schedule's days. |
| H4 | Compulsory rules show to everyone, mean something else, send nothing | Fixed | Yes, corrected in review | Probation programs now show only to people on probation, and a program that is also a probation program is shown once. New column mandatory_learning_programs.complete_within_days (copied from notify_before_days); |
| H5 | Other resorts' ids accepted when saving programs, rules, form assignments | Fixed | Yes | These checks now use Rule::exists scoped to resort_id: - LearningProgramController::save: category and trainer; |
| M1 | Department heads can request training for anyone | Fixed | Yes | New private LearningController::requestableEmployeesQuery (team scope; HR is organization-wide) is shared by index and store. store returns 422 for any employee id outside that set. |
| M2 | Schedule form accepts invalid and clashing schedules | Fixed | Yes | TrainingScheduleController::store now checks: - start is today or later and end is on or after start - times are H:i, with end after start when both are on the same day - at least one participant - clashes with approved leave or … |
| M3 | Schedule not linked to request; duplicates allowed | Fixed | Yes | New column training_schedules.learning_request_id, and the 'Scheduled' status was added to the learning_requests enum. The Schedule Program link passes request_id. |
| M4 | Feedback/evaluation deadlines and attendance not enforced | Fixed | Yes | New API trainingFormClosedReason is used by feedbackStore and evaluationStore. It returns 422 after the trainingFeedbackDueDate deadline or when the participant was never marked Present or Late. **Left open:** Not done: reopening for one person (N6) and checking answers against the form structure. |
| M5 | In-use items deletable, programs/rules not fixable, duplicates allowed | Fixed | Yes | These are now refused: - deleting a category used by programs - deleting a feedback or evaluation form that has answers - changing form_structure once a form has answers - duplicate mandatory or probation rules (422, plus unique … **Left open:** These are now refused: - deleting a category used by programs - deleting a feedback or evaluation form that has answers - changing form_structure once a form has answers - duplicate mandatory or probation rules (422, plus unique keys) Deferred to N5: is_active switches and edit screens for programs and rules. |
| M6 | Phone training details lookup ambiguous | Fixed | Yes | API trainingDetails now looks up the id as a schedule id first. It falls back to the program's latest schedule so older app versions still work. |
| L1 | Probation rule form has no validation, returns DB errors | Fixed | Yes | save_probationary_program now validates that the program belongs to the organization and that days is between 1 and 365. A duplicate is refused, and errors give a generic message instead of database text. |
| L2 | Creating a schedule redirects to a page that does not exist | Fixed | Yes | TrainingScheduleController::store now builds redirect_url with route() to a page that exists. |
| L3 | Two feedback-form endpoints copied from interview module crash | Fixed | Yes | Removed FeedbackFormController show() and saveResponse() and their routes (feedback-form.show and feedback-form.saveResponse) from routes/resort_route.php. |
| L4 | No unique keys on attendance, participants, answers | Fixed | Yes | Migration 1801 removes duplicates and then adds unique keys on: - training_attendance(schedule, employee, date) - training_participants(schedule, employee) - training_feedback_responses - evaluation_form_responses - … |
| N1 | Request-to-schedule link | New feature, not built |  | Already built as part of the M3 fix (learning_request_id, the Scheduled status, and the request_id link). |
| N2 | Attendance corrections with a reason | New feature, not built |  | Already built as part of the H2 fix (corrected_by and correction_reason, which only managers can set after the training ends). |
| N3 | One completion rule from the threshold | New feature, not built |  | Already built as part of the H3 fix (Common::learningProgramCompletions). |
| N4 | Two compulsory-training settings and real reminders | New feature, not built |  | Mostly built as part of the H4 fix (complete_within_days and remindMandatory). No further UI was added. |
| N5 | Switch off and edit for programs, categories, forms, rules | New feature, not built |  | New feature (is_active columns and edit screens), too large for this pass. |
| N6 | Reopen feedback for one person | New feature, not built |  | New feature (a per-participant override), not built. |

### 22. Survey

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| H1 | HR Director and HR Head cannot manage surveys | Fixed | Yes | SurveyController::isSurveyManager now allows rank 1 or 2 in the HR department (isHRDepartment), plus super and master admins. index() and SurveyEdit() are gated by it. |
| H2 | Anonymous survey tells HR who answered | Fixed | Yes | API employeeQuestionsAnsStore notifies HR only when the person has just completed the survey and the survey is not Anonymous. The notification goes through notifyEmployees after the commit. |
| H3 | One answer completes survey; answers unchecked; Allow edits ignored | Fixed | Yes | API employeeQuestionsAnsStore now: - checks each answer with surveyAnswerError (Rating 1-10; |
| H4 | Drafts announced/openable/answerable; surveys close a day early | Fixed | Yes | SaveSurvey notifies only on Publish. API employeeSurveyQuestions refuses drafts and surveys that have not opened yet. Answers are accepted only while the survey is Publish or OnGoing and within its dates. |
| H5 | Survey with answers can be turned to draft, rebuilt or deleted | Fixed | Yes | Once a survey has answers: - SurveyDestory refuses with 422 - changeStatus refuses Draft and runs the publish checklist when publishing a draft - view.blade hides Save As Draft (via has_answers) There is no extend action (that is … |
| M1 | Anonymous/Confidential results show answers from first response | Fixed | Yes | ANONYMOUS_MIN_RESPONSES is set to 5. Below that, an Anonymous survey's results show counts only (Result.blade shows a notice) and the export data is emptied. |
| M2 | Create form saves bad dates, empty titles, no questions, exited employees | Fixed | Yes | SaveSurvey and UpdateSurvey now require a title and a Status of SaveAsDraft or Publish. On Publish, publishChecklistError requires: - dates set, with the start not in the past - at least 1 question - at least 2 options on every … |
| M3 | Avg. Completion Time is the total | Fixed | Yes | Results and export now average over the respondents who have a recorded time. |
| M4 | Survey created by master admin cannot be opened | Fixed | Yes | SurveyView, GetSurveyResults, export and PDF now leftJoin resort_admins with a 'Master admin' fallback. The API questions endpoint uses left joins too. |
| M5 | Send reminder messages everyone on any survey without push | Fixed | Yes | NotifyToParticipants was rewritten: it works only on live surveys, reaches only people who have not answered, and sends through notifyEmployees (in-app and push). |
| M6 | Dashboard survey numbers disagree with module | Fixed | Yes | Survey DashboardController: - the Published count is Publish only - responded means emp_status 'yes' - sentiment uses the 1-10 scale (favourable is 8 or more, neutral is 6-7) with '/10' labels - the fake cadence table is removed … |
| L1 | Recurring survey box does nothing | Fixed | Yes | Hidden in create.blade (d-none, Parsley validation removed) until recurrence is actually built. |
| L2 | Searching survey lists by date never matches | Fixed | Yes | The three date filters in SurveyController now use whereDate. |
| L3 | Surveys Nearing Deadline lists every closed survey | Fixed | Yes | Getneartodeadlinesurvey now lists only surveys whose End_date is within the last 30 days and that still have at least one person who has not answered. |
| L4 | No unique keys on participants and answers | Fixed | Yes | Migration 1802 adds unique keys survey_employees(Parent_survey_id, Emp_id) and survey_results(Survey_emp_ta_id, Question_id); no duplicates existed. It ran locally with --path. Foreign keys were not added. |
| N1 | Minimum answers before Anonymous results show | New feature, not built |  | Already built as part of the M1 fix (a fixed threshold of 5; no setting). |
| N2 | Extend and close actions | New feature, not built |  | New feature, not built. |
| N3 | Publish checklist | New feature, not built |  | Built on the server side as part of M2 (publishChecklistError). No checklist UI was added. |

### 23. Support

| ID | Issue | Status | Reviewed | What was done, or why not |
|---|---|---|---|---|
| H1 | Support team never told about new ticket or employee message | Fixed | Yes | SupportController::store always emails the settings support_email inside try/catch, and SupportEmail now includes the ticket id. Not added: an email for each chat message. |
| H2 | Every ticket silently assigned to admin 1 | Fixed | Yes | Migration 1803 makes support.assigned_to default to NULL and clears ids of admins that do not exist. The admin list checks that the assigned admin exists. |
| H3 | Employee email reply on unassigned ticket never reaches support | Fixed | Yes | SupportController::sendReply no longer depends on an assigned admin. It reopens a closed ticket, returns an email_sent flag, and gives an honest message when the email fails. |
| H4 | Employee never told about replies, status changes, assignments | Fixed | Yes | Support::notifyOwner sends in-app and push to the ticket creator's employee record (page 'support-ticket', inside try/catch). |
| H5 | HR Director/Head see empty list; master admin cannot use module | Fixed | Yes, corrected in review | getSupportData now uses select('support.*')->visibleTo($this->resort): HR and master admins see every ticket, everyone else sees their own. Removed the 403 for users with no employee record and the hours-based blocking. |
| H6 | Attachments stored in employee HR folder; console cannot open; reply attachments lost | Not done |  | Needs a separate storage area for each ticket and a download route the console can use; that is the N2 feature. Uploads still go through AWSEmployeeFileUpload. Ticket-create upload failures now roll back with a 422 (see M5). |
| M1 | Support reply shows raw HTML and double-escaped text | Fixed | Yes | Support::sanitizeReplyHtml keeps an allow-list of tags (b, strong, i, em, u, ul, ol, li, br, p, a with http(s) or mailto). It removes scripts, on* handlers and javascript: links, and was tested in tinker. |
| M2 | Closed tickets: replies leave them Closed, Assign reopens silently, On Hold unavailable | Fixed | Yes | Support::reopenIfClosed is called from organization-side sendReply and chat sendMessage. assignTicket sets In Progress only when the ticket is New. updateStatus accepts On Hold, and the console dropdown now has that option. |
| M3 | Business-hours rule hides tickets, checked only in screen | Fixed | Yes | Lists and ticket creation are no longer blocked by business hours. SupportController::insideSupportHours handles windows that cross midnight. |
| M4 | Two date formats break ticket lists | Fixed | Yes | Both lists sort and format from getRawOriginal('created_at'), not the formatted accessor. |
| M5 | Ticket form accepts bad input and drops files silently | Fixed | Yes | store requires an active category and a description. The ticket, its files and the first message are saved in one transaction, and an upload failure rolls everything back with a 422. |
| M6 | Chat accepts blank messages, trusts receiver fields | Fixed | Yes | In both chat controllers (organization and console), sendMessage now requires a message unless there are attachments (message is stored as '' because the column is NOT NULL). |
| M7 | Failed reply email returns error after reply saved | Fixed | Yes | Console replyStore and organization sendReply send the email inside try/catch. The response returns success with an email_sent flag and an accurate message. |
| L1 | Sorting list by Category fails | Fixed | Yes, corrected in review | getSupportData joins the support category table, and its order columns carry table prefixes. |
| L2 | Saving existing ticket changes owner; no create outside resort session | Fixed | Yes | The Support saving hook sets created_by only when creating, only when it is empty, and only when a resort-admin is logged in. |
| L3 | Console fetchMessages route crashes | Fixed | Yes | Admin SupportChatController::fetchMessages now returns response()->json($messages). Before, it passed the Support model as the HTTP status argument. |
| L4 | Ticket whose requester login deleted breaks list | Fixed | Yes | Both lists use optional() for createdBy and employee, so a ticket whose requester's login was deleted no longer breaks them. |
| L5 | No ticket rate limit; ticket numbers not unique | Fixed | Yes | The support.store route now has throttle:10,1, and migration 1803 adds a unique key on support.ticketID. |
| N1 | Support tickets in mobile app | New feature, not built |  | New feature (API endpoints and app screens), not built. |
| N2 | Support files area per ticket | New feature, not built |  | New feature, not built; H6 depends on it. |
| N3 | After-hours note | New feature, not built |  | Mostly covered by the M3 fix (the index alert and the store message). No separate setting was added. |
