<?php

declare(strict_types=1);

/*
 * The invoice document — shown on the web, saved as a PDF from the phone.
 *
 * No tax wording anywhere: the business is not GST-registered, and an
 * unregistered business must not print tax on an invoice.
 */
return [
    'title' => 'Invoice',
    'file_name' => 'Invoice :number',
    'number' => 'Invoice no.',
    'issued_on' => 'Invoice date',
    'paid_on' => 'Paid on',
    'status_paid' => 'Paid',
    'billed_by' => 'From',
    'billed_to' => 'Billed to',
    'description' => 'Description',
    'amount' => 'Amount',
    'subtotal' => 'Subtotal',
    'total' => 'Total paid',
    'item_plan' => ':app :plan subscription',
    'item_generic' => ':app subscription',
    'billing_cycle' => 'Billing cycle: :cycle',
    'cycle' => [
        'week' => 'every 7 days',
        'month' => 'monthly',
        'year' => 'yearly',
        'none' => 'one-time',
    ],
    'payment' => 'Payment',
    'payment_method' => 'Method',
    'payment_reference' => 'Reference',
    'method' => [
        'upi' => 'UPI',
        'card' => 'Card',
        'netbanking' => 'Net banking',
        'wallet' => 'Wallet',
        'emandate' => 'Bank e-mandate',
        'nach' => 'NACH',
        'bank_transfer' => 'Bank transfer',
        'other' => 'Online payment',
    ],
    'footer' => 'This is a computer-generated invoice and does not need a signature.',
    'thanks' => 'Thank you for using :app.',
    'download_pdf' => 'Download PDF',
    'toolbar_hint' => 'Choose "Save as PDF" in the print window to download.',
];
