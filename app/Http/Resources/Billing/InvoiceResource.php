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
 * An invoice for a subscription payment. No tax: the business is not
 * GST-registered, so the amount is exactly what was paid.
 *
 * @property Invoice $resource
 */
#[SchemaName('Invoice')]
final class InvoiceResource extends JsonResource
{
    /**
     * Snapshot keys a client may see. A whitelist, so that whatever is added
     * to the snapshot later is private until somebody decides otherwise.
     */
    private const DETAIL_KEYS = [
        'customer_name', 'customer_email', 'customer_address', 'customer_city',
        'customer_postal_code', 'plan_name', 'plan_interval', 'payment_method',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $details = (array) ($this->resource->billing_details ?? []);

        return [
            'uuid' => (string) $this->resource->uuid,
            'invoice_number' => (string) $this->resource->invoice_number,
            'amount' => (string) $this->resource->amount,
            'total_amount' => (string) $this->resource->total_amount,
            'currency_code' => (string) $this->resource->currency_code,
            'status' => $this->resource->status->value,
            'issued_at' => $this->resource->issued_at,
            'paid_at' => $this->resource->paid_at,
            // The snapshot taken at issue time, never a live join — a user
            // editing their address must not rewrite last year's records.
            'billing_details' => array_intersect_key($details, array_flip(self::DETAIL_KEYS)),
            /*
             * The invoice as a printable web page, signed and short-lived. The
             * web app opens it in a new tab with `#print` and the browser saves
             * the PDF. The phone uses the bearer `/download` endpoint instead,
             * which returns the same HTML for expo-print.
             *
             * Thirty minutes, re-minted every time the invoice list is fetched.
             */
            'download_url' => URL::temporarySignedRoute(
                'billing.invoices.download.signed',
                CarbonImmutable::now()->addMinutes(30),
                ['invoice' => $this->resource->uuid],
            ),
        ];
    }
}
