<?php

namespace App\Support;

/**
 * Accommodation audit L2: the two status words that are spelled differently in the two maintenance tables. The stored
 * spelling is what the database enums hold and what the mobile app receives, so it stays; code uses these names.
 */
final class MaintenanceStatus
{
    /** maintanace_requests.Status is 'Assigned'; the step rows (child_maintanance_requests) say 'Assinged'. */
    public const STEP_ASSIGNED = 'Assinged';

    /** Repair done, waiting for the requester: on the request, and on its step rows. */
    public const AWAITING = 'ResolvedAwaiting';
    public const STEP_AWAITING = 'Resolvedawaiting';
}
