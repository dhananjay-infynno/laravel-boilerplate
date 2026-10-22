<?php

declare(strict_types=1);

namespace App\DataObjects;

use Carbon\CarbonImmutable;

/**
 * What one renewal run found and did.
 *
 * Shaped for two readers: a human at a terminal reading a summary line, and
 * the admin panel rendering "recovered 2 payments, active until 05-12-2026,
 * link sent". Both read the same object, so the CLI and the panel cannot
 * describe one run differently.
 */
final readonly class RenewalResult
{
    /**
     * @param  list<array{gateway_invoice_id: string, gateway_payment_id: string, amount: string, currency_code: string, period_start: ?CarbonImmutable, period_end: ?CarbonImmutable, paid_at: ?CarbonImmutable}>  $recovered
     * @param  array{gateway_invoice_id: string, amount_due: string, currency_code: string, short_url: ?string, issued_at: ?CarbonImmutable}|null  $openInvoice
     */
    public function __construct(
        public string $subscriptionUuid,
        public bool $dryRun,
        public ?string $statusBefore,
        public ?string $statusAfter,
        public ?CarbonImmutable $periodEndBefore,
        public ?CarbonImmutable $periodEndAfter,
        public ?CarbonImmutable $nextBillingAt,
        public array $recovered,
        public ?array $openInvoice,
        public bool $linkSent,
        /** Why a requested link was NOT sent — throttled, nothing open, failure. */
        public ?string $linkNote,
    ) {}

    /**
     * Did this run change anything we store?
     *
     * Not just "did the status change". The old reconcile counted only status
     * flips, so a missed renewal — active before, active after, period moved a
     * month — was reported as "nothing found" while it quietly repaired it.
     */
    public function changed(): bool
    {
        return $this->recovered !== []
            || $this->statusBefore !== $this->statusAfter
            || $this->periodEndBefore?->getTimestamp() !== $this->periodEndAfter?->getTimestamp();
    }

    /** One line for a terminal or a log. */
    public function summary(): string
    {
        $parts = [];

        $parts[] = $this->recovered === []
            ? 'no missed charges'
            : count($this->recovered).' missed charge(s) '.($this->dryRun ? 'found' : 'recovered');

        if ($this->statusBefore !== $this->statusAfter) {
            $parts[] = "status {$this->statusBefore} → {$this->statusAfter}";
        }

        if ($this->periodEndAfter !== null) {
            $parts[] = 'paid through '.$this->periodEndAfter->format('d-m-Y');
        }

        if ($this->openInvoice !== null) {
            $parts[] = "UNPAID {$this->openInvoice['currency_code']} {$this->openInvoice['amount_due']}";
        }

        if ($this->linkSent) {
            $parts[] = 'payment link sent';
        } elseif ($this->linkNote !== null) {
            $parts[] = $this->linkNote;
        }

        return implode(' · ', $parts);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $date = static fn (?CarbonImmutable $d): ?string => $d?->format('d-m-Y');

        return [
            'subscription_uuid' => $this->subscriptionUuid,
            'dry_run' => $this->dryRun,
            'changed' => $this->changed(),
            'status_before' => $this->statusBefore,
            'status_after' => $this->statusAfter,
            'period_end_before' => $date($this->periodEndBefore),
            'period_end_after' => $date($this->periodEndAfter),
            'next_billing_at' => $date($this->nextBillingAt),
            'recovered' => array_map(static fn (array $r): array => [
                'gateway_invoice_id' => $r['gateway_invoice_id'],
                'gateway_payment_id' => $r['gateway_payment_id'],
                // String, from the gateway's paise via Money::fromPaise. Never a float.
                'amount' => $r['amount'],
                'currency_code' => $r['currency_code'],
                'period_start' => $date($r['period_start']),
                'period_end' => $date($r['period_end']),
                'paid_at' => $r['paid_at']?->format('d-m-Y H:i:s'),
            ], $this->recovered),
            'open_invoice' => $this->openInvoice === null ? null : [
                'gateway_invoice_id' => $this->openInvoice['gateway_invoice_id'],
                'amount_due' => $this->openInvoice['amount_due'],
                'currency_code' => $this->openInvoice['currency_code'],
                'short_url' => $this->openInvoice['short_url'],
                'issued_at' => $date($this->openInvoice['issued_at']),
            ],
            'link_sent' => $this->linkSent,
            'link_note' => $this->linkNote,
            'summary' => $this->summary(),
        ];
    }
}
