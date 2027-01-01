<?php

namespace App\Services;

use App\Services\Policy\PolicyAdmin;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Decision 7: ranks stay global (1-12) and code keeps comparing rank numbers / config labels; a tenant only renames
 * what people see. Overrides for menu pages, modules and ranks; no row = today's label. config('settings.Position_Rank')
 * is never changed (code looks ranks up by those labels).
 */
class LabelOverrides
{
    public const KINDS = ['page', 'module', 'rank'];

    /** ['page' => [id => label], 'module' => [...], 'rank' => [...]] for the resort (cached per request). */
    private static array $cache = [];

    public static function map(int $resortId): array
    {
        return self::$cache[$resortId] ??= array_replace(array_fill_keys(self::KINDS, []), DB::table('resort_label_overrides')->where('resort_id', $resortId)
            ->get(['kind', 'ref', 'label'])->groupBy('kind')->map(fn ($rows) => $rows->pluck('label', 'ref')->all())->all());
    }

    public static function rank(int $resortId, $rank): string
    {
        return self::map($resortId)['rank'][(int) $rank] ?? (string) (config('settings.Position_Rank')[(string) $rank] ?? $rank);
    }

    /** Every rank with the label this resort shows. */
    public static function ranks(int $resortId): array
    {
        $out = [];
        foreach ((array) config('settings.Position_Rank') as $num => $label) {
            $out[(int) $num] = ['default' => $label, 'label' => self::map($resortId)['rank'][(int) $num] ?? $label];
        }
        ksort($out);
        return $out;
    }

    /** Common::visibleResortMenu() output with the resort's page / module names (navbar and WAI's ModuleGuide). */
    public static function applyToMenu(int $resortId, array $menu): array
    {
        $m = self::map($resortId);
        if (!$m['page'] && !$m['module']) {
            return $menu;
        }
        foreach ($menu as &$module) {
            $module['ModuleName'] = $m['module'][$module['ModuleId']] ?? $module['ModuleName'];
            foreach ($module['submenu'] as &$page) {
                $page['PageName'] = $m['page'][$page['Page_id']] ?? $page['PageName'];
            }
        }
        return $menu;
    }

    /** Set ($label non-empty) or clear an override. Audited. */
    public static function set(int $resortId, string $kind, int $ref, ?string $label): void
    {
        $exists = match ($kind) {
            'page'   => DB::table('module_pages')->where('id', $ref)->exists(),
            'module' => DB::table('modules')->where('id', $ref)->exists(),
            'rank'   => array_key_exists((string) $ref, (array) config('settings.Position_Rank')),
            default  => false,
        };
        if (!$exists) {
            throw ValidationException::withMessages(['ref' => 'Nothing to rename there.']);
        }
        $label = trim((string) $label);
        if (mb_strlen($label) > 100) {
            throw ValidationException::withMessages(['label' => 'Up to 100 characters.']);
        }
        $q = DB::table('resort_label_overrides')->where('resort_id', $resortId)->where('kind', $kind)->where('ref', $ref);
        $before = (clone $q)->value('label');
        if ($label === '') {
            $q->delete();
        } else {
            DB::table('resort_label_overrides')->updateOrInsert(['resort_id' => $resortId, 'kind' => $kind, 'ref' => $ref],
                ['label' => $label, 'updated_at' => now(), 'created_at' => now()]);
        }
        unset(self::$cache[$resortId]);
        PolicyAdmin::audit($resortId, 'label', "{$kind}:{$ref}", $label === '' ? 'delete' : 'update', ['label' => $before], ['label' => $label ?: null]);
    }
}
