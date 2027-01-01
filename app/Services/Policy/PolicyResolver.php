<?php

namespace App\Services\Policy;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Resolves a policy (policy_definitions) for a resort / employee on a date. Layers, lowest to highest:
 * definition default < tenant < site < division < department < rank < employment_type < residency < employee.
 * Inside one scope, of the rows effective on the date, the highest version wins, then the latest effective_from.
 */
class PolicyResolver
{
    public const SCOPES = ['tenant', 'site', 'division', 'department', 'rank', 'employment_type', 'residency', 'employee'];

    private static ?array $definitions = null;
    private static array $values = [];
    private static ?bool $hasResidencyColumn = null;

    public static function get(string $key, $employee = null, $date = null, ?int $resortId = null)
    {
        $layers = self::lineage($key, $employee, $date, $resortId);
        return end($layers)['value'];
    }

    public static function lineage(string $key, $employee = null, $date = null, ?int $resortId = null): array
    {
        $definitions = self::definitions();
        if (!array_key_exists($key, $definitions)) {
            throw new InvalidArgumentException("Unknown policy key [{$key}].");
        }
        $layers = [['scope_type' => 'default', 'scope_id' => null, 'value' => $definitions[$key], 'version' => null, 'effective_from' => null]];

        $resortId ??= isset($employee->resort_id) ? (int) $employee->resort_id : null;
        if (!$resortId) {
            return $layers;
        }
        $day = $date ? Carbon::parse($date)->toDateString() : Carbon::today()->toDateString();
        $scopeIds = self::scopeIds($employee, $day, $resortId);

        $rows = self::values($resortId, $key);
        foreach (self::SCOPES as $scope) {
            if (!array_key_exists($scope, $scopeIds)) {
                continue;
            }
            $best = null;
            foreach ($rows as $row) {
                if ($row->scope_type !== $scope
                    || ($scope !== 'tenant' && (string) $row->scope_id !== (string) $scopeIds[$scope])
                    || ($row->effective_from && $row->effective_from > $day)
                    || ($row->effective_to && $row->effective_to < $day)) {
                    continue;
                }
                if (!$best || $row->version > $best->version
                    || ($row->version == $best->version && (string) $row->effective_from > (string) $best->effective_from)) {
                    $best = $row;
                }
            }
            if ($best) {
                $layers[] = ['scope_type' => $scope, 'scope_id' => $best->scope_id, 'value' => json_decode($best->value, true),
                    'version' => (int) $best->version, 'effective_from' => $best->effective_from];
            }
        }
        return $layers;
    }

    public static function flush(): void
    {
        self::$definitions = null;
        self::$values = [];
        self::$hasResidencyColumn = null;
    }

    /** Which scope ids apply: tenant always; the rest only with an employee. Site waits for employees.site_id. */
    private static function scopeIds($employee, string $day, int $resortId): array
    {
        $ids = ['tenant' => null];
        if (!$employee) {
            return $ids;
        }
        $put = function (string $scope, $value) use (&$ids) {
            if ($value !== null && $value !== '') {
                $ids[$scope] = (string) $value;
            }
        };
        $put('division', $employee->division_id ?? null);
        $put('department', $employee->Dept_id ?? null);
        $put('rank', $employee->rank ?? null);
        $put('employment_type', $employee->employment_type ?? null);   // Full-Time / Casual / Internship ...
        $put('residency', self::residency($employee, $day, $resortId));
        $put('employee', $employee->id ?? null);
        return $ids;
    }

    private static function residency($employee, string $day, int $resortId): ?string
    {
        self::$hasResidencyColumn ??= Schema::hasColumn('employees', 'residency_type');
        if (self::$hasResidencyColumn && !empty($employee->residency_type)) {
            return strtolower($employee->residency_type);
        }
        if (empty($employee->nationality)) {
            return null;
        }
        $local = (string) self::get('people.local_nationality', null, $day, $resortId);
        return strcasecmp(trim($employee->nationality), $local) === 0 ? 'local' : 'expat';
    }

    private static function definitions(): array
    {
        return self::$definitions ??= DB::table('policy_definitions')->pluck('default_value', 'key')
            ->map(fn ($v) => json_decode($v, true))->all();
    }

    private static function values(int $resortId, string $key): array
    {
        return self::$values["{$resortId}|{$key}"] ??= DB::table('policy_values')
            ->where('resort_id', $resortId)->where('policy_key', $key)
            ->get(['scope_type', 'scope_id', 'value', 'effective_from', 'effective_to', 'version'])->all();
    }
}
