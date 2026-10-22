<?php

declare(strict_types=1);

return [

    'created' => 'પાર્ટી ઉમેરાઈ.',
    'updated' => 'પાર્ટી અપડેટ થઈ.',
    'deleted' => 'પાર્ટી ડિલીટ થઈ.',
    'transaction_recorded' => 'નોંધાઈ ગયું.',
    'transaction_deleted' => 'લાઇન ડિલીટ થઈ.',

    'type' => [
        'customer' => 'ગ્રાહક',
        'supplier' => 'સપ્લાયર',
        'other' => 'અન્ય',
    ],

    'direction' => [
        'gave' => 'તમે આપ્યા',
        'got' => 'તમને મળ્યા',
    ],

    'errors' => [
        'only_credit_debit' => 'પાર્ટી ફક્ત આવેલા કે ગયેલા પૈસા સાથે જોડી શકાય, તમારાં પોતાનાં ખાતાં વચ્ચેના ટ્રાન્સફર સાથે નહીં.',
        'currency_mismatch' => 'આ પાર્ટી :party માં છે, પણ ખાતું :account માં છે. :party વાળું ખાતું પસંદ કરો.',
        'linked_to_entry' => 'આ લાઇન રોકડ એન્ટ્રી છે. તેના બદલે એન્ટ્રી ડિલીટ કરો — તેનાથી બંને દૂર થશે.',
    ],

];
