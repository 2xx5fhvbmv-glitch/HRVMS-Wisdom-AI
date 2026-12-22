<?php

namespace App\Services;

use App\Helpers\Common;
use App\Helpers\StorageHelper;
use App\Models\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * F8 acknowledgement ledger. Every accept / sign moment lands here as one append-only `acknowledgements` row with
 * who, what (subject + sha256 of the document), the frozen signature, IP, user agent, channel and time.
 *
 * Writers:
 *  - Common::snapshotSignature() records every approval signature it freezes (25+ call sites: payroll, promotion,
 *    transfer, resignation, exit clearance, disciplinary, onboarding acknowledgements, ...) — their behaviour is unchanged.
 *  - accept(): the shared e-signature "Accept" modal (web) and POST api/acknowledgements (mobile).
 *  - ContractResponseController::accept() (candidate accepting the employment contract).
 */
class AcknowledgementService
{
    /** Subjects the Accept modal / API may acknowledge, and how to load what was shown (resort-scoped). */
    public const SUBJECTS = ['announcement', 'onboarding-dos-donts', 'policy-file'];

    public static function hash(string $content): string
    {
        return hash('sha256', $content);
    }

    /**
     * Append one ledger row. Needs resort_id, subject_type, subject_id and document_hash (or document = the content
     * to hash). IP / user agent / channel come from the current request. Never throws — a ledger failure must not
     * undo the business action it records. Returns the row id or null.
     */
    public static function record(array $a): ?int
    {
        try {
            $request = request();
            $hash = $a['document_hash'] ?? self::hash((string) ($a['document'] ?? ($a['subject_type'] . '|' . $a['subject_id'])));
            return DB::table('acknowledgements')->insertGetId([
                'resort_id'       => (int) $a['resort_id'],
                'employee_id'     => $a['employee_id'] ?? null,
                'resort_admin_id' => $a['resort_admin_id'] ?? null,
                'subject_type'    => substr((string) $a['subject_type'], 0, 64),
                'subject_id'      => substr((string) $a['subject_id'], 0, 64),
                'document_hash'   => $hash,
                'signature_path'  => $a['signature_path'] ?? null,
                'signature_name'  => isset($a['signature_name']) ? substr((string) $a['signature_name'], 0, 191) : null,
                'ip'              => $a['ip'] ?? $request?->ip(),
                'user_agent'      => substr((string) ($a['user_agent'] ?? $request?->userAgent() ?? ''), 0, 512) ?: null,
                'channel'         => $a['channel'] ?? self::channel(),
                'signed_at'       => $a['signed_at'] ?? now(),
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('Acknowledgement ledger write failed (' . ($a['subject_type'] ?? '?') . '/' . ($a['subject_id'] ?? '?') . '): ' . $e->getMessage());
            return null;
        }
    }

    /** mobile for api/* requests, web for other requests, system when there is no HTTP request (queue / console). */
    public static function channel(): string
    {
        $request = request();
        if (!$request || !$request->route()) {
            return 'system';
        }
        return $request->is('api/*') ? 'mobile' : 'web';
    }

    /**
     * Called by Common::snapshotSignature() for each signature it freezes. Only inside a real HTTP request (repair /
     * backfill commands re-snapshot old signatures and must not add consent rows). The callers don't pass the document,
     * so the hash fingerprints the signing event itself (subject, signer, signature file, time).
     */
    public static function fromSnapshot(int $resortAdminId, string $context, $recordId, array $sig): ?int
    {
        try {
            if (!request()?->route() || !($admin = \App\Models\ResortAdmin::find($resortAdminId))) {
                return null;
            }
            $signedAt = $sig['timestamp'] ?? now();
            return self::record([
                'resort_id'       => $admin->resort_id,
                'employee_id'     => Employee::where('Admin_Parent_id', $admin->id)->value('id'),
                'resort_admin_id' => $admin->id,
                'subject_type'    => $context,
                'subject_id'      => (string) $recordId,
                'document_hash'   => self::hash($context . '|' . $recordId . '|' . $admin->id . '|' . ($sig['signature_img'] ?? '') . '|' . $signedAt),
                'signature_path'  => $sig['signature_img'] ?? null,
                'signature_name'  => $sig['name'] ?? null,
                'signed_at'       => $signedAt,
            ]);
        } catch (\Throwable $e) {
            \Log::warning("Acknowledgement ledger (snapshot {$context}/{$recordId}) failed: " . $e->getMessage());
            return null;
        }
    }

    /**
     * The text that was put in front of the employee for a subject, or null when it isn't theirs to see. Hashing
     * this server-side (never a client-sent hash) is what makes document_hash trustworthy.
     */
    public static function documentFor(string $type, $id, int $resortId): ?string
    {
        switch ($type) {
            case 'announcement':
                $row = DB::table('announcement')->where('resort_id', $resortId)->where('id', (int) $id)->where('status', 'Published')
                    ->first(['id', 'title', 'message', 'published_date', 'updated_at']);
                return $row ? json_encode($row) : null;
            case 'onboarding-dos-donts':
                if ((int) $id !== $resortId) {
                    return null;
                }
                return json_encode(DB::table('onboarding_dos_donts')->where('resort_id', $resortId)->orderBy('kind')->orderBy('sort_order')
                    ->orderBy('id')->get(['kind', 'text']));
            case 'policy-file':
                // Only files in the resort's Company Policies folders (Wisdom PolicyLibrary), never personal files.
                $row = DB::table('child_file_management')->where('resort_id', $resortId)->where('id', (int) $id)
                    ->whereIn('Parent_File_ID', \App\Services\Wisdom\PolicyLibrary::folderIds($resortId) ?: [0])
                    ->first(['id', 'File_Name', 'File_Path', 'updated_at']);
                return $row ? json_encode($row) : null;
        }
        return null;
    }

    /**
     * Client CR item 5: the documents $employee must sign — every Company Policies file (newest version per name) and
     * the do's & don'ts. Signed = a ledger row for the current document hash, so a changed document asks again.
     * ponytail: covers the subjects in SUBJECTS minus announcements (they keep their own Acknowledge button); add
     * subjects here once the client lists which other documents need signing (question 5.1).
     */
    public static function pendingFor(Employee $employee): array
    {
        $resortId = (int) $employee->resort_id;
        $items = [];
        $files = DB::table('child_file_management')->where('resort_id', $resortId)
            ->whereIn('Parent_File_ID', \App\Services\Wisdom\PolicyLibrary::folderIds($resortId) ?: [0])
            ->orderByDesc('id')->get(['id', 'Parent_File_ID', 'File_Name'])
            ->unique(fn ($f) => $f->Parent_File_ID . '|' . mb_strtolower(trim($f->File_Name)));
        foreach ($files as $f) {
            $items[] = ['subject_type' => 'policy-file', 'subject_id' => (int) $f->id, 'title' => $f->File_Name, 'preview' => 'file'];
        }
        if (DB::table('onboarding_dos_donts')->where('resort_id', $resortId)->exists()) {
            $text = DB::table('onboarding_dos_donts')->where('resort_id', $resortId)->orderBy('kind')->orderBy('sort_order')->orderBy('id')
                ->get(['kind', 'text'])->map(fn ($r) => strtoupper($r->kind) . ': ' . $r->text)->implode("\n");
            $items[] = ['subject_type' => 'onboarding-dos-donts', 'subject_id' => $resortId, 'title' => "Do's & don'ts", 'preview' => $text];
        }
        $signed = DB::table('acknowledgements')->where('resort_id', $resortId)->where('employee_id', $employee->id)
            ->whereIn('subject_type', ['policy-file', 'onboarding-dos-donts'])
            ->get(['subject_type', 'subject_id', 'document_hash', 'signed_at'])
            ->keyBy(fn ($r) => $r->subject_type . '|' . $r->subject_id . '|' . $r->document_hash);
        foreach ($items as &$it) {
            $hash = self::hash((string) self::documentFor($it['subject_type'], $it['subject_id'], $resortId));
            $it['signed_at'] = optional($signed->get($it['subject_type'] . '|' . $it['subject_id'] . '|' . $hash))->signed_at;
        }
        return $items;
    }

    /**
     * The Accept action: $employee accepts $type/$id with the signature on file (method 'file'), a drawn one
     * (method 'draw', PNG data URL) or a typed name (method 'type'). Returns the ledger row.
     */
    public static function accept(Employee $employee, string $type, $id, string $method, ?string $drawn = null, ?string $typed = null): array
    {
        if (!in_array($type, self::SUBJECTS, true)) {
            throw ValidationException::withMessages(['subject_type' => 'This item cannot be acknowledged here.']);
        }
        $document = self::documentFor($type, $id, (int) $employee->resort_id);
        if ($document === null) {
            throw ValidationException::withMessages(['subject_id' => 'Document not found.']);
        }
        $hash = self::hash($document);
        $admin = $employee->resortAdmin;
        $name = trim(($admin->first_name ?? '') . ' ' . ($admin->last_name ?? ''));

        $folder = optional(optional($admin)->resort)->resort_id ?: $employee->resort_id;
        $path = $folder . '/public/acknowledgements/' . $type . '/' . $id . '/' . $employee->id . '-' . now()->format('YmdHis') . '.png';
        if ($method === 'file') {
            if (!$admin || empty($admin->signature_img)) {
                throw ValidationException::withMessages(['method' => 'You have no signature on file. Draw or type your signature instead.']);
            }
            // Frozen copy (already encrypted at rest), same as Common::snapshotSignature().
            StorageHelper::put($path, StorageHelper::get($admin->signature_img));
        } elseif ($method === 'draw') {
            if (!preg_match('#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', (string) $drawn, $m)
                || !($png = base64_decode($m[1], true)) || substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n" || strlen($png) > 512000) {
                throw ValidationException::withMessages(['signature' => 'Please draw your signature.']);
            }
            StorageHelper::put($path, Common::encryptFileBytes($png));
        } elseif ($method === 'type') {
            $typed = trim((string) $typed);
            if ($typed === '' || mb_strlen($typed) > 100) {
                throw ValidationException::withMessages(['typed_name' => 'Please type your full name.']);
            }
            $name = $typed;
            $path = null;
        } else {
            throw ValidationException::withMessages(['method' => 'Choose how to sign.']);
        }
        $rowId = self::record([
            'resort_id' => $employee->resort_id, 'employee_id' => $employee->id, 'resort_admin_id' => $admin->id ?? null,
            'subject_type' => $type, 'subject_id' => (string) $id, 'document_hash' => $hash,
            'signature_path' => $path, 'signature_name' => $name,
        ]);

        if ($type === 'announcement') {
            PeopleService::markAnnouncementRead((int) $employee->resort_id, (int) $id, (int) $employee->id);
        }
        return ['id' => $rowId, 'document_hash' => $hash, 'signed_at' => now()->toDateTimeString()];
    }
}
