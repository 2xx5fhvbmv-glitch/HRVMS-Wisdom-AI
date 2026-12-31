<?php

namespace App\Services\Performance;

use App\Helpers\Common;

/**
 * Rules shared by the web (Resorts\Performance\ReviewController) and phone
 * (API\PerformanceReviewController) review submits, so both decide the same
 * way who may answer a field and what an answer may be (audit Module 17, H3).
 */
class ReviewForm
{
    /**
     * The responder role of $emp on a review: 'Self' for the appraisee,
     * 'HR' for the HR department, otherwise the Position_Rank name
     * (GM / EXCOM / HOD / MGR / SUP / LINE WORKERS / Finance) — the same
     * names the form builder offers in "Responder Roles".
     */
    public static function viewerRole($emp, bool $isParticipant): string
    {
        if (!$emp) return '';
        if ($isParticipant) return 'Self';
        if (Common::isHRDepartment($emp->Dept_id, $emp->resort_id ?? null)) return 'HR';
        return config('settings.Position_Rank')[$emp->rank] ?? '';
    }

    /** Index the form's fields by name. */
    private static function fieldsByName(array $structure): array
    {
        $byName = [];
        foreach ($structure as $field) {
            if (!empty($field['name'])) $byName[$field['name']] = $field;
        }
        return $byName;
    }

    /**
     * Keep only names that belong to the form (ratingTable cells are
     * {name}_{r}_{c}); drop fields the viewer may not fill. Returns
     * [keptPayload, rejectedLabels] — a label is rejected only when the
     * viewer actually entered a value in a field that isn't theirs.
     */
    public static function gatePayload(?array $template, array $payload, string $viewerRole): array
    {
        if (!$template || empty($template['structure']) || !is_array($template['structure'])) {
            return [$payload, []];
        }
        $byName = self::fieldsByName($template['structure']);
        $kept = [];
        $rejected = [];
        foreach ($payload as $name => $value) {
            $field = $byName[$name] ?? null;
            if (!$field) {
                foreach ($byName as $fname => $f) {
                    if (($f['type'] ?? null) === 'ratingTable' && preg_match('/^' . preg_quote($fname, '/') . '_\d+_\d+$/', (string) $name)) {
                        $field = $f;
                        break;
                    }
                }
            }
            // Not a field of this form — never stored.
            if (!$field || in_array($field['type'] ?? null, ['header', 'paragraph'], true)) continue;

            $roles = (array) ($field['responder_roles'] ?? []);
            if (empty($roles) || self::roleMatches($viewerRole, $roles)) {
                $kept[$name] = $value;
                continue;
            }
            $hasRealValue = is_array($value)
                ? count(array_filter($value, fn ($v) => $v !== null && $v !== ''))
                : ($value !== null && $value !== '');
            if ($hasRealValue) {
                $rejected[] = strip_tags((string) ($field['label'] ?? $field['name']));
            }
        }
        return [$kept, array_values(array_unique($rejected))];
    }

    public static function roleMatches(string $viewerRole, array $fieldRoles): bool
    {
        if ($viewerRole === '') return false;
        foreach ($fieldRoles as $r) {
            if (strcasecmp((string) $r, $viewerRole) === 0) return true;
        }
        return false;
    }

    /**
     * field_name => error for missing required answers and out-of-range
     * star ratings (a whole number from 1 to the field's maxRating, 5 by default).
     */
    public static function validate(?array $template, array $payload): array
    {
        $errors = [];
        if (!$template || empty($template['structure']) || !is_array($template['structure'])) {
            return $errors;
        }
        foreach ($template['structure'] as $idx => $field) {
            $type = $field['type'] ?? null;
            if (in_array($type, ['header', 'paragraph'], true)) continue;
            $name = $field['name'] ?? ('field_' . $idx);
            $label = !empty($field['label']) ? strip_tags($field['label']) : $name;

            if ($type === 'starRating' && isset($payload[$name]) && $payload[$name] !== '' && $payload[$name] !== null) {
                $max = max(1, (int) ($field['maxRating'] ?? 5));
                $v = $payload[$name];
                if (!is_scalar($v) || !preg_match('/^\d+$/', (string) $v) || (int) $v < 1 || (int) $v > $max) {
                    $errors[$name] = $label . " must be a rating from 1 to {$max}.";
                    continue;
                }
            }

            if (empty($field['required'])) continue;

            if ($type === 'ratingTable') {
                $hasAny = false;
                foreach ($payload as $k => $v) {
                    if (strpos((string) $k, $name . '_') === 0 && $v !== '' && $v !== null) { $hasAny = true; break; }
                }
                if (!$hasAny) $errors[$name] = $label . ' is required.';
                continue;
            }

            $val = $payload[$name] ?? null;
            if ($val === null || $val === '' || (is_array($val) && count($val) === 0)) {
                $errors[$name] = $label . ' is required.';
            }
        }
        return $errors;
    }
}
