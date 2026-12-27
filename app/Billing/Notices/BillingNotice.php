<?php

namespace App\Billing\Notices;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class BillingNotice extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param  list<string>  $lines */
    public function __construct(
        public string $subject,
        public array $lines,
        public ?string $actionLabel = null,
        public ?string $actionUrl = null,
    ) {}

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        $mail = (new MailMessage)->subject($this->subject)->greeting('Hello,');
        foreach ($this->lines as $line) {
            $mail->line($line);
        }

        return $this->actionLabel ? $mail->action($this->actionLabel, $this->actionUrl) : $mail;
    }
}
