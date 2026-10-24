<?php

declare(strict_types=1);

/*
| Category names. `system` translates the built-in categories seeded by
| CategorySeeder, keyed by a slug of their English name; a customer's own
| categories are shown exactly as they typed them.
*/

return [
    'created' => 'श्रेणी जोड़ी गई।',
    'updated' => 'श्रेणी का नाम बदला।',
    'deleted' => 'श्रेणी डिलीट हुई।',
    'system_locked' => 'पहले से बनी श्रेणियाँ बदली नहीं जा सकतीं।',
    'too_many' => 'आप अपनी ज़्यादा से ज़्यादा :max श्रेणियाँ बना सकते हैं।',
    'wrong_type' => 'यह श्रेणी इस तरह की एंट्री के लिए नहीं है।',
    'uncategorised' => 'बिना श्रेणी',

    'system' => [
        'sales' => 'बिक्री',
        'customer_payment' => 'ग्राहक से भुगतान',
        'interest_received' => 'मिला ब्याज',
        'loan_received' => 'मिला लोन',
        'refund_received' => 'मिला रिफ़ंड',
        'other_income' => 'अन्य आमदनी',
        'purchase' => 'खरीद',
        'supplier_payment' => 'सप्लायर को भुगतान',
        'salary_wages' => 'वेतन और मज़दूरी',
        'rent' => 'किराया',
        'utilities' => 'बिजली-पानी',
        'transport_fuel' => 'परिवहन और ईंधन',
        'food_tea' => 'खाना और चाय',
        'repairs_maintenance' => 'मरम्मत और रखरखाव',
        'loan_repayment' => 'लोन की किस्त',
        'interest_paid' => 'दिया ब्याज',
        'tax_gst' => 'टैक्स और GST',
        'bank_charges' => 'बैंक शुल्क',
        'rent_advance' => 'किराया एडवांस',
        'marketing' => 'मार्केटिंग',
        'packaging' => 'पैकेजिंग',
        'other_expense' => 'अन्य खर्च',
        'cash_adjustment' => 'नकद समायोजन',
        'opening_balance' => 'शुरुआती बैलेंस',
        'transfer' => 'ट्रांसफर',
    ],
];
