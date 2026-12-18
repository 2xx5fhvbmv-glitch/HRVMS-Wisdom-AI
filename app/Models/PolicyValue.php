<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A resort's override of a policy at one scope (tenant … employee), effective-dated and versioned. Read through PolicyResolver. */
class PolicyValue extends Model
{
    protected $fillable = ['resort_id', 'policy_key', 'scope_type', 'scope_id', 'value', 'effective_from', 'effective_to', 'version', 'created_by'];

    protected $casts = ['value' => 'json', 'effective_from' => 'date', 'effective_to' => 'date', 'version' => 'integer'];

    protected static function booted(): void
    {
        // F2: a formula policy never stores a formula the engine would refuse (throws InvalidArgumentException).
        static::saving(fn (self $v) => \App\Services\Policy\FormulaEngine::assertValidPolicyValue((string) $v->policy_key, $v->value));
    }
}
