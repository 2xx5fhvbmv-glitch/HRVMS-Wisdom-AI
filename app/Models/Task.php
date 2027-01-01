<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** F6 task module. assigned_to / created_by = employees.id. Written through App\Services\TaskService. */
class Task extends Model
{
    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];
    public const STATUSES = ['open', 'in_progress', 'done', 'cancelled'];
    public const OPEN = ['open', 'in_progress'];

    protected $fillable = ['resort_id', 'title', 'description', 'source_type', 'source_id', 'assigned_to', 'created_by',
        'due_at', 'priority', 'status', 'completed_at', 'proof_path', 'reminded_on', 'escalated_at'];

    protected $casts = ['due_at' => 'datetime', 'completed_at' => 'datetime', 'escalated_at' => 'datetime', 'reminded_on' => 'date'];

    public function comments()
    {
        return $this->hasMany(TaskComment::class)->orderBy('id');
    }

    public function assignee()
    {
        return $this->belongsTo(Employee::class, 'assigned_to');
    }

    public function creator()
    {
        return $this->belongsTo(Employee::class, 'created_by');
    }
}
