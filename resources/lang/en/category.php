<?php

declare(strict_types=1);

/*
| Category names. `system` translates the built-in categories seeded by
| CategorySeeder, keyed by a slug of their English name; a customer's own
| categories are shown exactly as they typed them.
*/

return [
    'created' => 'Category added.',
    'updated' => 'Category renamed.',
    'deleted' => 'Category deleted.',
    'system_locked' => 'Built-in categories cannot be changed.',
    'too_many' => 'You can have up to :max categories of your own.',
    'wrong_type' => 'This category does not fit this kind of entry.',
    'uncategorised' => 'Uncategorised',

    'system' => [
        'sales' => 'Sales',
        'customer_payment' => 'Customer Payment',
        'interest_received' => 'Interest Received',
        'loan_received' => 'Loan Received',
        'refund_received' => 'Refund Received',
        'other_income' => 'Other Income',
        'purchase' => 'Purchase',
        'supplier_payment' => 'Supplier Payment',
        'salary_wages' => 'Salary & Wages',
        'rent' => 'Rent',
        'utilities' => 'Utilities',
        'transport_fuel' => 'Transport & Fuel',
        'food_tea' => 'Food & Tea',
        'repairs_maintenance' => 'Repairs & Maintenance',
        'loan_repayment' => 'Loan Repayment',
        'interest_paid' => 'Interest Paid',
        'tax_gst' => 'Tax & GST',
        'bank_charges' => 'Bank Charges',
        'rent_advance' => 'Rent Advance',
        'marketing' => 'Marketing',
        'packaging' => 'Packaging',
        'other_expense' => 'Other Expense',
        'cash_adjustment' => 'Cash Adjustment',
        'opening_balance' => 'Opening Balance',
        'transfer' => 'Transfer',
    ],
];
