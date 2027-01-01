<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Auth;
use Carbon\Carbon;
use App\Models\Admin;
use App\Helpers\Common;
class FilemangementSystem extends Model
{
    use HasFactory;

    protected $table = 'filemangement_systems';

    /** Subfolders every employee's categorized root folder gets on create (Employee::created), same names as Common::CreateFirstTimeEmployeeFolders. */
    public const STANDARD_EMPLOYEE_SUBFOLDERS = [
        'Contract_Signed', 'Benefit_Grid_Received', 'Job_Description_Received', 'Work_Permit', 'Flight_Ticket_Received',
        'Profile', 'Signature', 'LeaveAttachments', 'MaintanceRequest', 'IncidentAttatchements', 'GrivanceAttachments',
        'DisciplinaryAttachments', 'HousekeepingImages', 'employeeSelfie', 'ResignationAttachments', 'RequestAttachments',
        'clinicMedicalCertificateAttachments', 'clinicTreatmentAttachment', 'clinicAttachments', 'EmployeesDocument',
        'EmployeesChatAttachments',
    ];
    
    protected $fillable = [
        'resort_id',
        'Folder_unique_id',
        'UnderON',
        'Folder_Name',
        'Folder_Type',
        'is_system_generated',
        'created_by',
        'modified_by',
    ];

    public static function boot(){
        parent::boot();

        // Wisdom AI's policy index follows a "Company Policies" folder being renamed, moved or deleted (W2-7).
        self::updated(fn ($model) => \App\Services\Wisdom\PolicyLibrary::folderChanged($model));
        self::deleted(fn ($model) => \App\Services\Wisdom\PolicyLibrary::folderChanged($model));

        self::saving(function ($model) {
            // Mobile API requests authenticate via the 'api' guard, not
            // 'resort-admin' — calling ->user()->id here unguarded threw
            // "Attempt to read property 'id' on null" for any upload flow
            // that creates a folder row from the mobile app (e.g. the
            // auto-created sub-folder in AWSEmployeeFileUpload).
            $user = Auth::guard('api')->user() ?? Auth::guard('resort-admin')->user();

            if ($user) {
                if (!$model->exists) {
                    $model->created_by = $user->id;
                }
                $model->modified_by = $user->id;
            }
        });
    }

    /**
     * Files directly stored under this folder. Enables withCount('children')
     * and withSum('children', 'File_Size') so listing pages can avoid N+1.
     */
    public function children()
    {
        return $this->hasMany(ChildFileManagement::class, 'Parent_File_ID', 'id');
    }
}
