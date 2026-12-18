<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * People AI wave A (payroll / formulas). Every default keeps today's behaviour:
 * - formula policies (value_type 'formula', F2 FormulaEngine) are empty = the built-in calculation;
 * - payroll.ewt_brackets empty = the shared ewt_tax_brackets table (a resort may set its own list);
 * - leave.accrual_formulas empty = Common::prorateLeaveByJoiningDate as before.
 * The hard pre-run checks, anomaly threshold, statutory export columns and the final-settlement draft are new.
 */
return new class extends Migration
{
    private const DEFINITIONS = [
        ['payroll.ot_pay_formula', 'payroll', 'formula', null, 'Optional overtime pay formula per OT bucket. Variables: hourly_rate, hours, multiplier, basic, days_in_period, hours_per_day. Empty = hourly_rate × multiplier × hours'],
        ['payroll.pension_employee_formula', 'payroll', 'formula', null, 'Optional employee pension formula. Variables: earned, basic, rate (= payroll.pension_employee_rate). Empty = earned × rate ÷ 100'],
        ['payroll.ewt_brackets', 'payroll', 'json', null, 'Optional per-resort EWT brackets on monthly MVR taxable income: [{"min":0,"max":60000,"rate":0}, …] (max null = no upper limit). Empty = the shared EWT bracket table'],
        ['payroll.pre_run_hard_checks', 'payroll', 'bool', true, 'Refuse to send a payroll for approval while any employee has zero/negative net pay, is paid by bank with no account number, or has unresolved attendance (pending overtime, open check-ins) in the period'],
        ['payroll.anomaly_threshold_pct', 'payroll', 'number', 25, 'Flag an employee on the payroll review when net pay differs from their average over the previous approved runs by more than this %'],
        ['payroll.anomaly_baseline_runs', 'payroll', 'number', 3, 'How many previous approved/locked runs make the net-pay baseline'],
        ['payroll.export_columns_bml', 'payroll', 'json', ['account_no', 'account_name', 'amount', 'currency', 'reference'], 'Columns of the BML bank upload file, in order (see StatutoryExports::FIELDS)'],
        ['payroll.export_columns_mira_ewt', 'payroll', 'json', ['tin', 'name', 'id_number', 'gross_mvr', 'taxable_mvr', 'ewt_mvr', 'period'], 'Columns of the MIRA EWT schedule file, in order (see StatutoryExports::FIELDS)'],
        ['payroll.export_columns_mrps', 'payroll', 'json', ['id_number', 'name', 'pensionable_mvr', 'employee_pension_mvr', 'employer_pension_mvr', 'total_pension_mvr', 'period'], 'Columns of the MRPS pension contribution file, in order (see StatutoryExports::FIELDS)'],
        ['payroll.final_settlement_auto_draft', 'payroll', 'bool', true, 'Create a draft final settlement (and tell HR) when HR marks an exit clearance complete'],
        ['leave.accrual_formulas', 'leave', 'json', null, 'Optional accrual formula per leave category: {"<leave category id>": "<formula>"}. Variables: allocated_days, months_worked, months_this_year, days_worked, service_years. Empty = the built-in accrual'],
    ];

    public function up(): void
    {
        $now = now();
        DB::table('policy_definitions')->insertOrIgnore(array_map(fn ($d) => [
            'key' => $d[0], 'module' => $d[1], 'value_type' => $d[2], 'default_value' => json_encode($d[3]),
            'description' => $d[4], 'created_at' => $now, 'updated_at' => $now,
        ], self::DEFINITIONS));
    }

    public function down(): void
    {
        DB::table('policy_definitions')->whereIn('key', array_column(self::DEFINITIONS, 0))->delete();
    }
};
