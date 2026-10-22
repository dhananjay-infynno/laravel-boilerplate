<?php

declare(strict_types=1);

namespace App\Notifications\Billing;

use App\Models\Invoice;
use App\Services\Billing\InvoiceRenderer;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * "We received your payment", with a link to the invoice.
 *
 * Sent in the customer's own language: Laravel switches locale to
 * `User::preferredLocale()` around every notification, queued or not.
 */
final class PaymentReceipt extends Notification implements ShouldQueue
{
    use Queueable;

    /** How long the invoice link in the email keeps working. */
    private const LINK_DAYS = 30;

    public function __construct(private readonly Invoice $invoice)
    {
        $this->onQueue('mail');
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        // Email only. A push notification saying "we took your money" is not
        // something anyone wants on their lock screen.
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $amount = app(InvoiceRenderer::class)->amount(
            (string) $this->invoice->total_amount,
            (string) $this->invoice->currency_code,
        );

        /*
         * The invoice itself, as a signed link. No attachment: there is no PDF
         * on the server (see InvoiceRenderer). The page has a Download PDF
         * button, and the same invoice is in the app under Payments.
         */
        $link = URL::temporarySignedRoute(
            'billing.invoices.download.signed',
            CarbonImmutable::now()->addDays(self::LINK_DAYS),
            ['invoice' => $this->invoice->uuid],
        );

        return (new MailMessage)
            ->subject((string) __('billing.receipt.subject', ['number' => $this->invoice->invoice_number]))
            ->greeting((string) __('email.greeting', ['name' => $notifiable->name ?: __('email.there')]))
            ->line((string) __('billing.receipt.line'))
            ->line((string) __('billing.receipt.invoice_number', ['number' => $this->invoice->invoice_number]))
            ->line((string) __('billing.receipt.amount', ['amount' => $amount]))
            ->action((string) __('billing.receipt.action'), $link)
            ->line((string) __('billing.receipt.link_expiry', ['days' => self::LINK_DAYS]));
    }
}
