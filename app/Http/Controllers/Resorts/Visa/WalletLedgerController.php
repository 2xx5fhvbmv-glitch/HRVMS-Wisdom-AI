<?php

namespace App\Http\Controllers\Resorts\Visa;

use App\Helpers\Common;
use App\Http\Controllers\Controller;
use App\Services\Policy\PolicyResolver;
use App\Services\Visa\DepositWallets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * W3 review screens (read-only, behind visa.wallet_ledger_enabled) and Visa > Fee configuration.
 * HR / Finance read and write; GM reads only (Common::canAccessVisa), the save route carries visa.write.
 */
class WalletLedgerController extends Controller
{
    public const FEES = ['VISA FEE' => 'Visa fee', 'WORK PERMIT FEE' => 'Work Permit fee (monthly)', 'QUOTA SLOT DEPOSIT' => 'Quota slot (yearly)',
                         'WORK VISA MEDICAL TEST FEE' => 'Work Permit medical test', 'MEDICAL INSURANCE - INTERNATIONAL' => 'Expat insurance'];

    private function resortId(): int
    {
        abort_unless(Common::canAccessVisa(), 403, 'HR / Finance / GM access only.');
        return (int) auth()->guard('resort-admin')->user()->resort_id;
    }

    public function ledger()
    {
        $resortId = $this->resortId();
        $page_title = 'Deposit wallets & fee ledger';
        if (!DepositWallets::enabled($resortId)) {
            return view('resorts.Visa.wallet_ledger', ['page_title' => $page_title, 'enabled' => false]);
        }
        $names = fn ($q) => $q->leftJoin('employees as e', 'e.id', '=', 'x.employee_id')->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->addSelect(DB::raw("TRIM(CONCAT(COALESCE(ra.first_name,''),' ',COALESCE(ra.last_name,''))) as employee_name"), 'e.Emp_id');

        $movements = $names(DB::table('visa_deposit_movements as x')->where('x.resort_id', $resortId)->select('x.*'))->orderByDesc('x.id')->limit(200)->get();
        $entries = $names(DB::table('visa_liability_entries as x')->where('x.resort_id', $resortId)->select('x.*'))
            ->orderByRaw('x.total - x.paid > 0 DESC')->orderBy('x.due_date')->limit(500)->get();

        $awaiting = DepositWallets::awaitingDeposit($resortId);
        $awaitingPeople = DB::table('employees as e')->leftJoin('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')
            ->where('e.resort_id', $resortId)->whereIn('e.id', array_keys($awaiting) ?: [0])
            ->get(['e.id', 'e.Emp_id', DB::raw("TRIM(CONCAT(COALESCE(ra.first_name,''),' ',COALESCE(ra.last_name,''))) as employee_name")])
            ->map(fn ($r) => (object) ((array) $r + ['reserved' => $awaiting[$r->id] ?? 0]));

        return view('resorts.Visa.wallet_ledger', [
            'page_title' => $page_title, 'enabled' => true,
            'balances' => DepositWallets::balances($resortId), 'summary' => DepositWallets::ledgerSummary($resortId),
            'movements' => $movements, 'entries' => $entries, 'awaiting' => $awaitingPeople, 'canEdit' => Common::canWriteVisa(),
        ]);
    }

    /** Client CR 3: HR / Finance confirm an employee's deposit payment — Reserved -> Deposited. */
    public function confirmDeposit(Request $request)
    {
        $resortId = $this->resortId();
        abort_unless(Common::canWriteVisa(), 403, 'HR / Finance access only.');
        $employeeId = (int) $request->input('employee_id');
        abort_unless(DB::table('employees')->where('resort_id', $resortId)->where('id', $employeeId)->exists(), 404);
        $moved = DepositWallets::confirmDeposit($resortId, $employeeId, null, (int) auth()->guard('resort-admin')->user()->id);
        return response()->json(['success' => $moved, 'message' => $moved ? 'Deposit payment confirmed — moved to Deposited.'
            : 'Nothing to move: no reserved deposit for this employee, or it was already confirmed.']);
    }

    public function feeConfig()
    {
        $resortId = $this->resortId();
        return view('resorts.Visa.fee_config', [
            'page_title' => 'Fee configuration',
            'fees' => self::FEES,
            'effective' => Common::VisaRenewalCost($resortId),
            'overrides' => Common::visaFeeOverrides($resortId),
            'canEdit' => Common::canWriteVisa(),
        ]);
    }

    /** One tenant-scope policy_values row (visa.fee_overrides); an empty amount drops that fee's override. */
    public function feeConfigStore(Request $request)
    {
        abort_unless(Common::canWriteVisa(), 403, 'HR / Finance access only.');
        $resortId = $this->resortId();
        $request->validate([
            'fees' => 'required|array',
            'fees.*.amount' => 'nullable|numeric|min:0|max:10000000',
            'fees.*.unit' => 'nullable|in:MVR,$',
        ]);
        $overrides = [];
        foreach (self::FEES as $key => $label) {
            $fee = $request->input('fees')[$key] ?? null;
            if (is_array($fee) && ($fee['amount'] ?? '') !== '' && $fee['amount'] !== null) {
                $overrides[$key] = ['amount' => round((float) $fee['amount'], 2), 'unit' => ($fee['unit'] ?? 'MVR') === '$' ? '$' : 'MVR'];
            }
        }

        $row = ['resort_id' => $resortId, 'policy_key' => 'visa.fee_overrides', 'scope_type' => 'tenant', 'scope_id' => null];
        $existing = DB::table('policy_values')->where($row)->orderByDesc('version')->first();
        if ($existing) {
            DB::table('policy_values')->where('id', $existing->id)->update(['value' => json_encode((object) $overrides), 'updated_at' => now()]);
        } else {
            DB::table('policy_values')->insert($row + ['value' => json_encode((object) $overrides), 'version' => 1,
                'created_by' => auth()->guard('resort-admin')->id(), 'created_at' => now(), 'updated_at' => now()]);
        }
        PolicyResolver::flush();

        return response()->json(['success' => true, 'msg' => 'Visa fees saved.', 'effective' => Common::VisaRenewalCost($resortId)]);
    }
}
