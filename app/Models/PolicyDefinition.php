<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A configurable business rule and its default value (global, no resort_id). Read through PolicyResolver. */
class PolicyDefinition extends Model
{
    protected $fillable = ['key', 'module', 'value_type', 'default_value', 'description'];

    protected $casts = ['default_value' => 'json'];
}
