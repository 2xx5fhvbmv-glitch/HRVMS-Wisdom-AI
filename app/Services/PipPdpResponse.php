<?php

namespace App\Services;

use Illuminate\Http\Request;

/**
 * Shared by the web (Resorts\Performance\PipPdpController) and mobile
 * (API\PipPdpController) PIP/PDP screens. A submitted response only keeps
 * keys the plan's template defines, and a file field only ever holds a path
 * the server itself stored under pip_pdp_responses/{kind}/{plan id}/ — so a
 * client can't plant e.g. "../../.env" and download it back (R11-H1).
 */
class PipPdpResponse
{
    public static function dir(string $kind, $planId): string
    {
        return 'pip_pdp_responses/' . $kind . '/' . (int) $planId . '/';
    }

    /** Template keys -> client values, uploads stored on the local disk. */
    public static function build(array $structure, Request $request, array $existing, string $kind, $planId): array
    {
        $payload = [];
        foreach ($structure as $idx => $field) {
            $type = $field['type'] ?? null;
            if (in_array($type, ['header', 'paragraph'], true)) continue;
            $name = (string) ($field['name'] ?? ('field_' . $idx));

            if ($type === 'file') {
                if ($request->hasFile($name)) {
                    $file = $request->file($name);
                    $payload[$name] = $file->storeAs(rtrim(self::dir($kind, $planId), '/'), time() . '_' . $file->getClientOriginalName(), 'local');
                } elseif (self::isOwnPath($existing[$name] ?? null, $kind, $planId)) {
                    $payload[$name] = $existing[$name];
                }
                continue;
            }

            if ($type === 'ratingTable') {
                foreach ($request->except(['_token']) as $k => $v) {
                    if (strpos((string) $k, $name . '_') === 0 && (is_scalar($v) || $v === null)) $payload[$k] = $v;
                }
                continue;
            }

            if ($request->has($name)) $payload[$name] = $request->input($name);
        }
        return $payload;
    }

    /** The stored path for $field, or null unless it is a file field holding this plan's own upload. */
    public static function filePath(array $structure, $responseData, $field, string $kind, $planId): ?string
    {
        $isFileField = false;
        foreach ($structure as $idx => $f) {
            if (($f['type'] ?? null) === 'file' && (string) ($f['name'] ?? ('field_' . $idx)) === (string) $field) {
                $isFileField = true;
                break;
            }
        }
        $path = is_array($responseData) ? ($responseData[$field] ?? null) : null;
        return $isFileField && self::isOwnPath($path, $kind, $planId) ? $path : null;
    }

    private static function isOwnPath($path, string $kind, $planId): bool
    {
        return is_string($path)
            && str_starts_with($path, self::dir($kind, $planId))
            && !str_contains($path, '..')
            && !str_contains($path, "\0");
    }
}
