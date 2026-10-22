<?php

declare(strict_types=1);

/*
 * Credit = जमा, Debit = नामे — the bahi-khata terms a shopkeeper already uses.
 */
return [

    'created' => 'एंट्री दर्ज हो गई।',
    'updated' => 'एंट्री अपडेट हो गई।',
    'deleted' => 'एंट्री डिलीट हो गई।',

    'type' => [
        'credit_entry' => 'जमा',
        'debit_entry' => 'नामे',
        'account_to_account' => 'ट्रांसफर',
        'external_transfer' => 'बाहरी ट्रांसफर',
    ],

    'direction' => [
        'in' => 'आया',
        'out' => 'गया',
    ],

    'status' => [
        'completed' => 'पूरा हुआ',
        'pending' => 'लंबित',
        'accepted' => 'स्वीकार किया',
        'rejected' => 'अस्वीकार किया',
        'cancelled' => 'रद्द',
        'expired' => 'समाप्त',
    ],

];
