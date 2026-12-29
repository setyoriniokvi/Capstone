<?php

namespace App\Notifications;

use App\Models\Team;
use App\Notifications\Concerns\DescribesTeamAccount;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * F21 — kirim ulang tautan atur password untuk anggota tim yang sudah diterima (tombol admin di detail tim).
 * Tautan berupa Signed URL tanpa kedaluwarsa; tidak berlaku lagi setelah password diatur.
 */
class AccountActivation extends Notification
{
    use DescribesTeamAccount, Queueable;

    public function __construct(public Team $team) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('Atur password akun Capstone Anda')
            ->greeting('Halo, '.$notifiable->name)
            ->line(Team::withPrefix($this->team->name)." sudah diterima admin Capstone. Atur password untuk masuk dengan email {$notifiable->email}.");

        return $this->withPasswordSetup($this->withTeammates($mail, $this->team, $notifiable), $notifiable);
    }
}
