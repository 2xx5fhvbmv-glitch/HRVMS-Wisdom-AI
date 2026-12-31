<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PaymentRequestChild extends Model
{
    use HasFactory;

    protected $table = 'payment_request_children';
    protected $fillable = [
                            'Requested_Id',
                            'Employee_id',
                            'WorkPermitDate',
                            'WorkPermitAmt',
                            'WorkPermitMonths',
                            'WorkPermitIds',
                            'QuotaslotDate',
                            'QuotaslotAmt',
                            'QuotaslotMonths',
                            'QuotaslotIds',
                            'InsuranceDate',
                            'InsurancePrimume',
                            'MedicalReportDate',
                            'MedicalReportFees',
                            'VisaDate',
                            'VisaAmt',
                            'LastVisaDate','LastMedicalReportDate','LastInsuranceDate','LastQuotaslotDate','LastWorkPermitDate',
                            'WorkPermitShow',
                            'QuotaslotShow',
                            'InsuranceShow',
                            'MedicalReportShow',
                            'VisaShow',

                            'WorkPermitStep',
                            'QuotaslotStep',
                            'InsuranceStep',
                            'MedicalReportStep',
                            'VisaStep',
                            'ChildStatus',
                            'OngoingSteps',
                            'OverallSteps'
                        ];

    public function RequestedEmployees()
    {
        return $this->belongsTo(Employee::class, 'Employee_id', 'id');
    }

    /**
     * Record one fee type of this child as paid (Visa audit H4). A fee type counts
     * once however often it is pressed; the child completes when no requested fee
     * type is still open; the request is Approved once every child is complete.
     * Nothing changes unless the request is still Pending (a rejected request
     * cannot be paid). Returns false when the request is not Pending.
     */
    public function markStepDone(string $showField, string $stepField): bool
    {
        $request = PaymentRequest::find($this->Requested_Id);
        if (!$request || $request->Status !== 'Pending') {
            return false;
        }
        $this->{$showField} = 'No';
        $this->{$stepField} = 'Yes';
        $steps = ['WorkPermitStep', 'QuotaslotStep', 'InsuranceStep', 'MedicalReportStep', 'VisaStep'];
        $this->OngoingSteps = collect($steps)->filter(fn ($f) => ($this->{$f} ?? '') === 'Yes')->count();
        $open = collect(['WorkPermitShow', 'QuotaslotShow', 'InsuranceShow', 'MedicalReportShow', 'VisaShow'])
            ->contains(fn ($f) => strtolower((string) $this->{$f}) === 'yes');
        if (!$open) {
            $this->ChildStatus = 'Complete';
        }
        $this->save();

        $hasIncomplete = self::where('Requested_Id', $this->Requested_Id)
            ->where(fn ($q) => $q->whereNull('ChildStatus')->orWhere('ChildStatus', '!=', 'Complete'))
            ->exists();
        if (!$hasIncomplete) {
            $request->update(['Status' => 'Approved']);
        }
        return true;
    }
}
