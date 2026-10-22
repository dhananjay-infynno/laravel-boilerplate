<?php

declare(strict_types=1);

namespace App\Notifications\Billing;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "Your renewal didn't go through — pay it here."
 *
 * ── Why we send this, not Razorpay ──────────────────────────────────────────
 *
 * Razorpay's resend-invoice API (`POST /invoices/{id}/notify_by/{medium}`)
 * works for standalone invoices and REFUSES invoices raised by a subscription
 * — "Operation not allowed for Invoice in issued status". So the link is
 * delivered through our own channels: email, the in-app notification list, and
 * push when it is configured.
 *
 * The link itself is still Razorpay's: the hosted page for that exact invoice.
 * Paying it settles the invoice at Razorpay, which reactivates a halted
 * subscription and sends `subscription.charged` back to us — the money never
 * passes through anything of ours.
 *
 * Plain values, not models, in the constructor: this is queued, and a
 * serialised Subscription would be re-fetched on the worker, by which time a
 * webhook may have changed the very state this message describes.
 */
final class PaymentLinkNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly string $subscriptionUuid,
        private readonly string $planName,
        /** Rupees as a string, from the gateway. Never a float. */
        private readonly string $amountDue,
        private readonly string $currencyCode,
        private readonly string $paymentUrl,
    ) {
        $this->onQueue('mail');
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        // Email always — it is the copy that survives the app being deleted.
        // The in-app row always. Push on top, only when configured.
        return config('fcm.enabled')
            ? ['mail', 'database', 'fcm']
            : ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject((string) __('notifications.payment_link.subject', ['plan' => $this->planName]))
            ->greeting((string) __('email.greeting', ['name' => $notifiable->name ?: __('email.there')]))
            ->line((string) __('notifications.payment_link.line', ['plan' => $this->planName, 'amount' => $this->money()]))
            ->line((string) __('notifications.payment_link.reassurance'))
            ->action((string) __('notifications.payment_link.action', ['amount' => $this->money()]), $this->paymentUrl)
            ->line((string) __('notifications.payment_link.already_paid'));
    }

    /** @return array{title: string, body: string, data: array<string, string>} */
    public function toFcm(object $notifiable): array
    {
        return [
            'title' => (string) __('notifications.payment_link.push_title'),
            'body' => (string) __('notifications.payment_link.push_body', ['plan' => $this->planName, 'amount' => $this->money()]),
            'data' => [
                'type' => 'payment_link',
                'subscription_uuid' => $this->subscriptionUuid,
                // The app's own screen, which shows the plan and the link —
                // never a raw external URL as a navigation target.
                'route' => '/settings/subscription',
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => (string) __('notifications.payment_link.push_title'),
            'description' => (string) __('notifications.payment_link.inbox_body', ['plan' => $this->planName, 'amount' => $this->money(), 'url' => $this->paymentUrl]),
            'type' => 'payment_link',
            'subscription_uuid' => $this->subscriptionUuid,
            'payment_url' => $this->paymentUrl,
        ];
    }

    /** `₹ 99.00` — formatted for people, never computed with. */
    private function money(): string
    {
        $symbol = $this->currencyCode === 'INR' ? '₹' : $this->currencyCode.' ';

        return $symbol.$this->amountDue;
    }
}
