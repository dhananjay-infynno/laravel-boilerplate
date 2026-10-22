<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Party messages — the "who owes me" ledger
|--------------------------------------------------------------------------
|
| "Gave" and "got" are from the USER's side: you gave them money or goods
| (they owe you more), you got money or goods from them (they owe you less).
|
*/

return [

    'created' => 'Party added.',
    'updated' => 'Party updated.',
    'deleted' => 'Party deleted.',
    'transaction_recorded' => 'Recorded.',
    'transaction_deleted' => 'Line deleted.',

    'type' => [
        'customer' => 'Customer',
        'supplier' => 'Supplier',
        'other' => 'Other',
    ],

    'direction' => [
        'gave' => 'You gave',
        'got' => 'You got',
    ],

    'errors' => [
        'only_credit_debit' => 'A party can only be linked to money in or money out, not to a transfer between your own accounts.',
        'currency_mismatch' => 'This party is kept in :party, but the account is in :account. Choose an account in :party.',
        'linked_to_entry' => 'This line is a cash entry. Delete the entry instead — that removes both.',
    ],

];
