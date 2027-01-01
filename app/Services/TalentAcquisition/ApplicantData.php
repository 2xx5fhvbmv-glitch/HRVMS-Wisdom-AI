<?php

namespace App\Services\TalentAcquisition;

use App\Helpers\StorageHelper;
use App\Models\Applicant_form_data;
use App\Models\ApplicantOfferContract;
use App\Models\ApplicantWiseStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * TA audit C1/H7/H8 (rules 5 and 6): who counts as hired, removing an applicant's stored files, and the
 * daily data removal that keeps only a stub (name, vacancy, decision, date).
 */
class ApplicantData
{
    /** Personal fields blanked by purge() (all nullable columns). */
    private const PERSONAL_FIELDS = [
        'passport_no', 'passport_expiry_date', 'passport_img', 'curriculum_vitae', 'passport_photo', 'full_length_photo',
        'other_document', 'dob', 'mobile_number', 'country_phone_code', 'email', 'number_of_children', 'address_line_one',
        'address_line_two', 'country', 'state', 'city', 'pin_code', 'Joining_availability', 'reference', 'SalaryExpectation',
        'Total_Experiance', 'notes', 'ai_analysis', 'consent_token', 'availability_token',
    ];

    /** Rule 6: an accepted contract or an employee made from this applicant. */
    public static function isHired(int $applicantId): bool
    {
        return DB::table('employees')->where('applicant_id', $applicantId)->exists()
            || ApplicantOfferContract::where('applicant_id', $applicantId)->where('type', 'contract')->where('status', 'Accepted')->exists()
            || ApplicantWiseStatus::where('Applicant_id', $applicantId)->where('status', 'Contract Accepted')->exists();
    }

    /** Every stored file of the applicant (passport, CV, photos, other documents, interview videos), through StorageHelper. */
    public static function deleteFiles(Applicant_form_data $applicant): void
    {
        $paths = array_filter([$applicant->passport_img, $applicant->curriculum_vitae, $applicant->passport_photo, $applicant->full_length_photo]);
        $other = json_decode((string) $applicant->other_document, true);
        if (is_array($other)) {
            $paths = array_merge($paths, array_filter($other, 'is_string'));
        }
        $paths = array_merge($paths, DB::table('applicant_form_job_assessment')->where('applicant_form_id', $applicant->id)
            ->whereNotNull('video_path')->where('video_path', '!=', '')->pluck('video_path')->all());
        foreach (array_unique($paths) as $path) {
            try {
                StorageHelper::delete($path);
            } catch (\Throwable $e) {
                \Log::warning('Applicant file delete failed', ['applicant_id' => $applicant->id, 'path' => $path, 'error' => $e->getMessage()]);
            }
        }
    }

    /** Offer letter / contract files of the applicant (only when the applicant itself is deleted). */
    public static function deleteOfferContractFiles(int $applicantId): void
    {
        foreach (ApplicantOfferContract::where('applicant_id', $applicantId)->whereNotNull('file_path')->pluck('file_path') as $path) {
            try {
                StorageHelper::delete($path);
            } catch (\Throwable $e) {
                \Log::warning('Offer/contract file delete failed', ['applicant_id' => $applicantId, 'path' => $path, 'error' => $e->getMessage()]);
            }
        }
    }

    /** Rule 6: removes the applicant, its child rows and all its stored files. Caller checks isHired() first. */
    public static function deleteApplicant(Applicant_form_data $applicant): void
    {
        DB::transaction(function () use ($applicant) {
            $id = $applicant->id;
            ApplicantWiseStatus::where('Applicant_id', $id)->delete();
            DB::table('applicant_inter_view_details')->where('Applicant_id', $id)->delete();
            DB::table('applicant_salary_allocations')->where('applicant_id', $id)->delete();
            DB::table('applicant_form_job_assessment')->where('applicant_form_id', $id)->delete();
            DB::table('applicant_languages')->where('applicant_form_id', $id)->delete();
            DB::table('education_applicant_form')->where('applicant_form_id', $id)->delete();
            DB::table('work_experience_applicant_form')->where('applicant_form_id', $id)->delete();
            ApplicantOfferContract::where('applicant_id', $id)->delete();
            $applicant->delete();
        });
        // After the rows are gone (a storage hiccup must not leave rows pointing at deleted files).
        self::deleteFiles($applicant);
        self::deleteOfferContractFiles($applicant->id);
    }

    /**
     * Rule 5: the date this applicant's data may be kept until, or null when nothing limits it.
     * Approved consent runs to its own date; otherwise the retention period chosen on the form.
     */
    public static function retainUntil(Applicant_form_data $applicant): ?Carbon
    {
        if ($applicant->consent_status === 'approved' && $applicant->consent_expiry_date) {
            return Carbon::parse($applicant->consent_expiry_date)->endOfDay();
        }
        $start = $applicant->Application_date ?: $applicant->created_at;
        if (!$start) {
            return null;
        }
        $months = (int) $applicant->data_retention_month + 12 * (int) $applicant->data_retention_year;
        return $months > 0 ? Carbon::parse($start)->addMonthsNoOverflow($months)->endOfDay() : null;
    }

    /** True when rule 5 says this (not hired, not yet purged) applicant's data must go now. */
    public static function isDue(Applicant_form_data $applicant): bool
    {
        if ($applicant->data_purged_at) {
            return false;
        }
        if ($applicant->consent_status === 'rejected') {
            return true;
        }
        $until = self::retainUntil($applicant);
        return $until !== null && $until->isPast();
    }

    /** Rule 5: deletes the files and blanks the personal fields, keeping a stub row. */
    public static function purge(Applicant_form_data $applicant): void
    {
        self::deleteFiles($applicant);
        DB::transaction(function () use ($applicant) {
            $id = $applicant->id;
            DB::table('applicant_form_job_assessment')->where('applicant_form_id', $id)->delete();
            DB::table('applicant_languages')->where('applicant_form_id', $id)->delete();
            DB::table('education_applicant_form')->where('applicant_form_id', $id)->delete();
            DB::table('work_experience_applicant_form')->where('applicant_form_id', $id)->delete();
            DB::table('applicant_form_data')->where('id', $id)->update(
                array_fill_keys(self::PERSONAL_FIELDS, null) + ['data_purged_at' => now(), 'updated_at' => now()]
            );
        });
    }
}
