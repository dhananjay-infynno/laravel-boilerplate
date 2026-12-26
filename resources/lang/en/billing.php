<?php

declare(strict_types = 1);

return [

    'no_subscription' => 'You do not have an active subscription.',
    'checkout_created' => 'Checkout ready.',
    'opening_payment' => 'Opening your pending payment.',
    'continue_setup' => 'Set up AutoPay to keep your plan. Nothing is charged until your current period ends.',
    'verified' => 'Payment received. Your subscription is being activated.',
    'verification_failed' => 'We could not verify this payment. If money was debited it will be refunded automatically within 5-7 working days.',
    'plan_changed' => 'Your plan has been updated.',
    'plan_unavailable' => 'That plan is not available.',
    'cancelled' => 'Your subscription has been cancelled.',
    'nothing_to_resume' => 'There is no cancelled subscription to resume.',
    'resumed' => 'Your subscription has been resumed.',
    'invoice_not_found' => 'Invoice not found.',

    /* Renew / checkout refusals — shown to the customer as the error message. */
    /* The billing screen's one sentence (CustomerBillingService::state). */
    'state' => [
        'paused' => 'Your subscription is paused.',
        'ended_on' => 'Your :plan plan ended on :date. Renew to keep adding entries — your data is safe.',
        'ended' => 'Your :plan plan has ended. Renew to keep adding entries — your data is safe.',
        'choose' => 'Choose a plan to start adding entries.',
        'syncing' => 'Your renewal is due — confirming the payment with Razorpay.',
        'renews_on' => 'Renews automatically on :date.',
        'renews_on_amount' => 'Renews automatically on :date for :amount.',
        'renews_on_method' => 'Renews automatically on :date via :method.',
        'renews_on_amount_method' => 'Renews automatically on :date for :amount via :method.',
        'active' => 'Your plan is active and renews automatically.',
        'continues_on' => 'Your plan continues — the next charge is on :date.',
        'continues' => 'Your plan continues without a break.',
        'finish_autopay' => 'Finish setting up AutoPay to keep your plan after :date. Nothing is charged until then.',
        'finish_autopay_nodate' => 'Finish setting up AutoPay to keep your plan after it ends. Nothing is charged until then.',
        'ends_on' => 'Your plan ends on :date. Keep it to continue without a break — you won\'t be charged before then.',
        'ending' => 'Your plan is set to end. Keep it to continue without a break.',
        'past_due' => 'Your renewal payment did not go through. Pay now to keep your plan.',
        'past_due_amount' => 'Your renewal payment of :amount did not go through. Pay now to keep your plan.',
        'past_due_grace' => 'Your renewal payment did not go through. Pay now to keep your plan — you have full access until :date.',
        'past_due_amount_grace' => 'Your renewal payment of :amount did not go through. Pay now to keep your plan — you have full access until :date.',
        'trial_on' => 'Free trial — ends on :date. Subscribe any time; nothing is charged twice.',
        'trial_ended' => 'Your free trial has ended. Subscribe to keep adding entries — your data is safe.',
        'complete' => 'You started subscribing to :plan. Finish the payment to activate it.',
        'a_plan' => 'a plan',
    ],

    'method' => [
        'upi_autopay' => 'UPI AutoPay',
        'card' => 'card',
        'bank_mandate' => 'bank mandate',
    ],

    'status' => [
        'pending' => 'Awaiting payment',
        'trialing' => 'Trialing',
        'active' => 'Active',
        'past_due' => 'Past due',
        'paused' => 'Paused',
        'cancelled' => 'Cancelled',
        'expired' => 'Expired',
    ],

    'payment_status' => [
        'created' => 'Created',
        'authorized' => 'Authorized',
        'captured' => 'Paid',
        'failed' => 'Failed',
        'refunded' => 'Refunded',
        'partially_refunded' => 'Partially refunded',
    ],

    'errors' => [
        'choose_plan' => 'Choose a plan to renew.',
        'in_progress' => 'Your last payment request is still being processed. Please wait a moment.',
        'renews_automatically' => 'Your plan renews automatically on :date — there is nothing to pay now.',
        'nothing_to_renew' => 'There is nothing to renew right now.',
        'just_paid' => 'That payment has just gone through — your plan is active again.',
        'no_link_yet' => 'Razorpay has not issued a payment link for this renewal yet. Try again in a few minutes.',
        'no_plan_to_continue' => 'There is no plan to continue.',
        'no_running_plan' => 'There is no running plan to continue.',
        'only_ending_plan' => 'Only a plan that is set to end can be continued.',
        'past_due' => 'Your last payment did not go through. Pay that invoice to continue — a new subscription would charge you twice.',
        'paused' => 'Your subscription is paused. Contact support to resume it.',
        'set_to_end' => 'Your plan is set to end. Use "Keep my plan" to continue it without a gap.',
        'already_active' => 'You already have an active plan, and it renews automatically. Change plan instead of subscribing again.',
    ],

    /*
     * Dunning emails.
     *
     * Written to be reassuring rather than threatening. A failed UPI mandate in
     * this market is usually a bank issue, not a customer refusing to pay, and
     * an accusatory first email costs more in churn than the invoice is worth.
     */
    'dunning' => [
        'action' => 'Update payment method',
        'reason' => 'Reason given by the bank: :reason',
        'first' => [
            'subject' => 'We could not process your FinTrack payment',
            'line' => 'Your payment did not go through. This is usually a temporary bank issue. We will try again automatically — your data and your access are untouched.',
        ],
        'second' => [
            'subject' => 'Reminder: FinTrack payment still pending',
            'line' => 'We have not been able to collect your subscription payment yet. Your account still works normally, but please check your UPI mandate or update your payment method.',
        ],
        'final' => [
            'subject' => 'Action needed: FinTrack access pauses in :days days',
            'line' => 'We still could not collect your payment. To avoid your account being paused on :date, please update your payment method.',
        ],
        'suspended' => [
            'subject' => 'Your FinTrack account has been paused',
            // The reassurance matters: this is their financial record and the
            // fear of losing it is what generates angry support tickets.
            'line' => 'Your account is paused because we could not collect payment. Nothing has been deleted — every entry is safe, and everything comes back the moment payment succeeds.',
        ],
    ],

    'receipt' => [
        'subject' => 'Your FinTrack receipt :number',
        'line' => 'Thank you. Your payment has been received.',
        'invoice_number' => 'Invoice: :number',
        'amount' => 'Amount paid: :amount',
        'action' => 'View invoice',
        'link_expiry' => 'This link works for :days days. Your invoices are always available in the app under Payments & invoices.',
    ],

    'trial' => [
        'subject' => 'Your FinTrack trial ends in :days days',
        'line' => 'Your free trial ends on :date. Pick a plan to keep adding entries after that.',
        'reassurance' => 'Whatever you decide, your data stays. Even after the trial ends you can still view, search and export everything you have recorded — you just will not be able to add new entries until you subscribe.',
        'action' => 'Choose a plan',
    ],

    'mandate_revoked' => [
        'subject' => 'Your FinTrack auto-pay was cancelled',
        'line' => 'The auto-pay mandate for FinTrack was cancelled from your bank or UPI app, so we can no longer collect payment automatically. Your access continues until :date.',
        'action' => 'Set up payment again',
    ],

];
