<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Invoices for subscription payments.
 *
 * The business is not GST-registered, so these carry NO tax: the amount on the
 * invoice is exactly what left the customer's account. An unregistered business
 * may not show tax on an invoice at all, which is why there is no tax column,
 * no GSTIN and no tax split anywhere in this flow.
 *
 * The rules that still apply to any invoice series:
 *
 *  1. Numbers are SEQUENTIAL and GAP-FREE within a financial year. A gap is a
 *     question from an accountant you cannot answer.
 *  2. A number, once issued, is IMMUTABLE. Corrections are a credit note, never
 *     an edit.
 *  3. Billing details are SNAPSHOT at issue time. A user editing their name or
 *     address must not silently rewrite last year's records.
 *
 * The Indian financial year runs 1 April to 31 March, and the series RESETS on
 * 1 April.
 */
final readonly class InvoiceService
{
    /**
     * Issue an invoice for a captured payment.
     *
     * Idempotent on payment_id: a replayed `payment.captured` must not produce a
     * second invoice for the same money.
     */
    public function issueFor(Payment $payment): Invoice
    {
        $existing = Invoice::query()->where('payment_id', $payment->id)->first();

        if ($existing instanceof Invoice) {
            return $existing;
        }

        /** @var User $user */
        $user = $payment->user()->firstOrFail();

        $subscription = $payment->subscription_id !== null
            ? Subscription::query()->with('plan')->find($payment->subscription_id)
            : null;

        $total = Money::normalise((string) $payment->amount);
        $issuedAt = CarbonImmutable::now();

        return DB::transaction(function () use ($payment, $user, $subscription, $total, $issuedAt): Invoice {
            $number = $this->nextNumber($issuedAt);

            return Invoice::create([
                'user_id' => $user->id,
                'subscription_id' => $payment->subscription_id,
                'payment_id' => $payment->id,
                'invoice_number' => $number,
                'amount' => $total,
                'total_amount' => $total,
                'currency_code' => (string) $payment->currency_code,
                'status' => InvoiceStatus::Paid,
                'issued_at' => $issuedAt,
                'paid_at' => $payment->paid_at ?? $issuedAt,
                'billing_details' => $this->snapshot($user, $subscription, $payment),
            ]);
        });
    }

    /**
     * Allocate the next number in the current financial year.
     *
     * Same atomic-counter technique as UserSequenceService: `UPDATE ... SET
     * next_no = LAST_INSERT_ID(next_no) + 1` rather than `MAX + 1`. Two
     * simultaneous payments would otherwise both read the same number and one
     * invoice would be lost to a unique-key violation.
     *
     * MUST be called inside a transaction with the insert.
     */
    private function nextNumber(CarbonImmutable $at): string
    {
        $fy = $this->financialYear($at);

        DB::table('invoice_sequence')->insertOrIgnore([
            'financial_year' => $fy,
            'next_no' => 1,
            'updated_at' => now(),
        ]);

        DB::update(
            'UPDATE `invoice_sequence`
             SET `next_no` = LAST_INSERT_ID(`next_no`) + 1, `updated_at` = ?
             WHERE `financial_year` = ?',
            [now(), $fy],
        );

        $serial = (int) DB::selectOne('SELECT LAST_INSERT_ID() AS id')->id;

        $prefix = (string) config('app.invoice_prefix', 'FT');
        $short = substr($fy, 2, 2).substr($fy, -2); // 2026-2027 -> 2627

        return sprintf('%s/%s/%06d', $prefix, $short, $serial);
    }

    /**
     * Indian FY: 1 April to 31 March. April 2026 and January 2027 are both
     * "2026-2027".
     */
    public function financialYear(CarbonImmutable $at): string
    {
        $start = $at->month >= 4 ? $at->year : $at->year - 1;

        return sprintf('%d-%d', $start, $start + 1);
    }

    /**
     * Frozen copy of who was billed and for what.
     *
     * The plan is snapshot too: renaming "Pro" next year must not change what
     * last year's invoice says was bought.
     *
     * @return array<string, mixed>
     */
    private function snapshot(User $user, ?Subscription $subscription, Payment $payment): array
    {
        $plan = $subscription?->plan;

        return [
            // billing_name first: a business customer is billed as the company,
            // not as the person who happens to hold the login.
            'customer_name' => (string) ($user->billing_name ?: $user->name),
            'customer_email' => (string) $user->email,
            'customer_phone' => $user->phone ? trim(((string) $user->country_code).' '.$user->phone) : null,
            'customer_address' => $user->billing_address,
            'customer_city' => $user->billing_city,
            'customer_postal_code' => $user->billing_postal_code,
            'plan_code' => $plan instanceof Plan ? (string) $plan->code : null,
            'plan_name' => $plan instanceof Plan ? (string) $plan->name : null,
            'plan_interval' => $plan instanceof Plan ? $this->intervalValue($plan) : null,
            'payment_method' => $payment->method,
            'payment_reference' => $payment->gateway_payment_id,
        ];
    }

    private function intervalValue(Plan $plan): ?string
    {
        $interval = $plan->interval;

        if ($interval instanceof \BackedEnum) {
            return (string) $interval->value;
        }

        return $interval === null ? null : (string) $interval;
    }
}
