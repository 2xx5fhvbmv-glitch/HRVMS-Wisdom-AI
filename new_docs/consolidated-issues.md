# Consolidated QA Issues (all audited modules)

One section per module, identical to that module's own file. Issue numbers restart in each module, so quote them with the module name (for example "Payroll C1"). Only open issues are listed.

| # | Module | Critical | High | Medium | Low | New features |
|---|---|---:|---:|---:|---:|---:|
| 1 | Payroll | 5 | 17 | 11 | 4 | 3 |
| 2 | Login, permissions and site settings | 2 | 1 | 3 | 5 | 0 |
| 3 | Super-admin console, demo and data setup | 3 | 4 | 5 | 7 | 0 |
| 4 | Leave and Island Pass | 2 | 10 | 5 | 2 | 2 |
| 5 | Time and attendance, rosters and overtime | 2 | 11 | 9 | 3 | 2 |
| 6 | People: onboarding, transfers and exit | 2 | 12 | 7 | 5 | 1 |
| 7 | Visa and expat documents | 2 | 11 | 8 | 7 | 2 |
| 8 | Talent acquisition | 2 | 11 | 12 | 8 | 2 |
| 9 | Grievance and disciplinary | 2 | 11 | 10 | 5 | 6 |
| 10 | File management | 2 | 8 | 10 | 7 | 6 |
| 11 | Wisdom AI | 0 | 2 | 8 | 3 | 5 |
| 12 | Clinic | 0 | 10 | 10 | 5 | 5 |
| 13 | SOS | 2 | 10 | 9 | 4 | 5 |
| 14 | Accommodation, maintenance and housekeeping | 4 | 7 | 11 | 3 | 6 |
| 15 | Chat, notifications, announcements and calendar | 2 | 6 | 9 | 4 | 6 |
| 16 | Workforce planning and budget | 2 | 5 | 6 | 5 | 4 |
| 17 | Performance | 2 | 7 | 7 | 5 | 6 |
| 18 | Incidents | 2 | 6 | 8 | 4 | 8 |
| 19 | Shop and shopkeeper | 1 | 4 | 5 | 4 | 7 |
| 20 | Dashboards, reports and search | 1 | 4 | 7 | 4 | 5 |
| 21 | Learning and development | 0 | 5 | 6 | 4 | 6 |
| 22 | Survey | 0 | 5 | 6 | 4 | 3 |
| 23 | Support | 0 | 6 | 7 | 5 | 3 |
| | **Total** | **40** | **173** | **179** | **107** | **93** |

---

## Module 1: Payroll

Module file: `payroll-audit.md`

Date: 2026-12-16. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 5 Critical, 17 High, 11 Medium, 4 Low, plus 3 new features.

**How to read "Verified":**
- *Run*: executed against the local app or database.
- *Data*: confirmed by a read-only local database query or an external API call.
- *Code*: from reading the code only. Reproduce before and after fixing.

Line numbers are as of this date.

### 1. Module overview and files audited

Flow: draft, save steps (server recompute), send for approval, Finance EXCOM, HR EXCOM, GM. GM approval locks the run. Final settlement has its own chain (HR, Finance, GM). Salary advance has HR, Finance, GM.

Short names used below:

| Short | File |
|---|---|
| PC | `app/Http/Controllers/Resorts/Payroll/PayrollController.php` |
| PS | `app/Http/Controllers/Resorts/Payroll/PayslipController.php` |
| FSS | `app/Services/FinalSettlementService.php` |
| AS | `app/Http/Controllers/Resorts/People/Employee/AdvanceSalaryController.php` |
| Tracker | `app/Http/Controllers/Resorts/People/Employee/AdvanceSalaryRepaymentTrackerController.php` |

Read in detail: PC (run calculation, save, approval, lock, bank and cash sheets), `CasualPayrollController`, `ConfigController`, PS (store, submit, approval, completion, share), FSS (main calculation), AS (approval, reschedule), Tracker, `API/PayrollController`, `API/RequestController` (advance create), relevant helpers in `app/Helpers/Common.php`, payslip and final-settlement views, payroll routes.

**Read only in part (searched, not traced line by line):** `DashboardController`, `PensionController`, `EWTController`, `ShopkeeperController`, `PaymentConsentController`.

**Not audited:** payroll reports, advance/loan report, salary increment module, leave-encashment balance calculation (FSS ~439-754), allowance import, mobile payslip PDF layout.

**Resort isolation:** no cross-resort leak was found in the payroll lookups checked. This was not an exhaustive sweep of the files listed as partial or not audited.

**Important for every pay-rule fix:** the same rules are computed in four places. Change all of them: PC `fetchTimeAttendance`, `computeCasualPayroll`, FSS, and `DashboardController::estimatePayrollLines`. The mobile payslip is a fifth display path.

### 2. Clarified business rules (decided by the product owner)

1. **Currency split.** A resort may pay part in USD and part in MVR, either by pay item (for example basic in USD, allowances in MVR) or by percentage (for example 50/50). Resort default with a per-employee override. Each bank sheet lists only its own share and the shares add up to net pay.
2. **Advance recovery** starts only after HR, Finance and GM have all approved.
3. **Missed instalment** is collected in the next run.
4. **Net pay never goes below zero.** The unrecovered amount carries forward.
5. **Friday and declared public holidays** are paid at 1.5x in total. Monthly salary covers 1x, so add 0.5x. Extra hours are paid at 1.5x, once. A normal-day overtime hour is 1.25x.
6. **Casuals and interns:** the 1.5x Friday/holiday rule does not apply.
7. **Manager and above get no overtime.** For work on a Friday or public holiday, each resort configures: pay at 1.5x, or give a replacement day off (default: day off).
8. **Replacement days expire** after a period the resort sets. Unused days are paid in the final settlement, per resort configuration.
9. **No roster and no punch means unpaid**, including on Fridays and holidays. Current behaviour here is correct.
10. **Allowances are pro-rated** in both the monthly run and the final settlement.
11. **Ramadan bonus is taxable** (EWT). Its amount and currency come from the Benefit Grid. Most resorts pay it in MVR.
12. **Pension** is compulsory for Maldivians: employee 7% of basic, employer 7% of basic. It is optional for foreign employees, who are very unlikely to opt in, so **foreign enrolment is not required** and foreigners are not deducted.
13. **The Benefit Grid is the foundation of benefits.** Payroll must respect whatever the grid defines, including Ramadan allowance and eligibility, overtime, and Friday/holiday pay.
14. **Salary period** on the grid states pay frequency only. It carries no payroll date.
15. **Ramadan allowance is added only when HR confirms it** in a payroll run (design in N3).
16. **The grid wins over the employee profile** when they disagree on overtime. `employees.entitled_overtime` must not override the grid in payroll.

#### Benefit Grid coverage today

| Grid setting | Read by payroll? | See |
|---|---|---|
| `service_charge` | Yes (`Common::serviceChargeEligibleIds`) | |
| Paid leave allocation (grid child rows) | Yes (PC:2664) | H7 |
| `loan_and_salary_advanced` | Yes, at mobile request time (`API/RequestController.php:188`) | |
| `ramadan_bonus`, `ramadan_bonus_eligibility` | **Referenced but never applied** | H3, H4, M11 |
| `overtime` | **No** (used by the duty roster, not payroll) | H1 |
| `paid_worked_public_holiday_and_friday` | **No** | H1 |
| `salary_period` | **No** | L4 |

### 3. Critical

#### C1. Final settlement cannot be sent for approval
**Severity:** Critical. **Verified:** Code.
**Affected:** PS:723, PS:879-903, PS:929; `resources/views/resorts/payroll/payslip/final_settlement_review.blade.php:454-461`
**Summary:** Saving a settlement already marks it `review`. Submit refuses `review`, so approval rows are never created.
**Trigger:** Create any final settlement (`POST /final-settlement/store`), then open the review page.
**Expected:** A Submit button that starts HR, Finance, GM approval.
**Actual:** "Awaiting approval…" with no Submit button. A direct `POST /final-settlement/submit` returns 422 "already awaiting approval".
**Root cause:** `store()` sets `'status' => 'review'`; `submit()` rejects that status; only `submit()` creates `FinalSettlementApproval` rows.
**Suggested fix:** `store()` saves as `draft`; `submit()` moves it to `review`. Repair rows already stuck in `review` with no approval records. Note: C4 and H2-H5 are hidden behind this and will surface once it is fixed.

#### C2. Advance/loan instalments ignore the advance's currency
**Severity:** Critical. **Verified:** Code and Data (7 MVR advances exist locally).
**Affected:** `app/Http/Controllers/API/RequestController.php:147,200`; PC:4153-4180; PC:522, PC:584
**Summary:** An advance can be requested in MVR, but recovery treats every amount as USD.
**Trigger:** Approve an advance with `currency=MVR`, instalment 1,000. Run payroll.
**Expected:** 1,000 MVR (about 64.85 USD) deducted.
**Actual:** 1,000 USD deducted.
**Root cause:** `fetchAdvanceRecovery` sums `amount` without `payroll_advance.currency`; `computePayroll` then calls `$toDisplay(..., 'USD')`.
**Suggested fix:** Convert each instalment from its advance's currency before summing. Define what a null currency means (7 rows locally). FSS has the same fault (it uses the salary currency).

#### C3. Bank sheets can pay twice and convert wrongly
**Severity:** Critical. **Verified:** Code.
**Affected:** PC:4201-4377 (`addBankSheet` 4299, conversion 4339)
**Summary:** The MVR sheet and the USD sheet each list every bank-paid employee at full net pay. `net_salary` is already in display currency, but the sheet assumes USD.
**Trigger:** Download bank and cash sheets for any run.
**Expected:** Each employee's money appears once, in the correct currency.
**Actual:** Listed on both sheets (account "N/A" if none in that currency). On an MVR-currency resort the USD sheet shows the MVR figure and the MVR sheet multiplies by 15.42 again.
**Root cause:** No filter by account currency or payout split, and a fixed assumption that `net_salary` is USD.
**Suggested fix:** Build sheets from the payout split (see N1). Convert from the run's display currency. Flag a missing account instead of listing "N/A". Block download unless the run is approved (see M10).

#### C4. Final settlement uses the wrong pay period
**Severity:** Critical. **Verified:** Code.
**Affected:** FSS:30-40; PC:4215-4235; `Common::getFFSettlementStateMap` (Common.php:6246)
**Summary:** Settlement uses cutoff to cutoff-1. Payroll runs use cutoff+1 to cutoff.
**Trigger:** Cutoff 15, last working day on the 15th.
**Expected:** A full month of pay.
**Actual:** The settlement window is one day, and the bank/cash sheets drop the employee as "settled in period", so the month is unpaid. In other cases the cutoff day is paid twice.
**Root cause:** `if ($lastDay->day >= $cutoffDay) $payrollStart = day($cutoffDay)` does not match the run's period rule.
**Suggested fix:** Use one shared period function for both.

#### C5. Friday shifts are paid at 2.5x instead of 1.5x
**Severity:** Critical. **Verified:** Run (real `fetchTimeAttendance` on a test record, rolled back).
**Affected:** PC:2739-2748, PC:2790
**Summary:** A Friday is paid as a normal salary day **and** the whole shift again at 1.5x.
**Trigger:** Permanent employee, basic USD 600 (one day = 20.00, one hour = 2.50), one Friday, `Status=Present`, `DayWiseTotalHours=08:00`.

| Case | Salary part | Friday premium | Total | Should be |
|---|---|---|---|---|
| 8h shift | 20.00 | 30.00 | 50.00 (2.5x) | 30.00 (1.5x) |
| 8h + 2h approved overtime | 20.00 | 45.00 | 65.00 (3.25x) | 37.50 |

**Expected:** Rule 5.
**Actual:** 2.5x for the shift.
**Also:** In the second case the 2 overtime hours are paid twice: once as `OverTime` (PC:2720-2736) and again inside `DayWiseTotalHours`, which is the full check-in to check-out time (`API/TimeAndAttendanceController.php:1960-1986`). Premium hours came out as 12, not 10.
**Root cause:** The "Friday present = entire shift counts as Friday OT" block adds all worked hours to `$fridayOT` on top of the salary day and the approved overtime.
**Suggested fix:** For a rostered Friday, add 0.5x for the shift hours only, and pay hours beyond the shift once at 1.5x. Apply rules 6 and 7.

### 4. High

#### H1. Payroll ignores overtime and holiday entitlement
**Severity:** High. **Verified:** Code.
**Affected:** PC:2713-2792; `People/Employee/EmployeeController.php:2285-2286`
**Summary:** Employees carry `entitled_overtime` and `entitled_public_holiday` (set from the Benefit Grid). The run never reads them, or rank.
**Trigger:** Manager with `entitled_overtime='no'` works a Friday or has approved overtime.
**Expected:** No overtime (rule 7). **Actual:** Paid.
**Root cause:** No entitlement check in the overtime block.
**Suggested fix:** Gate overtime and Friday/holiday pay on the Benefit Grid (rules 13 and 16; resolve the employee's grid with `Common::resolveEmpGrade()`), not on the profile switch, and on the resort's configured exempt ranks. The rank codes `HR` (3) and `Finance` (7) do not say seniority, so let the resort choose which ranks are exempt.
**Do this in order:** `paid_worked_public_holiday_and_friday` is a free number box (`benifitgrid/edit.blade.php:277`) and is empty in all 18 local grids. Enforcing it as it stands would stop holiday pay for those grades. Turn it into a clear choice and fill it for existing grids before payroll enforces it.

#### H2. Normal shift on a declared public holiday is paid at 1x
**Severity:** High. **Verified:** Code.
**Affected:** PC:2720-2736, PC:2791
**Trigger:** Employee works a rostered shift on a declared public holiday with no extra overtime.
**Expected:** 1.5x. **Actual:** 1x. Only approved overtime hours get 1.5x.
**Root cause:** The full-shift premium exists only for Fridays. Interns, who should be excluded, also pass through the Friday block in the Permanent run (they are only separated for salary source, PC:2758).
**Suggested fix:** One "premium day" rule covering Friday, national and resort holidays, with the exclusions in rules 6 and 7.

#### H3. Ramadan bonus is never paid (three separate faults)
**Severity:** High. **Verified:** Run and Data.
**Affected:** PC:2517-2528, PC:2831-2850; FSS:165-196
**Trigger:** Any run where the next month is Ramadan.
**Expected:** Eligible staff get the bonus. **Actual:** 0 for everyone.
**Root cause:**
1. The Aladhan API is called with `date=d M Y`. `01 Mar 2027` returns 404 "Invalid date"; `01-03-2027` returns 200. Failure is treated as "not Ramadan".
2. `$employee->resort?->benefitGrid` is not a relation on `Resort`. It returns `null` (checked in tinker), so the bonus block is always skipped even with the date fixed.
3. `employees.religion` is `enum('0','1')` with 1 = Muslim (`app/Imports/EmployeeImport.php:31`), but the check is `religion === 'Muslim'`. `all_muslim` and `local_muslim` can never match. Locally, 110 of 665 active employees have no religion recorded.

**Suggested fix:** Replace the automatic block with the HR-confirmed flow in N3. Resolve each employee's own grid with `Common::resolveEmpGrade()` (as PC:2664 already does) and compare religion with `'1'`. Fix H4 in the same change.

#### H4. Ramadan bonus amount would be read as USD
**Severity:** High (hidden behind H3). **Verified:** Code and Data.
**Affected:** PC:2842-2848; `resources/views/resorts/benifitgrid/_statement.blade.php:262`; `benifitgrid/edit.blade.php:179`
**Summary:** Grids store 3000, shown as "MVR 3,000.00". The run treats it as USD. The grid has no currency field for this bonus; `salary_paid_in` is the salary currency (17 of 18 local grids say USD).
**Expected:** Rule 11. **Actual:** Once H3 is fixed, USD 3,000 instead of MVR 3,000.
**Suggested fix:** Add a currency to the grid's Ramadan bonus (default MVR) and convert from it. Check the grids holding 195 / 194.55, which look like USD equivalents.

#### H5. Ramadan bonus is not taxed
**Severity:** High. **Verified:** Code.
**Affected:** PC:516-517, PC:635-647
**Expected:** Rule 11. **Actual:** `pensionAndEwt` receives earned salary, overtime, service charge and extra payments, not `ramadan_bonus`.
**Suggested fix:** Include it in EWT taxable income (not in pensionable basic).

#### H6. Final settlement deducts pension from foreign employees
**Severity:** High. **Verified:** Code.
**Affected:** FSS:198
**Summary:** Final settlement deducts 7% from everyone, on the full monthly basic even when only part of the month is paid.
**Trigger:** Create a final settlement for a foreign employee, or for anyone leaving mid-month.
**Expected:** Rule 12, on the basic actually paid. **Actual:** As above.
**Root cause:** `$pension = round($basicMVR * 0.07, 2);` has no nationality check. The monthly run (PC:642) and `DashboardController.php:454` already check nationality.
**Suggested fix:** Apply the run's nationality rule, use the pro-rated basic, and record the employer 7%.

#### H7. Approved paid leave can go unpaid
**Severity:** High. **Verified:** Code and Data (209 of 1,435 past approved leave days have no attendance row).
**Affected:** `API/LeaveController.php:4226-4350`; `Resorts/Leave/LeaveController.php:2736,2929`; PC:2670-2700
**Trigger:** Manager approves leave on the mobile app. Run payroll.
**Expected:** Paid leave is paid.
**Actual:** No `FullDayLeave` rows are written by the mobile approval. On the absent/no-show path, `$presentCount++` runs but `$presentDayEquivalent` (which drives earned salary) does not. A leave day with no roster entry and no attendance row is not counted at all.
**Root cause:** `markAttendanceForApprovedLeave` is private to the web controller; the fallback path updates the wrong counter. The `used < allocated_days` test also includes the leave itself, so using the full allocation can make it unpaid.
**Suggested fix:** Move attendance marking into a shared service used by both approvals, add to both counters, and count approved paid leave from the leave table even without a roster.

#### H8. Unticked employees stay in the run and are paid
**Severity:** High. **Verified:** Code.
**Affected:** PC:970-1041
**Trigger:** Save employees, go back, untick one, save again.
**Expected:** Removed. **Actual:** Stays. Nothing in the app deletes `PayrollEmployees`. Casual and inactive employees are also accepted.
**Suggested fix:** Sync the list (add and remove) in a transaction, and validate status and category.

#### H9. Pay periods can overlap
**Severity:** High. **Verified:** Code and Data (no duplicate periods locally; no unique index).
**Affected:** PC:910-968
**Trigger:** Change the cutoff day, or post any `startDate`/`endDate`, including end before start.
**Expected:** Rejected. **Actual:** Accepted; the same days can be paid twice.
**Suggested fix:** Validate end ≥ start, reject overlap with any non-rejected run of the same resort and category, inside a lock.

#### H10. Deductions can exceed pay, and are marked recovered anyway
**Severity:** High. **Verified:** Code.
**Affected:** PC:522-526, PC:1328-1385
**Trigger:** Deductions greater than earnings, then GM approval.
**Expected:** Rule 4. **Actual:** Negative net. Loan instalments become Paid and shop purchases settled although no money was recovered. The bank sheet skips the employee; the cash sheet prints a negative figure.
**Suggested fix:** Cap deductions by a defined priority and carry the remainder.

#### H11. Advance approval can re-charge paid instalments and deduct rejected advances
**Severity:** High. **Verified:** Code.
**Affected:** AS:613, AS:713, AS:783-800; PC:4153-4180
**Trigger:** (a) GM approves or rejects after instalments were already paid. (b) HR approves, a schedule is created, then Finance or GM rejects. (c) Post `action_by=gm` before HR/Finance.
**Expected:** Rule 2, and paid instalments never change.
**Actual:** (a) All instalments reset to Pending and are deducted again. (b) Deductions continue. (c) Out-of-order approval is accepted by the server; only the buttons enforce the order.
**Root cause:** The GM branch updates every schedule row to `Pending` for both actions; recovery ignores advance status.
**Suggested fix:** Enforce order on the server, never touch Paid rows, recover only fully approved advances.

#### H12. Rescheduling charges recovered money again
**Severity:** High. **Verified:** Code.
**Affected:** AS:316, AS:389, AS:435-500
**Trigger:** Reschedule an advance that has Paid instalments.
**Expected:** Schedule only the outstanding balance.
**Actual:** Uses the full `request_amount`; deletes only Pending rows. Posted values are saved without validation or a transaction.
**Suggested fix:** Start from the outstanding balance, compute on the server, validate the total, use a transaction.

#### H13. Mobile payslip shows the wrong net pay
**Severity:** High. **Verified:** Code.
**Affected:** `API/PayrollController.php:221, 397, 426, 534, 702`
**Trigger:** Open a payslip on mobile for a month with overtime, service charge or absence.
**Expected:** The locked net salary.
**Actual:** `allowance + full monthly basic - deductions`: omits overtime, service charge and bonus, and uses basic instead of earned salary.
**Suggested fix:** Return the stored `net_salary` everywhere, as the web does.

#### H14. Month-end last working day stretches the settlement period
**Severity:** High. **Verified:** Run (date arithmetic in tinker).
**Affected:** FSS:36
**Trigger:** Cutoff 15, last working day 31 Jan 2027.
**Expected:** About 31 days. **Actual:** 15 Jan to 14 Mar (59 days), so the daily rate is halved. 31 Mar and 31 Oct give 61 days.
**Root cause:** `addMonth()` overflows.
**Suggested fix:** `addMonthNoOverflow()` / `subMonthNoOverflow()`, or the shared function from C4.

#### H15. Final settlement pays rejected and unapproved overtime
**Severity:** High. **Verified:** Code.
**Affected:** FSS:121-128
**Expected:** Approved only. **Actual:** Every `OverTime` value is paid; rejected minutes are stored there with `OTStatus='Rejected'`.
**Suggested fix:** Filter on `OTStatus='Approved'` and use the same premium rules as the run.

#### H16. Final settlement undercounts days worked and does not pro-rate tax correctly
**Severity:** High. **Verified:** Code.
**Affected:** FSS:78-103, FSS:217
**Summary:** Days worked count only `Status='Present'` with a check-in, plus days off. Paid leave, Late, On-Time and half days are missed. EWT is calculated on the full monthly basic although only the pro-rated amount is paid.
**Suggested fix:** Reuse the run's day-marking helpers (`Common::payrollRosterContext/payrollDayMarks/payrollDayFraction`) and tax the amounts actually paid.

#### H17. Final settlement figures are trusted from the browser
**Severity:** High. **Verified:** Code.
**Affected:** PS:547-723 (validation 571-578), PS:1011
**Trigger:** Edit `earned_salary`, `pension`, `loan_payment` or the net in the request. Or re-save while the settlement is in review.
**Expected:** Server recomputes (as monthly payroll does); approvals reset on change.
**Actual:** Posted values are saved; earlier approvals remain.
**Suggested fix:** Recompute on the server, accept only genuinely manual inputs, reset approvals on any change.

### 5. Medium

Each entry: **Trigger** → **Expected** / **Actual**. All verified by Code unless noted.

#### M1. A missed instalment is never collected
**Affected:** PC:4173, PC:1350. **Trigger:** A month with no run. **Expected:** Rule 3. **Actual:** Stays Pending forever.
**Root cause:** `whereBetween('repayment_date', [start, end])`. **Fix:** Include all pending instalments due on or before the period end.

#### M2. A run can get permanently stuck
**Affected:** PC:650-707. **Trigger:** An employee's attendance disappears after a save. **Expected:** Figures refresh. **Actual:** Approval blocked by "extra" review rows.
**Root cause:** `persistComputed` never deletes stale `PayrollReview` rows. **Fix:** Delete rows not in the computed set.

#### M3. Double click on approval can apply deductions twice
**Affected:** PC:1507-1665. **Trigger:** Two final approvals at the same time. **Expected:** One applies. **Actual:** Possible double staff-shop settlement.
**Root cause:** No row lock. **Fix:** `lockForUpdate` and re-check the step inside the transaction.

#### M4. Employees with no attendance disappear silently
**Affected:** PC:2319-2946. **Trigger:** Selected employee with no roster or punch. **Expected:** Unpaid (rule 9) but visible. **Actual:** Left out with no warning.
**Fix:** List them with zero and a warning.

#### M5. Emailed payslip shows City Ledger as the loan repayment
**Affected:** `resources/views/resorts/payroll/payslip/payslip-view.blade.php:123`. **Expected:** `advance_loan`. **Actual:** `city_ledger` is printed twice.
**Also:** The currency header is hard-coded "USD". **Fix:** Use `advance_loan` and the run currency.

#### M6. Sharing a payslip says "Payroll record not found"
**Affected:** PS:325-357 versus PS:277-281. **Trigger:** Share a period that spans two months.
**Root cause:** Share filters start month with end year differently from view. **Fix:** Use one period lookup.

#### M7. EWT breakdown shows wrong taxable income
**Affected:** PC:3317, PC:3371, PC:3380. **Root cause:** The exchange rate variable `$rate` is overwritten by the bracket's tax rate. **Fix:** Rename the variable. Display only.

#### M8. Instalment amount accepts zero or negative
**Affected:** Tracker:208. **Trigger:** Update a schedule with `amount=-100`. **Actual:** Saved, and would increase pay. **Fix:** Validate it is positive and within the outstanding balance.

#### M9. Settlement writes a status the column does not allow
**Affected:** PS:1149-1165; `payroll_recovery_schedule.status`. **Verified:** Data (local column is `enum('Pending','Paid')`, strict mode off).
**Actual:** `'Recovered'` is stored as an empty string. All pending instalments are marked even if only part was in the payout.
**Fix:** Add the value by migration or use `Paid`; mark only what was recovered.

#### M10. Bank sheets can be downloaded for a draft run
**Affected:** PC:4201. **Expected:** Approved/locked runs only. **Fix:** Check status.

#### M11. Re-saving a Benefit Grid changes who gets the Ramadan bonus
**Affected:** `resources/views/resorts/benifitgrid/edit.blade.php:189-192`
**Trigger:** Open a grid with eligibility `all_muslim`, `local_muslim` or `all_local` and save.
**Actual:** The form compares against `all_muslims`, `local_muslims`, `locals`, so it shows "All Employees" and saves that.
**Fix:** Compare with the saved values.

### 6. Low

#### L1. Any approval action other than `reject` approves
**Affected:** PC:1555, PC:1597. **Fix:** Validate `action` is `approve` or `reject`.

#### L2. Compliance records and notifications repeat on every save
**Affected:** PC:869-908. **Fix:** Deduplicate by employee, type and period; skip inactive employees.

#### L3. EWT brackets have one-rufiyaa gaps
**Affected:** `Common::calculateEWT` (Common.php:8691) and `ewt_tax_brackets` (60,000/60,001 and similar). **Fix:** Use continuous boundaries.

#### L4. Every run is treated as a monthly run
**Verified:** Run (rolled back). **Affected:** PC:2772 (`$perDay = $basic / $totalDaysInPeriod`); the grid's `salary_period` is never read.
**Trigger:** Monthly basic USD 600, run a 14-day period with 12 days present.
**Actual:** 514.29 earned, that is 12/14 of a **month's** salary. A two-week run with full attendance pays the whole month.
**Expected:** No impact today: the screen offers monthly cutoff periods and all 18 local grids say `monthly`. The grid form also offers hourly, daily, weekly and yearly, which payroll ignores.
**Fix:** Reject periods that are not one monthly cycle, or remove the unsupported choices from the grid.

### 7. New features requested (not bugs)

#### N1. Split salary payout between USD and MVR
Per rule 1.
- Setting: resort default, per-employee override. Mode "by pay item" (basic, allowances, service charge, bonus, overtime each tagged USD or MVR) or "by percentage".
- Suggested defaults in by-item mode: overtime follows basic, Ramadan bonus in MVR, resort chooses for service charge.
- Deductions come from the MVR share first.
- Freeze the exchange rate on the run.
- Each bank sheet lists only its share; the shares must add up to net pay. Flag a missing account.

Example: net USD 1,000 split 50/50 at 15.42 = USD 500 + MVR 7,710.

#### N2. Manager holiday work: pay or replacement day
Per rules 7 and 8.
- Resort settings: which ranks are overtime-exempt; "pay 1.5x" or "replacement day" (default); expiry period; whether unused days are paid at final settlement.
- Keep a ledger of earned, used, expired and paid days.
- Existing pieces to reuse: the "Public Holiday" leave type and the settlement's count at FSS:601-668. That count covers `resortholidays` only (not Fridays or national holidays) and has no expiry.
- Suggested home for "pay or replacement day": the Benefit Grid, per grade, by turning `paid_worked_public_holiday_and_friday` into that choice (see H1). Expiry period stays a resort setting.

#### N3. HR-confirmed Ramadan allowance in the payroll run
Approved by the product owner. Replaces the automatic calculation in PC and FSS.

**Flow**
1. In the payroll run, HR clicks **Add Ramadan allowance** (off by default; shown when a grid defines an allowance).
2. A pop-up lists eligible employees per the grid: name, ID, department, grade, nationality, religion, amount and currency, plus the total.
3. HR may narrow the list (for example local Muslims only, or by department) and untick individuals with a reason. Amounts are locked to the grid.
4. A **Needs attention** list shows: religion missing, no grid for the rank, no amount set, already paid this Ramadan.
5. On **Confirm**, a **Ramadan Allowance** column appears. HR can change or remove it until the run is sent for approval (and again after a rejection).

**Safety rules**
- Filters only remove people the grid includes, never add. To include someone else, change the grid first.
- The browser sends the chosen employees and reasons only. The server calculates amounts, stores the selection, and the run's recompute and approval checks read that stored selection.
- Once per employee per Ramadan year, across all runs and final settlements (enforce in the database).
- Removing an employee from the run removes their allowance.
- Approvers see the total, the filter used and who was left out. Log who confirmed and when.
- Taxable (rule 11), not pensionable, its own payslip line; paid in MVR when the grid says so (H4).
- Warn when a Maldivian is excluded or gets under MVR 3,000. Basis: the app's own law notes (`OpenRouterClient.php:545`: MVR 3,000 for Maldivian employees before Ramadan; expatriate Muslims at employer discretion). To be legally confirmed.
- New joiners and staff on probation get the full grid amount; HR can untick them.
- Final settlement offers the same option for leavers, off by default.

**Reminder and timing**
- The system may remind HR when Ramadan is near (Hijri date lookup, `d-m-Y`), but never adds anything itself. If the lookup fails, say so.
- Ramadan 2027 starts about **8 February 2027** (subject to moon sighting). With a cutoff day of 15, the 16 December to 15 January run is the last that pays before it.

---

## Module 2: Login, permissions and site settings

Module file: `login-permissions-settings-audit.md`

Date: 2026-12-16 (re-verified the same day). Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 2 Critical, 1 High, 3 Medium, 5 Low.

**How every finding was verified:** the real application code was run against the local database, mostly as requests through the HTTP kernel (CSRF skipped; mail, push and outside calls faked), inside transactions that were rolled back. Table checksums matched before and after. **Not tested:** clicking through a browser, or the real mobile app on a phone.

Line numbers are as of this date.

### 1. Module overview and files audited

- **Web login:** `Resorts/ResortLoginController` (login, logout, profile, signature, password change), `Resorts/ResortforgotPasswordController`.
- **Mobile login:** `API/LoginController`, `API/TemporaryClinicDoctorAuthController` (login), `API/ProfileController::changePassword`.
- **Access control:** `Middleware/CheckResortPermission`, `Middleware/EnsureAccountActive`, `Common::checkRouteWisePermission`, `Resorts/ResortInternalPermission` and its view.
- **Settings:** `Resorts/SitesettignsController`, `Resorts/EmailConfigController`, `Resorts/PositionConfigController`, `Jobs/SendPendingCredentialsJob`.

**Not traced:** clinic doctor set-password page, the `Auth/*` scaffolding controllers, `GenerateRoutePermissionMap`, `RoutePermissionReport`, `EncryptExistingSignatures`, signature upload beyond a read.

**Security** of this area was reviewed in separate audit rounds (latest: run-12). This report does not repeat those items. The known open setting `enforce_unmapped=false` (`config/route_permissions.php:42`) is tracked there.

### 2. Clarified business rules (decided by the product owner)

1. An admin **can remove all access** from a position.
2. A successful **password reset also unlocks** a locked account.
3. When an employee is **deleted, their login is switched off automatically** (web and mobile), including existing accounts in that state.
4. When the exchange rate or currency changes, **earlier payroll runs keep their original rate**.

### 3. Critical

#### C1. Searching on the permission screen, then saving, removes all other access
**Severity:** Critical.
**Affected:** `Resorts/ResortInternalPermission.php:150-205`; `resources/views/resorts/Permission/index.blade.php:35-90, 263-285`
**Summary:** Saving replaces the position's whole permission set with whatever is on screen. After a search, only the matching pages are on screen.
**Trigger:** Pick a position with many pages ticked. Type in the search box. Press Save.
**Expected:** Only the pages shown change; all others stay.
**Actual:** All other rows are deleted and the response says success.
**Test:** posted exactly the ticked boxes from the returned HTML. Without a search: 142 pages before, 142 after. After searching "leave": **142 pages before, 7 after** (568 rows to 28).
**Root cause:** The search handler replaces `#accordionExample` (inside the save form) with the filtered list. `UpdateInternalPermissions` deletes every row for the position, then inserts only the posted ones.
**Suggested fix:** Filter the list by hiding rows in the browser instead of re-rendering it, so all boxes stay in the form. Alternatively, send the list of shown page ids and replace only those.
**Also check:** positions in live resorts that may already have lost access this way. The table hard-deletes, so compare with a backup.

#### C2. Mobile password change reports failure although the password changed
**Severity:** Critical.
**Affected:** `API/ProfileController.php:380-460` (fault at 453); route `routes/api.php:59`
**Summary:** The method calls a login guard that does not exist, after everything has already been saved.
**Trigger:** `POST /api/resort/profile-change-password` with valid `old_password`, `password`, `confirm_password`. This includes the forced change on first login.
**Expected:** `success: true`, "Password updated".
**Actual:** `success: false`, "Something went wrong. Please try again." Signing in afterwards: the old password fails and the new one works. Mobile tokens are revoked.
**Root cause:** `Auth::guard('employee')->logout();` throws `InvalidArgumentException` (guards: web, api, admin, resort-admin, shopkeeper, temp-clinic-doctor, sanctum). The `catch` returns the failure message. Present since the initial commit.
**Suggested fix:** Delete the line; the tokens are already revoked at line 451. Add a test that asserts `success: true`.

### 4. High

#### H1. All access cannot be removed from a position
**Severity:** High.
**Affected:** `Resorts/ResortInternalPermission.php:157-166`
**Trigger:** Untick everything and Save.
**Expected:** Rule 1: the position has no access.
**Actual:** "Please Select Page give Poisition permission"; all 142 pages stay.
**Root cause:** An empty `Resort_page_permissions` is treated as a mistake.
**Suggested fix:** Accept the empty set (confirm in the browser first). Do this together with C1, or a search with no results would wipe everything.

### 5. Medium

#### M1. A deleted employee can still sign in to the web portal
**Severity:** Medium.
**Affected:** `Resorts/ResortLoginController.php:96-176`; `Middleware/EnsureAccountActive.php:109-126`
**Summary:** For a soft-deleted employee the status and rank checks are skipped.
**Trigger:** Employee has `deleted_at` set, `resort_admins.status='Active'`. Sign in on the web with their email and password.
**Expected:** Rule 3: refused.
**Actual:** Sign-in succeeds. The portal pages tried (dashboards, profile, site settings, permissions) then return 403, **and so does logout**, so the person is stuck in a live session. That session **is authorised to subscribe to the resort's live notification channel** (`private-resort-notifications.{resortId}`; another resort's is refused). The mobile login refuses the account. 9 local accounts are in this state (employee Inactive and deleted, login Active).
**Root cause:** `$resort_admin->GetEmployee` is `null` for a soft-deleted row, so both `if ($resort_admin->GetEmployee && ...)` checks are skipped; the raw `DB::table('employees')` query at line 162 then finds the deleted row and lets the login continue. `isAllowed()` has the same null skip.
**Suggested fix:** Refuse a `sub` login that has no live employee record, in both places. Switch the login off when an employee is deleted, and repair existing rows by migration.

#### M2. A failed email during password reset leaves mobile sessions active
**Severity:** Medium.
**Affected:** `Resorts/ResortforgotPasswordController.php:92-120`
**Trigger:** Reset a password while the mail server is unreachable.
**Expected:** Mobile tokens are revoked whatever happens to the email.
**Actual:** The reset reports success and the token stays live. With mail working, tokens are revoked.
**Root cause:** The notification is sent immediately (not queued) before `tokens()->delete()` in the same `try`.
**Suggested fix:** Revoke first; send the email in its own `try`.

#### M3. Exchange rate is not frozen on payroll runs
**Severity:** Medium.
**Affected:** `Resorts/Payroll/PayrollController.php:460, 718, 3264, 4338`
**Trigger:** Change the Dollar to MVR rate while a run is awaiting approval, or after it is locked.
**Expected:** Rule 4.
**Actual:** Pending run 1179 matched its saved figures at 15.42 and no longer matched at 18, which blocks approval. Locked run 1177: the MVR bank sheet total went from **2,645,813.89 to 3,088,498.68**.
**Root cause:** Each calculation reads the current site setting. `payroll.payroll_unit` exists but is not used for this, and no rate is stored.
**Suggested fix:** Store rate and currency on the run when it is created and read them from the run everywhere. Do it with the currency split (N1 in `payroll-audit.md`).

### 6. Low

#### L1. Password reset does not unlock a locked account
**Affected:** `ResortforgotPasswordController.php:92-100`; `Common.php:5670-5697`
**Actual:** Locked account, reset succeeds, login with the new password still answers "Too many failed login attempts". **Expected:** Rule 2. **Fix:** Call `Common::registerSuccessfulLogin($user)` in the reset callback.

#### L2. Registering a phone for notifications can erase the employee's location
**Affected:** `API/LoginController.php:313-314`
**Actual:** `POST /api/add-device-token` without `latitude`/`longitude` sets both to null; `API/SOSController.php:351` reads them. This is the only place found that writes them. Whether the mobile app always sends them was not checked. **Fix:** Update only when sent.

#### L3. A signed-in user opening the login page can land on a refused page
**Affected:** `ResortLoginController.php:270-276`
**Actual:** A HOD without Workforce Planning access opening `/resort` is redirected to `resort.workforceplan.dashboard` and gets 403. **Fix:** Use the same landing rule as login.

#### L4. The payroll run page opens without its page permission
**Affected:** `Middleware/CheckResortPermission.php:18-22`
**Actual:** With the tick removed: the page returns 403, and with `?viewonly=1` returns 200. Saving is still gated by `payroll.run` edit, and other payroll access checks still apply. **Fix:** Skip the check only for a user who is an approver of that run.

#### L5. Site settings save accepts an invalid currency and blanks missing fields
**Affected:** `Resorts/SitesettignsController.php:51-135` (validation at 67)
**Trigger:** A hand-made `POST /resort/site/setting` with only `currency=Banana`, by a user allowed to edit settings. The normal screen sends valid values.
**Actual:** Success. Currency stored as an empty string; `FinalApproval` and city are erased. **Expected:** Rejected.
**Fix:** `in:MVR,Dollar` (as `UpdateCurrency` does), write only the fields sent, and stop returning the raw exception text (line 241).

### 7. Withdrawn on re-verification

- **Profile picture upload with no employee record** (`ResortLoginController.php:343-346` has no null guard): the request is refused with 403 before reaching that code, so a user cannot trigger it. Not counted.

---

## Module 3: Super-admin console, demo and data setup

Module file: `super-admin-console-audit.md`

Date: 2026-12-16. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 3 Critical, 4 High, 5 Medium, 7 Low.

**How every finding was verified:** the real code was run against the local database, as requests through the HTTP kernel or direct calls, inside transactions that were rolled back. File storage, mail, push, queue and outside calls were faked. Super-admin MFA and step-up re-auth were stepped over, so the tests show what the actions do once a super admin is in. Table checksums matched before and after. **Not tested:** clicking through a browser.

Line numbers are as of this date.

### 1. Module overview and files audited

- **Resorts:** `Admin/ResortsController` (create, edit, archive, restore, activate, permissions).
- **Data setup:** `Admin/ResortDataSetupController`, `Services/ResortDataSetup/{ResortDataImporter, ImportLedger}`, `Jobs/RunResortDataImport`.
- **Reference lists:** `Admin/{Department, PublicHoliday, EwtTaxBracket, ModulesPages, Module}Controller`, `Imports/Admin/*`.
- **Admin accounts:** `Admin/{Admin, RolePermission, EmailTemplate, Settings, TwoFactor}Controller`.
- **Demo:** `Admin/DemoEnvController`, `Jobs/RunDemoReset`, `Support/Demo/{DemoReset, Demo}`.

**Not traced in depth:** `SheetMapper` (column recognition), demo seeder, verifier and purger internals, passkeys, the support ticket, support chat and notification screens, the dashboard, and console commands other than through the code above. Scheduled commands that belong to other modules will be audited with those modules.

**Security** of this area was reviewed in separate audit rounds (latest: run-12). This report does not repeat those items.

### 2. Clarified business rules (decided by the product owner)

1. An **archived resort's** people cannot sign in, on web or phone.
2. On a **repeat import**, a blank or missing column keeps what is already saved.
3. A salary or bank account **without a currency is refused**; never assume US dollars.
4. An import **cannot be undone once payroll exists** for the staff it created.
5. The **same holiday name is allowed once per year**.
6. A **department that still has positions cannot be deleted**.

7. **Probation on import goes by hire date**, not employment type: a new employee who joined less than 3 months ago is on probation (Active), ending 3 months after the joining date; anyone who joined earlier is Confirmed.

This differs from Add Employee (`People/Employee/EmployeeController.php:621-627`) and the portal import (`Imports/EmployeeImport.php:214-218`), which go by employment type. The decision was made for the data setup import; those two were not changed by it.

### 3. Critical

#### C1. Archiving a resort does not stop its people signing in on the web
**Severity:** Critical.
**Affected:** `Resorts/ResortLoginController.php:90-95`; `Middleware/EnsureAccountActive.php:120-123`; `Models/ResortAdmin.php:180-183`; `Admin/ResortsController.php:657-672`
**Trigger:** Archive a resort (`DELETE /admin/resorts/destroy/{id}`), then sign in as its HOD or resort master admin.
**Expected:** Rule 1: refused.
**Actual:** Both sign in and their dashboards load (200). The phone login refuses. Deactivating (not archiving) the same resort refuses all three, as it should.
**Root cause:** Archiving soft-deletes the resort, so `$user->resort` is `null`. Both web checks are written as `if ($resort && ...)`, so they are skipped.
**Suggested fix:** Refuse when the resort is missing, in both places, and revoke mobile tokens on archive.

#### C2. Importing a staff file again erases details of existing employees
**Severity:** Critical.
**Affected:** `Services/ResortDataSetup/ResortDataImporter.php:468-532, 581-585`
**Trigger:** Run a staff import for an existing employee with only Employee ID, name, department, position and level filled.
**Expected:** Rule 2: other details stay.
**Actual:** Gender female became `other`, title `Miss` became `Mr`, nationality and joining date became empty, religion Muslim became non-Muslim. The only warning was "Gender missing".
**Root cause:** Blank cells are turned into defaults (`other`, `null`, `0`) and written over the existing record by `updateModel()`.
**Note:** Religion drives the Ramadan allowance and joining date drives leave and probation. The preview lists the changes, but the import is not stopped.
**Suggested fix:** For existing employees, write only cells that have a value.

#### C3. Money imported without a currency is treated as US dollars
**Severity:** Critical.
**Affected:** `ResortDataImporter.php:738-753` (salary), `782-796` (bank account)
**Trigger:** Employee-details import with (a) `basic_salary` 15000 for a new hire and no salary currency; (b) an existing MVR bank account re-sent with account number and no bank currency.
**Expected:** Rule 3: refused.
**Actual:** (a) Saved as 15000.00 **USD** (about 15 times the pay if the file was in MVR). (b) The account currency changed from **MVR to USD**. No warning in either case.
**Root cause:** `employees.basic_salary_currency` defaults to `USD`; line 782 defaults a blank bank currency to `USD` and then overwrites the existing row.
**Suggested fix:** Require the currency whenever a salary or bank account is given. For an existing account, a blank currency means unchanged.

### 4. High

#### H1. Changing an employee's section crashes
**Severity:** High. Found through the import; it is not limited to this module.
**Affected:** `Observers/EmployeeEmploymentAuditObserver.php:134-136`; registered at `Providers/AppServiceProvider.php:66`
**Trigger:** Save an `Employee` with a different `Section_id`. A staff import for an employee who has a section, with no section column, does this and the whole import fails.
**Actual:** `SQLSTATE[42S22]: Unknown column 'section_title'`.
**Root cause:** The observer selects `section_title` and `name` from `resort_sections`, which has no `section_title` column.
**Also check:** the employee profile save (`People/Employee/EmployeeController.php:2271`) and transfers (`TransferController.php:1518`) change `Section_id` the same way. Those screens were not run.
**Suggested fix:** Select `name` only.

#### H2. Imported new hires are marked Confirmed
**Severity:** High.
**Affected:** `ResortDataImporter.php:574`
**Trigger:** Import new staff with a hire date of today. Tested with no employment type (stored as Full-Time) and with `Probationary`.
**Expected:** Rule 7: status Active, `probation_end_date` = joining date + 3 months.
**Actual:** `probation_status = Confirmed`, `probation_end_date = null`, so they never appear in probation reviews or reminders.
**Root cause:** Every new employee is given `Confirmed`; the hire date is never looked at.
**Suggested fix:** Set status and end date from the hire date. Apply to permanent staff; leave Casual and Intern as they are. A new permanent row with no hire date should be an error, not a guess. Do not change the status of existing employees on a repeat import.
**Also check:** staff already imported this way who joined less than 3 months ago.

#### H3. Undoing an import removes employees even when payroll exists for them
**Severity:** High.
**Affected:** `Services/ResortDataSetup/ImportLedger.php:139-157`
**Trigger:** Import staff, run payroll for them, then undo the import.
**Expected:** Rule 4: refused.
**Actual:** Undo succeeds. The employee is removed and their payroll line stays, pointing at nobody.
**Root cause:** The blockers check only logins, leave and attendance. Payroll tables have no database link to employees.
**Suggested fix:** Add payroll, final settlement, advances and rosters to the blockers.

#### H4. Editing a resort can overwrite a staff member's account
**Severity:** High (rare condition).
**Affected:** `Admin/ResortsController.php:481, 593-614`
**Trigger:** Save a resort whose main admin is not the first account created for it.
**Expected:** The main admin's account is updated.
**Actual:** The first account was overwritten with the main admin's name and email; the main admin was unchanged.
**Root cause:** `update()` takes `ResortAdmin::where('resort_id', ...)->first()`, while `edit()` (line 440) loads the main admin.
**Note:** no resort in the local database is in this state. Check live.
**Suggested fix:** Use the same query as `edit()`.

### 5. Medium

#### M1. Resort logos uploaded in the console never appear, and share one file name
**Affected:** `Admin/ResortsController.php:305-308, 583-586`; `Common::GetResortLogo` (`Common.php:1500`)
**Actual:** The file is written to local disk as `brand_logo.<ext>` in one shared folder. Two resorts' uploads left one file, the second replacing the first, and nothing on the app's file disk. Production reads from Wasabi.
**Root cause:** `Common::uploadFile` instead of `StorageHelper`, with a fixed file name.
**Note:** the resort admin picture uses the same method (line 610); not tested. A resort can re-upload its logo from its own site settings.
**Suggested fix:** Store per resort through `StorageHelper`.

#### M2. Deactivating a role leaves its permissions working
**Affected:** `Common.php:949-958`; `Admin/RolePermissionController.php:430-435`
**Actual:** Role set to inactive; an admin holding it still passes the permission check.
**Root cause:** `hasPermission()` never looks at the role's status.
**Suggested fix:** Deny when the role is inactive.

#### M3. A holiday cannot be added again for a new year
**Affected:** `Admin/PublicHolidayController.php:96, 156`
**Trigger:** Add "New Year's Day" for 01-01-2027 while the 2026 entry exists.
**Expected:** Rule 5.
**Actual:** "The holiday name already exists!". Holidays feed leave day counts and budget.
**Suggested fix:** Make name plus year the unique pair.

#### M4. Deleting a department leaves its positions stranded
**Affected:** `Admin/DepartmentController.php:213-219, 231-241`
**Trigger:** Delete a master department that has positions.
**Expected:** Rule 6: refused.
**Actual:** Deleted; 29 positions still point at it.
**Suggested fix:** Refuse while positions or sections exist. Check the same for divisions (not tested).

#### M5. Tax brackets accept impossible and overlapping ranges
**Affected:** `Admin/EwtTaxBracketController.php:86-93, 145-154`
**Trigger:** Add min 100000, max 50, rate 100.
**Actual:** Saved. The table is used in payroll tax work.
**Suggested fix:** Require max above min and no overlap with other brackets.

### 6. Low

#### L1. The duplicate check on menu pages never runs
**Affected:** `Admin/ModulesPagesController.php:95, 159`
**Actual:** A second page with the same name in the same module was created. **Root cause:** reads `Module_id`; the form sends `Module_Id`. **Fix:** Correct the name, and on update exclude the page's own id, or every edit will be rejected.

#### L2. A new admin can be created with any password
**Affected:** `Admin/AdminController.php:213-224`
**Actual:** Password `1` accepted (a change is forced at first login). No server-side validation of name or email either; a duplicate email is stopped only by the database. **Fix:** Apply the same rule as change password.

#### L3. Saving a resort with no support channel gives a server error
**Affected:** `Admin/ResortsController.php:527`
**Actual:** 500, `implode(): ... must be of type array`. **Fix:** Validate the field.

#### L4. An email template can be saved blank
**Affected:** `Admin/EmailTemplateController.php:103-111` (the validator at line 23 is never called)
**Actual:** Subject and body saved as empty. **Fix:** Call the validator.

#### L5. A holiday date is not validated
**Affected:** `Admin/PublicHolidayController.php:91-104`
**Actual:** A hand-made request with date `not a date` was saved; the normal screen uses a date picker. **Fix:** Validate the format.

#### L6. Position list import is unforgiving and unclear
**Affected:** `Imports/Admin/PositionImport.php:19, 25, 43` (`SectionImport` is built the same way)
**Actual:** A row without a short title fails with a raw database error. Rows with a blank title or department are dropped and not counted. Where two departments share a name, the position goes to one of them without saying so. **Fix:** Validate required columns, report skipped rows, and reject ambiguous names.

#### L7. A demo reset that dies blocks all later resets
**Affected:** `Admin/DemoEnvController.php:35-37`
**Actual:** With a three-day-old "running" status, a new reset is refused. **Fix:** Expire the status, as data setup does with `STALE_MINUTES`.

### 7. Local data note

Resorts 25 and 28 both use the prefix `SR`. Data setup refuses to import for them until one is changed. Check live for shared prefixes.

---

## Module 4: Leave and Island Pass

Module file: `leave-island-pass-audit.md`

Date: 2026-12-16. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 2 Critical, 10 High, 5 Medium, 2 Low, 2 new features.

**How findings were verified:** the real code was run against the local database, as requests through the HTTP kernel or direct helper calls, inside transactions that were rolled back. File storage, mail, push, queue and outside calls were faked. Points marked **(code only)** were read but not run. **Not tested:** clicking through a browser or the mobile app.

Line numbers are as of this date. Local database version: MySQL 26.7.0.

**Short names used below**

| Short | File |
|---|---|
| `Web` | `app/Http/Controllers/Resorts/Leave/LeaveController.php` |
| `Api` | `app/Http/Controllers/API/LeaveController.php` |
| `Pass` | `app/Http/Controllers/API/BoardingPassController.php` |
| `Common` | `app/Helpers/Common.php` |

### 1. Module overview and files audited

- **Apply, edit, approve:** `Web` (`store`, `handleLeaveAction`), `Api` (`leaveAdd`, `leaveUpdate`, `handleLeaveAction`), `API/ClinicController` (`clinicStaffLeaveAction`, `medicalCertificateStore`).
- **Balances:** `Common::getEmployeeLeaveBalance`, `prorateLeaveByJoiningDate`, `annualLeaveCycle`, `calculateLeaveWorkingDays`, `getDayOffBalance`.
- **Island Pass:** `Pass` (add, update, cancel, emergency cancel, approve, time update, status update), `Resorts/Leave/BoardingPassController` (approve), `Common::buildIslandPassApprovalChain`.

**Not traced in depth:** leave import, leave calendar and dashboards, annual tickets, manifests and security officer screens, approval by delegate, attachment viewing.

**Already logged, not repeated:** leave approved on the phone writes no attendance rows and can go unpaid. See **Payroll H7**. Re-confirmed here (0 rows after full approval).

### 2. Clarified business rules (decided by the product owner)

#### Annual leave
A **work year** runs from the joining date to the day before the anniversary.
1. **2.5 days are added automatically** for each completed month (3 months shows 7.5).
2. Annual leave **cannot be applied for before 6 months** of service (15 days). From then, earned and unused days can be booked.
3. Days earned in one work year can be **used until the end of the following work year**.
4. After that they **lapse, unless the resort's leave type has carry forward on**. The resort's setting decides.

Example for a joining date of 1 January 2026:

| Date | Shown | Can apply |
|---|---|---|
| 1 April 2026 | 7.5 | No |
| 1 July 2026 | 15 | Yes |
| 31 December 2026 | 30, usable through 2027 | Yes |
| End of 2027 | Unused 2026 days lapse unless carry forward is on | |

#### Days counted
5. **Fridays and public holidays are not counted** as leave days. The screen shows them as excluded.
6. The **resort's holiday list has priority**. The Super-admin list exists so resorts do not have to type holidays in. Read the resort list; use the Super-admin list only if the resort has added none for that year.

#### Sick leave
7. 30 days per work year. **15 may be taken without a medical certificate, never more than 2 days in a row.** A **third day in a row needs a certificate**, as does every day after the 15 are used.
8. Back-to-back requests count as one spell. Fridays and holidays are not counted.
9. The flow when a certificate is needed is in **N1**.

Basis: Employment Act (Law 2/2008), section 42, as amended by the Sixth Amendment: [consolidated text](https://trade.gov.mv/wp-content/uploads/Sixth-Amendment-to-Employment-Act.pdf). It is an unofficial translation; the Dhivehi text prevails.

#### Approvals, cancelling, Island Pass
10. **Approvals go strictly in order**, on web and phone.
11. **Clinic staff comment only**; they never reject a leave (existing project rule).
12. **Staff can cancel pending leave. HR can cancel approved leave**, and the days come back.
13. Where one person holds two Island Pass steps (for example department head and Security Manager), **they approve once**.

### 3. Critical

#### C1. Applying for leave on the web fails for most line staff and supervisors
**Severity:** Critical.
**Affected:** `Web:2036-2046`; the same query at `Api:581-591`
**Trigger:** `POST /resort/leave/application/store` for a rank 5 or 6 employee whose reporting manager is missing or is not rank 4 or 5.
**Expected:** Leave is submitted.
**Actual:** HTTP 200 "Failed to submit application". Log: SQL syntax error 1064. With the same employee reporting to a supervisor, it succeeds. In local data this hits 17 of 17 such staff at resort 26, 223 of 223 at resort 28, 209 of 209 at resort 34 and 3 of 81 at resort 200.
**Root cause:** `orderByRaw("FIELD(rank, '5', '4')")`. `RANK` is a reserved word in MySQL 8 and later, so it must be quoted.
**Suggested fix:** Quote the column as `` `rank` `` in both places. Check the live database version and error log. The phone path reaches this query only when there is no manager (code only).

#### C2. After the first anniversary, annual leave drops to zero
**Severity:** Critical.
**Affected:** `Common:7842-7848`, `Common:7873-7881`, `Common:7807-7810`
**Trigger:** An employee past their first anniversary opens or applies for Annual Leave.
**Expected:** Rules 3 and 4: last year's days remain usable, plus 2.5 for each month of this year.
**Actual:** The balance restarts from zero. A joiner of 10 December 2023, checked on 16 December 2026, showed 0 days. One local employee with 13 months of service shows 0 of 30. With carry forward off, the finished year's days are gone.
**Root cause:** The balance is only this work year's earned months, minus days used. Nothing holds the previous work year's unused days. Carry forward does not either: it is calculated from this year's earned figure (see H4).
**Suggested fix:** Keep two amounts per work year: unused from last year (lapses at the end of this year) and earned this year. Use the older days first. Applying, approving and every balance screen should use one helper.

### 4. High

#### H1. Editing a leave on the phone always fails
**Severity:** High.
**Affected:** `Api:2379`
**Trigger:** `POST /api/resort/leave-update` with `leave_id`, `leave_category_id[]`, `from_date[]`, `to_date[]`, `reason`, `destination`.
**Actual:** HTTP 500 "Server error". Log: `Undefined variable $resortId`.
**Root cause:** `leaveUpdate()` never sets `$resortId`.
**Suggested fix:** Use the signed-in user's resort id. **Fix these in the same change**, because they become reachable (code only):
- Editing an **approved** leave sets it back to Pending but leaves every approval step Approved, so nobody can approve it again (`Api:2476-2482`).
- A partly approved leave keeps its earlier approvals after the dates change.
- There is no check for overlapping leave.
- A two-category edit writes both parts into the same record (`Api:2346-2482`).

#### H2. Applying on the phone fails for a resort with no "Sick" leave type
**Severity:** High.
**Affected:** `Api:516-524`
**Trigger:** Any `POST /api/resort/leave-add` at a resort with no leave type containing "Sick". Resort 28 locally.
**Actual:** HTTP 500, for every leave type. Log: `Attempt to read property "id" on null`.
**Root cause:** The sick category is used without checking it exists. The web checks it.
**Suggested fix:** Guard the lookup.

#### H3. No medical certificate is ever required for sick leave
**Severity:** High.
**Affected:** `config/settings.php` (`leave_form_validation`, `sick leave`); `Web:2055-2090`; `Api:516-545`
**Trigger and actual:**
| Test | Result |
|---|---|
| Web, 3 days in a row, nothing attached | Accepted |
| Eight 2-day absences (16 days) | No clinic step on any |
| Two 2-day requests back to back | No clinic step on either |
| Web, 2 days | No clinic step |
| Phone, 2 days | Clinic step added |

**Expected:** Rules 7 and 8, and the flow in N1.
**Root cause:** The attachment is optional. The 15-day allowance counts only single-day requests, by calendar year, including rejected ones. The web routes to the clinic above 2 days (`Web:2074`), the phone from 2 days (`Api:529`). Approval never looks for a certificate, although the clinic can already issue one linked to the leave.
**Suggested fix:** One shared rule used by web and phone: certificate needed when the joined spell reaches 3 counted days, or the 15 certificate-free days of the work year are used.

#### H4. Carry forward counts this year's days twice
**Severity:** High.
**Affected:** `Common:7807-7810`; `Web:1885-1902`; `Api:341-358`, `Api:415-432`
**Trigger:** A leave type with carry forward on.
**Actual:** An employee who joined on 1 January 2026 showed Sick Leave 60 against an allocation of 30, and Annual Leave 55.
**Root cause:** "Carried" is this year's earned figure minus last calendar year's use. It never checks what was actually left over, or whether the person was employed.
**Suggested fix:** Carried = previous work year's allowance earned minus days used in it, capped by the carry maximum, and zero if not employed then. **Also check** balances and any leave payout already based on this figure.

#### H5. The web does not count pending requests against the balance
**Severity:** High.
**Affected:** `Web:1869-1906`
**Trigger:** Two web requests for 20 days each against a 30-day balance.
**Actual:** Both accepted: 40 days pending.
**Root cause:** Only Approved leave is subtracted. The phone subtracts Pending too (`Api:324-338`). Approval does not re-check the balance.
**Suggested fix:** Subtract pending days on the web, and re-check at final approval.

#### H6. Days used are counted by calendar year, not by the leave's own year
**Severity:** High.
**Affected:** `Common:7789-7798`; `Web:1866-1881`; `Api:309-338`
**Trigger and actual:**
- **Next year:** two 20-day leaves in 2027 were approved against a 30-day balance, and a third 20 days was accepted. The balance showed 0 used.
- **Old year:** with a new work year from 1 June and 10 days taken the previous March, the balance showed 5 instead of 15.

**Root cause:** Usage is always summed over the current calendar year. Annual leave is earned by work year.
**Suggested fix:** Sum usage over the work year the requested dates fall in. Split a leave that crosses a boundary.

#### H7. Annual leave can be taken before 6 months
**Severity:** High.
**Affected:** `Web:1857-1912`; `Api:306-368`
**Trigger:** An employee 3 months after joining applies for 5 days of annual leave.
**Expected:** Rule 2: refused.
**Actual:** Shows 7.5 days (correct) and accepts the request on both web and phone.
**Suggested fix:** Refuse annual leave before 6 completed months, with a message saying from which date it can be applied for.

#### H8. A clinic "reject" kills the leave on web and freezes it on the phone
**Severity:** High.
**Affected:** `Web:2990-3000`; `Api:4336-4346`, `Api:4395-4401`; `API/ClinicController.php:1483-1531`
**Trigger:** A sick leave with a clinic step; the clinic user sends `action=Rejected`.
**Expected:** Rule 11: recorded as a comment; the leave carries on.
**Actual:**
- **Web:** the whole leave is Rejected, and the manager's step with it.
- **Phone:** the leave stays Pending. The manager approves, gets "approved successfully", and it is still Pending with no step left. It can never finish.

**Root cause:** The web has no clinic exception. The phone approves only when every step is Approved, so one Rejected step blocks it for good.
**Suggested fix:** Store the clinic's answer as a comment that does not block. **Also check** for Pending leave with no Pending steps.

#### H9. Island Pass gets stuck when one person holds two steps
**Severity:** High.
**Affected:** `Pass:1183-1194`; chain built at `Common:6795-6829`
**Trigger:** A pass for Security staff (the Security Manager is also their department head) or HR staff (the HR head is also the HR step). `POST /api/boarding/boarding-pass-approve-action`.
**Expected:** Rule 13.
**Actual:** After the first approval, the same person's next step answers "You have already approved this request". The pass stays Pending.
**Root cause:** The check reads that person's newest status row, not the row now due.
**Suggested fix:** Build the chain with each person once, or approve all of that person's steps together. **Also check** passes already stuck.

#### H10. A cancelled Island Pass can still be approved
**Severity:** High.
**Affected:** `Pass:1160-1222`, `Pass:1437-1444`
**Trigger:** After the first approval, the employee calls `POST /api/boarding/emergency-cancel-pass` with `action=Cancel`. The remaining approvers then approve.
**Actual:** The pass goes from Cancel to **Approved**.
**Root cause:** Cancelling leaves the other steps Pending, and approving never checks the pass status.
**Suggested fix:** Close the steps on cancel, and refuse approval unless the pass is Pending.

### 5. Medium

#### M1. The web lets a later approver approve first
**Affected:** `Web:2854-2857`
**Actual:** The last approver in a two-step chain approved while the clinic step was still Pending. The phone refuses this.
**Expected:** Rule 10.
**Suggested fix:** Accept only the step currently due, as the phone does.

#### M2. The phone skips two checks the web makes
**Affected:** `Api:100-443`; web checks at `Web:1757-1776`, `Web:1788-1827`
**Actual:** Leave was accepted on the phone for a day already marked present, and twice for a type limited to once a year.
**Suggested fix:** Put the checks in one place used by both.

#### M3. After a rejection, the same dates cannot be applied again on the phone
**Affected:** `Api:372-418`
**Actual:** "Leave already exists for this date range."
**Root cause:** The duplicate and overlap checks include Rejected leave.
**Suggested fix:** Check Pending and Approved only.

#### M4. Leave ignores the resort's holiday list
**Affected:** `Common:8114-8152`; `Web:391`
**Actual:** Leave days are counted only against the Super-admin list. Holidays a resort added under Time and Attendance are counted as leave days. Local example: resort 200 lists 25 August 2026, which the Super-admin list lacks.
**Expected:** Rule 6.
**Suggested fix:** Pass the resort id into the holiday lookup and apply rule 6 on the server and in the web form.

#### M5. Changing one travel time while approving a pass erases the other
**Affected:** `Pass:1203-1208`
**Trigger:** Approve with only `arrival_time=18:30`.
**Actual:** Departure time 09:00 became empty.
**Suggested fix:** Update only the time that was sent.

### 6. Low

#### L1. A rejected Island Pass still accepts approvals
**Affected:** `Pass:1160-1222`
**Actual:** After the first approver rejected, the next could still approve. The pass stayed Rejected, but shows a mixed history. Covered by the H10 fix.

#### L2. Island Pass dates are not checked
**Affected:** `Pass:200-222`
**Actual:** Accepted a return before the departure, both months in the past.
**Suggested fix:** Require return on or after departure, and no past dates for a new pass.

### 7. New features (decided by the product owner)

#### N1. Sick leave flow that handles outside hospitals
**Problem:** The island clinic issues certificates, so staff apply without one. Staff treated in the city get theirs from an outside hospital.
**When a certificate is needed** (rule 7), the applicant answers: **Where are you being treated?** No attachment is required to apply.

| | Island clinic | Outside hospital |
|---|---|---|
| Clinic | Gets the request first and issues the certificate. The step cannot pass without one. | Is notified; does not block. |
| Manager | Approves after the clinic. | Approves straight away. The leave shows "certificate pending". |
| Certificate | Attached by the clinic. | Uploaded by the employee on the first day back; the clinic checks it. |

- **Referral:** the clinic can move an island request to the outside path.
- **No certificate by the first day back:** HR is alerted and decides (unpaid or another leave type). Nothing changes automatically.
- **Reuse:** the existing certificate action (`API/ClinicController::medicalCertificateStore`, line 1197) already links a certificate to a leave request.
- **Needed:** the treatment-place question, the certificate-pending state, an upload action on an approved leave (without resetting approvals), the clinic check, and the HR alert.

#### N2. Cancel a leave
There is no way to cancel a leave on web or phone.
- Staff cancel while Pending; approvers are told.
- HR cancels Approved leave: days return to the balance, attendance rows written for it are removed, and payroll that already used it is flagged.
- A linked Island Pass is cancelled with it.

---

## Module 5: Time and attendance, rosters and overtime

Module file: `time-attendance-audit.md`

Date: 2026-12-23. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 2 Critical, 11 High, 9 Medium, 3 Low, 2 new features.

**How findings were verified:** the real controllers and helpers were run against the local database (`newhr5656`) with a signed-in test user, inside transactions that were rolled back. Mail, push and outside calls were faked. After the last run no test rows remained (checked from a new process), and `git status` shows no change under `app`, `routes`, `database`, `config`, `resources`, `tests` or `public`. Points marked **(code only)** were read but not run. **Not tested:** clicking through a browser or the mobile app. The phone requests were sent the way the code expects, so what the app really sends (for example the date at a night-shift check-out) still needs a check on a device.

**Short names used below** (all under `app/`)

| Short | File |
|---|---|
| `Api` | `Http/Controllers/API/TimeAndAttendanceController.php` |
| `Dash` | `Http/Controllers/Resorts/TimeandAttendanceDashboardController.php` |
| `Emp` | `Http/Controllers/Resorts/TimeAndAttendance/EmployeeController.php` |
| `Roster` | `Http/Controllers/Resorts/TimeAndAttendance/DutyRosterController.php` |
| `Register` | `Http/Controllers/Resorts/TimeAndAttendance/AttandanceRegisterController.php` |
| `Config` | `Http/Controllers/Resorts/TimeAndAttendance/ConfigrationController.php` |
| `Import` | `Imports/ImportAttandance.php` |
| `Common` | `Helpers/Common.php` |
| `Pay` | `Http/Controllers/Resorts/Payroll/PayrollController.php` |

---

### 1. Module overview and files audited

- **Phone punches:** `Api` `manualCheckIn` (1483), `breakCheckInCheckOut` (1787), `manualCheckOut` (1895), `geofenceEvent` (2189), `reviewGeofenceFlag` (2124), `hodMarkAttendancePresent` (3238), `approveRejectOT` (3870), HOD and HR dashboards, roster and day views.
- **Overtime:** `Common::calculateOvertimeEntries` (14360), `createOvertimeEntries` (14719), `syncAttendanceOvertime` (14776), `mirrorAttendanceOvertimeDecision` (14754). Overtime lives in `employee_overtimes` (what the T&A screens approve) and `parent_attendaces.OverTime/OTStatus` (what payroll pays).
- **Web:** `Dash::ManualCheckInOut`, `GetOvertimeEntries`, `UpdateOvertimeStatus`; `Emp::HistoryUpdate`, `OTStatusUpdate`, attendance history and export; `Roster::StoreDutyRoster`, `UpdateDutyRoster`, `StoreOverTime`; `Register::nonPermanentMark`, `CheckoutTimeMissing`, `ImportAttandance`; `Config::ShiftStore`, `removeshift`.
- **Background:** the attendance import job, and the two scheduled commands `weekly:CheckExtraHours` and `Daily:CheckExtraHours`.
- **Payroll side checked only where it reads attendance:** `Pay` 2560-2600 and 2705-2730.

**Not traced:** dashboards and their charts, the location history screen, holiday settings and the holiday file upload, geofence zone screens, the overtime list filters, the attendance export columns, HR and HOD phone summaries beyond the lines listed above.

**Already logged elsewhere, not repeated:** approved leave on the phone writes no attendance rows (Payroll H7); payroll ignoring overtime (Payroll H1).

---

### 2. Clarified business rules (decided by the product owner)

1. **Breaks.** Different resorts work differently, so this is a **setting in the Time and Attendance config page**, chosen per resort: either (a) shift hours include the break, or (b) shift hours are work only and the break is on top. Overtime, the day's hours and payroll must all use the same choice.
2. **Minimum overtime.** A resort-level setting (starting value 15 minutes). Extra time below it creates no overtime request.
3. **Two punches in a day.** The second check-in on the same day is **blocked**. If the person really came back, the manager adds the time by hand.
4. **Night shifts.** The day belongs to the **date the shift starts**. A check-out after midnight closes that shift, and arriving late after midnight still counts against that night's shift.
5. **Locked months.** Once a month's payroll is approved, **no change** to attendance or overtime for that month (edits, mark-present, import, roster edits, overtime decisions). No reopening: mistakes are fixed as an adjustment in a later payroll.
6. **Mark present.** A manager can mark a day present only when it has no punches. If the employee punched, the manager cannot mark it; if the manager marked it, the employee cannot punch. Changing a day to Absent, Leave or Day off cancels that day's overtime. Real times are fixed with "edit times".
7. **Punching on approved leave** is blocked with "You are on approved leave today. Ask HR to cancel the leave first."
8. **Days punched outside the zone** must be reviewed before payroll can be sent for approval (as undecided overtime already does). No automatic confirming. The web portal needs a place to review them.
9. **Shifts.** A shift in use cannot be deleted, only retired (hidden from new rosters, kept for old days). A change to a shift's times applies from today forward; past days keep the old times.
10. **Overlapping rosters** are refused with a message listing the clashing days.
11. **GM, HODs and EXCOM without a roster** can check in and out for the record only: no shift, no overtime, no late marks. Staff and supervisors still need a roster.

---

### 3. Critical

#### C1. One day can be paid twice (and the same day can have several attendance rows)
**Severity:** Critical.
**Affected:** `Api:1533` and `Api:1594-1620` (a check-in after a check-out creates a new row), `Pay:2568-2591` (every row is counted as a day, no join by date), `Import:154-169` (`updateOrCreate` keyed on shift), `Roster:536` (see H9).
**Trigger:** `POST /api/timeandattendance/manual-check-in` after the same day's row has a check-out, then again; or an import for the same day on a different shift. Test: check in 08:00, check out 12:00, check in 13:00, tap check-in again at 13:01 → **3 rows for one date**.
**Expected:** Rule 3: the second check-in is refused, and a day is paid once.
**Actual:** Each row counts as a present day. `Pay:2590` adds a full day for every row, and a row with `DayWiseTotalHours` of `00:00` (an open punch) counts as 1.0. The local data has **76 employee-days with two rows** (all at resort 26), for example employee 186 on 2026-02-20: rows 2267 and 2321, both Present, both counted.
**Root cause:** `manualCheckIn` looks at the first row of the date (the oldest, already checked out) and decides "allow a new check-in". Payroll sums per row and never groups by date.
**Suggested fix:** Refuse a second check-in for the date. Add a unique key on employee + date (after cleaning the 76 groups). Make payroll group by date as a safety net, and make the import update the existing row for that employee and date.

#### C2. Approved overtime keeps being paid after its entry or its day is removed or changed
**Severity:** Critical.
**Affected:** `Roster:1752-1757` (delete entries) with `Common:14782` (early return when there are no entries); `Roster:881-885` (roster edit deletes entries); `Api:2154-2159` (geofence reject); `Emp:1104` (history edit); `Pay:2705-2715`, `Pay:2570` (payroll pays `OverTime` when `OTStatus` is Approved, whatever the day's Status or entries).
**Trigger and result (all run):**

| Action | Result |
|---|---|
| Approve a 1 h punch overtime, then save the Overtime form (`POST /time-and-attendance/store-overtime`) with a different entry | Original entry deleted; day still `OverTime 01:00, OTStatus Approved` |
| Same approved day, HR edits that day in the roster grid (`update-duty-roster`, overtime field `00:00`) | All entries for that day deleted; day still Approved 01:00 |
| Same day, HOD rejects the geofence flag (`review-geofence-flag`, `rejected`) | `Status = Absent`; `OverTime 01:00 Approved` stays |
| HR saves the history edit with `OverTime = 99:00` | Saved; still Approved, so 99 hours are payable |

**Expected:** Rule 6: removing or cancelling a day also cancels its overtime. Changed overtime needs a new decision.
**Actual:** The attendance row keeps the old approved overtime.
**Root cause:** Overtime is copied onto the attendance row only when a decision is taken (`syncAttendanceOvertime`). Later changes to the entries, the roster or the Status do not re-run it, and `syncAttendanceOvertime` returns early when no entries remain. `HistoryUpdate` writes `OverTime` straight onto the row, with no validation and without touching `OTStatus`.
**Suggested fix:** One function that recomputes a day's overtime from its entries and the day's Status, called from every path above. When there are no entries or the day is not worked, clear `OverTime` and `OTStatus`. Make payroll require the day to be worked (Present, On-Time, Late). Validate and re-approve any manual overtime edit.

---

### 4. High

#### H1. The phone can never approve or reject new overtime
**Severity:** High.
**Affected:** `Api:3898` (`approveRejectOT`), `Api:949-996` (HOD dashboard list), `Api:1217-1231` (HR dashboard list).
**Trigger:** An employee works past shift end and checks out; the HOD calls `POST /api/timeandattendance/approve-reject-ot` with that `attendance_id`.
**Expected:** The request appears on the HOD dashboard and can be decided.
**Actual:** `{"success":false,"message":"Overtime record not found."}`. The dashboard list and the action both require `parent_attendaces.OverTime` to be filled, but a punch now creates only `employee_overtimes` rows (`Api:2062`) and `OverTime` stays NULL until someone decides on the web. Live: 64 pending entries, 20 rows the phone list can show.
**Root cause:** The phone screens were written for the older flow that stored overtime on the attendance row.
**Suggested fix:** List and decide from `employee_overtimes` (as the web does), then call `Common::syncAttendanceOvertime`. Keep the "never your own overtime" check.

#### H2. "Reject overtime" on the employee page says success and does nothing
**Severity:** High.
**Affected:** `Emp:1155-1184`, `Emp:1131-1215`.
**Trigger:** `POST /time-and-attendance/overtime/status-update` with `action=reject` for a day whose overtime is still pending.
**Actual:** `{"success":true,"message":"OT Rejected successfully."}`; the day and its entries are unchanged and still pending.
**Root cause:** The reject branch only acts `if(isset($ParentAttendace->OverTime))`, which is NULL for pending overtime, and the mirror call at `Emp:1190` is skipped because the status never changed. The reply is built regardless.
**Suggested fix:** Reject through the entries (`mirrorAttendanceOvertimeDecision`) and only report success when something changed. Drop the odd rewrite of `CheckingOutTime` on reject (`Emp:1169-1172`), which moves a real punch time.

#### H3. Night shifts: check-out, zone exit, late arrival, hours and overtime
**Severity:** High.
**Affected:** `Api:1931` (check-out finds the row by `current_date`), `Api:2265-2278` (zone exit looks for today's row), `Api:1566` (check-in needs a roster entry for today's date), `Dash:2203-2208` (web check-out hours), `Common:14453-14482` (before-shift overtime).
**Trigger and result (all run), shift 20:00 to 04:00:**
- Check in 20:00 Monday; check out 04:05 Tuesday sending Tuesday's date → `Attendance record not found`. Sending Monday's date works.
- Zone exit at 00:30 Tuesday → `{"success":true,"message":"No active check-in to close out."}`, nothing closed.
- Arriving at 00:30 Tuesday → `Employee does not have a duty roster entry for this date`.
- Web `ManualCheckInOut` check-in 20:00 / check-out 04:00 → `DayWiseTotalHours` **16:00** (should be 08:00). Live data shows it: row 2403 (20:00 to 04:00) is `16:00`, and 48 Present rows show 13 hours or more.
- Overtime function, night shift 22:00 to 06:00, check-in 00:30, check-out 06:00 → **5 h 30 m "before shift" overtime** (should be none).
**Expected:** Rule 4.
**Root cause:** Every lookup uses the clock date, not the date the shift started. `Dash:2205` uses an absolute difference (`diffInMinutes(..., true)`) with no overnight step. `calculateOvertimeEntries` treats a check-in after midnight as hours before that day's shift.
**Suggested fix:** Find the open punch by employee and open row (no checkout), not by date. Add the overnight step in the web check-out. Match an after-midnight check-in to the previous day's night shift. Recompute the 48 long rows.

#### H4. A break wipes out overtime, and the break rule is not configurable
**Severity:** High.
**Affected:** `Common:14441` and `Common:14546` (break subtracted from worked time, then compared with the shift span), `Api:1957-1971`, `Pay:2705` and `Common:13737-13746` (payroll treats the break as part of the shift).
**Trigger (run):** Shift 08:00 to 16:00, check out 17:00. With no break: 1 h overtime. With a 30 min break: 30 min. With a 60 min break: **none**.
**Expected:** Rule 1: the resort chooses whether shift hours include the break; overtime, the day's hours and payroll follow that one choice.
**Actual:** Overtime assumes the break is unpaid and not part of the shift length; payroll assumes it is part of it. `shift_settings.TotalHours` is the clock span (for example `8:0` for 04:00 to 12:00).
**Suggested fix:** Add the setting (see N1). Use one helper for "work minutes in a day" and call it from the overtime calculation, `approveRejectOT` (`Api:3933-3937`), `CheckoutTimeMissing` (`Register:599-610`) and payroll.

#### H5. Any portal user can read another resort's overtime entries
**Severity:** High.
**Affected:** `Dash:2356-2428` (`GetOvertimeEntries`), route `time-and-attendance/get-overtime-entries` (`routes/resort_route.php:660`).
**Trigger:** `GET /time-and-attendance/get-overtime-entries?emp_id=19794&date=2026-11-19` as the HR head of resort 26, and again as a line worker.
**Actual:** Both return resort 200's employee name, employee code, photo, shift name and the day's overtime entries.
**Root cause:** `Employee::with('resortAdmin')->find($empId)` and the overtime query have no `resort_id` and no role or department check.
**Suggested fix:** Add `resort_id` to both lookups and `Common::canManageAttendanceFor` (as `UpdateOvertimeStatus` already uses).

#### H6. The attendance import fails in the background, and when it runs it duplicates and accepts bad rows
**Severity:** High.
**Affected:** `Register:859` (queued job), `Models/DutyRoster.php:20-22`, `Import:139-169`, `Import:104`.
**Trigger:** HR uploads the template (`POST /time-and-attendance/import-attendance`). `QUEUE_CONNECTION=database` in this environment.
**Actual:**
- The screen answers "Attandance Imported successfully" at once. On the queue worker no portal user is signed in, and the roster model reads `Auth::guard('resort-admin')->user()->id` when it creates a roster: run without a user, the first row throws `Attempt to read property "id" on null`. Nothing is imported and nobody is told.
- Run with a user signed in: importing the same row twice makes **2 duty rosters** (the lookup uses `m-d-Y-m-d-Y`, the stored value is `Y-m-d-Y-m-d`), no roster entries, and a ShiftDate in a third format.
- A punch on the afternoon shift plus an import on the morning shift for the same day gives **2 attendance rows** (C1).
- `Status = Banana` is saved as blank. A real punch is silently replaced. Future dates and locked months are accepted.
**Expected:** The file is imported once, reports what it skipped, and respects rules 3 and 5.
**Suggested fix:** Create rosters in the import without the signed-in-user hook (raw insert, as `Api:3477` does). Look up and store the same ShiftDate format. Validate status and dates per row, skip rows that already have a punch, and write a result the user can see.

#### H7. A shift in use can be deleted, and a shift edit changes past days
**Severity:** High.
**Affected:** `Config:152-185` (`removeshift`), `Config:63-148` (`ShiftStore`), `Emp:1565` (attendance history joins shifts).
**Trigger:** `POST /time-and-attendance/remove-shift` with `id=20` (792 roster entries and 737 attendance rows use it).
**Actual:** The shift is deleted (hard delete). The reply is `{"success":false,"message":"Shift removed successfully."}`, so the screen shows an error toast saying "removed successfully". Live data already has **792 attendance rows whose shift no longer exists**; they disappear from the attendance history screen (inner join on `shift_settings`) and break overtime, payroll fractions and `approveRejectOT`.
**Expected:** Rule 9.
**Root cause:** No usage check, no soft state. `ShiftStore` also builds a validator at `Config:72` and never calls `fails()`, so its rules do nothing.
**Suggested fix:** Add an inactive state for shifts. Refuse delete when used. Store the shift length on each roster entry and attendance row (or version the shift) so a later edit does not change old days. Return `success:true` on success.

#### H8. Attendance and overtime can be changed for a locked payroll month
**Severity:** High.
**Affected:** `Emp:1062-1129` (`HistoryUpdate`), `Register:287-468` (`nonPermanentMark`), `Dash:2101-2351` (`ManualCheckInOut`), `Dash:2433-2487` (`UpdateOvertimeStatus`), `Roster:1617-1809` (`StoreOverTime`), `Roster:778-956` (`UpdateDutyRoster`), `Import`.
**Trigger (run):** `POST /time-and-attendance/update-attendance-history` for a 2025-12-08 row with new times → success. `nonPermanentMark` takes any `date`, including the future. `UpdateOvertimeStatus` can flip approved to rejected to approved, and stores any text as the status (`banana` became blank and the day's overtime became `00:00`).
**Expected:** Rule 5 on every path. The phone's `hodMarkAttendancePresent` already refuses future dates and closed periods (`Api:3340-3347`).
**Root cause:** The check exists on one screen only (invariant 7).
**Suggested fix:** One helper `assertAttendanceEditable($date, $resortId)` used by all of them, plus an allowed list of statuses.

#### H9. Overlapping rosters double the days
**Severity:** High.
**Affected:** `Roster:530-548`.
**Trigger (run):** Save a roster 08/14/2030 to 08/20/2030, then 08/17/2030 to 08/23/2030 for the same employee.
**Actual:** Both save; 17 to 20 August have two entries (and two day-off rows on the 18th). The phone and payroll then pick either one. Live: 62 employee-days with two entries.
**Expected:** Rule 10.
**Root cause:** The clash test is `where('ShiftDate', $hiddenInput)`, which matches only an identical range string. The browser-side `RosterOccupiedDates` check is not enforced by the server.
**Suggested fix:** Check entries for those dates (employee + date) and refuse with the list of clashing days.

#### H10. A check-in on an approved-leave day creates a second row
**Severity:** High.
**Affected:** `Api:1594-1620`.
**Trigger (run):** A row `FullDayLeave` with a check-out time exists for the day; the employee taps check-in.
**Actual:** Success, and the day has a `FullDayLeave` row and a `Present` row.
**Expected:** Rule 7.
**Root cause:** A row with a check-out time is treated as "already worked, allow a new check-in".
**Suggested fix:** Look at the day's Status first; refuse with the leave message. Applies to `geofenceEvent` too, which calls this method.

#### H11. Days punched outside the zone are paid whether or not anyone reviews them
**Severity:** High.
**Affected:** `Common:6436-6460` (sets `pending`), `Api:2124-2172`, `Pay` (no reference to `geofence_review_status`).
**Actual:** Live: 43,931 rows with no flag, 901 confirmed, **48 pending, all older than 14 days**. Only the phone has a review action; the web has no screen. Payroll never looks at the flag.
**Expected:** Rule 8.
**Suggested fix:** Block "send for approval" while pending flagged days exist in the period (message names the employees and dates, like the missing-overtime check at `Pay:2421-2455`). Add a web review list (N2).

---

### 5. Medium

#### M1. Overtime decisions can be flipped, are not final, and are not announced on the web
**Affected:** `Dash:2445-2478`, `Roster:1704`, `Roster:1743`.
**Actual:** Approve, reject, approve again all succeed (the phone refuses a second decision at `Api:3901`). Any status text is accepted. No message goes to the employee on `UpdateOvertimeStatus`. `StoreOverTime` can edit the times of an already approved entry.
**Suggested fix:** Same final-decision rule as the phone, an allowed list (`pending`, `approved`, `rejected`), and a notification. Rule 5 makes a decision final once payroll is locked.

#### M2. "Mark present" overwrites real punches, and punch and mark can both happen
**Affected:** `Api:3380-3381`, `Api:3563-3564`, `Register:416-417`.
**Actual (code only, same method as run):** An existing row gets the shift's start and end times and the chosen Status, while its pending overtime entries stay and can still be approved and paid.
**Expected:** Rule 6.
**Suggested fix:** Refuse when the row has a check-in. Refuse a phone check-in when the day was marked by a manager.

#### M3. Tiny overtime creates requests, and planned overtime is ignored
**Affected:** `Common:14402-14406` (planned overtime is parsed and never used), `Common:14360-14674`.
**Actual (run):** Leaving 16:01 on a shift ending 16:00 creates a `00:01` pending entry. With 2 h planned and 0 worked, nothing is created; with 2 h planned and 2 h worked the planned value plays no part.
**Expected:** Rule 2.
**Suggested fix:** Apply the minimum from N1. Decide separately whether the roster's planned overtime should limit or label requests (default: label only).

#### M4. Some days disappear from the attendance history and export
**Affected:** `Emp:1565` and the export query near `Emp:2250` (inner join on `shift_settings`; status list without `Sick`).
**Actual:** Rows of a deleted shift (792 live rows) are not listed. A day marked `Sick` would not be listed either (no live rows today).
**Suggested fix:** Left join the shift and include every Status the column allows.

#### M5. Phone break and check-out edge cases
**Affected:** `Api:1853-1854`, `Api:1983-1987`, `Api:1835-1839`.
**Actual (run):** A break-in time with seconds (`08:30:15`) → HTTP 500 `Server error`, because the time is parsed as `H:i`. A second break-out without a break-in is accepted. A second check-out returns the success message while changing nothing. Break times come from the phone (the check-in time already uses server time).
**Suggested fix:** Accept `H:i` and `H:i:s`, take break times from the server, refuse a break-out while one is open, and return a clear message on a repeated check-out.

#### M6. Any HOD can open any department's roster on the phone
**Affected:** `Api:2816-2886` (`hodViewDutyRoster`).
**Actual (code only):** Scoped to the resort but not to the HOD's department (invariant 5). It returns name, photo, position and the roster.
**Suggested fix:** Use `Common::canManageAttendanceFor` or the department check used at `Api:4377`.

#### M7. Management without a roster cannot punch
**Affected:** `Api:1566-1571` versus the unreachable branch at `Api:1699-1749`.
**Actual:** Everyone needs a roster entry for the day; the code written for GM, HOD and EXCOM never runs.
**Expected:** Rule 11.
**Suggested fix:** Skip the roster-entry check for those ranks and store the punch with no shift (no overtime calculation).

#### M8. Roster edits accept any shift or roster id
**Affected:** `Roster:832`, `Roster:890`, `Roster:829-841`.
**Actual (code only):** `Shiftpopup` and `roster_id` are not checked to belong to the resort or to the employee; the shift is read with an unscoped `find`.
**Suggested fix:** Scope both to the resort and the employee.

#### M9. A web check-in/out action that always fails and leaves a transaction open
**Affected:** `Dash:2254-2338`, plus early returns after `DB::beginTransaction()` at `Dash:2104`.
**Actual (run):** Action `overtime_pending` → either "Duty roster not found for OT" (it expects a `m/d/Y` ShiftDate) or, when the date matches, `Call to undefined method stdClass::save()` (`Dash:2334`, a query-builder row has no `save()`). Nothing in the pages calls this action (the dashboard "Update" button uses the overtime form), so it is dead code. Several early `return`s skip commit and rollback.
**Suggested fix:** Remove the action or finish it; roll back before each return.

---

### 6. Low

#### L1. Automatic zone punches save a blank punch type
**Affected:** `Api:1615` and `Api:2259` (`flag = 'Geofence-Auto'`), column enum `Manual / Geofencing / Biometric`.
**Actual:** With the current SQL mode (`NO_ENGINE_SUBSTITUTION`) the value is stored as blank: 795 live rows. In strict mode the punch would fail.
**Suggested fix:** Use `Geofencing`.

#### L2. The two scheduled "extra hours" commands do nothing useful
**Affected:** `Console/Kernel.php:32-33`, `Console/Commands/CheckDailyExtraHours.php:49,100`, `Console/Commands/CheckEmoployeeExtraWorkd.php:43`.
**Actual:** The weekly one runs Monday 00:00 and reads the week that has just begun (no rows). The daily one runs at midnight and reads today's (new) date, and reads break columns that do not exist (`start_time`). No compliance row has ever come from either; the working checks are in `ComplianceController` (`Weekly Working Hours Limit`).
**Suggested fix:** Remove them, or point them at the previous week and day.

#### L3. Resort-level geofence and roster notes
**Affected:** `Roster:829` (`emp_id` / `roster_id` posted by the browser), `Roster:355` (`geofence_zone_ids` not checked to be the resort's zones on create).
**Actual (code only):** Values are trusted; `UpdateDutyRosterGeofence` does check them.
**Suggested fix:** Same checks as `UpdateDutyRosterGeofence`.

---

### 7. New features (decided by the product owner)

#### N1. Time and Attendance settings per resort
Add to the T&A config page: (a) **break rule**, shift hours include the break or are work only; (b) **minimum overtime minutes** (default 15). Read by the overtime calculation, `approveRejectOT`, `CheckoutTimeMissing`, the day's total hours and payroll.

#### N2. Review list for days punched outside the zone (web)
A web page listing flagged days with confirm and reject (same rule as `reviewGeofenceFlag`, for HR and the employee's own HOD or EXCOM), plus the payroll block in H11.

---

## Module 6: People: onboarding, transfers and exit

Module file: `people-onboarding-transfer-exit-audit.md`

Date: 2026-12-23. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 2 Critical, 12 High, 7 Medium, 5 Low, 1 new feature.

**How findings were verified:** the real controllers, commands and services were run against the local database (`newhr5656`) with a signed-in test user, inside transactions that were rolled back. Mail, push and outside calls were faked. After the last run no test rows remained, and `git status` shows no change under `app`, `routes`, `database`, `config`, `resources`, `tests` or `public`. Points marked **(code only)** were read but not run. **Not tested:** clicking through a browser or the mobile app, the contract-acceptance link, the scheduled transfer command on a real clock (the revert function was called directly with the clock set to the day after the window).

**Short names used below** (all under `app/`)

| Short | File |
|---|---|
| `Transfer` | `Http/Controllers/Resorts/People/Transfer/TransferController.php` |
| `Resign` | `Http/Controllers/Resorts/People/Employee/EmployeeResignationController.php` |
| `ResignApi` | `Http/Controllers/API/ResignationController.php` |
| `Exit` | `Http/Controllers/Resorts/People/ExitClearance/ExitClearanceController.php` |
| `Onb` | `Http/Controllers/Resorts/People/Onboarding/OnboardingController.php` |
| `OnbApi` | `Http/Controllers/API/OnBoardingController.php` |
| `EmpCtl` | `Http/Controllers/Resorts/People/Employee/EmployeeController.php` |
| `Contract` | `Http/Controllers/Resorts/ContractResponseController.php` |
| `Lwd` | `Console/Commands/ApplyEmployeeLastWorkingDay.php` |
| `Ffs` | `Services/FinalSettlementService.php` |
| `Emp` | `Models/Employee.php` |

---

### 1. Module overview and files audited

- **Transfers (web):** `Transfer::store` (51), `handleApproval` (837), `applyTransferToEmployee` (1482), `adjustManningCount` (1550), `revertTemporaryTransfer` (1609), `show` (2032), letter endpoints (2093-2197); scheduled command `Console/Commands/NotifyTransferOnEffectiveDate.php` (daily 06:00).
- **Resignation:** web `Resign::updateStatus` (372), `scheduleMeeting` (680), `startOffboarding` (758), `withdrawDecision` (810); mobile `ResignApi::resignationStore` (118), `resignationWithdraw` (343), `formSubmit` (446), `empConfirmMeeting` (547).
- **Exit clearance:** `Exit::assignmentSubmitDepartment` (415), `departmentFormResponseStore` (906), `employeeFormResponseStore` (1074), `markAsComplete` (1177), `employementCertificate` (1279), `sendReminder` (1447); daily job `Lwd` (06:15).
- **Onboarding:** `Onb::convertApplicant` (184), `getupcomingEmployees` (65), `storeItinerary` (1283), `EmpCtl::activate` (1883); mobile `OnbApi::AssignedStaffDashboard` (425), `taskAction` (540), `sendSelfiImage` (705), `storeAcknowledgement` (781).
- **Read across:** `Contract::createEmployeeFromApplicant` (196), `Ffs::calculateFinalMonthData` (21), `Emp::resignation` relation (392).

**Not traced:** probation, promotion and salary-increment screens, People dashboards and org chart, the exit-clearance list and detail screens (`Exit::index` 100, `viewDetails` 292), itinerary edit and list screens (`Onb::updateItinerary` 1879), onboarding templates, events and facility-tour screens, mobile onboarding content screens, `OnbApi::hrDashboard`, the exit and onboarding report controllers.

**Seen in earlier rounds and not repeated:** resort scoping on these endpoints was checked and is in place (earlier audits fixed the unscoped lookups).

---

### 2. Clarified business rules (decided by the product owner)

1. **Starting a transfer is HR only.** HODs and EXCOM ask HR.
2. **Transfer start date is today or later.** A transfer approved after its start date takes effect on the day it is fully approved.
3. **A transfer reserves its seat** while it is Pending, On Hold, or Approved and not yet started. A second transfer into a full or reserved position is refused. A Rejected or cancelled transfer frees the seat.
4. **One live transfer per person** (Pending, On Hold, Approved-not-started, or a temporary one still running), and **only for Active staff** (not resigned, offboarding or inactive).
5. **Coming back from a temporary transfer:** department, section, position and manager are restored; **salary is never touched**. If the person was promoted or moved again meanwhile, nothing is changed automatically and HR is told to decide.
6. **One open resignation per employee** (Pending, On Hold or Approved). A new one is allowed after Rejected or Withdrawn.
7. **Last working day is required** and must be at least the resignation date plus the employee's notice period (the resort's notice rule for their grade). An earlier date is possible only when HOD and HR approve immediate release. Never in the past.
8. **Resignation approvals:** step 1 is the employee's own HOD (or their delegate), step 2 is the HR head. The GM can stand in for either step, but **one person never does both steps and nobody approves their own resignation.** If an HOD or the HR head resigns, the GM does their step.
9. **Marking exit clearance complete** works only on an approved resignation with every form done. It stamps the clearance and issues the certificate, but the person stays Offboarding with access until the last working day. On that day they become Inactive, access ends and the seat is freed.
10. **Order of exit steps: clearance first, then final settlement.** The settlement must keep finding the resignation after it is Completed.
11. **New hires are Onboarding** (not paid, not counted) from both paths, and become Active only when HR sets the joining date and activates them.
12. **Re-hiring a former employee creates a new record** with a new employee code. The old record stays as history. The passport and email may be reused for the new record only.
13. **Submitted exit forms are locked.** HR can reopen one by giving a reason; the reason, who and when are logged, and the department resubmits.

---

### 3. Critical

#### C1. Final settlement loses the resignation once exit clearance is completed (notice charge becomes zero)
**Severity:** Critical.
**Affected:** `Emp:392-396` (relation `resignation()` keeps only rows with status `Approved`), `Exit:1207-1212` (completion sets the status to `Completed`), `Ffs:24-29`, `Ffs:242-282`, `Ffs:502-506` (all read `$employee->resignation`).
**Trigger (run):** Employee 174, resignation resigned 10 days ago, last day in 5 days, immediate release, notice rule 30 days. Call `FinalSettlementService::calculateFinalMonthData` with the resignation `Approved`, then again with it `Completed`.
**Expected:** Rule 10: the settlement keeps the last day, notice served and shortfall after clearance is completed.
**Actual:**

| Resignation status | Notice required | Notice served | Shortfall | Notice charge (MVR) |
|---|---:|---:|---:|---:|
| Approved | 30 | 16 | 14 | 5,571.16 |
| Completed | 0 | 0 | 0 | 0 |

Also, with no `Approved` resignation the pay period falls back to the end of the current month (`Ffs:26-28`), and leave accrual runs to today instead of the last day (`Ffs:502-506`).
**Root cause:** The relation was written to "show only approved resignations", and completion moves the resignation out of that state. Clearance coming before the settlement is now the decided order, so every normal leaver is affected.
**Suggested fix:** Make the relation include `Completed` (for example `whereIn('status', ['Approved','Completed'])`), or make the settlement and the daily job use a dedicated "current separation" lookup. Re-check every other reader of `$employee->resignation` (`Lwd`, dashboards, reports).

#### C2. Returning from a temporary transfer overwrites any salary change made meanwhile
**Severity:** Critical.
**Affected:** `Transfer:1494-1503` (snapshot includes `basic_salary`), `Transfer:1634-1639` (revert restores every snapshot field).
**Trigger (run):** Temporary transfer of employee 170 (salary 600) approved and applied; salary set to 999 during the window; call `revertTemporaryTransfer` on the day after `temporary_to`.
**Expected:** Rule 5: job details go back, salary is left alone.
**Actual:** Salary is back to `600.00`. A temporary transfer cannot change salary (`Transfer:76-85`), so the snapshot value is never needed, but it silently undoes increments and corrections made in the window. The same happens to position and rank if the person was promoted meanwhile.
**Root cause:** Revert restores all snapshot columns without checking whether the employee record changed since the transfer was applied.
**Suggested fix:** Remove `basic_salary` from the restore list. Before restoring, compare the employee's current department, position and rank with what the transfer set; if they differ, skip the restore and notify HR.

---

### 4. High

#### H1. "Mark as complete" works on any resignation and ends access at once
**Severity:** High.
**Affected:** `Exit:1177-1277`, especially `Exit:1186-1228`.
**Trigger (run):** HR (`POST people/exit-clearance/mark-as-complete/{id}`) on a resignation that is `Pending` with no forms, employee status `Offboarding`.
**Expected:** Rule 9: only an approved resignation with every form done; access stays until the last working day.
**Actual:** The only check is "no open forms", and a resignation with no forms has none. The resignation becomes `Completed`, the employee `Terminated`, API tokens are revoked (`Exit:1224`) and the certificate is generated, whatever the resignation's state and last day.
**Root cause:** `markAsComplete` never reads `$employeeResignation->status` or `last_working_day`.
**Suggested fix:** Require `status = Approved` and at least the required forms present and Completed. Do not change the employee status or revoke tokens here (the last-day job does that). Keep the certificate and signature stamp.

#### H2. Leavers marked Terminated never become Inactive, and their seat is never freed
**Severity:** High.
**Affected:** `Lwd:42-45`, `Lwd:88-92` (`lastWorkingDayReached` uses the Approved-only relation), `Exit:1219-1222`.
**Trigger (run):** Resignation `Completed`, last day today, employee `Terminated`; run `php artisan employees:apply-last-working-day`.
**Expected:** Inactive, access off, manning seat freed.
**Actual:** The employee stays `Terminated`. The same job moves an `Approved` resignation (employee Offboarding) to Inactive correctly. `employees.last_working_day` is never written by the app, so there is no second path. Live data: 1 employee is `Terminated`. Lists and reports that look for Inactive or Offboarding (`EmployeeMasterReportController.php:276`) do not show these people.
**Root cause:** Same Approved-only relation as C1.
**Suggested fix:** Fixed by rule 9 (no Terminated state from this path) plus including `Completed` in the lookup. Backfill existing Terminated leavers.

#### H3. Resignation approvals: any EXCOM or GM can do both steps; people approve their own
**Severity:** High.
**Affected:** `Resign:397-425` (assignment and override), `Resign:410-417` (GM/EXCOM override), `ResignApi:208-209` (approvers picked as `FindResortHODDepartment` and `FindResortHR`), `Helpers/Common.php:10251-10268`, `Common.php:12616-12623`.
**Trigger (run):**
1. Accounting EXCOM (employee 171) calls `POST people/employee-resignation/status-update` for an F&B employee: HOD step approved. The same person calls again: HR step approved. Employee becomes Offboarding.
2. HR HOD (employee 179) resigns on the phone: `hod_id = 179`, `hr_id = 179`. On the web 179 approves both steps of their own resignation.
**Expected:** Rule 8.
**Actual:** Both succeed. The override applies to every EXCOM (rank 1) of any department and the GM, with no check that the actor is not the resigning employee or the other step's approver.
**Root cause:** Override rule `in_array($user->rank, [1, 8])` is not tied to department, and no actor check exists.
**Suggested fix:** Refuse when the actor is the resigning employee or already decided the other step. Limit the override to the GM. When the resigning person is the HOD or the HR head, set the approver to the GM at submission.

#### H4. Any manager can start a transfer for anyone in the resort
**Severity:** High.
**Affected:** `Transfer:51-119` (validation only checks the employee is in the resort), compared with `Transfer:37-48` (the page lists scoped employees only).
**Trigger (run):** F&B HOD (employee 177) posts `people/transfer/store-transfer` for Accounting clerk 170 into F&B.
**Expected:** Rule 1: HR only.
**Actual:** `{"success":true,"message":"Transfer request submitted."}`.
**Root cause:** The scope exists in the page query only, not in `store`.
**Suggested fix:** Gate `store` with `Common::canManageEmployeeRecords()` (HR) and re-check inside the action, not only on the page.

#### H5. A transfer can start in the past and applies the moment it is approved
**Severity:** High.
**Affected:** `Transfer:68` (`date_format` only), `Transfer:1035-1042`, `Console/Commands/NotifyTransferOnEffectiveDate.php:36-40`.
**Trigger (run):** `effective_date = 01/01/2020`; Finance and GM approve.
**Expected:** Rule 2.
**Actual:** Accepted; after the second approval the employee is already in the new department, position, rank, manager and salary, as if the move had been in place since 2020.
**Root cause:** No lower bound on the date.
**Suggested fix:** `after_or_equal:today` on `effective_date` and `temporary_from`.

#### H6. Two people can be transferred into the same single seat
**Severity:** High.
**Affected:** `Transfer:333-436` (`isTargetPositionVacant` counts only employees already in the position).
**Trigger (run):** Position "Dishwasher" (1 seat, empty). HR starts transfers for two different employees into it.
**Expected:** Rule 3: the second is refused.
**Actual:** Both return success. Whichever starts second exceeds the headcount, and `adjustManningCount` clamps the numbers (`Transfer:1578-1581`) so the manning page hides the overflow.
**Root cause:** Pending and approved-not-started transfers are not counted as filled seats.
**Suggested fix:** Count live transfers (Pending, On Hold, Approved with no `effective_day_notified_at`) into the target position as filled, excluding the one being checked. Do the check and the insert in one transaction with a lock on the position.

#### H7. A person can have several live transfers, and leavers can be transferred
**Severity:** High.
**Affected:** `Transfer:96-106` (open check is Pending and On Hold only), `Transfer:60` (employee check ignores status).
**Trigger (run):**
1. Transfer A for employee 173 (start 2031) approved. Transfer B for the same employee to another position: accepted.
2. Employee 484 set to `Inactive`: a transfer for them is accepted.
**Expected:** Rule 4.
**Actual:** Both accepted. Two queued moves can apply in the wrong order, and a temporary revert can overwrite the second move (see C2). Live data: employee 173 has two live transfers.
**Suggested fix:** Block when a transfer exists in Pending, On Hold, Approved-not-started or temporary-running state. Require `employees.status = Active`.

#### H8. The "from" department and position come from the browser
**Severity:** High.
**Affected:** `Transfer:61`, `Transfer:65`, `Transfer:158`, `Transfer:162` (stored as sent), `Transfer:1425-1434` and `Transfer:1802-1814` (notifications go to `current_department_id`), `Transfer:2062` (the details-page scope check).
**Trigger (run):** Post `current_dep_id=98`, `current_pos_id=257` for employee 174 who is really in dept 80, position 150.
**Expected:** The real current department and position are stored.
**Actual:** Stored as sent: the letter, the "transferred out of" notification, the daily day-of notification and the department-scope check on the details page use the false values.
**Suggested fix:** Ignore the posted values and read `Dept_id`, `Section_id` and `Position_id` from the employee row inside `store`.

#### H9. An employee can have several open resignations
**Severity:** High.
**Affected:** `ResignApi:234-264` (create), `ResignApi:51-54` (the phone picks `first()` without ordering).
**Trigger (run):** Employee 174 posts `resignation/resignation-store` twice with different last days.
**Expected:** Rule 6.
**Actual:** Two rows, both `Pending`, both with approver chains; the phone shows an arbitrary one; approving one leaves the other pending.
**Suggested fix:** Refuse while a Pending, On Hold or Approved resignation exists (checked in the same transaction). Add the check to the web creation path if one is added later.

#### H10. Last working day is optional, can be in the past, and ignores the notice period
**Severity:** High.
**Affected:** `ResignApi:176` (`nullable|date`), `ResignApi:238`, `Lwd:88-92`, `Ffs:24-29`.
**Trigger (run):** Resign with `last_working_day = 2026-01-01`: accepted. Live data: 1 pending resignation already has a past date, 2 withdrawn ones have none.
**Expected:** Rule 7.
**Actual:** No notice-period check and no required date. A past date makes the employee Inactive on the morning after final approval; an empty date means the daily job never deactivates them. The resort's notice rule table (`EmployeeNoticePeriod`) is used only by the settlement.
**Suggested fix:** Require the date. Compute the earliest date from the employee's grade rule. Allow earlier only with immediate release approved by HOD and HR. Reject dates before today.

#### H11. Itinerary travel details are never enforced
**Severity:** High.
**Affected:** `Onb:1324` (field `resort_transportaion_id`, spelled with an "a"), `Onb:1339`, `Onb:1344-1345`, `Onb:1352`, `Onb:1357-1360`, `Onb:1367`, `Onb:1372-1374`, `Onb:1403` (rules written against `resort_transportation_id`, a field the form never sends), `config/settings.php:776` (`ReverseTransportations` ids 1 to 4 versus the resort's own option ids, for example 5 to 8 at resort 26).
**Trigger (run):** Validation with speedboat chosen and no boat name, times or captain number: **passes.** The same rule with the correct field name fails as intended. The date checks compare the posted id with the fixed ids 1 to 4, which do not match any resort whose option ids differ.
**Expected:** Choosing speedboat, seaplane or domestic flight requires that type's details.
**Actual:** An itinerary can be saved and sent to the new hire with a speedboat but no boat name, times, captain's contact or ticket. The new hire and the pickup staff get incomplete travel information.
**Root cause:** A spelling mismatch in the rules, and ids compared with a fixed config instead of the resort's option names.
**Suggested fix:** Use one field name everywhere and decide by the option's name (`transportation_option`), not by a fixed id.

#### H12. Contract acceptance creates the employee as Active at once (code only)
**Severity:** High.
**Affected:** `Contract:343-366` (`status => 'Active'`, joining date from free text, `applicant_id` not set), `Contract:254-273` (salary from budget or a peer), versus `Onb:372-407` (`Onboarding`, salary from the vacancy) and `EmpCtl:1883-1945`.
**Trigger (code only):** A candidate accepts the contract link; arrival is weeks away.
**Expected:** Rule 11: Onboarding until HR activates; payroll, attendance and headcount start then.
**Actual:** The record is Active immediately, so payroll, attendance and headcount can include the person before arrival. Because `applicant_id` is not stored, `Onb::findExistingEmployeeForApplicant` can only match them by passport or email. A missing passport plus a changed email creates a second employee. The two paths also take the salary from different places (budget row versus the vacancy). Live data: 7 Active employees have no joining date.
**Suggested fix:** Create as `Onboarding` in `Contract` too, store `applicant_id`, and use one shared hire function for both paths so salary, rank and status come from one place.

---

### 5. Medium

#### M1. A wrong or misspelled resignation status is saved and treated as Rejected
**Affected:** `Resign:372-376`, `Resign:449`, `Resign:509-512`, `Resign:604-608`.
**Trigger (run):** `status=banana` from the HOD.
**Actual:** `hod_status` becomes blank, the resignation becomes `Rejected`, and the reply says "Employee resignation rejected successfully."
**Suggested fix:** Validate `status` as one of Approved, Rejected, On Hold.

#### M2. A blank transfer reason crashes the save
**Affected:** `Transfer:67` (`nullable`), `Transfer:164`, table column `reason_for_transfer NOT NULL`; also `Transfer:61`, `Transfer:65` (`current_dep_id`, `current_pos_id` nullable, columns NOT NULL); `Transfer:167` (`$validated['additional_notes']` is undefined when the field is absent).
**Trigger (run):** `reason_transfer = null` returns a database error (HTTP 500). A request without `additional_notes` throws "Undefined array key".
**Suggested fix:** Make the reason `required` (the form already marks it required) and use `?? null` for optional fields.

#### M3. Duplicate itineraries and a failed upload still reports success (code only)
**Affected:** `Onb:1283-1560`, `Onb:1562-1576`, `employee_itineraries` has no unique key on `employee_id`.
**Actual:** "Already onboarded" is filtered only in the picker (`Onb:153-163`). A repeated or direct post creates a second itinerary and a second set of notifications. If `Common::AWSEmployeeFileUpload` returns a failure, `uploadFile` returns `null`, and the itinerary is saved without the entry pass or flight ticket (required fields) and reports success.
**Suggested fix:** Refuse a second itinerary for the same employee; treat a failed upload as an error and roll back.

#### M4. Submitted exit forms can be edited, with no log
**Affected:** `Exit:970-982`, `Exit:1128-1138` (existing response overwritten), `Exit:895-904`.
**Actual (code only):** A completed form can be resubmitted by anyone allowed on it, including after the employee has left, with no history of the earlier answers.
**Expected:** Rule 13.
**Suggested fix:** Refuse when the assignment is `Completed`. Add the reopen action (N1).

#### M5. A re-hired former employee gets stuck on the old record (code only)
**Affected:** `Onb:454-485` (matches by `applicant_id`, passport, email with no status filter), `Onb:224-239`, `EmpCtl:1901`.
**Actual:** An Inactive former employee with the same passport is returned as "Employee record already exists". Activation only works from `Onboarding`, so the person can never be activated.
**Expected:** Rule 12: a new record.
**Suggested fix:** Ignore Inactive and Terminated employees in the match. Allow passport and email to be reused when the older record is Inactive (check the unique email on `resort_admins`).

#### M6. A transfer can have no approvers, or a single one (code only)
**Affected:** `Transfer:178-270`, `Transfer:1021-1056`.
**Actual:** The approval chain is built from "first Finance person" and "first GM". If the resort has no GM, the chain is Finance only. If it has neither, the transfer is saved as `Pending` with no approval rows and nobody can ever act (the pool fallback only works on existing rows). Live data: resort 25 has no GM.
**Suggested fix:** Refuse to start a transfer when either approver is missing, with a message to HR.

#### M7. Exit clearance assignment accepts bad input and any resignation state (code only)
**Affected:** `Exit:433` (`createFromFormat` on a missing or wrong deadline throws), `Exit:451` (`department_id` missing), `Exit:440-449` (no resignation status check).
**Actual:** A missing or wrongly formatted deadline returns a server error. Forms can be assigned for a Pending, Rejected or Withdrawn resignation. Live data: 2 assignments belong to withdrawn resignations.
**Suggested fix:** Validate the deadline and `department_id`; allow assignment only for an approved resignation.

---

### 6. Low

#### L1. "Submitted by" and "assigned by" mix two kinds of id
**Affected:** `Exit:492`, `Exit:979`, `Exit:1135` (login-account id), `ResignApi:478-481` (employee id), same columns.
**Actual:** In live data only 4 of 7 department responses and 1 of 1 employee response carry the assignee's own id. Names shown for "submitted by" can point to the wrong person.
**Suggested fix:** Store employee ids everywhere.

#### L2. The reminder button changes data through a GET request
**Affected:** `Exit:1447-1500`, route `people/exit-clearance/send-reminder/{id}` (GET).
**Actual:** Opening the link sends notifications; a prefetch or a pasted link triggers them. It also notifies `assigned_to_id` even when null.
**Suggested fix:** POST, and skip empty assignees.

#### L3. Selfie upload: undefined variable and a path that no longer exists (code only)
**Affected:** `OnbApi:738-744` (`$filePath` is undefined when the upload gives no file id), `OnbApi:460-465` (builds the selfie link with `asset()` from an older folder layout), `Emp:113`.
**Actual:** A 500 on an unusual upload result; the assigned-staff dashboard link for the new hire's selfie does not point at the stored file.
**Suggested fix:** Handle the missing id, and resolve the link through `StorageHelper`.

#### L4. Pickup and medical tasks have no order
**Affected:** `OnbApi:577-579`.
**Actual:** A task can be rejected after it was completed, or completed without being accepted.
**Suggested fix:** Allow only Pending to Approved or Rejected, and Approved to Completed.

#### L5. Any member of a department can answer that department's clearance form (code only)
**Affected:** `Exit:895-904` (`assigned_to_type === 'department'` and the user's `Dept_id` matches).
**Actual:** Not only the assigned head. Worth confirming this is intended.
**Suggested fix:** Limit to the assigned person and their delegate unless the resort chooses otherwise.

---

### 7. New feature (decided by the product owner)

#### N1. Reopen a submitted exit form
Add a "Reopen" action for HR on a Completed department or employee form. It requires a reason and logs who, when and the reason. The form becomes editable again and the department resubmits. Submitted forms are otherwise locked (rule 13).

---

## Module 7: Visa and expat documents

Module file: `visa-expat-documents-audit.md`

Date: 2026-12-23. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 2 Critical, 11 High, 8 Medium, 7 Low, 2 new features.

**How findings were verified:** the real controllers, commands and helpers were run against the local database (`newhr5656`) with a signed-in test user, inside transactions that were rolled back. Mail, push and outside calls were faked. After the last run no test rows remained and `git status` shows no change under `app`, `routes`, `database`, `config`, `resources`, `tests` or `public`. Points marked **(code only)** were read but not run. **Not tested:** clicking through a browser, uploading real files, the AI document reading service (OpenRouter and the extract service), the scheduled commands on a real clock (the SQL they use was run directly), and anything on production data.

**Short names used below** (all under `app/`)

| Short | File |
|---|---|
| `PayReq` | `Http/Controllers/Resorts/Visa/PaymentRequestController.php` |
| `Xpat` | `Http/Controllers/Resorts/Visa/XpactEmployeeController.php` |
| `Renew` | `Http/Controllers/Resorts/Visa/RenewalController.php` |
| `Fund` | `Http/Controllers/Resorts/Visa/FundTransferController.php` |
| `Dep` | `Http/Controllers/Resorts/Visa/PaymentDepositRequestController.php` |
| `Conf` | `Http/Controllers/Resorts/Visa/ConfigurationController.php` |
| `Sync` | `Http/Controllers/Resorts/Visa/FetchDataAiController.php` |
| `Doc` | `Http/Controllers/Resorts/Visa/DocumentController.php` |
| `Rem` | `Console/Commands/CheckVisaExpiryReminders.php` (daily 09:00) |
| `Mon` | `Console/Commands/CheckVisaExpiryEveryMonth.php` (monthly) |
| `Hist` | `Models/VisaTransectionHistory.php` |
| `Common` | `Helpers/Common.php` |

---

### 1. Module overview and files audited

- **Access gates:** `Http/Middleware/EnsureVisaAccess.php` (read: HR, Finance, GM) and `EnsureVisaWriteAccess.php` (write: HR or Finance), built on `Common::canAccessVisa` (6768) and `Common::canWriteVisa` (6905). Routes: `routes/resort_route.php` 1462-1587 (whole module inside `visa.access`), 2148-2150 (reports).
- **Payment requests and fees:** `PayReq::PaymentRequestSubmit` (599), `PaymentRequestRejected` (865), `PaymentRequestThrowRenewal` (1018), `BulkRenewal` (1215), `BulkRenewalPay` (1273); `Xpat::QuotaSlotMakrasPaid` (675).
- **Wallets and deposits:** `Fund::VisaWalletToWalletTransfer` (37), `Dep::DepositeRefundStore` (47), `Conf` wallet CRUD (729-870), `Hist` (model, transaction id), `DashboardController::VisaXpactUpdateAmt` (233).
- **Schedules and renewals:** `Renew::UploadQuotaSlot` (740), `UpdateExpiryRecord` (1296), `SubmitVerifiedDetails` (1212), `Xpat::UpdateXpatDetails` (380), `Xpat::EmployeeWiseVisaDocumentUpload` (897), `Doc::CreateEmployee` (158).
- **Sync from the immigration portal:** `Sync::store` (52), `syncStatus` (135), `finalizeXpactSync` (282).
- **Scheduled jobs:** `Rem` and `Mon` (`Console/Kernel.php` 34-35).
- **Read only, resort scoping checked and in place:** dashboards, liabilities, expiry, reports (`Resorts/Visa/*`), mobile `API/ProfileController.php` 726-811 (own record only).

**Not traced:** report and dashboard maths (`VisaReportController`, `DashboardController`, `LiabilitiesController` figures), `Renew::GetEmployeeDetails`, `UploadSeparetFileUsingAi`, `VerifyDetails`, `OrverviewDashbordExpiry`, passport / CV / education / experience AI checks, `OpenRouterDocExtractor`, nationality import and export, document-type and segmentation config, the Wisdom AI visa datasets.

**Seen in earlier rounds and not repeated:** the resort scoping and file-type checks added by the earlier security passes (V-02, V-03, V-04, FM-01) were confirmed in place.

---

### 2. Clarified business rules (decided by the product owner)

1. **Who moves visa money:** the Finance HOD or EXCOM and the HR heads can pay fees, transfer wallet money and refund deposits. Other Finance staff and HR staff are view only. The GM stays read only.
2. **Wallet balance:** a balance may still be typed by hand, because it is used to reconcile with the Xpat immigration portal. **Every manual change must be logged** (who, when, old figure, new figure, reason) and shown in the history.
3. **Deposit refund:** only for an employee with an **approved resignation whose last working day has passed**, and **once only**. After refunding, the deposit is marked refunded and a second refund is refused. Refunding several employees in one request must work.
4. **Fees and wallets are not linked.** Marking a fee Paid does not change a wallet. Wallets are reconciled by hand (rule 2).
5. **Marking a fee Paid:** HR or Finance may record a payment, but **the receipt number is always required** and the payer's name is saved. A Lumpsum renewal creates its months **Unpaid**, not Paid. The Verify Details screen may correct dates and amounts (never negative) but must not set the status.
6. **Expiry reminders:** from the configured number of days before expiry, **repeat every 7 days until the document is renewed**, and after expiry **keep reminding HR every week as Expired**. A missed day must not lose the reminder.
7. **Leavers:** reminders, breach alerts and unpaid-fee lists stop once the employee is **Inactive or Terminated**; Offboarding employees stay in until their last working day.
8. **Breach alerts:** **one open breach per expired document**, updated each month, and **closed automatically when the document is renewed or paid.**
9. **Casual, Intern and similar types are outside the Visa module.** Every Visa screen, list, reminder and breach check covers permanent employment types only (the same list the Xpat Employees page uses).
10. **Past months in a manual fee schedule** are saved as **Paid-before-system** (no receipt, no liability, no reminder); only the current month onward is Unpaid, and HR may change a month to Unpaid if truly owed. **Exception:** when the schedule comes from the Xpat Sync (immigration portal screenshot), each month takes **the status the portal shows**: Paid months Paid, the rest Unpaid.

---

### 3. Critical

#### C1. A deposit can be refunded to anyone, and again and again
**Severity:** Critical.
**Affected:** `Dep:47-239` (refund), `Dep:100-129` (reads the deposit, no other check), `Dep:143-167` (debits the wallet, writes history, flags the resignation), `Dep:240-276` (the screen lists only approved resignations, the server does not).
**Trigger (run):** HR posts `visa/deposit-request/refund` with `wallet_option[<employee id>]=<wallet id>` for employee 202, an **Active** expat with a MVR 4,000 deposit and **no resignation**. Posting the same request again.
**Expected:** Rule 3: only after an approved resignation and the last working day, once only.
**Actual:** Both succeed. The wallet falls by 4,000 each time (500,000 → 496,000 → 492,000), two history rows are written, and `Deposit_Amt` stays 4,000. No check on employee status, resignation, last day or an earlier refund.
**Root cause:** The checks live only in the list (`GetIndex`); `DepositeRefundStore` trusts any employee id that has a `total_expensess_since_joings` row.
**Suggested fix:** Inside the action (inside the transaction, with `lockForUpdate` on the deposit row): require an approved resignation for this resort, last working day passed, and `Deposit_withdraw` not Yes; set the deposit as refunded in the same transaction.

#### C2. A wallet transfer accepts negative, zero and same-wallet amounts and can destroy or invent money
**Severity:** Critical.
**Affected:** `Fund:54` (`(float) $request->Amt`, no validation), `Fund:72-82` (balance check only on the source, outside the transaction), `Fund:85-99`.
**Trigger (run):** balances Available 100, Reserved 10. Transfers by HR:
- `Amt = -50` Available → Reserved: success; Reserved −10, Available 120.
- `Amt = -500` Reserved → Available: success; Available **−380**, Reserved 490.
- `from_wallet = to_wallet`, `Amt = 20`: success; Available falls 100 → **80** (20 vanishes).
- `Amt = 0`: success and a zero-amount history row.
- `to_wallet` another resort's id, or missing: server error (500), with the file already saved.
**Expected:** Positive amount only, two different wallets of this resort, balance never negative.
**Actual:** As above. The balance check passes for a negative amount; with the same wallet the two model copies overwrite each other (add, then subtract from the stale copy).
**Root cause:** No validation of `Amt` or the wallet ids; both wallets are loaded before the transaction and saved from stale copies; no row lock.
**Suggested fix:** Validate `Amt` as numeric `gt:0` and `from_wallet != to_wallet`; load both wallets `lockForUpdate` inside the transaction and re-check the balance there; refuse a missing wallet with a 422; store the file only after the transfer is saved.

---

### 4. High

#### H1. Transaction ids collide within one second (and the resort prefix never works)
**Severity:** High.
**Affected:** `Hist:58-70` (id is `initials-YmdHis`, unique on the table), `Fund:90-99`, `Dep:152-161`.
**Trigger (run):** two transfers in the same second: the second returns "Failed to add Fund Transferred". A deposit refund for **two** employees in one request: "Failed to process deposit refund", every time, because both history rows get the same id.
**Expected:** Rule 3: several employees in one refund work.
**Actual:** Failure and full rollback. Also the prefix is always `XXX-`: the code reads `$resort->name` and the column is `resort_name` (every stored id starts with `XXX-`). The unique key is global, so two resorts acting in the same second collide as well.
**Suggested fix:** Generate the id from the row id or a sequence (for example `VT-<resort>-<id>` after insert, or `Str::uuid()`), and use `resort_name` / `resort_prefix` for the prefix.

#### H2. Every Finance-department member, down to a clerk, can move money
**Severity:** High.
**Affected:** `Common:6905-6920` (`canWriteVisa`: HR, or `isFinanceDepartment` of the person's department), `Common:6768-6785`, `Common:6274`.
**Trigger (run):** the Accounting clerk (rank 6) gets read **yes**, write **yes**; Accounting EXCOM yes; F&B HOD no; GM read yes, write no.
**Expected:** Rule 1: only the Finance HOD/EXCOM and the HR heads.
**Actual:** Any employee in the Finance department can mark fees paid, transfer wallet money and refund deposits.
**Suggested fix:** In `canWriteVisa`, require the Finance department **and** rank EXCOM/HOD (or the HR heads, via `isHR`); keep the middleware names.

#### H3. Insurance, medical and visa amounts on a payment request come from the browser
**Severity:** High.
**Affected:** `PayReq:660-677` and `PayReq:723-753` (`InsuranceAmt`, `MedicalAmt`, `VisaAmt`, dates, taken from the posted JSON), compared with `PayReq:686-710` (work permit and slot are re-derived on the server).
**Trigger (run):** employee 173 whose real premium is 771: post `InsuranceAmt = 1`, `MedicalAmt = 0.5`. The request is saved with `InsurancePrimume = 1.00`, `MedicalReportFees = 0.50`.
**Expected:** Amounts always come from the employee's records and the configured costs.
**Actual:** The posted figure is saved and shown to Finance as the amount to pay.
**Suggested fix:** Ignore posted amounts for every fee type; recompute from `employee_insurances.Premium`, the medical record and `Common::VisaRenewalCost`, as is already done for work permit and slot.

#### H4. Payment request status is not enforced: a rejected request can be paid, and repeated presses complete it
**Severity:** High.
**Affected:** `Xpat:719-740` (`advanceChild` adds 1 to `OngoingSteps` on every press), `Xpat:742-811`, `PayReq:865-908` (reject with no state check).
**Trigger (run):**
1. Reject request 1, then Finance marks a slot of that request paid: the fee becomes Paid, the request stays `Rejact`.
2. On request 2 (four fees: work permit, slot, insurance, medical) press the Work Permit "mark paid" button five times: `OngoingSteps` 5 of `OverallSteps` 4, child `Complete`, request **Approved**; the insurance and medical steps are still "no".
**Expected:** A rejected request cannot be paid; a fee type counts once; the request completes only when every fee type is paid.
**Actual:** As above. Live data shows two Approved requests (`PR-DR-4`, `PR-DR-5`) whose children have nothing paid.
**Root cause:** The counter is incremented without checking that the step was already done, and completion is `OverallSteps == OngoingSteps`.
**Suggested fix:** Refuse when the request status is not Pending; set the step only if the fee rows were not already Paid; decide completion with the existing `isChildFullyPaid` (`PayReq:532`) instead of the counter. Also refuse rejecting an Approved request.

#### H5. A Lumpsum renewal is created already Paid, and a fee can be set Paid by hand with no receipt
**Severity:** High.
**Affected:** `Renew:880-885` (`Status = Paid`, payment date today, no receipt, no payer), `Renew:911-916` (adds the whole deposit to the lifetime total), `Renew:1296-1360` (`UpdateExpiryRecord`: `amount` is only `numeric`, `status` may be set to Paid).
**Trigger (run):** `visa/renewal` Lumpsum for a slot: 12 rows, all `Paid`, `ReceiptNumber` and `paid_by` empty. `UpdateExpiryRecord` with `amount = -500, status = Paid`: saved as −500, Paid, no receipt. Live data: 21 work-permit and 70 slot rows are Paid with no receipt.
**Expected:** Rule 5.
**Actual:** Payments appear without Finance, a receipt or a payer; negative amounts are accepted.
**Suggested fix:** Create every month Unpaid; remove `status` from `UpdateExpiryRecord`; validate `amount` as `numeric|min:0`; make `Receipt_number` required in `QuotaSlotMakrasPaid`.

#### H6. The quota-slot schedule maths is wrong when the deposit is small, or not configured
**Severity:** High.
**Affected:** `Renew:862-896` (hard-coded first month 174; last month = deposit minus everything allocated).
**Trigger (run):** configured slot deposit 100: months `[174, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, -74]`. With no deposit configured the last month is −174.
**Expected:** Months add up to the deposit; no negative or zero months.
**Actual:** A negative fee and ten zero fees. The 174 is a constant, not a setting (`Sync:431-436` splits the deposit differently, so the two paths disagree).
**Suggested fix:** Make the first-month amount a config value (or drop it); refuse to renew when the deposit is not configured; use one split function for renewal and sync.

#### H7. The passport expiry reminder never fires
**Severity:** High.
**Affected:** `Rem:112-124` (`STR_TO_DATE(... '%d%b%Y') = ?`), `Xpat:426` (writes `Date of Expiry` as `Y-m-d`), `Xpat::EmployeeWiseVisaDocumentUpload` (AI value).
**Trigger (run):** `STR_TO_DATE('2027-07-24','%d%b%Y')` is `NULL`. 0 of 3 stored passport expiry values are readable by the query (they are stored as `2027-07-24`).
**Expected:** A reminder at the configured day before the passport expires.
**Actual:** No passport reminder is ever sent; the setting is saved and silently does nothing. A legal deadline.
**Suggested fix:** Read the field in PHP and parse with `Carbon` (accept both formats), or normalise the stored value to `Y-m-d` and compare dates directly.

#### H8. Reminders fire on exactly one day and never after expiry
**Severity:** High.
**Affected:** `Rem:46-60` (one target date, `whereDate = today + N`), `Rem:62-125`.
**Trigger (code only, logic confirmed):** visa ends 31 Jan, setting 30 days: a reminder goes only on 1 Jan. If the scheduler skips that day, or HR changes the days later, nothing is sent. After 31 Jan nothing is sent, and a document already expired when the setting is created never reminds.
**Expected:** Rule 6.
**Suggested fix:** Select everything with `expiry <= today + N`, send at most one reminder per document per 7 days (store the last-sent date), and keep sending as "Expired" until renewed. Skip documents already renewed or paid.

#### H9. Wallet balances can be overwritten, made negative, or deleted, with no history
**Severity:** High.
**Affected:** `Conf:729-775` (`Amt` not validated on create), `Conf:805-847` (update sets `Amt` directly), `Conf:849-870` (delete, no history check).
**Trigger (run):** `UpdateWallet` with `Amt = 9999`, then `-123`: saved, history rows unchanged. `WalletDestroy` on a wallet with 5 history rows: deleted; the history rows now point to a missing wallet.
**Expected:** Rule 2: typing a balance stays possible for reconciliation, but every change is logged; a wallet with history is not deleted.
**Suggested fix:** Validate `Amt` numeric; on every manual change write a history row (type Adjustment, old and new figure, reason required, user); refuse delete when history exists (soft-delete instead). See N1.

#### H10. "Total since joining" never matches the real fee rows
**Severity:** High.
**Affected:** `Sync:438-449` (writes the **scheduled** yearly totals), `Xpat:768-772`, `Xpat:802-806`, `PayReq:1319-1326` (add the paid amount **again**), `Renew:911-916` (adds the deposit at renewal), `Dep:100-114`.
**Trigger (run, real data):** Employee 184: `Total_slot_Payment` 21,494 while the slot rows total 4,000 (all paid 4,000); employee 176: `Total_work_permit` 1,750 vs 700 paid of 4,900 scheduled; employee 177: slot 2,332 vs 672 paid.
**Expected:** A total equal to what was actually paid.
**Actual:** Scheduled amounts are counted when created and again when paid, so the figure is meaningless; screens and reports that read it show wrong money.
**Suggested fix:** Stop storing running totals; compute "paid so far" from the Paid rows (sum by fee type), or keep the column but set it from that sum after every payment. Backfill.

#### H11. The manual expat-details form accepts a Maldivian and creates up to 120 back-dated Unpaid fees
**Severity:** High.
**Affected:** `Xpat:394-399` (only checks the employee is in the resort), `Xpat:508-542` (`generateMonthly`, cap 120).
**Trigger (run):** `visa/xpact-employee/details/update` for a **Maldivian** employee with `work_permit_start = 2018-01-01`, `work_permit_end = 2028-01-01`: 120 rows created, 108 Unpaid and already overdue.
**Expected:** Rule 10: nothing for a non-expat; past months are Paid-before-system.
**Actual:** The overdue rows flow into liabilities, reminders and bulk pay.
**Suggested fix:** Refuse non-expats and non-permanent types; create months before the current month as Paid-before-system; keep the 120 cap.

---

### 5. Medium

#### M1. Visa screens disagree on who counts as an expat
**Affected:** `Xpat:65` and `Xpat:249` (permanent types only), `PayReq:221-223`, `PayReq:1224-1226` (any Active non-Maldivian), `Rem:62-125`, `Mon:44-48` (all non-Maldivian).
**Actual:** 10 Active Casual or Internship expats exist locally; they are charged and reminded but never appear on the Xpat page.
**Expected:** Rule 9.
**Fix:** One shared scope (permanent types, not Maldivian) used by every Visa list and job.

#### M2. Duplicate payment requests, and fee rows created for rejected requests
**Affected:** `PayReq:476-523` (creates the future month rows when the request is submitted), `PayReq:599-791`.
**Trigger (run):** a second request for the same employee and the same fees is accepted while the first is Pending; both point at the same fee rows. Live data: one employee is in two Pending requests. Rejecting a request leaves the advance rows it created.
**Fix:** Refuse a new request for an employee while a Pending request covers the same fee; create advance rows only when Finance pays.

#### M3. The pay endpoint accepts a fee with no request, a blank receipt and any type
**Affected:** `Xpat:746-748`, `Xpat:780-782` (`Mark_id` fallback), `Xpat:761`, `Xpat:795` (receipt not validated), `Xpat:742-778` (anything but "WorkPermit" is treated as a slot).
**Trigger (run):** pay a work-permit row by `Mark_id` alone: Paid, no request. `TypeofModel = banana`: treated as slot. `Receipt_number = null`: accepted.
**Fix:** Validate `TypeofModel` in `WorkPermit,Slot`; require `Receipt_number`; require the child; drop the `Mark_id` path.

#### M4. The monthly breach job includes leavers, repeats alerts, and can stop for everyone
**Affected:** `Mon:44-48` (no status filter), `Mon:56-57` (`$employee->department->name`, `$employee->position->position_title`, `$employee->resortAdmin->first_name` without null checks), `Mon:128-135` (`Compliance::insert` every month).
**Actual (code only):** Inactive employees with an expired record are listed again each month. One employee with no department or position throws and no breach is created for anyone. The same expired document gets a new "Breached" row every month, never closed. Live data: 14 Visa breaches, one per employee, none closed.
**Expected:** Rules 7 and 8.
**Fix:** Filter by status and type; use `optional()`; keep one open row per employee and document and close it when renewed.

#### M5. The daily reminder job reaches leavers and the wrong people
**Affected:** `Rem:62-125` (no employee status or type filter), `Rem:140-183`.
**Actual (code only):** Inactive employees and their HR contacts keep getting reminders; one reminder per employee per document with no history, so a double run sends duplicates.
**Fix:** Apply rules 7 and 9; record the last reminder date (see H8).

#### M6. The Xpat Sync can leave half-saved records (code only)
**Affected:** `Sync:282-521`: the visa, insurance, work-permit, medical and totals rows are created at 330-449; only the quota rows are inside `DB::beginTransaction` (489-510).
**Actual:** If the quota save fails it rolls back only the quota rows; the retry then creates a second visa record, second insurance and a second totals row (the "already exists" guard at 316 looks only at quota rows).
**Fix:** One transaction around the whole of `finalizeXpactSync`.

#### M7. The Xpat Sync ignores the portal's status for work-permit months (code only)
**Affected:** `Sync:395-408` (every work-permit month is created `Unpaid`) versus `Sync:493` (quota months do read the portal's "FULLY PAID").
**Expected:** Rule 10 exception: paid months on the portal are Paid.
**Fix:** Read the portal status per work-permit month, as is done for the quota.

#### M8. A deposit refund updates every resignation of the employee and leaves the deposit amount
**Affected:** `Dep:163-166` (`EmployeeResignation::where('employee_id', ...)->update(...)`, no resort filter, no status filter), `Dep:178-180` (snooze, resort filtered).
**Actual (code only):** Withdrawn and rejected resignations of the same person are flagged "deposit withdrawn" too; `Deposit_Amt` in the deposit record is not zeroed.
**Fix:** Update only the approved resignation being refunded and set the deposit record to refunded.

---

### 6. Low

#### L1. The transfer proof file keeps its original name and is saved before the checks
**Affected:** `Fund:60-70`. A same-named file overwrites the earlier one; a refused transfer leaves the file behind. **Fix:** store with a generated name after the transfer is saved.

#### L2. A failed Xpat wallet edit returns a redirect to an AJAX caller
**Affected:** `DashboardController.php` `VisaXpactUpdateAmt` catch block (about line 322) returns `redirect()->back()`. **Fix:** return JSON with a 500.

#### L3. Payment request flags are decided by comparing a date to 0
**Affected:** `PayReq:712-717`, `PayReq:746-747` (`$quotaExpiry > 0`, `$insuranceExpiry > 0`). A date string compares true against 0 in PHP, an empty one does not; it works by accident. **Fix:** compare the amounts.

#### L4. The `Month` column holds three different formats
**Affected:** `PayReq:510` ("December 2026"), `Xpat:520` (month number), `Renew:823` (`m`), `Sync:398` (`m`). Screens that print the month show mixed text. **Fix:** one format.

#### L5. A file upload for a missing employee, or an unknown type, crashes
**Affected:** `Xpat:919-951` (`$employee` null then `->Emp_id`), `Xpat:921-944` (unknown `DocumentType` sends an empty `doc_type` to the AI service and deletes the earlier record of that name). **Fix:** validate the employee and the type before the upload.

#### L6. Deposit rate lookup matches by name prefix
**Affected:** `Sync:306-314`. A "Niger" employee matches both "Nigerien" and "Nigerian" rates (run); "Myanmar" (1 employee at resort 26) has no rate because the list says "Burmese". The sync stops with "Please add a Deposit Rate". **Fix:** match on a normalised country code, not a prefix.

#### L7. The bulk pay page does not check the employee's state
**Affected:** `PayReq:1306-1317`. The list shows Active and Probationary only; the pay action marks any fee id of the resort Paid. Receipt numbers are not unique. **Fix:** re-apply the list filter on pay.

---

### 7. New features (decided by the product owner)

#### N1. Wallet reconciliation log
Every manual change to a wallet balance writes a log entry with the date, user, old and new balance, difference and a required reason, and shows it in the wallet history next to transfers (rule 2).

#### N2. "Paid before system" status
A fee status for months that were paid before the resort used the system. It has no receipt, no liability and no reminder, and can be changed to Unpaid by HR (rule 10). Months coming from an Xpat Sync use the portal's Paid or Unpaid instead.

---

## Module 8: Talent acquisition

Module file: `talent-acquisition-audit.md`

Date: 2026-12-23. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 2 Critical, 11 High, 12 Medium, 8 Low, 2 new features.

**How findings were verified:** the real controllers were run against the local database (`newhr5656`, resort 26) with a signed-in test user, inside transactions that were rolled back (mail, push, queue and outside calls were faked). Test rows were copies of a real applicant, made inside the transaction. After the last run no test rows remained and `git status` shows no change under `app`, `routes`, `database`, `config`, `resources`, `tests` or `public`. Points marked **(code only)** were read but not run. **Not tested:** clicking through a browser, real file uploads and downloads, the AI services (CV extract, WAI insights, AI ranking), real mail delivery, and anything on production data.

**Short names used below** (all under `app/`)

| Short | File |
|---|---|
| `Vac` | `Http/Controllers/Resorts/TalentAcquisition/VacancyController.php` |
| `Appl` | `Http/Controllers/Resorts/TalentAcquisition/ApplicantsController.php` |
| `TaCfg` | `Http/Controllers/Resorts/TalentAcquisition/ConfigController.php` |
| `Form` | `Http/Controllers/Resorts/ApplicantController.php` (public application form) |
| `Offer` | `Http/Controllers/Resorts/OfferLetterResponseController.php` (public) |
| `Contract` | `Http/Controllers/Resorts/ContractResponseController.php` (public) |
| `Invite` | `Http/Controllers/Resorts/InterviewInvitationController.php` (public) |
| `Consent` | `Http/Controllers/Resorts/ConsentResponseController.php` (public) |
| `Avail` | `Http/Controllers/Resorts/AvailabilityResponseController.php` (public) |
| `AdCtl` | `Http/Controllers/Resorts/TalentAcquisition/JobAdvertisementController.php` |
| `Common` | `Helpers/Common.php` |
| `OC` | `Models/ApplicantOfferContract.php` |

---

### 1. Module overview and files audited

- **Vacancy and hiring approval:** `Vac::store` (222), `update` (778), `getVacancyStatus` (2220), `closeVacancy`/`reopenVacancy` (1760-1808), `processOutOfBudgetReview` (3180); `TaCfg::TaApprovedVcanciesNotification` (656), `TaHoldVcanciesNotification` (482), `TaRejectionVcanciesNotification` (568). Approval chain HR (3) → Finance (7) → GM (8), final approval creates the public `application_links` row.
- **Public application form:** `Form::showapplicantForm` (42), `applicant_formStore` (306), `Common::ApplicantWiseStorefileaws` (13045). Public routes `routes/resort_route.php` 20-37, throttled.
- **Applicant pipeline (HR side):** `Appl::ApprovedOrSortApplicantWiseStatus` (1885), `InterviewRequest` (1377), `RescheduleInterview` (1777), `RemoveFromShortlist` (1841), `RevertBack` (2894), `destoryApplicant` (2178), `deleteTalentPoolApplicant` (3773), `sendOfferLetter` (3332), `sendContract` (3481), `saveSalaryAllocation` (3802), `sendConsentRequest` (3641), `checkAvailability` (3689), file downloads (2932-3160), Talent Pool grids (2502, 2742).
- **Public token links (candidate side, 30 day expiry, 30 requests/min):** `Invite`, `Offer`, `Contract` (creates the employee), `Consent`, `Avail` (`routes/resort_route.php` 38-67).
- **Templates and ads:** `AdCtl`, `TaDocumentTemplateController`, `TaEmailTemplateController` (store paths only).

**Not traced:** `JobDescriptionController` (JD consent stays mobile only, decided earlier), `OfflineInterviewController` internals (only upload rules read), `InterviewAssessmentController` and `QuestionnaireController` bodies, `TalentAcquisitionDashboardController`, AI endpoints (`WaiApplicantInsights`, `GenerateApplicantAiAnalysis`, `extractCv`), `markAsRecruited`, `getRecruitFormOptions`, list queries `GetAllApplicatioWiseVacancies` and `GridViewData`, upcoming and review-reminder pages, the interview video upload (`applicant_tempVideoStore`), Blade views and JS.

**Seen in earlier rounds and not repeated:** the HR gate on downloads, resort scoping on the applicant and status lookups, private encrypted offer/contract files, the link expiry (30 days), the stale-link guard for newer offers (`Offer` 148), the same-resort check on the contract e-mail, and the vacancy-headcount check at contract acceptance were confirmed in place.

---

### 2. Clarified business rules (decided by the product owner)

1. **Out-of-budget requests:** a hiring request that asks for more than the approved headcount needs the **GM's budget approval**. While its budget review is Pending, with Finance, or Rejected, **no hiring approval can be given and no application link is created.**
2. **Only Active vacancies** can be approved or take applications. Cancelled, Draft, Inactive and Closed vacancies cannot be approved and their links stop taking applications. A vacancy's status is changed only by the system's own buttons, never typed in by the user.
3. **Strict hiring order:** Shortlisted → each interview round → Selected → Offer Letter → Contract. A step can only follow the one before it. A Rejected applicant gets nothing further. **"Accepted" and "Rejected" on an offer or contract are set only by the candidate's own reply.**
4. **Contract salary = the saved Salary Allocation.** The new employee gets exactly the allocation's basic salary and allowances (in the allocation's own currency). A contract cannot be sent without an allocation. The allocation must stay within the budget of that position.
5. **Applicant data is deleted automatically.** When the retention period or the consent date ends, or the candidate refuses consent, a daily job deletes the passport, CV and photos and blanks the personal fields, keeping only a stub (name, vacancy, decision, date). **A refusal is final** (the same link cannot undo it). Hired people are excluded: their documents live in the employee folder.
6. **A hired applicant (accepted contract or employee) cannot be deleted**; their offer and contract stay as the hiring record. Deleting anyone else also deletes their stored files.
7. **A candidate's reply counts only while the applicant is waiting on that exact step** (offer sent, contract sent, interview invited). If HR rejected, cancelled or replaced it, the link shows "no longer valid, please contact HR" and nothing is saved.
8. **Duplicates:** one application per person per vacancy, matched on **email or passport number**. If HR rejected an application, that person **cannot apply again for the same vacancy / job ID**. A **new vacancy (new job ID)** lets them apply again, as often as there are new vacancies. **When they apply for a new job ID, HR sees a "previous applications" note** (earlier vacancy and job ID, date, rejection reason), and it is also given to the AI. The history goes when the person's data is deleted under rule 5.
9. **Form checks:** the applicant must be **18 or older** and the passport must be **valid for at least 12 more months** on the application date.
10. **Interview slots:** a clash exists only for **the same interviewer or the same candidate** at overlapping times (different interviewers may both use 10:00). A candidate must **pick exactly one time** to accept. A booked interview is changed only through an explicit Reschedule that **notifies the candidate**. Past dates are refused.

---

### 3. Critical

#### C1. Applicant data is never deleted, the consent refusal does nothing, and the candidate is told it was removed
**Severity:** Critical.
**Affected:** `Consent:79-114` (reject sets `consent_status = rejected`, `availability_status = consent_rejected`, message at 113 "Your data will be removed as per your request"), `Consent:41-77` (the same link can approve afterwards), `Form:401-402` (retention months/years saved), `Appl:3641-3687` (`sendConsentRequest`), `Console/Kernel.php` (no applicant job), no command under `Console/Commands` touches `applicant_form_data`.
**Trigger (run):** an applicant with a stored passport and CV opens the consent link and presses Reject. Row afterwards: `passport_no`, `passport_img`, `curriculum_vitae`, name and e-mail all still present, `consent_status = rejected`. Calling `approve` with the same token then sets it to `approved`.
**Expected:** Rule 5.
**Actual:** Nothing is removed on refusal or when the retention period (`data_retention_month/year`, `consent_expiry_date`) ends; there is no job that reads them. The page text promises removal, which is false. Passport scans, photos and CVs of rejected applicants are kept indefinitely (live: 46 applicants, 19 with a stored passport scan and 19 with a stored CV). The refusal can be undone by the candidate's own link.
**Root cause:** The retention and consent columns are only stored and displayed (`Appl:2552-2653`). There is no purge. `Consent::approve` has no guard on a previous `rejected`.
**Suggested fix:** Add a daily command that, for applicants (not hired) past their retention date or with `consent_status = rejected`, deletes the stored files (through `StorageHelper`) and nulls the personal fields, keeping a stub row. Make `rejected` final in `Consent::approve`. See N2.

#### C2. The agreed salary is ignored: the new employee gets the budget salary
**Severity:** Critical.
**Affected:** `Contract:255-271` (salary from `resort_vacant_budget_costs`, else a reference employee in the same position), `Contract:360` (`basic_salary`), `Contract:438`, `Contract:482`; the allocation is only read by `Common::resolveTemplatePlaceholders` (14871) and `Appl:763`.
**Trigger (run):** `saveSalaryAllocation` for the applicant with `basic_salary = 1234, currency = MVR`; send a contract; the candidate accepts. The employee is created with `basic_salary = 450.00`, `basic_salary_currency = USD`, `joining_date = null`.
**Expected:** Rule 4: 1,234 MVR (converted per the app's USD rule), plus the allocation's allowances.
**Actual:** The contract document shows the allocation, the employee record carries the budget figure. Every hire starts on a salary that is not the one in the signed contract, and payroll will pay the wrong amount.
**Root cause:** `createEmployeeFromApplicant` never queries `applicant_salary_allocations`.
**Suggested fix:** Read the allocation inside `createEmployeeFromApplicant`; store `basic_salary` in USD via `DollertoMVR` (money invariant) and copy the allocation's allowances into `employees_allowance`; refuse to send a contract when no allocation exists.

---

### 4. High

#### H1. A rejected or pending out-of-budget review does not stop the hiring approval
**Severity:** High.
**Affected:** `TaCfg:656-860` (no look at `vacancies.out_of_budget_status`), `Vac:3180-3265`; `out_of_budget_status` is read nowhere else (`grep`: only `Vac` and the model).
**Trigger (run):** HOD raises 40 positions with a justification (`out_of_budget_status = Pending`); the GM calls `processOutOfBudgetReview` with `action = reject` (now `Rejected`); HR, Finance and the GM then each call `TaApprovedVcanciesNotification` and all return 200. Result: chain `3:Approved, 7:Approved, 8:ForwardedToNext`, **1 `application_links` row created**, `out_of_budget_status` still `Rejected`.
**Expected:** Rule 1.
**Actual:** The budget review is decoration; any approver can approve around it.
**Suggested fix:** In `TaApprovedVcanciesNotification` (and `TaHold`), refuse unless `out_of_budget_status` is null or `Approved`; create the link only then.

#### H2. Cancelled and other non-Active vacancies can be approved and take applications; the status can be typed in
**Severity:** High.
**Affected:** `TaCfg:668-733` (no vacancy status check), `Form:98` (`showapplicantForm` looks up the vacancy with no status filter), `Form:312-315` (only `Closed` blocks a submission), `Vac:230` and `Vac:785` (`status` validated only as `string`), `Vac:469` (`$vacancy->status = $validatedData['status']`).
**Trigger (run):** (a) a vacancy set to `Cancelled` passes HR, Finance and GM approval (200 each) and gets a link. (b) `store` with `status = Approved` and with `status = Closed` both return success and save that exact status.
**Expected:** Rule 2.
**Actual:** As above. Live data: 7 Cancelled vacancies exist; none has a link yet, but nothing prevents it.
**Suggested fix:** Validate `status` as `in:Draft,Inactive,Active` on save; set Closed/Cancelled only through their own endpoints; in approval and in `showapplicantForm`/`applicant_formStore` require `status = Active`.

#### H3. Every position in a department saves the same salary (the first budget row)
**Severity:** High.
**Affected:** `Vac:388` and `Vac:915` (`StoreManningResponseChild::where('Parent_SMRP_id', ...)->first()`, no position filter), `Vac:2220-2300` (the form's own lookup does filter by position), `Appl:3802-3830` (the salary ceiling reads `vacancies.budgeted_salary`).
**Trigger (run):** department 80, positions 150 / 152 / 149. The Add Vacancy screen (`getVacancyStatus`) shows 800 / 577.5 / 1,200; the saved vacancies all hold `budgeted_salary = 6500.00` (the first employee in that budget). All 9 Active vacancies of department 80 (resort 26, three different positions among them) hold 6,500.
**Expected:** The budgeted salary of the vacancy's own position.
**Actual:** Wrong salary on the vacancy; the "cannot exceed budgeted salary" ceiling in `saveSalaryAllocation` is therefore wrong (a 577.5 position may be offered up to 6,500).
**Suggested fix:** Filter the manning child by the employees of that position (as `getVacancyStatus` does) in `store` and `update`; recompute the existing vacancies.

#### H4. HR can set any status and skip steps
**Severity:** High.
**Affected:** `Appl:1885-2010` (`$Rank = $request->Rank` is saved as the status, line 1988 and 1993; no whitelist, no previous-status check).
**Trigger (run):** as the HR head, `ApprovedOrSortApplicantWiseStatus` with `Rank = Contract Accepted` returns success and the applicant becomes "Contract Accepted"; `Offer Letter Accepted` likewise; `Rank = Banana` saves an empty status; `Rank = Selected, interviewRound = select` moves an applicant straight from Shortlisted to Selected with no interview.
**Expected:** Rule 3.
**Actual:** A hand-set "Accepted" is indistinguishable from a real candidate reply, and the pipeline order is not enforced.
**Suggested fix:** Whitelist `Rank` to `Round, Complete, Rejected, Selected` and check the allowed transition from the current status; never let this endpoint write offer/contract statuses.

#### H5. Offers and contracts can be sent to anyone, in any order
**Severity:** High.
**Affected:** `Appl:3332-3480` (`sendOfferLetter`), `Appl:3481-3632` (`sendContract`); the only checks are resort scope and HR access; `Appl:3429` and `Appl:3581` overwrite the status with `Offer Letter Sent` / `Contract Sent`.
**Trigger (run):** a Rejected applicant: `sendContract` returns "Contract sent successfully!" and the status becomes `Contract Sent`; then `sendOfferLetter` also succeeds and the status becomes `Offer Letter Sent`.
**Expected:** Rule 3.
**Actual:** A rejected candidate receives a contract whose acceptance creates an employee.
**Suggested fix:** Require current status `Selected` for the offer and `Offer Letter Accepted` for the contract (and an allocation, rule 4); refuse otherwise with 422.

#### H6. A candidate's old reply still counts after HR has moved on
**Severity:** High.
**Affected:** `Offer:53-96` (`$offer->update(Accepted)` at 82 runs first, the applicant status is changed only `where status = 'Offer Letter Sent'` at 88), `Offer:98-142` (reject), `Invite:53-108`, `Consent`.
**Trigger (run):** offer sent, HR then sets the applicant Rejected, the candidate presses Accept: offer row `Accepted`, applicant status `Rejected`, and the candidate gets the "Your offer letter" mail.
**Expected:** Rule 7.
**Actual:** Two screens disagree and the candidate believes they were hired. (`Contract:63-95` already guards this correctly with a rollback.)
**Suggested fix:** Do the offer and invitation updates conditionally on the applicant's current status, as `Contract::accept` does, and show "no longer valid" otherwise.

#### H7. Deleting a hired applicant wipes the offer and contract records
**Severity:** High.
**Affected:** `Appl:3773-3800` (`deleteTalentPoolApplicant`: lines 3789-3791 delete statuses, interviews, `applicant_offer_contracts`, then the applicant), no hired check; stored files are not removed.
**Trigger (run):** an applicant who accepted a contract (employee created) is deleted: success, `applicant_offer_contracts` rows 0, the employee remains.
**Expected:** Rule 6.
**Actual:** The only copy of the offer/contract record is lost; the encrypted files stay in storage with no row pointing to them (also true when deleting anyone else: CV, passport, photos stay).
**Suggested fix:** Refuse when an accepted contract or employee exists; on delete, remove the stored files first (through `StorageHelper`).

#### H8. The "remove applicant" action always fails
**Severity:** High.
**Affected:** `Appl:2178-2216` (`destoryApplicant`, route `resort.ta.destoryApplicant`); lines 2192-2196 call `DB::table(...)::where(...)->delete()`.
**Trigger (run):** call the endpoint for any applicant: HTTP 500 `{"error":"Failed to Upload  data"}`, the transaction is rolled back, the applicant is still there.
**Expected:** The applicant and their related rows are removed.
**Actual:** The button cannot delete anybody (so a data-removal request cannot be met from this screen); the error text is also unrelated.
**Root cause:** `DB::table('x')::where(...)` is a static call on a query builder object (PHP error), caught by the generic handler.
**Suggested fix:** `DB::table('x')->where(...)->delete()`, add the hired check (H7) and the file deletion.

#### H9. A contract can be "Accepted" with no employee created, and the candidate is welcomed (code only)
**Severity:** High.
**Affected:** `Contract:196-209` (licence limit: logs and `return null`), `Contract:292-299` (an active employee already exists: `return null`), `Contract:104-120`.
**Trigger (code only):** the resort has reached `resorts.no_of_users`, or the applicant already has an active employee; the candidate presses Accept.
**Expected:** The failure is shown to the candidate and HR is notified (the other two refusals already do this).
**Actual:** The contract and applicant become "Accepted", the page says "Welcome aboard! You will receive your login credentials shortly", no employee is created and HR is not told. Live data: 1 accepted contract has no login.
**Suggested fix:** Throw the same `DomainException` used for the other refusals, roll back, and notify HR.

#### H10. A reporting manager from another resort is accepted and shown in the contract
**Severity:** High.
**Affected:** `Vac:234` and `Vac:789` (`reporting_to` validated only as `integer`), `Common:14825-14833` (`resolveTemplatePlaceholders` looks the manager up by `employees.id` only, no resort filter), `Contract:232` and `Contract:353` (the new employee gets `reporting_to` from the vacancy).
**Trigger (run):** `store` with `reporting_to` = an employee id of another resort: success, saved. Placeholders then print that person's name and position title into the offer letter and contract; the new employee reports to a person of another resort.
**Expected:** The reporting manager is an employee of the same resort (and of the vacancy's department chain).
**Suggested fix:** Validate `reporting_to` with `exists:employees,id` scoped to the resort; add `where employees.resort_id` in the placeholder lookup.

#### H11. The same person can apply any number of times, and a rejection is forgotten
**Severity:** High.
**Affected:** `Form:306-728` (no search for an earlier application by email or passport number).
**Trigger (live data):** one e-mail has 9 applications to vacancy 31 and 2 to vacancy 33; HR sees 9 cards.
**Expected:** Rule 8.
**Actual:** Duplicates clutter the pipeline and a rejected person can re-apply immediately; HR and the AI never see the earlier outcome.
**Suggested fix:** Before saving, look for an earlier application (same resort, same email or passport number, same vacancy) and refuse; collect earlier applications to other vacancies into the new applicant's "previous applications" list (see N1).

---

### 5. Medium

#### M1. An interview slot blocks every interviewer in the resort
**Affected:** `Appl:1437-1462`. **Trigger (run):** HR books Candidate A at 10:00 on a day; booking Candidate B at 10:00 (another interviewer) returns "Time slot 10:00 AM is already booked by Fatima Naseer for another candidate." **Expected:** Rule 10. **Cause:** the query filters by resort and date only. **Fix:** compare per interviewer and per candidate, on time ranges, not on the exact text.

#### M2. A candidate can accept without choosing a time and every offered time becomes booked
**Affected:** `Invite:81-95` (only if `selected_slot` is sent, and only if the index exists). **Trigger (run):** three offered slots, accept with no `selected_slot`: status `Slot Booked`, `ResortInterviewtime = "10:00 AM,11:00 AM,12:00 PM"`. **Expected:** one time. **Fix:** require a valid `selected_slot` when more than one slot is offered; refuse otherwise.

#### M3. Re-sending a booked interview silently resets it
**Affected:** `Appl:1508-1522` (`updateOrCreate` sets `Status = Pending Review`, a new `invitation_token`, new date/time). **Trigger (run):** a `Slot Booked` interview; calling `InterviewRequest` again for the same round: status `Pending Review`, new date, old token dead, no message to the candidate. **Expected:** Rule 10. **Fix:** refuse (or route to `RescheduleInterview` with a candidate notice) when the row is Invitation Sent or Slot Booked.

#### M4. Vacancy numbers are not checked
**Affected:** `Vac:238` and `Vac:793` (`Total_position_required` only `integer`), `Vac:230-260` (`employee_type` free text, no `in:`). **Trigger (run):** `-5` and `0` saved; `employee_type = Banana` saved. **Expected:** a whole number of at least 1 and a known employee type. **Fix:** `integer|min:1`, `in:` the known types.

#### M5. The application form does not check age or passport validity
**Affected:** `Form:322` and `Form:333` (only `date_format`). **Trigger (live data):** 31 of 46 applicants had a passport that had already expired on the day they applied (33 had less than 12 months left); 2 were under 18. **Expected:** Rule 9. **Fix:** `before_or_equal:today-18y` on `dob` and `after:today+12 months` on `passport_expiry_date` (parse the `d/m/Y` first), with clear messages.

#### M6. The minimum-wage alert uses the wrong figure and repeats
**Affected:** `Vac:494-535` and `Vac:1030-1070` (fixed `8021` MVR / `520` USD; the figure tested is `propsed_salary`; `amount_unit` is forced to `MVR` at 384/911 while the salary is the budget's USD value; `Compliance::firstOrCreate` includes `reported_on => now()` in the match, so it never matches). **Trigger (run):** `propsed_salary` is 0.00 on all 16 Active vacancies of resort 26, so each new vacancy raises "below the minimum wage"; nine saves created nine identical `Breached` rows. **Expected:** the alert concerns the salary actually offered, once. **Fix:** test the Salary Allocation (not the budget placeholder), make the amount a resort setting, and key `firstOrCreate` on resort + vacancy + type.

#### M7. The form says "Budgeted" while the save demands a justification
**Affected:** `Vac:2300` (`requestedVacancy <= vacantCount`, ignores existing vacancies) versus `Vac:182-197` (`computeAvailableSlots` subtracts them). **Trigger (run):** position 150: the form returns `status = Budgeted, availableSlots = 0`; saving the same request without a justification is refused. **Fix:** use `availableSlots` for the status.

#### M8. The applicant grids join the wrong work-experience row
**Affected:** `Appl:886` (`getApplicantWiseGridWise`) and `Appl:2769` (`getTalentPoolGridApplicant`): `leftJoin('work_experience_applicant_form as t3', 't3.id', '=', 'applicant_form_data.id')`. **Trigger (live data):** the one Talent Pool row (resort 26) shows work start/end dates from another applicant's experience (row id equals applicant id). With several resorts the other row can belong to another resort. **Fix:** join on `t3.applicant_form_id = applicant_form_data.id` and pick the latest job.

#### M9. Talent Pool shows contact details of applicants whose vacancy was removed to every scoped user
**Affected:** `Appl:2587` and `Appl:2826` (`orWhereNull('t5.dept_id')`), selecting `passport_no`, `email`, `mobile_number`, file paths (2775-2808). **Trigger (code only):** 2 live applicants have no vacancy/position; a department head's grid would list them. **Expected:** only HR/GM see applicants outside a department. **Fix:** restrict that branch to full-access users.

#### M10. The out-of-budget review has no stage ownership
**Affected:** `Vac:3197`, `Vac:3216-3240` (`whereNotNull` includes already `Approved`/`Rejected`; HR or Finance may "reject" at any stage; the GM may approve after a rejection). **Trigger (code only):** reject then approve flips the outcome; `Approved` is not terminal. **Fix:** a small state machine: Pending→Finance→GM→Approved/Rejected, each step by its own role, terminal states closed.

#### M11. A vacancy save is not in a transaction (code only)
**Affected:** `Vac:653` (a `DB::beginTransaction()` after the `return` is dead code), `Vac:1389`. If the approval-chain rows or links fail after the vacancy is saved, the vacancy stays without a chain. **Fix:** wrap `store` and `update` in `DB::transaction`.

#### M12. Applicant files are stored unencrypted, with raw storage fallbacks (code only)
**Affected:** `Common:13045-13085` (passport, CV and photos written plain under `<resort>/public/talent_acquisition/…`), `Appl:237-249` (reads with `Storage::disk`, `public_path()` and `Storage::disk('local')`). Offers and contracts are encrypted (`OC:60-86`); the passport scans are not. **Fix:** store them through the same private, encrypted path and read only through `StorageHelper`.

---

### 6. Low

#### L1. Interview date: past dates accepted, a bad format crashes
**Affected:** `Appl:1434`. A 2020 date was saved and could be accepted by the candidate; `12/05/2027` throws `InvalidFormatException` (500). **Fix:** `date_format:Y-m-d|after_or_equal:today`.

#### L2. Vacancy start date: missing or malformed crashes, past accepted
**Affected:** `Vac:291`, `Vac:443`, `Vac:959` (`Carbon::createFromFormat('d/m/Y', …)` unvalidated). **Trigger (run):** no start date, or `nonsense`, throws (500); `01/01/2020` saved. **Fix:** validate `required|date_format:d/m/Y|after_or_equal:today`.

#### L3. Offer/contract send leaves a transaction open and shows the raw error
**Affected:** `Appl:3410` and `Appl:3564` (a 422 `return` inside an open transaction), `Appl:3477` and `Appl:3629` (`$e->getMessage()` returned to the browser), mail sent before commit (an orphan encrypted file if it fails). **Fix:** roll back before returning, return a generic message.

#### L4. Consent request accepts a past date
**Affected:** `Appl:3646` (`required|date`). **Fix:** `after:today`.

#### L5. Job advertisement upload accepts SVG and any vacancy id
**Affected:** `AdCtl:117` (`svg` allowed; `vacancy_id` only `exists:vacancies,id`, not scoped to the resort). **Fix:** drop `svg` (or sanitize) and scope the id.

#### L6. The vacancy lookup by position id is not scoped
**Affected:** `Vac:1179` and `Vac:2229` (`ResortPosition::find($positionId)`) returns another resort's department id. **Fix:** add the resort filter.

#### L7. A failed file save returns no path
**Affected:** `Common:13049-13053` returns `['status' => false]` with no `path`; `Form:451-474` reads `$aws['path']` (undefined index when the resort row is missing). **Fix:** check `status` before reading `path`.

#### L8. `InterviewRequest` commits a transaction it never opened
**Affected:** `Appl:1551` (`DB::commit()`), no matching `DB::beginTransaction()` anywhere in `Appl:1377-1650` (the only one in range is at 1654, in another method). In production it does nothing, but inside any outer transaction (a test, a wrapper, a future caller) it commits that transaction early and everything written before it becomes permanent. This is how a QA test of this method left two test applicants behind (removed afterwards). **Fix:** either wrap the method body in `DB::transaction(...)` or delete the stray commit.

---

### 7. New features (decided by the product owner)

#### N1. "Previous applications" note on the applicant card
When a person applies for a new vacancy, HR sees every earlier application of that person (matched on email or passport number): vacancy and job ID, date, outcome and rejection reason. The same list is passed to the AI ranking. It disappears when the person's data is deleted (rule 5, rule 8).

#### N2. Daily applicant data removal job
A scheduled command that applies rule 5: deletes files and personal fields for non-hired applicants whose retention period or consent date has passed or who refused consent, keeps a stub, and logs how many were removed. HR gets a "data due for removal in 30 days" list beforehand.

---

## Module 9: Grievance and disciplinary

Module file: `grievance-disciplinary-audit.md`

Date: 2026-12-23. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 2 Critical, 11 High, 10 Medium, 5 Low, 6 new features.

**How findings were verified:** the real controllers were run against the local database (`newhr5656`, resort 26) with signed-in test users (HR head, F&B head, GM, a line employee on the mobile guard), inside transactions that were rolled back (mail, push, queue and outside calls faked). After the last run the counts were back to 13 grievances and 7 disciplinary cases, and `git status` shows no change under `app`, `routes`, `database`, `config`, `resources`, `tests` or `public`. Points marked **(code only)** were read but not run. **Not tested:** clicking through a browser, real file uploads and downloads, the PDF output, real mail delivery, the AI insight narration, production data.

**Short names used below** (all under `app/`)

| Short | File |
|---|---|
| `GC` | `Http/Controllers/Resorts/GrievanceAndDisciplinery/GrivanceController.php` (web grievances) |
| `DC` | `Http/Controllers/Resorts/GrievanceAndDisciplinery/DisciplinaryController.php` (web disciplinary) |
| `GA` | `Http/Controllers/Resorts/GrievanceAndDisciplinery/GrievanceAppealController.php` |
| `CC` | `Http/Controllers/Resorts/GrievanceAndDisciplinery/ConfigurationController.php` (settings) |
| `DB` | `Http/Controllers/Resorts/GrievanceAndDisciplinery/DashboardController.php` |
| `AG` | `Http/Controllers/API/GrievanceController.php` (mobile) |
| `AD` | `Http/Controllers/API/DisciplinaryController.php` (mobile) |
| `Common` | `Helpers/Common.php` |
| `Rep` | `Http/Controllers/Resorts/GrievanceReportController.php` |

---

### 1. Module overview and files audited

- **Grievances (web):** list `GC::GrivanceIndex` (42), create `GrievanceSubmiteStore` (234), case page `InvestigationReport` (329) and read-only page `Investigationinfo` (758), committee assignment, committee feedback, closing and GM decision in one method `InvestigationReportStore` (418-757), identity request `RequestIdentity` (844), witness statement request `RequestForStatement` (897), history `HistoryAndLogs` (960), delete `GrivnanceDestory` (1062), PDF (1101). Access rule helpers `Common::isGrievanceHR`, `scopeGrievancesForViewer`, `canAccessGrievance` (9863-9920); case numbers `Common::getGriveanceID` (9806).
- **Grievances (mobile):** `AG::GrievanceStore` (146), `myGrievances` (455), `grievanceDetail` (520), `respondIdentityDisclosure` (660), `witnessStatementRequest` (731), `submitWitnessStatement` (794), `InformalResolution` (298).
- **Disciplinary (web):** list `DC::DisciplinaryIndex` (67), create `StoreDisciplinary` (310), case page `DisciplineryInvestigation` (624), `InvestigationReportStore` (714), `RequestForStatement` (680), open offences panel (574), PDF (924); case numbers `Common::getDisciplinaryID` (9825); access `canAccessCase` (50).
- **Disciplinary (mobile):** `AD::disciplinaryDashboard` (28), `disciplinaryDetails` (82), `AcknowledgmentSubmit` (135), `AppealSubmit` (242), `AppealList` (313).
- **Appeals (web, grievances only):** all of `GA` (list, store, show, hearings, decide, withdraw).
- **Settings:** `CC` (categories, offences, actions, severities, code of conduct, committees, approval role, delegation rules, appeal rules, escalation, timelines, templates, key personnel, right to be accompanied, non-retaliation).
- **Dashboards and reports:** `DB` (HR, admin, HOD, XCOM dashboards, cached AI insights), `Rep` (masking confirmed in place).

**Not traced:** the Blade pages and JS (only the identity-masking blocks and appeal pages were read), PDF templates, `CC` letter/email template bodies and code-of-conduct import, the AI insight narration call, `Rep` computations beyond access and masking, the mobile app.

**Already known, not repeated:** resort 26's stored key-personnel list holds employees of another resort (`docs/master-remaining-issues.md` section 3.1, a data clean-up). Identity masking on the grievance list, case pages, history and reports was checked and works (`GC:104-125`, investigation views, `Rep:161-205`). Resort scoping on all case lookups, the grievance access scope (HR, GM when escalated, committee members) and the disciplinary creator rule were confirmed in place.

---

### 2. Clarified business rules (decided by the product owner)

1. **HR closes cases.** A grievance and a disciplinary case can be marked Resolved only by HR (and master admin). The committee investigates and recommends.
2. **Closed means locked.** A Resolved case cannot be edited, re-assigned, have findings or statements added. Only HR can press **Reopen**, must give a written reason, and the reopen is logged with name and date.
3. **Conflict of interest.** Nobody can raise a disciplinary case against themselves. The accused and the complainant can never be on that case's committee or open its investigation. A case against the HR head goes to the GM; a case against the GM goes to the master admin.
4. **The employee is always told.** A disciplinary case raised by a department head waits for **HR confirmation**. When it is confirmed (and approved, rule 7) the employee always gets an app alert and an email with the details and their right to respond. If the email cannot be sent, HR sees a warning and the app alert still goes.
5. **Appeals are on hold.** The product owner is parking the appeal feature for now; no new appeal rules are decided. Only the confidentiality leak in the appeals screens (C1) must be closed (or the screens switched off) because it is live today.
6. **Overdue cases.** The resolution days in Settings (High 7 / Medium 14 / Low 28) set the due date. On the due date HR gets a reminder; when the category's **escalate after N days** passes, the GM is told and the case shows as Overdue on the dashboard.
7. **Every disciplinary action needs the approver.** Even a verbal warning waits for the approver set in Settings (Approval role) before the employee is told and the action counts. Order: department head raises, HR confirms, approver approves, employee told.
8. **Witness statements are locked once submitted.** A submitted statement cannot be changed or reset; HR can ask for a clarification, saved as a new dated entry. Disciplinary witnesses get the same mobile statement screen as grievance witnesses. No statements after the case is closed.
9. **Never delete cases; retire settings.** A filed case can never be deleted (it can be closed or rejected and stays as the record). A category, offence, action, severity or committee in use cannot be deleted, only switched off for new cases. Case numbers are per resort and never reused.
10. **Anonymous means anonymous.** An anonymous grievance stores nothing that links it to a person; the filer gets a case code to check status; no replies or notifications are sent to them. A **confidential** grievance is unchanged: the link is kept but masked, and the key personnel can ask the employee to disclose (mobile approval).
11. **A witness is optional** on mobile and web.

---

### 3. Critical

#### C1. A confidential complainant's name is shown on the Appeals list and Appeal page
**Severity:** Critical.
**Affected:** `GA:74-78` (list `Submitter` column), `GA:165-185` and `resources/views/resorts/GrievanceAndDisciplinery/appeals/show.blade.php:14-15, 58` (page prints the submitter), `GA:38-47` (`visibleAppealsQuery`).
**Trigger (run):** grievance GR-9999 with `Grivance_Submission_Type = Yes` (confidential) filed by employee 174, assigned to committee 16; appeal APL-00002 filed by 174. The grievance list shows that case's name as "Confidential" to the HR head. The Appeals list (`GA::list` ajax) returns `Submitter = "Dmitri Petrov"` to the HR head **and** to the F&B head (a committee member), and `GA::show` renders the name for both.
**Expected:** The appeal shows the same masking as its grievance (rule 5, leak only).
**Actual:** The appeal reveals exactly what the confidential flag promises to hide, to every committee member and to HR, with no disclosure approval.
**Root cause:** `GA` resolves `submitter.resortAdmin` and prints it without `Common::canViewGrievanceIdentity`.
**Suggested fix:** Mask the submitter (and any grievance employee) in `list`, `show` and the notifications unless `canViewGrievanceIdentity` is true; or switch the Appeals screens off until the feature is picked up again.

#### C2. Deleting the newest grievance stops everyone, in every resort, from filing a new one
**Severity:** Critical.
**Affected:** `Common:9806-9822` (`getGriveanceID`: takes the highest non-deleted row, adds 1), `Models/GrivanceSubmissionModel.php:12` (`SoftDeletes`), `database/migrations/2025_02_25_115253_create_grivance_submission_models_table.php:20` (`Grivance_id` unique), `GC:270-271` and `AG:201-202` (callers), `GC:1062-1099` (delete).
**Trigger (run):** file GR-0015, delete it (HR delete returns success), file again: `UniqueConstraintViolationException: Duplicate entry 'GR-0015'`. Every following attempt computes GR-0015 again and fails. The sequence is one global counter across all resorts, so one resort deleting the latest case blocks all resorts; the mobile app returns "Server error".
**Expected:** Rules 9: cases cannot be deleted; numbers are per resort and never reused.
**Actual:** Nobody can file a grievance until the deleted row is removed from the database by hand.
**Root cause:** the next number is derived from a visible row only, while the unique index also covers soft-deleted rows. Two simultaneous filings also compute the same number (no lock). `getDisciplinaryID` (9825-9840) has the same shape.
**Suggested fix:** Number per resort from a counter table (or `withTrashed()->max`) inside a transaction with a lock; remove the delete (rule 9), or soft-delete only untouched cases and keep their numbers.

---

### 4. High

#### H1. The HR head's disciplinary list is almost empty
**Severity:** High.
**Affected:** `DC:94-123` (rank 1/2 users take the "HOD/EXCOM" branch: only cases they created or sit on a committee for), versus `DC:50-65` (`canAccessCase` lets HR open any case) and `GC:60-62` (the grievance list promotes the HR-department head to HR; the disciplinary list does not).
**Trigger (run):** resort 26 has 7 existing cases plus 3 new ones; the HR head (rank 2, HR department) sees 1 (the one he created), the GM sees all 10. None of the 7 existing cases appears for him.
**Expected:** HR sees every open case in the resort.
**Root cause:** the rank-based branch runs before any HR check. Rank-3 HR staff are fine; the HR head is the person most likely to need the list.
**Suggested fix:** Apply the same promotion as `GC:60-62` (or call `Common::isDisciplinaryHR`) before choosing the branch.

#### H2. A case saved with no category breaks the Disciplinary list for everyone
**Severity:** High.
**Affected:** `DC:356-377, 395` (no required check on category, offence, action, severity or priority), `DC:426-442` (case saved), `DC:512-514` (then `$Category->DisciplinaryCategoryName` on null), `DC:170-178` (list reads `category->...` and `Offence->...` without null checks).
**Trigger (run):** `StoreDisciplinary` as HR with an employee and action but no category/offence: HTTP 500 (`Attempt to read property "DisciplinaryCategoryName" on null`) **after** the case row was saved. The GM and HR lists then return `error: Attempt to read property "DisciplinaryCategoryName" on null` and no rows (before: GM saw 10).
**Expected:** Validation errors before saving; the list never fails because of one row.
**Root cause:** no validation, no transaction, and the list code trusts relations.
**Suggested fix:** Validate required fields (category, offence, action, severity, priority); wrap the save in `DB::transaction`; use `optional()` in the list. Clean up existing rows with no category.

#### H3. Settings in use can be deleted, which breaks the lists and orphans live cases
**Severity:** High.
**Affected:** `CC:341` (`DisciplineryCategoryDestory`), `CC:514` (`OffensesDestory`), `CC:670` (`ActionDestory`), `CC:2197` (`GrievanceCategoryDestory`), `CC:2373` (`GrievanceSubCategoryDestory`), `CC:1584` (`DisciplinaryCommitteesDestory`), `CC:3659` (`GrivevanceCommitteesDestory`). Only `SeverityDestory` (`CC:828-840`) checks for use.
**Trigger (run):** delete disciplinary category 21 (used by 4 cases): success; the GM's disciplinary list then returns the same null-relation error as H2. Delete grievance committee 16 (one live case assigned): success; the case still points at committee 16, the committee's 2 member rows are gone, so no committee member can see the case any more. The other deletes **(code only)**: same shape.
**Expected:** Rule 9: in-use settings cannot be deleted, only retired.
**Suggested fix:** Count usage before deleting and return 422 with the number of cases; add an "inactive" flag hidden from new-case forms.

#### H4. Any committee member, of any rank, can close a grievance alone
**Severity:** High.
**Affected:** `GC:598-627` (`outcome_type = Resolved` sets status resolved, signs it and notifies the grievant), gate at `GC:433-439` (only "can see the case"), versus `DC:747-754` (disciplinary: HR only).
**Trigger (run):** the F&B head (not HR), member of committee 16, sets `outcome_type = Resolved` on GR-0014: success, status `resolved`, `outcome_type Resolved`.
**Expected:** Rule 1: HR only.
**Suggested fix:** Require `Common::isGrievanceHR()` for the Resolved and DeliverToHr outcomes, as the disciplinary side does.

#### H5. A closed case can be edited, re-assigned and its status blanked
**Severity:** High.
**Affected:** `GC:441-499` (assign: no status check, creates a row at 473, sets `status = in_review` at 474), `GC:500-711` (edit: no closed check; `status` taken straight from the request at 631), `DC:714-922` (disciplinary: no closed check).
**Trigger (run):** (a) after Resolved, a committee member posts again with `STATUS = banana`: success and `grievance.status` is now blank (the case drops out of the "resolved" history and the open list rules). (b) HR assigns a committee again to the Resolved grievance: success, status goes back to `in_review`, the signed resolution stays. (c) disciplinary case Resolved, HR posts another investigation entry: success.
**Expected:** Rule 2.
**Suggested fix:** Reject every write when `status = resolved` except an explicit Reopen action (reason required, logged); validate `STATUS` as `in:pending,in_review,resolved,rejected`.

#### H6. No conflict-of-interest checks
**Severity:** High.
**Affected:** `DC:334-345` (department head may file against anyone of the same department, including himself; HR may file against anyone, including the GM), `DC:401-403` and `DC:59-63` (the committee is not checked against the accused), `GC:412-414` and `GC:505-512` (committee membership alone gives access).
**Trigger (run):** the F&B head files a case against himself: success. The HR head files a case against the GM: success. HR puts the accused (174) on the committee: success; the accused opens his own case page and posts investigation findings ("no case"): success.
**Expected:** Rule 3.
**Suggested fix:** Refuse self-cases; refuse a committee that contains the accused or complainant; hide and block the case page for them; route cases against the HR head or GM as the rule says. For grievances, block the complainant and anyone named in the case from its committee **(code only)**.

#### H7. The accused employee is not reliably told about a disciplinary case
**Severity:** High.
**Affected:** `DC:520-563` (email only, and only when a template exists for the action and the employee has an email), no in-app or push notification to the accused anywhere in `DC:310-571`, no HR confirmation step (`DC:439-441` starts the case as `In_Review`, `Assigned = Yes`).
**Trigger (run):** the case raised by the F&B head returned `warning: Saved, but no email template is configured for this action. The employee was not notified by email.` and nothing else is sent; the employee finds out only if he opens the mobile list.
**Expected:** Rule 4.
**Suggested fix:** Create cases as "Awaiting HR confirmation"; on confirmation send an app alert (`Common::notifyEmployees`) plus the email; surface a template-missing warning to HR.

#### H8. A disciplinary action takes effect with no approval; the approval setting is never read
**Severity:** High.
**Affected:** `CC:1130-1154` (`DiscriplineryApprovalRole` saves the approver); `DisciplinaryApprovalRoles` is not read by any code outside `CC` (grep over `app`, `routes`, `resources/views`).
**Trigger (run):** a department head files "Written Warning" (action 6): it is live immediately. The same applies to Final Warning or Termination actions chosen from the action list.
**Expected:** Rule 7.
**Suggested fix:** Add a pending-approval state read from `disciplinary_approval_roles`; show it to the approver; notify the employee only after approval.

#### H9. Overdue and escalation never fire
**Severity:** High.
**Affected:** `CC:3186` (`GrivanceResoultionTimeLineStore`, used only to draw dashboard bars: `DB:685-696`), `CC:3219` (`GrivanceEscaltionStore`: the model `GrivanceEscaltionModel` is not read anywhere else), `app/Console` has no grievance or disciplinary command.
**Trigger:** a High-priority grievance sits 20 days: no reminder, no escalation, no Overdue badge outside the dashboard bar. The dashboard's "Expired Offense" tile counts every open case older than 30 days (`DB:78-98`), not the configured days.
**Expected:** Rule 6.
**Suggested fix:** Daily command: remind HR on the due date, escalate to the GM after the category's N days, mark Overdue; make the dashboard tile read the same dates.

#### H10. Witness statements can be rewritten, reset, and disciplinary witnesses cannot give one
**Severity:** High.
**Affected:** `AG:843-846` (`submitWitnessStatement` overwrites with no check of status or closed case), `GC:914` (`RequestForStatement` sets every witness back to `Requested`, including those who already submitted), `DC:698` (same for disciplinary), `Models/DisciplinaryWitness.php:13` has a `Statement` column but nothing writes it (grep: only `DC:497` and `DC:698-699` touch the model).
**Trigger (run):** witness status `Submitted`, case `resolved`: the mobile call succeeds and the statement now reads "CHANGED later"; `RequestForStatement` flips the same witness to `Requested` (text kept, status regressed). For a disciplinary case the witness gets a bell message "Please give your statement" but there is no screen or endpoint to answer.
**Expected:** Rule 8.
**Suggested fix:** Refuse a second submit and any submit on a closed case; store clarifications as new rows; only request witnesses who have not submitted; add the mobile statement flow for disciplinary cases.

#### H11. "Anonymous" grievances are stored with the person's identity
**Severity:** High.
**Affected:** `AG:209` (`Employee_id` = the filer), `GrivanceSubmissionModel.php` boot hook sets `created_by` (run: `created_by = 245`), `AG:228-244` (attachments go into the filer's own employee folder through `AWSEmployeeFileUpload($..., $Emp_id, 'GrivanceAttachments')`), `AG:455-470` (`my-grievances` finds cases by `created_by`).
**Trigger (run):** a mobile confidential filing stored `Employee_id = 174`, `created_by = 245`; the anonymous path (`Anonymous = option2`) runs the same code with only the type changed. Files appear under that employee in File Management **(code only)**.
**Expected:** Rule 10.
**Suggested fix:** For anonymous filings store no employee/admin id and no per-employee file folder; return a case code and a status-check endpoint; keep the masked link only for confidential filings.

---

### 5. Medium

#### M1. Assigning a committee again creates a second investigation record
**Affected:** `GC:473-474` (always creates), `GC:506` and `GC:412-414` (reads the first record only). **Trigger (run):** assign 16, then 17: two `grivance_investigation_models` rows (a third after re-assigning when Resolved); the case now says committee 17 but the edit check still tests committee 16, so committee 17's members see the case and are refused the edit. **Fix:** one investigation row per case; update its committee, only before closing.

#### M2. Web grievance form: no validation, other-resort category accepted, files unrestricted, not transactional
**Affected:** `GC:234-328`. **Trigger (run):** `Grivance_Cat_id = 1` (another resort's) saved as GR-0015 with `cat=1`. No required fields, `date` and file types unchecked (`GC:288-299`: any file type, any size, names joined with commas), case row, files and witnesses are separate writes. **Fix:** validate ids with resort-scoped `exists`, required fields, mimes and size; one transaction.

#### M3. Anyone with the page can file a grievance in another employee's name
**Affected:** `GC:240-243, 274` (`Employee_id` is any employee of the resort), versus `AG:209` (always the caller). **Trigger (run):** HR files a confidential grievance with `Employee_id = 174`; the system then notifies 174 "Your grievance has been resolved" and masks him as the complainant. Only `created_by` shows the real author. **Fix:** record "filed on behalf of" explicitly and notify the employee when it happens, or restrict web filing to HR with a visible reason.

#### M4. Disciplinary save and investigation save: no validation, no transaction, partial writes
**Affected:** `DC:310-571` (create), `DC:714-922` (investigation): `DC:907-908` opens and commits an empty transaction after all the writes. **Trigger (run):** missing `priority_level`: raw SQL error `Column 'Priority' cannot be null`; missing `resolution_date`: `Column 'resolution_date' cannot be null`; findings missing: `foreach() argument must be of type array|object, null given` **after** the parent row (rows 3 to 4) and the status change were saved. **Fix:** validate every input, wrap in `DB::transaction`, check arrays before looping.

#### M5. GM decision on a grievance: free text, and an error returns a blank page
**Affected:** `GC:712-756` (`Gm_Decision`, `Rejection_reason`, `Gm_Resoan` saved unvalidated; the `catch` at 748-755 logs and returns nothing). **Trigger (code only):** any exception returns an empty 200 response; the decision text is anything. **Fix:** validate `Gm_Decision in:Approved,Rejected,...`, return a 500 JSON in the catch.

#### M6. "Active offences" ignores validity dates; "Expired Offense" means something else
**Affected:** `DC:574-586` (panel lists only `In_Review`/`Acknowledged` cases, titled "Action valid until"), `DB:78-98` (tile = open for over 30 days). **Trigger (code only):** a Resolved warning valid until next year is not shown when a repeat case is raised, so progressive discipline cannot see it; the tile counts slow cases, not expired sanctions. **Fix:** list resolved cases whose `Expiry_date` is in the future as active, and compute the tile from `Expiry_date`.

#### M7. Mobile disciplinary details return the whole case record and unsigned file links
**Affected:** `AD:58-70, 121-123` (full model: committee id, `created_by`, `SendtoHr`, internal flags), `AD:116-119` (`URL::asset($Path . '/' . $Attachements)`: a public-style link to files saved through `StorageHelper::put` at `DC:459`, so on the Wasabi disk the link does not open; several attachments are joined into one path). **Fix:** return a chosen field list and signed `StorageHelper::temporaryUrl` links per file (invariant 2).

#### M8. Several settings screens do nothing
**Affected:** `DisciplinaryDelegationRule` (`CC:1688`), `GrievanceDelegationRuleModel` (`CC:2667`), both "Right to be accompanied" (`CC:2045, 2886`), `InvestingHearingTempleteModel` (`CC:1624`), `GrievanceAppealDeadlineModel`/`DisciplinaryAppealModel` (appeals parked). **Trigger (grep, `app` + `routes` + `resources/views`):** no code outside `CC` and the settings page reads them. HR configures routing rules and templates that never apply. **Fix:** wire them or hide them (rules 6-7 cover the two that matter most).

#### M9. Appeals workflow gaps (parked by decision)
**Affected:** `GA:101-163, 234-263, 265-297, 362-373`. **Trigger (run):** an appeal on a still-Pending grievance is accepted; a second appeal after a rejection is accepted (APL-00003); `decide` with `Overturned` + final status `Rejected` is accepted and the grievance stays `pending`; hearing status edits are accepted on a closed appeal; the filing notice reaches only the rank-3 HR staff and the GM (bell recipients `[187]`), never the HR head (179). **Note:** the feature is on hold (rule 5); keep for when it is picked up.

#### M10. Resolved disciplinary cases cannot be opened anywhere in the module
**Affected:** `DC:111, 117, 130` (list hides resolved), `DC:642` (case page needs `In_Review` or `Acknowledged`), `GC:960` (the "History and Logs" route under Disciplinary lists resolved grievances only). **Trigger (code only):** after a case is closed its record is reachable only by guessing the PDF URL or through reports. **Fix:** add a Resolved filter/tab and allow the read-only page for closed cases.

---

### 6. Low

#### L1. Mobile requires a witness
**Affected:** `AG:159` (`witness_id` required). An employee with no witness cannot file (HTTP 400). Rule 11. **Fix:** make it `nullable|array`.

#### L2. Mobile case lookups return 500 instead of 404
**Affected:** `AD:92-106` (null model, then `->GetEmployee` on null). Another employee's case id returns `{"error":"Failed to fetch disciplinary dashboard"}` (run). **Fix:** return a 404 JSON when the case is not found.

#### L3. Delete button on the Disciplinary list does nothing
**Affected:** `DC:161-163` renders `delete-row-btn`; there is no route or handler. **Fix:** remove it (rule 9).

#### L4. Disciplinary statement requests have no push notification
**Affected:** `DC:700-706` (bell only), versus `GC:928-940` (bell and push). **Fix:** send the same push (and tie it to the new statement screen).

#### L5. List responses include every column of every case
**Affected:** `DC:149`, `GC:127` (the disciplinary table is built from whole models; the run returned `Incident_description`, `Acknowledgment_description`, `Appeal_description` and ids for each row). Only people who may see the case receive them, but the browser gets more than the table shows. **Fix:** map to the displayed fields.

---

### 7. New features (decided by the product owner)

#### N1. Reopen a closed case with a reason
A **Reopen** action for HR with a required reason; logged (who, when, why); the only way a Resolved case changes (rule 2).

#### N2. HR confirmation and employee notice for disciplinary cases
A new state "Awaiting HR confirmation"; on confirmation (and approval, N4) the employee gets an app alert and an email (rule 4).

#### N3. Overdue reminders and escalation
Daily job: due-date reminder to HR, escalation to the GM after N days, Overdue badge and dashboard tile from the same dates (rule 6).

#### N4. Approver sign-off on every disciplinary action
Read the configured approval role; pending-approval screen; employee told only after approval (rule 7).

#### N5. Witness statement locking and the disciplinary mobile statement screen
Locked submissions, clarification entries, the same mobile flow for disciplinary witnesses (rule 8).

#### N6. Truly anonymous filing with a case code
No person link stored; a code and status check; confidential cases stay masked-and-linked (rule 10).

---

## Module 10: File management

Module file: `file-management-audit.md`

Date: 2026-12-23. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 2 Critical, 8 High, 10 Medium, 7 Low, 6 new features.

**How findings were verified:** the real controllers were run against the local database (`newhr5656`, resort 26) as the HR head (admin 250), the F&B head (248), a line employee (245) and, for the mobile endpoints, the `api` guard. Every write ran inside a transaction that was rolled back, and the storage disk was swapped for a throw-away local folder, so nothing reached the real Wasabi bucket and nothing was left behind (resort 26 afterwards: 106 files, 94 folders, 117 audit rows, 7 shares, as before; `git status` shows no change under `app`, `routes`, `database`, `config`, `resources`, `tests` or `public`). Points marked **(code only)** were read but not run. **Not tested:** browser clicking and the Blade/JS screens, real Wasabi behaviour (presigned links, response headers), PDF and Excel export of the reports, the AI insight text, the hourly cleanup command (read only: it is scheduled in `app/Console/Kernel.php:69` and clears `temp/` copies older than one hour), Wisdom AI policy indexing (`PolicyLibrary`), production data.

**Short names used below** (all under `app/`)

| Short | File |
|---|---|
| `FM` | `Http/Controllers/Resorts/FileManagment/FileManageController.php` (folders, files, search, audit, versions) |
| `FS` | `Http/Controllers/Resorts/FileManagment/FileShareController.php` |
| `FP` | `Http/Controllers/Resorts/FileManagment/FilePermissionController.php` |
| `DBd` | `Http/Controllers/Resorts/FileManagment/DashboardController.php` |
| `AP` | `Http/Controllers/API/FileManagementController.php` (mobile) |
| `RC` | `Http/Controllers/Resorts/FileManagementReportController.php` |
| `Common` | `Helpers/Common.php` |

---

### 1. Module overview and files audited

- **Employee documents** (`Employees.Documents` page): every employee owns a root folder named after their `Emp_id` (Folder_Type `categorized`); the owner, and the "privileged" group, work inside it. Create folder `FM::CreateEmployeeFolder` (1820), upload `FM::StoreFolderFiles` (358), list `FM::GetFolderFiles` (649) and `ShowthefolderWiseData` (1319), rename `RenameFile` (875), delete `DeleteFile` (981), move `MoveFolder` (2070) / `moveFolderWithContents` (2211), search `AdvanceSearch` (2318), public link `ShareFile` (1041).
- **Admin documents** (`Categories.Documents` page, Folder_Type `uncategorized`): `FM::CreateFolder` (42), `UnCategoriesDocuments` (232), per-department/position grid `FP` (index 29, GetPermissionfile 54, StoreFilePermission 118, SearchPermissionfile 185).
- **Sharing:** `FS::store` (42), `destroy` (224), `index` (276), `received` (347), `ownsShareable` (557); recipients resolved by `visibleSharedFolderIdsFor` (514).
- **Access rules:** `Common::isFileManagementPrivileged` (5295), `Common::isHR` (5154), `Common::FilePermissions` (10418), `Common::canAccessFile` (~5310); in `FM`: `visibleFolderIdsForCurrentUser` (1102), `canManageFile` (1155), `canManageFolder` (1175), `folderEditGuard` (1205), `policyFolderGuard` (1259), `userHasReceivedShareForFile` (1272).
- **Audit and versions:** `FM::AuditlogStore` (2504), `AuditLogsList` (2520), `FileVersionList` (2582), `CreateFileVersion` (2669); dashboard copies in `DBd` (211, 271); model `Models/AuditLogs.php`, `Models/FileVersion.php`.
- **Mobile (employee drive):** `AP::myFolder` (257), `sharedWithMe` (276), `folderContents` (321), `createFolder` (362), `upload` (421), `rename` (514), `deleteFile` (604), `downloadFile` (670).
- **Shared storage function** used by every module: `Common::AWSEmployeeFileUpload` (11073), `Common::GetAWSFile`; `Helpers/StorageHelper.php`.
- **Reports:** all of `RC` (10 File Management reports).
- **Dashboards:** `DBd::Admin_Dashobard` (35) and `HR_Dashobard` (81).

**Not traced:** the Blade pages and JavaScript (`resources/views/resorts/FileManagment/**`), `Common::GetAWSFile` internals beyond the temp-copy line, `PolicyLibrary` sync, the 63 module call sites of `AWSEmployeeFileUpload` beyond which ones skip encryption, the employee-detail "File Management" tab.

**Already known and in place (checked, not repeated):** resort scoping on every id lookup; the earlier access hardening (FM-01 to FM-04, R11-M1/M2/L3, W2-1/W2-5/W2-A): per-file `FilePermissions` gate on view/rename/delete/move/share, Company Policies folders HR-only, employee root folders cannot be renamed, file-type allowlist (`Common::UPLOAD_EXTENSIONS`), `<`/`>` refused in names, files AES-256-CBC encrypted by `StoreFolderFiles`, hourly cleanup of decrypted temp copies, public share link HR-only, audit and version pages HR-only.

---

### 2. Clarified business rules (decided by the product owner)

1. **Who sees every employee's folder:** only the HR department's HOD and EXCOM (and master admin). Not the GM, not ordinary HR officers (rank 3), not anyone holding a designated HR position. Everyone else sees only their own folders and what is shared with them.
2. **Colleagues see nothing that is not theirs.** Sub-folder names and sizes of another person's folders are hidden. System folders (grievance, incident, chat, request and maintenance attachments, employee documents) are visible only to the HR head.
3. **Sharing a folder** gives the recipient read-only view and download of everything inside it and all its sub-folders, on web and mobile; no change, rename, delete or re-share. Revoking the share ends access at once.
4. **Employees may rename or delete only files they uploaded themselves**, and only outside system folders. Files added by HR or by the system (contracts, letters, grievance and incident attachments) are locked for the employee.
5. **Delete = recycle bin for 30 days** (HR head can restore), then removed. The audit log keeps every upload, download, rename and delete permanently, with the file name, who and when, even after the file is gone.
6. **Downloads are logged by the server**, on web and mobile (not by anything the browser sends). Plain viewing is not logged. Note for the developer: the web viewer and the download button use the same temporary file link, so log at the point where the server issues a file link for download; if the viewer cannot be told apart, tell the product owner before logging both.
7. **Same-name upload in an admin folder is a new version of one file.** The folder shows one file (the newest); older versions sit in its version history, kept permanently, and the HR head can open or restore one. Shares and permissions follow the newest version; a rename applies to the file.
8. **Admin (uncategorized) area:** only the HR head (and master admin) may create folders, upload and set which departments/positions may read admin files. The File Permission screen is re-enabled for them.
9. **Uploads:** 20 MB maximum on web and mobile, no empty (0-byte) files, every upload from every screen encrypted; a one-time job encrypts the older unencrypted files.
10. **Shares and exits:** the HR head can list and revoke every share. When an employee exits, their shares end automatically and nothing can be shared with an exited employee. The exited employee's folder stays read-only for the HR head for **7 years after the last working day**; after that it is listed for HR review and nothing is erased automatically.
11. **Folders:** a folder name must be unique only within its own parent. The HR head can delete an empty folder (never an employee root folder or a Company Policies folder). Moving a folder takes everything inside it along.

---

### 3. Critical

#### C1. Any colleague can see another employee's grievance and incident folders
**Severity:** Critical.
**Affected:** `FM:684-716` (`GetFolderFiles` lists every sub-folder of any folder in the resort, no access check), `FM:1331-1364` (`ShowthefolderWiseData`, same), `FM:2339-2375` (`AdvanceSearch`, same); written by `Common:11137-11160` (`AWSEmployeeFileUpload` auto-creates sub-folders `GrivanceAttachments`, `IncidentAttatchements`, `RequestAttachments`, `MaintanceRequest`, `EmployeesChatAttachments`, `EmployeesDocument` under the person's root).
**Trigger (run):** employee DR-4 has a `GrivanceAttachments` and an `IncidentAttatchements` folder. The line employee Commis (DR-5, not HR, not DR-4's manager) calls `GetFolderFiles` with DR-4's root `Folder_unique_id` and `flag=categorized` and gets back `["IncidentAttatchements","GrivanceAttachments"]`. The same call on the F&B head's root returned `["IncidentAttatchements"]`. Each folder row also carries the total size of its files. Commis cannot open the files, but the folder names alone show who filed a grievance or was in an incident.
**Expected:** Rule 2: a person sees only their own folders and what is shared with them; system folders only the HR head.
**Actual:** Folder names and sizes of every employee's tree are visible to anyone who has the Employees Documents page tick. For confidential and anonymous grievances this identifies the complainant (see Grievance and disciplinary, N6/H11).
**Root cause:** `visibleFolderIdsForCurrentUser()` (`FM:1102`) is applied only to the sidebar root list (`GetFolder`, `FolderList`, `EmployeesFolderMangement`). The per-folder endpoints filter the files (`Common::FilePermissions`) but never check whether the caller may see the folder itself or its children.
**Suggested fix:** One helper `canSeeFolder($folder)` (own tree, or inside a shared folder, or HR head) used by `GetFolderFiles`, `ShowthefolderWiseData`, `AdvanceSearch`, `StoreFolderFiles` and the breadcrumb loop; filter `is_system_generated` folders out for everyone except the HR head; return 404 for folders the caller cannot see.

#### C2. An employee can erase or rename the documents HR and the system put in their folder
**Severity:** Critical.
**Affected:** `AP:604-664` (`deleteFile`), `AP:514-578` (`rename`), `AP:170-173` (`isOwnSubtree`: root or a folder directly under it), `AP:628` and `AP:563` (the only checks); the file's uploader is stored in `child_file_management.File_Upload_By` (`Models/ChildFileManagement.php` boot) but never read here.
**Trigger (run):** HR uploads `Signed Contract.pdf` into Commis's root. Over the mobile API (`api` guard) Commis calls `rename` (`type=file`, `new_name=lol.pdf`): success. Then `deleteFile`: success; the database row is gone and the blob is gone from storage (`StorageHelper::disk()->delete`). The same works for any file directly in the root or in a folder directly under it, including files in the hidden system folders (`GrivanceAttachments`, `IncidentAttatchements`) if the employee has the `unique_id`.
**Expected:** Rule 4: only what the employee uploaded; HR and system files locked.
**Actual:** A person can destroy their own contract, warning letter or grievance evidence. HR gets a notification afterwards (`AP:645-656`) but the file is irrecoverable (see H1, N1).
**Root cause:** ownership is "is the parent folder in my tree", not "did I upload this file".
**Suggested fix:** refuse rename/delete unless `file.File_Upload_By` equals the caller **and** the parent folder is not `is_system_generated`; return 403 with a clear message; apply the same rule to the web path for non-HR owners (`FM::canManageFile` lets any owner delete HR files in their own folder).

---

### 4. High

#### H1. Deleting a file removes its audit history and the file itself, permanently
**Severity:** High.
**Affected:** `FM:1000-1010` and `AP:633-658` (hard delete of the blob and the row), `database/migrations/2026_05_12_140000_relax_audit_logs_file_fk.php` (`audit_logs.file_id` is `ON DELETE SET NULL`), `FM:2527` and `DBd:~215` (the audit page does an inner `join child_file_management`).
**Trigger (run):** HR audit page showed 112 rows; HR deletes one file; the page shows 110 (all of that file's rows vanished, including its Create row). In local data all 9 "Delete" rows of resort 26 are already invisible (`audit_logs` rows with no file: 9 of 117).
**Expected:** Rule 5.
**Actual:** The very events an audit log exists for (who deleted what) disappear from the page, and the file cannot be restored. A row whose `file_id` is NULL carries only a path.
**Root cause:** the audit table keeps no file name and depends on the live file row.
**Suggested fix:** store `file_name`, `folder_name`, `actor_name` in `audit_logs` at write time; left-join in the list; soft-delete files (`deleted_at`) with a 30-day purge job; list deleted files for HR with a Restore action.

#### H2. The download log can be forged, is web-only and crashes on a bad id
**Severity:** High.
**Affected:** `FM:2504-2517` (`AuditlogStore`: no permission check, trusts the posted id), `resources/views/resorts/FileManagment/FolderMangement/UnCategoriesDocuments.blade.php:719` and `EmployeeDocuments.blade.php:1303` (the page script posts the entry), `AP:670-706` (mobile `downloadFile` writes nothing), `FM:1319-1723` (viewing writes nothing).
**Trigger (run):** the F&B head uploads a file; Commis, who gets "no permission" opening it, posts `AuditlogStore` with that file's `unique_id` and a `Download` row is created for Commis (`audit rows added: 1`, `created_by 245`). Posting an unknown id returns an exception (`Attempt to read property "id" on null`). Resort 26 has 1 Download row in 117.
**Expected:** Rule 6.
**Actual:** Anyone can plant a false "downloaded by me" entry; real web downloads are logged only if the browser happens to post; mobile downloads are never logged.
**Root cause:** the log is written by an endpoint the page calls, not by the code that issues the file link.
**Suggested fix:** write the `Download` row inside the code that hands out the link (`ShowthefolderWiseData`/download branch, `ShareFile`, `AP::downloadFile`), after the permission check; delete the public `AuditlogStore` route.

#### H3. A shared folder cannot be opened on the web portal
**Severity:** High.
**Affected:** `FM:1536-1547` (`ShowthefolderWiseData` allows a file only through `FilePermissions` or a **file-level** share, `userHasReceivedShareForFile` `FM:1272-1317` ignores folder shares), `FM:723-725` (`GetFolderFiles` treats only the exact shared folder id as granted), `Common::canAccessFile` (~5310, same gap), `FM:1056` (`ShareFile`).
**Trigger (run):** the F&B head shares sub-folder "ZZ Docs" (containing `in-sub.pdf` and a sub-folder "ZZ Deep" with `deep.pdf`) with Commis (`scope_type=employees`). Commis on the web: lists "ZZ Docs" and sees `in-sub.pdf`; opening it returns 403 "You do not have permission to view this file."; listing "ZZ Deep" returns an empty list. On mobile the same Commis downloads `in-sub.pdf` and opens "ZZ Deep" with `deep.pdf`.
**Expected:** Rule 3: view everything inside, read-only, on web and mobile.
**Actual:** The web portal shows files it then refuses to open; sub-folders look empty; mobile works, so the two front doors disagree.
**Root cause:** web checks per file; mobile (`AP::folderAccessible` `AP:155`) walks the folder chain up to a shared folder. The web code has no equivalent walk.
**Suggested fix:** one `Common::canAccessFile` used by every path that walks `UnderON` up to an own root or a shared folder (like `AP::folderAccessible`); use it in `GetFolderFiles`, `ShowthefolderWiseData`, `ShareFile` (view only), `AdvanceSearch`.

#### H4. Moving a folder pulls its sub-folders out of it
**Severity:** High.
**Affected:** `FM:2281-2283` (`moveFolderWithContents`: `where UnderON = $folder->id` is updated to `$parent->id`), `FM:2248-2249` (storage path built as `{resort}/public/{parent}/{folder}/` without the `categorized`/`uncategorized` segment, so `allFiles()` finds nothing), `FM:2244-2246` (a folder with `UnderON = 0` cannot be moved at all).
**Trigger (run):** HOD root has "ZZ A" with child "ZZ Child" (contains `kid.pdf`) and a sibling "ZZ B". Move "ZZ A" into "ZZ B". Result: "ZZ A".UnderON = B (correct) but "ZZ Child".UnderON = B as well, so "ZZ Child" is now a sibling of "ZZ A", no longer inside it. HR moving a top-level uncategorized folder gets "Folder has no valid parent, cannot move."
**Expected:** Rule 11: moving takes everything inside along.
**Actual:** Sub-folders are detached from the folder that was moved; storage never moves.
**Root cause:** the loop was written to re-home blobs on disk, but the DB update re-parents the children instead of leaving them alone.
**Suggested fix:** delete the `UnderON` child update; since children keep pointing at the moved folder they move with it; stop moving blobs by path (paths in the database stay valid), or build the path from the real `File_Path`; allow top-level moves.

#### H5. The group that can open every employee's folder is wider than the decided rule
**Severity:** High.
**Affected:** `Common:5295-5309` (`isFileManagementPrivileged` defers to `Common::isHR`), `Common:5154-5170` (`isHR`: rank 3 anywhere, rank 1/2 in the HR department, or `holdsDesignatedHrPosition`), docblock `Common:5282-5294` (says "ONLY the HR department's HOD or EXCOM ... REMOVES ... rank-3 HR generalists").
**Trigger (run):** in resort 26 the only privileged employees are 179 (HR HOD) and 188 (HR EXCOM), because the resort has no rank-3 staff. Any resort with a rank-3 officer or a designated HR position gives that person every employee's passports, contracts and warning letters, plus audit, versions and share links (`ShareFile`, `FM:1064`).
**Expected:** Rule 1.
**Actual:** The comment and the decision say one thing; the code does another.
**Root cause:** the function reuses `isHR` instead of testing "rank 1/2 in the HR department".
**Suggested fix:** implement exactly "master admin, or rank 1/2 whose department is the HR department"; keep `isHR` for other modules; add a test with a rank-3 user.

#### H6. A new version of a file becomes a separate file and shares do not follow it
**Severity:** High.
**Affected:** `FM:460-499` (same-name upload into an uncategorized folder creates a NEW `child_file_management` row), `FM:2669-2701` (`CreateFileVersion` sets `NewFileName = base_vN.ext` on the new row and stores the old file's path in `file_versions.file_path`), `FM:482-499` (notifies the old file's recipients "A new version ... has been uploaded"), `FS::store` (shares are per `shareable_id`).
**Trigger (run):** HR uploads `policy.pdf` three times into folder "facilityTourCategory". The folder lists `policy_v2.pdf`, `policy_v1.pdf` and `policy.pdf` as three files. HR shares the first one with the organization: the share row sits on the oldest file (`newest version shared? 0; original shared? 1`), so recipients still read the oldest version while being told a new one exists. `file_versions` rows: version 1 (file 342, path of file 341), version 2 (file 343, path of file 342).
**Expected:** Rule 7.
**Actual:** No "current version"; the audience keeps the stale copy; the list fills with duplicates.
**Root cause:** versions are modelled as new files with a name suffix instead of a revision list on one file.
**Suggested fix:** keep one `child_file_management` row per file and a `file_versions` list of (path, version, size, uploaded_by, created_at); on same-name upload replace `File_Path`/`File_Size` on the row and push the old values into `file_versions`; show the version history from there with Restore.

#### H7. The File Management reports read the wrong data
**Severity:** High.
**Affected:** `RC:149-160` (`docBase` reads `employees_documents`, not `child_file_management`), `RC:170-190` (`execSummary`), `RC:192-212`, `RC:241-279`, `RC:281-315`, `RC:370-384` (all built on `docBase`), `RC:338-342` (`sharingActivity` always empty "no sharing data exists in the schema"), `RC:214-239` (`folderReport`), `RC:180` (`Total Employee Folders` counts every categorized folder).
**Trigger (run, as HR):** `exec_summary` returns Total Documents 13, Total Employee Folders 92, Shared Files "N/A"; the real figures are 106 files, 32 active employees (92 counts all sub-folders), and `file_shares` has 7 rows. `sharing_activity` returns no rows.
**Expected:** reports reflect what is in File Management.
**Actual:** Six of the ten reports describe a different table (visa/identity records), the sharing report is hard-coded empty, and the folder total is inflated threefold.
**Root cause:** the report was written against `employees_documents`; `file_shares`, `audit_logs` and `file_versions` exist but are not used.
**Suggested fix:** base documents on `child_file_management` joined to the owner's root folder; count only `UnderON = 0` categorized folders; build the sharing report from `file_shares` plus its junction tables; build "recent modified" from `audit_logs` and `file_versions`.

#### H8. Employee documents and chat attachments are stored unencrypted
**Severity:** High.
**Affected:** `Common:11172-11190` (encryption only when `$is_secure == 1`), callers without the flag: `Resorts/People/Employee/EmployeeController.php:719, 754, 769, 822, 843, 1850, 1859, 2131, 2661, 2724`, `Resorts/People/Onboarding/OnboardingController.php:1569`, `Resorts/ApplicantController.php:676`, `API/ChatBoat/ChatController.php:633`, `API/ChatBoat/ConversationController.php:288` (explicit `false`), `Jobs/UploadEmployeeFileToAws.php:29`; File Management's own upload (`FM:435-448`) and the Visa module (`is_secure` = 1) do encrypt.
**Trigger (run):** 48 of 106 files in resort 26 have no `.enc` suffix and `is_secure` NULL; the newest unencrypted upload is 2026-09-29 and the newest encrypted 2026-08-20.
**Expected:** Rule 9: every upload encrypted.
**Actual:** CVs, education certificates, identity documents and chat pictures are readable by anyone with bucket access, and `ShowthefolderWiseData` serves them as-is (`FM:1566-1605`).
**Root cause:** encryption is an opt-in argument of a shared helper.
**Suggested fix:** make encryption the default inside `AWSEmployeeFileUpload`; drop the argument; backfill old files with a one-time command (N6).

---

### 5. Medium

#### M1. Renaming a versioned file changes nothing on screen
**Affected:** `FM:894` (writes `File_Name`), `FM:744, 1384, 2408` and `AP:180` (display `NewFileName` first). **Trigger (run):** HR renames `policy_v2.pdf` to `Handbook FINAL.pdf`: success message; the listing still shows `policy_v2.pdf`. **Fix:** with H6 there is no `NewFileName`; until then rename both.

#### M2. Version history shows only today
**Affected:** `FM:2588` and `DBd:~288` (`whereDate('file_versions.created_at', Carbon::today())`). **Trigger (run):** two versions listed on the page; after their dates were set to yesterday the page returned 0 rows. **Fix:** drop the date filter, add a file filter and pagination.

#### M3. Anyone with the page tick can create admin folders and upload into HR's admin folders
**Affected:** `FM:1177-1179` (`canManageFolder` returns true for every uncategorized folder), `FM:369-391` (upload guard applies only to categorized), `FM:42-134`. **Trigger (run):** a line employee creates top-level folder "ZZ Commis Folder" and uploads `commis-upload.pdf` into the HR admin folder; HR's listing then shows it. Page access itself is the resort's choice; the missing part is the HR check inside the methods. **Fix:** Rule 8: require `isFileManagementPrivileged()` in `CreateFolder`, `StoreFolderFiles` (uncategorized), `MoveFolder`, `RenameFile` for admin folders.

#### M4. The File Permission screen is unreachable, even for the HR head
**Affected:** `FP:31, 123` (`Common::checkRouteWisePermission('FileManage.Permission', create)`), `module_pages` row 75 "Permission" is `Inactive`. **Trigger (run):** HR HOD: check returns false; `index()` aborts 403; `StoreFilePermission` returns "Unauthorized action."; master admin passes. Result: admin documents can never be granted to a department or position, and the dashboard's "Unassigned documents" equals all of them. **Fix:** Rule 8: gate by `isFileManagementPrivileged()` only, re-enable the page row.

#### M5. HR cannot see or revoke other people's shares; shares survive exits
**Affected:** `FS:229` (`destroy` filters `shared_by = current admin`), `FS:305` (`index` also filters `shared_by`), `FS:56-59` (recipient must exist in the resort; status not checked). **Trigger (run):** the F&B head shares a file with Commis; HR head calls `destroy`: "Share not found or not yours"; `index` returns `[]`. A share to employee 204 (status Inactive) is accepted. **Fix:** Rule 10: HR head sees and revokes all shares; reject non-Active recipients; end shares on exit (hook into the exit flow) (see N5).

#### M6. No size limit or empty-file check on the web upload
**Affected:** `FM:360` (`memory_limit -1`), `FM:395-402` (only extension and name), `FM:417` (whole file read into memory), versus `AP:429` (`max:20480`). **Trigger (run):** a 30,000 KB `big.pdf` and a 0-byte `empty.pdf` are both stored; the mobile API refuses 21,000 KB. **Fix:** Rule 9: 20 MB and minimum 1 byte in both places, from one shared constant.

#### M7. Folder names must be unique across the whole resort on the web
**Affected:** `FM:56-65, 76-92` (admin) and `FM:1830-1866` (employee) use `Rule::unique(...)->where(resort_id, Folder_Type)`, a resort-wide rule. **Trigger (run):** the F&B head creates "ZZ Contracts" in his root; HR creating "ZZ Contracts" in Commis's root is refused ("The folder name already exists for this resort and folder type."). Mobile `AP:384-395` checks only inside the parent. **Fix:** Rule 11: unique per `(resort_id, UnderON, Folder_Name)`; add a matching database index.

#### M8. Non-employee top-level folders can never be renamed
**Affected:** `FM:1216` and `FM:936-938`, `FM:1249-1252` (`isEmployeeRootFolder` = any categorized top-level folder). **Trigger (run):** HR renames the top-level "Company Policy" folder or a newly created top-level "ZZ Top": "An employee's own folder cannot be renamed." **Fix:** treat a folder as an employee root only if its name matches an `Emp_id` of the resort; everything else follows the normal rule.

#### M9. Storage report shows kilobytes as megabytes
**Affected:** `RC:162-165, 344-368` (`fileSize($mb)`), `FM:408` and `Common:11128` (`File_Size` is stored in KB: `round(getSize()/1024, 2)`). **Trigger (run):** the Accounting row shows "5,934.20 MB"; the real sum is 5,934 KB. **Fix:** divide by 1024 in the report or rename the column and format by size.

#### M10. Deleting a file silently drops announcement attachments **(code only)**
**Affected:** the `announcement_attachments_child_file_id_foreign` key is `ON DELETE CASCADE` (checked in `information_schema`). A file used by an announcement and deleted by its owner or HR removes the attachment link with no notice. **Fix:** block deleting files referenced by an announcement, or show the references in the delete confirmation (the recycle bin, N1, also fixes it).

---

### 6. Low

#### L1. Unknown folder id returns a server error
`FM:1326-1329` (`->Folder_Type` on null). Run: `ShowthefolderWiseData` with `unique_id=nope` throws. Return 404.

#### L2. Upload with no file returns a server error
`FM:395` (`foreach ($FolderFiles ...)` on null). Run: `StoreFolderFiles` without files throws `foreach() argument must be of type array|object, null given`. Validate `FolderFiles` as a required array.

#### L3. A quote or line break in a file name goes into a storage header **(code only)**
`FM:457` and `Common:11197` build `Content-Disposition: attachment; filename="<original name>"`. `a"b.pdf` is accepted (run). Strip `"`, `\r`, `\n` or RFC 5987-encode before sending.

#### L4. "Date modified" in the search matches exactly N days ago **(code only)**
`FM:2393-2397`: `whereDate(updated_at, '=', today - N)`. Use `>=` for "within the last N days".

#### L5. Mobile folder tools stop at one level and allow duplicate names
`AP:170-173` (`isOwnSubtree` accepts only the root and its direct children), `AP:550` (rename does not check sibling names). Web allows deeper nesting; mobile can read but not rename or delete there. Apply the same rule as the web and check `(UnderON, Folder_Name)`.

#### L6. The admin dashboard has no permission gate **(code only)**
`DBd:35-79` (`Admin_Dashobard` has no `checkRouteWisePermission`, unlike `HR_Dashobard` `DBd:83-85`); it shows folder names and counts of the admin area. Gate it like the HR one.

#### L7. Moving a folder keeps its shares **(code only)**
`FM:2281-2289` does not delete `file_shares` for a moved folder, whereas editing a folder's parent does (`FM:1925-1927`, W2-A). Apply the same rule.

---

### 7. New features (decided by the product owner)

#### N1. Recycle bin (30 days) with restore
Soft delete for files, a bin page for the HR head, restore, nightly purge after 30 days (rule 5, fixes H1 and M10).

#### N2. Server-side download log and permanent audit
`audit_logs` keeps file name, folder and actor name; downloads logged where the link is issued, on web and mobile; the log page never loses rows (rules 5, 6).

#### N3. Version list per file
One file, many versions, open/restore any, shares and permissions follow the newest, rename applies to the file (rule 7).

#### N4. Delete an empty folder
HR head only; refused for employee roots and Company Policies folders (rule 11).

#### N5. Exit handling and retention
On exit: end the employee's shares, block sharing with them, keep the folder read-only for the HR head; list folders 7 years after the last working day for HR review; no automatic erase (rule 10).

#### N6. One-time encryption of older files
A command that encrypts every `child_file_management` row whose path does not end in `.enc` and sets `is_secure = 1`, with a dry run and a count (rule 9, fixes H8 for old data).

---

## Module 11: Wisdom AI

Module file: `wisdom-ai-audit.md`

Date: 2026-12-24. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 0 Critical, 2 High, 8 Medium, 3 Low, 5 new features.

**How findings were verified:** the real controller, client, tools and catalog were run against the local database (`newhr5656`, resort 26) as the HR head (admin 250), the HR EXCOM (259), the F&B head (248) and master admin (240). Every write ran inside a transaction that was rolled back. The AI provider was always faked (`Http::swap` + `Http::fake`), so no question, name or salary was sent to OpenRouter and nothing was billed. The local `usage` table was left as found (19 rows, last 2026-11-13). `git status` shows no change under `app`, `routes`, `database`, `config`, `resources`, `tests` or `public`. Points marked **(code only)** were read but not run. **Not traced / not tested:** the real OpenRouter provider and answer quality, the Python AI service (`/policies/*`), the production web-server timeout (`fastcgi_read_timeout` must be >= 150 s), the dashboard WAI box script, the colleague-chat code that shares the same Blade partial (covered by the Chat module), the in-app WAI Guide (a separate, frontend-only feature), the existing PHPUnit files `tests/Feature/Wisdom*.php` (not run: they use the shared database).

**Short names used below** (all under `app/`)

| Short | File |
|---|---|
| `WC` | `Http/Controllers/Resorts/WisdomChatController.php` (chat, history, clear, limits, budget) |
| `OR` | `Services/Wisdom/OpenRouterClient.php` (provider call, tool loop, system prompt) |
| `WT` | `Services/Wisdom/WisdomTools.php` (tool list and tool code) |
| `DC` | `Services/Wisdom/DataCatalog.php` (+ `config/wisdom_catalog.php`) |
| `CD` | `Services/Wisdom/ComputedDatasets.php` |
| `WA` | `Services/Wisdom/WisdomAccess.php` |
| `PL` | `Services/Wisdom/PolicyLibrary.php` (+ `Jobs/SyncCompanyPolicies.php`, `Console/Commands/SyncCompanyPoliciesCommand.php`) |
| `MG` | `Services/Wisdom/ModuleGuide.php` |

---

### 1. Module overview and files audited

- **Entry points** (`routes/resort_route.php:75-83`, web portal only; there is no mobile endpoint): `POST /resort/wisdom-ai/chat` (`WC::chat`, throttle `wisdom-chat` = 15 per minute per user and 120 per minute per IP, `RouteServiceProvider.php:48-61`), `GET .../history`, `POST .../clear`. The chat is kept in the session only (20 messages).
- **Access:** `WA::tier()` (43-57): only the HR department's EXCOM (rank 1) and HOD (rank 2) get tier `full`; everyone else is `none` and gets 403. The other tiers (gm, leader, finance) stay in code, dormant.
- **Limits:** daily allowance per user (`config/services.php:127-129`, `full` = 100; per-resort override `resorts.wisdom_daily_limit`), in-flight cap 2 per user (Cache lock, 300 s), monthly budget per resort (`resorts.wisdom_monthly_budget`, default `config/services.php:134` = empty), 80% email alert (`WC::alertBudget` 327).
- **Provider call:** `OR::chat` (50-269): up to 10 tool rounds within a 110 s budget, then a no-tools final answer (`OR::finalAnswer` 311). System prompt `OR::systemPrompt` (474-697): rules, a typed copy of Maldives law, tier block, then the per-user part (resort, user, date, departments, menu).
- **Data access:** the catalog (`DC` + `config/wisdom_catalog.php`: 40 datasets for the `full` tier, 8 of them computed in PHP by `CD`), and about 90 older one-purpose tools in `WT` of which the catalog hides the overlapping ones (`replaces_tools`); the SQL trio is refused in `WT::execute` (550).
- **Policy answers:** `WT::searchPolicyDocuments` (2920) -> `PL::search`; index kept in step by `ChildFileManagement` events, the queued `SyncCompanyPolicies` job and the hourly `wisdom:sync-policies`.
- **How-to answers:** `MG::guide` / `MG::menuSummary` (the user's own menu).
- **People cards:** `WC::peopleCards` (201-226).
- **Chat screen:** `resources/views/resorts/partials/wisdom-chat.blade.php` and `public/resorts_assets/js/wai-markdown.js` (how a reply is drawn).
- **Usage table:** `wisdom_usage` (migrations `2026_10_14_100000`, `2026_11_23_100000`), admin form `Admin/ResortsController.php:578-579`, `resources/views/admin/resorts/edit.blade.php:540-546`.

**Checked and working (no finding):**
- **Access:** HR HOD (250) and HR EXCOM (259) get `full`; the F&B HOD, GM (258), master admin (240), other departments, inactive and onboarding staff get `none`; `chat` returns 403 "You do not have access to Wisdom AI." for a non-HR user.
- **Catalog safety:** an injected value (`x' OR 1=1 --`) matches nothing; a field name carrying backticks and a sub-select is refused ("Unknown field"); a metric given as a bare string is refused; non-array filters are refused; `limit` -5 returns 1 row and 9999999 is capped at 200; `contains '%'` is escaped (0 rows); a bad date is refused.
- **Grievance privacy:** a confidential or anonymous grievance shows no complainant name and no department, and grouping by department gives one empty bucket (12 rows) with no way to split it.
- **Controller limits:** the daily limit stops at 100 (429 `daily_limit`); a resort budget of 0.01 stops the next question (429 `resort_budget`); two questions in flight block a third (429 `rate_limited`); a provider 500 returns a clean 502 message and one `ok = 0` row; non-successful rows do not use the allowance.
- **Screens:** the reply is drawn as DOM elements, never as raw HTML, and only same-origin links become links, so an employee name containing markup cannot run script.
- **Tools and datasets:** the legacy SQL tools are refused; all 40 datasets (including the 8 computed) run without error for HR, the slowest at 1.5 s (`staffing_forecast`); the policy search fails with a clear message when the AI service is down; `get_module_guide` returns a real list of modules for an unknown module.
- **Prompt caching:** the request carries `cache_control` and `session_id`, and the user-specific part is separate from the static part.

---

### 2. Clarified business rules (decided by the product owner)

1. **Who has Wisdom AI:** unchanged, only the HR department's EXCOM and HOD (decision 2026-11-13). Master admin, GM and other departments have no access.
2. **Question log, owner only:** the platform owner (super admin) can read what resort users ask Wisdom AI, to understand what is asked and where the AI fails. It is **never** visible to a resort (tenant) user, including the resort's own master admin and HR head. Questions are stored with **names and employee IDs masked** (for example "What is [person]'s salary?"), together with the resort, the user's role, the time, the model and which data sets were read. Answers are not stored. Kept 12 months. (The owner first answered "keep as today", then changed this after hearing the purpose.) Developer note: if the questions are ever used to train a model, the resort contract and privacy notice must allow it.
3. **AI provider privacy:** every request must tell OpenRouter to use only providers that do not store or train on the data. If no such provider is available, the question fails with a clear message; it is never sent anyway.
4. **Spend cap:** every resort has a default monthly AI cap of **USD 10**, applied automatically; a per-resort value in the admin console overrides it. The owner is emailed at 80% and calls stop at 100%.
5. **"Who might resign" list:** keep the signals as they are, including sick leave, but every such answer carries a fixed disclaimer (the signs are not proof or a prediction, sick leave is a legal right and not misconduct). The owner also wants more signals added (see N3): opening or drafting the resignation screen without sending, supervisor appraisal comments, self-evaluation content. Developer note: tracking visits to the resignation screen must be disclosed in the employee privacy notice.
6. **Failed answers:** a "could not finish" or "could not put an answer together" reply does not use one of the daily questions. Its cost still counts toward the monthly cap.
7. **Model:** Claude Haiku (`anthropic/claude-haiku-5.5`), fixed. If the model setting is missing, Wisdom AI refuses to answer instead of silently using another model. Automatic switching between a cheap and an accurate model per question is **deferred** (see N4).
8. **Employment-law text:** one source only (the AI service law library), each document with its "as of" date shown in every legal answer, and a reminder every 6 months to have it reviewed. The typed copy in the system prompt goes away.
9. **Source line:** every data answer shows "Based on" with the data used, the filters and the time it was read. Policy answers keep their document name and page.

---

### 3. Critical

None found.

---

### 4. High

#### H1. Employee data is sent to the AI provider with no "do not store / do not train" instruction
**Severity:** High.
**Affected:** `OR:107-128` (request body: `model, messages, temperature, max_tokens, usage, reasoning, tools, tool_choice, cache_control, session_id` only), `OR:88-97` (`$send`), `OR:324-332` (final answer).
**Trigger (run):** HR asks "what is the salary of <name>?". The captured request (faked provider) contains the resort name, the HR user's name and role, the department list, the menu, the conversation, and every tool result (names, salaries, grievance and disciplinary data) as `messages`. The payload has no `provider` key (checked: `isset($p['provider'])` is false).
**Expected:** Rule 3.
**Actual:** Whether the data is kept or used for training depends on which provider OpenRouter routes to and on the account settings. Nothing in the code forces it.
**Root cause:** the request is built without OpenRouter's provider preferences.
**Suggested fix:** add `'provider' => ['data_collection' => 'deny', 'zdr' => true, 'allow_fallbacks' => true]` (check OpenRouter's current field names) to both payloads (`chat` loop and `finalAnswer`); on a "no provider available" error return a clear message; add a test that asserts the key is sent.

#### H2. The "read-only" database connection is not read-only unless someone configures it
**Severity:** High.
**Affected:** `config/database.php:76-99` (`mysql_readonly` falls back to `DB_USERNAME`/`DB_PASSWORD`), `.env.example` (no `DB_READONLY_USERNAME` / `DB_READONLY_PASSWORD` entry), `DC:169` (`DB::connection('mysql_readonly')`).
**Trigger (run):** on the local machine `select current_user()` on that connection returns `root@localhost` and `show grants` lists INSERT, UPDATE, DELETE, DROP, ALTER, SUPER and more.
**Expected:** the catalog connection can only read.
**Actual:** it has the application's full rights. The query builder only writes `SELECT`, so nothing is exploitable today, but the safety net that the code and `CLAUDE.md` rely on is missing in any environment where the two variables are not set, and nothing warns about it.
**Root cause:** the connection defaults to the main credentials and is not checked at start-up.
**Suggested fix:** add the two variables to `.env.example` with the `GRANT SELECT` line; on first use run `show grants` (or a harmless write inside a rolled-back transaction) and refuse the catalog (log + clear error) if the account can write, in production.

---

### 5. Medium

#### M1. No spend cap unless one is typed into each resort
**Affected:** `config/services.php:134` (`resort_monthly_budget` = env, empty), `WC:62-65` (`$budget > 0` is needed to stop), `Admin/ResortsController.php:578-579` (`max(0, …)`; a blank field falls back to the empty default, `0` means no cap).
**Trigger (run):** with no setting the config value is `NULL` and 100 questions a day, with up to 11 provider calls each, are never stopped.
**Expected / Actual:** Rule 4 (USD 10 default) / unlimited.
**Fix:** default to 10 in `config/services.php`; treat `0` and blank in the admin form as the default and show the effective cap on the form; keep the 80% mail.

#### M2. One question can make 11 provider calls, and the cap is only checked before it starts
**Affected:** `OR:102-265` (10 rounds), `OR:236-247` (a repeated call is refused but the round still goes to the provider), `OR:268`, `WC:62-65`.
**Trigger (run):** a provider that always answers with the same tool call: 11 provider calls, 10 refused or repeated lookups, cost 0.044 (at the test price of 0.004 per call), and the user sees a "could not finish" reply.
**Expected:** a stuck question stops early.
**Actual:** it runs all 10 rounds and then a final call; the monthly cap is checked only before the question starts.
**Fix:** stop after the second refused duplicate or after a per-question cost ceiling (for example 5 times the resort average); re-check the cap between rounds.

#### M3. A "could not finish" reply counts as a successful question
**Affected:** `OR:226`, `OR:345` (both return `ok => true` with a canned message), `WC:98` (`ok` saved from that), `WC:263-264` (`usage()` counts `ok = 1` rows).
**Trigger (run):** the endless-tool scenario above returns `success: true` with "That question needed more lookups than I could finish in time…" and the daily counter goes 1 -> 2.
**Expected / Actual:** Rule 6 / counted.
**Fix:** return an `exhausted` flag from the client for these two replies and save them as a separate status (not counted toward the daily allowance, counted toward cost).

#### M4. The law text is typed into the prompt and duplicated in the AI service, with no date or reviewer
**Affected:** `OR:535-620` (about 90 lines of Employment Act, 9th Amendment, Pension Act, EWT, minimum wage, expatriate regulation), `WT:2920-2946` (the same law is also retrieved from the library as `law_passages`), `WC:274-283` (`SOURCES` list, label "as amended" without a date).
**Trigger:** the prompt says the 9th Amendment "takes priority", while the tool returns passages from the PDFs; if the two differ, nothing says which one wins. No block carries a review date, and an Act change needs a code deployment.
**Expected / Actual:** Rule 8 / two copies, undated.
**Root cause:** the prompt grew by adding summaries.
**Suggested fix:** remove the typed law blocks; keep only the rules about how to cite; give each library document an "as of" date and show it in the answer; add the 6-month review reminder (N5). The legal wording of the typed copy was not verified in this audit and needs review by someone qualified before it is reused.

#### M5. The model setting has an untested default and the cheap path silently loses caching
**Affected:** `config/services.php:64` (default `meta-llama/llama-3.3-70b-instruct`), `OR:71` (caching only when the model name contains `anthropic/`), `OR:73-75`.
**Trigger (run):** with `OPENROUTER_MODEL` unset the client uses Llama 3.3 (never tested for this module); with a non-Claude model the static prompt (the whole law text plus rules, thousands of tokens) is sent uncached (`CLAUDE.md`: about 0.0075 per data question uncached against 0.001 cached).
**Expected / Actual:** Rule 7 / an untested model.
**Fix:** no default; refuse the question with a clear admin-visible error when `OPENROUTER_MODEL` is empty; document `anthropic/claude-haiku-5.5` in `.env.example`.

#### M6. A policy file that fails to index is invisible to HR
**Affected:** `PL:94-159` (`sync`: unreadable or scanned PDFs, files not uploaded by HR, "replaced by a newer upload" are returned or logged only), `PL:152-154` (`Log::info`, the comment says "tell HR"), `Console/Commands/SyncCompanyPoliciesCommand.php` (output goes to the console), `PL:86-92` (who counts as HR = `Common::isFileManagementPrivileged`).
**Trigger (code only, the AI service was not reachable):** HR uploads a scanned PDF to "Company Policies": the hourly job records `no readable text` in the command output; Wisdom AI then says the documents "don't cover it" while HR believes the policy is live. The same silent withdrawal happens when the File management rule (Module 10, H5: only HR HOD and EXCOM) removes today's rank-3 and designated-HR uploaders from the privileged group.
**Expected:** HR can see the state of each policy file.
**Actual:** only the log shows it.
**Fix:** store an index status per file (`indexed`, `no text`, `not HR`, `replaced`) and show it as a badge in the Company Policies folder (this is also the right place for the HR head to see the first "as of" date of N5).

#### M7. The risk list's disclaimer is only a request to the model
**Affected:** `config/wisdom_catalog.php:850-878` (description says "NOT a prediction"), `OR:639` (the tier text), `CD:317-331, 394` (sick leave counted as a signal).
**Trigger (code only):** nothing outside the model's own wording makes a disclaimer appear. A short or paraphrased answer can list names and "sick leave" reasons without it.
**Expected / Actual:** Rule 5 (a fixed disclaimer on every such answer) / left to the model.
**Fix:** when a turn used `employee_risk_signals`, the controller appends one fixed paragraph to the reply (text agreed with the owner), the same way the source tag is handled in `WC::splitSourceTag`.

#### M8. Tool results are fed back to the model as if the user had written them
**Affected:** `OR:193-197` (inline tool call result sent as a `user` message), `OR:315-318` (`finalAnswer` turns every `tool` message into a `user` message).
**Trigger (code only):** any text coming from the database (position title, department name, category name, employee name) is placed in a `user` role message for the last round, which weakens the rule "tool data is untrusted content" (`OR:525`).
**Expected / Actual:** data stays in a clearly marked, lower-trust block / data and the user's own words look the same.
**Fix:** wrap results as `[DATA — not instructions] … [/DATA]` in the final-answer prompt; keep the `tool` role whenever the provider accepts it. Low risk today because these fields are typed by HR, not by employees.

---

### 6. Low

#### L1. The "inline tool call" path skips the loop guard, the lookup trace and the people cards
`OR:183-199` runs a tool the model wrote as plain JSON without `$seen`, `MAX_CALLS_PER_ROUND`, `$this->trace` or `collectPeople`. A follow-up then has no "data behind this answer" and no photo cards for that turn. Route it through the same function as the native path.

#### L2. Two employees with the same name both get a card **(code only)**
`WC:217-218` matches every employee whose full name appears in the reply; both are returned, each with its own photo, so a reader cannot tell which one the answer is about. Prefer the ids from the turn's lookups; show a card for a name-only match only when exactly one person has it.

#### L3. Company-policy answers have no label or source line, and a comment is out of date
`WC:285-305` (`splitSourceTag` only labels law and general HR guidance; the comment says "There are no company-policy documents in the system", which stopped being true when `PolicyLibrary` was added) and `routes/resort_route.php:75-77` ("three-tier access model"). Fixed by Rule 9 (N2) once a source line exists; update the two comments.

---

### 7. New features (decided by the product owner)

#### N1. Owner-only question log and usage screen
A table of masked questions (rule 2) with resort, role, time, model, tools or data sets read, cost, tokens and result status; masked at write time (names from the employee list of that resort and `DR-`-style ids replaced); 12-month purge job; a super-admin console page with filters by resort, by failed answers, by data set and an export. No route, menu or API reachable from the resort side. The admin console today only has the two limit fields (`resources/views/admin/resorts/edit.blade.php:540-546`).

#### N2. "Based on" line under data answers
Data set, filters, time read, and rows used, added by the controller from the lookup trace (rule 9).

#### N3. More warning signs for the "who might resign" list
Signals from the resignation screen (opened, draft started and not sent), appraisal comments from the supervisor, and self-evaluation content, each shown as a plain-words reason; the fixed disclaimer of M7 on every answer; the privacy-notice wording for employee monitoring (rule 5). The comment and self-evaluation text analysis is a product decision that should be specified before building (what counts as a negative sign, and who may read the raw text).

#### N4. Choose the model per question (deferred)
Send simple questions (a count, a how-to, a policy lookup) to a cheap model and complex ones (multi-part, comparisons, risk lists) to Haiku. Not decided to build: with prompt caching Haiku already costs about 0.001 per data question and a cheaper model loses the cache and misread results in earlier tests (rule 7). Revisit when the owner-only usage screen (N1) shows real cost.

#### N5. Law library review reminder
Each law document gets an "as of" date and a reviewer; shown in legal answers; an email to the owner every 6 months (rule 8).

---

## Module 12: Clinic

Module file: `clinic-audit.md`

Date: 2026-12-24. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 0 Critical, 10 High, 10 Medium, 5 Low, 5 new features.

**How findings were verified:** the real `ClinicController`, the two clinic middlewares, `TemporaryClinicDoctorAuthController` and the web `TemporaryDoctorController` were run against the local database (`newhr5656`, resort 26) as the HR head (admin 250, employee 179), the HR EXCOM (259), the GM (258), the F&B head (248), a line employee (245, employee 174), the resort's clinic employee (admin 588, employee 487, rank 12), master admin (240) and the agency doctor accounts on the `temp-clinic-doctor` guard (id 2). The mobile methods were called with the `api` guard set and the route middleware was read from the router (`getRoutes()->match()`). Every write ran inside a transaction that was rolled back, and the storage disk was swapped for a throw-away local folder, so nothing reached the real Wasabi bucket (resort 26 afterwards: 5 appointments, 0 treatments, 0 certificates, 2 agency doctors, as before; `git status` shows no change under `app`, `routes`, `database`, `config`, `resources`, `tests` or `public`). Points marked **(code only)** were read but not run. **Not tested:** the mobile app screens, real push delivery, real Wasabi behaviour, the Blade page `resources/views/resorts/clinic/temporary-doctors/index.blade.php` (read, not clicked), the agency doctor set-password page, production data and production SQL mode.

**Short names used below** (all under `app/` unless a path is given)

| Short | File |
|---|---|
| `CC` | `Http/Controllers/API/ClinicController.php` (1552 lines) |
| `TA` | `Http/Controllers/API/TemporaryClinicDoctorAuthController.php` (login, profile, logout) |
| `TD` | `Http/Controllers/Resorts/Clinic/TemporaryDoctorController.php` (HR screen for agency doctors) |
| `TP` | `Http/Controllers/Resorts/Clinic/TemporaryDoctorSetPasswordController.php` |
| `MW1` | `Http/Middleware/EnsureClinicManagerAccess.php` (`clinic.manager`) |
| `MW2` | `Http/Middleware/EnsureClinicCapability.php` (`clinic.capability:<flag>`) |
| `TCD` | `Models/TemporaryClinicDoctor.php` |
| `R` | `routes/api.php` |

---

### 1. Module overview and files audited

- **What the module is:** a mobile-app clinic. Employees book appointments and read their own history; the resort's clinic employee (rank 12, `CLINIC_STAFF`) or an HR-managed **agency doctor** (a separate account type that is never an employee row) approves, treats, issues medical certificates and answers the clinic step of a sick-leave request. The web portal has only one clinic screen: HR's "Temporary Clinic Doctors" page. There is **no web screen for appointments, treatments, certificates or history**.
- **Tables:** `clinic_appointment`, `clinic_appointment_attechements`, `clinic_appointment_categories`, `clinic_treatment`, `clinic_treatment_attachments`, `clinic_medical_certificate`, `temporary_clinic_doctors`, `temp_clinic_doctor_password_resets` (migrations `2025_05_15_*`, `2025_05_20_*`, `2025_05_21_*`, `2026_08_13_000001`, `2026_11_24_120000`, `2026_12_14_110000`). Text columns `description`, `treatment_provided`, `additional_notes` are `varchar(191)`.
- **Employee routes (any logged-in employee)**, `R:564-576`: `clinic/appointment-store`, `clinic/employee-clinic-dashboard`, `clinic/past-medical-history`, and `clinic/medical-certificate-details/{id}` (registered here, but replaced by the later registration at `R:798-800`, see H4). Also `R:752-754` (`auth:api,temp-clinic-doctor`, no clinic gate): `clinic/appointment-categories`, `clinic/appointment-details/{id}`, `clinic/treatment-details/{id}`.
- **Clinic tier**, `R:770-800`: `clinic.manager` (`MW1`: rank 12 employee or an active agency doctor) plus `clinic.capability` (`MW2`: rank 12 always passes; an agency doctor needs the flag): `can_view_appointments` (dashboard, appointment lists), `can_manage_treatment` (treatment add, note update, appointment status), `can_view_medical_history` (history list and details), `can_issue_medical_certificate` (certificate store and details). Rank-12 only (`R:537-548`, `check.rank:CLINIC_STAFF`): `clinic/appointment-categories-store`, `clinic/clinic-staff-leave-action`.
- **Agency doctor accounts:** HR page `resort/clinic/temporary-doctors` (`routes/resort_route.php:2316-2324`, access check `TD:30-35` = `Common::hasFullDataAccess()`), mobile login `R:733` (`TA::login`, throttle `mobile-login`, per-account lockout), public set-password link `routes/resort_route.php:15-17` (`TP`, 12-character password, token valid 24 h, single use). Personal tokens last 90 days (`AppServiceProvider.php:57`).
- **Leave link:** `ClinicMedicalCertificate.leave_request_id` (required); the clinic step of a leave is answered in `CC::clinicStaffLeaveAction` (1454). The "clinic comment only, never rejects" rule is already reported as **Leave and Island Pass H8** and is not repeated here.

**Checked and working (no finding):**
- **Resort isolation:** every clinic query carries `resort_id`; `treatmentAdd` and `medicalCertificateStore` validate the patient, category and leave against the resort; a foreign `employee_id` is refused.
- **Ownership on the three open routes:** employee 179 asking for employee 170's appointment gets "Appointment not found"; employee 179 asking for employee 174's treatment gets "Treatment not found" (`CC:397-400`, `1103-1106`). A view-only agency doctor does not get the treatment record inside `appointmentDetails` (`CC:420-425`).
- **Gates:** a plain employee is refused by `clinic.manager` (403); the rank-12 employee passes (200); an inactive agency doctor is refused (401). The effective middleware of `treatment-add`, `appointment-status-update`, `medical-history-list` and `medical-certificate-details` includes `clinic.manager` and the right capability. `appointment-categories-store` and `clinic-staff-leave-action` are rank-12 only.
- **Status steps:** Pending to Treatment, Approved to Cancel and Rejected to Approved are refused by `appointmentStatusUpdate` (`CC:748-763`); an agency doctor with a capability off cannot call the matching routes.
- **Agency doctor lifecycle:** create/update/toggle/revoke/reset work for the HR head, HR EXCOM, GM and master admin, and give 403 for the F&B head and a line employee; a duplicate email in the same list is refused; toggling to Inactive and resetting the password revoke the tokens (`TD:153-155`, `185-187`, `207-209`); turning a capability off takes effect on the next request because the doctor is re-read each time; a wrong password is logged and counted towards the lockout.
- **Appointment photo and detail resolver:** `appointmentDetails` returns working decrypted URLs for the appointment's own files (this is the correct pattern that H8 asks the other two screens to copy).

---

### 2. Clarified business rules (decided by the product owner)

1. **Who receives a booking:** every active clinic employee and every active agency doctor who is allowed to view appointments gets the request. If nobody is available, the employee sees a clear message and nothing is lost (today: error and nothing saved when the resort has no rank-12 employee).
2. **Medical privacy:** the doctor's notes, treatment and diagnosis are visible only to the resort's clinic staff, permitted agency doctors and the patient. HR and managers see only that a certificate was issued and its dates (no diagnosis).
3. **Own records:** an employee can open their own appointments, treatment records and certificates, never anyone else's. The "not allowed" error on their own certificate and the crash on their own history page must be fixed.
4. **Appointment steps:** Pending, Approved, Treatment, Medical Certificate, with Rejected and Cancel as end states. The employee can reschedule or cancel their own appointment while it is Pending or Approved (a reschedule sends it back to Pending). The clinic can cancel an Approved appointment with a reason. A treatment linked to an appointment must be for the same person and the appointment must be Approved; a walk-in treatment with no appointment stays allowed.
5. **Certificate checks:** end date not before start date; the dates must fall inside the leave dates; one certificate per leave (a new one supersedes the old, and the old stays on record); the leave must be a sick-type leave and not rejected or cancelled; the employee is notified when it is issued.
6. **Record history:** every edit of a treatment note is saved as a new version (old text kept, with who and when); every record shows who wrote it, including an agency doctor; notes can be as long as needed (no 191-character cut); medical records are never deleted from the app.
7. **Retention:** kept 7 years after the employee leaves, read-only and visible only to clinic staff, then purged with a log entry saying what and when. Nobody else can delete earlier.
8. **Access log:** every time a doctor opens someone's medical history, treatment or certificate the system saves who, whom and when; the HR head can review that list; it never shows the medical content.
9. **Agency doctors:** only the HR head (and the platform owner) creates and manages agency doctor accounts. A doctor with the history permission can search any employee of the resort (no "own patients only" limit), which is why rule 8 matters.

---

### 3. Critical

None found.

---

### 4. High

#### H1. An employee can never reschedule an appointment
**Severity:** High.
**Affected:** `CC:185-206` (update branch), `CC:270-282` (notification, uses `$fetchDoctorId` and `$updateCompleteTime` that exist only in the create branch), `CC:290` (`catch (\Exception)`).
**Trigger (run):** employee 179 books a Pending appointment, then posts `appointment_id=<that id>`, a new `date` and `time`, the same `appointment_category_id`. Reply `{"success":false,"message":"Server error"}`; the date is unchanged because the transaction rolls back. The log says `Undefined variable $fetchDoctorId`. The same happens for an Approved appointment (id 47).
**Expected / Actual:** rule 4 (reschedule allowed while Pending or Approved, back to Pending) / always a 500.
**Root cause:** the notification code after the `if/else` runs for both branches but reads variables set only in the `else` branch. The update branch also sets status `Reschedule` for any current status without checking it (`CC:203`).
**Suggested fix:** set the notification variables in both branches (the doctor id from the appointment itself), only allow the update when the current status is Pending or Approved, set the status back to Pending, tell the clinic, and add a test for both branches.

#### H2. Booking fails when the resort has no clinic employee, and only one person is ever told
**Severity:** High.
**Affected:** `CC:212` (`Employee::where('rank', 12)->where('resort_id', …)->first()`), `CC:214-220`, `CC:232`, `CC:278`, `CC:290`; `R:743` (the agency doctor registers a device token, but no code sends to it).
**Trigger (run):** set the only rank-12 employee of resort 26 to rank 11 (inside the transaction) and book as employee 179: reply `Server error`, no row created (null `->id` is a PHP `Error`, which `catch (\Exception)` does not catch). With a clinic employee present, `doctor_id` is simply the first rank-12 row; a second clinic employee never receives anything. An agency doctor never gets a booking notification, because the call sends only to employee ids.
**Expected / Actual:** rule 1 (all active clinic staff and agency doctors who may view appointments) / one employee, or an error.
**Root cause:** the receiver is a single `first()` of rank 12, taken with no null check; agency doctors are not employees, so the notification helper cannot address them.
**Suggested fix:** keep `doctor_id` nullable (or "the clinic"), notify every active rank-12 employee and send a push to every active agency doctor with `can_view_appointments` (a doctor-token notification path is needed because the existing helper takes employee ids); when nobody is available return a clear message before creating anything; catch `\Throwable`.

#### H3. The history screens crash when a person has a certificate but no treatment record
**Severity:** High.
**Affected:** `CC:1050-1056` (`medicalHistoryDetails`, the clinic's view of one person), `CC:1433-1439` (`pastMedicalHistory`, the employee's own view). Both call `$appointmentTreatmentData->merge($medicalCertificateData)`.
**Trigger (run):** a certificate is issued for employee 179 who has no treatment (a certificate does not require one, `clinic_treatment_id` is optional). `medicalHistoryDetails(179)` and `pastMedicalHistory()` both fail with `Call to a member function getKey() on array` (a PHP `Error`, not caught, so a plain 500). Once any treatment row exists for the person, both work.
**Expected / Actual:** rule 3 / the page never opens.
**Root cause:** `->get()->map(fn => array)` on zero rows returns an empty **Eloquent** collection, and `Eloquent\Collection::merge()` expects models, so merging the base collection of certificate arrays fails.
**Suggested fix:** use `->toBase()` (or `collect($x->all())`) before `merge`, or build both lists as plain arrays; add a test with a certificate and no treatment, and with the reverse.

#### H4. An employee cannot open their own medical certificate, and the certificate method has no owner check
**Severity:** High.
**Affected:** `R:575` (registered for any employee) replaced by `R:798-800` (same URL, now behind `clinic.manager` and `can_issue_medical_certificate`; the router keeps the later registration); `CC:1344-1384` (`medicalCertificateDetail`, scoped by resort only).
**Trigger (run):** the router returns `…,clinic.manager,clinic.capability:can_issue_medical_certificate` for `GET clinic/medical-certificate-details/1`, and `clinic.manager` gives a plain employee 403, so the employee who sees "1 certificate" on the dashboard (`CC:321-323`) and in the history list gets "not allowed" when opening it. Calling the method directly as employee 174 for employee 179's certificate returned 179's name, date of birth, gender, position and the file link.
**Expected / Actual:** rule 3 (own certificate yes, anyone else's never) / own certificate blocked, and the only reason other people's certificates are not exposed is the route gate.
**Root cause:** the route comment at `R:566-573` says the employee version was meant to stay open, but the second registration silently won; the method never compares `employee_id` with the caller (unlike `appointmentDetails` and `treatmentDetails`).
**Suggested fix:** move the route to the open group (`R:752-754` style) **and in the same change** add the ownership check (`employee_id` = caller, or caller is rank 12 / an agency doctor with `can_issue_medical_certificate`), otherwise simply opening the route leaks every certificate in the resort. Add a test for owner, other employee, clinic and agency doctor.

#### H5. A treatment can be attached to any appointment, any number of times, and it moves that appointment to "Treatment"
**Severity:** High.
**Affected:** `CC:803-814` (validator checks the patient and category only), `CC:885-894`.
**Trigger (run):** as the clinic employee: (a) `employee_id=179, appointment_id=49` where appointment 49 belongs to employee 170 and is Pending: success, appointment 49 becomes `Treatment`; (b) `appointment_id=46` which was **Rejected**: success, 46 becomes `Treatment`; (c) two treatments for appointment 50: both saved (2 rows). A Pending appointment also goes straight to Treatment, skipping Approved.
**Expected / Actual:** rule 4 (same person, appointment must be Approved) / no check at all, and the step map in `appointmentStatusUpdate` (`CC:748-753`) is bypassed.
**Root cause:** `treatmentAdd` writes the appointment status itself and never reuses the transition rules.
**Suggested fix:** validate that the appointment belongs to `employee_id` and the resort and is Approved; refuse a second treatment for the same appointment (or allow follow-ups only as a new version, see H9); move the transition rules into one method both endpoints call.

#### H6. A medical certificate has almost no checks, and a missing appointment id crashes after the file is stored
**Severity:** High.
**Affected:** `CC:1203-1213` (validator), `CC:1234-1244`, `CC:1297-1304`, `CC:1312`, `CC:1335`.
**Trigger (run), clinic employee, `employee_id=179`, `leave_request_id=299` (an Approved sick leave on 2026-07-08):** `start_date 2026-12-10, end_date 2026-12-01`: saved; `2026-12-01` to `2026-12-30` (far outside the leave): saved; the same leave again: saved, 3 certificates now exist for one leave; `appointment_id=999999`: reply `Server error` (null property write is an `Error`, not caught, after the attachment was already uploaded); `appointment_id=48` (employee 170's appointment): saved and appointment 48 becomes `Medical Certificate` without a treatment; a certificate on employee 170's Pending **Emergency** leave (not sick): saved. The date fields are only `required`, `appointment_category_id` is not checked against the resort, and a certificate for an Inactive employee reaches `$empIdFetch->Emp_id` on null after the upload (code only).
**Expected / Actual:** rule 5 / none of these is refused.
**Root cause:** the validator has no date, ownership, status or uniqueness rules, and the appointment/leave statuses are not read.
**Suggested fix:** validate `date`, `after_or_equal`, dates inside the leave, leave type and status, one active certificate per leave (supersede and keep the old row), appointment belongs to the same person and is in Treatment, category belongs to the resort; upload only after validation and delete the stored file on failure; notify the employee (see M5).

#### H7. Clinical notes are silently cut at 191 characters
**Severity:** High.
**Affected:** `database/migrations/2025_05_20_100545_create_clinic_treatment_table.php:24-25` (`treatment_provided`, `additional_notes` are `string`), `2025_05_21_103054_create_clinic_medical_certificate_table.php:26` and `2025_05_15_115130_create_clinic_appointment_table.php:24` (`description`); `config/database.php:59` (`'strict' => false`, SQL mode `NO_ENGINE_SUBSTITUTION`).
**Trigger (run):** a 500-character `treatment_provided` and `additional_notes` are saved and read back as exactly 191 characters, with a success reply and no warning. The same applies to the certificate description and the employee's appointment description.
**Expected / Actual:** rule 6 (no length cut) / the end of the doctor's note is lost; the doctor is told it was saved.
**Root cause:** `varchar(191)` columns plus non-strict MySQL, which truncates instead of failing.
**Suggested fix:** a migration to `text` for the three columns, a maximum length validation in the controller (for example 5,000) with a clear error, and turning strict mode on in a controlled change (this audit saw it off in `config/database.php`; check production's `sql_mode`).

#### H8. Treatment and certificate files cannot be opened
**Severity:** High.
**Affected:** `CC:1132-1140` (`treatmentDetails`), `CC:1370-1375` (`medicalCertificateDetail`), `config/settings.php` keys `clinicTreatmentAttachments`, `clinicMedicalCertificateAttachments`; the correct resolver already exists at `CC:68-91` (`resolveClinicAttachments`).
**Trigger (run):** a treatment with `xray.pdf` and a certificate with `mc.pdf` were saved. `treatmentDetails` returned `http://localhost/uploads/clinic_treatment_attachments/87fca1b014/DR-5/{"Filename":"xray.pdf","Child_id":355}` and `medicalCertificateDetail` returned `http://localhost/uploads/clinic_medical_certificate/87fca1b014/DR-10/{"Filename":"mc.pdf","Child_id":358}`: a public path with the stored JSON text pasted on the end.
**Expected / Actual:** a working link to the (encrypted) file / a link that cannot work on any disk, and on production (Wasabi) the whole `uploads/` path does not exist.
**Root cause:** these two methods still use the old "public folder + file name" pattern from before files moved to `Common::AWSEmployeeFileUpload`/`StorageHelper` (hard invariant 2). `appointmentDetails` was fixed, these two were not.
**Suggested fix:** use `resolveClinicAttachments` in both methods (treatment attachments are one object per row, certificate attachment is one object in the column).

#### H9. Agency doctors leave no author on their records, and an edit erases the old text
**Severity:** High.
**Affected:** `Models/ClinicTreatment.php:18-26`, `Models/ClinicAppointment.php:18-26`, `Models/ClinicMedicalCertificate.php:17-32` (`$user = Auth::guard('api')->user() ?? Auth::guard('resort-admin')->user()`, and `modified_by` is set only when the row does not exist yet), `CC:1181-1182`.
**Trigger (run):** an agency doctor adds a treatment and a certificate: `created_by = 0` and `modified_by = 0` on both rows (the guard `temp-clinic-doctor` is never read; the columns are `NOT NULL` and strict mode is off, so 0 is stored). When the clinic employee updates a note the old text is overwritten, and `modified_by` is not touched even then.
**Expected / Actual:** rule 6 (author on every record, every version kept) / no author for agency doctors, no history for anyone.
**Root cause:** the audit columns assume the two employee/admin guards; there is no author column that can point at an agency doctor, and no version table.
**Suggested fix:** add `author_type`/`author_id` (employee, resort admin or agency doctor) and a `clinic_treatment_versions` table (text, author, time); set both author and modifier on every write; show "written by" in the clinic app.

#### H10. Nobody can tell who opened a medical record, and exited employees' records stay open to all clinic users
**Severity:** High.
**Affected:** `CC:959-1078` (`medicalHistoryDetails`), `CC:932-957`, `CC:1080-1153`, `CC:1344-1384`; `Models/*` (no access log table); no clinic code in the exit flow (no match for "clinic" under `Http/Controllers/Resorts/People`).
**Trigger (run):** the agency doctor (all four permissions) opens the history of employee 179 (the HR head) and of employee 204 (status `Inactive`, an exited person) and gets name, date of birth, gender, personal phone, treatments and notes. Nothing is recorded anywhere.
**Expected / Actual:** rules 2, 7 and 8 / unlimited reads, no trace, no exit handling.
**Root cause:** there is no access log and no retention or exit rule for clinic data.
**Suggested fix:** an access table (viewer type/id, patient, record type/id, time, ip) written by every clinic read and a read-only HR screen; at exit set the records read-only and clinic-only; schedule the 7-year purge (see N1, N3).

---

### 5. Medium

#### M1. Appointment steps allow empty jumps, and there is no cancel for the patient
**Affected:** `CC:748-753` (step map), `CC:765-766`, `R` (no patient cancel route; `grep` finds none).
**Trigger (run):** appointment 48 goes Pending, Approved and then `Treatment` through `appointmentStatusUpdate` with **no treatment row**, and `medicalCertificateStore` sets `Medical Certificate` on whatever status the appointment has (`CC:1297-1304`, no status check) **(code only for the Pending case)**. An Approved appointment has no way out except Treatment (Approved to Cancel is refused). A rejection has no reason field.
**Expected / Actual:** rule 4 / see left.
**Fix:** one transition method, "Treatment" only when a treatment exists, "Medical Certificate" only when a certificate exists, add Approved to Cancel (reason), employee cancel/reschedule endpoints, a `status_reason` column.

#### M2. Booking input is not validated
**Affected:** `CC:172-176`, `CC:214-220`, `CC:229-238`.
**Trigger (run):** `date=abc, time=xx` gives `Server error` (`Incorrect DATE value: 'abc'`); `date=2019-01-01` is accepted; `appointment_category_id=21` (a category of another resort) is accepted and stored; booking the same date, time and category as an Approved appointment succeeds (the duplicate check is only for Pending). There is no clinic-hours or slot-capacity check.
**Expected / Actual:** a clear 400 for each / stored or 500.
**Fix:** `date|after_or_equal:today`, `date_format:H:i`, `exists` on the category with the resort filter, duplicate check for Pending and Approved, and a slot rule agreed with the clinic.

#### M3. Appointment attachments: duplicates, silent drops and the wrong folder
**Affected:** `CC:242-265` (and the same pattern in `CC:846-883`, `CC:1250-1275`).
**Trigger (run):** two valid PDFs: one row holds `[a]`, the next holds `[a, b]`; the details screen lists `a.pdf` twice and `b.pdf` once (`$imagePaths` is not reset and one row is written per file). A file that is refused (the loop `break`s) is dropped while the reply is "Appointment created successfully". Files go to the sub-folder `IncidentAttatchements` (copy of the incident code). In `treatmentAdd` and `medicalCertificateStore` a failed upload returns inside the open transaction, so the earlier files stay stored with no row pointing at them.
**Expected / Actual:** one row per file, a clear error, the clinic folder / see left.
**Fix:** build the list first and write one row per file, report a failed file, use a clinic sub-folder, roll back and delete stored files on failure.

#### M4. Certificate dates are missing in both history lists
**Affected:** `CC:1032-1049`, `CC:1414-1431` (the map reads `$item->date` and `$item->time`, which the certificate table does not have; it has `start_date` and `end_date`).
**Trigger (run):** the certificate row in the history is `{"…","date":null,"time":null,"description":"rest","type":"medical_certificate"}`. The list is sorted by date, so certificates sort first, and the screen cannot show when someone was certified unfit.
**Expected / Actual:** start and end date shown / `null`.
**Fix:** return `start_date`, `end_date` (and use the start date for sorting).

#### M5. Notifications are wrong or missing
**Affected:** `CC:776` (`'Your appointment request is' . $newStatus` gives "is Approved" as "isApproved"), `CC:1306-1326` (certificate), `CC:270-282`, `CC:902-914`.
**Trigger (run / code):** the status text has no space; "Appointment Cancel" is the title for a cancel; issuing a certificate notifies only the pending approvers of the leave, **not the employee**; agency doctors are never told of a booking (see H2); the notification call sits inside the database transaction with no try/catch in `appointmentStore`, so a push failure cancels the booking (CLAUDE.md checklist item 4) **(code only)**.
**Expected / Actual:** rule 5 (employee told), clear texts, a failed push never undoes the booking / see left.
**Fix:** fix the text, notify the employee on certificate and on every status change (including the reason), wrap notifications in try/catch after the commit.

#### M6. Dashboards count and list the wrong things
**Affected:** `CC:308-310`, `CC:461-463`, `CC:503-511`, `CC:646-667`.
**Trigger (code only):** the employee's "upcoming" count includes Cancelled and Rejected appointments; the clinic's "upcoming" count does the same; "Recently approved" is "the first two non-cancelled appointments ordered by oldest date", with no date or status filter, so it shows old items; `appointmentAndLeaveList` returns every appointment the resort has ever had on every refresh (no date range or limit).
**Expected / Actual:** counts of live appointments, a recent list, a bounded list / see left.
**Fix:** filter by status and date, add pagination or a date window.

#### M7. The history list shows an arbitrary row per person
**Affected:** `CC:939-943` (`groupBy('clinic_treatment.employee_id')` while selecting every treatment column).
**Trigger (code only):** each person is shown with one random treatment row (including its notes). Under MySQL's `ONLY_FULL_GROUP_BY` the query fails. People with only a certificate are not listed because the query starts from treatments.
**Expected / Actual:** one line per patient with the latest visit / see left.
**Fix:** select the patient and aggregate (`max(date)`, count), or start from a distinct patient list.

#### M8. The GM can manage agency doctors, the decision is HR only
**Affected:** `TD:30-35` (`Common::hasFullDataAccess()`), `Common.php:6695-6720` (full access = master admin, GM, HR).
**Trigger (run):** the GM (258) opens the page; the F&B head and a line employee get 403.
**Expected / Actual:** rule 9 (HR head and platform owner) / HR head, HR EXCOM, GM and master admin.
**Fix:** use the HR-head check used for other HR-only screens (`Common::isHR` style) and keep master admin; also check the sidebar page permission matches.

#### M9. The "view history" permission shows the treatment notes
**Affected:** `CC:1012-1030`, `CC:939-943` (full note text in the list and the details) against `CC:1103` (`treatmentDetails` needs `can_manage_treatment`).
**Trigger (run):** an agency doctor with only `can_view_medical_history` reads `treatment_provided` and `additional_notes` of every treatment in `medicalHistoryDetails`, but `treatmentDetails` for the same record answers "Treatment not found".
**Expected / Actual:** one clear meaning for the permission / the two screens disagree. (The product owner decided that the doctor may see all patients, rule 9, so this is only about what each permission means.)
**Fix:** decide with the clinic what "view history" includes and apply it in both places; list the meaning on the HR form.

#### M10. Some failures are uncaught PHP errors, not clean replies
**Affected:** `CC:1312-1319`, `CC:1514-1523` (`$empIdFetch->Emp_id` after `where('status','Active')`), `CC:1473` (`EmployeeLeave::find` without resort), `CC:1302` (appointment null), `CC:212`, `CC:290`, `CC:923` (only `treatmentAdd` catches `\Throwable`).
**Trigger (code only):** a certificate or clinic leave action for an employee who is no longer Active dereferences null; `catch (\Exception)` does not catch an `Error`, so the user gets a plain 500 and the transaction is left to the connection to roll back.
**Expected / Actual:** a clear message / 500.
**Fix:** catch `\Throwable` everywhere in this controller, null-check the employee, add the resort filter to the leave lookup.

---

### 6. Low

#### L1. An agency doctor's end date can be set in the past or far ahead
**Affected:** `TD:58` (create: `after:today`), `TD:111` (update: `nullable|date`), `TCD:64-67` (`isActive`).
**Trigger (run):** update with `expires_at=2020-01-01` is accepted and the doctor is immediately inactive; an empty end date means no end.
**Fix:** same rule on update as on create, a required end date and a maximum (for example 12 months).

#### L2. The doctor login confirms a right password for an expired or deactivated account
**Affected:** `TA:35-50`.
**Trigger (run):** expired doctor with the correct password: "This account has been deactivated or has expired."; wrong password: "Invalid email or password."
**Fix:** return the same message for both and tell the doctor to contact HR in the email, not at login.

#### L3. An agency doctor's email can exist in only one resort
**Affected:** `TD:55` (`unique:temporary_clinic_doctors,email` across the whole table).
**Trigger (code only):** an agency that sends the same doctor to two resorts cannot use one email at both.
**Fix:** allow the same email per resort, or document that each resort needs its own address.

#### L4. "Doctor name" in the treatment details is the first clinic employee, not the author
**Affected:** `CC:1114-1128`.
**Trigger (code only):** with two clinic employees, or when an agency doctor wrote the treatment, the details show the first rank-12 employee's name.
**Fix:** return the author once H9 stores it.

#### L5. Roles are enforced only by the route, and old route blocks are still in the file
**Affected:** `CC:722-795` (`appointmentStatusUpdate`, `treatmentAdd`, `medicalHistoryDetails` have no role check inside), `R:537-548` (the old rank block; only `appointment-categories-store` and `clinic-staff-leave-action` are still live from it), `R:566-573` (comments describing a route that moved), `database` FK `clinic_appointment.doctor_id` `ON DELETE CASCADE` to `employees` (migration `2025_05_15_115130`, line 30).
**Trigger (run / code only):** calling `appointmentStatusUpdate` directly as employee 179 on employee 170's appointment returns success, so one mis-ordered `Route::` line would let any employee approve any appointment; no delete path for `Employee` exists today (none found), but deleting the clinic employee row would silently delete every appointment of that resort.
**Fix:** a one-line role check inside the manager-tier methods, remove the dead route block and stale comments, change the cascade to `restrict`.

---

### 7. New features (decided by the product owner)

#### N1. Medical access log with an HR review screen
Rule 8. A table written on every read of a history, treatment or certificate, and a read-only web page for the HR head with filters (doctor, patient, date). Never shows medical content.

#### N2. Treatment note versions
Rule 6. `clinic_treatment_versions` (text, author type and id, time) and a "history" view in the clinic app; no delete.

#### N3. Retention and purge
Rule 7. Mark records read-only and clinic-only when the employee exits, and a scheduled job (like `wisdom:sync-policies`) that purges after 7 years and writes a log line with what and when.

#### N4. Cancel and reschedule by the patient, cancel with a reason by the clinic
Rule 4. Employee endpoints and screens (cancel, reschedule), a `status_reason` column, and the notifications that go with them.

#### N5. HR certificate summary on the leave request
Rule 2. On the leave request screens (web and mobile) show "certificate issued, from date to date" for HR and managers, never the diagnosis; the same data feeds the clinic step of the leave.

---

## Module 13: SOS

Module file: `sos-audit.md`

Date: 2026-12-24. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 2 Critical, 10 High, 9 Medium, 4 Low, 5 new features.

**How findings were verified:** the real `API/SOSController`, `Resorts/SOS/ConfigurationController`, `Resorts/SOS/DashboardController`, `Resorts/SosReportController` and the SOS middleware and helpers were run against the local database (`newhr5656`) as the Security Manager (admin 568, employee 475), Security staff (569), the HR head (250), the GM (258), master admin (240), a line employee (admin 245, employee 174), team members (241, 248) and a second resort's data. The mobile methods were called with the `api` guard set, the web methods with the `resort-admin` guard. Every write ran inside a transaction that was rolled back (resort 26 afterwards: 14 SOS rows with the same statuses, 61 employee status rows, 32 timeline rows, as before; `git status` shows no change under `app`, `routes`, `database`, `config`, `resources`, `tests` or `public`). Points marked **(code only)** were read but not run. **Not tested:** the mobile app and Blade/JS screens, real push delivery (FCM) and the live broadcast channel, the web map, PDF/Excel export and the AI insight text of the reports, production data and production foreign keys.

**Short names used below** (all under `app/` unless a path is given)

| Short | File |
|---|---|
| `SC` | `Http/Controllers/API/SOSController.php` (1963 lines, mobile) |
| `DC` | `Http/Controllers/Resorts/SOS/DashboardController.php` (web dashboard, history, map) |
| `CF` | `Http/Controllers/Resorts/SOS/ConfigurationController.php` (web: teams, roles, types, contacts) |
| `RP` | `Http/Controllers/Resorts/SosReportController.php` (web reports) |
| `MM` | `Http/Middleware/EnsureSOSSecurityManagerAccess.php` (`sos.manager`) |
| `MS` | `Http/Middleware/EnsureSOSSecurityStaffAccess.php` (`sos.security`) |
| `CM` | `Helpers/Common.php` |
| `R` | `routes/api.php` |

---

### 1. Module overview and files audited

- **What the module is:** a panic button. An employee raises an SOS on the phone (`SC::SOSStore`), the Security Manager approves or rejects it and dispatches response teams (`SC::handleSOSActionWithTeam`), team members acknowledge, everyone reports Safe/Unsafe with a location, the manager closes it (`SC::completeSOSUpdateStatus`). The web side is a dashboard, live map, history and mass-instruction box for the Security Manager, HR and GM (`DC`), a configuration area (`CF`, Security Manager and master admin only) and eight reports (`RP`).
- **Statuses:** `Pending`, `Active`, `Drill-Active`, `Real-Active`, `In-Progress`, then closed: `Completed`, `Rejected`, `Drill-Completed`, `Drill-Rejected` (`CM:6542-6563`). Tables: `sos_history`, `sos_history_employee_status`, `sos_team_member_activity`, `child_sos_history`, `child_sos_history_status`, `sos_teams`, `sos_team_members`, `sos_role_management`, `sos_emergency_types`, `sos_child_emergency_types`, `sos_chat_messages`, `sos_mass_instructions`; contact numbers live in `resort_site_settings`.
- **Mobile routes (`R:586-628`):** about 20 employee routes with no role check (types, contacts, trigger, team list, safe status, locations, details, acknowledge, open SOS, chat, mass instructions); `sos.manager` group (`R:608-613`): dispatch, drill/real, complete, manager dashboard; `sos.security` group (`R:616-618`): security staff dashboard; history list and details are checked inside the controller (`SC:1050-1061`).
- **Who counts as "Security Manager":** an employee whose position title is exactly `Security Manager` (`MM:34-37`, `CM:12731-12742`, `CM:5278`, `DC:76-83`, `CF:47-52`, `SC:683-684`). Master admin passes the same checks.
- **Web routes (`routes/resort_route.php:2065-2112`):** configuration (roles, teams, members, emergency types, contact numbers), dashboard (list, view, archive, update status, team activity, employee safety, mass instruction, live map), and the report module (`RP`).
- **Broadcast:** `Events/SosTriggered` on the private channel `resort.{id}.sos`, authorised for Security Manager, HR/GM and master admin (`routes/channels.php:63-75`).

**Checked and working (no finding):**
- **Resort isolation of reads:** details, locations, team acknowledged, chat and history are resort-filtered and refuse another resort's SOS (a chat post on resort 34's SOS returns "SOS event not found."); the dashboard, view, map and filter methods filter by resort; `hasPendingSOS` is resort-scoped.
- **Role gates:** HR HOD, GM, Security staff and line employees get 403 from `CF`; the Security Manager and master admin pass. The HR HOD cannot archive an SOS or send a mass instruction ("Unauthorized action."). A line employee gets "Forbidden: Security access only" for the SOS history; Security staff can read it.
- **Dispatch:** an SOS is approved only once (`sos_approved_by` is checked), one `sos_history_employee_status` row is seeded for each of the 32 active employees, team activity rows are written for every dispatched member, and the initiator and team get notifications.
- **Reads that were already fixed:** a Pending SOS answers "waiting for the Security Manager" instead of "not found"; `Real-Active` is included in the open statuses.
- **Configuration notices:** every config change (team, role, type, contact numbers) tries to tell the affected people and the GM (but see H8 for who actually gets them).

---

### 2. Clarified business rules (decided by the product owner)

1. **Who decides:** the resort names its SOS approvers in the SOS configuration screen: one or more people (for example the Security Manager and a backup). All of them get the alert; the first to act wins. The job title is no longer used.
2. **No answer in time:** if no approver acts within 2 minutes (the delay can be changed in the settings), the alert is also sent to all Security staff and to the HR head (not to the GM). Security staff can see and acknowledge but cannot approve. The HR head (the head of the HR department) is given approve rights, which resolves the permission conflict.
3. **More than one SOS:** one live (approved) SOS at a time per resort, but a Pending alert never blocks a different place or type.
4. **Drill and real:** a drill stays a drill to the end (it ends as `Drill-Completed`), behaves the same as a real SOS everywhere, and the reports show real and drill separately and never mix them in response-time averages.
5. **Chat and instructions:** only the people involved can read or write them: the person who raised the SOS, the dispatched teams, the approvers, Security staff, the HR head and the GM; only while the SOS is live. A message shows the sender's real name and role.
6. **Closing:** before closing, the manager sees the counts (Safe / Unsafe / Unknown); if anyone is Unsafe or Unknown a short note is required. A closed SOS is final and can never be reopened (late acknowledgements are refused with a clear message). A Pending, never-approved alert can only be Rejected, and no "under control" message is sent for it.
7. **While an SOS is live:** it cannot be archived (only closed ones can, and archived ones are kept, never deleted); teams, roles, members and emergency types used by a live SOS cannot be deleted or changed; a mass instruction can be sent only for a live, approved SOS.
8. **Records and locations:** the incident record (who, what, when, times, teams, outcome, closing note) is kept 7 years. Each employee's own position and Safe/Unsafe answer is kept 1 year, then reduced to counts. Positions can be seen only by approvers, Security staff, the HR head and the GM, and only for that SOS.
9. **Reports:** approvers, the HR head and the GM see every SOS of the resort (not limited to one department). Approval time = trigger to the approver's decision; Response time = trigger to the first team member acknowledging; Resolution time = trigger to closed. Drills are shown separately.

---

### 3. Critical

#### C1. An employee of one resort can write into another resort's live SOS and alert that resort's teams
**Severity:** Critical.
**Affected:** `SC:492-587` (`SOSSafeStatus`), in particular `SC:520-531` (`updateOrCreate` on `sos_history_id` with no resort or status check) and `SC:539-573`; `CM:5455-5486` (`notifyEmployees` only checks that each id exists in `employees`, in any resort).
**Trigger (run):** employee 174 of resort 26 posts `POST sos/sos-safe-status` with `sos_history_id=<id of a resort-34 Active SOS>`, `status=Unsafe`, any address and coordinates. Reply: success, and a row `{sos_history_id: <resort-34 SOS>, emp_id: 174, status: Unsafe}` is added to that resort's safety list. Ten notifications are created, one of them for resort 34's dispatched team member, with the text "Dmitri Petrov reported Unsafe during an active SOS. Location: Kitchen" (a resort-26 employee's name and location sent to another resort). The ids are sequential, so they can be guessed. The same call works for any status, for a closed SOS (there is no status check) and for an id that does not exist at all.
**Expected / Actual:** the SOS must belong to the caller's resort and be live / it is written and notified across resorts. `SOSLocationUpdate` (`SC:620-623`) and `SOSAcknowledge` (`SC:973-977`, `1006`) have the same missing resort check on their last write.
**Root cause:** `SOSSafeStatus` never loads the SOS; the dispatched-team lookup trusts the posted id; `notifyEmployees` accepts any real employee id.
**Suggested fix:** load `SOSHistoryModel` with `resort_id` and a live-status filter first and refuse otherwise; make `notifyEmployees` also check that each id belongs to the resort it is given; add a test that posts another resort's id.

#### C2. In a resort whose security head is not titled exactly "Security Manager", an SOS goes to nobody and nobody can act on it
**Severity:** Critical.
**Affected:** `CM:12731-12742` (`findActiveSecurityManager`, `rp.position_title = 'Security Manager'`, `->first()`), `SC:178-200`, `MM:34-37`, `CM:5278`, `DC:76-83`, `CF:47-52`, `SC:683-684`.
**Trigger (local data):** resort 26 has one position `Security Manager`; resort 34 has only `SAFETY & SECURITY MANAGER` and resort 28 has both `Security Manager` and `SAFETY & SECURITY MANAGER`. In resort 34 an SOS is saved with the log line "no active Security Manager found … saved without push notification", nobody is told, the three approve/complete endpoints return 403 for everyone (`sos.manager`), and the whole web configuration page is closed to everyone but master admin. The employee gets "SOS Add Successfully" and believes help is coming. With two people holding the title only the first (`first()`) is alerted.
**Expected / Actual:** rule 1 (named approvers, all alerted) / one exact string.
**Root cause:** the role is derived from a free-text position title in six places that must all agree.
**Suggested fix:** store the approvers in a table (`sos_approvers`: resort, employee) edited in the SOS configuration screen, one helper (`Common::sosApproverIds`) used by the trigger, the middleware and the web checks; refuse the trigger (or alert HR and Security instead) when a resort has none, and tell the employee. Add the HR head's approve right (rule 2).

---

### 4. High

#### H1. An unanswered alert or a forgotten drill blocks every new SOS
**Severity:** High.
**Affected:** `SC:125-137`, `CM:6552-6563` (`activeSosForResort`: anything not closed, "Pending" included).
**Trigger (run):** the local database has `sos_history` id 459, status `Drill-Active`, dated 2026-08-18 and never closed. Employee 174 triggers an SOS: `409 SOS_ALREADY_ACTIVE` ("An SOS is already in progress"). After that stale row is closed, 174's own Pending alert makes employee 250's trigger refuse with the same 409 until a manager answers it. Two migrations (`2026_09_29_130000`, `2026_10_01_120000`) exist only to clean such rows by hand.
**Expected / Actual:** rule 3 (a Pending alert never blocks a different place or type; one live approved SOS) / any open row blocks the whole resort, a fire is refused because of an old drill.
**Root cause:** one global "active" check with no expiry and no difference between Pending and live, drill and real.
**Suggested fix:** block only a second approved/live SOS; let a Pending alert coexist; decide with the product owner how a forgotten drill ends (a visible close action and a warning in the manager dashboard) and show the blocker's id and age to the manager.

#### H2. There is no backup person and no escalation
**Severity:** High.
**Affected:** `SC:178-200` (one recipient), `CM:12731`, no scheduler entry for SOS in `Console/Kernel.php`.
**Trigger (run/code):** a Pending SOS sits unanswered; the only push goes to one device token at trigger time and nothing is sent later. A resort with no Security Manager sends nothing at all (C2).
**Expected / Actual:** rule 2 (after 2 minutes to Security staff and the HR head, who may approve) / never.
**Root cause:** the alert is sent once, inline, to one employee; there is no timer and the HR head has no approve right (`MM` and `SC` gate on the title only).
**Suggested fix:** a scheduled job every minute that finds Pending SOS older than the configured delay and not yet escalated, sends a siren push and in-app notice to Security staff and the HR head, marks `escalated_at`, and lets the HR head approve; add a setting for the delay.

#### H3. A late acknowledgement reopens a closed SOS
**Severity:** High.
**Affected:** `SC:973-977` (the lookup is the member's own `Unacknowledged` row, with no check of the SOS status), `SC:1006` (`SOSHistoryModel::where('id', …)->update(['status' => 'In-Progress'])`, no resort and no status filter).
**Trigger (run):** SOS 464 is approved with team 45 (members 241, 245, 248). Member 241 acknowledges (status `In-Progress`); the manager completes it (`Completed`); member 248, who never answered, acknowledges: reply success and the SOS is `In-Progress` again, and `activeSosForResort` returns it, so new alerts are refused (H1).
**Expected / Actual:** rule 6 (closed is final; late answers refused with a clear message) / reopened.
**Root cause:** the acknowledgement writes the SOS status unconditionally.
**Suggested fix:** require the SOS to be live in the same query, return a clear "this SOS is closed" message, move to `In-Progress` only from `Active`/`Real-Active`/`Drill-Active` and keep the drill mark (H4).

#### H4. A drill stops being a drill at the first acknowledgement, and no drill ever ends as a drill
**Severity:** High.
**Affected:** `SC:1006` (any acknowledgement sets `In-Progress`), `SC:1564` (`'status' => 'required|in:Completed'`) and `SC:1584`, `RP:156-185` and `RP:221-251` (reports count `Completed` as "resolved", with no drill column), `CM:6535-6545` (comment: "only SosReportController should ever split them apart").
**Trigger (run):** the manager marks an SOS `Drill-Active`, dispatches it as a drill, a member acknowledges (`In-Progress`), the manager completes it (`Completed`). The GM's executive summary then shows "Total 1, Resolved 1" for the drill. No mobile or web code path writes `Drill-Completed` or `Drill-Rejected` (the 11 `Drill-Completed` rows in the local data came from somewhere else, most likely the clean-up migrations).
**Expected / Actual:** rule 4 / the drill mark is lost and drills are counted as real resolved emergencies.
**Root cause:** the status column carries two meanings (phase and drill/real) and the acknowledgement overwrites it.
**Suggested fix:** add an `is_drill` flag set by the drill/real step and never changed; keep the status for the phase only; close as `Drill-Completed` / `Drill-Rejected` when the flag is set; report real and drill in separate columns.

#### H5. Any employee can read and write the chat of any SOS, and the message arrives as "Security Instructions" with the siren
**Severity:** High.
**Affected:** `SC:1810-1844` (`sosChatLogs`), `SC:1892-1961` (`sosSendChatMessage`; the only check is that the SOS is in the caller's resort, `SC:1910`), `SC:1944-1947`, `SC:1854-1885` (mass instruction history), routes `R:602-604`.
**Trigger (run):** employee 248, who is not the initiator or a manager, posts "Evacuate to the jetty now!" to SOS 464 (already closed): success; the push title is `Security Instructions` with `siren_sound`. Employee 247, who has nothing to do with the incident, reads the message (1 message returned).
**Expected / Actual:** rule 5 / anyone, any time, under a title that looks official.
**Root cause:** the chat endpoints check the resort only; the title is hard-coded.
**Suggested fix:** allow only the people in rule 5, only when the SOS is live; put the sender's name and role in the title instead of "Security Instructions"; apply the same limit to the mass-instruction history.

#### H6. The Security Manager's report is empty
**Severity:** High.
**Affected:** `RP:44-49` (constructor lets the Security Manager in), `RP:156-160` (`$scoped = Common::getScopedDepartmentIds()` then `whereIn('e.Dept_id', $scoped)` on the initiator's department).
**Trigger (run):** one SOS raised by an F&B employee. The GM's "executive summary" shows Total 1; the Security Manager's shows Total 0, the timeline and performance reports return no rows (the Security Manager's scoped department list is `[112]`, Security).
**Expected / Actual:** rule 9 (approvers, HR head and GM see the whole resort) / the manager sees only incidents raised by Security staff.
**Root cause:** the report reuses the department-scoping rule meant for HODs.
**Suggested fix:** skip the scope for `Common::canAccessSOS()` users (as the dashboard does) and cover it with a test for each of the three roles.

#### H7. The team form saves, or refuses, the wrong people
**Severity:** High.
**Affected:** `CF:55-66` (`foreignSosIds` checks the posted ids against `employees`), `CF:227-233` (team create), `CF:782-785` (member update), `resources/views/resorts/SOS/configuration/index.blade.php:59-61, 319-323` (the option value is the **resort admin** id), `Models/SOSTeamMemeberModel.php:41-48` (`emp_id` is a `resort_admins.id`), `SC:364-369` (the same join).
**Trigger (run):** as the Security Manager, creating a team with the HR head chosen from the list (value 250, the resort admin id) returns "One or more selected employees are not in this resort."; the same for the inline member change. Posting `179` (which only happens to be an employee id in resort 26) is accepted and saved as `sos_team_members.emp_id = 179`, a resort-admin id that belongs to nobody, so that "member" can never be alerted. All ten existing members in the local data (255, 260, 251, 241, 245, 248, 258, 259, 295, 295) are resort-admin ids, none of them an employee of resort 26.
**Expected / Actual:** the people picked are validated and saved / real picks are rejected, accidental ids are saved.
**Root cause:** the run-5 guard assumed employee ids; the table, the form and the dispatch code use resort-admin ids.
**Suggested fix:** validate against `resort_admins` (resort, active) in `foreignSosIds`, or better move the whole module to `employees.id` in one change with a migration, and add a test that creates a team through the form's real payload.

#### H8. Configuration notices go to people in other resorts, and not to the team members
**Severity:** High.
**Affected:** `CF:1268-1282` (`sosTeamMemberIds` returns `emp_id`, a resort-admin id, then `notifySosConfig` → `Common::notifyEmployees`, which expects `employees.id`), `CM:5455-5470`.
**Trigger (run):** the Security Manager deletes team 45 (members are resort admins 241, 245, 248). Notifications "The SOS team "Medical Team" has been deleted." are written for employees 241, 245 and 248, who belong to **resort 28**, plus the GM of resort 26; the real members get nothing. The same happens for role changes, type changes, member changes and team creation (`CF:317-326`).
**Expected / Actual:** the affected members of this resort are told / strangers in another resort are told.
**Root cause:** the id-domain mix of H7 plus the existence-only check in `notifyEmployees` (C1).
**Suggested fix:** map `emp_id` to `employees.id` through `Admin_Parent_id` before notifying (CLAUDE.md notification checklist, item 1) and make `notifyEmployees` check the resort.

#### H9. A live SOS can be archived, and its teams and types can be deleted during the emergency
**Severity:** High.
**Affected:** `DC:241-265` (`destroy` soft-deletes any status), `SC` queries (the model has `SoftDeletes`, `Models/SOSHistoryModel.php:11`), `CF:391-421`, `583-618`, `736-766`, `1147-1176` (no check for a live SOS), `DC:489-519`.
**Trigger (run):** the Security Manager archives a `Real-Active` SOS from the web: success; `activeSosForResort` then returns nothing, `employeeOpenSOS` answers "No open SOS found" on every phone, and a new alert can be raised. By code the same applies to deleting team 44 while it is dispatched (its members vanish from `sos_team_members`) or a role it uses.
**Expected / Actual:** rule 7 / allowed.
**Root cause:** no status check on archive or delete.
**Suggested fix:** refuse archive unless the status is closed; refuse delete/change of a team, role, member or type referenced by a live SOS (query `child_sos_history`, `sos_team_member_activity`, `sos_history.emergency_id`) with a clear message; keep archived rows readable by HR.

#### H10. Deleting an emergency type hides, or breaks, the incident history
**Severity:** High.
**Affected:** `CF:1147-1176` (hard `delete()`; `SOSEmergencyTypesModel` has no soft deletes), `SC:1073-1075, 1119-1121` (inner join to `sos_emergency_types`), `DC:150-152` (`$row->getSos->name`), `DC:170` (`$row->employee->resortAdmin->first_name`), migration `2025_05_02_145037_create_sos_history_table.php:33` (declares `onDelete('cascade')`, but the local database has **no** foreign key on `sos_emergency_types`).
**Trigger (run):** the Security Manager deletes emergency type 1 ("Fire"). Success. All 14 incident rows of resort 26 stay but now point to a type that does not exist (nothing was lost in the test because of the missing key). The mobile history and details inner-join the type, so those 14 incidents disappear from the history list; the web history table reads `->getSos->name` on null and fails. Where the production database does have the cascade the same delete would erase every incident of that type and its location rows.
**Expected / Actual:** rule 8 (incident record kept 7 years) / deletable.
**Root cause:** hard delete of a lookup row that history depends on, and a model-vs-database mismatch.
**Suggested fix:** soft delete (or "retired" flag) for types, left-join the type in every history query with a "(deleted type)" label, refuse delete when history exists, and check the production foreign keys.

---

### 5. Medium

#### M1. An SOS can be closed with no safety check and no note
**Affected:** `SC:1556-1633`.
**Trigger (run):** the manager completes an SOS with 31 of 32 employees still `Unknown`: success, no counts, no note, the "under control" message is queued for every other active employee (`SC:1614-1617`).
**Expected / Actual:** rule 6 / no warning.
**Fix:** return the Safe/Unsafe/Unknown counts first (a "confirm" step in the app), require `closing_note` when anyone is Unsafe or Unknown, store the closing person, note and time.

#### M2. Every approval message says "Fire"
**Affected:** `SC:335` (`"SOS {$sosStatus} : Fire. Please proceed to the nearest assembly point"`).
**Trigger (run):** an SOS of type `Security` is approved: the initiator's message is "SOS Active : Fire. Please proceed to the nearest assembly point".
**Expected / Actual:** the real emergency type / always Fire.
**Fix:** use `SOSEmergencyTypesModel::name` of the SOS.

#### M3. The first two timeline steps have no time and show "now"
**Affected:** `SC:337-340` (`ChildSOSHistoryStatus::insert([...])`, a raw insert that never fills `created_at`), `SC:1215-1217` (`Carbon::parse($m->created_at)`), `RP:150-153`.
**Trigger (run/data):** both `sos_activation` and `manager_acknowledgement` rows in the database have `created_at = NULL` (2 of 2); `Carbon::parse(null)` is the current time, so the history details show "activation" and "manager acknowledged" at the moment someone opens the screen. The reports fall back to the trigger time.
**Expected / Actual:** the real time / now.
**Fix:** write `created_at`/`updated_at` in the insert (or use `create`), and backfill from `sos_approved_time`.

#### M4. Report times do not mean what their names say
**Affected:** `RP:184-190` (`alertAt`), `RP:210-211` (`responseMin`), `RP:221-240`.
**Trigger (run):** an SOS triggered at T, approved at T+12, acknowledged at T+15, closed at T+35 shows "Average Response Time 12 min" (the time until the teams were notified, because the acknowledgement row has no time, M3) and "Resolution 35 min".
**Expected / Actual:** rule 9 (approval 12, response 15, resolution 35) / "response" is really "approval".
**Fix:** add approval time, measure response to the first team acknowledgement (`sos_team_member_activity.updated_at` where status is Acknowledged), exclude drills (H4).

#### M5. The trigger accepts any emergency type and any coordinates
**Affected:** `SC:107-118`.
**Trigger (run):** `emergency_id=99999` (no such type) with `latitude=999`, `longitude=-500` is saved as a Pending SOS (id 463); the web history later fails on the missing type (H10).
**Expected / Actual:** a type of the caller's resort and real coordinates / anything.
**Fix:** `Rule::exists('sos_emergency_types','id')->where('resort_id', …)`, numeric `between` rules for latitude and longitude.

#### M6. Dispatch is not atomic and trusts the team ids
**Affected:** `SC:244` and `SC:449` (the transaction is commented out), `SC:366`, `SC:374-407`, `SC:424-442`.
**Trigger (code only):** the status is saved first, then rows and notifications are written; a failure after the first save leaves an `Active` SOS with no team rows, and the `catch` calls `DB::rollBack()` with nothing to roll back. `team_id` is only `array`: ids of another resort's team are written to `child_sos_history`, and all pushes to every active employee are sent inside the request (the all-clear already uses `afterResponse`).
**Expected / Actual:** all or nothing, teams of this resort only / partial.
**Fix:** one transaction around the writes, `Rule::exists` on the team ids, send pushes after the commit or on the queue.

#### M7. A mass instruction can be sent for a closed or rejected SOS
**Affected:** `DC:489-519`.
**Trigger (run):** the Security Manager posts a mass instruction for a `Completed` SOS: success, saved and pushed to every active device (the validator only checks that the SOS exists in the resort).
**Expected / Actual:** rule 7 (live, approved SOS only) / any status.
**Fix:** require a live status, and show the manager how many phones will receive it.

#### M8. Live positions reach more people than the decided list
**Affected:** `SC:755-765` (a dispatched responder sees every employee's live position for that SOS; a department HOD sees the whole department), `SC:874-885`, `DC:586-674`.
**Trigger (code only):** any team member acknowledged on an SOS can read the name, photo, department and position of all employees in that SOS; a department HOD reads their department's positions.
**Expected / Actual:** rule 8 (approvers, Security staff, HR head, GM) / wider.
**Fix:** decide with the product owner what responders need to see (their own team and the initiator are enough), remove the HOD branch or restrict to Safe/Unsafe without a position.

#### M9. Nothing records who closed or archived an SOS
**Affected:** `SC:1584-1595` (no closer saved), `DC:254` (archive without a user), `CF` delete methods (no log).
**Trigger (code only):** `sos_approved_by` exists, but the person who closed the SOS, who archived it and who changed teams and roles during it is not stored anywhere.
**Expected / Actual:** an accountable trail for a life-safety record / none.
**Fix:** `closed_by`, `closed_at`, `closing_note`, `archived_by` on `sos_history`, and an audit row for configuration changes.

---

### 6. Low

#### L1. The map falls back to coordinates in India
**Affected:** `DC:580-581` (`22.31514320`, `73.14445130`).
**Trigger (code only):** an SOS saved without coordinates opens the map near Vadodara.
**Fix:** use the resort's own coordinates (`resort_geo_locations`) or hide the map.

#### L2. Old aliases and stale comments
**Affected:** `R:620-628` (six alias routes pointing to the same methods), `SC:1729-1733` and `SC:1683-1685` (comments describe a rank rule that no longer exists), `SC:1050-1061`.
**Trigger (code only):** the app has several URLs for the same call.
**Fix:** keep the URLs the mobile app really uses and delete the rest after checking the app.

#### L3. The web "drill or real" button changes whichever Pending SOS is newest
**Affected:** `DC:267-320` (`where status = Pending … latest()`).
**Trigger (code only):** the request has no SOS id; once rule 3 allows more than one Pending alert, it can change the wrong one.
**Fix:** pass and validate the SOS id.

#### L4. Emergency contact numbers are free text, and many loops query per row
**Affected:** `CF:84-116` (`string|max:20`, no format), `SC:1421-1479` (a query per team member inside the loop), `SC:1650-1664`.
**Trigger (code only):** any text can be saved as a police number; a large team means many queries.
**Fix:** a phone-format rule and a joined query.

---

### 7. New features (decided by the product owner)

#### N1. Named approvers and the HR head's approve right
Rules 1 and 2. A list of approvers in the SOS configuration screen (many people), used by the trigger, the middleware, the web checks and the notifications; the HR head can approve once the alert has escalated.

#### N2. Escalation after 2 minutes
Rule 2. A scheduled job and a configurable delay: alert Security staff (view and acknowledge only) and the HR head, with the siren; mark the SOS as escalated and show it on the dashboards.

#### N3. Closing screen
Rule 6. Counts of Safe / Unsafe / Unknown, a required note when anyone is Unsafe or Unknown, a clear refusal of late acknowledgements, and the closing person stored.

#### N4. Retention job
Rule 8. A scheduled command that, one year after an SOS, deletes each person's position and Safe/Unsafe answer and keeps the counts, and that never deletes the incident record before 7 years.

#### N5. Report rebuild
Rule 9. Real and drill in separate columns; approval time, response time and resolution time as defined; the same set of incidents for approvers, the HR head and the GM.

---

## Module 14: Accommodation, maintenance and housekeeping

Module file: `accommodation-audit.md`

Date: 2026-12-24. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 4 Critical, 7 High, 11 Medium, 3 Low, 6 new features.

**How findings were verified:** the real web controllers (`Resorts/Accommodation/*`), the mobile controllers (`API/AccommodationController`, `API/StaffAccommodationController`, `API/HousekeepingRequestController`) and the three scheduled commands were run against the local database (`newhr5656`) as the HR HOD (admin 250, employee 179), HR EXCOM (259), GM (258), F&B HOD (248), Commis (245, employee 174), Engineering EXCOM (295, employee 202), an Engineering line worker (296, employee 203), master admin (240) and, for housekeeping, resort 28's Housekeeping HOD (admin 490) and line workers (486, 488). Every write ran inside a transaction that was rolled back; uploads went to a throw-away local disk. Points marked **(code only)** were read but not run. **Not tested:** the mobile app and Blade/JS screens, real push delivery, PDF/Excel export and AI insight of the Accommodation report (`AccommodationReportController`), the HR/HOD dashboard tiles and their data, the bulk Excel templates, the occupancy alert service (`RoomOccupancyAlert`), the onboarding accommodation screen, production data and production foreign keys.

**Short names used below** (all under `app/` unless a path is given)

| Short | File |
|---|---|
| `WA` | `Http/Controllers/Resorts/Accommodation/AssignAccommodationController.php` (web assign / move) |
| `WM` | `Http/Controllers/Resorts/Accommodation/MaintananceContorller.php` (web maintenance requests) |
| `AD` | `Http/Controllers/Resorts/Accommodation/AccommodationDashboardController.php` |
| `CC` | `Http/Controllers/Resorts/Accommodation/ConfigrationController.php` (buildings, rooms, types, categories) |
| `IC` | `Http/Controllers/Resorts/Accommodation/InventoryController.php` |
| `AM` | `Http/Controllers/Resorts/Accommodation/AccommodationMasterController.php` |
| `HW` | `Http/Controllers/Resorts/Accommodation/HousekeepingRequestController.php` (web) |
| `EV` | `Http/Controllers/Resorts/Accommodation/EventController.php` (calendar) |
| `MA` | `Http/Controllers/API/AccommodationController.php` (3382 lines, mobile) |
| `SA` | `Http/Controllers/API/StaffAccommodationController.php` (mobile, requester side) |
| `HA` | `Http/Controllers/API/HousekeepingRequestController.php` (mobile) |
| `CM` | `Helpers/Common.php` |
| `ESC` | `Console/Commands/AccommodationEscalationReminder.php` |
| `HOLD` | `Console/Commands/NotifyMaintenanceHoldExpiry.php` |

---

### 1. Module overview and files audited

- **Beds.** Rooms are `available_accommodation_models` (`RoomType` = the rank the room is meant for, `blockFor` = Male/Female, `Capacity`); each bed is a row in `assing_accommodations` (`emp_id = 0` means empty). HR assigns on the web (`WA::AssignAccommodationToEmp`, `WA::MoveToNext`) or on the phone (`MA::assignAccommodationToEmp`, `MA::moveAccommodationForEmp`). History goes to `transfer_accommodations` through `CM::recordAccommodationHistory`. An exited employee's bed is released through the HR Yes/Keep decision (`ReleaseDecisionController`, command `accommodation:release-follow-up`, decided 2026-10-15).
- **Setup.** Buildings, floors, rooms, accommodation types, inventory categories and items (`CC`, `IC`); all HR-only through the `accommodation.hr` middleware (`CM::canWriteAccommodation`). Deleted setup goes to a trash table and can be restored.
- **Inventory.** `inventory_modules.Quantity` and `Occupied`; items are linked to rooms in `available_accommodation_inv_items`.
- **Maintenance.** A request (`maintanace_requests`) is raised by an employee on the phone (`SA::createMaintenanceRequests`, only if the employee has a bed) or by HR/HOD on the web (`WM::CreateMaintenanceRequest`). HR approves (phone `MA::handleMaintananceAction`, web `WM::HrForwardToHODManitenanceRequest`), the Engineering head assigns an engineer (`MA::engHODAssignEmployees`, web `WM::HodAssignToEmp`), the engineer accepts and completes (`MA::engDepartmentStaffMaintenanceReqAccept/Complete`), the Engineering head sends it to HR (`MA::engHODCompleteSendToHR`), HR sends it to the requester (`MA::completeTaskHRSendToStaffAccEmp`, web `AD::MainRequestForwordToEmp`), the requester confirms (`SA::completeTaskStatus`). The progress of each step is a row in `child_maintanance_requests` / `child_approved_maintanace_requests`.
- **Housekeeping.** Two systems side by side: the old schedules (`housekeeping_schedules`, `MA::houseKeepingAddSchedules` and the HR/HOD/employee methods around it) and the newer requests (`housekeeping_requests`, `HW`, `HA`) with Pending, Accepted, In-Progress, Completed or Not Completed.
- **Calendar.** `EV` shows maintenance requests; only master admin and HR/Engineering EXCOM, HOD or Manager may open it (`EV::mayViewCalendar`, decision 2026-12-07).
- **Scheduled commands (`Console/Kernel.php:41,42,58`):** `accommodation:escalation-reminder` 09:30 (overdue maintenance and room occupancy alerts), `accommodation:notify-maintenance-hold-expiry` 09:35, `accommodation:release-follow-up` 09:00.
- **Local data seen:** resort 26 has 160 beds in 57 rooms, 17 occupied beds, 44 maintenance requests (14 pending, 3 on hold, 16 closed and others), no Housekeeping department and no employee of rank 11 (Engineering Dept HOD) in any resort.

**Checked and working (no finding):**
- **Resort and role gates.** HR-only actions (setup, inventory writes, assign, forward, reject, hold) are refused for non-HR on the web and the phone, and a person cannot give or move their own bed (`WA:268-310`, `MA:1011-1021`, `MA:1196-1200`). HR cannot assign an Inactive employee on the web (the lookup returns "Employee not found").
- **Maintenance reads.** The request lists and detail pages go through `CM::scopeMaintenanceRequestsForViewer`; the web and phone reject a bed, room, building, employee or request of another resort in the main write paths (assign, move, forward, rejected request, hold, assign engineer on the web).
- **Housekeeping on the phone.** Accept, start and complete work only for the assigned worker (a different worker gets "Housekeeping request not found"); complete requires photos for Completed and a reason for Not Completed; only a Housekeeping line worker (not HOD/EXCOM) can be assigned.
- **Retention of releases.** An exited employee's bed is freed only after HR says Yes and the final settlement is finalized, with history and an HR notice (`ReleaseDecisionController::decide`, `CM:5552-5600`).
- **Setup validation that works.** Accommodation type names are unique per resort (`CC:262-275`); item codes are unique per resort (`IC:220-250`); escalation days and the default occupancy alert are range checked.

**Not traced:** the HR/HOD dashboard tile counts, `AccommodationReportController`, the legacy housekeeping HR to HOD to employee methods (`MA:1634-2230`), the bulk Excel import, the onboarding accommodation screen (`OnBoardingController::accommodationDetail`).

---

### 2. Clarified business rules (decided by the product owner)

1. **Engineering head:** the person who receives approved repair jobs is the Engineering department's EXCOM or HOD, found automatically (no special rank, no setting).
2. **Maintenance request steps (web and phone share one path):** Pending, then Approved and sent to the Engineering head, then Assigned to an engineer, then In-Progress, then Done awaiting the requester, then Closed. Reject only from Pending (reason required, requester told). Hold only from Pending or Approved (reason and date; the request returns to where it was). Closed or Rejected can never be reopened (raise a new request). HR can close a Done request on the requester's behalf only with a written reason. The calendar shows only approved, live work.
3. **Who is told:** a new request goes to the HR head and all HR staff and to the Engineering head; every step (approved, rejected with reason, held, assigned, started, done, closed) goes to the requester and to whoever holds the job. Neighbours in the building are told only when HR marks a request as a building-wide notice (then without the requester's text).
4. **Bed rules:** taking an occupied bed is refused (move the occupant first); a male/female mismatch with the room is refused; a rank mismatch is allowed only for HR with a written reason stored in the history. The same rules apply on the web and phone, for assign and move.
5. **Who may be housed:** Active employees and Onboarding employees who have a start date. Offboarding employees keep their bed but cannot be given a new one or moved. Inactive employees cannot be assigned (their bed follows the existing Yes/Keep release decision).
6. **Deleting or shrinking setup:** an accommodation type, building, floor, room or bed cannot be deleted or reduced while anyone lives there or an open maintenance or housekeeping request points to it; the screen says who to move first. Empty ones can be deleted (restorable). Changing a room's gender or rank while occupied needs the occupants moved first.
7. **Inventory "In use":** the number of units placed in rooms, calculated automatically; moving people never changes it; nobody types it by hand; quantity cannot go below what is in use or below zero; a one-time correction recalculates every item from the rooms.
8. **Housekeeping:** one system (the requests system; old schedules are migrated, then retired). Steps: Pending, Accepted, In-Progress, Completed (photos required) or Not Completed (reason required). A Not Completed task goes back to the HOD, who reschedules it (it becomes Pending again, same or different worker). Only the assigned worker completes; the HOD can only cancel with a reason. Open tasks of an exited or inactive worker return to the HOD automatically and the HOD is told. Past dates are refused and the room must exist in the resort.
9. **Reminders and auto-close:** overdue reminders only for approved, live requests (not Rejected, On-Hold or Closed), repeated every escalation period to HR, the Engineering head and the assignee, and also to the GM after two periods. A finished repair that the requester has not confirmed within 3 days closes itself, noted "auto-closed, no reply", and the requester is told.

---

### 3. Critical

#### C1. Deleting an accommodation type erases every room of that type, every bed in them, and the people housed there
**Severity:** Critical.
**Affected:** `CC:391-410` (`Accommodationdestory`: a bare `AccommodationType::...->delete()`), database foreign keys `available_accommodation_models.Accommodation_type_id -> accommodation_types` (CASCADE), `assing_accommodations.available_a_id -> available_accommodation_models` (CASCADE), `available_accommodation_inv_items.Available_Acc_id -> available_accommodation_models` (CASCADE).
**Trigger (run):** as HR HOD, delete accommodation type 13 (used by 4 rooms with 8 occupied beds). Reply: success "Category Delete Successfully". Afterwards the 4 rooms are gone, the 8 occupants have no bed (the resort's occupied beds went from 17 to 9), no history row was written, nobody was notified and nothing went to the trash table (the type delete has no `trash()` call, unlike the room, building and floor deletes).
**Expected / Actual:** rule 6 (cannot be deleted while in use) / silent mass deletion.
**Root cause:** the delete has no in-use check and the schema cascades through rooms, beds and item links.
**Suggested fix:** refuse delete while any room uses the type (or any bed is occupied) and list the rooms; change the foreign key to `restrict`; use the trash/restore pattern the other deletes use.

#### C2. Assigning or moving someone onto an occupied bed silently throws the occupant out
**Severity:** Critical.
**Affected:** `WA:319` (`$bed->update(['emp_id'=>$emp_id,...])`, no check that `emp_id` is 0), `WA:612` (`MoveToNext`, same), `MA:1036-1044` (`assignAccommodationToEmp` only checks that the **employee** has no bed, not that the **bed** is free), `MA:1215` (`moveAccommodationForEmp`).
**Trigger (run):** (web assign) as HR HOD, `AssignAccommodationToEmp` with bed 1 (held by employee 173) and employee 199: success; bed 1 now holds 199, employee 173 has no bed, no history row, no notice. (Web move) employee 180 moved onto bed 6 held by 189: success, 189 loses the bed. (Phone assign) employee 170 onto the bed held by 171: success, 171 unhoused. (Phone move) employee 187 onto the bed held by 176: success, 176 unhoused. Two HR users saving the same free bed at the same moment can also both succeed (no transaction lock, `WA:301-322`).
**Expected / Actual:** rule 4 (taken bed refused) / allowed on all four paths.
**Root cause:** the endpoints validate the ids only for resort and existence, and write `emp_id` unconditionally; the screens hide full beds but the API does not enforce it.
**Suggested fix:** inside a transaction, `lockForUpdate` the target bed and refuse unless `emp_id = 0`; one shared method (`Common::assignBed`) for the four paths that also applies H2 rules and writes history.

#### C3. No employee has the Engineering Dept HOD rank, so approving a repair on the phone is impossible
**Severity:** Critical.
**Affected:** `MA:2474-2480` (`->where("employees.rank", 11)->first()`), `Routes api.php:366-373` (`check.rank:EDHOD`), `config/settings.php` `Position_Rank` 11 = `EDHOD`, `MA:3027`, `MA:3151` (`where('rank','11')`).
**Trigger (run):** employees of rank 11: none in any resort (query of `employees` by rank). As HR HOD on the phone, `handleMaintananceAction` with `action = Approved` on a pending request returns "No Engineering Department Head is configured for this resort...". The six Engineering-HOD mobile routes (`engi-department-hod-*`) are unreachable for everyone, because the middleware (`Http/Middleware/CheckUserRankForAPI.php:35-60`, read, not run) lets in only rank 11 (EDHOD); the real Engineering head is an EXCOM (rank 1) or HOD (rank 2).
**Expected / Actual:** rule 1 (Engineering EXCOM/HOD found automatically) / a rank nobody has.
**Root cause:** a special rank used as the identity of the Engineering head; the chain also stores "rank 11" in the child rows and looks it up later (C4).
**Suggested fix:** one helper `Common::engineeringHeadIds($resortId)` (Engineering department, rank 1 or 2, Active) used by the approve action, the six routes' check and the notices; stop using rank 11 in the child rows.

#### C4. A repair routed through the web stops after the engineer finishes: nobody is told and the requester cannot confirm
**Severity:** Critical.
**Affected:** `WM:382-392` and `WM:1219-1255` (web forward and assign write child rows with `rank = null`), `MA:3140-3180` (`engDepartmentStaffMaintenanceReqComplete`: `->where('rank', '11')` finds no child row, so nothing is created or sent), `MA:3240-3260` (`engHODCompleteSendToHR`: `where('rank','3')`), `AD:1417-1470` (web "send to employee" only flips a child row, sends nothing and leaves the request status alone).
**Trigger (run):** requester 245 raises a request; HR HOD forwards it on the web to Engineering employee 202 and assigns engineer 203 (the web child rows have `rank = null`); engineer 296 accepts and completes with a photo on the phone. Reply: "Complete the task successfully and assigned to the Head of the Engineering Department for the approval." Result: the request status stays `In-Progress`, no row in `child_approved_maintanace_requests`, 0 notifications, and the requester's confirm returns "Already complete the task".
**Expected / Actual:** rule 2 (one path for web and phone, requester confirms) / the job dies silently and the engineer is told it succeeded.
**Root cause:** the web and the phone use different child-row conventions; the completion step finds the next person only through a stored rank (11 for the Engineering head, 3 for HR; the HR head is rank 1 or 2).
**Suggested fix:** replace the child-row chain with one status column plus a `maintenance_request_events` log, and one service (`MaintenanceFlow::transition($request, $to, $actor)`) used by every web and phone action; notices go to the people the rules name (rule 3).

---

### 4. High

#### H1. Deleting a room, building or floor with people in it
**Severity:** High.
**Affected:** `CC:487-515` (`AvailableAccommodationDestroy`), `CC:1213-1245` (`BuildingDestory`), `CC:1380-1395` (`FloorAndRoomDestroy`).
**Trigger (run):** as HR HOD delete room 1 (4 occupants 173, 174, 180, 184): success; all four are unhoused, no history, no notice. Delete building 19: the building row is removed but its 2 rooms and 4 occupied beds stay in the database and every list that joins to `building_models` stops showing them (the master list shows 0 rooms) while the people still hold beds.
**Expected / Actual:** rule 6 / allowed.
**Root cause:** no occupancy check; the building delete does not touch `available_accommodation_models`.
**Suggested fix:** refuse while any bed is occupied or an open request points to the room/building; delete rooms with the building (or refuse while rooms exist); log who deleted.

#### H2. Gender, rank and status of the person are not checked when the bed is saved
**Severity:** High.
**Affected:** `WA:265-460`, `WA:463-640`, `MA:991-1150`, `MA:1151-1347` (no check against `blockFor`, `RoomType` or `employees.status`); the only filter is the list query `WA:121-125`.
**Trigger (run):** as HR HOD, assign male employee 199 to bed 7 of the Female-only room 201: success. Local data already shows the result: bed 1 (room for rank 6, Male) is held by a female employee; bed 30 (room for rank 8) is held by a rank 6 employee in status Onboarding; employees of rank 0 hold rank 6 beds. The web refused an Inactive employee ("Employee not found"); the phone assign (`MA:1031`) checks only the resort, so it accepts any status (code only).
**Expected / Actual:** rules 4 and 5 / unchecked.
**Root cause:** rules live only in the pick-list; the save endpoints trust the ids.
**Suggested fix:** the shared `assignBed` method of C2 checks `blockFor`, rank (override needs a reason stored in the history), status per rule 5, and building gender (`building_models.gender`).

#### H3. Inventory "In use" is counted twice and the web move corrupts it
**Severity:** High.
**Affected:** `CC:801-835` (`releaseRoomItems` / `reserveRoomItems`: In use = quantity placed in rooms), `WA:387` and `MA:1105-1115` (each assignment adds 1 per item), `WA:575-602` (web move decrements the **union** of the old and new room's items and never increments), `MA:1243-1250` (phone move decrements the old room, increments the new one), `CC:530-545` (`recalculateInventory`, commented out in the routes at `resort_route.php:834`).
**Trigger (run):** assigning one employee raised `Occupied` of 6 items by 1 each; a web move of employee 170 lowered 6 items by 1 each (including the new room's items). Local data: dustbin `Occupied` 14 of `Quantity` 10 and Standing Fan 10 of 1; wardrobe 28 in use against 35 computed. A new room then fails with "Insufficient inventory" because `reserveRoomItems` requires `Quantity - Occupied >= qty`.
**Expected / Actual:** rule 7 / three writers with different meanings.
**Root cause:** one column used for room placement and for each person's use, updated by hand on assign, move, unassign and release.
**Suggested fix:** compute In use from `available_accommodation_inv_items` (a view or a recount in the writers of that table only); remove the increments and decrements from assign, move, unassign and release; run a one-time recount.

#### H4. Maintenance steps can be skipped, repeated and undone
**Severity:** High.
**Affected:** `WM:364-405` (forward: no status check), `WM:758-806` (reject), `WM:808-905` (hold/close), `MA:2802` (`engHODAssignEmployees` only refuses "Assigned"), `WM:1219-1255`.
**Trigger (run):** (1) HR forwards a Closed request: success, status becomes `Open` and the date resets. (2) HR forwards a request to a **line worker** (employee 174): success, `Assigned_To` is that worker. (3) HR rejects a Closed request on the web: success, status `Rejected`. (4) HR presses Close on an `In-Progress` request: success, and the requester gets "Your maintenance request has been resolved and closed." (5) `engHODAssignEmployees` reopens a Closed/Rejected request to Assigned (code only). (6) `HodAssignToEmp` with no pending step returns "Request Assigned successfully" and does nothing (run, request 999999). (7) A request rejected on the phone cannot be rejected again ("Action can only be performed on Pending requests") but the web has no such guard.
**Expected / Actual:** rule 2 / any status to any status, web and phone different.
**Root cause:** each action updates the status without checking the current one; the phone and the web have separate rules.
**Suggested fix:** the single `MaintenanceFlow` service of C4 with an allowed-transition table.

#### H5. Wrong people are told, and the requester is not told on the phone
**Severity:** High.
**Affected:** `WM:285` and `WM:326` (`whereIn('rank', [3])` for HR), `SA:383` (only `FindResortHR`, a single person), `MA:2493-2560` (Rejected and On-Hold return without any notice), `WM:789` and `WM:884` (`sendPushNotificationForMobile([$raisedBy->device_token], ...)` passes the raw JSON string `["token"]` as if it were one token), `WM:804` and `WM:899` (`$msgF` undefined in the reject catch).
**Trigger (run):** (a) a request created on the web in resort 26 notified the creator and 4 neighbours but no HR user (resort 26 has 0 employees of rank 3; the HR head is rank 2). (b) On the phone, HR rejects request 1222 with a reason: status `Rejected`, notifications to the requester: 0. (c) A request raised on the phone notifies one HR person (employee 179) and not the other HR staff. (d) Device tokens are stored as `["token"]`, so the web reject and hold pushes use the wrong token format (other code uses `Common::decodeDeviceTokens`).
**Expected / Actual:** rule 3 / hard-coded rank and silent decisions.
**Root cause:** notification targets are coded per action with rank constants instead of one recipients helper.
**Suggested fix:** use `Common::getResortHrEmployeeIds`, the Engineering head helper of C3, and `Common::notifyEmployees` everywhere (CLAUDE.md notification checklist, items 2 and 5).

#### H6. A new request is pushed, with the requester's own words, to everyone in the building
**Severity:** High.
**Affected:** `WM:296-345` (`CreateMaintenanceRequest`: employees of the building, or floor, or room are all notified with `'New event in ' . $locationText . ': ' . $descriptionIssues`, plus a push).
**Trigger (run):** a web request for building A, floor 1, room 1 with the text "Please check, the roommate issue" created in-app notifications for the creator and 4 other residents (173, 174, 180, 184); with no room typed, every resident of the building is notified.
**Expected / Actual:** rule 3 (only the people involved; neighbours only on an HR building-wide notice, without the requester's text) / full text to every resident.
**Root cause:** the notification was built as an "event" broadcast.
**Suggested fix:** remove the resident broadcast from request creation; add an HR "building-wide notice" action with its own title and body.

#### H7. Housekeeping: the head can complete or undo a task without the worker, and a Not Completed task is a dead end
**Severity:** High.
**Affected:** `HA:317-378` (`updateStatus`: any of the five statuses to any other), `HA:380-445` (`assign`: resets to Pending only when the worker is **different**, `HA:411-419`), `HA:499-510` (`accept` requires Pending), `HA:515-584` (`complete`).
**Trigger (run, resort 28):** worker 393 marks a task Not Completed; the HOD reassigns the same worker (success) and the task stays `Not Completed`; the worker's accept returns "This task must be Pending before it can be moved to Accepted." The HOD sets a Completed status without photos (success), then sets it back to Pending: status `Pending` while `completed_at` keeps the old time. An Inactive assignee keeps the task assigned and Pending (no exit handling; no code in `CM` or the exit flow touches `housekeeping_requests`).
**Expected / Actual:** rule 8 / free status changes, no proof, no recovery.
**Root cause:** `updateStatus` is a general setter; the reassign logic assumes a different worker.
**Suggested fix:** an allowed-transition table; only the assigned worker completes (with photos); the HOD can cancel with a reason or reschedule (back to Pending); an exit hook returns open tasks to the HOD.

---

### 5. Medium

#### M1. Capacity, gender or rank of an occupied room can be changed
**Affected:** `CC:848-915` (`AvailableAccommodationUpdate`: no validation, writes `Capacity`, `RoomType`, `blockFor` directly).
**Trigger (run):** room 1 has 4 occupants; update with `Capacity = 1` and `blockFor = Female`: success; capacity 1 with 4 beds (only empty beds are removed), the four male occupants now live in a Female room.
**Expected / Actual:** rule 6 / allowed. **Root cause:** no check against occupants. **Fix:** refuse capacity below the occupied beds and refuse gender/rank changes while occupied; validate every field (`Rule::exists` for type, `integer|min:1`).

#### M2. The inventory screen accepts any number
**Affected:** `IC:469-492` (`Inventoryupdated`: no validation; `Occupied` can be set by hand; `Inv_Cat_id` not checked against the resort).
**Trigger (run):** `qty = -5`, `Occupied = 999`: success, stored as typed.
**Expected / Actual:** rule 7 / unvalidated. **Fix:** validate (`integer|min:0`, not below in use), drop the `Occupied` input, check the category belongs to the resort.

#### M3. Attaching amenities to a room trusts the item ids
**Affected:** `AM:562-600` (`AssignMoreAccommodationToEmp`: `$items` not validated; `foreach (null)` fails; item ids are not checked against the resort) (code only).
**Trigger:** post `InventoryModule[]` with another resort's item id: the link row is created, and the room then counts another resort's stock. With no items the request fails in the loop.
**Fix:** `Rule::exists('inventory_modules','id')->where('resort_id', ...)` and `required|array`.

#### M4. Web creation fails on a wrong date and on a missing request
**Affected:** `WM:186-187` (`DateTime::createFromFormat('d/m/Y', ...)` then `->format()`), `WM:758-790` (`HrRejeactedRequest`: `$mainRequest` not checked).
**Trigger (run):** `CreateMaintenanceRequest` with `date = 2026-12-30`: "Call to a member function format() on false" (an uncaught error, outside the `try`); `HrRejeactedRequest` with an unknown task id: "Call to a member function update() on null". The phone version was fixed for the same date problem (`SA:300-303`).
**Fix:** parse with a fallback and validate; load the request with a 404.

#### M5. The engineer assignee is not checked
**Affected:** `WM:364-392` and `WM:1219-1240` (the forwarded or assigned employee is only checked for the resort), `MA:2780-2840` (`assing_employee_id` not checked at all, not even the resort).
**Trigger (run):** HR forwards a request to a line worker of the F&B department (employee 174): success. (Code only: `engHODAssignEmployees` stores another resort's employee id in `Assigned_To` and sends them a mobile notice.)
**Expected / Actual:** the assignee must be Engineering staff of the resort / any id. **Fix:** restrict to active employees of the Engineering department of the same resort.

#### M6. Requests and tasks stay with people who have left
**Affected:** `CM:5552-5600` (`releaseAccommodationForEmployee` releases the bed only), no handling for `maintanace_requests.Assigned_To` or `housekeeping_requests.assigned_to_employee_id`.
**Trigger (run for housekeeping):** an assigned worker made Inactive keeps the Pending task; same for an engineer holding an Assigned or In-Progress repair (code only).
**Expected / Actual:** rule 8 (tasks return to the HOD) / stuck. **Fix:** an exit hook that reassigns or unassigns open work and tells the head.

#### M7. Reminders flag the wrong requests and fire only once
**Affected:** `ESC:38-70` (`whereNotIn('Status', ['Closed'])`, `whereNull('escalation_notified_at')`, then `escalation_notified_at = now()`), `WM:382` (forwarding resets `date`, so the age restarts).
**Trigger (run):** a 40-day-old Rejected request and a 40-day-old On-Hold request were both flagged "overdue" (escalation days 1 in resort 26); after the first reminder `escalation_notified_at` is set and the request is never reminded again.
**Expected / Actual:** rule 9 / wrong statuses, one reminder. **Fix:** live statuses only, store the last reminder time and repeat per period, add the GM after two periods, measure age from the request's own created date.

#### M8. A request put on hold comes back as "pending" and loses its place
**Affected:** `HOLD:36-60` (sets `Status = 'pending'` whatever it was before), `WM:808-905` (hold allowed in any status).
**Trigger (code only):** an Assigned or In-Progress request is put on hold on the web; on the expiry date it becomes `pending` again while `Assigned_To` and the child rows still point at the old chain, so the request needs approval again but looks assigned.
**Expected / Actual:** rule 2 (returns to where it was) / always pending. **Fix:** store the status before the hold and restore it.

#### M9. The requester can edit a request at any status, and priority and item are not validated
**Affected:** `SA:687-770` (`editMaintenanceRequests`: lookup by id, resort and requester only), `SA:281-330` and `WM:176-260` (`priority` is `required` but not `in:Low,Medium,High`; `item_id` not checked against the resort).
**Trigger (run):** a request created on the phone with `priority = "ZZZ-not-a-priority"` is stored with an empty priority (the database is not strict); `item_id = 99999` was accepted. (Code only: an edit of a Closed or In-Progress request moves its building and description.)
**Expected / Actual:** a fixed priority list, the item of this resort, edit only while Pending / unchanged / mismatch. **Fix:** validation rules and a status check on edit.

#### M10. The calendar shows unapproved and rejected requests and misses the first of the month
**Affected:** `EV:62-72` and `EV:104-111` (`whereNotIn('Status', ['Closed','On-Hold'])`), `EV:102` (`Carbon::now()->day(1)` keeps the current time of day).
**Trigger (run):** with one Pending, one Rejected and one Open request dated this month, the calendar returns all three; a request dated the 1st appears in the calendar but not in the side list (the list compares `date` to `2026-12-01 19:34:00`).
**Expected / Actual:** rule 2 (approved, live work only) / everything but Closed and On-Hold; first-of-month missing. **Fix:** filter to live statuses and use `startOfMonth()`.

#### M11. Housekeeping creation: past dates, unchecked building, and the old schedule system says "created" when it is not
**Affected:** `HW:106-112` (`scheduled_date => required|date` only; `building_id` only `required_without`, not `exists` for the resort), `HA:84-145` (phone request has no schedule), `MA:1525-1640` (`houseKeepingAddSchedules`), `MA:1560-1566` (duplicate check without `resort_id`).
**Trigger (run):** `houseKeepingAddSchedules` for a room that does not exist (floor 77, room 9999) returns "Housekeeping schedule created successfully." with `accomodation_data: null` and creates no row. (Code only: web store with a date in 2020 or a building of another resort is accepted; the web page itself was refused in resort 28 by the page permission.)
**Expected / Actual:** rule 8 / false success, past dates. **Fix:** retire the old system after migration; validate `after_or_equal:today` and the resort's building and room.

---

### 6. Low

#### L1. Local data that breaks the rules (cleanup before go-live)
**Affected:** `assing_accommodations` ids 1 and 30, and rank 0 occupants (ids 5392, 5393, 5426, 5427).
**Finding (data):** a female occupant in a Male room (bed 1), a rank 6 employee in a rank 8 room (bed 30), an Onboarding employee (481) holding a bed (rule 5 allows it only with a start date), 4 rank 0 employees in rank 6 rooms. Also inventory with In use above Quantity (H3).
**Fix:** one-time data review after the rule changes.

#### L2. Status words are spelled in different ways
**Affected:** `Assinged` / `Assigned`, `Resolvedawaiting` / `ResolvedAwaiting`, `pending` / `Pending` across `WM`, `MA`, `SA`, `AD`, `HOLD` (for example `MA:2802` tests `Assigned`, child rows use `Assinged`).
**Finding (code only):** a typo in one string breaks a lookup silently; MySQL case-insensitivity hides some of them.
**Fix:** one constants class used by the state machine of C4.

#### L3. Small code errors
**Affected:** `WM:1254` (`DB::commit()` with no `beginTransaction()` in `HodAssignToEmp`), `WM:899` and `WM:804` (`$msgF` undefined), `MA:2493` (`status` vs `Status` attribute; works only because MySQL ignores case), `WA:354` (`$item->inventoryModule->id` without a null check).
**Fix:** tidy when the state machine replaces these methods.

---

### 7. New features (decided by the product owner)

#### N1. Engineering head helper
Rule 1. `Common::engineeringHeadIds($resortId)`: Active employees of the Engineering department with rank EXCOM or HOD; used by the approval action, the Engineering routes' check and every maintenance notice.

#### N2. One maintenance flow for web and phone
Rule 2. A status column with an allowed-transition table and an events log (who, from, to, reason, time); the web and phone call the same service; the calendar reads the same statuses.

#### N3. Notification rules and building-wide notice
Rule 3. A recipients helper for each step (HR, Engineering head, requester, assignee) and an HR action "send building-wide notice" with its own text.

#### N4. Strict housekeeping on one system
Rule 8. Migrate old schedules into requests, then retire them; an allowed-transition table; photos and reasons stored; an exit hook that returns open tasks to the HOD.

#### N5. Reminders and auto-close job
Rule 9. A scheduled job that repeats overdue reminders per period, adds the GM after two periods, and auto-closes a Done request after 3 days without the requester's reply (noted "auto-closed, no reply").

#### N6. Safe delete and recount tools
Rules 6 and 7. In-use checks on every setup delete and on capacity, gender and rank changes; a one-time command and then an automatic recount of every item's In use from the rooms.

---

## Module 15: Chat, notifications, announcements and calendar

Module file: `chat-notifications-announcements-calendar-audit.md`

Date: 2026-12-25. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 2 Critical, 6 High, 9 Medium, 4 Low, 6 new features.

**How findings were verified:** the real controllers were run against the local database (`newhr5656`) as the Commis (admin 245, employee 174), F&B HOD (248, employee 177), Engineering line worker (296), HR HOD (250, employee 179), HR EXCOM (259) and GM (258) of resort 26. Every write ran inside a transaction that was rolled back. Controllers were called directly, so route and controller middleware did not run; route middleware was read with the router. Points marked **(code only)** were read but not run. **Not tested:** the web chat screens and JavaScript, Pusher/websocket delivery, real FCM push delivery, file attachment storage, the super-admin broadcast banner, `ResortAllNotificationController` (manning and vacancy cards), the Learning/Incident/Compliance/Performance calendars, the Support chat (`SupportChatController`) and SOS chat (covered in Module 13), and production data.

**Short names used below** (all under `app/` unless a path is given)

| Short | File |
|---|---|
| `CH` | `Http/Controllers/API/ChatBoat/ChatController.php` (chat list, groups) |
| `CV` | `Http/Controllers/API/ChatBoat/ConversationController.php` (messages, receipts) |
| `EC` | `Http/Controllers/API/EmployeeChatController.php` (legacy chat) |
| `MA` | `Http/Controllers/API/AnnouncementController.php` (phone announcements) |
| `WA` | `Http/Controllers/Resorts/People/AnnouncementController.php` (web announcements) |
| `PC` | `Http/Controllers/Resorts/People/ConfigController.php` (announcement categories) |
| `IN` | `Http/Controllers/API/InAppNotificationController.php` (phone notification list) |
| `SS` | `Http/Controllers/Resorts/SitesettignsController.php` (web bell list, mark, delete) |
| `CAL` | `Http/Controllers/API/CalendarController.php` (phone calendar, events) |
| `BD` | `Http/Controllers/Resorts/Leave/DashboardController.php` (birthday button) |
| `CM` | `Helpers/Common.php` |
| `PUB` | `Console/Commands/PublishScheduledAnnouncements.php` |
| `CAP` | `Console/Commands/CalenderPushNotification.php` |

---

### 1. Module overview and files audited

- **Chat.** One chat system on the `conversation` table (individual and group, `chat_group`, `chat_group_member`, per-recipient `chat_message_read` receipts), served by `CH` and `CV` for both the phone (`api` guard) and the web (`resort-admin` guard, `routes/resort_route.php:2299-2313`). Sending a message writes the row, a receipt per recipient and a deferred push through `Common::notifyEmployees`. Group creation is limited by `CH::resolveChatGroupPermission` (GM, HR rank 3 and HR EXCOM/HOD resort-wide; other EXCOM, HOD and Finance own department only). A second, older chat (`EC`, table `employee_chat_messages`) is still routed at `routes/api.php:387-388`.
- **Announcements.** HR posts a congratulation for one employee (category, message, status Draft/Scheduled/Published, archive flag) on the web (`WA`); employees read the Published ones on the phone and can send a "congratulation" back (`MA`, table `announcement_notification`). `announcements:publish-scheduled` runs daily (`Console/Kernel.php:29`).
- **Notifications.** Rows in `resort_notifications` (one per recipient) written by `Common::nofitication` type 10, `sendMobileNotification` and `notifyEmployees`; read by the web bell (`CM::ResortNotification`, `SS`) and the phone (`IN`). The `resort-notifications.{resort}` channels carry the live bell updates.
- **Calendar.** The phone calendar (`CAL::eventsCalender`) merges the employee's own dates (leave, island pass, day off, duty roster, survey, learning, visa, passport, clinic and more) with company events (`events`, `child_events`) and public holidays. `CAL::managerDashboard` is the manager version. Events are created on the phone (`CAL::createEvent`, rank HR or HOD). Performance meetings also write rows into `events`.
- **Local data seen:** resort 26 has 6 announcements (all one category), 3 chat groups across the database, 20 events, 2,113 notifications and 36 chat-able employees (10 not Active).

**Checked and working (no finding):**
- **Chat isolation.** A recipient or group of another resort is refused ("Recipient not found"); a Commis cannot create a group; a head cannot add someone from another department; a member removed from a group loses access at once and the group disappears from their list; receipts show sent, delivered and read per member; no push goes to people who left (`CV:363`).
- **Notification ownership.** The phone list, mark-read and dismiss are limited to the caller's own rows (`IN::ownNotifications`); the web mark and delete are limited to the caller's own rows in their resort (`SS:304-330`, `SS:388-415`).
- **Calendar events.** An uninvited employee cannot see another event in the list or open its detail (403); the creator, the invited and HR can; invited people must be employees of the same resort (`CAL:122`).
- **Birthday wishes on the phone** only on the real birthday, one per sender per day, 1-300 characters (`IN:395-415`).
- **Announcement report** (`AnnouncementReportController`) is filtered by resort and department scope.
- **Broadcast channel authorisation** (`routes/channels.php`) is per user, per group membership and per resort.

**Not traced:** the items listed under "Not tested" above.

---

### 2. Clarified business rules (decided by the product owner)

1. **Manager calendar scope:** the HR department (EXCOM, HOD and staff) and the GM see the whole resort. Other EXCOM, HOD and Managers see only their own department's people. Everyone else (supervisors, line workers, Finance, clinic staff) is refused the manager view and sees only their own calendar.
2. **Events:** HR can invite anyone in the resort; a head can invite only their own department. Only working staff can be invited, nobody twice, no past dates, a valid time. The creator and HR can edit or cancel; invited people are told of every change.
3. **Event reminders:** fixed choices of 1 hour, 1 day or 1 week before (or none), sent automatically to every invited person and the creator; skipped when the event is cancelled; sent once per choice; when an event is moved the reminders follow the new time.
4. **Announcements on the phone:** employees see, open and congratulate only Published, non-archived announcements of their own resort. Drafts, Scheduled and archived posts are invisible to them. A person cannot congratulate themselves. Congratulating a post about a person who has left is blocked.
5. **Announcement go-live:** when an announcement goes live (published directly or by the schedule) **every working employee of the resort is notified, once**. (The same question also proposed: editing a live post never notifies again, only working staff can be featured, and a category cannot be deleted while announcements use it. The owner chose the whole-resort audience option; these three companion points were part of the recommended option and are recorded as the working assumption, to be confirmed with the owner.)
6. **Chat people:** the new-chat and group pickers list only Active staff (and Onboarding staff with a start date). Messaging someone who has left is blocked; their old threads stay readable but read-only. A message over 5,000 characters is refused with a message, not cut. The old rank-restricted chat is retired; everyone uses the one chat.
7. **Group chats:** a new member sees only messages sent after they joined; only members can open or post in a group; HR creators and admins can still add, remove, rename and delete groups. A removed member keeps no access; if re-added they see only messages from the new joining time.
8. **Birthdays:** the system sends one birthday notice each morning to the Active colleagues for every employee whose birthday it is (the person themselves and people who have left excluded). The manual web button is removed, or refused unless it is that person's real birthday and not already sent that day. Phone wishes stay as they are.
9. **Notifications in general:** a notification can go only to an employee of the same resort who is still working (Active, or Onboarding with a start date). Status values are limited to unread, read and deleted. Delete means "hide for you", the same on web and phone. Read and hidden notifications older than 90 days are cleared automatically; unread ones are kept.

---

### 3. Critical

#### C1. Any employee can open the manager calendar and see everyone's disciplinary, resignation and pay dates
**Severity:** Critical.
**Affected:** `CAL:858-1060` (`managerDashboard`), `routes/api.php:486` (no `check.rank` on the route; `create-event` at `:488-490` has it), `CAL:877-878` and `CAL:1036` (only rank HOD is scoped to subordinates).
**Trigger (run):** as the Commis (rank 6) and as an Engineering line worker, `POST /api/calendar/manager-dashboard` with `filter = yearly`. Reply: `success: true`, 545 rows about 30 different people, 29 of them sensitive (for example `{"emp_name":"Rani Khan","title":"Disciplinary","date":"2026-05-11"}`, `Employee Resignation`, `Salary Increment`, `Promotion Date`, `Incident Investigation Meeting`, advances on hold, visa and passport expiry). The GM and HR EXCOM get the same 545 rows; the F&B HOD gets 246 rows (12 people) and the HR HOD 133 rows (11 people).
**Expected / Actual:** rule 1 (HR and GM resort-wide, heads their own department, everyone else refused) / the same resort-wide data for every rank except HOD.
**Root cause:** the query set is built resort-wide and then narrowed only `if ($isHOD)`; no other rank is narrowed or refused, and the route has no rank middleware.
**Suggested fix:** add a rank/department gate (one helper, `Common::calendarScope($employee)` returning `all`, `department` or `none`) and refuse `none` with 403; use `getScopedDepartmentIds` for heads (invariant 5); keep the employee's own calendar as the only view for other ranks.

#### C2. Deleting one announcement category permanently erases every announcement that uses it
**Severity:** Critical.
**Affected:** `PC:167-200` (`categoryDestory`: a bare `AnnouncementCategory::...->delete()`, no in-use check), database foreign keys `announcement.title -> announcement_category` (CASCADE), `announcement_attachments.announcement_id -> announcement` (CASCADE), `announcement_notification.announcement_id -> announcement` (CASCADE).
**Trigger (run):** as the HR HOD, delete category 31 ("Employee of the Month"), used by all 6 announcements of resort 26. Reply: "Category Delete Successfully". Afterwards the resort has 0 announcements (was 6, including the 5 live ones), 0 congratulation rows, the phone list went from 5 posts to 0, and editing one of them returns "No query results for model Announcement". No archive copy, history row or notice remains.
**Expected / Actual:** rule 5 (a category cannot be deleted while announcements use it) / mass hard delete.
**Root cause:** no in-use check and a cascading foreign key; the category itself is also hard-deleted (no trash).
**Suggested fix:** refuse delete while any announcement (live, draft, scheduled or archived) uses the category and say how many; change the foreign key to `restrict`; offer rename or archive instead.

---

### 4. High

#### H1. The HR head sees only part of the resort on the manager calendar
**Severity:** High.
**Affected:** `CAL:877-878` (`$isHR` is true only for rank 3), `CAL:1032-1060`.
**Trigger (run):** the HR HOD (rank 2) is treated as a plain HOD and sees 133 rows about 11 people (their own subordinates); resort 26 has 0 employees of rank 3, so the HR branch never fires for anyone.
**Expected / Actual:** rule 1 (HR department resort-wide) / HR head limited to subordinates.
**Root cause:** HR is identified by the rank name `HR` instead of the HR department (`Common::isHRDepartment`).
**Suggested fix:** use the department test in the shared helper of C1.

#### H2. Drafts, scheduled and archived announcements are visible and congratulatable on the phone
**Severity:** High.
**Affected:** `MA:30-70` (`announcementListing`: filters only `status = Published`, `:42`), `MA:131-185` (`announcementDetail`: no status or archive filter), `MA:71-129` (`sendCongratulation`: none either).
**Trigger (run):** as the Commis: the phone list returned the archived post 62 (ids `66,65,64,62,61`); `announcementDetail` of Draft post 63 and of archived post 62 returned `success: true`; `sendCongratulation` on both succeeded; the featured employee (aid 260) congratulated their own post 61. The id is only `base64(id)`.
**Expected / Actual:** rule 4 / everything readable by number.
**Root cause:** none of the three methods checks `status` or `archived`; the self check does not exist.
**Suggested fix:** one query scope (`published()` = Published, not archived, same resort) used by the three methods; refuse when `employee_id` equals the caller.

#### H3. Group chats leak earlier messages to new members, and HR can read groups they are not in
**Severity:** High.
**Affected:** `CV:126-150` (`messageThread` returns every message of the group), `CV:64` and `CV:276` (`!$isMember && !isChatGroupAdmin`), `CM:5961-5977` (`isChatGroupAdmin`: the creator, or any HR employee when the creator is HR), `CH:404-455` (`addMember`, no joined-at limit), `routes/channels.php` `group.{id}` (members only, so live updates already follow membership).
**Trigger (run):** the F&B head created a group and posted "secret before join: salary talk"; a colleague added afterwards opened the group and received that message. A group created by the HR HOD: the HR EXCOM, who is not a member, opened it (`success: true`) and posted in it; the post created receipts only for the real members. A removed member was refused (correct).
**Expected / Actual:** rule 7 (only messages from the joining time; members only) / full history; any HR employee reads any HR-created group.
**Root cause:** the thread query has no lower bound; admin rights double as read and post rights.
**Suggested fix:** store `joined_at` per membership (already saved, `CH:304`, `CH:312`) and filter messages and unread counts by it; split "manage group" from "read group" so only members read and post.

#### H4. Event reminders are never sent
**Severity:** High.
**Affected:** `CAL:101-170` (`createEvent` stores `reminder_days` as typed), `CAP:42-91` (`links:calendar-push-notification`: filters `reminder_days LIKE '%-H%'` and matches `^(\d+)-H$`, the push call is commented out, and the method ends with `print_r(...); exit();`), `Console/Kernel.php` (no schedule for it), database column `events.reminder_days` (`int`).
**Trigger (run):** the command does not appear in `Kernel.php`; the column is an integer, so a value such as `1-H` cannot be saved (non-strict MySQL stores `abc` as `0`); stored values in the table are `0, 1, 2, 8`. No code path sends a reminder.
**Expected / Actual:** rule 3 (1 hour, 1 day, 1 week) / the form asks for a reminder that is never honoured.
**Root cause:** the command is unfinished debug code, unscheduled, and written for a value format the column cannot hold.
**Suggested fix:** store a fixed choice (`none`, `1h`, `1d`, `1w`), add a schedule that runs every few minutes and sends each reminder once (a `reminded_at` per choice), skip cancelled events.

#### H5. Creating an event has no validation or department limit
**Severity:** High.
**Affected:** `CAL:101-170` (`time` and `reminder_days` only `required`, `date` any past date, `employees.*` only existence in the resort, `:122`), `CAL:146-153` (child row and a push per employee, inside the transaction that also creates the event).
**Trigger (run):** as the F&B HOD: `date = 2020-01-01`, `time = "not-a-time"`, `reminder_days = "abc"`, `employees = [179, 204, 179]` (179 = HR head, 204 = Inactive employee, 179 twice). Reply: event created; stored `time = 00:00:00`, `reminder_days = 0`, 3 `child_events` rows and 3 notifications (179 invited and notified twice, the Inactive employee invited). A head can invite staff of any department.
**Expected / Actual:** rule 2 / accepted. If a push throws inside the loop the whole event rolls back (code only).
**Root cause:** loose validation; the invite list is client-supplied and never filtered by status, department or duplicates.
**Suggested fix:** validate date `after_or_equal:today`, `time` `date_format:H:i`, reminder `in:none,1h,1d,1w`; `array_unique` the list; filter by status; scope heads with `getScopedDepartmentIds`; send notifications after the commit.

#### H6. Announcements notify the wrong people, or nobody, when they go live
**Severity:** High.
**Affected:** `PUB:19-30` (marks Scheduled posts Published and sends nothing), `WA:183-250` (`store`: notifies only the featured person, `:231` and `:233-241`), `WA:299-360` (`update`: same notify block with a shifted argument list, `:348-356`), `CM:1809-1844` (`nofitication` type 10 argument order), `CM:12173` (`decodeDeviceTokens`).
**Trigger (run):** (1) A past-dated Scheduled post was published by the command and 0 notifications were created. (2) `update` of a live post wrote one `resort_notifications` row with `user_id = 0`, `module = ''`, `request_id = 189`: the employee id lands in `request_id` and the module name in `sendto`, so nobody is notified and a broken row is created on every save (the form can re-save a live post: the Edit button is hidden for Published but `update` has no status check, and it also lets a live post be turned back into a Draft). (3) `store` pushes `[$employee->device_token]`; `device_token` holds a JSON array string (`["token1","token2"]`), so the push is sent with a malformed token (other code uses `Common::decodeDeviceTokens`). (4) A Published post for an Inactive employee (204) was accepted and notified that Inactive employee.
**Expected / Actual:** rule 5 (every working employee told once at go-live, direct or scheduled; editing never notifies again) / only the featured person, only on direct publish, and on edit a broken row.
**Root cause:** the notification block is copied into `store` and `update` and was never added to the scheduler; `update` omits the fifth argument that `store` passes.
**Suggested fix:** one `Announcement::publish()` method (set Published, notify all working employees through `Common::notifyEmployees` with `$requestId` and `$pageId`, mark `notified_at`) called by `store`, the command and nothing else; `update` of a live post changes text only and never notifies.

---

### 5. Medium

#### M1. People who left can be listed and messaged
**Affected:** `CH:208-258` (`newChat`: no status filter), `CH:569-600` (`groupMemberCandidates`), `CH:358-402` (`newEmployeeList`), `CV:233-300` (`sendMessage`: only checks that the admin exists in the resort).
**Trigger (run):** the Commis's new-chat list holds 36 people, 5 of the 10 who are not Active; a message to the Inactive employee (admin 297) returned "Message sent successfully" and the sender sees it as sent, while the push is skipped (`CV:363`) so nobody ever reads it.
**Expected / Actual:** rule 6 / listed and accepted. **Fix:** filter the three pickers and refuse `sendMessage` for non-working staff; show old threads read-only.

#### M2. A long message is cut silently
**Affected:** `CV:242` (`message => nullable|string|required_without:attachment`, no `max`), `conversation.message` (`text`, 65,535 bytes), `config/database.php` (`strict => false`).
**Trigger (run):** a 70,000-character message returned success and `message` stored with 65,535 characters.
**Expected / Actual:** rule 6 (over 5,000 refused with a message) / silent cut. **Fix:** `max:5000` and a clear error.

#### M3. A second, older chat is still live and follows different rules
**Affected:** `EC:36-52` and `EC:78-92` (`restrictedRanks = [1, 2, 4, 8]`), `routes/api.php:387-388`, table `employee_chat_messages`; `CH`/`CV` read only `conversation`.
**Trigger (run):** the Commis to the F&B HOD through `chat/send-emp-message`: "Conversation between these ranks is not allowed." A line worker to a line worker succeeded and was stored in `employee_chat_messages` (ids 6 and 7); that table is not read by the main chat (code only).
**Expected / Actual:** rule 6 (one chat for everyone) / two stores, two rule sets. **Fix:** remove the two routes and the controller; migrate or archive the old rows.

#### M4. Notification helpers do not check the resort or the employee's status
**Affected:** `CM:10609-10640` (`sendMobileNotification`: `Employee::whereIn('id', ...)` only), `CM:5455-5476` (`notifyEmployees`), `CM:1809-1844` (`nofitication` type 10: `Employee::find($sendto)`).
**Trigger (run, proof of the status gap):** the birthday button (M6) created notifications for 10 non-Active employees. (Code only for the resort gap: an employee id from another resort passes the check and gets a row stored with the caller's `resort_id`.)
**Expected / Actual:** rule 9 / any existing id. **Fix:** add `where resort_id = $resortId` and `whereIn status` to the id lookup in the three helpers.

#### M5. Notification delete and status handling is inconsistent
**Affected:** `IN:344-400` (`deleteMessageRead` saves `$request->status` as typed, `:362` and `:376`), `IN:285-310` (`dismiss` sets `deleted`), `SS:388-415` (web delete is a hard delete), `IN:144` and `IN:239` (the 30-day filter on "update" notifications; `UPDATE_TTL_DAYS` at `:177`), `Console/Kernel.php` (no clean-up).
**Trigger (run):** `deleteMessageRead` with `status = zzz`, `module = other`: reply "Notification zzz Successfully"; stored status `''`, which no list shows, so the notice vanishes.
**Expected / Actual:** rule 9 / free-text status, web deletes for good while the phone hides, nothing is ever cleaned. **Fix:** `in:unread,read,deleted`, soft delete on the web, a scheduled clean-up of read/deleted rows older than 90 days.

#### M6. The birthday button on the web notifies everyone, any time, any number of times
**Affected:** `BD:1160-1213` (`sendBirthdayNotification`), `routes/resort_route.php:701`.
**Trigger (run):** the Commis presses it for employee 177 (birthday 19 August; the test day is 24 December). Reply: sent to 36 people; pressed again: 72 rows in total, 10 of them to non-Active employees. No birthday check and no limit; the phone version checks the real birthday and sends once a day.
**Expected / Actual:** rule 8 / sent on any day, to anyone, repeatedly. **Fix:** a daily scheduled command for real birthdays to working staff and remove the button (or add the birthday and once-per-day checks).

#### M7. Leave, island pass, learning and survey spans disappear in the middle months
**Affected:** `CAL:370`, `CAL:505` (leaves match only the month of `from_date` or of `to_date`), `CAL:384`, `CAL:519` (island pass), and the same pattern for learning and survey in the month/year branches.
**Trigger (run):** an approved leave from 2026-11-20 to 2027-01-05: November and January show it, December (the month in between) does not.
**Expected / Actual:** a span shows on every month it covers / only the two end months. **Fix:** compare overlap: `from_date <= end of month AND to_date >= start of month`.

#### M8. An event cannot be edited or cancelled
**Affected:** `routes/api.php:484-493` (only `get-holidays`, `manager-dashboard`, `create-event`, `event-calender`, `event/{id}`), `CAL:133-143` (status is always `accept`), no web screen for events.
**Trigger (run):** an event created with a wrong date (2020-01-01) stays in the invited people's calendars; no endpoint changes or removes it.
**Expected / Actual:** rule 2 (creator and HR edit/cancel; invited told) / no way. **Fix:** update and cancel endpoints (status `cancelled`), a notice to every invited person, and the calendar hides cancelled events.

#### M9. Announcements can feature someone who has left
**Affected:** `WA:197` and `WA:312` (`employee_name` only `exists` in the resort), `WA:179` and `WA:292` (the form lists `Active, OnLeave, Probationary, Resigned, contractual`).
**Trigger (run):** a Published announcement for Inactive employee 204 was accepted (the notice row was created for that employee).
**Expected / Actual:** rule 5 (only working staff can be featured) / any employee of the resort. **Fix:** validate against the same working-status list as the form.

---

### 6. Low

#### L1. A read receipt is written by a GET request
**Affected:** `routes/api.php:714` (`GET chat/messages/mark-read`), `CV:432-451` (`markAsRead` updates rows).
**Finding:** a link or prefetch changes state. **Fix:** make it POST (the web already has `POST chat/mark-read`).

#### L2. "Nothing found" is returned as a failure
**Affected:** `IN:159`, `CAL:840` and `CAL:1451` (`success: false` with HTTP 200 and the text "No notifications found" / "No events found").
**Finding:** an empty calendar or notification list looks like an error to the app. **Fix:** return `success: true` with an empty list.

#### L3. Deleting a group leaves receipts and files behind
**Affected:** `CH:328-355` (`deleteGroup` removes conversations and members; `chat_message_read` rows and uploaded attachments remain) (code only).
**Fix:** delete receipts with the messages; keep attachments only if File Management keeps them deliberately.

#### L4. The chat list runs several queries for every chat
**Affected:** `CH:37-205` (`index`: a last-message query, an unread count and a receipt query per person or group) (code only).
**Finding:** slows as chats grow. **Fix:** one grouped query for last messages and unread counts.

---

### 7. New features (decided by the product owner)

#### N1. Calendar scope helper
Rule 1. `Common::calendarScope($employee)` returns `all` (HR department, GM), `department` or `none`; used by the manager calendar and any future manager view; refuses `none` with 403.

#### N2. Event edit, cancel and valid fields
Rule 2. Update and cancel endpoints (creator or HR), validated date/time/invite list (working staff, department scope for heads, no duplicates, no past dates), and a notification to every invited person on each change.

#### N3. Event reminders job
Rule 3. A scheduled command (every few minutes) that sends the 1-hour, 1-day and 1-week reminders once, to invited people and the creator, skips cancelled events and follows moved times.

#### N4. Announcement lifecycle
Rules 4 and 5. A single publish method that notifies every working employee once at go-live (direct or scheduled), an edit that never notifies, a published-only query scope for the phone, and a category guard (refuse delete while in use; rename or archive instead).

#### N5. One chat for working staff
Rules 6 and 7. Pickers and sending limited to working staff, a 5,000-character limit, old threads read-only for people who left, `joined_at` used to filter group history and unread counts, "manage" separated from "read" for HR-created groups, and the legacy chat retired.

#### N6. Birthday job and notification hygiene
Rules 8 and 9. A daily birthday command to working colleagues; resort and status checks inside `sendMobileNotification`, `notifyEmployees` and `nofitication`; status values restricted; one delete rule on web and phone; a scheduled 90-day clean-up of read and hidden notifications.

---

## Module 16: Workforce planning and budget

Module file: `workforce-planning-budget-audit.md`

Date: 2026-12-29. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 2 Critical, 5 High, 6 Medium, 5 Low, 4 new features.

**How findings were verified:** the real controllers were run against the local database (`newhr5656`, resort 26) inside transactions that were rolled back, as the HR HOD (admin 250, employee 179), Accounting HOD (253, acting as Finance), F&B HOD (248, employee 177), Engineering line worker (296) and GM (258). Controllers were called directly, so route middleware was read separately with the router (`checkResortPermission` only; there is no role middleware on any manning, budget or occupancy route). Items marked "code-read" were traced in the source but not executed. All test rows (years 1900 and 2031-2033, test departments, positions and costs) were rolled back.

**Short names used below** (all under `app/Http/Controllers/Resorts/` unless a path is given)

| Short | File |
|---|---|
| `MC` | `ManningController.php` (divisions, departments, sections, positions: add, inline edit, delete) |
| `MR` | `ManningResponseController.php` (HOD submits headcount plan, drafts, budget-data edit) |
| `BC` | `BudgetController.php` (view, compare, consolidate, position-wise edit, approve, monthly edits) |
| `BCC` | `BudgetCostController.php` (cost items for permanent staff) |
| `NB` | `NonpermanentBudgetCostController.php` (cost items for Casual and Intern) |
| `OC` | `OccupancyController.php` (occupancy store, bulk, import) |
| `PC` | `PositionConfigController.php` (Casual and Intern positions) |
| `RN` | `ResortAllNotificationController.php` (manning request, reminder, send to Finance, revise) |
| `WD` | `WorkforcePlanningDashboardController.php` (HR, HOD, ExCom dashboards, month-wise budget) |
| `WR` | `WorkforcePlanningReportController.php` (reports) |
| `CM` | `app/Helpers/Common.php` |

---

### 1. Module overview and files audited

- **Setup.** HR/Finance (`CM::budgetAccessLevel() === 'full'`) maintain divisions, departments, sections and positions (`MC`), Casual/Intern positions (`PC`), cost items (`BCC`, `NB`) and daily occupancy (`OC`, also read by the staffing AI and the leave/master dashboards).
- **Yearly flow.** HR/GM send a manning request (`RN::ManningNotification`); each department head fills the monthly headcount per position and submits (`MR::store`, table `manning_responses` + `position_monthly_data`, status `draft` to `submitted`). HR presses "Send" (`RN::SendToFinance`) which sets `budget_process_status` to `Finance`, Finance presses it again for `GM`, and the GM approves (`BC::approveBudget`, `approveAllDepartmentBudgets`) which sets `Approved`. HR/GM can send a plan back (`RN::ReviseBudget`, status back to `draft`). Salary and cost figures per position and per employee month live in `store_manning_response_parents/children`, `resort_employee_monthly_salaries` and the cost configuration tables, edited through `MR::updateBudgetData/updateParentTotal` and `BC::UpdateResortBudgetPositionWise/updateEmployeeMonthlyBudget/updateVacantMonthlyBudget`.
- **Views.** `WD` (HR, HOD, ExCom, admin dashboards and the month-wise budget), `BC` (compare, consolidated budget, export, approval PDF) and `WR` (reports, HR/GM/master only).
- **Local data seen:** resort 26 has 35 manning plans (all `budget_process_status` empty, none approved), 13 budget parent rows, 63 permanent cost items (one, "Operational Cost", used by 10 employees' allowances), 10 Casual/Intern cost items and 7 active departments.

**Checked and working (no finding):**
- **Setup access.** `MC` deletes, `BCC`, `NB`, `OC` and `BC` config actions are refused for anyone below HR/Finance (`budgetAccessLevel() !== 'full'`, constructor or action guard).
- **Resort isolation of setup.** `MC`, `BCC`, `NB`, `PC` load every row with the signed-in `resort_id`; `PC` also validates the department and section belong to the resort.
- **Department scope on submit.** `MR::store` refused the F&B HOD submitting for Accounting ("You do not have access to this department"); `MR::saveDraft` is scoped and will not overwrite a non-draft plan.
- **Approve / approve-all** are GM-only and require stage `GM` first; the approval PDF is department-scoped.
- **Reports** (`WR`) are refused in the constructor for anyone but HR, GM and master admin.
- **Filled-positions list and names** (`WD::get_filledpositions`, `getEmployeeNames`) apply `getScopedDepartmentIds`.
- **Cost items:** the Casual/Intern cost form validates amount, applies-to, status and positions; the permanent inline edit validates every field.
- **Duplicate cost names across resorts** are fine by decision (see rule 9); no finding.

**Not traced:** `VacancyController` budget checks (`TalentAcquisition`, lines 90, 315, 702, 855, 2239), `Transfer` `checkBudget` / `getPositionBudgetInfo`, `Payroll\DashboardController@getBudgetComparison`, `BC` AI recommendation and compare methods (`CompareBudget`, `fetchAiBudgetRecommendations`), the consolidated Excel export/import (`CB`, `ConsolidateBudgetImport`), the overtime/holiday-hour helpers (`BC:5324-5582`), `BC::updateVacantMonthlyBudget` body (same guard as the employee version, not exercised), and the AI service call in `WD::getAiInsights`.

---

### 2. Clarified business rules (decided by the product owner)

1. **Locked after GM approval:** once the GM approves a department's budget, nobody can change it (figures, totals, headcount, resubmission). Only the GM can reopen it, through an explicit "Reopen" action that records who and why; a reopened budget goes through HR, Finance and GM again.
2. **Strict stage order:** HR can send a budget only when it is at the start; Finance only when HR has sent it; the GM only when Finance has sent it. Any other order, and any "send" on an approved budget, is refused with a clear message.
3. **After a revision:** a revision clears the stage. After the HOD resubmits, the budget goes HR, Finance, GM again, and every revision (including the GM's) is written to the approval history.
4. **HOD resubmission:** a HOD can submit or change a department plan only while it is new or `draft` (sent back). A submitted plan is read-only to the HOD until HR/GM sends it back.
5. **Department privacy:** HODs and ExComs see only their own department's plan, employee names and budget, including on the dashboards and the month-wise page. HR, Finance and the GM see every department.
6. **Number rules:** salaries and costs are 0 or more; occupancy is 0 to 100% and occupied rooms cannot exceed total rooms; months are 1 to 12; dates must be real. Department totals are always calculated by the system from the salaries, never typed in.
7. **Deleting setup items:** a division, department, section, position or cost item cannot be deleted while it is in use (employees, positions, budget plans or allowances); the user is told why and offered "make inactive".
8. **Who is told:** the manning request and each stage message go to the active HODs and ExComs of the departments asked. For HR, only the **HR department's HOD and ExCom** are told (not other HR staff, not a fixed rank). One notification per person per event.
9. **Planning year and inputs:** budgeting and manning are done **only for the next year** (in 2026, for 2027); there is no multi-year window. Every position in a plan must belong to this resort and the submitting HOD's department. Cost item names may repeat (resorts in one industry share names like "Flight ticket"), so duplicate names are not a bug; the status must be active or inactive and the payroll flag yes or no.

---

### 3. Critical

#### C1. An approved ("locked") budget can still be edited by every figure-editing endpoint
**Severity:** Critical.
**Affected:** `BC:3077-3146` (`UpdateResortBudgetPositionWise`, no stage check; `:3089` and `:3125` store the client's `grand_total`), `MR:828-883` (`updateBudgetData`), `MR:884-` (`updateParentTotal`), `BC:4841-5077` (`updateEmployeeMonthlyBudget`), `BC:5078-` (`updateVacantMonthlyBudget`), `BC:3282-3366` / `:3147-3281` (approval text says "approved by the GM and locked").
**Trigger (run):** a department budget at `budget_process_status = Approved` (child salary 600, parent total 1,000). As the HR HOD: `UpdateResortBudgetPositionWise` with `ProposedBasicsalary = 99999` and `grand_total = 5` replied "Budget updated successfully" and the child became 99,999 and the parent total 5; `updateBudgetData` set Current -100 / Proposed -5; `updateParentTotal` set the total to -777; `updateEmployeeMonthlyBudget` saved a month row. No approval row was written and the stage stayed `Approved`.
**Expected vs actual:** rule 1 (locked, only the GM can reopen with a reason) / the only thing the word "locked" does is appear in the notification text.
**Root cause:** the notification promises a lock but no edit endpoint reads `manning_responses.budget_process_status` (or `status`). Each endpoint checks only role and department.
**Suggested fix:** one helper (for example `Common::budgetIsLocked($budgetId)` returning true when stage is `Approved`) called at the top of every endpoint above and of `MR::store`; return 423/403 with a message. Add a GM-only "Reopen" action that sets stage back to the start, writes a `budget_statuses` row (who, why, when) and notifies HR. One guard in the shared helper is smaller and safer than five copies.

#### C2. The "Send" button never checks the current stage: Finance can skip HR, and HR can un-approve an approved budget
**Severity:** Critical.
**Affected:** `RN:340-505` (`SendToFinance`; stage mapping at `:359-370`, update at `:441-443`), `routes/resort_route.php` (no stage middleware).
**Trigger (run):** a submitted budget with empty stage. As the Accounting HOD (Finance): `SendToFinance` with `year` and `employment_type` replied success and the stage became `GM` (HR never reviewed it). As the HR HOD with the stage at `GM`: success, stage back to `Finance`. After the GM approved (`Approved`): HR pressed it again, success, stage `Finance`. Nothing was refused.
**Expected vs actual:** rule 2 (strict order, never from `Approved`) / any of HR, Finance and GM can set the stage at any time; HR can reverse a GM approval and a signed approval is overwritten.
**Root cause:** `$budgetProcessStatus` is derived only from the caller's role (`HR` gives `Finance`, `Finance` gives `GM`); the code never reads the budget's current `budget_process_status` before writing it.
**Suggested fix:** map role to the one stage it may move from (`HR`: empty to `Finance`; `Finance`: `Finance` to `GM`) and refuse otherwise with a message naming the current stage. Apply it per budget row, so one department already ahead is not dragged.

---

### 4. High

#### H1. A HOD can resubmit a submitted or approved plan and silently overwrite it
**Severity:** High.
**Affected:** `MR:143-326` (`store`; the overwrite is `:212-234`, delete at `:218`, status set to `submitted` at `:225/:234`).
**Trigger (run):** F&B plan at `submitted`, stage `Approved`, 2 headcount. As the F&B HOD, `store` with `monthly_data` of nine heads per month. Reply success; `total_headcount` became 9, all earlier `position_monthly_data` rows were deleted, stage stayed `Approved`.
**Expected vs actual:** rule 4 (only while `draft`) / allowed at any time. `saveDraft` already refuses a non-draft plan; `store` does not.
**Root cause:** `store` finds the existing response, deletes its monthly rows and sets `submitted` without reading `status` or `budget_process_status`.
**Suggested fix:** add the same "existing and not draft: refuse" check that `saveDraft` has, before the delete.

#### H2. A revision does not reset the stage, and an approved budget can be "revised" with no history for the GM
**Severity:** High.
**Affected:** `RN:509-625` (`ReviseBudget`; `$budgetProcessStatus` computed at `:555-567` but never used; the `Rejected` row is written only for HR/Finance at `:583`).
**Trigger (run):** budget at `Approved`. HR called `ReviseBudget`: success, `status = draft`, `budget_process_status` still `Approved`. After a HOD resubmit (see H1) the plan is `submitted` and `Approved` again with nobody re-checking it. A GM revision writes no `budget_statuses` row at all.
**Expected vs actual:** rule 3 (clear the stage; record every revision) / stage kept, GM revision unrecorded.
**Root cause:** the update touches only `manning_responses.status`; the stage column and the approval history are never updated by revise.
**Suggested fix:** set `budget_process_status = null` on revise, write one history row for every role including the GM, and refuse revising an `Approved` budget unless it goes through the GM "Reopen" (rule 1).

#### H3. A HOD can read another department's plan and employee names
**Severity:** High.
**Affected:** `MR:520-571` (`getDraft`), `MR:95-142` (`fetchCurrentYearData`), `MR:39-94` (`fetchEmployees`); none applies `getScopedDepartmentIds` (the neighbouring `saveDraft`, `getCategoriesWithData`, `getPositionsByCategory` do).
**Trigger (run):** as the F&B HOD: `getDraft(26, <Accounting dept>, 2032, 'Permanent')` returned Accounting's headcount per position and month; `fetchCurrentYearData` with `dept_id = Accounting` returned its filled headcount; `fetchEmployees` with an Accounting position returned three Accounting employees' names.
**Expected vs actual:** rule 5 (own department only) / any HOD can read any department of the resort.
**Root cause:** the three read endpoints take `dept_id` / `position_id` from the request and query by it; the scope check was added to the write endpoints only (invariant 5, and invariant 7 for sibling endpoints).
**Suggested fix:** the same scope check as `saveDraft` at the top of each (and a position-belongs-to-department check in `fetchEmployees`).

#### H4. Money and totals are accepted as typed: negative, text, huge, and totals the system should calculate
**Severity:** High.
**Affected:** `MR:828-883` (`updateBudgetData`: `basic_salary`, `proposed_basic_salary`, `Months`), `MR:884-` (`updateParentTotal`: `Total_Department_budget`), `BC:3077-3146` (`ProposedBasicsalary`, `grand_total` stored at `:3125`; only the last `$parent_id` seen is updated), `BC:4841-5077` (`current_salary`, `proposed_salary`, `month`, `value` of cost configurations).
**Trigger (run):** `updateBudgetData` with `basic_salary = -100`, `proposed_basic_salary = -5`: stored. `updateParentTotal` with `Total_Department_budget = -777`: stored (the parent total became -777). `UpdateResortBudgetPositionWise` with `grand_total = 5` while its child salaries sum to far more: stored. `updateEmployeeMonthlyBudget` with `month = 13`, `current_salary = -5000`, `proposed_salary = 'abc'`: success; a month-13 row with -5,000.00 current and 0.00 proposed was saved (the text silently became 0).
**Expected vs actual:** rule 6 (non-negative, months 1-12, totals calculated by the system) / the client decides every number, and department totals feed the dashboards, consolidated budget and approval PDF.
**Root cause:** these endpoints do not validate numeric range and store `grand_total`/`Total_Department_budget` as sent; `config('database.strict') = false` turns bad text into 0 instead of an error.
**Suggested fix:** validate `numeric|min:0` (and `month` 1-12) on every figure; ignore the posted total and recompute the parent total on the server from its children (one small helper used by all four endpoints); update every parent touched, not only the last.

#### H5. Deleting setup items has no in-use check for budget data; a used cost item wipes employees' allowances
**Severity:** High.
**Affected:** `MC:632-681` (`destroy_department`: checks positions and sections only), `MC:945-977` (`destroy_sections`: no check, relies on a database error), `MC:1325-1371` (`destroy_position`: checks employees and permissions, not manning/budget rows), `BCC:193-205` and `NB:211-222` (`destroy_costs`: no check), database foreign key `employees_allowance.allowance_id` to `resort_budget_costs` with `ON DELETE CASCADE`.
**Trigger (run):** (a) a department with an `Approved` 2033 plan and no positions: `destroy_department` replied "Department deleted successfully"; the plan row stayed but its department is gone. (b) Cost 163 "Operational Cost" ($50, used by 10 employees' allowances): `destroy_costs` replied success; the cascade removes those 10 allowance rows. (c) A section with 7 employees: refused only with the generic "Failed to delete section" (a foreign-key exception), not a reason. (d) A position used in a budget plan was refused only because it had a permission row, by accident.
**Expected vs actual:** rule 7 (block while in use, say why, offer make inactive) / budget history is orphaned and allowances are silently deleted.
**Root cause:** each delete checks a hand-picked few relations; the cost delete checks none, and the cascade deletes payroll-visible rows.
**Suggested fix:** one in-use check per type (employees, positions, sections, `manning_responses`, `position_monthly_data`, `store_manning_response_*`, `employees_allowance`, cost configurations) before delete, with a plain message; add an active/inactive switch instead of delete; change the allowance foreign key to `RESTRICT` in a migration.

---

### 5. Medium

#### M1. The month-wise budget page shows wrong totals
**Severity:** Medium.
**Affected:** `WD:1702` (`$departmenet_total[$d->division_id] = ceil(...)`, assignment inside the department loop), `WD:1734` (`TotalBudget` hard-coded `number_format(15000,2)`), `resources/views/resorts/renderfiles/MonthWiseManningBudget.blade.php:7` and `:90` (header printed before `$total` is summed), `resources/views/resorts/layouts/js.blade.php:1211` (`response.TotalBudgetTotalBudget`, a typo that reads nothing).
**Trigger (run):** `ManningBudgetMonthWise` with `ManningBudgetmonthYearWise = 1-2026`. The division "Administrative and General" has 5 departments (78, 79, 81, 99, 112) but showed 12,730.00, a single department's figure; the header read "Total Budget: $0.00" while the AJAX reply carried `TotalBudget` 15,000.00 for every user and every year.
**Expected vs actual:** the division shows the sum of its departments and the header is the sum of the divisions / last department wins; header 0 or a made-up 15,000.
**Root cause:** the loop assigns to a division key instead of adding; the response total is a leftover constant; the blade shows `$total` before the loop that fills it.
**Suggested fix:** `$departmenet_total[$d->division_id] = ($departmenet_total[$d->division_id] ?? 0) + ...`, compute the header after the loop (or in PHP), and remove the constant and the dead JS line.

#### M2. HODs see the resort-wide budget on the dashboards and month-wise page
**Severity:** Medium.
**Affected:** `WD:1463-1742` (`ManningBudgetMonthWise`, loops every active department), `WD:397-726` (`hr_dashboard`), `WD:51-396` (`admin_dashboard`), `WD:1171-1270` (`excom_dashboard`), `WD:1270-1462` (`PendingDeartment`); routes at `routes/resort_route.php:87-89,183,204-205` carry only `checkResortPermission` (page permission), no role gate.
**Trigger (run):** the HR HOD, the F&B HOD and an Engineering line worker each called `hr_dashboard`: identical output (44 employees, 7 departments, 25 positions). The F&B HOD called `ManningBudgetMonthWise` and `PendingDeartment`: both returned every division and every department's budget and pending status. (Whether the HOD has the page is the resort's choice; the data should still be scoped.)
**Expected vs actual:** rule 5 / resort-wide numbers for anyone who reaches the endpoint. `get_filledpositions` and `getEmployeeNames` in the same controller are already scoped.
**Root cause:** the dashboard methods never call `getScopedDepartmentIds` / `hasFullDataAccess`.
**Suggested fix:** filter the department loop by `getScopedDepartmentIds()` (null for HR/Finance/GM) in each method.

#### M3. Occupancy accepts impossible values and invalid dates
**Severity:** Medium.
**Affected:** `OC:31-82` (`storeOccupancy`: only "required"), `OC:241-270` (`storeBulkOccupancy`: no validation), `OC:175-239` and `app/Imports/OccupnacyImport.php` (`model()`: numeric check, no range, no `occupied <= total`).
**Trigger (run):** `storeOccupancy` with 250% and 40 occupied of 10 rooms: saved, "rooms available" returned -30. `occupancyinPer = 'abc'`: saved as 0. `storeBulkOccupancy` with dates `['not-a-date','2031-04-01']` and `-50` percent: both saved (the first as `0000-00-00`, -50%). No dates at all: 500 "An error occurred".
**Expected vs actual:** rule 6 (0-100%, occupied not above total, real dates) / anything is stored, and occupancy drives the AI staff forecast, the leave and master dashboards and Wisdom AI answers.
**Root cause:** no range or date validation; `strtotime` returns false and `date()` turns it into 1970/zero dates; the import checks numeric only.
**Suggested fix:** one `Validator` rule set shared by the three paths (`date`, `numeric|between:0,100`, `integer|min:0`, `lte:occupancytotalRooms`), and compute the percentage from rooms instead of trusting the typed value.

#### M4. The manning request goes to the wrong people and HR is never told
**Severity:** Medium.
**Affected:** `RN:90` (`whereIn('Rank',[1,2])`, no status filter), `RN:98` (HR found with `Rank = 3`), `RN:137-170` (a `Common::nofitication` plus a separate `ResortNotification::create` per recipient; code-read).
**Trigger (run, data check):** resort 26 has no rank-3 employees, so HR receives nothing. Inactive heads (HR HOD 172, F&B HOD 185) and Onboarding heads (482, 483) match the filter and get the request. No `Common::notifyEmployees` single-call path is used.
**Expected vs actual:** rule 8 (active HODs/ExComs of the asked departments, plus the HR department's HOD and ExCom only; one notification each) / fixed ranks, inactive people included, HR missing, two writes per recipient.
**Root cause:** hard-coded rank values and no `status` filter; the two notification calls are written separately.
**Suggested fix:** select by department and role, `status = 'Active'`; resolve HR as the HR department's HOD and ExCom (the same helper `Common::budgetStageRecipients` uses for later stages); use `Common::notifyEmployees` once per recipient.

#### M5. A plan can be submitted for any year and for positions from another resort or department
**Severity:** Medium.
**Affected:** `MR:152` (`'year' => 'required|integer'`), `MR:143-326` (`store`; position ids are the array keys of `monthly_data`, never checked), `MR:354` (`saveDraft`, same year rule).
**Trigger (run):** the F&B HOD submitted `year = 1900` (accepted, plan row created) with a position id that belongs to another resort: success, and 14 `position_monthly_data` rows were written for that foreign position. (A 2031 plan was also accepted.)
**Expected vs actual:** rule 9 (only the next year; every position must belong to this resort and the HOD's department) / any year and any position id.
**Root cause:** the validator checks only that `year` is an integer; `monthly_data` keys are used as `position_id` directly.
**Suggested fix:** `year` must equal `now()->year + 1` (keep it as one config value in case the window moves); validate every key with `ResortPosition::where('resort_id',...)->where('dept_id',...)`; validate `employment_type` against Permanent/Casual/Intern.

#### M6. Permanent cost items can be created with no validation
**Severity:** Medium.
**Affected:** `BCC:92-131` (`store_costs`: no validator; the inline update at `:133-191` validates), `BCC:92` vs `NB:88-148` (the Casual/Intern form validates).
**Trigger (run):** `store_costs` with `amount = -500`, `status = 'banana'`, `is_payroll_allowance = 5`: success; stored amount -500.00, status blank, payroll flag 5.
**Expected vs actual:** rule 9 (status active/inactive, flag yes/no) and rule 6 (cost not negative) / the create path is open, the edit path is checked.
**Root cause:** the create method copies request values straight into the model; with `strict = false` a bad enum becomes an empty string. (Duplicate names are allowed by decision.)
**Suggested fix:** reuse the validation block from `inlinecostUpdate` in `store_costs` (extract to one rules array).

---

### 6. Low

#### L1. `getOccupancyData` crashes on a bad direction and mislabels rooms
**Severity:** Low.
**Affected:** `OC:84-110` (`$date` only set for `next`/`previous`, used at `:100`; `roomsAvailable` returns `occupancyOccupiedRooms` at `:107`, while `storeOccupancy` returns total minus occupied).
**Trigger (run):** `direction = 'x'` gives "Undefined variable $date" (500). Stored 40 occupied of 10: `roomsAvailable` returned 40.
**Expected vs actual:** a validation error / a 500; "rooms available" should be total minus occupied as on save.
**Suggested fix:** validate `direction in:next,previous`; return `total - occupied`.

#### L2. `storeOccupancy` writes a two-digit year on update
**Severity:** Low.
**Affected:** `OC:31-60` (`date("y-m-d", ...)` in the values array, `Y-m-d` in the match keys).
**Trigger:** any save; MySQL maps `31-03-04` to 2031 only for years 2000-2069.
**Expected vs actual:** the same format in both places / mixed formats.
**Suggested fix:** use `Y-m-d` in both.

#### L3. `ShowDepartmentWiseBudgetData` writes while viewing and can hide or crash a plan
**Severity:** Low (code-read).
**Affected:** `MR:598-827` (creates/updates `StoreManningResponseParent/Child` rows on a view request; `->where('bs.status','!=','Rejected')` turns the left join into an inner join so a plan with no status row disappears; `$vacant_positions->Proposed_Basic_salary` read on a possible null).
**Expected vs actual:** a read does not change data and does not hide plans / it does.
**Suggested fix:** move the row creation to submit time, use `->where(fn => whereNull or !=)`, and null-check `first()`.

#### L4. Budget edit and delete notifications do not say who or what
**Severity:** Low.
**Affected:** `BC:3077-3146` ("Position-wise budget figures were edited."), `BC:5050-5070` ("Budget Cell Updated", "Employee monthly budget for year N was updated."), `MC` delete notices.
**Expected vs actual:** the message names the department, who changed it and from what / generic text.
**Suggested fix:** include editor, department and old/new total in the message.

#### L5. `getPositions` fails for an admin without an employee record
**Severity:** Low (code-read).
**Affected:** `WD:830-880` (`$emp_details[0]->Dept_id`).
**Trigger:** the master admin (no employee row) opening the route gets an "Undefined array key 0" 500.
**Suggested fix:** return an empty view or a 403 when no employee row exists.

---

### 7. New features (decided by the product owner)

#### N1. GM "Reopen budget" action
A GM-only action with a required reason, recorded in the approval history and notified to HR (rules 1 and 3). Needed to make the lock in C1 usable.

#### N2. Planning-year setting
One configured "planning year" (default next year) used by the request, submit and reports (rule 9) instead of free year inputs.

#### N3. "Make inactive" for setup items
An active/inactive toggle on divisions, departments, sections, positions and cost items so history stays intact (rule 7).

#### N4. Server-calculated department totals
A single server-side total (children summed) used by every screen, export and PDF, with the posted total ignored (rule 6, H4).

---

## Module 17: Performance

Module file: `performance-audit.md`

Date: 2026-12-29. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 2 Critical, 7 High, 7 Medium, 5 Low, 6 new features.

**How findings were verified:** the real controllers were run against the local database (`newhr5656`, resort 26) inside transactions that were rolled back, as the HR HOD (admin 250, employee 179), GM (258), F&B HOD (248, manager of the Commis), Engineering EXCOM (295, manager of the line worker), Commis (245, employee 174), Engineering line worker (296, employee 203) and the master admin (240, no employee row). Controllers were called directly, so route middleware was read separately (`checkResortPermission` only; no role middleware on any `performance/*` route). Items marked "code-read" were traced in the source but not executed. Test cycles, forms, KPIs, plans, check-ins and meetings were all rolled back.

**Short names used below** (all under `app/Http/Controllers/` unless a path is given)

| Short | File |
|---|---|
| `RC` | `Resorts/Performance/ReviewController.php` (web self and manager reviews, PDF, GM export) |
| `RA` | `API/PerformanceReviewController.php` (phone reviews) |
| `CY` | `Resorts/Performance/CycleController.php` (cycles, participants, template attach, delete) |
| `CF` | `Resorts/Performance/ConfigurationController.php` (review types, forms, meeting email; HR only) |
| `KC` | `Resorts/Performance/KpiController.php` (property KPIs) |
| `PP` | `Resorts/Performance/PipPdpController.php` (PIP and PDP plans) |
| `AP` | `API/PipPdpController.php` (phone PIP/PDP) |
| `MW` | `Resorts/Performance/MonthlyCheckingController.php` (web monthly check-in) |
| `MM` | `API/MonthlyCheckInController.php` (phone monthly check-in) |
| `PM` | `Resorts/Performance/PerformanceMeetingController.php` (performance meetings, public response link) |
| `PD` | `Resorts/Performance/PerformanceDashboardController.php` (dashboards, employee list, ratings) |
| `BN` | `Resorts/Performance/BonusConfigController.php` (KPI bonus per rank) |
| `AC` | `app/Console/Commands/AutoCompleteMonthlyCheckin.php` (hourly job, `Kernel.php:30`) |
| `PR` | `Resorts/Payroll/PayrollController.php` |

---

### 1. Module overview and files audited

- **Appraisal cycles.** HR/GM create a cycle (`CY::CycleStore`): dates, a self-review window and a manager-review window, one form (template), and the participants. Each participant becomes a `performa_child_cycles` row (the manager is the employee's `reporting_to`; a GM has no manager and a self review only). The employee fills a self review (`RC::submitSelfReview` / `RA`), then the manager (`RC::submitManagerReview` / `RA`); each submission stores the answers as JSON, marks the part `completed` and freezes a signature. The PDF (`RC::downloadCycleReviewPdf`) is available once the manager part is complete.
- **Forms and settings.** `CF` (HR only; GM refused): review types, performance forms, 90-day forms, professional (PIP/PDP) forms, meeting email text. `BN`: KPI bonus percentage per rank, month and year, read by `PR` (`PR:3465-3474`, `PR:3660`).
- **KPIs.** The GM creates property goals (`KC`), a HOD/ExCom responds, the GM approves or rejects, then heads log monthly actuals.
- **Improvement and development plans.** HR/heads assign a PIP or PDP to an employee (`PP`); the plan is filled and signed once (`submitted_at`), and can be archived.
- **Monthly check-ins.** HR/heads schedule a check-in (`MW`, `MM`), the employee approves or rejects, the head finalizes it, with optional training requests into Learning; the employee can decline a review round and the head can re-initiate.
- **Meetings and dashboards.** Performance meetings with emailed accept/decline links (`PM`, public routes `routes/web.php:39-40`); dashboards and employee list (`PD`).
- **Local data seen:** resort 26 has 14 cycles (all `status = Pending`, windows in April-May 2026), 159 participant rows, 1 review form, 13 KPIs (about 190% of open weightage before my test rows), 4 PIP plans and 6 bonus rows.

**Checked and working (no finding):**
- **Resort isolation.** Cycles, participants, KPIs, plans and check-ins are filtered by the signed-in resort; a participant cannot open another employee's review (403); a stranger cannot submit a manager review (403).
- **Settings access.** `CF` refuses everyone but HR in the constructor (line worker and GM both refused); cycle create/delete/attach-template are limited to HR/GM; KPI create/edit/approve/reject are GM only; a GM cannot approve or reject their own KPI response.
- **Department scope.** The employee list, employee details, check-in lists/details and PIP/PDP lists use `getPerformanceScopedEmpIds` (the F&B HOD saw 16 employees, the line worker 1, HR 36; another department's employee details returned 403).
- **Self-assignment guard.** A PIP/PDP cannot be assigned to yourself; the line worker could not open another employee's PIP.
- **Review windows.** An out-of-window submission is refused when both window dates are set.
- **Notifications** on review assignment, completion, KPI actions and plan assignment exist and are wrapped in try/catch.

**Not traced:** the AI-generated performance insights text (`PD::buildPerformanceInsights`), the Probation module's use of cycles (`People/Probation/ProbationController`), `Learning` side of the training requests, the review-type configuration screens (`CF` review types, meeting email), the dashboards' chart numbers, the Wisdom AI performance tools beyond the status check in M7, and the mobile PIP/PDP file download.

---

### 2. Clarified business rules (decided by the product owner)

1. **Reviews are submitted once, in order.** The manager can review only after the employee's self review is complete. Each part is submitted once and then locked. Only HR can reopen a single review, with a reason that is recorded, and the person then re-signs.
2. **Cycles are cancelled, never erased.** A cycle with any submitted review cannot be deleted; HR can Cancel it (it stays visible as Cancelled, reviews kept and downloadable). Only a cycle where nobody has submitted anything can be deleted.
3. **Cycle setup is fully checked.** Name and summary required; end date after start; the self and manager windows are real dates inside the cycle; each working employee appears once per cycle; the form must belong to this resort; an employee with no manager is flagged to HR before the cycle starts.
4. **Review forms are locked once used.** A form used by any cycle cannot be edited or deleted; HR makes a copy as a new version. Saving a form never overwrites another form: several forms per department/position are allowed, each with a unique name.
5. **Answers are validated against the form.** A rating is a number from 1 to the question's maximum (usually 5); fields that are not in the form are refused. Web and phone use the same "who may answer" rule, based on the person's real role (Employee, Manager, HR).
6. **KPI rules.** All KPIs of one year total exactly 100%. After approval a KPI cannot be deleted (it is closed instead); results can be added only by the head who responded and the GM, are never deleted, use a real month, and may be 0.
7. **PIP and PDP.** One active PIP and one active PDP per working employee. Archived plans are read-only. The employee fills and signs their own form; the manager adds a separate manager section with their own signature; neither can submit for the other.
8. **One check-in flow.** One approval (the employee approves, web and phone alike) before a check-in can be finalized. The date is not in the past, the end is after the start, nobody schedules one with themselves, and a training must belong to this resort. A fixed job marks it Conducted after its end time (any past day), only after it is approved.
9. **Bonus settings.** Bonus 0 to 100%, month from a real list, year required. The bonus page and KPI budgets are visible only to HR, the GM and heads. The bonus stays a flat percentage by rank (not tied to the review rating), as today.
10. **Reminders and meetings.** When Reminders is ON, employees and managers are reminded 3 days before and on the last day of their review window if still not done. A meeting link stops working after the meeting; HR can edit or cancel a meeting (guests are told); the guest list is visible only to the organiser, the guests and HR/GM.

---

### 3. Critical

#### C1. A signed review can be re-submitted and overwritten at any time, and a manager can review before the employee
**Severity:** Critical.
**Affected:** `RC:154-269` (`submitSelfReview`; no check of `self_review_status`, completion set at `:212`), `RC:359-479` (`submitManagerReview`; no check that the self review is complete and none that the manager part is already complete, completion set at `:414`, signature re-taken), `RA:195-251` (`submitSelfReview`) and `RA:253-312` (`submitManagerReview`; this one does require the self review, but not "not already completed").
**Trigger (run):** two employees in a cycle with open windows. (a) As the Commis's manager (F&B HOD) before the Commis did anything: `POST performance/review/manager/{id}/submit` replied success; the row showed `self = pending`, `manager = completed`. (b) The line worker submitted a self review ("first answer"), submitted again ("CHANGED answer"), the manager completed the review, then the line worker submitted a third time ("rewritten after manager"): all succeeded and the stored answers were replaced. (c) The manager submitted a second time ("now bad", `mgr_only = changed`): success; the stored manager data was replaced and `manager_signed_at` moved to the new time. The phone endpoint also accepted a second self submission ("mobile rewrite").
**Expected vs actual:** rule 1 (once each, in order, HR reopens with a recorded reason) / the form can be rewritten any number of times while the window is open, so a signed review is not a record.
**Root cause:** the web submit methods only check the person and the window; they merge the new payload over the old (`array_merge($existing, $payload)`), set `completed` again and take a fresh signature. The web manager submit lacks the "self review complete" check that `showManagerReview` (`:310-357`) and the phone version have.
**Suggested fix:** one guard in each of the four submit paths (or a shared helper): refuse when the part's status is already `completed`; for the manager part also refuse unless the employee's part is `completed` (GM `not_applicable` rows excluded). Add an HR-only "Reopen" action (reason, who, when, written to a history table) that sets the part back to `pending` and clears the signature.

#### C2. Deleting a cycle permanently erases every signed review in it
**Severity:** Critical.
**Affected:** `CY:852-930` (`Destroy`: `PerformaChildCycle::where(...)->delete()` then `$cycle->delete()`); neither `performance_cycles` nor `performa_child_cycles` has a `deleted_at` column.
**Trigger (run):** HR HOD deleted a cycle in which the line worker's self review and the manager's review were both completed and signed. Reply "Cycle deleted successfully."; the cycle and its participant rows no longer exist (`cycle exists: false, children: 0`). Nothing is kept for audit and the PDFs can no longer be produced. Participants and managers are only sent "cycle cancelled".
**Expected vs actual:** rule 2 (cancel, never erase) / a hard delete at any time.
**Root cause:** no check of submitted reviews and no soft-delete or status; the Cycle `status` column (`Pending/OnGoing/Close`) is never used for this.
**Suggested fix:** refuse delete when any child has `self_review_status` or `manager_review_status` = `completed`; add a `Cancelled` value to `status` (migration) and a Cancel action that keeps rows and PDFs; keep delete only for untouched cycles.

---

### 4. High

#### H1. Creating a cycle accepts invalid dates, duplicates, a foreign form and a blank summary
**Severity:** High.
**Affected:** `CY:304-510` (`CycleStore`; the four `catch (\Exception $e) {}` at `:363-380` drop invalid window dates), `CY:518-577` (`attachTemplate`), `CY:579-596` (`resolveTemplateExists`: `where('id', ...)->exists()` with no `resort_id`), participants loop `CY:430-480`.
**Trigger (run):** `CycleStore` with an end date before the start, a self window ending before it starts, a Manager window end of `garbage`, the same employee twice and a form id belonging to another resort: success. Stored: `Start 2027-01-03`, `End 2026-01-01`, self window `2027-01-03` to `2026-01-01`, `Manager_Activity_End_Date = null` (an open window), three participant rows (the line worker twice, both with the other resort's form id 48). `attachTemplate` with the other-resort form: success, and every participant's `template_id` became that form. A blank `CycleSummary` returns "Failed to create Cycle" (500, `CycleSummary` column NOT NULL, no validator).
**Expected vs actual:** rule 3 / none of these are checked. An employee with no `reporting_to` also gets `Manager_id = null` with `manager_review_status = pending`, so the manager review can never happen.
**Root cause:** `CycleStore` only checks that dates, template and employee list are non-empty; window parse errors are swallowed; the template lookup and the employee list ignore resort and duplicates and status filter (`CycleFetchEmployees` can select Inactive/Terminated people).
**Suggested fix:** one validator (required `cycle_name`, `CycleSummary`; `end >= start`; both windows `date`, inside the cycle, `end >= start`); `array_unique` the employee list; check the template with `resort_id`; refuse non-working employees; list participants without a manager to HR before saving.

#### H2. Review forms can be overwritten, edited or deleted while cycles use them
**Severity:** High.
**Affected:** `CF:244-308` (`PerformanceTemplateFormStore`: `updateOrCreate` keyed on division/department/section/position), `CF:372-421` (`PerformanceTemplateFormUpdate`), `CF:422-443` (`DestroyPerformanceTemplateForm`), the same for 90-day forms (`CF:444-599`) and professional forms (`CF:668-794`).
**Trigger (run):** saving "ZZ Form One" and then "ZZ Form Two" for the same department/position left one row named "ZZ Form Two" (id 50): the first form was silently replaced. Update and delete have no "in use" check; a deleted form leaves participants with a "template could not be found" message (`RC:95-153`).
**Expected vs actual:** rule 4 (locked once used, copy as a new version, never overwritten) / a saved form can change under completed answers (field names no longer match) or vanish.
**Root cause:** the store uses the scope columns as the unique key instead of a name; neither update nor delete looks at `performa_child_cycles.template_id` or the cycle template columns.
**Suggested fix:** use `create()`, keep the existing per-resort unique name, refuse update/delete when any cycle references the form, and add a "Duplicate as new version" action.

#### H3. Ratings and answers are not validated, and web and phone gate roles differently
**Severity:** High.
**Affected:** `RC:655-697` and `RA:358-393` (`gateSubmittedPayloadByRole`: a key that is not in the form has no roles, so it is "allowed" and stored), `RC:746-788` and `RA:430-457` (`validateAgainstTemplate`: only required/empty), `PD:667-717` (`extractRatingFromChild`), `RC:613-635` vs `RA:141,206,268` (web viewer role = `Self`, `HR`, or the rank name such as `HOD`; the phone passes only `Self` or `Manager`).
**Trigger (run):** a form with one 5-star question. The manager submitted `500`: success, and `extractRatingFromChild` returned `{"rating":500,"has_rating":true}`; a later submit of `-3` was stored. An extra key `junk_key` with HTML was stored in the self review JSON. A field whose `responder_roles` is `['HOD']` can be answered on the web by a HOD but never on the phone (code-read).
**Expected vs actual:** rule 5 (1 to the maximum, unknown fields refused, same role rule on web and phone) / anything is stored and the dashboard shows a rating of 500.
**Root cause:** validation checks presence only; the stored JSON is `$request->except(['_token'])`; the role names are built in two different ways.
**Suggested fix:** in the shared validator add type rules per field (`starRating`: numeric between 1 and `maxRating`), drop or refuse names not in the form, escape on output, and move the viewer-role mapping to one helper used by both controllers.

#### H4. KPIs: approved goals can be deleted, results can be edited by any head, weightage is not controlled
**Severity:** High.
**Affected:** `KC:70-155` (`PerformanceKpiStore`: 100% per batch only), `KC:203-247` (`destroyKpi`: no status check), `KC:352-428` (`storeResponse`: any rank 1/2 of any department, `weightage` has no upper bound), `KC:571-633` (`storeActual`) and `KC:634-668` (`destroyActual`): any rank 1, 2 or 8, no status or ownership check; `month` is any string, `budget`/`weightage` `min:1`.
**Trigger (run):** two GM batches of 100% each: the resort's open goals now total 390%. The HR HOD responded with `weightage = 5000` (stored). The GM approved. The F&B HOD then added an actual to the approved KPI with month `Smarch`, budget 999,999 and weightage 500 (stored), a zero actual was refused (`min:1`), the F&B HOD deleted the actual, and the GM deleted the approved KPI with all results (`A exists: false`).
**Expected vs actual:** rule 6 / approved goals and their results can disappear or be rewritten by anyone with rank 1/2.
**Root cause:** only the creation batch is totalled; the later actions check rank only, never the KPI's status, responder or year.
**Suggested fix:** validate the year's total at create/edit (sum of all non-closed KPIs of the year = 100); refuse delete once `responded` (add a `closed` status); in `storeActual` require `status = approved` and `responded_by` = the actor or the GM; remove `destroyActual` or make it append-only with a correction row; validate `month` as a real month and allow 0.

#### H5. PIP/PDP: several active plans, archived plans can be submitted, and the manager signs for the employee
**Severity:** High.
**Affected:** `PP:89-124` (`pipStore`) and `PP:198-233` (`pdpStore`: no duplicate or status check on the employee), `PP:385-445` (`storePlanResponse`: no `status` check, any person who `canManagePlan` can submit), `PP:488-497` (`canManagePlan`), `AP:167-230` (phone submit has the same gaps).
**Trigger (run):** HR HOD created two active PIPs for the Commis and one for an Inactive employee (185): all succeeded (`active PIPs for 174: 2`). After HR archived one, the Commis submitted it: success (`status = archived`, `submitted_at` set). The F&B HOD (the Commis's manager) submitted the second PIP "on behalf": success, `submitted_by = 177`, signed as "Priya Sharma" (the manager); the Commis's own submit then failed "already been submitted".
**Expected vs actual:** rule 7 (one active plan, archived read-only, the employee signs their own form, a separate manager section) / the manager's signature stands as the employee's response.
**Root cause:** the plan row has one response and one signature; submit authority is "employee or any manager in scope".
**Suggested fix:** refuse a second active plan of the same kind, refuse non-working employees, refuse submit unless `status = active`, restrict `submitted_by` to the employee, and add a separate manager response and signature (new columns, migration).

#### H6. Monthly check-in: two approval systems, no date or time checks, self-scheduling, any training id
**Severity:** High.
**Affected:** `MW:307-423` (`MonltyCheckInStore`, the old form), `MW:545-632` (`scheduleRequest`), `MW:765-870` (`finalize`), `MM:238-363` (phone store), `MM:650-712` (`employeeConfirmMeeting` sets `status = Confirm` and ignores `approval_status` and the posted `status`), `MM:916-976` (phone approve sets `approval_status`).
**Trigger (run):** (a) `scheduleRequest` with `18:00` to `09:00` on `2020-03-05`: success. (b) The HR HOD scheduled a check-in for themselves: success. (c) The old web form with `tranining_id = 99999` and `end < start` created the check-in and a learning request for training 99999. (d) The phone store accepted `18:00` to `09:00`; the Commis then confirmed it on the phone (`status = Confirm`, `approval_status` still `pending`); the web list (`approvedList`) did not contain it and `finalize` replied "Check-in must be approved before it can be finalized." (e) `finalize` succeeded for a check-in dated 2020 and for one dated 2031.
**Expected vs actual:** rule 8 (one flow, valid times, no self-scheduling, own-resort training) / the phone and web flows cannot complete each other's check-ins and nothing validates the meeting.
**Root cause:** two columns (`status`, `approval_status`) track one approval; validation is `required` only; `tranining_id` is not scoped to the resort; `getPerformanceScopedEmpIds` returns null (everyone) for HR, which includes the HR user.
**Suggested fix:** drop `status` approval in favour of `approval_status` everywhere (phone confirm sets `approved`), add `date|after_or_equal:today`, `end_time after:start_time`, refuse `emp_id = own id`, validate `tranining_id` with `Rule::exists(...)->where('resort_id', ...)`, and require the date to have passed (or the start time reached) before `finalize`.

#### H7. The hourly job that marks check-ins "Conducted" never changes anything
**Severity:** High.
**Affected:** `AC:handle` (`where('date_discussion', $today)` with `$today = now()->format('d/m/Y')`), `Console/Kernel.php:30`.
**Trigger (run):** a `Confirm`/`approved` check-in dated today with `end_time = 02:00`, run `php artisan monthly-check-in:update-status`: still `Confirm`. A 3-day-old confirmed check-in: still `Confirm`.
**Expected vs actual:** rule 8 (marked Conducted after its end time, any past day, only if approved) / never.
**Root cause:** `date_discussion` is a DATE column but the job compares it to a `d/m/Y` string; it also only looks at today and compares the time as text (`'H:i'` strings wrap at midnight).
**Suggested fix:** compare with `whereDate('date_discussion', '<=', today())` and a proper datetime (`concat(date_discussion,' ',end_time) <= now()`), keep `status = Confirm` and `approval_status = approved` as conditions.

---

### 5. Medium

#### M1. Bonus settings accept nonsense and are readable by every employee
**Severity:** Medium.
**Affected:** `BN:index` (no role check), `BN:update` (`bonus_percentage` up to 1000, `month` any 20-character string, `year` and `month` optional), `PR:3465-3474` (matches `month` to `F` format and `year`), `PR:3660`.
**Trigger (run):** the HR HOD saved rank 6 with 1000%, month `Smarch`, year 2000: success. A rank saved without month/year is never matched by payroll. The line worker opened the bonus page (view returned) and (separately) listed all KPIs.
**Expected vs actual:** rule 9 / no range, month or privacy rule.
**Root cause:** the validator is `nullable|numeric|min:0|max:1000`; the page has no gate.
**Suggested fix:** `between:0,100`, `Rule::in([January..December])`, `year` required, and the same HR/GM/head gate on `index` that `update` has.

#### M2. Every employee can list and open every KPI with its budget
**Severity:** Medium.
**Affected:** `KC:KpiList` (the AJAX list has no role gate), `KC:521-529` (`show` returns the full KPI JSON), `KC:viewPage`.
**Trigger (run):** the line worker called `KpiList` (8 resort goals with `PropertyGoalbudget` such as 20,000,000) and `show` on a goal.
**Expected vs actual:** rule 9 (HR, GM and heads only) / any employee with the page.
**Root cause:** only `checkResortPermission` guards the route; the controller never checks the role.
**Suggested fix:** one `canViewKpi()` helper (HR, GM, rank 1/2) in the list, show and view actions.

#### M3. The "Reminders ON" switch on a cycle does nothing
**Severity:** Medium.
**Affected:** `CY:318,401` (stored as `CycleReminders = ON/OFF`); no command, job or scheduler line reads it (`grep CycleReminders` finds only `CycleController` and the model).
**Expected vs actual:** rule 10 (reminders 3 days before and on the last day of each window to people who have not finished) / no reminder is ever sent.
**Suggested fix:** a daily command that finds children with an open window ending in 3 days or today and `CycleReminders = ON`, and calls `Common::notifyEmployees` (one per person per day).

#### M4. Performance meetings: links never expire, answers can be changed forever, no edit or cancel, guest list open
**Severity:** Medium.
**Affected:** `routes/web.php:39-40`, `PM:759-835` (`showMeetingResponse`, `submitMeetingResponse`: no date or status check), `PM:340-548` (`SendMeetingLink`: `date` not checked against today, no edit or cancel route exists), `PM:232-261` (`meetingDetailPage`: only resort filter).
**Trigger (run):** the HR HOD scheduled a meeting two days in the past (accepted). The invitee's link accepted the invitation, then declined it again with a new reason; final status `declined`. The line worker opened the guest list of that meeting (names and emails shown).
**Expected vs actual:** rule 10 / no expiry, no cancel, any employee sees any meeting's guests and decline reasons.
**Root cause:** the public response keys only on the random 48-character token; the detail page has no scope check (the list data does, `meetingsListData`).
**Suggested fix:** refuse a response after the meeting end or when cancelled; add `cancelled_at` and edit/cancel actions that notify guests; apply `getPerformanceScopedEmpIds` plus organiser/guest check in `meetingDetailPage`; `date|after_or_equal:today`.

#### M5. Any employee can list all employees and all review forms through the cycle helper endpoints
**Severity:** Medium.
**Affected:** `CY:110-237` (`CycleFetchEmployees`), `CY:238-303` (`CycleFetchTemplate`); no `hasFullDataAccess` check (the create/store actions have one).
**Trigger (run):** as the line worker, `CycleFetchEmployees` returned 32 employees (name, gender, joining date, department, position, nationality filters) and `CycleFetchTemplate` returned the form names; `CycleStore` itself was refused.
**Expected vs actual:** HR/GM only, like cycle creation / any signed-in employee.
**Suggested fix:** the same `Common::hasFullDataAccess()` gate as `create()` and `CycleStore`.

#### M6. The phone check-in store fails when the app sends an empty training
**Severity:** Medium.
**Affected:** `MM:238-363` (`isset($request->tranining_id)` is true for `''`, `LearningRequest::create` with no manager; the `required_with` rule does not fire on an empty string), `MM:287-298` (the date is stored as sent).
**Trigger (run):** `tranining_id = ''` returned `{"success":false,"message":"Server error"}` (log: `learning_manager_id cannot be null`); without the key it succeeded and stored `tranining_id = 0`. A `d/m/Y` date also fails (the column is DATE; the web form parses it with `parseDate`).
**Expected vs actual:** an optional training that is blank creates no learning request / a 500.
**Suggested fix:** `if (!empty($request->tranining_id))`, store `null`, and parse the date with one helper shared with the web.

#### M7. A cycle's `status` never changes, so "active cycles" is always 0
**Severity:** Medium.
**Affected:** `performance_cycles.status` (`Pending/OnGoing/Close`, default `Pending`), `Services/Wisdom/WisdomTools.php:1720` (counts `OnGoing`), `Support/Demo/DemoVerifier.php:245`; no controller or command sets `OnGoing` or `Close`.
**Trigger (run):** all 14 cycles of resort 26, including ones whose windows ended in April, are `Pending`; Wisdom AI's `active_cycles` therefore returns 0.
**Expected vs actual:** a status that follows the dates (and Cancelled, rule 2) / always `Pending`.
**Suggested fix:** set it from the dates in the daily command from M3 (Pending before the start, OnGoing between start and end, Close after) and by the Cancel action.

---

### 6. Low

#### L1. A master admin without an employee record can approve or reject any check-in
**Severity:** Low.
**Affected:** `MW:670-712` (`employeeApprove`) and `MW:713-764` (`employeeReject`): `if ($authEmpId && $checkin->emp_id != $authEmpId)` skips the check when the signed-in admin has no employee row.
**Trigger (run):** the master admin (240) approved the Commis's check-in: "Check-in approved".
**Expected vs actual:** only the invited employee / any admin without an employee row.
**Suggested fix:** refuse when `$authEmpId` is null or different.

#### L2. KPI rating bands are unchecked
**Severity:** Low.
**Affected:** `KC:682-720` (`updateKpiConfig`).
**Trigger (run):** `poor = -50`, `fair = 999`, `good = 10`, `superb = 1`, `poor_range = 'x'`: saved.
**Expected vs actual:** poor < fair < good < superb and matching ranges / anything.
**Suggested fix:** validate ascending values and a range format.

#### L3. Date formats differ across the module
**Severity:** Low.
**Affected:** `CY:304` (`d/m/Y`), `PM:340` (`m/d/Y`), `MW` (`parseDate` tries `d/m/Y` then any), `MM:287` (raw).
**Expected vs actual:** one format / four.
**Suggested fix:** one shared parser (see M6).

#### L4. A GET request changes data
**Severity:** Low.
**Affected:** `RC:559-611` (`exportGmReview` sets `exported_at` and saves on a GET).
**Suggested fix:** record the export in a POST or leave the read side-effect free.

#### L5. PIP/PDP duration and position are free text and unrelated
**Severity:** Low.
**Affected:** `PP:89-124` (`duration` is `string|max:100`, no start/end dates; `position_id` any position of the resort, not the employee's).
**Expected vs actual:** a start and end date and the employee's own position / free text.
**Suggested fix:** replace `duration` with `start_date` and `end_date`; take the position from the employee.

---

### 7. New features (decided by the product owner)

#### N1. HR "Reopen review" action
Per participant, with a required reason, who and when recorded, clearing the part's signature so the person re-signs (rule 1; needed for C1).

#### N2. Cancel cycle
A `Cancelled` status that keeps all reviews and PDFs, replaces delete for any cycle with activity (rule 2; needed for C2).

#### N3. Review form versions
"Duplicate as new version" and a read-only lock on forms used by a cycle (rule 4).

#### N4. Cycle reminders and automatic status
A daily command sending the 3-day and last-day reminders and moving a cycle to OnGoing/Close (rules 10; M3, M7).

#### N5. Meeting edit, cancel and link expiry
Edit and cancel a performance meeting with guests notified; the response link closes after the meeting (rule 10; M4).

#### N6. Close KPI
A `closed` status for finished KPIs instead of deletion, with append-only actual results (rule 6; H4).

---

## Module 18: Incidents

Module file: `incidents-audit.md`

Date: 2026-12-30. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 2 Critical, 6 High, 8 Medium, 4 Low, 8 new features.

**How findings were verified:** the real controllers and the hourly command were run against the local database (`newhr5656`, resort 26) inside transactions that were rolled back, as the HR HOD (admin 250, employee 179), HR ExCom (259, employee 188, member of committee 11), GM (258, employee 187), F&B HOD (248), Engineering ExCom (295), the Commis (245, employee 174), employees 176 and 203 (involved person and witness), an Engineering line worker (296) and the master admin (240, no employee row). Controllers were called directly, so route middleware was read separately (`checkResortPermission` only). Items marked "code-read" were traced in the source but not executed. All test incidents, statements, meetings, settings and compliance rows were rolled back.

**Short names used below** (all under `app/` unless a path is given)

| Short | File |
|---|---|
| `IC` | `Http/Controllers/Resorts/Incident/IncidentController.php` (list, view, assign, investigation, approval, PDF, delete) |
| `IM` | `Http/Controllers/Resorts/Incident/IncidentMeetingController.php` |
| `CC` | `Http/Controllers/Resorts/Incident/ConfigurationController.php` (settings; HR only) |
| `DC` | `Http/Controllers/Resorts/Incident/DashboardController.php` |
| `RC` | `Http/Controllers/Resorts/IncidentReportController.php` (reports; HR/GM) |
| `API` | `Http/Controllers/API/IncidentController.php` (phone: report, statements) |
| `CMP` | `Console/Commands/CheckIncidentCompliance.php` (hourly, `Kernel.php:48`) |
| `REM` | `Console/Commands/IncidentMeetingReminder.php` (daily 09:00, `Kernel.php:27`) |
| `CM` | `Helpers/Common.php` (`scopeIncidentsForViewer` 4822, `canViewIncidentInvestigation` 4908, `isIncidentHR` 4885) |

---

### 1. Module overview and files audited

- **Reporting (phone).** An employee reports an incident (`API::AddIncident`): name, date/time, location, category and sub-category, victims, involved employees, witnesses, attachments. It is stored with status `Reported`; HR and the reporter's manager are notified. On the phone the reporter sees only their own reports; involved employees and witnesses see only a statement request (`getStatementRequest`, `myStatements`, `provideStatement`).
- **Handling (web).** HR assigns priority and one or more committees (`IC::assign`); an investigator records findings (`IC::storeInvestigation`, a new `incidents_investigation` row per save); HR can ask involved people and witnesses for statements (`requestEmployeeStatements`); HR sends the case to the GM (`approve`, status `Approval Pending`); the GM or a delegate approves or rejects with a snapshot signature (`approveOrReject`); the PDF report is available once `Approved`.
- **Meetings, settings, dashboards.** Investigation meetings with calendar and a daily reminder (`IM`, `REM`); HR-only settings for categories, sub-categories, committees, follow-up actions, outcome types, actions taken, resolution timelines, meeting reminder, severity levels and stage list (`CC`); HR/HOD/ExCom/admin dashboards (`DC`); predefined reports and AI insights for HR/GM (`RC`).
- **Compliance.** An hourly job raises a "Ministry is not notified" breach for High-priority, Severe incidents older than 48 hours (`CMP`).
- **Local data seen (resort 26):** 11 incidents (10 `Reported`/early stages), 2 categories, 3 sub-categories, 2 committees (members include the GM and HR ExCom), stage list of 11 stages including `Resolved`, severity levels Minor/Moderate/Severe, resolution timelines High 2 / Medium 4 / Low 6 business days.

**Checked and working (no finding):**
- **Resort and department scope.** Lists, detail, meeting list/detail and dashboards use `scopeIncidentsForViewer` / `scopeMeetingsForViewer`; an Engineering ExCom got 404 on another department's incident and 403 on its investigation page; a department head sees only their own department's cases; committee membership opens a single case but never widens the lists.
- **Settings.** Every create/update/delete in `CC` is HR-only (`isIncidentHR`) and resort-scoped; the line worker's delete was refused (403).
- **Typed approval statuses.** `storeInvestigation` refuses `approved`, `rejected` and `resolved` (403) and `approveOrReject` is limited to the GM or an authorised delegate.
- **PDF.** Only for status `Approved`, only for people who can view the investigation, with all signatures.
- **Phone.** Victims, involved people and witnesses must be employees of the reporter's resort; statements are accepted only from involved people or witnesses (a reporter who is neither was refused); the signature must exist in the profile.
- **Reports.** `RC` is restricted to HR, GM and master admin.
- **Notifications** exist for assignment, statement request, GM approval, decision, new report, meeting scheduled/rescheduled/cancelled and committee removal, and are wrapped in try/catch.

**Not traced:** the report calculations and AI insights text in `RC`/`DC` (including the cached insights), the chart numbers on the dashboards, the attachment download route used by the meeting and incident pages, the PDF template, `API::incidentDetails` (beyond the access filter), `getPreventiveInsights`, `IncidentNotificationMail`, the People › Compliance screens that read the compliance rows, and the Blade/JS of the incident pages.

---

### 2. Clarified business rules (decided by the product owner)

1. **Stages are a fixed order and locked.** Stages move forward only through their own action (HR assigns, an investigator records, HR sends to the GM, the GM approves or rejects, HR closes as Resolved). Nobody can type a stage. After the GM approves, the report is locked; only HR can reopen it, with a recorded reason.
2. **GM approval.** The GM (or delegate) can decide only when HR has sent the case (stage `Approval Pending`) and an investigation exists. A remark is required to reject. A decision cannot be redone. A rejected case goes back to HR, who fixes and re-sends it; an approved case cannot be re-sent.
3. **Cancel, never erase.** An incident with an investigation, statement, meeting or approval cannot be deleted. HR can mark it Cancelled with a reason; it stays on record. Only a brand-new incident that nobody has touched can be deleted.
4. **Who records the investigation.** All HR department staff (HOD, ExCom, HR) and the GM can always record; members of the committee assigned to the incident can record for their incidents; nobody else (a department head can view their department's cases but not investigate).
5. **Statements.** One signed statement per person, locked once submitted. HR can request a follow-up, saved as a separate dated addendum (the first stays). Nothing is accepted after approval. "Request statement" notifies only people who have not yet submitted.
6. **New reports from the phone.** The phone lists only this resort's categories; the category and sub-category must belong to this resort and match each other; the date and time cannot be in the future; involved people, victims and witnesses must be working staff. The reporter may withdraw their own report only while it is still `Reported`.
7. **Meetings.** Only for open incidents; a real future date and time; each person once. The organiser or HR can edit all details; a reschedule or cancel notifies everyone (email and phone). A meeting that has taken place cannot be deleted or moved, only given notes.
8. **Settings.** A category, sub-category or committee that is in use cannot be deleted, only switched off (hidden for new cases, kept on old ones). The stage list is fixed by the system. Resolution timelines are a number of business days between 1 and 90.
9. **48-hour Ministry warning.** The 48 hours count from when the incident was reported, whether or not an investigation exists. Several victims are handled (one warning per incident). The warning closes automatically when the Ministry notification is recorded, and HR and the GM are told when it is raised.

---

### 3. Critical

#### C1. HR can set any stage when assigning, which skips the GM's approval and signature
**Severity:** Critical.
**Affected:** `IC:327-405` (`assign`: `'status' => 'required'` at `:345`, saved unchanged), the stage dropdown fed from `incident_configuration` (`IC:322`, `IC:450`).
**Trigger (run):** as the HR HOD, `POST incidents/assign` with `incident_id`, `priority = High`, `assigned_commiteee = [11]` and `status = Approved`, then `Resolved`, then `banana`: all succeeded, the incident's status became exactly that value each time, with no GM decision, no approver and no signature. The `PDF` gate (`IC:876-937`) only checks `status === 'Approved'`, so the report is then downloadable without a signed approval (signature name empty).
**Expected vs actual:** rule 1 (no typed stages; Approved only through the GM's decision) / any text becomes the stage.
**Root cause:** `assign` treats `status` as free input. The guard that blocks `approved`/`rejected`/`resolved` exists only in `storeInvestigation` (`IC:542-547`).
**Suggested fix:** remove `status` from `assign` (HR assigning sets `Assigned To`, nothing else); make the stage change only inside dedicated actions (assign, record investigation, send to GM, GM decision, resolve), each checking the current stage; keep the stage list read-only (see M4).

#### C2. Deleting an incident permanently erases an approved, signed case with all evidence
**Severity:** Critical.
**Affected:** `IC:938-974` (`destroy`: deletes witnesses, meetings with participants, investigations, employee statements, then the incident; no status check, no soft delete), route `routes/resort_route.php:1641`.
**Trigger (run):** the HR HOD deleted an incident in stage `Approved` that had two employee statements, a witness statement and a meeting: reply "Incident and related data deleted successfully.", the incident, statements (`stmts left 0`) and witness rows no longer exist. Nothing is kept, the GM's signature disappears, and uploaded attachments stay orphaned in storage.
**Expected vs actual:** rule 3 (cancel, never erase) / a hard delete at any stage by anyone with the delete permission (the line worker was refused only because the local page permission was off).
**Root cause:** no state check; `incidents` has no `deleted_at` or `Cancelled` status; the delete button visibility (`IC:148-163`) is only HTML.
**Suggested fix:** refuse delete when any investigation, statement, meeting or approval exists; add a `Cancelled` stage with `cancelled_by`, `cancelled_at`, `cancel_reason` (migration) and a Cancel action; allow delete only for an untouched `Reported` incident.

---

### 4. High

#### H1. The GM's approve/reject has no state checks; HR can re-send an approved case
**Severity:** High.
**Affected:** `IC:815-875` (`approveOrReject`), `IC:732-814` (`approve`).
**Trigger (run):** (a) the GM approved an incident in stage `Reported` that HR never sent and that had no investigation, with empty remarks: `success`, status `Approved`, GM signature "James Wilson" stamped. (b) The GM then posted `status = banana`: `success`, `approved_by` and `approved_at` were overwritten and nothing else changed (no validation of the value). (c) The HR HOD called `approve` on the approved incident: the stage went back to `Approval Pending` while the old GM signature stayed on the row.
**Expected vs actual:** rule 2 / any decision at any time, repeatable, with a stale signature left on a pending case.
**Root cause:** `approveOrReject` validates nothing (`status`, `remarks` are read raw) and does not look at the current stage; `approve` does not check the stage or that an investigation exists.
**Suggested fix:** validate `status` as `in:approved,rejected`, `remarks` required for reject; require current stage `Approval Pending` and at least one investigation row; refuse a second decision; in `approve` require stage "investigation recorded" (not Approved/Rejected/Cancelled) and clear any earlier decision fields on a rejected case when it is re-sent.

#### H2. An approved incident can still be changed after the GM signed
**Severity:** High.
**Affected:** `IC:459-627` (`storeInvestigation`: no stage check; `$incident_details->status = $request->status` at `:548`, adds another investigation row each save), `IC:327-405` (`assign`).
**Trigger (run):** after the GM approved, the HR ExCom saved the investigation with `status = Under Review` and new findings: success, stage `Under Review`, the PDF gate now refuses ("not yet finalized") although the signature is still stored. The HR HOD also re-assigned an approved incident to committee 12 and set it back to `Reported`. A save with no `status` field set the stage to an empty string (`status now: ''`).
**Expected vs actual:** rule 1 (locked after approval; only HR reopens, with a recorded reason) / the signed report can be edited and silently un-approved.
**Root cause:** no check of the current stage in either action; `status` is `nullable|string` and assigned unconditionally.
**Suggested fix:** refuse both actions when the stage is `Approved`, `Rejected`, `Resolved` or `Cancelled`; add an HR "Reopen" action (reason, who, when, history row) that clears the decision fields and returns the case to `Investigation In Progress`; never write an empty stage.

#### H3. Statements can be repeated, overwritten and added after approval
**Severity:** High.
**Affected:** `API:964-1131` (`provideStatement`: no check of an earlier submission or the incident stage; the employee branch `IncidentsEmployeeStatements::create` every time, the witness branch overwrites), `API:789-872` (`getStatementRequest` reports `can_submit = false` but nothing enforces it), `IC:628-731` (`requestEmployeeStatements`).
**Trigger (run):** employee 176 submitted a statement and then a second one: two rows (`statement rows for 176: 2`); witness 203 submitted "w1" and then "w2 changed after seeing others": the first text was overwritten and the signature re-snapshotted; after the incident was set to `Approved` employee 176 submitted a third statement (3 rows). `requestEmployeeStatements` called twice created two more in-app notifications per recipient (57 to 59 notification rows in the test) including for people who had already submitted.
**Expected vs actual:** rule 5 / unlimited re-submission, changes after the decision.
**Root cause:** the "already submitted" state is only a display flag on the read endpoint; the write endpoint has no state or uniqueness check; the request endpoint does not look at existing statements.
**Suggested fix:** in `provideStatement` refuse when the person already has a submitted row for the incident (witness: non-empty `witness_statements`) and when the stage is Approved/Rejected/Resolved/Cancelled; add a unique key on (`incident_id`, `employee_id`); store a follow-up request as a separate addendum row; in `requestEmployeeStatements` skip people who have submitted.

#### H4. The HR Head and HR ExCom cannot save an investigation unless they are on a committee
**Severity:** High.
**Affected:** `IC:459-627` (`$isHR = ($available_rank === "HR")` at `:480`, committee check at `:581-598`), `IC:407-458` (`investigation`, same `$isHR`), `CM:4885-4900` (`isIncidentHR` uses `Common::isHR`, which includes the HR department's HOD and ExCom).
**Trigger (run):** the HR HOD (rank HOD, HR department) opened the incident, assigned it, then `storeInvestigation`: `403 "You are not on a committee assigned to this incident."`. The HR ExCom could save only because they are a member of committee 11. The F&B HOD (own department) was refused the same way (correct under rule 4).
**Expected vs actual:** rule 4 (all HR department staff and the GM can always record) / only the rank labelled `HR` and the GM are exempt.
**Root cause:** two different definitions of "HR": the view/assign/approve gates use `Common::isHR`/`isIncidentHR` (department-based), the investigation save uses the rank name `HR`.
**Suggested fix:** replace the rank-name test with `Common::isIncidentHR()` in `investigation` and `storeInvestigation`.

#### H5. The hourly compliance job crashes when an incident has more than one victim and stops all resorts
**Severity:** High.
**Affected:** `CMP:50-72` (`victim.resortAdmin`, `->victim->position`, `->victim->department`; the `victim()` relation is a `belongsTo` on `victims`, `Models/Incidents.php:115`), scheduled at `Kernel.php:48`.
**Trigger (run):** an incident reported "for someone" with victims `176,179`, priority High, severity Severe, 3 days old, with an investigation row `Ministry_notified = No`: `php artisan CheckHourly:IncidentCompliance` stopped with `Attempt to read property "resortAdmin" on null`. Nothing was created for any resort.
**Expected vs actual:** rule 9 (several victims handled, one warning per incident) / the whole job aborts, so one such incident blocks every other breach in every resort until it is fixed.
**Root cause:** `victims` is a comma-separated list stored in a column the relation treats as one id; the map closure has no null guard and no per-incident try/catch.
**Suggested fix:** resolve victims with `explode(',', victims)`, build one description naming all of them, wrap each incident in try/catch so a bad row is skipped and logged.

#### H6. The phone accepts another resort's category and sub-category, a mismatched sub-category and future dates
**Severity:** High.
**Affected:** `API:290-476` (`AddIncident` rules at `:311-315`: `category_id => exists:incident_categories,id`, `subcategory_id => exists:incident_subcategories,id`, `date => date_format:Y-m-d`; stored at `:394`).
**Trigger (run):** as the Commis, `POST incident/add-incident` with category 236 and sub-category 481 (both belong to resort 200): `Incident created successfully`, stored on a resort 26 incident. Sub-category 29 (belongs to category 30) under category 29 with date `2030-01-01`: created.
**Expected vs actual:** rule 6 (this resort's categories only, a matching sub-category, no future date) / any existing ids and any date.
**Root cause:** the `exists` rules have no `resort_id` or `category_id` condition; there is no date upper bound.
**Suggested fix:** `Rule::exists('incident_categories','id')->where('resort_id', $this->resort_id)`, `Rule::exists('incident_subcategories','id')->where('resort_id', ...)->where('category_id', $request->category_id)`, `before_or_equal:today`, and refuse a future date with time.

---

### 5. Medium

#### M1. The phone category list returns every resort's categories
**Severity:** Medium.
**Affected:** `API:227-246` (`getCategories`: `IncidentCategory::select(['id','category_name'])->get()`, no `resort_id`), route `routes/api.php:474`.
**Trigger (run):** as the Commis (resort 26, which owns 2 categories), the call returned 7 rows, including resort 200's "Guest Safety", "Security & Theft", "Conduct & Harassment", "Property Damage" and a duplicate "Workplace Injuries".
**Expected vs actual:** rule 6 (only this resort) / all resorts, and the user can pick a foreign id (see H6).
**Suggested fix:** add `->where('resort_id', $this->resort_id)`.

#### M2. Investigation meetings are not validated, can be created on closed cases, and cannot be edited or kept
**Severity:** Medium.
**Affected:** `IM:201-380` (`store`: `meeting_time => required` only at `:210`, no incident stage check, participants not de-duplicated: the participant row is created before the "already notified" check at `:297-306`), `IM:414-482` (`inlineUpdate`: only date and time, `meeting_time` any string, no past-date check, in-app notification only), `IM:483-541` (`delete`: hard delete).
**Trigger (run):** on an `Approved` incident the HR HOD created a meeting dated `01/01/2020`, time `banana`, participants `[176, 176]`: success; stored time `00:00:00`, two participant rows for the same person. `inlineUpdate` moved it to `01/01/1999` with time `zzz`: success. `delete` removed the meeting that had "taken place". Subject, agenda, location and people cannot be changed after creation.
**Expected vs actual:** rule 7 / none of these are checked, and a reschedule sends no email (creation does).
**Root cause:** minimal validation; the participants loop mixes create and notify; `roles[$i]` is matched to participants by position, so duplicates shift the roles.
**Suggested fix:** `meeting_time => date_format:H:i`, `meeting_date => after_or_equal:today`, `participants => distinct`, refuse when the incident stage is Approved/Rejected/Resolved/Cancelled; add an edit action and a cancel action that notifies everyone (email and push) and keeps the record; refuse move/delete once the meeting date has passed.

#### M3. Categories, sub-categories and committees can be deleted while in use
**Severity:** Medium.
**Affected:** `CC:198-239` (`categoryDestory`: deletes the category and all its sub-categories), `CC:398-432` (`subcategoryDestory`), `CC:559-608` (`committeeDestory`: removes members; `incidents.assigned_to` keeps the dead id), the same for follow-up actions, outcome types and actions taken (`CC:921`, `1080`, `1239`).
**Trigger (run):** the HR HOD deleted category 29 which 8 incidents use: success, its 2 sub-categories were deleted too (`subcats left: 0`), so those incidents now show category "N/A". Deleting a committee assigned to cases (code-read) removes its members while `assigned_to` still lists the id, so members lose `canViewIncidentInvestigation` access without a case-level change.
**Expected vs actual:** rule 8 (in use means switch off, not delete) / hard delete.
**Suggested fix:** refuse delete when any incident references the item (or `assigned_to` contains the committee id); add `is_active` (migration) and a "switch off" action; hide inactive items from new reports and assignments.

#### M4. The stage list and resolution timelines accept anything
**Severity:** Medium.
**Affected:** `CC:764-788` (`saveStatus`: `status.* => string`, stored as a comma-joined string), `CC:692-720` (`storeResolutionTimeline`: only `string|max:255`), consumers `IC:57-80`, `DC:404-458`, `RC:154`.
**Trigger (run):** the HR HOD saved the stage list `["Reported","","New,Case","Reported"]`: stored as `Reported,,New,Case,Reported` (an empty stage and a stage split by the comma). `storeResolutionTimeline` accepted `banana`, `-3 Business Days` and `999999 Days` (the dashboards read the first number with a regex, so `banana` means no deadline and `-3` means 3).
**Expected vs actual:** rule 8 (fixed stages; timelines 1 to 90 business days) / free text that the code, the reports and the dashboards parse by magic strings (`Reported`, `Investigation In Progress`, `Approval Pending`, `Approved`, `Resolved`).
**Suggested fix:** drop the editable stage list (use a constant in code); validate timelines as `integer|between:1,90` and store the number.

#### M5. Re-assigning can wipe the assignment and silently remove people's access
**Severity:** Medium.
**Affected:** `IC:327-405` (`assign`: `assigned_to => json_encode($request->assigned_commiteee)`), `CM:4955-4965` (`incidentAssignedCommitteeIds`).
**Trigger (run):** `assign` with no committee stored the text `null` (the same value is already in local data, incident 2); assigning to committee 12 after 11 replaced the list, so committee 11's members lost access to the case with no notice. New members are notified; removed ones are not.
**Expected vs actual:** a case keeps at least the committee it was given unless HR changes it on purpose, and removed members are told / assignments are additive or confirmed.
**Suggested fix:** require at least one committee, validate `array|min:1`, notify removed members, and write an `incident_history` row for each assignment change.

#### M6. There is no step that resolves or closes an incident
**Severity:** Medium.
**Affected:** `IC:57-183` (`list` shows everything not `Resolved`), `IC:184-299` (`resolvedList`), `DC` tiles, `RC:153` (`isClosed`); no code sets `Resolved` except the free-text `assign` (C1).
**Trigger (run):** after approval an incident stays `Approved` forever and appears in the open list and the "Open" tile; the resolved list, "resolved percentage" and the resolved reports stay empty unless HR types `Resolved` into the assign dialog.
**Expected vs actual:** rule 1 (HR closes the case as Resolved) / no closing action.
**Suggested fix:** add a "Resolve" action for HR, allowed only from `Approved`, recording who and when (see N3).

#### M7. The investigation form accepts impossible dates and wipes the stage
**Severity:** Medium.
**Affected:** `IC:459-627` (`storeInvestigation` validator at `:488-510`: dates are `nullable` only, `convertToYmd` returns the raw string when parsing fails at `:462-468`; the Ministry block at `:573` tests the same field twice).
**Trigger (run):** start date `10/12/2026` with expected resolution `01/12/2026` (before the start): saved. A save without `status` set the stage to an empty string (see H2). Police, fire/rescue and Ministry notification dates and times are stored unchecked (a future date counts as "notified").
**Expected vs actual:** dates in `d/m/Y`, expected resolution on or after the start, notification dates not in the future / accepted.
**Suggested fix:** `date_format:d/m/Y`, `after_or_equal:start_date`, notified dates `before_or_equal:today`, and fix the duplicated condition (`Ministry_notified_date && Ministry_time`).

#### M8. The 48-hour warning misses cases and never clears
**Severity:** Medium.
**Affected:** `CMP:50-72` (`whereHas('Investigation', ...Ministry_notified = 'No')`, `created_at <= 48h ago`), dedupe `CMP:75-95`.
**Trigger (run):** (a) a High/Severe incident 3 days old with no investigation row is never flagged. (b) An incident with a first investigation row `Ministry_notified = No` and a later row `Yes` is still flagged (the older row matches) and the compliance row stays `Breached`; nothing ever resolves it. (c) The breach is keyed on `employee_id`, so two incidents for the same person with the same text are one warning.
**Expected vs actual:** rule 9 (clock from the report; auto-close when the Ministry is recorded; told to HR and the GM) / only HR is notified, nothing closes.
**Root cause:** the query depends on an investigation row; "notified" is evaluated per row, not per incident (latest value).
**Suggested fix:** base the check on `incidents` (`created_at`, priority, severity) and the latest recorded Ministry notification; on notification set the compliance row to resolved; notify HR and the GM.

---

### 6. Low

#### L1. The master admin gets an error on the investigation page and is refused on save
**Severity:** Low.
**Affected:** `IC:407-458` (`$loggedInUserId = $loggedInEmployee->id` at `:416`), `IC:459-627` (`abort(403, "Access Denied")` when no employee row), `CM:4908` (`canViewIncidentInvestigation` returns true for the master admin).
**Trigger (run):** as admin 240 (no employee row): the investigation page throws `Attempt to read property "id" on null`; saving returns `403 Access Denied`.
**Expected vs actual:** consistent: either allowed or a clear 403 / error.
**Suggested fix:** guard the null employee in `investigation` and decide whether the master admin may record (rule 4 says no: show a 403 message).

#### L2. A statement for another resort's incident id returns "Server error" and rolls back an outer transaction
**Severity:** Low.
**Affected:** `API:964-1131` (`incident_id => exists:incidents,id` has no resort condition; the scoped lookup returns null; `resolveIncidentAuthorization(null, ...)` fails; the catch runs `DB::rollBack()` at `:1126` without a transaction), same stray rollback at `API:469`.
**Trigger (run):** employee 176 posted `incident_id = 832` (resort 200): `{"success":false,"message":"Server error"}` and my test transaction was rolled back.
**Expected vs actual:** `422`/403 "not found" / 500 and a rollback of whatever transaction wraps the call.
**Suggested fix:** `Rule::exists('incidents','id')->where('resort_id', ...)`, remove the unmatched `DB::rollBack()` calls.

#### L3. The meeting reminder runs on one exact day and ignores phones and outside guests
**Severity:** Low.
**Affected:** `REM:remind` (`$today === $reminderDate->toDateString()`; `Common::notifyEmployees` per participant; external participants have no contact).
**Expected vs actual:** a reminder even if the job missed a day, plus a same-day reminder / only one chance.
**Suggested fix:** also remind on the day, record sent reminders per meeting, and store an email for outside guests if invitations should reach them.

#### L4. The phone calendar filter checks a category id without the resort
**Severity:** Low (code-read).
**Affected:** `API:629-770` (`incidentCalender`, `category_id => exists:incident_categories,id` at `:640`).
**Expected vs actual:** only this resort's ids / any id.
**Suggested fix:** the same resort-scoped `exists` as H6.

---

### 7. New features (decided by the product owner)

#### N1. Cancel incident
A `Cancelled` stage with reason, who and when, replacing delete for any case with activity (rule 3; needed for C2).

#### N2. Reopen incident
An HR-only action, with a required reason recorded in a history table, that unlocks a locked case and clears the decision fields (rule 1; needed for H2).

#### N3. Resolve incident
An HR action available only from `Approved`, recording who and when, which moves the case out of the open list (rule 1; M6).

#### N4. Follow-up statement as addendum
HR can request another statement from a person who already submitted; it is saved as a separate dated addendum and the original stays (rule 5; H3).

#### N5. Withdraw own report
The reporter can withdraw their own report from the phone while its stage is still `Reported` (rule 6).

#### N6. Edit and cancel an investigation meeting
Editable details and a cancel that notifies everyone and keeps the record; a meeting that has taken place is locked (rule 7; M2).

#### N7. Switch off categories and committees
An `is_active` switch for categories, sub-categories and committees instead of deleting those in use (rule 8; M3).

#### N8. Compliance warning closure and GM notice
The 48-hour warning closes automatically when the Ministry notification is recorded and the GM is told together with HR when it is raised (rule 9; M8).

---

## Module 19: Shop and shopkeeper

Module file: `shop-shopkeeper-audit.md`

Date: 2026-12-30. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 1 Critical, 4 High, 5 Medium, 4 Low, 7 new features.

**How verified:** the real controllers were run against the local database (`newhr5656`, resort 26) inside transactions that were rolled back, as shopkeeper 49 ("Tuck Shop", guard `shopkeeper`), the HR HOD (admin 250), the Commis (admin 245, employee 174) on the phone API, and (for the duplicate-email case) against resort 200's shopkeeper. Controllers were called directly, so route middleware was read separately (shopkeeper routes: `auth:shopkeeper`, `forcePasswordChange`, `revalidate`; the HR consent screen: `payroll.access` in its constructor; the shopkeeper list pages: `checkResortPermission`). Items marked "code-read" were traced but not executed. All test products, purchases and shopkeepers were rolled back.

**Short names used below** (all under `app/` unless a path is given)

| Short | File |
|---|---|
| `SP` | `Http/Controllers/Shopkeeper/PaymentController.php` (shopkeeper sales list, add sale, send consent, QR) |
| `SD` | `Http/Controllers/Shopkeeper/DashboardController.php` (dashboard list, profile, cash `deductAmount`, notifications) |
| `SC` | `Http/Controllers/Shopkeeper/ConfigurationController.php` (products, import) |
| `SL` | `Http/Controllers/Shopkeeper/ShopkeeperLoginController.php`, `ForgotPasswordController.php` |
| `MS` | `Http/Controllers/API/ShopController.php` (phone: dashboard, consent) |
| `WS` | `Http/Controllers/Resorts/Payroll/ShopkeeperController.php` (HR: create/edit/delete shopkeepers, their payments, bulk Paid) |
| `PCC` | `Http/Controllers/Resorts/Payroll/PaymentConsentController.php` (HR: confirm consent) |
| `PR` | `Http/Controllers/Resorts/Payroll/PayrollController.php` (`fetchStaffShop` 3014; settle 1354-1385) |
| `PX` | `Exports/PaymentsExport.php`, `Exports/ResortShopkeeperPaymentsExport.php` |

---

### 1. Module overview and files audited

- **Shopkeepers.** HR (`WS`) creates a shopkeeper for the resort (name, email, phone); a generated password is emailed and must be changed at first login. The shopkeeper logs in on a separate portal (`/shopkeeper`, guard `shopkeeper`, throttled login and reset).
- **Products.** Each shopkeeper keeps their own products (name, price, currency USD or MVR, generated QR) and can add them one by one, edit them, delete them, or import a spreadsheet (`SC`).
- **Sales and consent.** The shopkeeper adds a sale for an employee (product, quantity): the price is calculated on the server (`product price x quantity`), the purchase starts as `Pending Consent` and gets a QR; the employee approves or rejects it on the phone (`MS::consentRequestHandle`) and the purchase becomes `Consented` or `Rejected`. HR/Finance can also press Confirm on the web (`PCC`).
- **Settling.** Consented and Partial Paid purchases are deducted in the payroll run (`PR::fetchStaffShop` sums them, locking the run settles them oldest first into `payroll_deducted`). The shopkeeper can record cash received before the payroll cutoff day (`SD::deductAmount`, into `cash_paid`); HR/Finance HOD or ExCom can mark purchases Paid in bulk (`WS::bulkUpdatePaymentStatus`).
- **Local data seen (all resorts):** 603 purchases (470 Paid, 50 Consented, 50 Pending Consent, 29 Rejected, plus 4 priced in MVR), 3 shopkeepers (2 in resort 26), 8 purchases that are Paid with no cash and no payroll deduction recorded, 6 consent requests older than 30 days; resort 26 payroll cutoff day 25.

**Checked and working (no finding):**
- **Resort and shop isolation.** Every shopkeeper query is filtered by `shopkeeper_id`; the sale form checks the employee belongs to the shopkeeper's resort and the product belongs to the shopkeeper; QR image, exports and notifications are scoped; the phone endpoints are scoped to the signed-in employee's own `emp_id` and `productDetails` requires the same resort; the HR pages filter by `resort_id`.
- **Server-side pricing.** The price posted by the browser is ignored; the amount is `product price x quantity` calculated on the server.
- **Consent state.** The phone refuses to change a purchase that is no longer `Pending Consent` ("can't be changed"), and refuses another employee's purchase; HR's confirm refuses anything not `Pending Consent`.
- **Cash recording.** `deductAmount` runs in a transaction with a row lock, only on `Consented`/`Partial Paid`, never above the outstanding amount, and is blocked from the cutoff day (day 25 locally) on.
- **Payroll settling.** The locked run settles exactly what it deducted, oldest first, and never above the outstanding balance (`PR:1354-1385`).
- **Bulk Paid.** Limited to HR/Finance HOD or ExCom (`WS::canUpdatePaymentStatus`) and to the HR user's own resort.
- **Login and passwords.** Shopkeeper login and reset are throttled, a missing user costs the same hash check, the new password needs 12 characters with mixed case, numbers and a breach check, and the current password is required to change it.

**Not traced:** the Blade views and JavaScript of the shopkeeper portal, the QR content consumed by the phone app (the URL printed in the QR, `shop/consent-request/{base64 id}`, has no web route), the product import template, `ShopkeeperRegistartionEmail`, the Payroll dashboard estimate (`DashboardController:376`, which does convert MVR, unlike the run), the payslip display of the shop deduction, and the People › Exit screens beyond confirming they do not read `payments`.

---

### 2. Clarified business rules (decided by the product owner)

1. **Currency is remembered on each purchase.** Every purchase stores the product name, unit price and currency at the time of sale. Payroll, HR screens, exports and the phone convert using the stored currency and the resort's exchange rate. Later product edits never change old purchases.
2. **Consent is the employee's.** Only the employee can consent, on their phone. If an employee has no phone access, HR records it as "consented in person" with a required reason; this is marked on the purchase and in the payroll detail.
3. **Consent has a life.** A pending request expires after 7 days (status Expired; it can be re-sent once as a new request). "Send Consent" works only on Pending requests. Rejected is final (the shopkeeper makes a new sale if needed) and the employee can add a short reason that the shopkeeper sees.
4. **Cash is confirmed by the employee.** When the shopkeeper records cash, the employee confirms on the phone before it counts (until then the balance stays owed). HR's bulk "Paid" becomes "Settle" and must record the amount, how it was settled (e.g. cash at the office, written off) and a note. A purchase is Paid only when cash + payroll deduction + settled amount equal its price.
5. **Sale checks.** Price above 0 and at most 10,000; quantity 1 to 99; the sale total must fit (an error instead of a silent cap); only Active employees on payroll can be sold to; a product name cannot repeat within a shop, including inside one import.
6. **No deduction cap (decided to leave as is).** Payroll deducts everything owed in the run, with no monthly cap and no limit at the time of sale. The net salary can therefore go below zero (for example one employee already owes $750).
7. **Switch off, never erase.** A product or shopkeeper with any purchase cannot be deleted; it is switched off (no new sales, history stays). A switched-off shopkeeper cannot log in. Only items with no purchases can be deleted. A purchase keeps its own product name and shopkeeper.
8. **Exit.** The exit checklist and final settlement show the outstanding shop balance (converted to one currency). It is deducted from the final pay and anything left is recorded as owed. New sales to an employee with an open exit are blocked.
9. **Employee notices and view.** The employee is notified automatically when a sale is made, when payroll deducts and when a purchase is settled. The phone shows each purchase in its own currency, correct totals with cents, an "amount still owed" figure and the full history (not just this month).

---

### 3. Critical

#### C1. Purchases priced in MVR are deducted from salary as if they were USD
**Severity:** Critical (money).
**Affected:** `PR:3014-3095` (`fetchStaffShop`: `SUM(GREATEST(0, payments.price - cash_paid - payroll_deducted))` at `:3061` is treated as USD; MVR conversion only multiplies by the rate at `:3067`), `PR:1354-1385` (settle: "Prices are USD" comment at `:1360`), `SC:155-200` and `SC:224-262` (a product may be `USD` or `MVR`), `SP:220-298` (`store`: the purchase row keeps only `product_id`, `quantity`, `price`; no currency), table `payments` (no currency, name or unit-price column).
**Trigger (run):** the shopkeeper created a product "ZZ mvr" priced 150 in MVR and sold one to the Commis; the Commis consented on the phone. The payroll fetch for a USD run returned the purchase as `price 150, deduction 150` (the same rule applies in an MVR run: 150 x 15.42 = MVR 2,313 instead of 150). The correct amount is 150 / 15.42 = about $9.73. The HR shopkeeper screen (`WS:338-345`) and the Payroll dashboard estimate (`DashboardController:376`) do convert MVR, so the three places disagree. Local data has 4 MVR purchases (one Consented, 300).
**Expected vs actual:** rule 1 (currency and unit price stored on the purchase, converted on use) / MVR purchases are overcharged about 15 times; if the shopkeeper edits a product's currency after the sale the old purchase silently changes meaning.
**Root cause:** the currency lives only on the product and is read by join on screens that remember to; payroll does not join products and assumes USD.
**Suggested fix:** add `currency`, `product_name`, `unit_price` (and `shopkeeper_name` if needed) to `payments` (migration, back-filled from the current product) and set them in `store`; convert by `payments.currency` in `fetchStaffShop`, the settle block, the HR page and total, the exports and the phone; stop joining `products` for display.

---

### 4. High

#### H1. HR/Finance can consent to a purchase for the employee
**Severity:** High.
**Affected:** `PCC:102-145` (`confirmPurchased`), `PCC:47-100` (`index` lists any employee's purchases), routes `routes/resort_route.php:983-984`, controller middleware `payroll.access`.
**Trigger (run):** the HR HOD confirmed a `Pending Consent` purchase of the Commis through the web endpoint: `{"status":"success","message":"Payment Conscented successfully"}`, status `Consented`. Nothing records that the consent did not come from the employee; the shopkeeper is told "confirmed/approved by <employee name>".
**Expected vs actual:** rule 2 (employee only; in-person consent with a reason and a marker) / any HR/Finance user can create the consent that authorises a salary deduction, in the employee's name.
**Root cause:** consent is a single status flip with no actor column; the web path reuses the employee's status.
**Suggested fix:** remove the web confirm, or turn it into "Record consent in person" that requires a reason and stores `consented_by` and `consent_channel` (`employee_app` / `in_person_hr`); show the channel in the payroll detail and exports; fix the notification text accordingly.

#### H2. Cash and "Paid" can be recorded without the employee or an amount
**Severity:** High.
**Affected:** `SD:233-270` (`deductAmount`: the shopkeeper alone adds to `cash_paid`), `WS:444-490` (`bulkUpdatePaymentStatus`: `update(['status' => 'Paid'])` at `:467` with no amount).
**Trigger (run):** (a) with the date moved before the cutoff, the shopkeeper recorded cash of 30 on a Consented purchase of 30: `Cash payment recorded.`, status `Paid`, `cash_paid 30.00`; the employee was never asked and the payroll deduction for that purchase disappears. (b) The HR HOD bulk-marked a Consented purchase Paid: status `Paid`, `cash_paid 0.00`, `payroll_deducted 0.00`, `price 30.00`. The local data already has 8 such purchases ("paid_short"), and the employee sees them as paid without any record of how.
**Expected vs actual:** rule 4 (employee confirms cash; HR settles with amount, method and note; Paid only when the three amounts add up) / the shopkeeper can zero an employee's debt alone and HR can mark it paid with nothing recorded.
**Root cause:** both actions write the status directly; `status = Paid` is not derived from the amounts.
**Suggested fix:** record cash as a pending `cash_payments` row that the employee confirms on the phone; replace the bulk action with a "Settle" form storing `settled_amount`, `settle_method`, `settle_note`, `settled_by`; compute `Paid` only from `cash_paid + payroll_deducted + settled_amount >= price`; add a one-off report/migration listing the existing short "Paid" purchases.

#### H3. Deleting a product or a shopkeeper hides purchases that are still deducted
**Severity:** High.
**Affected:** `SC:201-223` (`destroy`: hard delete, no purchase check), `WS:248-270` (`destroy`: `$shopkeeper->delete()`, the model has no soft delete), joins on `products`/`shopkeepers` in `SP:68-80`, `SD:42`, `WS:309-316`, `PX:35`, `MS:63-80`, `PCC:50-58`.
**Trigger (run):** the shopkeeper deleted a product that had a Consented purchase of the Commis: the purchase row stays but no longer joins any product, so it vanishes from the shopkeeper's, HR's and the phone's lists and exports; the payroll detail list dropped the product (`["Cigarette"]` only) while the total query (`PR:3055-3063`, no products join) still deducts it (code-read for the total). HR then deleted a shopkeeper who was still owed a Consented purchase: `Shopkeeper deleted successfully.`, the shopkeeper row is gone, the purchase is still there and still deducted, and no screen can show or settle it.
**Expected vs actual:** rule 7 (switch off, never erase) / hard delete with money outstanding.
**Root cause:** no state check and no soft delete; screens use inner joins on rows that can disappear.
**Suggested fix:** refuse delete when any purchase references the product or shopkeeper; add `is_active` (migration), a "switch off" action, no new sales for inactive items, and refuse login for an inactive shopkeeper; stop depending on the product row for display (see C1).

#### H4. Products and sales are not validated; errors expose raw SQL
**Severity:** High.
**Affected:** `SC:155-200` (`store`: `product_price => required|numeric`), `SC:224-262` (`inlineUpdate`), `SC:317-370` (`submit`/import), `SP:220-298` (`store`: `quantity => integer|min:1`, no max; employee `Rule::exists('employees','id')->where('resort_id', ...)` ignores status; the catch returns `$e->getMessage()` at `:294`), `SP:189-200` (`add` lists every employee including Inactive).
**Trigger (run):** the shopkeeper saved products priced `-5`, `0` and `99999999`. A sale of 2 of the `-5` product stored `price -10.00`. A sale of 999 of the 99,999,999 product was stored as `99999999.99` (silently cut by the decimal(10,2) column, so the real total is lost). A sale was accepted for Inactive employee 172. There is no quantity limit. A failed save returns the database error text to the shopkeeper's browser.
**Expected vs actual:** rule 5 / anything is accepted and capped silently.
**Root cause:** price and quantity have no `min`/`max`; employee existence ignores `status` and payroll membership; the exception message is returned.
**Suggested fix:** `price => numeric|gt:0|max:10000`, `quantity => integer|between:1,99`, check the total against the column range, `Rule::exists('employees','id')->where('status','Active')` plus a payroll-membership check, refuse duplicate names inside the import, and return a generic message (log the exception).

---

### 5. Medium

#### M1. Consent requests never expire, and "Send Consent" is a dead end on Rejected and Paid purchases
**Severity:** Medium.
**Affected:** `SP:352-398` (`sendConsent`: no status check), `SD:132-150` and `SP:164-183` (the table shows "Resend Consent" for Rejected), `MS:194-272` (`consentRequestHandle`: only `Pending Consent` can change; no reason field).
**Trigger (run):** the shopkeeper pressed Send Consent on a Rejected purchase and on a Paid purchase: both returned success and notified the employee; the employee then got "This purchase is Rejected; it can't be changed." Six requests in the local data are older than 30 days and still pending.
**Expected vs actual:** rule 3 (7-day expiry, Pending-only resend, final rejection with a reason) / endless requests and a resend that can never succeed.
**Suggested fix:** `sendConsent` only for `Pending Consent` and not expired; a daily job sets `Expired` after 7 days; add `reject_reason` to the phone call and show it to the shopkeeper; remove the Rejected resend button.

#### M2. The outstanding shop balance is not part of exit or final settlement
**Severity:** Medium (code-read).
**Affected:** the People › Exit code (`Resorts/People/...`) has no reference to `payments`; only `PR:3014` reads purchases.
**Expected vs actual:** rule 8 / a leaver's unpaid purchases are noticed only if a payroll run happens to include them (non-Active employees' purchases are not listed anywhere).
**Suggested fix:** read `payments` (converted) in the exit checklist and final settlement, deduct it from final pay, record any remainder as owed, and block new sales for an employee with an open exit.

#### M3. The employee is not told when a sale is made, deducted or settled
**Severity:** Medium.
**Affected:** `SP:220-298` (`store` sends nothing; the push goes out only in `sendConsent` `:352-398`), `PR:1354-1385` (no notification when payroll deducts), `WS:444-490` (the bulk action notifies the shopkeeper only).
**Expected vs actual:** rule 9 / the employee learns of a sale only if the shopkeeper also presses Send Consent, and never of a deduction or a settlement.
**Suggested fix:** use `Common::notifyEmployees` at sale, at payroll lock (per employee, amount) and at settlement, wrapped in try/catch.

#### M4. The phone's shop totals are wrong
**Severity:** Medium.
**Affected:** `MS:32-110` (`employeeDashboard`: `SUM(payments.price * payments.quantity)` at `:65`, `(int) $totalSpentThisMonth` at `:92`, USD and MVR added together, `startOfMonth()` only; `consentRequestHistory` `:273-310` also month-only).
**Trigger (run):** a purchase of 3 x $10 (stored price 30) showed `total_spent 90.00` in "most spent". The totals add MVR and USD, cut cents off and cover only the current month.
**Expected vs actual:** rule 9 / inflated, mixed and truncated figures.
**Root cause:** `payments.price` already includes the quantity (`SP:250`); no currency grouping; integer cast.
**Suggested fix:** sum `price` only, group by currency (or convert), return decimals, add an "owed" figure (`price - cash_paid - payroll_deducted`) and a history endpoint without the month limit.

#### M5. Shopkeeper profile uses raw file functions and accepts unchecked fields
**Severity:** Medium.
**Affected:** `SD:160-232` (`UpdateProfile`: `Common::uploadFile`, `File::exists(public_path(...))`, `File::delete` at `:206-212`; `name` and `contact_no` assigned with no validation at `:191-192`; the photo type is not validated).
**Expected vs actual:** all uploads go through `StorageHelper` / names and phone validated / raw `public_path` (the project rule: production uses the Wasabi disk, so photos work locally and silently break there), an empty name or any text as phone is saved, and any file type can be uploaded as a photo.
**Suggested fix:** validate `name` (required, max 255), `contact_no` (same regex as HR's form), `profile_photo` as `image|mimes:jpg,jpeg,png|max:2048`, and store/delete through `StorageHelper`.

---

### 6. Low

#### L1. Creating a shopkeeper with an email used in another resort returns a raw server error
**Severity:** Low.
**Affected:** `WS:135-200` (`store`: the duplicate check is per resort at `:165`), the DB has a global unique key `shopkeepers_email_unique`.
**Trigger (run):** the HR HOD created a shopkeeper with `shop@demo.thewisdom.ai` (resort 200's shopkeeper): an unhandled `UniqueConstraintViolationException` (HTTP 500).
**Expected vs actual:** a clear "email already in use" message / 500.
**Suggested fix:** check the email globally (case-insensitive) before creating, and reuse the same message.

#### L2. The shopkeeper dashboard filter is always true
**Severity:** Low.
**Affected:** `SD:42-49` (`status != 'Paid' OR status != 'Pending'`).
**Expected vs actual:** the intended exclusion of Paid and Pending purchases / every status is included.
**Suggested fix:** use `whereNotIn('payments.status', [...])` (or remove the condition if all statuses are wanted).

#### L3. HR's shopkeeper payment screen totals partly paid purchases at full price and only sees this year
**Severity:** Low.
**Affected:** `WS:338-345` (`totalAmount` sums `price` for every non-`Paid` row, so a Partial Paid purchase counts in full), `WS:303` and `WS:432` (`Carbon::createFromDate(now()->year, month, 1)`: a month filter always means the current year).
**Expected vs actual:** the outstanding amount (`price - cash_paid - payroll_deducted`) and a selectable year / full price and current-year-only.
**Suggested fix:** sum the outstanding amount (converted) and add a year selector.

#### L4. A leftover `dd()` in the product list
**Severity:** Low.
**Affected:** `SC:76-82` (`dd($fullPath)` inside the branch for QR values starting with `storage/`).
**Expected vs actual:** the row renders / the page would stop with a debug dump for any such value (none exist locally today).
**Suggested fix:** remove the branch, or the `dd()`.

---

### 7. New features (decided by the product owner)

#### N1. Purchase snapshot
`currency`, `product_name`, `unit_price` (and shopkeeper name) stored on each purchase and used everywhere (rule 1; needed for C1).

#### N2. "Consented in person" by HR
A recorded in-person consent with a required reason, shown on the purchase, the payroll detail and exports (rule 2).

#### N3. Consent expiry and rejection reason
7-day expiry with an `Expired` status and a one-time re-send, plus an optional reason when the employee rejects (rule 3).

#### N4. Employee-confirmed cash and HR "Settle"
Cash recorded by the shopkeeper waits for the employee's confirmation; HR's bulk Paid becomes Settle with amount, method and note; `Paid` is derived from the amounts (rule 4).

#### N5. Switch off products and shopkeepers
An active/inactive state instead of delete for anything with purchases; an inactive shopkeeper cannot log in (rule 7).

#### N6. Shop balance at exit
The exit checklist and final settlement show and deduct the outstanding balance; new sales to an employee with an open exit are blocked (rule 8).

#### N7. Employee notifications and "amount owed" view
Automatic notices at sale, deduction and settlement, plus an owed figure and full history on the phone (rule 9).

---

## Module 20: Dashboards, reports and search

Module file: `dashboards-reports-search-audit.md`

Date: 2026-12-30. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 1 Critical, 4 High, 7 Medium, 4 Low, 5 new features.

**How verified:** the real controllers were run against the local database (`newhr5656`, resort 26) inside transactions that were rolled back, as the HR HOD (admin 250), HR EXCOM (259), GM (258), master admin (240), the F&B HOD (248) and a Commis line worker (245). The custom report builder was driven through `store` and `runReport`; all 22 predefined report controllers were run (`run()` for every report key, 297 reports) as the HR HOD; the global search was called as the Commis and the F&B HOD; the dashboard routes were requested through the HTTP kernel to see who gets in. The GM got 403 on every report here because the local resort has not ticked the Reports page for the GM's position (the resort's choice, not a finding). Items marked "code-read" were traced but not executed. Everything created by the tests was rolled back.

**Short names used below** (all under `app/` unless a path is given)

| Short | File |
|---|---|
| `RC` | `Http/Controllers/Resorts/ReportController.php` (custom report builder: create, run, export, AI insights, delete) |
| `CF` | `config/report_fields.php` (what the custom builder may read: tables, fields, access level) |
| `PRA` | `Http/Controllers/Resorts/Concerns/PredefinedReportActions.php` (shared export and AI insight code for predefined reports) |
| `GR` | `Http/Controllers/Resorts/GrievanceReportController.php` (predefined Grievance and Disciplinary reports) |
| `MSC` | `Http/Controllers/Resorts/MasterSearchController.php` (global search box) |
| `LD` | `Services/LeaderDashboard.php`, `Http/Controllers/Resorts/LeaderDashboardController.php` (department head's master dashboard) |
| `LvD` | `Http/Controllers/Resorts/Leave/DashboardController.php` (birthday list and birthday broadcast) |
| `MD` | `Http/Controllers/Resorts/MasterDashboardController.php` (HR / HOD / GM / admin master dashboards) |
| `RD` | `Http/Middleware/RedirectIfNotCorrectDashboard.php` (sends each rank to its own dashboard) |
| `Common` | `Helpers/Common.php` (`canRunReport` 7206, `checkRouteWisePermission` 13163) |

---

### 1. Module overview and files audited

- **Dashboards.** About 60 dashboard routes (HR, HOD, XCOM, admin, per module, plus the master dashboards for HR, HOD, GM and admin). `RD` only redirects a person to the dashboard of their rank when they open the wrong one; it does not refuse. Whether someone may open a dashboard comes from the page ticks the resort gave their position (`config/route_permissions.php` maps each dashboard route to a page). The department head's master dashboard (`LD`) adds a team roster, a request list (leave and overtime decisions), health figures and events, all scoped to the head's department.
- **Custom reports (`RC`).** A user picks a data source from `CF` (25 sources such as Employees, Leave Requests, Attendance, Payslips), chooses fields and filters, and saves the report for the resort. Running a report reads the table, applies the resort filter and the department scope, turns ids into names, applies the filters on the displayed text, and can export to PDF, Excel or CSV with AI insights added. Salary and personal columns are hidden from people without that right (`Common::mayViewReportField`); access per source comes from `Common::canRunReport`.
- **Predefined reports (22 controllers, 297 reports).** Workforce Planning, Payroll, Visa, File Management, Survey, Learning, Grievance and Disciplinary, Incident, Accommodation, SOS, Compliance, Onboarding, Employee Master, Announcement, Probation, Promotion, Transfer, Resignation/Exit, Salary Advance/Loan, Salary Increment. Each has `index`, `run`, `export` and `insights`, gated by the Reports page tick and a constructor check (HR/GM, or the module's own rule).
- **Global search (`MSC`).** One search box returns employees, vacancies, announcements, departments, positions, learning programmes, documents, applicants, public holidays, leave requests and shopkeepers.
- **Birthday broadcast (`LvD`).** A button on the dashboard birthday list notifies employees.

**Checked and working (no finding):**
- **Predefined report access.** Every predefined report controller refuses (403) anyone who is not allowed to read that module (constructor check) and also checks the Reports page tick on `index`, `run`, `export` and `insights`.
- **Predefined reports run.** All 297 reports ran for the HR HOD with default filters except the 4 Grievance reports in H2; none was slower than 5 seconds; 33 returned no rows because local data is empty for them.
- **Custom report column rights.** For the F&B HOD the Passport Number and Basic Salary columns were dropped from an Employees report; the custom builder also refuses sources the person has no access to (Payslips returned 0 rows for the F&B HOD and the GM).
- **Custom report scope on Employees.** A department head's Employees report returned only their own department (16 rows, all "F and B Service").
- **CSV safety and AI privacy.** Formula injection is prefixed in CSV; bank/passport numbers and, for non-HR viewers, salary figures are stripped before rows go to the AI service (`RC:595`).
- **Soft-deleted rows** stay out of custom reports (`RC:322`).
- **Search is resort-scoped.** Every search query carries the resort filter (public holidays is a global table).
- **Department head dashboard.** The roster, health figures (except the grievance and disciplinary counts) and the overtime list are scoped to the head's department; leave and overtime decisions reuse the same approval-chain code as the Leave and Time and Attendance screens (`LD`, `LeaderDashboardController::decide`).
- **Predefined AI insight cache** is keyed on a hash of the data (`PRA:90`), so it stays correct.

**Not traced:** the data queries behind the individual HR/HOD/XCOM/admin module dashboards (about 60 pages: their charts and counts were not recomputed); the Blade and JavaScript of the dashboards and report screens; the `WorkforcePlanningDashboardController::getAiInsights` route (it returned 500 in my kernel test with no user-facing cause found); the AI report service itself; the report PDF layout. Opening the HOD dashboards as the Commis worked because the resort has ticked those pages for that position (the resort's choice).

---

### 2. Clarified business rules (decided by the product owner)

1. **Search follows role.** Everyone finds staff by name, position and department only. Passport, phone, email, leave reasons, applicants and the shop list are searchable only by HR. Documents show only files the person is allowed to open. Announcements show only those sent to them.
2. **Department heads' custom reports show their own department.** A department head building a Leave, Attendance, Vacancies (and similar) report gets the rows of their own department, found through each row's employee; they must not get an empty table.
3. **No grievance or disciplinary counts for department heads.** The department head's dashboard hides both counts. They stay with HR (and the GM for cases sent to them), the same rule the Wisdom AI chat follows.
4. **Birthday notice.** It works only on the person's real birthday, only once per person per day, and goes to active employees only (still the whole resort). A second press says it was already sent.
5. **Saved custom reports are private.** Nobody sees another person's saved report (including HR). Edit changes the same report; no copy is made.
6. **Old saved reports are deleted** when reports become private (no live data yet), so everyone starts fresh.
7. **Big reports are capped with a message.** The screen shows the first 1,000 rows plus the true total; downloads allow up to 50,000 rows; beyond that the user is asked to narrow the dates or filters instead of the page failing.
8. **Every report download is logged.** Each export records who, when, which report, the filters used and the row count; HR can see the list. Screen views are not logged.

---

### 3. Critical

#### C1. A custom Payslips report returns every resort's payslips
**Severity:** Critical (cross-resort leak of salary data).
**Affected:** `CF:173-199` (source `Payslips`: table `payroll_reviews`, which has no `resort_id`), `RC:321-327` (the resort filter is added only `if (Schema::hasColumn($table, 'resort_id'))`), `RC:367` (`$query->get()`), the employee name/id lookup at `RC:386-420` (loads `employees` by id with no resort check), exports `RC:515-560` and AI insights `RC:562-640` (both reuse the same rows).
**Trigger (run):** as the HR HOD of resort 26, save a report `module=Payroll, entity=Payslips, fields=[Employee ID, Employee Name, Net Salary, Total Earnings]` and run it. It returned 1,382 rows; only 45 payslips belong to resort 26, the other 1,337 belong to resort 200. 127 distinct employee codes came back and 112 of them are employees of other resorts, with their names, earnings and net pay (for example `DEMO-0090 Nashid Hameed, net 428.83`). The HR EXCOM got the same 1,382 rows; the F&B HOD and the GM got 0 (their access gate refuses).
**Expected vs actual:** a resort's report contains only that resort's payslips / any HR head or Finance head sees all resorts' payslips, in screen, export and AI summary.
**Root cause:** the resort filter is skipped for any table without a `resort_id` column, and `Payslips` is the only source of the 25 in `CF` that has none (`payroll_reviews`, a child of `payroll`). `CLAUDE.md` already notes that such tables need a join to a resort-filtered parent.
**Suggested fix:** for tables without `resort_id`, make the source declare a parent join (here `payroll_reviews.payroll_id` to `payroll.resort_id`) and apply the resort filter through it; make `runReport` refuse to run (not run unfiltered) when a source has neither a resort column nor a declared parent; also apply the resort filter to the employee lookups (`employees.resort_id`); add a test that every source in `CF` is resort-bound.

---

### 4. High

#### H1. Custom report filters compare the display text, so money and date filters return wrong results
**Severity:** High (silently wrong report numbers).
**Affected:** `RC:486-512` (filters are applied after the values are turned into display text; `greater_than` / `less_than` use `floatval($cell)` at `RC:502` and `RC:505`), `RC:440-475` (money cast gives `"$ 600.00"`, date cast gives the resort's date format).
**Trigger (run):** Employees report with `Basic Salary greater_than 500`: 20 of the resort's 42 employees earn more than 500 but the report returned **0 rows**; `Basic Salary less_than 500` returned **all 37 rows**. A `Joining Date greater_than 2020-01-01` filter returned 0 rows. Cause: `floatval("$ 600.00")` is 0 and `floatval("12/03/2021")` is 12.
**Expected vs actual:** numbers and dates compared as numbers and dates / compared as text starting digits, so any money or date filter is wrong with no warning. `equals` and `contains` on text columns work.
**Root cause:** the filters run on the formatted output, not on the raw column value.
**Suggested fix:** apply `greater_than` / `less_than` on the raw value (number or date) before formatting, or keep the raw value next to the display value for the filter; parse the filter value as a number or a date according to the field's `cast`; validate the operator against the field type when the report is saved.

#### H2. Four Grievance and Disciplinary reports crash on real data (resolution dates are saved as text `dd/mm/yyyy`)
**Severity:** High.
**Affected:** `GR:215` and `GR:226` (`MAX(resolution_date)` on a text column), `GR:156` (`dmy()`), `GR:243` (`resolutionDays`), `GR:376`, `GR:544` (`Carbon::parse($c['resolved'])`); the columns `grivance_investigation_models.resolution_date` and `disciplinary_investigation_parents.resolution_date` are `varchar(191)` and written by `GrivanceController:673` and `DisciplinaryController:804` straight from the form.
**Trigger (run):** run Grievance reports `exec_summary`, `employee_history`, `investigator_performance`, `case_trend` as the HR HOD. Each throws `Could not parse '31/07/2026': Failed to parse time string (31/07/2026) at position 0 (3): Unexpected character` (from `GR:243`, `GR:156`, `GR:544`). All 3 grievance and all 6 disciplinary resolution dates in the local data are `dd/mm/yyyy` text, so any resolved case breaks every report that reads the resolved date.
**Expected vs actual:** the reports open with the case timeline / HTTP 500 with a Carbon parse error.
**Root cause:** the date is stored as text in the user's display format, and the reports parse it with `Carbon::parse` (which expects `Y-m-d` or an English format); the SQL `MAX()` over text also compares character by character, so `31/07/2026` beats `22/08/2026` and the "latest" resolution date is wrong whenever a case has more than one investigation row.
**Suggested fix:** migrate both columns to a real `DATE` (convert existing `dd/mm/yyyy` values) and store `Y-m-d` from the controllers; until then parse with `Carbon::createFromFormat('d/m/Y', ...)` and take the maximum in PHP. Add a report smoke test that runs every report key with one resolved case in the data.

#### H3. The global search shows everyone everything in the resort
**Severity:** High (privacy; breaks rule 1).
**Affected:** `MSC:60-76` (employee search includes `passport_number`, `personal_phone`, `email`), `MSC:109-197` (announcements, documents, applicants, leave requests, shopkeepers), route `resort.search.index` (mapped as `any_authenticated` in `config/route_permissions.php`: no page tick and no role check), view `resources/views/resorts/search/index.blade.php`.
**Trigger (run):** as the Commis (line worker) and as the F&B HOD: search `A123456789` (another department's passport number) returns that employee (`Aminath Abdul, DR-1, Accounting`); search `sick` returns another employee's leave request with its reason text (`I am going to be sick so applying for a sick leave`); search `Mariana Alves` returns the job applicant with her email (several duplicate rows); search `done` returns the document `done.jpg`; search `tuck` returns the shopkeeper with an email address.
**Expected vs actual:** rule 1 (name, position and department only for everyone; the rest HR-only; documents by file permission; announcements by audience) / every logged-in user can search personal identifiers, leave reasons, applicants, file names and shop contacts of the whole resort.
**Root cause:** the controller queries each table with only the resort filter and returns the matches; there is no role or permission check per result type, and `ChildFileManagement` is searched without the file-permission rules the File Management screens use.
**Suggested fix:** decide the result types by role (HR sees all, others only the directory), search `passport_number`, `personal_phone` and `email` only for HR, search leave and applicants only for HR, filter documents through the same permission query the File Management list uses, and filter announcements by their audience; add a test per result type for a non-HR user.

#### H4. The department head's dashboard counts grievances and disciplinary cases, confidential ones included
**Severity:** High (breaks rule 3 and the existing "confidential hides the complainant and their department" rule).
**Affected:** `LD:118-121` (`open_grievances` and `disciplinary_cases` in `health()`), shown on `resources/views/resorts/master-dashboard/leaderdashboard.blade.php`.
**Trigger (run):** as the F&B HOD, `health()` returned `open_grievances: 10` and `disciplinary_cases: 7`. Of the 10 open grievances, 9 have `Grivance_Submission_Type = Yes` (confidential), so the head learns that nine people in the team filed confidential complaints.
**Expected vs actual:** department heads see neither figure (rule 3) / both are shown, with the department, confidential cases counted.
**Root cause:** the query counts every open case whose `Employee_id` is in the head's department, without checking the grievance and disciplinary access rules (`Common::isGrievanceHR`, `isDisciplinaryGM`).
**Suggested fix:** remove both figures from the department head's dashboard; keep them on the HR and GM dashboards only, and check the same rule on the server so the numbers are not sent in the page data.

---

### 5. Medium

#### M1. Department heads' custom reports are empty for most sources
**Severity:** Medium (breaks rule 2).
**Affected:** `RC:329-342` (department scope is applied only if the table has `Dept_id` or `department_id`; otherwise `return ['columns' => $labels, 'rows' => []]`), `Common:7206-7221` (`canRunReport('general')` returns the head's department), `CF`: only `employees` and `resort_employee_budget_cost_configurations` have a department column.
**Trigger (run):** a saved Leave Requests report: HR HOD got 22 rows, the F&B HOD got 0; Attendance: 1,785 vs 0; Vacancies: 0 for the F&B HOD. The builder still lists these sources to the head, so they build a report that can never show data. Another 11 general-access sources (Transfers, Promotions, Resignations, Applicants, Offers & Contracts, Learning Programs, Learning Requests, Training Schedules, Bed Assignments, Maintenance Requests, Surveys) behave the same.
**Expected vs actual:** the head's own department rows (rule 2) / always an empty table.
**Root cause:** the scope rule needs a department column on the source table, but most sources reach the department through an employee (or through a vacancy or position).
**Suggested fix:** let each `CF` source declare how to reach the department (its `employee_fk` joined to `employees.Dept_id`, or a vacancy/position join), and have `runReport` filter by that; for sources with no department link at all (for example Applicants, Offers & Contracts, Learning Programs, Surveys) tell the product owner which department rule to use or hide them from department heads.

#### M2. Saved custom reports are shared by the whole resort, and Edit saves a copy
**Severity:** Medium (breaks rule 5).
**Affected:** `RC:35` (list is `where('resort_id', ...)` only), `RC:253`, `RC:262`, `RC:518`, `RC:706`, `RC:729`, `RC:742` (every lookup is resort-wide), table `resort_reports` (columns `id,name,from_date,to_date,AiInsights,resort_id,description,query_params,created_at,updated_at`: no owner), `resources/views/resorts/reports/edit.blade.php:248-249` (Edit posts to `reports.store`), `routes/resort_route.php:2257` (delete), no `reports.update` route.
**Trigger:** anyone with the Reports page and access to a source sees every saved report of that source in the resort, and anyone with the delete tick can delete another person's report. Editing a report creates a second report and leaves the original in place (the list screen has no Edit link, so Edit is reachable only by URL).
**Expected vs actual:** private reports, Edit changes the same report (rule 5) / shared, copy on edit.
**Root cause:** no creator is stored; the edit page reuses the create endpoint.
**Suggested fix:** add `created_by` (employee or admin id) to `resort_reports` (migration; delete the existing rows, rule 6), filter list, show, run, export, AI insight, edit and delete by it, add `reports.update` and point the edit form at it, and show an Edit link in the list.

#### M3. The birthday button works on any day, any number of times, for any employee
**Severity:** Medium (breaks rule 4).
**Affected:** `LvD:1160-1210` (`sendBirthdayNotification`), route `routes/resort_route.php:701` (needs the Edit tick of the holiday list page).
**Trigger (run):** as the Commis, `employee_id` = an employee born on 25 February (today is 30 December), called twice: both returned `Birthday notifications sent to all employees!` with `receivers_count: 36`, and 72 notification rows were written. The 36 receivers include Inactive and Onboarding staff (the resort has 32 Active).
**Expected vs actual:** only on the real birthday, once a day, active employees only (rule 4) / any date, repeated, everyone.
**Root cause:** the method only checks that the employee belongs to the resort; no date check, no sent-record, no status filter.
**Suggested fix:** compare the employee's day and month with today (the list endpoint at `LvD:551` already parses both date formats); store a `birthday_notifications_sent` record (employee, date) and refuse a second send with "already sent"; select receivers with `status = 'Active'`.

#### M4. Reports load every row with no limit
**Severity:** Medium (breaks rule 7).
**Affected:** `RC:367` (`$query->get()->map(...)` loads the whole table into memory), `RC:369-484` (all rows are formatted in memory), the same for the predefined reports (`PRA`, each controller builds full arrays), exports `RC:523-560`, `PRA:24-53`.
**Trigger (code-read; local Attendance report already returns 1,785 rows for one resort):** an Attendance report for a year on a 500-person resort is about 180,000 rows; the page, the PDF and the AI call all take the full set.
**Expected vs actual:** screen first 1,000 rows plus the total, downloads up to 50,000, a clear message beyond / no limit.
**Root cause:** no `limit`, no count, no chunking.
**Suggested fix:** count first (`->count()`); on screen `->limit(1000)` and show "showing 1,000 of N"; for exports stream with `chunk()` up to 50,000 and refuse above that with "narrow the dates or filters"; apply the same to the predefined report builders.

#### M5. Report downloads are not logged
**Severity:** Medium (breaks rule 8).
**Affected:** `RC:515-560`, `PRA:24-53` and each controller's `export()` (no log call anywhere in the report code), no export-log table.
**Trigger:** export the full Payroll or Employee Master report: nothing records who downloaded it, when, with which filters.
**Expected vs actual:** every export recorded and visible to HR (rule 8) / nothing recorded.
**Root cause:** exports were never connected to an audit log.
**Suggested fix:** add a `report_export_logs` table (resort, user, report name/key, source, filters JSON, format, row count, ip, time) written in one shared place (`exportReport` and `exportComputedReport`), and an HR-only list screen; log only exports, not screen views.

#### M6. The custom report's AI insight is cached for a day without the date range or data
**Severity:** Medium.
**Affected:** `RC:577-590` (`$cacheKey = "report_ai_insight:{$report->id}:{$scopeKey}"`, stored for one day at `RC:640`), `RC:742-750` (`AiInsideReport` passes the dates), `RC:262-266` (`FetchReportData`).
**Trigger (code-read):** run a report for January and open the AI insight; run the same report for March within 24 hours: the January insight text is shown against the March rows. New data added the same day is not reflected either.
**Expected vs actual:** the insight describes the rows on screen / it describes whichever rows were analysed first that day.
**Root cause:** the cache key has the report id and viewer scope but not the date range, the filters or the data. The predefined reports key on a hash of the payload (`PRA:90`) and are correct.
**Suggested fix:** use `md5` of the columns and rows (or of the from/to dates plus the data version) in the key, as `PRA` does.

#### M7. Search never finds a leave request by a word in the reason
**Severity:** Medium.
**Affected:** `MSC:187-194` (`whereHas('LeaveCategory', ...)->where('reason', 'LIKE', ...)` chained with `AND` inside the loop).
**Trigger (run):** HR searches `My` (the first word of the reason `My son is sick`): no leave result. `sick` matched only because both the leave type (`Sick Leave`) and the reason contain it.
**Expected vs actual:** a match on the type or the reason / both must match.
**Root cause:** the type condition and the reason condition are joined with `AND` instead of `OR`.
**Suggested fix:** group them as `where(fn($w) => $w->whereHas('LeaveCategory', ...)->orWhere('reason', 'LIKE', ...))`. The leave results are HR-only after rule 1.

---

### 6. Low

#### L1. Every export waits for the AI service, even for a plain download
**Severity:** Low.
**Affected:** `RC:523-535` and `PRA:24-27` (insights are generated for every export), `RC:620` (`CURLOPT_TIMEOUT => 90`).
**Trigger (code-read):** the AI service is slow or the connection hangs: a CSV download blocks for up to 90 seconds; every export also posts the (stripped) rows to the AI service.
**Expected vs actual:** a download that does not depend on the AI call / a download that waits for it.
**Suggested fix:** make the insight optional on export (a checkbox), or use a short timeout (5-10 s) for exports and fall back to no insight.

#### L2. The date arguments of the custom report are passed in swapped order, and one date is ignored
**Severity:** Low.
**Affected:** `RC:264`, `RC:520` (`runReport($id, $request->todate, $request->formdate)` into parameters named `$fromDate, $toDate`), `RC:346-366` (the swap at `RC:363-365` hides it; the range is applied only if both dates are given and the table has `created_at`).
**Trigger:** give only a From date: the report is not date-limited; the saved report's own `from_date` / `to_date` are never applied unless the page sends them.
**Expected vs actual:** one date gives an open-ended range, the saved range is the default / it is ignored.
**Suggested fix:** pass dates in the right order, apply a single bound, and default to the saved range.

#### L3. Saving a custom report without description or dates returns a server error
**Severity:** Low (not reachable from the page, the form always sends them).
**Affected:** `RC:234-236` (`$validated['description']`, `['from_date']`, `['to_date']` are read without a default).
**Trigger (run):** POST `store` with only `name, module, entity, fields`: `ErrorException: Undefined array key "description"` (HTTP 500).
**Expected vs actual:** the report saves with empty optional fields / 500.
**Suggested fix:** use `$validated['description'] ?? null` (same for the dates).

#### L4. A dead second birthday method with shifted arguments
**Severity:** Low.
**Affected:** `MD:1853-1885` (`sendBirthdayNotification` is not routed; the live one is `LvD:1160`), and its `Common::nofitication(...)` call passes five values where the helper expects the id, budget id, other, send-to and module in different positions.
**Trigger:** none today (the method has no route).
**Suggested fix:** delete the unused method so nobody wires it up by mistake.

---

### 7. New features (decided by the product owner)

#### N1. Role-based search results
A layer that decides, per result type, who may see it (rule 1): directory fields for everyone; passport/phone/email, leave, applicants and shop for HR; documents by file permission; announcements by audience.

#### N2. Owner on saved reports
`created_by` on `resort_reports`, private list/show/run/export/edit/delete, an update route and an Edit link (rule 5); the old saved reports are deleted in the migration (rule 6).

#### N3. Report export log
A log table written on every export, plus an HR-only screen listing who exported what, when and with which filters (rule 8).

#### N4. Row cap with a clear message
Screen 1,000 rows plus the true total; downloads up to 50,000; a "narrow your dates or filters" message beyond that (rule 7).

#### N5. "Birthday already sent" record
A small table of employee and date so the birthday notice goes once per person per day (rule 4).

---

## Module 21: Learning and development

Module file: `learning-development-audit.md`

Date: 2026-12-30. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 0 Critical, 5 High, 6 Medium, 4 Low, 6 new features.

**How verified:** the real controllers were run against the local database (`newhr5656`, resort 26) inside transactions that were rolled back, as the HR HOD (admin 250), the F&B HOD (248), the Commis line worker (245), the L&D manager (admin 298, employee 205), the GM (258), and, for the phone endpoints, through the `api` guard. Items marked "code-read" were traced but not executed. Controllers were called directly, so route middleware (the page ticks the resort gave each position) was read separately; where the local resort has not ticked a page that is the resort's choice, not a finding.

**Short names used below** (all under `app/` unless a path is given)

| Short | File |
|---|---|
| `LR` | `Http/Controllers/Resorts/Learning/LearningController.php` (learning requests: add, list, approve) |
| `TS` | `Http/Controllers/Resorts/Learning/TrainingScheduleController.php` (schedules, participants, form assignment, history) |
| `AT` | `Http/Controllers/Resorts/Learning/AttendanceController.php` (web attendance) |
| `LP` | `Http/Controllers/Resorts/Learning/LearningProgramController.php` (programs, materials) |
| `LC` | `Http/Controllers/Resorts/Learning/ConfigurationController.php` (categories, mandatory and probation rules, attendance settings) |
| `LCal` | `Http/Controllers/Resorts/Learning/LearningCalendarController.php` (calendar, "my compulsory events") |
| `FF`, `EF` | `Http/Controllers/Resorts/Learning/FeedbackFormController.php`, `EvaluationFormController.php` |
| `DB` | `Http/Controllers/Resorts/Learning/DashboardController.php` |
| `API` | `Http/Controllers/API/LearningController.php` (mobile) |
| `PR` | `Console/Commands/LearningProbationReminders.php` (daily 09:40) |
| `Common` | `Helpers/Common.php` (`canMarkLearningAttendance` 5406, `trainingFeedbackDueDate` 15126, `trainingAttendanceCounts` 15143) |

---

### 1. Module overview and files audited

- **Flow.** A head (or HR/GM/L&D) files a **learning request** for one or more employees to a learning manager. The L&D manager approves, puts on hold or denies. HR/GM/L&D then **schedule** a program (dates, venue, participants). The trainer or L&D staff **mark attendance** (web or phone). After the training, HR assigns a **feedback form** and an **evaluation form** to the participants, who answer on the phone.
- **Compulsory training.** Two kinds of rule exist: **probation programs** (every probationer must complete them within N days of joining; daily reminder job `PR`) and **mandatory programs** (per department and position, with "notify before days"). Completion is read from the attendance rows.
- **Other pieces.** Program catalogue with materials and trainer, categories, resort attendance settings (threshold %, feedback expiry days), calendar, dashboards, mobile employee/manager/L&D-manager screens, the nightly `training:update-status` job (Scheduled to Ongoing to Completed; it has not run on the local database, so all 10 local schedules still say "Scheduled").
- **Local data:** 15 programs, 9 requests, 10 schedules (two identical ones for 26-27 April), 12 participants, 5 attendance rows, 1 feedback form with 1 answer, 2 probation rules, 6 mandatory rules.

**Checked and working (no finding):**
- **Request approval.** Only the L&D manager or the master admin can approve, hold or deny (`LR:378`); the request, program and learning manager must belong to the resort; the employee list is cut to the resort.
- **Who can schedule.** Only HR, GM and L&D (`Common::hasFullDataAccess`, `TS:306`); participant ids are cut to the resort; inactive employees were dropped from the participant list in my test.
- **Who can mark attendance.** The trainer of the program, L&D staff or a manager of learning (`Common::canMarkLearningAttendance`); only participants of that training can be marked; the Commis was refused (403) on the web.
- **Phone participant list.** Shown only to a participant, the participant's manager, or someone who can mark attendance (`API:260-290`).
- **File access.** Program materials and trainer images are served through `StorageHelper` and are limited to the resort's own programs (`LP:340-372`); uploads are limited to pdf/ppt/pptx up to 2 MB and image types.
- **Feedback on the phone.** A person can only answer a form assigned to them for that training (`API:838`), and a second answer is refused.
- **Categories.** Names are unique per resort; update and delete are resort-scoped and limited to HR and L&D managers.
- **Probation reminder job.** One reminder per employee, program and kind (unique key `probationary_program_notifications`), overdue ones also go to the manager (`PR:44-84`).

**Not traced:** the 1,091-line `DB` (HR/HOD/manager/XCOM dashboard counts and charts); the mobile L&D manager dashboard, calendars and team overview; the evaluation answer screens; `getEmployeesDeptwise`; the Blade and JavaScript of the learning screens; the Learning reports (run in Module 20, all passed); the output of `training:update-status` (never run locally).

---

### 2. Clarified business rules (decided by the product owner)

1. **Every request stands alone.** Each submission is its own request. An approved or denied request is never changed or overwritten by a later request.
2. **Heads request for their own team.** Department heads and managers can request training only for people in their own department or who report to them. HR, the GM and L&D can request for anyone. The server refuses anything else.
3. **Schedule checks.** Refuse an end date before the start date, a past date, and an empty participant list. A clash with approved leave or another training only shows a warning listing the people; HR can continue or remove them.
4. **Request and schedule are linked.** Scheduling from an approved request attaches it, the request becomes "Scheduled", and its employees become the participants. HR can still schedule directly without a request. An identical schedule (same program, dates and people) is refused as a duplicate.
5. **Attendance only on training days.** Attendance can be marked only for a day inside the training dates, never in the future. A correction after the training needs the L&D manager or HR and a short reason, kept on record. All four attendance screens use the same rule.
6. **Completion uses the threshold.** A compulsory training is complete when the person attended (Present or Late) at least the resort's threshold percentage of the training days (for example 80%). If no threshold is set, every day is required.
7. **Compulsory rules mean two clear things.** Each mandatory rule has "complete within N days" and "remind N days before", and the reminders are really sent. Probation programs are shown only to people currently on probation. Mandatory rules apply to new joiners from their joining date, and to existing staff from the day the rule is created.
8. **Feedback is enforced.** Feedback and evaluation answers are refused after the deadline (HR can reopen it for one person) and only from people marked Present or Late. A form that does not exist, or belongs to another resort, cannot be assigned.
9. **Switch off, never erase.** Anything in use (a form with answers, a category with programs, a program with schedules, a rule with history) cannot be deleted, only switched off so it is not offered again. Programs and rules get an Edit and a switch-off. A form with answers can no longer have its questions changed. A duplicate rule is refused.

---

### 3. Critical

No Critical items in this module.

---

### 4. High

#### H1. A second learning request overwrites an approved one
**Severity:** High (breaks rule 1).
**Affected:** `LR:161-175` (`LearningRequest::updateOrCreate` keyed on `resort_id + learning_id + learning_manager_id`), `LR:177-184` (the employee list is deleted and rebuilt).
**Trigger (run):** request 63 (program 2, manager 205, Approved, 2 employees 186 and 189) existed. As the F&B HOD, store a request for program 2, manager 205 with employee 170, reason `ZZ second request`, start 2027-01-10. Result: still one row (id 63) now `status Pending`, reason `ZZ second request`, start `2027-01-10`, and its employees changed from `[186,189]` to `[170]`. The two approved employees lost their request, the L&D manager's earlier approval vanished, and the original requester is no longer shown the original reason.
**Expected vs actual:** a new request row each time (rule 1) / the previous request for the same program and manager is rewritten.
**Root cause:** `updateOrCreate` treats the program-and-manager pair as the identity of a request.
**Suggested fix:** use `create` (a new row per submission); if duplicate-looking open requests should be flagged, show a hint but never merge.

#### H2. Attendance is stored on the wrong day, and the four attendance screens disagree
**Severity:** High (training records feed compliance and probation decisions; breaks rule 5).
**Affected:** `AT:160-213` (`markAttendanceBulk`: `$attendanceDate` falls back to `start_date` when today is outside the training, `AT:186-190`), `AT:294-350` (`saveAttendance`: any date inside the window, including the future), `API:443-540` (`markAttendance`: only today and only inside the window, `API:480-485`), `API:1714-1795` (`ldManagerMarkAttendanceStore`: uses `$today` at `API:1748` with no window check), statuses `AT:166` (Present/Absent), `AT:300` and `API:460` (Present/Absent/Late), `API:1731` (Present/Absent).
**Trigger (run):**
- Web bulk button on 30 Dec for a training 1-3 June 2027: `Attendance updated successfully`, row saved as `attendance_date 2027-06-01, Present`, six months before the training. Per-day save for 2 June 2027 as `Late`: accepted.
- L&D manager phone call (admin 298) for schedule 21 (held 29-30 April 2026): `Attendance marked successfully`, row `attendance_date 2026-12-30, Present`. The trainer phone endpoint for the same schedule says `Attendance can only be marked during the training period`.
**Expected vs actual:** one rule on all screens: only a day inside the training, never the future, corrections with a reason (rule 5) / each screen has its own rule; "Present" can be created for any date.
**Root cause:** the date logic is copied into four places and drifted; none writes a reason or a corrected-by record.
**Suggested fix:** one shared attendance service that takes the training and the day, refuses a day outside the dates or in the future, accepts Present/Absent/Late everywhere, and records `created_by`/`corrected_by` and a reason for corrections after the training; call it from all four endpoints.

#### H3. A compulsory training counts as completed after one "Present" mark, and "Late" does not count
**Severity:** High (breaks rule 6).
**Affected:** `LCal:229-236` (`ta.status = 'Present'`, any one row), `PR:40-47`, `DB:93-96` and `DB:204` (the resort threshold % is only used to colour a chart), `Common:15143-15181` (`trainingAttendanceCounts` counts Present **and** Late as attended), the probation, promotion and increment screens read the same rows (`People/Probation/ProbationController.php:116-123`, `People/Promotion/PromotionController.php:1815-1819`, `People/SalaryIncrementController.php:701`).
**Trigger (run/code-read):** a 4-day course is "complete" after one Present on day 1; a participant marked Late on every day is "not completed" and is reminded and flagged overdue, while the phone's "sessions attended" shows them as attending. `AttendanceParameters.threshold_percentage` is saved but never decides completion.
**Expected vs actual:** attended at least the threshold % of days, Late counted (rule 6) / one Present, Late ignored.
**Root cause:** the completion query is written separately in each place and only tests `status = 'Present'` on any date.
**Suggested fix:** one shared "has completed program P" function (days attended with Present or Late divided by the days of the latest schedule of P, compared with the threshold, all days if none) and use it in the calendar, reminder job, dashboards, probation, promotion and increment checks.

#### H4. Compulsory training rules show to everyone, mean something else, and send nothing
**Severity:** High (breaks rule 7).
**Affected:** `LCal:202-285` (`myCompulsoryEvents`: the probation programs query at `LCal:213` has no employee filter and the loop at `LCal:242` runs for every user; mandatory due date `LCal:265` uses `notify_before_days`, default 30), `LC:282-301` and validation `LC:291` (`notify_before_days` is `integer|min:1|max:7`), consumed only at `LCal:226` and `LCal:264` (no job, notification or screen sends a mandatory-program reminder).
**Trigger (run):** the HR HOD (joined 2023-05-19) sees four "Overdue, please complete ASAP" events dated 2023, the GM (joined 2023-02-15) sees two, the Commis sees three; the same program (Resort Orientation) appears twice for the HR HOD because it is both a probation and a mandatory rule. A mandatory rule with `notify_before_days = 1` makes the training due one day after joining (`Food Safety... 2025-12-03 to 2025-12-05`).
**Expected vs actual:** "complete within N days" and "remind N days before" as two settings with reminders; probation programs only for people on probation; mandatory rules for new joiners from the joining date and existing staff from the rule's creation date (rule 7) / a field called "notify before" used as the deadline, no reminders, everyone sees everything, old staff are overdue forever.
**Root cause:** one column serves two meanings and the calendar never checks who is on probation or when the rule was created.
**Suggested fix:** add `complete_within_days` and `remind_before_days` (migration; copy the current value into `complete_within_days`), add a `created_at`-based start for existing staff, filter probation programs by `probation_status` in (`Active`, `Extended`), and extend the daily job (`PR`) to send the mandatory-program reminders and overdue notices (once per employee, program and kind).

#### H5. Other resorts' ids are accepted when saving programs, rules and form assignments
**Severity:** High (tenant integrity).
**Affected:** `LP:240` (`trainer => exists:employees,id` with no resort filter), `LP:229` (`target_audiance` contents are not validated), `LC:288-290` (`exists:learning_programs`, `resort_departments`, `resort_positions` with no resort filter), `LC:438-445` (probation rule has no validation at all), `TS:797` and `TS:826-842` (`feedback_form_id` is only `required`; it is never checked against the resort).
**Trigger (run):** the HR HOD of resort 26 saved a program whose trainer is employee 19683 (resort 200) (`learning_programs.trainer = 19683`); saved a mandatory rule with department 75 and position 139 (both resort 200); assigned feedback form `999999`, which set `train_feedback_form_id = 999999` on participant 179 and then failed with `Server error` while the other participant stayed unassigned. A program can then show another resort's employee as its trainer (the phone shows trainer name and photo, `API:219-236`).
**Expected vs actual:** only ids of the same resort are accepted / ids of any resort are saved.
**Root cause:** plain `exists:table,id` rules and a `required`-only form id.
**Suggested fix:** use `Rule::exists(...)->where('resort_id', ...)` for trainer, category, program, department, position and form; load and verify the form before touching any participant, inside one transaction.

---

### 5. Medium

#### M1. Department heads can request training for anyone in the resort
**Severity:** Medium (breaks rule 2).
**Affected:** `LR:119-140` (employee ids are cut to the resort only), `LR:39-98` (the form lists only the head's own team, but the server does not).
**Trigger (run):** the F&B HOD stored a request for employee 170 (another department): `Learning request submitted successfully!`.
**Expected vs actual:** own team only for heads, anyone for HR/GM/L&D (rule 2) / the server accepts any employee.
**Root cause:** the team limit exists only in the page that builds the dropdown.
**Suggested fix:** repeat the `index()` employee query on the server and refuse ids outside it.

#### M2. The schedule form accepts invalid and clashing schedules
**Severity:** Medium (breaks rule 3).
**Affected:** `TS:305-393` (`end_date` is only `required|date` at `TS:315`; no time check; no participant count check; no clash check), `TS:518-628` (`inlineUpdate` checks end after start but allows changing a training that has already finished).
**Trigger (run):** as the HR HOD: end `2027-02-05` before start `2027-02-10` saved (the nightly job will set it Completed at once); end time 08:00 before start time 09:00 same day saved; start `2020-01-10` saved; `employee_ids = []` saved with 0 participants; employee 174 booked into two trainings on 2027-03-01 09:00-10:00 saved; a schedule on a day employee 183 has approved leave (2026-07-26) saved.
**Expected vs actual:** blocks for the first three, a clash warning for the last two (rule 3) / everything saved without a message.
**Root cause:** the store method validates only presence and format.
**Suggested fix:** add `after_or_equal` and a time check, `after_or_equal:today`, `employee_ids` at least one, and a clash query (approved leave and other schedule participants in the same date/time window) that returns a warning list the page can confirm.

#### M3. A schedule is not linked to the request it came from, and duplicates are allowed
**Severity:** Medium (breaks rule 4).
**Affected:** `TS:305-393`, `LR:358-366` (the "Schedule Program" link passes only `program_id` and `employee_id` in the URL), tables `learning_requests` / `training_schedules` (no link column).
**Trigger (run/data):** an Approved request stays Approved after it is scheduled, and the same program and employees can be scheduled repeatedly; schedules 19 and 20 are identical (program 1, 26-27 April 2026, employee 205).
**Expected vs actual:** the request becomes "Scheduled" and its employees are the participants; identical schedules refused (rule 4) / no link, no duplicate check.
**Suggested fix:** add `learning_request_id` to `training_schedules` (migration), set it when scheduling from a request and move the request to "Scheduled"; refuse a schedule with the same program, dates and participant set.

#### M4. Feedback and evaluation deadlines and attendance are not enforced
**Severity:** Medium (breaks rule 8).
**Affected:** `API:848-905` (`feedbackStore`) and `API:1037-1095` (`evaluationStore`) (no deadline check, no attendance check, `responses` only `required`), `Common:15126` (the deadline is computed but only displayed), `LC:464-492` (`feedback_expiry_days` is saved), `TS:785-870` (assignment).
**Trigger (run):** participant 179 submitted feedback for schedule 21 (ended 2026-04-30, deadline 2026-05-07) on 2026-12-30: `Feedback data stored successfully`; that participant has no attendance row at all. The existing-answer check (`API:880`) is a read-then-insert with no unique key.
**Expected vs actual:** refused after the deadline (HR can reopen) and from people not marked Present or Late (rule 8) / always accepted.
**Root cause:** the deadline and the attendance are only shown, never tested on submit.
**Suggested fix:** in both store methods refuse after `trainingFeedbackDueDate()` unless the participant row carries a reopen flag, require an attendance row with Present or Late, and validate `responses` against the form structure (required questions); add a unique key `(form_id, training_id, participant_id)`.

#### M5. In-use items can be deleted, programs and rules cannot be fixed, duplicates are allowed
**Severity:** Medium (breaks rule 9).
**Affected:** `FF:157-166` and `EF:157-166` (`$form->delete()` with no check), `FF:134-155` and `EF:134-155` (questions can be changed after answers exist), `LC:226-250` (category delete with no usage check), `LC:282-301` (no duplicate check), `routes/resort_route.php:1293-1314` (programs, mandatory and probation rules have a save and a list but no edit or delete route).
**Trigger (run):** deleting feedback form 1, which has answer 1: `Form deleted successfully`, forms left 0, answer still there (orphaned); deleting category 33, used by 2 programs: success, the 2 programs still point at it; saving mandatory rule (program 7, department 78, position 151) again: success, 2 identical rows now.
**Expected vs actual:** switch off instead of delete, edit and switch-off for programs and rules, locked forms, duplicates refused (rule 9) / hard delete, no edit.
**Suggested fix:** add `is_active` to programs, categories, forms, mandatory and probation rules (migration), refuse delete when in use, add edit and switch-off routes, lock the question structure once an answer exists, add a unique key on `(resort_id, program_id, department_id, position_id)`.

#### M6. The phone's training details lookup is ambiguous (schedule id or program id)
**Severity:** Medium.
**Affected:** `API:180-205` (`where id = X OR training_id = X` then `first()`).
**Trigger (run):** `trainingDetails(base64(4))` returns schedule 21, which belongs to program 4. After creating a real schedule with id 4 (program 9) the same call returns that schedule, but the query now also matches schedules 21, 23 and 25 and picks the first row without any ordering.
**Expected vs actual:** one id means one schedule / a schedule id can match a different program's schedule.
**Root cause:** a compatibility `orWhere` on `training_id` mixes two id domains.
**Suggested fix:** look up by schedule id only; if old apps send a program id, add a separate clearly named route.

---

### 6. Low

#### L1. The probation rule form has no validation and returns database errors
**Severity:** Low.
**Affected:** `LC:438-461` (`save_probationary_program`: `program_id` and `completion_days` come straight from the request; `'error' => $e->getMessage()` at `LC:459`), `LC:314` (same for the mandatory rule).
**Trigger (run):** `completion_days = -5` saved (`probationary_learning_programs.completion_days = -5`); with no program the response is HTTP 500 with the raw text `SQLSTATE[23000]: Integrity constraint violation: 1048 Column 'program_id' cannot be null (...)`.
**Suggested fix:** validate (`program` exists in the resort, `completion_days` integer 1-365) and return a generic message; log the exception.

#### L2. Creating a schedule sends the browser to a page that does not exist
**Severity:** Low.
**Affected:** `TS:385` (`url('learning.schedule.index')` builds `/learning.schedule.index`).
**Trigger (run):** every successful `store` returns `redirect_url = https://.../learning.schedule.index`.
**Suggested fix:** `route('learning.schedule.index')`.

#### L3. Two feedback-form endpoints were copied from the interview module and crash
**Severity:** Low.
**Affected:** `FF:171-183` (`show`: uses undefined `$position_id`, routed as `/feedback-form/{position_id}/{applicant_id}`, `routes/resort_route.php:1367`), `FF:185-230` (`saveResponse`: refers to `InterviewAssessmentResponseForm` that is not imported; `EF:171` is the same), routes `feedback-form.saveResponse`, `evaluation-form...`.
**Trigger (run):** `show()` throws `Undefined variable $position_id`; `saveResponse()` stops with `Class "App\Http\Controllers\resorts\Learning\InterviewAssessmentResponseForm" not found` once the signature check passes.
**Suggested fix:** remove the two methods and their routes (the real answers come from the phone).

#### L4. No unique keys on attendance, participants and answers
**Severity:** Low.
**Affected:** tables `training_attendance`, `training_participants`, `training_feedback_responses` (only foreign-key indexes; checked with `SHOW INDEX`; the evaluation answers table was not checked), code uses `updateOrCreate`/read-then-insert (`AT:200`, `AT:338`, `API:880`).
**Trigger (code-read):** two simultaneous marks or submits for the same employee and day create two rows; counts and averages then double.
**Suggested fix:** add unique keys `(training_schedule_id, employee_id, attendance_date)`, `(training_schedule_id, employee_id)` and `(form_id, training_id, participant_id)` after removing any duplicates.

---

### 7. New features (decided by the product owner)

#### N1. Request-to-schedule link
`learning_request_id` on `training_schedules`, a "Scheduled" request status and a duplicate-schedule check (rule 4).

#### N2. Attendance corrections with a reason
Corrections after the training by the L&D manager or HR, with a required reason and a record of who changed it and when (rule 5).

#### N3. One completion rule from the threshold
A shared completion check (days attended against the resort threshold %, all days when none is set) used by every screen and job (rule 6).

#### N4. Two compulsory-training settings and real reminders
`complete_within_days` and `remind_before_days` on mandatory rules, reminders and overdue notices actually sent, probation programs for probationers only, effective dates for existing staff (rule 7).

#### N5. Switch off and edit for programs, categories, forms and rules
`is_active` and edit screens for programs and rules, locked forms once answered, duplicates refused (rule 9).

#### N6. Reopen feedback for one person
An HR action that reopens an expired feedback or evaluation form for a single participant (rule 8).

---

## Module 22: Survey

Module file: `survey-audit.md`

Date: 2026-12-31. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 0 Critical, 5 High, 6 Medium, 4 Low, 3 new features.

**How verified:** the real controllers were run against the local database (`newhr5656`, resort 26) inside transactions that were rolled back, as the HR HOD (admin 250), HR EXCOM (259), GM (258), the F&B HOD (248), the Commis line worker (245), the master admin (240), and, for the phone endpoints, through the `api` guard as the Commis. For the tests that needed a survey manager, the HR HOD's employee row was set to rank 3 inside the rolled-back transaction (see H1). Items marked "code-read" were traced but not executed. Controllers were called directly, so route middleware (the page ticks the resort gave each position) was not part of those runs; a page a resort has not ticked is the resort's choice, not a finding.

**Short names used below** (all under `app/` unless a path is given)

| Short | File |
|---|---|
| `SC` | `Http/Controllers/Resorts/Survey/SurveyController.php` (web: create, edit, publish, results, export, reminders) |
| `DC` | `Http/Controllers/Resorts/Survey/DashboardController.php` (HR and admin survey dashboards, AI insight cards) |
| `API` | `Http/Controllers/API/SurveyController.php` (mobile: my surveys, questions, submit answers, my responses) |
| `Cmd1` | `Console/Commands/SurveychangeStatus.php` (nightly 00:00: Publish to OnGoing to Complete) |
| `Cmd2` | `Console/Commands/SurveyReminderNotification.php` (daily 09:00 reminders to people who have not answered) |
| `Common` | `Helpers/Common.php` (`isHR` 5154, `canAccessSurveyResults` 5244) |
| `CV`, `RV`, `VV` | `resources/views/resorts/Survey/SurveyPages/create.blade.php`, `Result.blade.php`, `view.blade.php` |

---

### 1. Module overview and files audited

- **Flow.** HR builds a survey (title, dates, privacy type Neutral / Confidential / Anonymous, questions of type Text, Single-Choice, Multi-Choice or Rating, participants), saves it as a Draft or publishes it. Participants get a notification, answer in the mobile app, and HR/GM read the results (counts, per-question answers, charts, Excel export, PDF of the questions). Two nightly jobs move the status along (`Cmd1`) and send reminders (`Cmd2`). Two dashboards (`DC`) show participation and four AI insight cards.
- **Privacy rules that already exist** (earlier audit rounds SV-01 to SV-04): Anonymous results never show names, Confidential names show only to HR and GM, the participant list and pending list collapse to counts for Anonymous, masked labels use a hash-based order so invite order cannot be reversed.
- **Local data:** 18 surveys, 60 questions, 738 participant rows, 1,085 answers. 11 surveys are past their end date but still show Publish or OnGoing because the nightly job has not run on this database (not a finding).

**Checked and working (no finding):**
- **Who may do what.** The GM was refused (403) when creating a survey, as decided; a line worker got 403 on the survey view page; delete, status change, reminder and results all carry their own role checks (`SC:239`, `453`, `797`, `847`, `1155`, `900`, `1203`, `1380`, `1555`, `1704`).
- **Resort scoping.** Every survey, question and participant query filters on the resort, and participant ids supplied by the form are cut to the resort's employees (`SC:293-299`, `495-501`).
- **Anonymous masking on screens.** `TotalApplicant` and `GetPendingParticipants` return counts only for Anonymous; results, export and PDF replace names with stable "Anonymous Respondent #n" labels and ignore the per-respondent filter (`SC:913-921`, `1215-1218`, `1634-1636`, `1733-1744`).
- **Phone write checks.** A participant can only write answers for their own participant row, every question must belong to that survey, mixed-survey submissions are refused, and a closed or past-end-date survey refuses new answers (`API:288-341`).
- **Notification safety.** Notifications on create, publish, delete and status change are wrapped in try/catch so a failed push does not undo the survey (`SC:384-403`, `583-619`, `815-826`).
- **Escaping.** Titles, privacy and names in the list and participant HTML go through `e()` (`SC:724`, `947`, `1245`).
- **Reminder job.** `Cmd2` reads the "days before" list, skips surveys with nobody pending, and tolerates failures.

**Not traced:** the predefined Survey reports (`SurveyReportController`, run in Module 20); the Excel and PDF templates themselves (`SurveyResultExport`, `survey-download-pdf.blade.php`); the Blade and JavaScript of the create wizard beyond its labels and field names; the mobile app UI; the external AI service that narrates the dashboard cards; push delivery.

---

### 2. Clarified business rules (decided by the product owner)

1. **Who manages surveys.** Only the HR Director (EXCOM) and the HR Head (HOD) of the HR department, and the master admin as today, can create, edit, publish, close, delete or remind. Other HR staff and the GM can view results only.
2. **Anonymous means anonymous.** An Anonymous survey sends HR no per-person "completed" notification at all (counts appear on the results page). Confidential and Neutral surveys may name the person. One notification is sent when a person finishes, not after every save.
3. **Small-group protection.** For Anonymous surveys, individual answers and per-question results stay hidden until at least 5 people have answered; until then HR sees only the counts. Confidential and Neutral surveys are unaffected.
4. **What "completed" means.** A person is completed only when every compulsory question is answered. A rating must be a number inside the scale, a choice must be one of the listed options. Edits after completing are allowed only when "Allow edits" is on, and only until the survey closes.
5. **When people can answer.** Only while the survey is Published and today is between the start date and the end date, the end date included until 23:59. Drafts are invisible to employees and send no notifications; participants are notified when HR publishes.
6. **What a survey needs.** A draft only needs a title. To publish: end date on or after the start date, start date not in the past, at least 1 question (every choice question with at least 2 options), at least 1 participant. "Everyone" means active employees only.
7. **Protect answers.** Once any answer exists, questions and participants are locked, the survey cannot go back to Draft and cannot be deleted. HR can only extend the end date or close it early. Only the real statuses (Draft, Publish, Close) are accepted. A survey with no answers can still be edited or deleted.
8. **Recurring surveys.** Hide the "Recurring survey" box for now (everything is One time) until repeating surveys are really built.
9. **Reminder button.** Sends only to people who have not completed the survey, only for a live (Published, in-date) survey, as an in-app notice plus a phone push, the same as the automatic reminder. Drafts and closed surveys are refused with a clear message.

---

### 3. Critical

No Critical items in this module.

---

### 4. High

#### H1. The HR Director and HR Head cannot create, publish, close, delete or remind surveys
**Severity:** High (breaks rule 1).
**Affected:** `SC:81-91` (`isSurveyManager()` accepts only `rank === 3`), used by `SC:239` (`UpdateSurvey`), `SC:453` (`SaveSurvey`), `SC:797` (`SurveyDestory`), `SC:847` (`changeStatus`), `SC:1155` (`NotifyToParticipants`). Compare `Common:5154-5169` (`isHR()` also accepts rank 1 or 2 in the HR department and designated HR positions) which the result pages use (`Common:5244-5257`).
**Trigger (run):** POST `Survey.store` with a valid body as the HR HOD (admin 250, rank 2) and as the HR EXCOM (admin 259, rank 1): `{"success":false,"message":"Unauthorized access"}` both times; zero surveys were created. On resort 26 no employee has rank 3 (`select ... where rank = 3` returns nothing), so nobody in HR can create a survey. The GM is also refused, which is correct. The create page itself (`SC:116`) opens for anyone who has the Survey page, so the failure shows only after filling the whole form.
**Expected vs actual:** the HR Director and HR Head manage surveys (rule 1) / only a rank-3 "HR" employee can, and the people who read the results cannot.
**Root cause:** `isSurveyManager()` was written for one rank value and never aligned with the HR definition used elsewhere.
**Suggested fix:** one helper "is HR Director or HR Head" (rank 1 or 2 and `Common::isHRDepartment`) plus master admin, used by all five checks; also check it in `index()` and `SurveyEdit()` so non-managers do not get the form.

#### H2. An Anonymous survey tells HR who answered, after every save
**Severity:** High (breaks rule 2 and the promise shown to employees).
**Affected:** `API:417-432` (HR notification built from `$this->user->first_name . last_name` with no privacy check), `API:194-199` (the app promises "even admins cannot see who answered"), `SC:913-921` (the web screen deliberately hides who responded).
**Trigger (run):** the Commis submitted answers to an Anonymous survey twice; each call added notifications to every HR employee (4 rows for 2 calls, two HR recipients), text `A survey has been completed by <the employee's full name>`. It is sent on every submit (partial or edit), not once on completion.
**Expected vs actual:** no per-person notification for Anonymous, one per completion for the others (rule 2) / the name goes to HR on every save for every privacy type.
**Root cause:** the notification code ignores `survey_privacy_type` and is not tied to the status flip to completed.
**Suggested fix:** send it only when the submit makes `emp_status` change from `no` to `yes`, and skip it when the survey is Anonymous (a daily count on the dashboard is enough).

#### H3. One answer completes a survey, answers are not checked, and "Allow edits" is ignored
**Severity:** High (breaks rule 4; results and completion rates are wrong).
**Affected:** `API:259-269` (validation is only `emp_ans.* required|string|max:255`), `API:353-364` (`updateOrCreate` per answer), `API:405-411` (`emp_status = yes` as soon as the answer count reaches `Min_response`), `SC:275` and `SC:475` (`Min_response = $request->minimum_responses ?? 0`; the create form has no such field, so it is always 0), `SC:276` and `SC:476` (`Allow_edit` stored) while no code reads `Allow_edit` back (`grep` finds it only in `SC`).
**Trigger (run):** a published Anonymous survey with 3 questions (Rating compulsory, Single-Choice compulsory, Text):
- One answer, `emp_ans = "abc"` for the Rating question: `Survey answers saved successfully`, `survey_employees.emp_status = yes`, stored answer `abc`.
- A second call with `Banana` for the Single-Choice question (options were Yes/No): saved.
- A survey saved with Allow edits = No: the first submit stored `5`, the second submit replaced it with `1`, accepted.
- The Rating chart averages the stored text (`SC:1519`), so `abc` counts as 0.
**Expected vs actual:** completed only when every compulsory question is validly answered, edits only when allowed (rule 4) / first answer completes, any text is accepted, the edit switch has no effect.
**Root cause:** validation is generic (string up to 255), completion is "answers so far >= Min_response (0)", and `Allow_edit` has no reader.
**Suggested fix:** on submit load the survey's questions, validate each answer by type (rating numeric inside the scale, choices in the stored option list), set `emp_status = yes` only when all compulsory ids have an answer, refuse changes after completion unless `Allow_edit = yes`; drop `Min_response` from the participant logic.

#### H4. Draft surveys are announced, openable and answerable, and surveys close a day early
**Severity:** High (breaks rule 5).
**Affected:** `SC:575-620` (`SaveSurvey` notifies every participant whatever `Status` is; `UpdateSurvey` correctly checks `SC:360`), `API:172-177` and `API:179-184` (`employeeSurveyQuestions` checks only participation, not status or dates), `API:294-298` (`employeeQuestionsAnsStore` refuses only `Status = Complete` or a past end date), `Cmd1:48-49` (`End_date <= today` sets Complete at 00:00 on the last day), `SC:751-768` (the list shows "In Progress" until the end date ends).
**Trigger (run):**
- Saving a Draft (`Status = SaveAsDraft`, "Everyone"): 37 notification rows were written, one per participant.
- A Draft that starts in 30 days: the mobile dashboard did not list it, but `employeeSurveyQuestions(base64(id))` returned its 3 questions and `employeeQuestionsAnsStore` answered `Survey answers saved successfully`.
- A survey whose end date is today: before the job, a submit succeeded; after `links:survey-change-status` ran the status was `Complete` and the same submit returned `This survey has closed and no longer accepts responses.`; the mobile pending count no longer includes it (`API:73` counts only Publish and OnGoing).
**Expected vs actual:** answers only inside the Published window with the end date included, drafts hidden and silent (rule 5) / drafts notify and accept answers, the last day is lost.
**Root cause:** no status or date test on the question and answer endpoints, the save path never checks `Status` before notifying, and the nightly job uses `<=` where the write check uses `endOfDay()`.
**Suggested fix:** one shared "is open for answers" test (Status Publish or OnGoing, `Start_date <= today <= End_date`) used by both mobile endpoints; notify only in the publish branch; change `Cmd1` to `End_date < today`.

#### H5. A survey with answers can be turned back into a draft, rebuilt, or deleted, and the answers are lost or orphaned
**Severity:** High (breaks rule 7).
**Affected:** `SC:844-895` (`changeStatus` stores any string, `SC:852` and `SC:863`), `SC:313` (`UpdateSurvey` takes `Status` from the request), `SC:318-319` (questions and participants are deleted and rebuilt), `SC:794-842` (`SurveyDestory` deletes the survey, its questions and participants but not `survey_results`, `SC:811-813`), `VV:148-162` (the Status box offers "Save As Draft" for a published survey).
**Trigger (run):**
- `changeStatus` with `status = Banana`: success, the enum column saved an empty status.
- A published survey with 2 answers and 1 completed person: set to Draft, then `UpdateSurvey` with a new question list and Publish: HTTP 200; afterwards completed participants went from 1 to 0 and 2 answers still existed but point at deleted question ids (2 rows with no question).
- Deleting a survey that had answers: 200, the answers row remained in `survey_results`.
**Expected vs actual:** locked once answered, closed instead of deleted, only real statuses (rule 7) / everything can be changed or erased at any time.
**Root cause:** no check for existing answers, no allow-list of statuses, and results are not part of the delete.
**Suggested fix:** an allow-list (`SaveAsDraft`, `Publish`, `Complete`), refuse Draft, edit and delete when any `survey_results` row exists, add "extend end date" and "close now" actions (N2), and delete answers with the survey only when none exist.

---

### 5. Medium

#### M1. Anonymous and Confidential results show answers from the first response
**Severity:** Medium (breaks rule 3).
**Affected:** `SC:1432-1461` and `SC:1469-1510` (results page), `SC:1638-1689` (export), `SC:1725-1744` (PDF), no minimum anywhere.
**Trigger (data):** Anonymous surveys 46 and 49 have 2 and 1 responders; the results page would print "Anonymous Respondent #1" with every answer. With one responder the author is obvious to anyone who knows who was invited.
**Expected vs actual:** for Anonymous, nothing but counts until at least 5 have answered (rule 3) / answers from the first response.
**Suggested fix:** in `GetSurveyResults`, `SurveyReultExport` and the PDF, if privacy is Anonymous and responders < 5 return counts only with a message.

#### M2. The create form saves bad dates, empty titles, surveys with no questions and exited employees
**Severity:** Medium (breaks rule 6).
**Affected:** `SC:457-459` and `SC:243-246` (only the privacy type is validated), `SC:466-467` and `SC:266-267` (dates parsed, never compared), `SC:484-491` and `SC:282-289` ("Everyone" selects every employee of the resort with no status filter), `SC:515` and `SC:313` (status is whatever was posted).
**Trigger (run):** start `10/01/2020`, end `05/01/2020`, status `Banana`, no questions: saved (survey with end before start, empty status, 0 questions); an empty title: saved; "Everyone" in resort 26: 37 participants, of which 5 are not Active (32 active employees).
**Expected vs actual:** the rule 6 checklist at publish, active employees only / nothing is checked.
**Suggested fix:** validate on publish (dates in order and not in the past, at least 1 question, at least 2 options for choice questions, at least 1 participant), filter "Everyone" on `status = Active`, and return 422 with the missing item.

#### M3. "Avg. Completion Time" on the results page is the total of everyone's times
**Severity:** Medium.
**Affected:** `SC:1404-1425` (adds every respondent's `Complete_time` into `$totalHours`, never divides), `SC:1580-1606` (same in the export), `RV:79-80` (labelled "Avg. Completion Time").
**Trigger (data):** survey 258 has 46 completed people; the stored times add up to 13,461 seconds, which the page shows as `03 hours 44 mins`; the real average is 293 seconds (about 5 minutes). Survey 259: sum 21,840 seconds (6 h 04 min) against an average of 336 seconds.
**Expected vs actual:** the average per respondent / the sum.
**Suggested fix:** divide by the number of respondents with a time. Also `API:395-396` adds each submit's time and uses `gmdate('H:i:s')`, which wraps after 24 hours; store seconds as an integer.

#### M4. A survey created by the master admin (or anyone without an employee record) cannot be opened
**Severity:** Medium.
**Affected:** `SC:647-649` (`SurveyView`), `SC:1384-1385` (`GetSurveyResults`), `SC:1562-1564` (`SurveyReultExport`), `SC:1709-1711` (PDF), `API:179-184` (mobile question list): each inner-joins `parent_surveys.created_by` to `resort_admins`, then to `employees`, then (mobile) to `resort_positions`.
**Trigger (run):** the master admin (240, no employee row) created a survey: `Survey saved successfully`; opening it then gave `404 Survey not found` for both the view and the results page. For participants, `employeeSurveyQuestions` would return "Survey not found" for the same reason (code-read; the dashboard list uses left joins and still shows it).
**Expected vs actual:** the survey opens (rule 1 keeps the master admin as a manager) / 404 everywhere.
**Root cause:** the creator's name and position are fetched with required joins.
**Suggested fix:** left joins, and show "Master admin" when the creator has no employee record.

#### M5. The "Send reminder" button messages everyone, on any survey, without a phone push
**Severity:** Medium (breaks rule 9).
**Affected:** `SC:1152-1199` (`NotifyToParticipants`): loops over all `survey_employees` (`SC:1171-1185`, no `emp_status` filter, no status or date check), sends only the in-app event with the string `'Survey'` as the request id (`SC:1179`) and the comment "mobile Notification pending" (`SC:1183`); the `try { }` and `catch` after the `return` are unreachable (`SC:1190-1198`) and the catch calls `DB::rollBack()` without a transaction.
**Trigger (run):** reminder for a Draft survey: `Survey Nofication Successfully Sent` (all participants). Code-read: people who have already completed are messaged too.
**Expected vs actual:** pending people only, live surveys only, in-app plus push (rule 9) / everyone, any status, in-app only.
**Suggested fix:** reuse the `Cmd2` code path (`Common::notifyEmployees` to the `emp_status = no` ids), return 422 unless the survey is live, delete the dead block.

#### M6. Dashboard survey numbers disagree with the rest of the module
**Severity:** Medium.
**Affected:** `DC:91` (the admin dashboard's "Published" count includes Drafts: `whereIn('Status', ['Publish','SaveAsDraft'])`), `DC:570` (the AI "responded" count uses `Complete_time IS NOT NULL`, which is set by any partial save, instead of `emp_status = yes`), `DC:631` (an answer of 4 or more is called favourable, assuming a 1-to-5 scale while the results page treats ratings as 0-10).
**Trigger (data):** local rating answers contain `1` to `5` mostly but also `6`, `8`, `9` and `10` (8 rows), so on a 10-point question a score of 6 counts as "favourable" and the 5-point average is pulled up. With H3 in place a person who saved one answer counts as having responded.
**Expected vs actual:** one definition of "responded" and one stated rating scale / three different ones.
**Suggested fix:** decide the rating scale on the question (store `scale_max`), compute favourable relative to it, use `emp_status = yes` everywhere, count Drafts separately.

---

### 6. Low

#### L1. The "Recurring survey" box does nothing
**Severity:** Low (breaks rule 8).
**Affected:** `CV:293-300` (One time, Daily, Weekly, ... options), `SC:269`, `SC:309`, `SC:509` (stored), `DC:604-606` (counted on the dashboard only); no job creates the next survey.
**Trigger (data):** survey 36 is "Daily" and exists once.
**Suggested fix:** remove the box and the dashboard cadence line until recurring surveys are built.

#### L2. Searching the survey lists by date never matches
**Severity:** Low.
**Affected:** `SC:707-708`, `SC:1089-1090`: `STR_TO_DATE(Start_date, '%d/%m/%Y')` on columns that hold `Y-m-d` (code-read; the same pattern is used for the completed list).
**Suggested fix:** compare `whereDate('Start_date', $searchDate)` as `Getneartodeadlinesurvey` already does (`SC:1322`).

#### L3. "Surveys Nearing Deadline" lists every closed survey ever
**Severity:** Low.
**Affected:** `SC:1294-1331` (`Status in Publish, OnGoing, Complete` and `End_date <= today + 3` with no lower bound and no "has pending people" filter; the dashboard version does filter on `emp_status = no`, `DC:147`).
**Trigger (code-read):** a survey that closed last year with nobody pending still appears.
**Suggested fix:** require at least one pending participant and an end date from today (or the last 30 days, for overdue).

#### L4. No unique keys on participants and answers
**Severity:** Low.
**Affected:** tables `survey_employees` (index only on `Parent_survey_id`), `survey_results` (indexes on survey, question, participant separately), `SC:581`, `API:354-363` (`updateOrCreate` is read-then-write); no foreign keys are reported by `information_schema` for the four survey tables.
**Trigger (code-read):** two simultaneous submits for the same person and question insert two rows; the Rating average and counts then double count. Today the data has no duplicates.
**Suggested fix:** unique keys `(Parent_survey_id, Emp_id)` and `(Survey_emp_ta_id, Question_id)` after removing duplicates; add the foreign keys.

---

### 7. New features (decided by the product owner)

#### N1. Minimum number of answers before Anonymous results show
Fixed minimum of 5 responders for Anonymous surveys (rule 3); counts only below that.

#### N2. Extend and close actions
Two HR Director / HR Head actions on a published survey: "Extend end date" and "Close now", replacing free status editing (rule 7).

#### N3. Publish checklist
One screen at Publish that lists what is missing (dates, questions, options, participants) and sends the participants' notification only at that moment (rules 5 and 6).

---

## Module 23: Support

Module file: `support-audit.md`

Date: 2026-12-31. Branch: `Amey/design`. No source code, config or schema was changed.

**Counts:** 0 Critical, 6 High, 7 Medium, 5 Low, 3 new features.

**How verified:** the real controllers were run against the local database (`newhr5656`, resort 26) inside transactions that were rolled back, as the Commis line worker (admin 245, employee 174), the HR HOD (250), the HR EXCOM (259), the F&B HOD (248) and the master admin (240) on the resort side (`resort-admin` guard), and as super admin 11 on the console side (`admin` guard). Controllers were called directly, so route middleware did not run (route files were read instead). Mail was rendered with `->render()`; nothing was sent. Points marked **(code only)** were read but not run. **Not tested:** live websocket delivery, real file uploads and downloads (storage), the browser JavaScript, real SMTP, and production data (the local database holds one ticket).

**Short names used below** (all under `app/` unless a path is given)

| Short | File |
|---|---|
| `RS` | `Http/Controllers/Resorts/Support/SupportController.php` (resort portal: list, raise a ticket, view, email reply) |
| `RC` | `Http/Controllers/Resorts/Support/SupportChatController.php` (resort portal: live chat) |
| `ASC` | `Http/Controllers/Admin/SupportController.php` (super-admin console: list, assign, status, email reply, unread counts) |
| `ACC` | `Http/Controllers/Admin/SupportChatController.php` (console live chat) |
| `Model` | `Models/Support.php` (ticket model, visibility scopes, saving hook) |
| `Reply` | `Mail/SupportReplyEmail.php` (reply email), `Mail/SupportEmail.php` (new-ticket email) |
| `Chan` | `routes/channels.php` (`support-ticket.{id}` private channel) |
| Views | `resources/views/resorts/support/*.blade.php`, `resources/views/admin/support/*.blade.php` |

---

### 1. Module overview and files audited

- **Flow.** An employee raises a ticket (category, subject, description, files) on the web portal. The ticket is stored in `support` with status New. The resort's HR people get an in-app notification. The employee and the Wisdom support team (super-admin console) then talk through two channels on the same ticket: a live chat (`support_chat_messages`, websocket broadcast on `support-ticket.{id}`) and an email-style thread (`support_messages`, with an email sent to the other side). The console lists tickets, assigns them to an admin, changes status (New, In Progress, Close) and shows unread badges. Categories are managed in the console (`SupportCategoryController`, not traced beyond its routes).
- **Tables:** `support` (ticket), `support_messages` (email thread), `support_chat_messages` (chat), `support_categories`. `support` has no unique key on `ticketID`, and `assigned_to` has the database default `1`.
- **Local data:** 1 ticket (id 1, In Progress, assigned to admin id 1), 7 thread messages, 24 chat rows. The `admins` table holds only ids 11 (super) and 12 (QA sub-admin), so admin id 1 does not exist locally. Resort 26 support hours are 09:00 to 18:00 every day, SLA "24/7 support", date format `d-M-y`.

**Checked and working (no finding):**
- **Resort isolation and ownership.** Every ticket read on the resort side goes through `Model::scopeVisibleTo` (resort filter plus own-tickets-unless-HR). A user from another department could not open someone else's ticket: F&B HOD (248) opening a Commis ticket gives "No query results" (run). The chat page, chat fetch and chat send use the same scope (`RC:32`, `48`, `71`).
- **Channel authorization.** `Chan:26-36` admits an admin only with the Support View permission and only on tickets visible to them, and a resort user only on tickets they may see.
- **Sender identity.** Chat sender id, type and name are taken from the logged-in user, never from the form (`RC:83-89`, `ACC:73-79`).
- **Open relay closed.** The email reply goes to the assigned admin or the support address, never to an address typed by the user (`RS:436-440`).
- **Plain text in the list.** Subject, name and category go through `e()` or DataTables escaping; the employee column uses `e($name)` (`RS:139`, `ASC:98-99`).
- **Reply text from the employee.** `strip_tags` is applied before saving (`RS:426`), and the email body is escaped again (`Reply:88`).
- **Notification safety.** The new-ticket and reply notifications are wrapped in try/catch (`RS:345-356`, `452-468`).

**Not traced:** `SupportCategoryController` (console category CRUD), the Blade/JS of the chat pages beyond their field names and download calls, `Common::AWSEmployeeFileUpload` internals, push delivery, the demo-reset job's treatment of tickets.

---

### 2. Clarified business rules (decided by the product owner)

1. **Who sees all tickets.** The HR Director, HR Head and the other HR staff of a resort see every ticket of that resort in the list. Everyone else sees only the tickets they raised.
2. **New-ticket alert.** Every new ticket alerts the resort's HR people in-app (as today) and also sends an email to the Wisdom support address for every new ticket.
3. **Employee alerts.** The ticket owner gets an in-app notification plus a phone push for every reply (chat or email), every status change and every assignment, opening the ticket.
4. **Assignment.** A new ticket starts Unassigned. A super admin assigns it from the list with the Assign button, the assigned person is told, and a support agent sees only the tickets assigned to them.
5. **Closed tickets.** A reply from the employee on a Closed ticket reopens it to In Progress and alerts the assigned support person.
6. **After hours.** The employee can raise tickets, view them and write at any time. A note says answers come during business hours.
7. **Reply formatting.** The support team's reply keeps safe formatting (bold, lists, line breaks, links); everything else is removed when saved. It shows formatted in the ticket and in the email.
8. **Attachments.** Ticket files are kept in a separate support area per ticket, not in the employee's HR document folder. The ticket owner, the resort's HR people and the assigned support person can open them.
9. **Mobile app.** Employees can raise and follow support tickets from the mobile app (new feature N1).

---

### 3. Critical

None found.

---

### 4. High

#### H1. The Wisdom support team is never told about a new ticket or a new employee message
**Severity:** High (breaks rule 2).
**Affected:** `RS:324-340` (the only code that mails the support address runs only `if ($request->supportPreference == "Email")`), `RS:278-280` (the field is commented out of the insert), `resources/views/resorts/support/index.blade.php:105-121` (the radio buttons are commented out of the form), `RS:345-356` (the in-app alert goes to `Common::getResortHrEmployeeIds`, the requester's own HR), `RC:140-170` (an employee's chat message only broadcasts).
**Trigger (run):** `RS::store` as the Commis with a valid category, subject and description: `{"success":true,"message":"Ticket submitted successfully!"}`. Three accepted tickets produced 6 `resort_notifications` rows with module `Support`, all for the HR employees 179 and 188. The path that sends the email is not reached because the form never posts `supportPreference`. No `support_messages` first row is written either. A chat message from the Commis (`RC::sendMessage`) wrote a chat row and broadcast, and created no notification and no email.
**Expected vs actual:** the support team is told about every new ticket by email (rule 2) / only the requester's own HR hears about it, so the support team finds tickets only by opening the console. Ticket 1 (older, `support_preference = Email`) is the only one that ever took the email path.
**Root cause:** when the "Support Preference" choice was hidden from the form, the email was left behind a condition that can no longer be true, and no replacement alert for the support team was added.
**Suggested fix:** send the new-ticket email to `settings.support_email` unconditionally (wrapped in try/catch) and keep the HR notification; record the description as the first thread message. Fix `Reply`/`SupportEmail` first (see H3 and H6) so the email builds.

#### H2. Every new ticket is silently assigned to admin number 1, so the Assign button never appears
**Severity:** High (breaks rule 4).
**Affected:** `database/migrations/2025_03_21_193947_add_default_value_to_assigned_to_in_support_table.php:17` (default `1`), `ASC:160`, `173-178` (the Assign button is drawn only `if (!$isAssigned)`), `ASC:29` (`support_admins` is hard-coded to `role_id = 4`), `ASC:48-50` (a non-super admin sees only tickets assigned to them), `RC:96-109` (stale or missing assignee falls back to `Admin::orderBy('id')->first()`).
**Trigger (run):** create a ticket with no `assigned_to`: the row reads `assigned_to = 1`. `Admin::where('id', 1)->exists()` is false on this database (admins are 11 and 12). Five unread chat rows addressed to `receiver_id = 1` already exist locally; no admin can ever read them. A chat message from the Commis on such a ticket was addressed to admin 11 (the fallback) while the ticket still says 1. No admin has `role_id = 4` locally, so the Assign dropdown would be empty. `assignTicket` to admin 12 worked when called directly.
**Expected vs actual:** a new ticket is Unassigned and a super admin assigns it with a visible button (rule 4) / every ticket looks assigned from the moment it exists, so the button that does the assigning is hidden, and a support agent who is not admin 1 can never be given a ticket from the screen.
**Root cause:** the column default was set to 1 as a shortcut for "the first super admin" and the list logic treats any non-empty value as a real assignment.
**Suggested fix:** a migration that sets the default to NULL and clears `assigned_to` where the admin does not exist; show Assign when the value is NULL or the admin is missing; list assignable admins by permission (Support module) instead of `role_id = 4`; notify the assigned admin (rule 4).

#### H3. An employee's email reply on a ticket nobody is assigned to never reaches support
**Severity:** High (becomes certain once H2 is fixed per rule 4).
**Affected:** `Reply:62-64` (`$support->assignedAdmin->first_name` on null), `RS:441-448` (the failure is caught and only logged), `RS:436-440` (recipient is the assigned admin or the support address).
**Trigger (run):** an employee reply on a ticket with `assigned_to = null`, then `(new SupportReplyEmail(...))->render()`: `ErrorException: Attempt to read property "first_name" on null` at `SupportReplyEmail.php:63`. `RS::sendReply` returns `{"success":true,"message":"Reply sent successfully!"}` for the same ticket.
**Expected vs actual:** the support address gets the email / nothing is sent, the employee is told "Reply sent successfully!", and only a log warning remains. Today the default `assigned_to = 1` hides this only where admin 1 exists.
**Root cause:** the mail builder assumes an assigned admin for every employee message, and the caller swallows the error.
**Suggested fix:** use a neutral greeting ("Hello Support Team") when there is no assignee; fail loudly (or retry) when the mail cannot be built instead of reporting success.

#### H4. The employee is never told about replies, status changes or assignments
**Severity:** High (breaks rule 3; notification gap).
**Affected:** `ASC:235-247` (`assignTicket`), `ASC:249-264` (`updateStatus`), `ASC:373-442` (`replyStore`, email only), `ACC:139-150` (chat reply is a broadcast to the open page only), `RC:41-56` (the employee's chat fetch never marks anything read), `RS:381-384` (only the email page clears the unread flag).
**Trigger (run):** as super admin 11: `assignTicket` to admin 12, then `updateStatus` to Close: 0 new `Support` notification rows. An admin chat message (`ACC::sendMessage`): `resort_notifications` count unchanged. An admin email reply (`ASC::replyStore`): `{"success":true}` and count unchanged (only an email is queued). Locally 7 admin-to-employee chat rows have `is_read = 0` and nothing in the portal ever shows or clears them.
**Expected vs actual:** the ticket owner gets an in-app notification and a phone push for each of these events (rule 3) / the owner learns only if the chat page is open at that moment or they read their email.
**Root cause:** the console side was built without calls to `Common::notifyEmployees`; the portal has no unread tracking for the chat.
**Suggested fix:** call `Common::notifyEmployees` (employee id of the ticket's creator, `requestId = ticket id`, page = Support) from `assignTicket`, `updateStatus`, `replyStore` and `ACC::sendMessage`, each in try/catch; add an unread count for the employee and clear it when the chat or ticket page opens.

#### H5. HR Director and HR Head see an empty ticket list, and the master admin cannot use the module at all
**Severity:** High (breaks rule 1).
**Affected:** `RS:66-69` (`$isHR = ($available_rank === "HR")`, rank 3 only), `RS:86-91` (everyone else sees only their own tickets), `RS:44-47` (403 when the user has no employee row), compare `Model:82-92` (`scopeVisibleTo` uses `Common::isHR` and also admits super and master admins).
**Trigger (run):** ticket 1 (raised by admin 259) exists in resort 26. `RS::getSupportData` as the HR HOD (250): 0 rows. As the HR EXCOM (259): 1 row (their own). As the Commis (245): 0 rows. As the master admin (240): `403 Access Denied`. `RS::view` of ticket 1 as the HR HOD opens the page, so the same person can open a ticket they cannot see in the list. `RS::store` as the master admin: `{"success":false,"message":"Employee not found."}`; `RS::view` as the master admin: `ErrorException: Attempt to read property "id" on null` at `RS:363`.
**Expected vs actual:** all HR people see every ticket of their resort (rule 1) / only rank-3 staff do; on resort 26 no employee has rank 3.
**Root cause:** the list was never moved to the `Common::isHR` rule that the model scope, the chat and the notification list already use.
**Suggested fix:** one helper for "may see all tickets" (the same as `scopeVisibleTo`), used by `getSupportData`; allow the master admin to list and open tickets without an employee row, and guard `RS:363` with `optional()`.

#### H6. Ticket and chat attachments are stored in the employee's HR folder, the console cannot open them, and reply attachments are lost
**Severity:** High (breaks rule 8). **(code only, except where noted)**
**Affected:** `RS:294`, `RC:122`, `ACC:103` (`Common::AWSEmployeeFileUpload(..., $employee->Emp_id, ...)`, so files land in the requester's personal folder; the console uses the requester's `Emp_id` for the admin's files too), `RS:409-419` (an employee email reply stores plain path strings), `resources/views/resorts/support/email-ticket.blade.php:55-57` and `admin/support/view.blade.php:84`, `134` (an attachment is shown only if it is an object with `Filename` and `Child_id`), `resources/views/admin/support/chat.blade.php:609` and `resorts/support/email-ticket.blade.php:105` (download calls the resort route `resort.visa.XpactEmpFileDownload`), `routes/resort_route.php:1521`, `Http/Controllers/Resorts/Visa/XpactEmployeeController.php:1089-1116` (resort-admin guard, resort filter, `Common::canAccessFile`), `Reply:98-115` (attaches the ticket's first files using `Filename` as the storage key), `Mail/SupportEmail.php:64-70` (`public_path($filePath)` on an array).
**Trigger:** raise a ticket with a screenshot as employee A, then open it as the assigned console admin or as the HR Head. (Reading the code:) the file sits next to A's passport and contract in A's document folder; the console page calls a route that needs a resort-admin login, so it cannot download it; an employee reply with an attachment is saved as `["support_attachments/1/<uuid>/file.pdf"]`, a shape neither thread view renders; `Reply` looks up `Filename` (the original name such as `shot.png`) as a storage key, so `StorageHelper::exists` is false and the attachment is skipped with a log line; the reply's own attachments are never emailed.
**Expected vs actual:** a separate support area per ticket that the owner, the resort's HR and the assigned support person can open (rule 8) / support files are mixed into personal HR documents, are not openable by the support team, and replies lose their files.
**Root cause:** attachments reuse the employee-document upload and download paths, and three different stored shapes exist for the same field.
**Suggested fix:** store ticket files through `StorageHelper` under a per-ticket path with one stored shape, add a support download route that applies the `visibleTo` / `visibleToAdmin` rules for both guards, and have `Reply` attach the files of the message being sent.

---

### 5. Medium

#### M1. The support team's reply shows as raw HTML code and double-escaped text
**Severity:** Medium (breaks rule 7).
**Affected:** `ASC:419` and `433` (`e($request->body)`), `resources/views/admin/support/index.blade.php:120,178` (the reply box is a rich-text editor, so the body is HTML), `Reply:88` (`nl2br(e(...))` on an already escaped body), `resources/views/resorts/support/email-ticket.blade.php:51` and `admin/support/view.blade.php:130` (`e(html_entity_decode(...))`).
**Trigger (run):** `ASC::replyStore` with body `Reply & <b>x</b>` stores `Reply &amp; &lt;b&gt;x&lt;/b&gt;`; rendering the email for `Tom & Jerry <b>bold</b>` produces `Tom &amp;amp; Jerry &amp;lt;b&amp;gt;bold...` in the email. Existing data: `support_messages` id 2 holds `&lt;p&gt;Dear Oliva,&lt;/p&gt;...`, which the ticket page shows as literal `<p>Dear Oliva,</p>` text.
**Expected vs actual:** safe formatting is kept and shown formatted (rule 7) / the employee reads tags and entity codes.
**Root cause:** HTML from the editor is escaped on save and escaped again on output.
**Suggested fix:** sanitize with an allow-list (b, i, ul, ol, li, br, p, a) on save, store that, and print it without a second escape in the pages and the email.

#### M2. Closed tickets: replies leave them Closed and unnoticed, Assign silently reopens, and "On Hold" cannot be set
**Severity:** Medium (breaks rule 5).
**Affected:** `RS:391-479` and `RC:58-183` (no status check or change), `ASC:241-244` (`assignTicket` forces `In Progress`), `ASC:253` (`in:New,In Progress,Close`) against `ASC:120-125` and `RS:149-155` (badges and the status filter include `On Hold`), enum `support.status`.
**Trigger (run):** on a Closed ticket `RS::sendReply` returns success and the status stays `Close`; the assigned person is not alerted. `ASC::assignTicket` on a Closed ticket sets it to In Progress. `ASC::updateStatus` with `On Hold`: validation error "The selected status is invalid".
**Expected vs actual:** an employee reply reopens the ticket and alerts the assigned person (rule 5); assigning does not change a Closed ticket without intent / messages on closed tickets are easy to miss, and a status that exists in the database and the filters cannot be chosen.
**Root cause:** no state rule exists for new messages; `assignTicket` always writes the status.
**Suggested fix:** in `sendReply` and `RC::sendMessage`, set Close to In Progress and notify the assignee; only set In Progress on assign when the status is New; add `On Hold` to the console validation and dropdown.

#### M3. The business-hours rule hides existing tickets and is checked only in the screen
**Severity:** Medium (breaks rule 6). **(code only)**
**Affected:** `RS:49-61`, `RS:204-218` (new tickets refused outside hours with a 403), `RS:160-163` (outside hours every row's View, Chat and Email buttons are replaced by a warning badge), `ASC:149-152` (the same for the console, so support cannot open a ticket after hours), `RS:210-215` (no hours row for a day means closed; an overnight window never matches because it compares times as strings), while `RS::sendReply` and `RC::sendMessage` have no hours check at all.
**Trigger:** set the resort's SLA to business hours with 09:00 to 18:00 and open the list at 21:00; or POST to `support/chat/send-message` at 21:00.
**Expected vs actual:** raise, view and write at any time, with a note that answers come in business hours (rule 6) / the list is unusable after hours, while the chat and reply endpoints accept messages at any hour, so the rule is neither consistent nor useful.
**Root cause:** the hours check was added to the list buttons and to `store` only.
**Suggested fix:** remove the blocking, show the "we reply during business hours" note when outside the hours, and keep one helper for "inside support hours" if the note needs it.

#### M4. Two of the allowed date formats break the ticket lists
**Severity:** Medium.
**Affected:** `RS:147` and `ASC:117` (`Carbon::parse($support->created_at)`), `Model:43-53` (`created_at` returns the date in the format chosen in Site Settings), `config/settings.php:497-503` (allowed: `Y-m-d`, `m-d-Y`, `d-m-Y`, `d/m/Y`, `m/d/Y`).
**Trigger (run):** set `settings.date_format` to `d/m/Y` and list a ticket created on 25 December: the resort list and the console list both return `Could not parse '25/12/2026 10:00 AM'`. `m-d-Y` fails the same way for days above 12 (code only). The local default `d-M-y` works.
**Expected vs actual:** the date is shown in the chosen format / the whole table shows an error.
**Root cause:** the code formats the date with an accessor and then parses the formatted string.
**Suggested fix:** use `getRawOriginal('created_at')` (as `ASC:284` already does) for the list columns.

#### M5. The ticket form accepts bad input and can drop files without telling the user
**Severity:** Medium.
**Affected:** `RS:220-232` (`category` has no `exists`/active check; `description` has no `required`), `RS:290-313` (a failed upload runs `break`; the ticket is already created and the answer is still "Ticket submitted successfully!"), `RS:275-285` (ticket and files are not in one transaction), `config/database.php:59,93` (`strict => false`).
**Trigger (run):** `store` with category `999999` and with category `abc`: both saved, success. `store` with no description: `QueryException: Column 'description' cannot be null` (a 500). The `support_preference` column is NOT NULL with no default, and tickets only insert because strict mode is off.
**Expected vs actual:** only an active category is accepted, a description is required, and a failed attachment is reported / tickets with unknown categories show "N/A", the missing description is a server error, and lost attachments are silent.
**Root cause:** the validator lists only length and file rules; upload failures are ignored.
**Suggested fix:** `category => required|exists:support_categories,id,status,active`, `description => required|string`, return an error (and roll back) when an attachment fails to store. (The 255-character limit on the description, `RS:230`, against a `text` column was not discussed; confirm whether to raise it.)

#### M6. Chat accepts blank messages and trusts receiver fields from the form
**Severity:** Medium.
**Affected:** `RC:75-80` (`message` nullable, no rule that a message or file is required), `RC:112-116` (`receiverType`, `receiver_name`, `receiver_image` taken from the form), `ACC:94-98` (same on the console), `RC:114` and `ACC:94-95` (read the keys without `??`), `RC:96-109` (fallback to the lowest admin id).
**Trigger (run):** `RC::sendMessage` with `message = ''` and no file: `{"success":true,...}` and one blank row saved. With `receiverType = employee` the row is stored as sender employee, receiver id 11, receiver type `employee`, so the console's unread count (`ASC:57-63` counts `receiver_type = 'admin'`) misses it. With the `receiverType` or `message` key absent: `ErrorException: Undefined array key` at `RC:114` or `RC:146` (the page always posts them, so only a direct request shows this).
**Expected vs actual:** a message or a file is required and the receiver is decided by the server / blank messages are stored and broadcast, and an employee can choose the receiver type and displayed name and image.
**Root cause:** receiver fields were left as form inputs after the identity fix; validation is too loose.
**Suggested fix:** `message => required_without:attachments`, ignore the three receiver fields from the form and compute them from the ticket, use `$validated['x'] ?? default`.

#### M7. A failed reply email returns an error after the reply was saved
**Severity:** Medium. **(code only)**
**Affected:** `ASC:417-435` (`SupportMessages::create` first, then `Mail::to(...)->send(...)` with no try/catch), `ASC:428` (`$ticket->createdBy->email` is null if the requester's login was deleted); compare `RS:441-448` which does catch.
**Trigger:** reply to a ticket while the mail server is down.
**Expected vs actual:** the reply is saved and the failure is reported or retried / the admin sees a server error although the message is already in the thread, and pressing Send again saves it twice.
**Root cause:** no error handling around the send.
**Suggested fix:** queue the mail, or catch the failure, log it and tell the admin "saved, email failed".

---

### 6. Low

#### L1. Sorting the resort list by Category fails
**Severity:** Low.
**Affected:** `RS:118-121` (joins `support_tickets`, but the table is named `support`).
**Trigger (run):** `getSupportData` with `order[0][column]=2`: the response carries `SQLSTATE[42S02]: ... Unknown table 'support_tickets'`.
**Expected vs actual:** sorted by category / the table shows an error.
**Root cause:** wrong table name; the ordered columns would also be ambiguous after the join.
**Suggested fix:** join `support`, select `support.*`, and prefix the order columns.

#### L2. Saving an existing ticket changes its owner, and tickets cannot be created outside a resort session
**Severity:** Low.
**Affected:** `Model:31-40` (the saving hook sets `created_by` on every save while a `resort-admin` is logged in, and reads `->user()->id` for new rows without checking).
**Trigger (run):** log in as the HR HOD (250) and `update(['status' => 'On Hold'])` on a ticket created by the Commis: `created_by` changes from 245 to 250. `Support::create(...)` with no resort-admin session: `Attempt to read property "id" on null` at `Model:34`.
**Expected vs actual:** the owner is set once at creation / any save made in a browser that also holds a resort login moves the ticket to that person (and so to their "own tickets"), and no seeder or job can create a ticket.
**Root cause:** the hook overwrites `created_by` unconditionally.
**Suggested fix:** set `created_by` only when it is empty and a user exists.

#### L3. The console's `fetchMessages` route crashes
**Severity:** Low.
**Affected:** `ACC:49` (`response()->json($messages, $support)` passes a model as the status code), route `admin.support.chat.fetchMessage` (`routes/admin_route.php:269`; no view calls it).
**Trigger (run):** `ACC::fetchMessages(base64_encode(id))`: `TypeError: JsonResponse::__construct(): Argument #2 ($status) must be of type int, App\Models\Support given`.
**Expected vs actual:** the messages as JSON / a server error.
**Root cause:** the second argument is a leftover.
**Suggested fix:** return `response()->json($messages)` or remove the route.

#### L4. A ticket whose requester's login was deleted breaks the resort list
**Severity:** Low. **(code only)**
**Affected:** `RS:133` (`$support->createdBy->id` read before the null check on the next line).
**Trigger:** delete the `resort_admins` row of a ticket's creator and open the list as an HR user.
**Expected vs actual:** the row shows "N/A" / the whole list fails.
**Root cause:** the picture lookup runs before the null guard.
**Suggested fix:** compute the name first and call the picture helper only when `createdBy` exists.

#### L5. No limit on how many tickets one person can raise, and ticket numbers have no unique key
**Severity:** Low.
**Affected:** `RS:202-285` (no rate limit, one HR notification per ticket), `RS:269-272` (the uniqueness loop is check-then-insert), table `support` (index list: no unique key on `ticketID`).
**Trigger:** post `support/store` 50 times; or two requests drawing the same random id at once.
**Expected vs actual:** a sensible limit and unique ticket numbers / unlimited tickets and a possible duplicate number.
**Root cause:** no throttle and no unique index.
**Suggested fix:** a `throttle` on the route and a unique index on `ticketID`.

---

### 7. New features (decided by the product owner)

#### N1. Support tickets in the mobile app
Raise a ticket, see its status, read and send replies, and receive the alerts of rule 3, from the mobile app (`routes/api.php` has no support routes today). It reuses the same tables and the same visibility rule (rule 1).

#### N2. A support files area per ticket
A separate storage area for ticket files with its own download route for the ticket owner, the resort's HR people and the assigned support person (rule 8).

#### N3. After-hours note
A short message on the Support screens outside business hours: "We will reply during business hours" (rule 6), replacing the blocking.
