<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Auth;
use Carbon\Carbon;
use App\Helpers\Common;
class GrivanceSubmissionModel extends Model
{
    use HasFactory, SoftDeletes;   // audit run-3 M3: a deleted case is kept (deleted_at), not wiped
    protected $table="grivance_submission_models";

    protected $fillable = [
                            'Gm_Resoan',
                            'resort_id',
                            'Grivance_id',
                            'Grivance_Cat_id',
                            'Grivance_Sub_cat',
                            'Employee_id',
                            'status',
                            'date',
                            'Grivance_description',
                            'Grivance_date_time',
                            'location',
                            'witness_id',
                            'Grivance_Eexplination_description',
                            'Grivance_Submission_Type',
                            'grievance_informally',
                            'Attachements',
                            'Priority',
                            'Assigned',
                            'Committee_id',
                            'created_by',
                            'modified_by',
                            'outcome_type',
                            'action_taken',
                            'Request_Identity_Disclosure',
                            'Identity_Disclosure_Requested_By',
                            'Identity_Disclosed_To',
                            'Gm_Decision',
                            'Rejection_reason',
                            'RequestforStatment',
                            'resolved_signature_img',
                            'resolved_signature_name',
                            'resolved_signed_at',
                        ];

        protected $casts = [
            'Identity_Disclosed_To' => 'array',
        ];
                
        public static function boot(){
            parent::boot();

            // N3: the due date follows the priority Settings gives the category + subcategory; nothing ever stored it,
            // so every case stayed on the column default (Medium).
            self::creating(function ($model) {
                $model->Priority ??= GrievanceCategoryAndSubcatModel::where('resort_id', $model->resort_id)
                    ->where('Grievance_Cat_id', $model->Grivance_Cat_id)->where('Gri_Sub_cat_id', $model->Grivance_Sub_cat)
                    ->value('Priority_Level') ?: 'Medium';
            });

            self::saving(function ($model) {
                
                $user = Auth::guard('api')->user() ?? Auth::guard('resort-admin')->user();

                // N6: an anonymous case never records who filed it.
                if ($user && $model->Grivance_Submission_Type !== 'No') {
                    if (!$model->exists) {
                        $model->created_by = $user->id;
                        $model->modified_by = $user->id;
                    }
                }

            });
        }
        public function category()
        {
            return $this->belongsTo(GrievanceCategory::class, 'Grivance_Cat_id', 'id');
        }
        public function GetEmployee()
        {
            return $this->belongsTo(Employee::class, 'Employee_id', 'id');
        }


         public function CategoryWiseGrivane()
        {
            return $this->belongsTo(GrievanceCategory::class, 'Grivance_Cat_id', 'id');
        }
       
}
