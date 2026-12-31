<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Auth;
use Carbon\Carbon;
use App\Helpers\Common;
class AuditLogs extends Model
{
    use HasFactory;

    public $table='audit_logs';
    public $fillable = ['resort_id','file_id','TypeofAction','file_path','file_name','created_by','modified_by'];


    public static function boot(){
        parent::boot();

        // FM H1 (rule 5): keep the file's name on the row itself, so the log still says what was deleted after the
        // file row is gone (file_id becomes NULL then).
        self::creating(function ($model) {
            static $hasColumn = null;
            $hasColumn ??= \Illuminate\Support\Facades\Schema::hasColumn('audit_logs', 'file_name');
            if ($hasColumn && empty($model->file_name) && $model->file_id) {
                $model->file_name = ChildFileManagement::where('id', $model->file_id)->value('File_Name');
            }
        });

        self::saving(function ($model) {
            // if (!$model->exists) {
            //     $model->created_by = Auth::guard('resort-admin')->user()->id;
            // }

            // if(Auth::guard('resort-admin')->check()) {
            //     $model->modified_by = Auth::guard('resort-admin')->user()->id;
            // }

            $user = Auth::guard('api')->user() ?? Auth::guard('resort-admin')->user();

            if ($user) {
                if (!$model->exists) {
                    $model->created_by = $user->id;
                }
                $model->modified_by = $user->id;
            }

        });
    }

}
