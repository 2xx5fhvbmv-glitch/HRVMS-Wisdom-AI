<?php

namespace App\Services\Payroll;

use App\Models\Payroll;
use App\Models\ResortSiteSettings;
use App\Services\Policy\PolicyResolver;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * People AI wave A: bank / statutory files from an approved or locked payroll run.
 *
 * ASSUMPTIONS (no official layout is in the repo): BML (Bank of Maldives bulk salary upload), MIRA EWT schedule and
 * MRPS (Maldives Retirement Pension Scheme) contribution file are built as plain tables whose columns come from the
 * policies payroll.export_columns_bml / _mira_ewt / _mrps (any order, any subset of FIELDS), so a resort can match its
 * bank's / the regulator's current template without a code change. Amounts are the figures saved on the run, in the
 * run's currency (the resort's display currency, as computePayroll stores them); *_mvr fields convert USD at
 * DollertoMVR. Employer pension = employee pension × employer ÷ employee rate policy (both 7 by default).
 */
class StatutoryExports
{
    public const FORMATS = [
        'bml' => ['label' => 'BML bank upload', 'policy' => 'payroll.export_columns_bml'],
        'mira_ewt' => ['label' => 'MIRA EWT schedule', 'policy' => 'payroll.export_columns_mira_ewt'],
        'mrps' => ['label' => 'MRPS pension contributions', 'policy' => 'payroll.export_columns_mrps'],
    ];

    /** Column key => header. */
    public const FIELDS = [
        'emp_id' => 'Employee ID', 'name' => 'Employee Name', 'nationality' => 'Nationality',
        'id_number' => 'ID / Passport No', 'tin' => 'TIN',
        'account_no' => 'Account Number', 'account_name' => 'Account Name', 'bank_name' => 'Bank', 'iban' => 'IBAN',
        'amount' => 'Amount', 'currency' => 'Currency', 'reference' => 'Reference', 'net_mvr' => 'Net Pay (MVR)',
        'gross' => 'Gross Pay', 'gross_mvr' => 'Gross Remuneration (MVR)', 'taxable_mvr' => 'Taxable Income (MVR)',
        'ewt' => 'EWT', 'ewt_mvr' => 'EWT Withheld (MVR)',
        'pensionable_mvr' => 'Pensionable Wage (MVR)', 'employee_pension_mvr' => 'Employee Contribution (MVR)',
        'employer_pension_mvr' => 'Employer Contribution (MVR)', 'total_pension_mvr' => 'Total Contribution (MVR)',
        'period' => 'Period',
    ];

    /** [headers, rows] for $format. Refuses a run that is not approved/locked. */
    public static function build(Payroll $payroll, string $format): array
    {
        if (!isset(self::FORMATS[$format])) {
            throw new InvalidArgumentException('Unknown export format.');
        }
        if (!in_array($payroll->status, ['approved', 'locked'], true)) {
            throw new InvalidArgumentException('Bank and statutory files are only available once the payroll is approved or locked.');
        }
        $rid = (int) $payroll->resort_id;
        $columns = array_values(array_filter((array) PolicyResolver::get(self::FORMATS[$format]['policy'], null, null, $rid),
            fn ($c) => isset(self::FIELDS[$c])));

        $settings = ResortSiteSettings::where('resort_id', $rid)->first();
        $unit = ($settings->currency ?? 'Dollar') === 'MVR' ? 'MVR' : 'USD';
        $rate = (float) ($settings->DollertoMVR ?? 0) ?: 15.42;
        $mvr = fn ($v) => round($unit === 'MVR' ? (float) $v : (float) $v * $rate, 2);
        $eeRate = (float) PolicyResolver::get('payroll.pension_employee_rate', null, null, $rid);
        $erRate = (float) PolicyResolver::get('payroll.pension_employer_rate', null, null, $rid);
        $end = Carbon::parse($payroll->end_date);

        $records = DB::table('payroll_reviews as pr')
            ->join('employees as e', 'e.id', '=', 'pr.employee_id')
            ->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->leftJoin('payroll_deductions as pd', fn ($j) => $j->on('pd.payroll_id', '=', 'pr.payroll_id')->on('pd.employee_id', '=', 'pr.employee_id'))
            ->leftJoin('employee_bank_details as b', 'b.employee_id', '=', 'e.id')
            ->where('pr.payroll_id', $payroll->id)->where('e.resort_id', $rid)
            ->when($format === 'bml', fn ($q) => $q->where('e.payment_mode', 'Bank'))
            ->when($format === 'mrps', fn ($q) => $q->where('pd.pension', '>', 0))
            ->orderBy('e.Emp_id')
            ->get(['e.id', 'e.Emp_id', 'e.nationality', 'e.nid', 'e.passport_number', 'e.tin', 'ra.first_name', 'ra.last_name',
                'b.account_no', 'b.account_holder_name', 'b.bank_name', 'b.IBAN', 'b.currency as account_currency',
                'pr.net_salary', 'pr.total_earnings', 'pr.earned_salary', 'pd.pension', 'pd.ewt'])
            ->unique('id'); // one row per employee even with several bank rows

        $rows = [];
        foreach ($records as $r) {
            $name = trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? ''));
            $pension = (float) ($r->pension ?? 0);
            $employer = $eeRate > 0 ? round($pension * $erRate / $eeRate, 2) : 0.0;
            $all = [
                'emp_id' => $r->Emp_id, 'name' => $name, 'nationality' => $r->nationality,
                'id_number' => $r->nid ?: $r->passport_number, 'tin' => $r->tin,
                'account_no' => $r->account_no, 'account_name' => $r->account_holder_name ?: $name, 'bank_name' => $r->bank_name, 'iban' => $r->IBAN,
                'amount' => round((float) $r->net_salary, 2), 'currency' => $unit,
                'reference' => 'Salary ' . $end->format('M Y'), 'net_mvr' => $mvr($r->net_salary),
                'gross' => round((float) $r->total_earnings, 2), 'gross_mvr' => $mvr($r->total_earnings),
                'taxable_mvr' => round(max($mvr($r->total_earnings) - $mvr($pension), 0), 2),
                'ewt' => round((float) ($r->ewt ?? 0), 2), 'ewt_mvr' => $mvr($r->ewt ?? 0),
                'pensionable_mvr' => $mvr($r->earned_salary), 'employee_pension_mvr' => $mvr($pension),
                'employer_pension_mvr' => $mvr($employer), 'total_pension_mvr' => $mvr($pension + $employer),
                'period' => $end->format('Y-m'),
            ];
            $rows[] = array_map(fn ($c) => $all[$c], $columns);
        }
        return [array_map(fn ($c) => self::FIELDS[$c], $columns), $rows];
    }

    /** Download response (csv default, xlsx on request) through maatwebsite/excel with formula escaping. */
    public static function download(Payroll $payroll, string $format, string $type = 'csv')
    {
        [$headers, $rows] = self::build($payroll, $format);
        $type = $type === 'xlsx' ? 'xlsx' : 'csv';
        $export = new class([$headers, ...$rows]) implements \Maatwebsite\Excel\Concerns\FromArray, \Maatwebsite\Excel\Concerns\WithCustomValueBinder {
            use \App\Exports\Concerns\EscapesFormulas;

            public function __construct(private array $data)
            {
            }

            public function array(): array
            {
                return $this->data;
            }
        };
        $export->prefixFormulas = $type === 'csv';
        $file = $format . '-' . Carbon::parse($payroll->end_date)->format('Y-m') . '-run' . $payroll->id . '.' . $type;
        return \Maatwebsite\Excel\Facades\Excel::download($export, $file,
            $type === 'xlsx' ? \Maatwebsite\Excel\Excel::XLSX : \Maatwebsite\Excel\Excel::CSV);
    }
}
