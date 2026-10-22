<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Models\User;
use App\Support\Currency;
use App\Support\Language;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Str;

/**
 * Turns an invoice row into a printable HTML document.
 *
 * ── Why HTML and not a PDF ──────────────────────────────────────────────────
 *
 * No PDF library on the server, by choice. Every client already owns a very
 * good PDF engine:
 *
 *   web     the browser's print → "Save as PDF"
 *   mobile  `expo-print`, which renders HTML to a real PDF file on the device
 *
 * and both of them shape Hindi and Gujarati correctly using the system's own
 * fonts — which the PHP PDF libraries either cannot do (dompdf) or need tens of
 * megabytes of bundled fonts for (mPDF). One HTML template, rendered here, is
 * therefore the whole of the invoice: the web opens it, the phone prints it.
 *
 * ── Rendered from the row, every time ──────────────────────────────────────
 *
 * Nothing is stored. The row and its `billing_details` snapshot are immutable
 * once issued, so rendering on demand always produces the same document — and
 * a wording fix or a new language applies to every past invoice for free.
 *
 * ── Amounts are EXACT ──────────────────────────────────────────────────────
 *
 * The customer's cashbook decimal setting shifts the point on ledger figures
 * for display. It must never touch this: ₹99 is what Razorpay charged.
 */
final readonly class InvoiceRenderer
{
    /**
     * @param  bool  $interactive  true for a browser tab (toolbar + print button),
     *                             false for expo-print, which wants bare markup
     * @param  string|null  $locale  defaults to the invoice owner's language
     */
    public function html(Invoice $invoice, bool $interactive, ?string $locale = null): string
    {
        $invoice->loadMissing('user');

        /** @var User|null $owner */
        $owner = $invoice->user;
        $locale = Language::resolve($locale) ?? $owner?->preferredLocale() ?? Language::fallback();

        return $this->inLocale($locale, fn (): string => view('invoices.show', [
            'lang' => $locale,
            'interactive' => $interactive,
            'title' => $this->title($invoice),
            ...$this->viewData($invoice, $owner),
        ])->render());
    }

    /**
     * "Invoice-FT-2627-000001.pdf" — the number carries slashes, which no file
     * system accepts, so they become dashes. Latin-only on purpose: the name
     * has to survive every share sheet and email client it passes through.
     */
    public function fileName(Invoice $invoice): string
    {
        return 'Invoice-'.$this->safeNumber($invoice).'.pdf';
    }

    private function title(Invoice $invoice): string
    {
        // Becomes the browser's suggested PDF file name, so it is kept to the
        // same Latin-only shape as fileName().
        return 'Invoice-'.$this->safeNumber($invoice);
    }

    private function safeNumber(Invoice $invoice): string
    {
        return (string) preg_replace('/[^A-Za-z0-9-]+/', '-', (string) $invoice->invoice_number);
    }

    /**
     * @return array<string, mixed>
     */
    private function viewData(Invoice $invoice, ?User $owner): array
    {
        /** @var array<string, mixed> $details */
        $details = (array) ($invoice->billing_details ?? []);
        $app = (string) config('app.name', 'FinTrack');
        $timezone = $this->timezone($owner);

        $currency = strtoupper((string) $invoice->currency_code);
        $money = fn (mixed $value): string => $this->amount((string) $value, $currency);

        $planName = $this->str($details['plan_name'] ?? null)
            ?? $invoice->subscription()->with('plan')->first()?->plan?->name;

        $interval = $this->str($details['plan_interval'] ?? null);
        $cycleKey = "invoice.cycle.{$interval}";

        $method = $this->str($details['payment_method'] ?? null)
            ?? $invoice->payment()->value('method');
        $methodKey = "invoice.method.{$method}";

        return [
            'appName' => $app,
            'company' => array_filter([
                'name' => (string) config('app.company.name', $app),
                'address' => $this->str(config('app.company.address')),
                'email' => $this->str(config('app.company.email')),
                'phone' => $this->str(config('app.company.phone')),
                'website' => $this->str(config('app.company.website')),
            ]),
            'number' => (string) $invoice->invoice_number,
            'issuedOn' => $this->date($invoice->issued_at, $timezone),
            'paidOn' => $this->date($invoice->paid_at, $timezone),
            'isPaid' => $invoice->paid_at !== null,
            'customer' => array_filter([
                'name' => $this->str($details['customer_name'] ?? null) ?? $owner?->name,
                'email' => $this->str($details['customer_email'] ?? null) ?? $owner?->email,
                'phone' => $this->str($details['customer_phone'] ?? null),
                'address' => $this->str($details['customer_address'] ?? null),
                'cityLine' => $this->str(trim(implode(' ', array_filter([
                    $this->str($details['customer_city'] ?? null),
                    $this->str($details['customer_postal_code'] ?? null),
                ])))),
            ]),
            'item' => $planName !== null
                ? (string) __('invoice.item_plan', ['app' => $app, 'plan' => $planName])
                : (string) __('invoice.item_generic', ['app' => $app]),
            'cycle' => $interval !== null && __($cycleKey) !== $cycleKey
                ? (string) __('invoice.billing_cycle', ['cycle' => __($cycleKey)])
                : null,
            'subtotal' => $money($invoice->amount),
            'total' => $money($invoice->total_amount),
            'method' => $method === null ? null : (__($methodKey) !== $methodKey ? (string) __($methodKey) : (string) __('invoice.method.other')),
            'reference' => $this->str($details['payment_reference'] ?? null)
                ?? $this->str($invoice->payment()->value('gateway_payment_id')),
        ];
    }

    /** "₹1,23,456.00" — the currency's own decimals and grouping, never the cashbook's. */
    public function amount(string $value, string $currency): string
    {
        $currency = strtoupper($currency);
        $meta = Currency::catalogue()[$currency] ?? null;
        $decimals = (int) ($meta['decimals'] ?? 2);
        $grouping = (string) ($meta['grouping'] ?? 'indian');

        $formatted = Money::format($value, $decimals, $grouping === 'indian' ? 'en-IN' : 'en');
        $symbol = Currency::symbol($currency);

        // A bare ISO code reads better with a space ("AED 10"); a glyph does not.
        return mb_strlen($symbol) > 1 && ctype_alpha($symbol) ? "{$symbol} {$formatted}" : "{$symbol}{$formatted}";
    }

    /** dd-mm-yyyy, the app-wide date format, in the customer's own time zone. */
    private function date(mixed $value, string $timezone): ?string
    {
        if (! $value instanceof \DateTimeInterface) {
            return null;
        }

        return CarbonImmutable::instance($value)->setTimezone($timezone)->format('d-m-Y');
    }

    private function timezone(?User $owner): string
    {
        $zone = (string) ($owner?->timezone ?: config('app.display_timezone', 'Asia/Kolkata'));

        return in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : 'Asia/Kolkata';
    }

    private function str(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : Str::limit($value, 500, '');
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function inLocale(string $locale, callable $callback): mixed
    {
        $previous = App::getLocale();
        App::setLocale($locale);

        try {
            return $callback();
        } finally {
            App::setLocale($previous);
        }
    }
}
