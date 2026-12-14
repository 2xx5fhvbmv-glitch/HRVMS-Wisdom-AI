<?php

namespace App\Notifications;

use App\Helpers\Common;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Sent when HR creates a temporary clinic doctor account, or resets its
 * password. No plaintext password (same fix as S8 for the registration
 * emails): a one-time link from the 'temp-clinic-doctor' password broker
 * opens a web page where the doctor picks their own password, then logs in
 * from the mobile app (the account has no web login).
 */
class TemporaryClinicDoctorCredentials extends Notification
{
    use Queueable;

    public $token;

    public function __construct(string $token)
    {
        $this->token = $token;
    }

    public function via($notifiable)
    {
        return ['mail'];
    }

    public function toMail($notifiable)
    {
        $resortName = $notifiable->resort->resort_name ?? 'HRVMS';
        $url = rtrim(config('app.url'), '/') . route('resort.clinic-doctor.set-password', ['token' => $this->token, 'email' => $notifiable->email], false);
        $hours = (int) round(config('auth.passwords.temp-clinic-doctor.expire', 60) / 60);

        $html = '<p>Hi ' . e($notifiable->name) . ',</p>'
            . '<p>You have been given access to the Clinic module of ' . e($resortName) . ' on the HR mobile app.</p>'
            . '<p><strong>Email:</strong> ' . e($notifiable->email) . '</p>'
            . '<p>Click below to set your password. The link works once and expires in ' . $hours . ' hour' . ($hours === 1 ? '' : 's') . '.</p>'
            . '<p><a href="' . e($url) . '" class="btn" style="background:#014653;color:#ffffff;padding:10px 20px;border-radius:6px;text-decoration:none;display:inline-block;">Set your password</a></p>'
            . '<p>Once it is set, log in from the mobile app with your email and the new password.</p>'
            . '<p>If you did not expect this email, you can ignore it.</p>';

        return (new MailMessage)
            ->subject('Your Clinic Module Login — ' . $resortName)
            ->view('emails.commonEmail', [
                'mainbody' => $html,
                'resortName' => $resortName,
                'resortLogo' => Common::GetResortLogo($notifiable->resort_id),
            ]);
    }
}
