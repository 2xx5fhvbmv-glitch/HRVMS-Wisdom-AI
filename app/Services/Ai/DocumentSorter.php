<?php

namespace App\Services\Ai;

use App\Helpers\Common;
use App\Helpers\StorageHelper;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Wave C: sort a bulk upload of employee documents. Each file is parked via StorageHelper and classified in its own
 * queued job (App\Jobs\ClassifyUploadedDocument). Deterministic first — the file name settles the type and the
 * employee (Emp_id or passport number in the name) when it can; the vision AI reads the file only when it cannot.
 * The result is a suggestion (type, employee, target folder) kept in the cache; nothing is filed until the user
 * confirms (AppliedAiController::sortFile, which uses File Management's own upload).
 */
class DocumentSorter
{
    public const TYPES = ['passport' => 'Passport', 'visa' => 'Visa', 'work_permit' => 'Work Permit', 'medical' => 'Medical', 'insurance' => 'Insurance',
                          'contract' => 'Contract', 'certificate' => 'Certificate', 'other' => 'Other'];
    /** Document type -> employee subfolder (Common::CreateFirstTimeEmployeeFolders names). */
    public const SUBFOLDER = ['passport' => 'Work_Permit', 'visa' => 'Work_Permit', 'work_permit' => 'Work_Permit', 'medical' => 'Work_Permit',
                              'insurance' => 'Work_Permit', 'contract' => 'Contract_Signed', 'certificate' => 'EmployeesDocument', 'other' => 'EmployeesDocument'];
    private const KEYWORDS = ['passport' => ['passport'], 'visa' => ['visa'], 'work_permit' => ['work permit', 'workpermit', 'work_permit', 'wp '],
                              'medical' => ['medical'], 'insurance' => ['insurance'], 'contract' => ['contract', 'agreement'],
                              'certificate' => ['certificate', 'diploma', 'degree']];

    public static function cacheKey(int $resortId, string $token): string
    {
        return "ai-sort:{$resortId}:{$token}";
    }

    public static function state(int $resortId, string $token): ?array
    {
        return Cache::get(self::cacheKey($resortId, $token));
    }

    public static function put(int $resortId, string $token, array $state): void
    {
        Cache::put(self::cacheKey($resortId, $token), $state, now()->addDay());
    }

    /**
     * Park an upload until it is filed or discarded: encrypted like File Management's .enc files
     * (Common::encryptFileBytes), named with its upload time so the cleanup needs no storage metadata.
     */
    public static function park(int $resortId, string $token, string $bytes, string $ext): string
    {
        $path = "ai-sort/{$resortId}/" . now()->format('YmdHis') . "-{$token}." . preg_replace('/[^a-z0-9]/', '', strtolower($ext)) . '.enc';
        StorageHelper::put($path, Common::encryptFileBytes($bytes));
        return $path;
    }

    public static function parkedBytes(string $path): string
    {
        $raw = (string) StorageHelper::get($path);
        return $raw === '' ? '' : Common::decryptFileBytes($raw);
    }

    /** Delete the parked file and its suggestion (filed, discarded or expired). */
    public static function discard(int $resortId, string $token): void
    {
        $state = self::state($resortId, $token);
        if (!empty($state['path']) && str_starts_with($state['path'], "ai-sort/{$resortId}/")) {
            StorageHelper::delete($state['path']);
        }
        Cache::forget(self::cacheKey($resortId, $token));
    }

    /** Delete parked uploads older than $hours (daily command files:purge-ai-sort). Returns how many. */
    public static function purgeOlderThan(int $hours = 24): int
    {
        $cutoff = now()->subHours($hours);
        $old = array_filter(StorageHelper::allFiles('ai-sort'), function ($path) use ($cutoff) {
            if (preg_match('#/(\d{14})-[^/]+$#', $path, $m)) {
                return \Carbon\Carbon::createFromFormat('YmdHis', $m[1])->lt($cutoff);
            }
            return true; // not named by park(): nothing legitimate lives here, remove it
        });
        if ($old) {
            StorageHelper::delete(array_values($old));
        }
        return count($old);
    }

    /** Type from the file name, or null. */
    public static function typeFromName(string $fileName): ?string
    {
        $n = ' ' . mb_strtolower(str_replace(['-', '.'], ' ', $fileName)) . ' ';
        foreach (self::KEYWORDS as $type => $words) {
            foreach ($words as $w) {
                if (str_contains($n, $w)) {
                    return $type;
                }
            }
        }
        return null;
    }

    /** Classify one parked file. Returns the suggestion array stored for the token. */
    public static function classify(int $resortId, string $path, string $fileName): array
    {
        $type = self::typeFromName($fileName);
        $employees = self::employeesFromName($resortId, $fileName);
        $source = 'file name';
        $read = null;

        if (!$type || count($employees) !== 1) {
            $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
            $bytes = in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true) ? self::parkedBytes($path) : '';
            $mime = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'application/pdf';
            $readable = in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true); // vision models read only these
            $read = $readable && $bytes !== '' && Common::moduleEnabled($resortId, 'file-management') ? AiComplete::complete('files.classify', $resortId,
                'You sort HR documents of organization employees. Output only what the document shows; null for anything you cannot read.',
                'Classify the attached document. doc_type must be one of: ' . implode(', ', array_keys(self::TYPES)) . '. person_name = whose document it is.',
                '{"doc_type": "", "person_name": "", "passport_number": "", "document_number": ""}',
                ['bytes' => $bytes, 'mime' => $mime, 'name' => $fileName]) : null;
            if ($read) {
                $source = 'document';
                if (!$type && isset(self::TYPES[$read['doc_type'] ?? ''])) {
                    $type = $read['doc_type'];
                }
                if (count($employees) !== 1) {
                    $employees = self::employeesFromRead($resortId, $read) ?: $employees;
                }
            }
        }
        $type = $type ?: 'other';
        return [
            'status' => 'done', 'file' => $fileName, 'path' => $path, 'doc_type' => $type, 'doc_label' => self::TYPES[$type], 'source' => $source,
            'person_name' => is_scalar($read['person_name'] ?? null) ? mb_substr(strip_tags((string) $read['person_name']), 0, 120) : null,
            'employees' => array_slice($employees, 0, 5), // [{id, emp_id, name}] — one = suggested; several = user picks
        ];
    }

    /** Employees whose Emp_id or passport number appears in the file name. */
    private static function employeesFromName(int $resortId, string $fileName): array
    {
        $tokens = array_filter(preg_split('/[^A-Za-z0-9]+/', strtoupper(pathinfo($fileName, PATHINFO_FILENAME))), fn ($t) => strlen($t) >= 3);
        $joined = strtoupper(preg_replace('/[^A-Za-z0-9-]+/', ' ', pathinfo($fileName, PATHINFO_FILENAME)));
        if (!$tokens) {
            return [];
        }
        return self::rows(DB::table('employees as e')->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')->where('e.resort_id', $resortId)
            ->where(fn ($q) => $q->whereIn(DB::raw('UPPER(e.passport_number)'), $tokens)->orWhereIn(DB::raw('UPPER(e.Emp_id)'), array_merge($tokens, explode(' ', $joined)))));
    }

    /** Passport number first (exact), then every word of the read name matching an employee's name. */
    private static function employeesFromRead(int $resortId, array $read): array
    {
        $passport = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($read['passport_number'] ?? '')));
        if (strlen($passport) >= 5) {
            $hit = self::rows(DB::table('employees as e')->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')->where('e.resort_id', $resortId)
                ->whereRaw("UPPER(REPLACE(e.passport_number, ' ', '')) = ?", [$passport]));
            if ($hit) {
                return $hit;
            }
        }
        $words = array_filter(preg_split('/[^\p{L}]+/u', (string) ($read['person_name'] ?? ''), -1, PREG_SPLIT_NO_EMPTY), fn ($w) => mb_strlen($w) >= 2);
        if (!$words) {
            return [];
        }
        $q = DB::table('employees as e')->join('resort_admins as ra', 'ra.id', '=', 'e.Admin_Parent_id')->where('e.resort_id', $resortId)
            ->whereIn('e.status', ['Active', 'Probationary']);
        foreach (array_slice($words, 0, 4) as $w) {
            $q->whereRaw("CONCAT(' ', ra.first_name, ' ', ra.last_name, ' ') LIKE ?", ['% ' . $w . ' %']);
        }
        return self::rows($q);
    }

    private static function rows($query): array
    {
        return $query->limit(6)->get(['e.id', 'e.Emp_id', 'ra.first_name', 'ra.last_name'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'emp_id' => $r->Emp_id, 'name' => trim($r->first_name . ' ' . $r->last_name)])->all();
    }

    /** The employee's categorized folder for this type: the matching subfolder, else the root. Null when none. */
    public static function targetFolderId(int $resortId, int $employeeId, string $type): ?int
    {
        $empId = DB::table('employees')->where('resort_id', $resortId)->where('id', $employeeId)->value('Emp_id');
        if (!$empId) {
            return null;
        }
        $root = DB::table('filemangement_systems')->where('resort_id', $resortId)->where('Folder_Type', 'categorized')
            ->where('UnderON', 0)->where('Folder_Name', $empId)->orderBy('id')->value('id');
        if (!$root) {
            return null;
        }
        $sub = DB::table('filemangement_systems')->where('resort_id', $resortId)->where('UnderON', $root)
            ->where('Folder_Name', self::SUBFOLDER[$type] ?? 'EmployeesDocument')->value('id');
        return (int) ($sub ?: $root);
    }
}
