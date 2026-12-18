<?php

namespace App\Services\Push;

use App\Helpers\Common;

/** Default driver: the existing FCM v1 code (Common::fcmSendPushNotification), unchanged. */
class FcmPushSender implements PushSender
{
    public function send($deviceTokens, $title, $body, $module, $status, $sound, $channel, $mass, array $extra = [])
    {
        return Common::fcmSendPushNotification($deviceTokens, $title, $body, $module, $status, $sound, $channel, $mass, $extra);
    }
}
