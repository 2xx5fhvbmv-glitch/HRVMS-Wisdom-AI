<?php

namespace App\Services\Policy;

use App\Models\Employee;
use App\Models\PolicyValue;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Wave D policy admin (Settings › Policies & Rules): list / add / remove a resort's policy_values per scope with
 * effective dates, validated against the definition's type (FormulaEngine for formulas), and the lineage of every
 * resolved value for one employee. Each change is versioned (a new row; the resolver picks the highest version)
 * and written to policy_tool_audits.
 */
class PolicyAdmin
{
    public const SCOPES = ['tenant', 'site', 'division', 'department', 'rank', 'employment_type', 'residency', 'employee'];

    public static function definitions()
    {
        return DB::table('policy_definitions')->orderBy('module')->orderBy('key')->get(['key', 'module', 'value_type', 'default_value', 'description']);
    }

    public static function values(int $resortId, ?string $key = null)
    {
        return DB::table('policy_values')->where('resort_id', $resortId)->when($key, fn ($q) => $q->where('policy_key', $key))
            ->orderBy('policy_key')->orderBy('scope_type')->orderByDesc('version')->get();
    }

    /**
     * Turn admin input into the stored value for $key, or throw ValidationException. $raw may be the typed value or,
     * for json, a JSON string.
     */
    public static function normalise(string $key, $raw)
    {
        $def = DB::table('policy_definitions')->where('key', $key)->first();
        if (!$def) {
            throw ValidationException::withMessages(['policy_key' => "Unknown policy [{$key}]."]);
        }
        $fail = fn (string $m) => throw ValidationException::withMessages(['value' => $m]);
        $value = match ($def->value_type) {
            'number'  => ($raw === null || $raw === '') ? null : (is_numeric($raw) ? $raw + 0 : $fail('Enter a number.')),
            'bool'    => filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $fail('Choose yes or no.'),
            'string'  => is_scalar($raw) ? mb_substr(trim((string) $raw), 0, 500) : $fail('Enter text.'),
            'formula' => ($raw === null || trim((string) $raw) === '') ? null : (is_string($raw) ? trim($raw) : $fail('Enter a formula.')),
            'json'    => is_array($raw) ? $raw : self::decodeJson($raw, $fail),
            default   => $raw,
        };
        try {
            FormulaEngine::assertValidPolicyValue($key, $value);
        } catch (\InvalidArgumentException $e) {
            $fail($e->getMessage());
        }
        return $value;
    }

    /** 'Y-m-d' or null; anything else is a 422, never a 500 from the database. */
    public static function date($raw, string $field): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $d = is_string($raw) ? \DateTime::createFromFormat('!Y-m-d', $raw) : false;
        if (!$d || $d->format('Y-m-d') !== $raw) {
            throw ValidationException::withMessages([$field => 'Use a date like 2027-01-31.']);
        }
        return $raw;
    }

    private static function decodeJson($raw, callable $fail)
    {
        if ($raw === null || $raw === '' || $raw === 'null') {
            return null;
        }
        $d = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($d) ? $d : $fail('Enter valid JSON (a list or an object).');
    }

    /** null when the scope id is valid for this resort, else the message. */
    public static function scopeError(int $resortId, string $scope, $scopeId): ?string
    {
        if (!in_array($scope, self::SCOPES, true)) {
            return 'Unknown scope.';
        }
        if ($scope === 'tenant') {
            return null;
        }
        if ($scopeId === null || $scopeId === '') {
            return 'Choose who this applies to.';
        }
        $ok = match ($scope) {
            'department' => DB::table('resort_departments')->where('resort_id', $resortId)->where('id', $scopeId)->exists(),
            'division'   => DB::table('resort_divisions')->where('resort_id', $resortId)->where('id', $scopeId)->exists(),
            'employee'   => Employee::where('resort_id', $resortId)->whereKey($scopeId)->exists(),
            'rank'       => array_key_exists((string) $scopeId, (array) config('settings.Position_Rank')),
            'residency'  => in_array($scopeId, ['local', 'expat'], true),
            'employment_type' => Employee::where('resort_id', $resortId)->where('employment_type', $scopeId)->exists(),
            'site'       => true,   // ponytail: no sites table yet; resolver applies site rows once employees.site_id exists
        };
        return $ok ? null : 'That ' . str_replace('_', ' ', $scope) . ' is not part of this organization.';
    }

    /** Validate and store one override as a new version. Returns the new row id. */
    public static function save(int $resortId, array $in): int
    {
        $key = (string) ($in['policy_key'] ?? '');
        $value = self::normalise($key, $in['value'] ?? null);
        $scope = (string) ($in['scope_type'] ?? 'tenant');
        $scopeId = $scope === 'tenant' ? null : (string) ($in['scope_id'] ?? '');
        if ($err = self::scopeError($resortId, $scope, $scopeId)) {
            throw ValidationException::withMessages(['scope_id' => $err]);
        }
        $from = self::date($in['effective_from'] ?? null, 'effective_from');
        $to = self::date($in['effective_to'] ?? null, 'effective_to');
        if ($from && $to && $to < $from) {
            throw ValidationException::withMessages(['effective_to' => 'The end date is before the start date.']);
        }
        $version = 1 + (int) DB::table('policy_values')->where('resort_id', $resortId)->where('policy_key', $key)
            ->where('scope_type', $scope)->where(fn ($q) => $scopeId === null ? $q->whereNull('scope_id') : $q->where('scope_id', $scopeId))
            ->max('version');
        $row = PolicyValue::create(['resort_id' => $resortId, 'policy_key' => $key, 'scope_type' => $scope, 'scope_id' => $scopeId,
            'value' => $value, 'effective_from' => $from, 'effective_to' => $to, 'version' => $version, 'created_by' => self::actor()[1]]);
        PolicyResolver::flush();
        self::audit($resortId, 'policy_value', $row->id, 'create', null, $row->only(['policy_key', 'scope_type', 'scope_id', 'value', 'effective_from', 'effective_to', 'version']));
        return $row->id;
    }

    public static function delete(int $resortId, int $id): void
    {
        $row = DB::table('policy_values')->where('resort_id', $resortId)->where('id', $id)->first();
        abort_unless($row, 404, 'Policy value not found.');
        DB::table('policy_values')->where('id', $id)->delete();
        PolicyResolver::flush();
        self::audit($resortId, 'policy_value', $id, 'delete', (array) $row, null);
    }

    /** For each policy: the resolved value for $employee today and every layer it came through. */
    public static function lineage(Employee $employee, $date = null): array
    {
        $out = [];
        foreach (self::definitions() as $d) {
            $layers = PolicyResolver::lineage($d->key, $employee, $date);
            $winner = end($layers);
            $out[] = ['key' => $d->key, 'module' => $d->module, 'value' => $winner['value'], 'source' => $winner['scope_type'],
                'source_id' => $winner['scope_id'], 'layers' => $layers];
        }
        return $out;
    }

    /** HR head (EXCOM / HOD of an HR department) or the resort's super / master admin: may change policies and rules. */
    public static function isHrHead($resortAdmin): bool
    {
        if (!$resortAdmin) {
            return false;
        }
        if (($resortAdmin->type ?? null) === 'super' || ($resortAdmin->is_master_admin ?? 0)) {
            return true;
        }
        $emp = $resortAdmin->GetEmployee ?? null;
        return $emp && in_array((int) $emp->rank, [1, 2], true) && \App\Helpers\Common::isHRDepartment($emp->Dept_id ?? null, $emp->resort_id);
    }

    /** [actor_type, actor_id] of whoever is acting now. */
    public static function actor(): array
    {
        if ($u = Auth::guard('admin')->user()) {
            return ['admin', $u->id];
        }
        if ($u = Auth::guard('resort-admin')->user() ?? Auth::guard('api')->user()) {
            return ['resort_admin', $u->id];
        }
        return ['system', null];
    }

    public static function audit(int $resortId, string $entity, $entityId, string $action, $before, $after): void
    {
        [$type, $id] = self::actor();
        DB::table('policy_tool_audits')->insert(['resort_id' => $resortId, 'actor_type' => $type, 'actor_id' => $id, 'entity' => $entity,
            'entity_id' => $entityId === null ? null : (string) $entityId, 'action' => $action,
            'before' => $before === null ? null : json_encode($before), 'after' => $after === null ? null : json_encode($after),
            'created_at' => now()]);
    }
}
