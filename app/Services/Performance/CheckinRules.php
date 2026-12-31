<?php

namespace App\Services\Performance;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Monthly check-in rules shared by the web (Resorts\Performance\MonthlyCheckingController)
 * and phone (API\MonthlyCheckInController) paths — audit Module 17, rule 8 (H6, M6, L3).
 */
class CheckinRules
{
    /**
     * One date parser for the module: dd/mm/yyyy (web pickers) or yyyy-mm-dd
     * (phone / ISO). Returns Y-m-d or null when the value isn't a real date.
     */
    public static function parseDate($raw): ?string
    {
        $raw = is_string($raw) ? trim($raw) : '';
        foreach (['d/m/Y', 'Y-m-d'] as $fmt) {
            $d = \DateTime::createFromFormat('!' . $fmt, $raw);
            $err = \DateTime::getLastErrors();
            if ($d && !($err && ($err['warning_count'] || $err['error_count'])) && $d->format($fmt) === $raw) {
                return $d->format('Y-m-d');
            }
        }
        return null;
    }

    /** A Carbon for the given Y-m-d date + time text ("09:00", "6:30 PM"), or null. */
    public static function at(?string $ymd, $time): ?Carbon
    {
        if (!$ymd || !is_string($time) || trim($time) === '') return null;
        try {
            return Carbon::parse($ymd . ' ' . trim($time));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Refusal text for a new or moved check-in, or null when it is valid:
     * a real date that is not in the past, end after start, nobody schedules
     * one with themselves, and a training must belong to this organization.
     */
    public static function scheduleError($rawDate, $start, $end, $resortId, $actorEmpId, $targetEmpId, $trainingId = null): ?string
    {
        $date = self::parseDate($rawDate);
        if (!$date) return 'Please pick a valid date of discussion.';
        if ($date < now()->toDateString()) return 'The date of discussion cannot be in the past.';

        $from = self::at($date, $start);
        $to = self::at($date, $end);
        if (!$from || !$to) return 'Please enter a valid start and end time.';
        if ($to->lte($from)) return 'The end time must be after the start time.';

        if ($actorEmpId && (int) $actorEmpId === (int) $targetEmpId) {
            return 'You cannot schedule a check-in with yourself.';
        }

        if (!empty($trainingId)
            && !DB::table('learning_programs')->where('id', $trainingId)->where('resort_id', $resortId)->exists()) {
            return 'That training does not exist.';
        }
        return null;
    }
}
