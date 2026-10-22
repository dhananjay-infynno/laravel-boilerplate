<?php

declare(strict_types=1);

return [

    'created' => 'पार्टी जोड़ी गई।',
    'updated' => 'पार्टी अपडेट हुई।',
    'deleted' => 'पार्टी डिलीट हुई।',
    'transaction_recorded' => 'दर्ज हो गया।',
    'transaction_deleted' => 'लाइन डिलीट हुई।',

    'type' => [
        'customer' => 'ग्राहक',
        'supplier' => 'सप्लायर',
        'other' => 'अन्य',
    ],

    'direction' => [
        'gave' => 'आपने दिए',
        'got' => 'आपको मिले',
    ],

    'errors' => [
        'only_credit_debit' => 'पार्टी केवल आए या गए पैसे से जुड़ सकती है, आपके अपने खातों के बीच ट्रांसफर से नहीं।',
        'currency_mismatch' => 'यह पार्टी :party में है, लेकिन खाता :account में है। :party वाला खाता चुनें।',
        'linked_to_entry' => 'यह लाइन एक नकद एंट्री है। इसकी जगह एंट्री डिलीट करें — उससे दोनों हट जाएँगी।',
    ],

];
