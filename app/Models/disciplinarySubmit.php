<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Auth;
use Carbon\Carbon;
use App\Helpers\Common;
class disciplinarySubmit extends Model
{
    use HasFactory;
    public $table="disciplinary_submits";
    public $fillable = [
                            'resort_id',
                            'Disciplinary_id',
                            'Employee_id',
                            'Committee_id',
                            'Category_id',
                            'SubCategory_id',
                            'Offence_id',
                            'Action_id',
                            'Severity_id',
                            'Expiry_date',
                            'Incident_description',
                            'Acknowledgment_description',
                            'witness_id',
                            'Attachements',
                            'upload_signed_document',
                            'Request_For_Statement',
                            'select_witness',
                            'status',
                            'Priority',
                            'Assigned',
                            'created_by',
                            'modified_by',
                            'SendtoHr',
                            'approval_status',
                            'hr_confirmed_by',
                            'hr_confirmed_at'
                        ];

    // The approval trail stays server-side (the accused reads their own case as JSON in the app).
    protected $hidden = ['approval_status', 'hr_confirmed_by', 'hr_confirmed_at', 'approval_decided_by', 'approval_decided_at', 'approval_reason', 'due_reminded_at'];
    
    public static function boot()
    {
        parent::boot();
        // N4 (rule 7): a case that is not approved does not exist for anyone — dashboards, app, calendar, reports, WAI,
        // promotion checks. Only the approval steps lift this (App\Services\DisciplinaryApproval, the case list and page).
        // Raw DB::table('disciplinary_submits') reads must add approval_status = 'approved' themselves.
        static::addGlobalScope('approved', fn ($q) => $q->where('disciplinary_submits.approval_status', 'approved'));
        self::saving(function ($model) {
            if (!$model->exists) 
            {
                $model->created_by = Auth::guard('resort-admin')->user()->id;
            }
            if(Auth::guard('resort-admin')->check()) 
            {
                $model->modified_by = Auth::guard('resort-admin')->user()->id;
            }
        });
    }

 

    public function category()
    {
        return $this->belongsTo(DisciplinaryCategoriesModel::class, 'Category_id', 'id');
    }
    public function offence()
    {
        return $this->belongsTo(OffensesModel::class, 'Offence_id', 'id');
    }

    public function action()
    {
        return $this->belongsTo(ActionStore::class, 'Action_id', 'id');
    }
    public function GetEmployee()
    {
        return $this->belongsTo(Employee::class, 'Employee_id', 'id');
    }

}
