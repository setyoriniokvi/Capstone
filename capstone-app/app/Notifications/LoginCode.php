<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Kode OTP login dosen & mahasiswa. Dikirim langsung (tanpa antrean) agar kode segera sampai. */
class LoginCode extends Notification
{
    public function __construct(public string $code, public int $minutes) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Kode masuk Capstone: {$this->code}")
            ->greeting('Halo, '.$notifiable->name)
            ->line('Gunakan kode berikut untuk menyelesaikan proses masuk ke Capstone:')
            ->line("**{$this->code}**")
            ->line("Kode berlaku {$this->minutes} menit dan hanya dapat dipakai sekali.")
            ->line('Jika Anda tidak sedang masuk, abaikan email ini dan segera ganti password Anda, karena seseorang mungkin mengetahui password Anda.');
    }
}
