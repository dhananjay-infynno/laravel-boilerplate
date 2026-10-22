<?php

declare(strict_types=1);

/*
 * Credit = જમા, Debit = ઉધાર — the chopda terms a trader already uses.
 */
return [

    'created' => 'એન્ટ્રી નોંધાઈ ગઈ.',
    'updated' => 'એન્ટ્રી અપડેટ થઈ ગઈ.',
    'deleted' => 'એન્ટ્રી ડિલીટ થઈ ગઈ.',

    'type' => [
        'credit_entry' => 'જમા',
        'debit_entry' => 'ઉધાર',
        'account_to_account' => 'ટ્રાન્સફર',
        'external_transfer' => 'બાહ્ય ટ્રાન્સફર',
    ],

    'direction' => [
        'in' => 'આવક',
        'out' => 'જાવક',
    ],

    'status' => [
        'completed' => 'પૂર્ણ',
        'pending' => 'બાકી',
        'accepted' => 'સ્વીકાર્યું',
        'rejected' => 'નકાર્યું',
        'cancelled' => 'રદ',
        'expired' => 'મુદત પૂરી',
    ],

];
