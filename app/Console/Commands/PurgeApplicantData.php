<?php

namespace App\Console\Commands;

use App\Models\Applicant_form_data;
use App\Services\TalentAcquisition\ApplicantData;
use Illuminate\Console\Command;

/**
 * TA audit C1 / N2 (rule 5): applicants (never hired ones) whose retention period or consent date has passed,
 * or who refused consent, lose their stored files and personal fields; a stub row stays.
 */
class PurgeApplicantData extends Command
{
    protected $signature = 'applicants:purge-data {--dry-run : List what would be removed, change nothing}';
    protected $description = 'Remove the files and personal data of applicants past their retention or consent date';

    public function handle(): int
    {
        $removed = 0;
        Applicant_form_data::whereNull('data_purged_at')
            ->where(function ($q) {
                $q->where('consent_status', 'rejected')->orWhereNotNull('consent_expiry_date')
                    ->orWhere('data_retention_month', '>', 0)->orWhere('data_retention_year', '>', 0);
            })
            ->chunkById(200, function ($applicants) use (&$removed) {
                foreach ($applicants as $applicant) {
                    if (!ApplicantData::isDue($applicant) || ApplicantData::isHired($applicant->id)) {
                        continue;
                    }
                    if (!$this->option('dry-run')) {
                        try {
                            ApplicantData::purge($applicant);
                        } catch (\Throwable $e) {
                            \Log::error('applicants:purge-data failed', ['applicant_id' => $applicant->id, 'error' => $e->getMessage()]);
                            continue;
                        }
                    }
                    $removed++;
                }
            });

        $msg = ($this->option('dry-run') ? 'Would remove' : 'Removed') . " the data of {$removed} applicant(s).";
        \Log::info('applicants:purge-data: ' . $msg);
        $this->info($msg);
        return self::SUCCESS;
    }
}
