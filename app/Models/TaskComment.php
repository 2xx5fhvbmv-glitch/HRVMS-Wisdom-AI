<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TaskComment extends Model
{
    protected $fillable = ['task_id', 'employee_id', 'body'];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
