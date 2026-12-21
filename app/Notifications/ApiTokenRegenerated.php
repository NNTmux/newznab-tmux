<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class ApiTokenRegenerated extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->onQueue((string) config('mail.brand.queue', 'emails'));
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(config('mail.brand.subject_prefix').'Your API token has changed')
            ->markdown('emails.markdown.api-token-regenerated', [
                'site' => config('app.name'),
                'url' => route('profile'),
                'preheader' => 'Update your API clients, RSS feeds and download links.',
            ]);
    }
}
