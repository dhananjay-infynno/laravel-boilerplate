<?php

declare(strict_types=1);

namespace App\Http\Resources\Billing;

use App\Models\Invoice;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\SchemaName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

/**
 * A GST invoice.
 *
 * @property Invoice $resource
 */
#[SchemaName('Invoice')]
final class InvoiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => (string) $this->resource->uuid,
            'invoice_number' => (string) $this->resource->invoice_number,
            // Taxable value, tax, and total shown separately because Indian tax
            // law requires the split on the face of the invoice.
            'amount' => (string) $this->resource->amount,
            'tax_amount' => (string) $this->resource->tax_amount,
            'total_amount' => (string) $this->resource->total_amount,
            'currency_code' => (string) $this->resource->currency_code,
            'status' => $this->resource->status->value,
            'issued_at' => $this->resource->issued_at,
            'paid_at' => $this->resource->paid_at,
            // The snapshot taken at issue time, never a live join — a user
            // editing their address must not rewrite last year's tax records.
            'billing_details' => (array) ($this->resource->billing_details ?? []),
            /*
             * A genuinely signed, short-lived URL — the comment used to say so
             * while handing out the bearer-authenticated route, which the OS
             * PDF viewer has no token for. Every "download invoice" tap 401'd.
             *
             * Thirty minutes, re-minted every time the invoice list is fetched.
             */
            'download_url' => $this->resource->pdf_path === null ? null : URL::temporarySignedRoute(
                'billing.invoices.download.signed',
                CarbonImmutable::now()->addMinutes(30),
                ['invoice' => $this->resource->uuid],
            ),
        ];
    }
}
