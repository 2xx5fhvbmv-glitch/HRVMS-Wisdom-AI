<?php

namespace App\Services;

use App\Helpers\StorageHelper;
use App\Models\GrivanceSubmissionModel;
use Carbon\Carbon;

/**
 * N6: an anonymous grievance stores nothing that leads to its filer — no employee, no login id, no employee folder,
 * no original file names, only the day. The filer gets a code once; only its hash is kept, and it opens the status.
 */
class AnonymousGrievance
{
    /** Give a just-created case its code. The caller owns the transaction. */
    public static function issueCode(GrivanceSubmissionModel $case): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';   // no 0/O, 1/I/L
        $code = '';
        for ($i = 0; $i < 12; $i++) {
            $code .= ($i && $i % 4 === 0 ? '-' : '') . $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        // The exact time could be matched with who was online: the day is enough.
        GrivanceSubmissionModel::where('id', $case->id)->toBase()
            ->update(['case_code_hash' => self::hash($code), 'created_at' => Carbon::today(), 'updated_at' => Carbon::today()]);
        return $code;
    }

    /** Store the files in the case's own folder as attachment-1.pdf, ... Returns the Attachements value. */
    public static function storeFiles(iterable $files, string $folder): string
    {
        $names = [];
        foreach ($files as $file) {
            $name = 'attachment-' . (count($names) + 1) . '.' . strtolower($file->guessExtension() ?: 'bin');
            StorageHelper::put($folder . '/' . $name, file_get_contents($file->getRealPath()));
            $names[] = $name;
        }
        return implode(',', $names);
    }

    /** What the holder of the code may see, or null when the code is unknown in this organization. */
    public static function status(int $resortId, ?string $code): ?array
    {
        $case = GrivanceSubmissionModel::where('resort_id', $resortId)->where('Grivance_Submission_Type', 'No')
            ->where('case_code_hash', self::hash((string) $code))->first();
        if (!$case) {
            return null;
        }
        $closed = in_array(strtolower((string) $case->status), ['resolved', 'closed', 'rejected'], true);
        return [
            'grievance_id' => $case->Grivance_id,
            'submitted_on' => Carbon::parse($case->getRawOriginal('created_at'))->format('d M Y'),
            'status' => ucfirst(str_replace('_', ' ', (string) $case->status)),
            'outcome' => $closed ? ($case->outcome_type ? ucfirst(str_replace('_', ' ', $case->outcome_type)) : null) : null,
            'reason' => $closed ? ($case->Rejection_reason ?: null) : null,
        ];
    }

    private static function hash(string $code): string
    {
        return hash_hmac('sha256', preg_replace('/[^A-Z0-9]/', '', strtoupper($code)), (string) config('app.key'));
    }
}
