<?php

declare(strict_types=1);

namespace App\Notifications\Export;

use App\Enums\ExportStatus;
use App\Models\Export;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the user their export finished — or did not.
 *
 * Sent for BOTH outcomes on purpose. An export that silently fails leaves
 * someone waiting for a file that is never coming, and if they requested it in
 * order to flush afterwards, waiting is the best case: the alternative is that
 * they assume it worked.
 */
final class ExportReady extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly Export $export)
    {
        $this->onQueue('mail');
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $failed = $this->export->status === ExportStatus::Failed;

        $message = (new MailMessage)
            ->subject((string) __($failed ? 'export.mail.failed_subject' : 'export.mail.ready_subject'))
            ->greeting((string) __('email.greeting', ['name' => $notifiable->name ?: __('email.there')]));

        if ($failed) {
            return $message
                ->line((string) __('export.mail.failed_line'))
                ->line((string) __('export.mail.failed_reassurance'));
        }

        return $message
            ->line((string) __('export.mail.ready_line', [
                'rows' => number_format((int) $this->export->row_count),
            ]))
            // The expiry is the actionable part — a download link the user
            // discovers three weeks later is worse than no email.
            ->line((string) __('export.mail.expiry'))
            ->action((string) __('export.mail.action'), rtrim((string) config('app.web_url'), '/').'/export');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'export_' . $this->export->status->value,
            'export_uuid' => (string) $this->export->uuid,
            'row_count' => $this->export->row_count,
        ];
    }
}
