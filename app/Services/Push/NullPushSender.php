<?php

namespace App\Services\Push;

use Illuminate\Support\Facades\Log;

/** PUSH_DRIVER=null|log: send nothing (no Google dependency); log one debug line so an admin can see pushes were skipped. */
class NullPushSender implements PushSender
{
    public function send($deviceTokens, $title, $body, $module, $status, $sound, $channel, $mass, array $extra = [])
    {
        Log::debug('Push skipped (PUSH_DRIVER=' . config('services.push.driver') . ')', ['title' => $title, 'module' => $module,
            'devices' => count(array_filter(is_array($deviceTokens) ? $deviceTokens : collect($deviceTokens)->all()))]);
        // Same shape as the FCM driver's success response, with no per-device results.
        return response()->json(['status' => true, 'message' => 'Push disabled (PUSH_DRIVER=' . config('services.push.driver') . ').', 'response' => []], 200);
    }
}
