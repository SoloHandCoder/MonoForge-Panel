<?php

declare(strict_types=1);

namespace Pterodactyl\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Pterodactyl\Services\Alerts\AlertMessage;

/**
 * A crash or downtime alert (or "back online") by email. Sent from the queued SendServerAlert
 * job, so it is not queued again. Owners turn these off under Settings > Crash alerts of any
 * of their servers.
 */
class ServerAlertNotification extends Notification
{
    public function __construct(public readonly AlertMessage $message, public readonly string $username) {}

    /**
     * @return list<string>
     */
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->message->title)
            ->greeting('Hello '.$this->username.'!')
            ->line($this->message->body)
            ->action('Open server', url($this->message->path))
            ->line('You can turn these emails off in the Settings of any of your servers, under Crash alerts.');

        return $this->message->type === AlertMessage::DOWN ? $mail->error() : $mail;
    }
}
