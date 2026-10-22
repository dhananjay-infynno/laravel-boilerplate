<?php

declare(strict_types=1);

/*
 * Push, in-app and email copy for notifications that are not billing emails.
 * Sent in the recipient's language (`User::preferredLocale()`).
 */
return [

    'transfer' => [
        'the_recipient' => 'The recipient',
        'someone' => 'Someone',
        'received' => [
            'title' => 'Money on its way',
            'body' => ':name wants to send you :amount. Accept to receive it — nothing moves until you do.',
        ],
        'accepted' => [
            'title' => 'Transfer accepted',
            'body' => ':name accepted your :amount transfer. The money has left your account.',
        ],
        'declined' => [
            'title' => 'Transfer declined',
            'body' => ':name declined your :amount transfer. Nothing has left your account.',
        ],
        'expiring' => [
            'title' => 'Transfer expires tomorrow',
            'body' => ':amount from :name is still waiting on you. It lapses in 24 hours if nobody answers.',
        ],
    ],

    'payment_link' => [
        'subject' => 'Action needed: complete your :plan payment',
        'line' => 'Your latest :plan payment of :amount didn\'t go through.',
        'reassurance' => 'Your data is safe. Pay securely on Razorpay to keep adding entries without interruption.',
        'action' => 'Pay :amount',
        'already_paid' => 'If you have already paid, you can ignore this message — it will catch up automatically.',
        'push_title' => 'Payment pending',
        'push_body' => 'Your :plan payment of :amount is due. Tap to pay.',
        'inbox_body' => 'Your :plan payment of :amount is due. Pay here: :url',
    ],

];
