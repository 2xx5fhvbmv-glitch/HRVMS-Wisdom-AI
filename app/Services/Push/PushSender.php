<?php

namespace App\Services\Push;

/**
 * Mobile push delivery (on-prem adapter). PUSH_DRIVER=fcm (default, Firebase Cloud Messaging) or null/log (installs
 * without Google: nothing leaves the server, the in-app notification rows are still written by the caller).
 * Resolved from the container (AppServiceProvider), used by Common::sendPushNotificationForMobile().
 */
interface PushSender
{
    /** Same arguments and return value as Common::sendPushNotificationForMobile() (FCM: a JsonResponse of per-device results, or an error array). */
    public function send($deviceTokens, $title, $body, $module, $status, $sound, $channel, $mass, array $extra = []);
}
