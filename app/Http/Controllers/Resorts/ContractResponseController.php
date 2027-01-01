<?php

namespace App\Http\Controllers\Resorts;

use App\Http\Controllers\Controller;
use App\Models\ApplicantOfferContract;
use App\Models\Applicant_form_data;
use App\Models\ApplicantWiseStatus;
use App\Models\Vacancies;
use App\Models\Resort;
use App\Models\ResortAdmin;
use App\Models\Employee;
use App\Helpers\Common;
use App\Helpers\EmployeeDocumentFiler;
use App\Jobs\TaEmailSent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Carbon\Carbon;

class ContractResponseController extends Controller
{
    /** Thrown inside accept()'s transaction when the applicant's email already belongs to a live login. */
    private const EMAIL_IN_USE = 'contract_email_in_use';
    private const NO_PLACEMENT = 'contract_no_approved_vacancy';
    /** TA audit H9: refused the same way (rolled back, HR told, candidate told) instead of "accepted" with no employee. */
    private const USER_LIMIT = 'contract_user_limit_reached';
    private const ALREADY_EMPLOYEE = 'contract_already_employee';

    public function show($token)
    {
        $contract = ApplicantOfferContract::where('token', $token)
            ->where('type', 'contract')
            ->first();

        if (!$contract) {
            return view('resorts.contract.show', [
                'error' => 'Invalid contract link.',
                'contract' => null,
            ]);
        }

        if ($contract->isTokenExpired()) {
            return $this->expiredPage();
        }

        $applicant = Applicant_form_data::find($contract->applicant_id);
        $resort = Resort::find($contract->resort_id);

        $vacancy = Vacancies::join('resort_positions as t1', 't1.id', '=', 'vacancies.position')
            ->join('resort_departments as t2', 't2.id', '=', 't1.dept_id')
            ->where('vacancies.id', $applicant->Parent_v_id ?? 0)
            ->selectRaw('t1.position_title as position, t2.name as department, t1.id as position_id, t2.id as dept_id, vacancies.reporting_to')
            ->first();

        return view('resorts.contract.show', [
            'error' => null,
            'contract' => $contract,
            'applicant' => $applicant,
            'resort' => $resort,
            'vacancy' => $vacancy,
            'token' => $token,
        ]);
    }

    public function accept($token)
    {
        $contract = ApplicantOfferContract::where('token', $token)
            ->where('type', 'contract')
            ->first();

        if (!$contract) {
            return redirect()->route('resort.contract.show', $token)
                ->with('error', 'Invalid contract link.');
        }

        if ($contract->isTokenExpired()) {
            return $this->expiredPage();
        }

        if ($contract->status === 'Accepted') {
            return redirect()->route('resort.contract.show', $token)
                ->with('info', 'You have already accepted this contract.');
        }

        if ($contract->status === 'Rejected') {
            return redirect()->route('resort.contract.show', $token)
                ->with('error', 'This contract has already been rejected.');
        }

        if ($stale = $this->staleResponse($contract, $token)) {
            return $stale;
        }
        // TA audit C1 (reviewer): the applicant's personal data was removed (consent refused / retention ended), so
        // no employee can be made from it (it would get a blank email and passport).
        if (Applicant_form_data::where('id', $contract->applicant_id)->whereNotNull('data_purged_at')->exists()) {
            return $this->noLongerValid($token);
        }

        DB::beginTransaction();
        try {
            // Run-5 P24: both updates only from the expected current status (no double accept,
            // no reviving an applicant HR has since moved on).
            $updated = ApplicantOfferContract::where('id', $contract->id)->where('status', $contract->status)
                ->update(['status' => 'Accepted', 'responded_at' => Carbon::now()]);
            $moved = $updated ? ApplicantWiseStatus::where('id', $contract->applicant_status_id)->where('status', 'Contract Sent')
                ->update(['status' => 'Contract Accepted']) : 0;
            if (!$moved) {
                DB::rollBack();
                return $this->noLongerValid($token);
            }

            // Auto-create employee
            $employee = $this->createEmployeeFromApplicant($contract);

            // Send contract email with download link
            $this->sendContractEmail($contract);

            // F8 ledger: the candidate accepted this exact contract (hash of what they were shown).
            \App\Services\AcknowledgementService::record([
                'resort_id' => $contract->resort_id, 'employee_id' => $employee?->id, 'subject_type' => 'employment-contract',
                'subject_id' => $contract->id, 'document' => $contract->generated_html ?: ($contract->file_path . '|' . $contract->id),
                'signature_name' => 'Applicant #' . $contract->applicant_id,
            ]);

            DB::commit();

            // After commit (best-effort, non-transactional): file the offer
            // letter and contract into the new employee's File Management folder.
            // Done post-commit so a storage/S3 hiccup can never roll back the
            // employee creation above.
            if ($employee) {
                EmployeeDocumentFiler::fileApplicantOnboardingDocs($employee, $contract->applicant_id);
            }

            return redirect()->route('resort.contract.show', $token)
                ->with('success', 'Contract accepted successfully! Welcome aboard! You will receive your login credentials shortly.');
        } catch (\DomainException $e) {
            DB::rollBack();
            if ($e->getMessage() === self::NO_PLACEMENT) {
                $this->notifyHrNoPlacement($contract);
                return redirect()->route('resort.contract.show', $token)
                    ->with('error', 'We could not complete your acceptance right now. HR has been notified and will contact you.');
            }
            if (in_array($e->getMessage(), [self::USER_LIMIT, self::ALREADY_EMPLOYEE], true)) {
                $this->notifyHrNotCreated($contract, $e->getMessage() === self::USER_LIMIT
                    ? 'the organization has reached its user limit'
                    : 'their email already belongs to an existing employee');
                return redirect()->route('resort.contract.show', $token)
                    ->with('error', 'We could not complete your acceptance right now. HR has been notified and will contact you.');
            }
            if ($e->getMessage() !== self::EMAIL_IN_USE) {
                \Log::emergency("Contract accept error: " . $e->getMessage() . " Line: " . $e->getLine());
                return redirect()->route('resort.contract.show', $token)
                    ->with('error', 'Something went wrong. Please try again or contact HR.');
            }
            // Run-5: never finish silently with no employee — tell the candidate and HR.
            $this->notifyHrEmailInUse($contract);
            return redirect()->route('resort.contract.show', $token)
                ->with('error', 'We could not complete your acceptance: your email address is already linked to an existing account. HR has been notified and will contact you.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("Contract accept error: " . $e->getMessage() . " Line: " . $e->getLine());
            return redirect()->route('resort.contract.show', $token)
                ->with('error', 'Something went wrong. Please try again or contact HR.');
        }
    }

    public function reject(Request $request, $token)
    {
        $contract = ApplicantOfferContract::where('token', $token)
            ->where('type', 'contract')
            ->first();

        if (!$contract) {
            return redirect()->route('resort.contract.show', $token)
                ->with('error', 'Invalid contract link.');
        }

        if ($contract->isTokenExpired()) {
            return $this->expiredPage();
        }

        if ($contract->status === 'Rejected') {
            return redirect()->route('resort.contract.show', $token)
                ->with('info', 'You have already rejected this contract.');
        }

        if ($contract->status === 'Accepted') {
            return redirect()->route('resort.contract.show', $token)
                ->with('error', 'This contract has already been accepted.');
        }

        if ($stale = $this->staleResponse($contract, $token)) {
            return $stale;
        }

        $request->validate([
            'rejection_reason' => 'nullable|string|max:1000',
        ]);

        $updated = ApplicantOfferContract::where('id', $contract->id)->where('status', $contract->status)->update([
            'status' => 'Rejected',
            'rejection_reason' => $request->rejection_reason ? preg_replace('/[\x00-\x1F\x7F]/u', '', $request->rejection_reason) : null,
            'responded_at' => Carbon::now(),
        ]);
        if (!$updated) {
            return $this->noLongerValid($token);
        }

        ApplicantWiseStatus::where('id', $contract->applicant_status_id)->where('status', 'Contract Sent')
            ->update(['status' => 'Contract Rejected']);

        return redirect()->route('resort.contract.show', $token)
            ->with('success', 'Contract has been declined.');
    }

    private function createEmployeeFromApplicant($contract)
    {
        $applicant = Applicant_form_data::find($contract->applicant_id);
        $resort = Resort::find($contract->resort_id);

        if (!$applicant || !$resort) return null;

        // License cap — resorts.no_of_users set on the super-admin resort
        // form. Contract acceptance must not create an employee past the cap;
        // logged because this path has no user-facing error channel.
        $limitError = Common::employeeLimitError($contract->resort_id);
        if ($limitError) {
            \Log::warning("Contract accept: employee not created for applicant {$contract->applicant_id} — {$limitError}");
            throw new \DomainException(self::USER_LIMIT);
        }

        // Verify-2 L8: same rule as every other hire path — only a vacancy that finished its approval chain, rank
        // and department from its position in this resort; Casual/Intern never carry a Permanent rank (WP1).
        // No placement = no employee: refuse (logged, HR notified, the candidate is told HR will contact them).
        $placement = Common::approvedVacancyPlacement($contract->resort_id, $applicant->Parent_v_id);
        if (!$placement) {
            \Log::warning('Contract accept: vacancy not approved or has no position/department in this resort', ['contract_id' => $contract->id, 'vacancy_id' => $applicant->Parent_v_id]);
            throw new \DomainException(self::NO_PLACEMENT);
        }
        // W2-B round 4: never into a Closed vacancy or beyond its headcount — refused like a missing placement
        // (rolled back, HR notified, the candidate told HR will contact them).
        if ($why = Common::vacancyHireBlockReason($contract->resort_id, $applicant->Parent_v_id, $applicant->id)) {
            \Log::warning('Contract accept: ' . $why, ['contract_id' => $contract->id, 'vacancy_id' => $applicant->Parent_v_id]);
            throw new \DomainException(self::NO_PLACEMENT);
        }
        $hireRank = Common::manningCategoryForVacancy((string) ($placement['vacancy']->employee_type ?? 'Permanant')) !== 'Permanent' ? 0 : $placement['rank'];
        $vacancy = (object) [
            'position_id'   => $placement['position']->id,
            'position_rank' => $hireRank,
            'dept_id'       => $placement['dept_id'],
            'division_id'   => DB::table('resort_departments')->where('id', $placement['dept_id'])->value('division_id'),
            // TA audit H10: only a manager of this organization (legacy vacancies may hold another one's id).
            'reporting_to'  => !empty($placement['vacancy']->reporting_to)
                ? Employee::where('id', $placement['vacancy']->reporting_to)->where('resort_id', $contract->resort_id)->value('id')
                : null,
        ];

        // Generate Employee ID (next sequential per resort, prefix-aware).
        $empId = Common::nextEmployeeId($contract->resort_id);

        // Look up country name for nationality
        $countryName = DB::table('countries')->where('id', $applicant->country)->value('name');

        // Get basic salary and allowances from budget/existing employees
        $vacantBudget = DB::table('resort_vacant_budget_costs')
            ->where('position_id', $vacancy->position_id ?? 0)
            ->where('resort_id', $contract->resort_id)
            ->first();
        $basicSalary = ($vacantBudget && $vacantBudget->basic_salary > 0) ? $vacantBudget->basic_salary : null;
        $salaryCurrency = 'USD';
        // Audit M6 H12: the vacancy's own salary first, as OnboardingController::convertApplicant does.
        if ((float) ($placement['vacancy']->salary ?? 0) > 0) {
            $basicSalary = $placement['vacancy']->salary;
            $salaryCurrency = in_array($placement['vacancy']->amount_unit ?? null, ['USD', 'MVR'], true) ? $placement['vacancy']->amount_unit : 'USD';
        }

        // TA audit C2 (rule 4): the saved Salary Allocation is the contract salary, in the allocation's own currency;
        // it wins over the budget / vacancy / reference-employee figures above and below.
        $allocation = \App\Models\ApplicantSalaryAllocation::where('applicant_id', $applicant->id)
            ->where('resort_id', $contract->resort_id)->first();
        if ($allocation && (float) $allocation->basic_salary > 0) {
            $basicSalary = $allocation->basic_salary;
            $salaryCurrency = in_array($allocation->currency, ['USD', 'MVR'], true) ? $allocation->currency : 'USD';
        }

        // If vacant budget has no salary, check existing employees in same position
        $referenceEmployee = null;
        if (!$basicSalary) {
            $referenceEmployee = Employee::where('Position_id', $vacancy->position_id ?? 0)
                ->where('resort_id', $contract->resort_id)
                ->where('status', 'Active')
                ->where('basic_salary', '>', 0)
                ->first();
            if ($referenceEmployee) {
                $basicSalary = $referenceEmployee->basic_salary;
                $salaryCurrency = $referenceEmployee->basic_salary_currency ?? 'USD';
            }
        }

        // Check if employee already exists for this email (e.g. contract re-accepted)
        // Use withTrashed to also find soft-deleted records (unique constraint still blocks insert)
        $existingAdmin = ResortAdmin::withTrashed()
            ->where('email', $applicant->email)
            ->first();

        if ($existingAdmin && (int) $existingAdmin->resort_id !== (int) $contract->resort_id) {
            // Another resort's account: never delete, restore or re-password it from this resort's contract link.
            \Log::warning('Contract accept: applicant email belongs to another resort', ['contract_id' => $contract->id, 'resort_admin_id' => $existingAdmin->id]);
            throw new \DomainException(self::EMAIL_IN_USE);
        }
        if ($existingAdmin && !$existingAdmin->trashed()) {
            // A live login of this resort (HR, a manager, another staff member) already owns
            // this email: never re-password it or attach a new employee to it from a public
            // contract link (audit run-4). HR sorts it out by hand.
            \Log::warning('Contract accept: applicant email belongs to a live account of this resort', ['contract_id' => $contract->id, 'resort_admin_id' => $existingAdmin->id]);
            throw new \DomainException(self::EMAIL_IN_USE);
        }
        if ($existingAdmin) {
            $existingEmployee = Employee::withTrashed()->where('Admin_Parent_id', $existingAdmin->id)->first();
            if ($existingEmployee && !$existingEmployee->trashed()) {
                // Active employee already exists — refused (TA audit H9), never "accepted" with no new employee.
                throw new \DomainException(self::ALREADY_EMPLOYEE);
            }
            // If soft-deleted employee exists, remove it so we can create fresh
            if ($existingEmployee && $existingEmployee->trashed()) {
                $existingEmployee->forceDelete();
            }
        }

        // Generate password
        $plainPassword = Common::generateUniquePassword(8);

        // Create ResortAdmin record or reuse existing
        if ($existingAdmin) {
            $resortAdmin = $existingAdmin;
            // Restore if soft-deleted
            if ($resortAdmin->trashed()) {
                $resortAdmin->restore();
            }
            $resortAdmin->update(['password' => Hash::make($plainPassword), 'status' => 'Active', 'is_employee' => 1]);
            $resortAdmin->must_change_password = true;   // emailed in clear
            $resortAdmin->save();
        } else {
            $resortAdmin = ResortAdmin::create([
                'resort_id' => $contract->resort_id,
                'first_name' => $applicant->first_name,
                'last_name' => $applicant->last_name,
                'email' => $applicant->email,
                'personal_phone' => $applicant->mobile_number,
                'gender' => $applicant->gender,
                'password' => Hash::make($plainPassword),
                'address_line_1' => $applicant->address_line_one,
                'address_line_2' => $applicant->address_line_two,
                'city' => $applicant->city,
                'state' => $applicant->state,
                'country' => $countryName ?? $applicant->country,
                'type' => 'sub',
                'is_employee' => 1,
                'is_master_admin' => 0,
                'status' => 'Active',
            ]);
            $resortAdmin->must_change_password = true;   // emailed in clear
            $resortAdmin->save();
        }

        // Create Employee record (stores job info: department, position, dates)
        $employee = Employee::create([
            'Admin_Parent_id' => $resortAdmin->id,
            'resort_id' => $contract->resort_id,
            'Emp_id' => $empId,
            'applicant_id' => $applicant->id,   // audit M6 H12: the link convertApplicant matches on
            'title' => $applicant->gender == 'male' ? 'Mr.' : 'Ms.',
            'is_employee' => 1,
            'Dept_id' => $vacancy->dept_id ?? null,
            'Position_id' => $vacancy->position_id ?? null,
            'division_id' => $vacancy->division_id ?? null,
            'rank' => $vacancy->position_rank ?? null,
            'reporting_to' => $vacancy->reporting_to ?? null,
            'benefit_grid_level' => $vacancy->position_rank ?: null,   // Casual/Intern (rank 0) never reach a grid
            'nationality' => $countryName ?? $applicant->country,
            'dob' => $applicant->dob,
            'marital_status' => $applicant->marital_status,
            'passport_number' => $applicant->passport_no,
            // Rule 11 (audit M6 H12): HR sets the real joining date when activating.
            'joining_date' => null,
            'basic_salary' => $basicSalary,
            'basic_salary_currency' => $salaryCurrency,
            'present_address' => trim(($applicant->address_line_one ?? '') . ', ' . ($applicant->address_line_two ?? '') . ', ' . ($applicant->city ?? '') . ', ' . ($applicant->state ?? '') . ', ' . ($applicant->pin_code ?? '') . ', ' . ($countryName ?? ''), ', '),
            // Rule 11 (audit M6 H12): Onboarding (not paid, not counted) until HR activates.
            'status' => 'Onboarding',
            'created_by' => $contract->sent_by,
            'modified_by' => $contract->sent_by,
        ]);

        // Copy education records
        $educations = DB::table('education_applicant_form')
            ->where('applicant_form_id', $applicant->id)
            ->get();

        foreach ($educations as $edu) {
            DB::table('employees_education')->insert([
                'employee_id' => $employee->id,
                'education_level' => $edu->educational_level ?? null,
                'institution_name' => $edu->institute_name ?? null,
                'location' => trim(($edu->city_educational ?? '') . ', ' . ($edu->country_educational ?? ''), ', '),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Copy experience records
        $experiences = DB::table('work_experience_applicant_form')
            ->where('applicant_form_id', $applicant->id)
            ->get();

        foreach ($experiences as $exp) {
            DB::table('employees_experiance')->insert([
                'employee_id' => $employee->id,
                'job_title' => $exp->job_title ?? null,
                'company_name' => $exp->employer_name ?? null,
                'duration' => $exp->total_work_exp ?? null,
                'location' => trim(($exp->work_city ?? '') . ', ' . ($exp->work_country_name ?? ''), ', '),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Copy language records
        $languages = DB::table('applicant_languages')
            ->where('applicant_form_id', $applicant->id)
            ->get();

        foreach ($languages as $lang) {
            DB::table('employees_language')->insert([
                'employee_id' => $employee->id,
                'language' => $lang->language ?? null,
                'proficiency_level' => $lang->level ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Transfer budget data from vacant position to employee
        $budgetTransferred = false;
        if ($vacantBudget) {
            $allVacantConfigs = DB::table('resort_vacant_budget_cost_configurations')
                ->where('vacant_budget_cost_id', $vacantBudget->id)
                ->get();

            if ($allVacantConfigs->isNotEmpty()) {
                $budgetTransferred = true;
                // Copy all vacant budget configs to employee budget configs
                foreach ($allVacantConfigs as $config) {
                    DB::table('resort_employee_budget_cost_configurations')->insert([
                        'employee_id' => $employee->id,
                        'resort_budget_cost_id' => $config->resort_budget_cost_id,
                        'value' => $config->value,
                        'currency' => $config->currency ?? 'USD',
                        'hours' => $config->hours ?? 0,
                        'department_id' => $config->department_id,
                        'position_id' => $config->position_id,
                        'resort_id' => $config->resort_id,
                        'year' => $config->year,
                        'month' => $config->month,
                        'basic_salary' => $basicSalary,
                        'current_salary' => $vacantBudget->current_salary ?? 0,
                        'created_by' => $contract->sent_by,
                        'modified_by' => $contract->sent_by,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                // Create employee allowance records from current month's budget configs
                $currentMonthConfigs = $allVacantConfigs->where('month', Carbon::now()->month);
                foreach ($currentMonthConfigs as $config) {
                    DB::table('employees_allowance')->insert([
                        'employee_id' => $employee->id,
                        'allowance_id' => $config->resort_budget_cost_id,
                        'amount' => $config->value,
                        'amount_unit' => $config->currency ?? 'USD',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }

        // If no budget configs found, copy from existing employee in same position
        if (!$budgetTransferred && $referenceEmployee) {
            // Copy budget cost configurations
            $refConfigs = DB::table('resort_employee_budget_cost_configurations')
                ->where('employee_id', $referenceEmployee->id)
                ->where('year', Carbon::now()->year)
                ->get();

            foreach ($refConfigs as $config) {
                DB::table('resort_employee_budget_cost_configurations')->insert([
                    'employee_id' => $employee->id,
                    'resort_budget_cost_id' => $config->resort_budget_cost_id,
                    'value' => $config->value,
                    'currency' => $config->currency ?? 'USD',
                    'hours' => $config->hours ?? 0,
                    'department_id' => $config->department_id,
                    'position_id' => $config->position_id,
                    'resort_id' => $config->resort_id,
                    'year' => $config->year,
                    'month' => $config->month,
                    'basic_salary' => $basicSalary,
                    'current_salary' => $basicSalary,
                    'created_by' => $contract->sent_by,
                    'modified_by' => $contract->sent_by,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            // Copy allowances from reference employee
            $refAllowances = DB::table('employees_allowance')
                ->where('employee_id', $referenceEmployee->id)
                ->get();

            foreach ($refAllowances as $allowance) {
                DB::table('employees_allowance')->insert([
                    'employee_id' => $employee->id,
                    'allowance_id' => $allowance->allowance_id,
                    'amount' => $allowance->amount,
                    'amount_unit' => $allowance->amount_unit,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        // TA audit C2 (rule 4): the allocation's allowances replace any copied from the budget / a reference employee.
        $allocatedAllowances = $allocation && is_array($allocation->allowances) ? $allocation->allowances : [];
        if ($allocatedAllowances) {
            DB::table('employees_allowance')->where('employee_id', $employee->id)->delete();
            foreach ($allocatedAllowances as $al) {
                if (empty($al['resort_budget_cost_id']) || (float) ($al['value'] ?? 0) <= 0) {
                    continue;
                }
                DB::table('employees_allowance')->insert([
                    'employee_id' => $employee->id,
                    'allowance_id' => (int) $al['resort_budget_cost_id'],
                    'amount' => (float) $al['value'],
                    'amount_unit' => $salaryCurrency,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        // Send welcome email with credentials
        $this->sendWelcomeEmail($applicant, $resort, $plainPassword);

        return $employee;
    }

    /**
     * Run-5 P24, same rule as OfferLetterResponseController::staleResponse: once a newer offer or
     * contract was issued for this applicant, this link can no longer be accepted or rejected.
     */
    private function staleResponse($contract, $token)
    {
        $superseded = ApplicantOfferContract::where('applicant_id', $contract->applicant_id)
            ->where('resort_id', $contract->resort_id)->where('id', '>', $contract->id)->exists();
        return $superseded ? $this->noLongerValid($token) : null;
    }

    private function noLongerValid($token)
    {
        return redirect()->route('resort.contract.show', $token)
            ->with('error', 'This contract link is no longer valid. Please use the most recent email from HR.');
    }

    /** The candidate accepted but their email is a live login (any resort): HR has to sort it out by hand. */
    private function notifyHrEmailInUse($contract): void
    {
        try {
            $applicant = Applicant_form_data::find($contract->applicant_id);
            $name = trim(($applicant->first_name ?? '') . ' ' . ($applicant->last_name ?? '')) ?: 'A candidate';
            Common::notifyEmployees(
                $contract->resort_id,
                Common::getResortHrEmployeeIds($contract->resort_id),
                'Contract acceptance blocked',
                $name . ' tried to accept their contract, but their email is already used by an existing account, so no employee was created. Update the applicant\'s email and resend the contract.',
                'Talent Acquisition',
                $contract->id
            );
        } catch (\Throwable $e) {
            \Log::warning('Contract accept: HR email-in-use notice failed: ' . $e->getMessage());
        }
    }

    /** TA audit H9: the acceptance was refused (user limit / already an employee); nothing was saved. */
    private function notifyHrNotCreated($contract, string $why): void
    {
        try {
            $applicant = Applicant_form_data::find($contract->applicant_id);
            $name = trim(($applicant->first_name ?? '') . ' ' . ($applicant->last_name ?? '')) ?: 'A candidate';
            Common::notifyEmployees(
                $contract->resort_id,
                Common::getResortHrEmployeeIds($contract->resort_id),
                'Contract acceptance blocked',
                $name . ' tried to accept their contract, but ' . $why . ', so no employee was created. Sort this out and resend the contract.',
                'Talent Acquisition',
                $contract->id
            );
        } catch (\Throwable $e) {
            \Log::warning('Contract accept: HR not-created notice failed: ' . $e->getMessage());
        }
    }

    /** Verify-2 L8: the acceptance was refused because the vacancy is not (or no longer) an approved one with a position. */
    private function notifyHrNoPlacement($contract): void
    {
        try {
            $applicant = Applicant_form_data::find($contract->applicant_id);
            $name = trim(($applicant->first_name ?? '') . ' ' . ($applicant->last_name ?? '')) ?: 'A candidate';
            Common::notifyEmployees(
                $contract->resort_id,
                Common::getResortHrEmployeeIds($contract->resort_id),
                'Contract acceptance blocked',
                $name . ' tried to accept their contract, but the vacancy is not approved or has no position/department, so no employee was created. Fix the vacancy and resend the contract.',
                'Talent Acquisition',
                $contract->id
            );
        } catch (\Throwable $e) {
            \Log::warning('Contract accept: HR no-placement notice failed: ' . $e->getMessage());
        }
    }

    /** N18: the candidate's copy, keyed by the link token (the file itself is private). */
    public function download($token)
    {
        $contract = ApplicantOfferContract::where('token', $token)->where('type', 'contract')->first();
        abort_if(!$contract || !$contract->file_path, 404);
        if ($contract->isTokenExpired()) {
            return $this->expiredPage();
        }
        return $contract->downloadResponse();
    }

    private function expiredPage()
    {
        return response()->view('resorts.contract.show', ['error' => ApplicantOfferContract::EXPIRED_MESSAGE, 'contract' => null], 410);
    }

    private function sendContractEmail($contract)
    {
        try {
            $applicant = Applicant_form_data::find($contract->applicant_id);
            if (!$applicant || !$applicant->email) return;

            $resort = Resort::find($contract->resort_id);
            $candidateName = ucfirst($applicant->first_name) . ' ' . ucfirst($applicant->last_name);
            $resortName = $resort->resort_name ?? '';
            $downloadLink = route('resort.contract.download', $contract->token);

            $vacancy = Vacancies::join('resort_positions as t1', 't1.id', '=', 'vacancies.position')
                ->where('vacancies.id', $applicant->Parent_v_id ?? 0)
                ->value('t1.position_title');

            $subject = "Your Employment Contract - {$resortName}";
            $body = "
                <p>Dear {$candidateName},</p>
                <p>Thank you for accepting the contract. Please find your employment contract below.</p>
                <table style='width:100%;border-collapse:collapse;margin:16px 0;'>
                    <tr><td style='padding:8px;border:1px solid #ddd;font-weight:600;'>Position</td><td style='padding:8px;border:1px solid #ddd;'>" . ($vacancy ?? '-') . "</td></tr>
                    <tr><td style='padding:8px;border:1px solid #ddd;font-weight:600;'>Organization</td><td style='padding:8px;border:1px solid #ddd;'>{$resortName}</td></tr>
                </table>
                <p><a href='{$downloadLink}' target='_blank' style='display:inline-block;padding:12px 24px;background:#004552;color:#fff;text-decoration:none;border-radius:8px;font-weight:600;'>Download Contract</a></p>
                <p>&nbsp;</p>
                <p>Regards,</p>
                <p>HR Team</p>
                <p>{$resortName}</p>
            ";

            TaEmailSent::dispatch($applicant->email, $subject, ['mainbody' => $body], $contract->resort_id);
        } catch (\Exception $e) {
            \Log::warning("Failed to send contract email: " . $e->getMessage());
        }
    }

    private function sendWelcomeEmail($applicant, $resort, $password)
    {
        try {
            $subject = "Welcome to " . ($resort->resort_name ?? 'our organization') . " - Your Login Credentials";
            $loginUrl = route('resort.loginindex');
            $body = "
                <p>Dear " . ucfirst($applicant->first_name) . " " . ucfirst($applicant->last_name) . ",</p>
                <p>Congratulations! Your contract has been accepted and your employee account has been created.</p>
                <p>Here are your login credentials:</p>
                <table style='width:100%;border-collapse:collapse;margin:16px 0;'>
                    <tr><td style='padding:8px;border:1px solid #ddd;font-weight:600;'>Email</td><td style='padding:8px;border:1px solid #ddd;'>{$applicant->email}</td></tr>
                    <tr><td style='padding:8px;border:1px solid #ddd;font-weight:600;'>Password</td><td style='padding:8px;border:1px solid #ddd;'>{$password}</td></tr>
                    <tr><td style='padding:8px;border:1px solid #ddd;font-weight:600;'>Login URL</td><td style='padding:8px;border:1px solid #ddd;'><a href='{$loginUrl}'>{$loginUrl}</a></td></tr>
                </table>
                <p>Please change your password after your first login.</p>
                <p>Regards,<br>HR Team<br>" . ($resort->resort_name ?? '') . "</p>
            ";

            \App\Jobs\TaEmailSent::dispatch($applicant->email, $subject, ['mainbody' => $body], $resort->id);
        } catch (\Exception $e) {
            \Log::warning("Welcome email failed: " . $e->getMessage());
        }
    }
}
