<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| Currencies
|------------------------------------------------------------------------------
|
| ── Why a config array and not a JSON file ───────────────────────────────────
|
| This is the fastest shape available, not merely a convenient one. `php artisan
| config:cache` compiles every config file into ONE pre-built PHP array that
| opcache then holds in memory — so in production this list costs a single array
| lookup and zero I/O. A JSON file would mean `file_get_contents` plus
| `json_decode` on every request that needed a symbol, and neither is cacheable
| the way config is.
|
| It is also why there is no `moneyphp/money` or `intl` dependency here: the app
| needs a symbol, a name and a grouping rule. That is three strings. Pulling in
| a library to hold three strings adds an upgrade surface to the one part of the
| system that must never surprise anybody.
|
| ── This list is the CATALOGUE, not what customers see ──────────────────────
|
| An operator chooses which of these are on offer, in Admin → Settings. See
| `AppSetting::EnabledCurrencies`. Adding a currency here makes it available to
| be enabled; it does not enable it.
|
| ── `decimals` is the currency's own convention ─────────────────────────────
|
| Entirely separate from `user_settings.decimal_places`, which is a per-customer
| DISPLAY preference. This one records that the yen has no minor unit and the
| dinar has three — used for sensible defaults, never to re-value anything.
|
| `grouping` is 'indian' (1,00,000) or 'western' (100,000). Hand-rolled in both
| clients because `Intl.NumberFormat` takes a float, and money never becomes a
| float in this codebase.
|
*/

return [

    /*
     * The order here is the order the pickers render in. INR leads because this
     * is an Indian product; the rest are alphabetical by code.
     */
    'catalogue' => [

        'INR' => [
            'name' => 'Indian Rupee',
            'symbol' => '₹',
            'decimals' => 2,
            'grouping' => 'indian',
        ],

        'AED' => [
            'name' => 'UAE Dirham',
            'symbol' => 'د.إ',
            'decimals' => 2,
            'grouping' => 'western',
        ],

        'AUD' => [
            'name' => 'Australian Dollar',
            'symbol' => 'A$',
            'decimals' => 2,
            'grouping' => 'western',
        ],

        'BDT' => [
            'name' => 'Bangladeshi Taka',
            'symbol' => '৳',
            'decimals' => 2,
            'grouping' => 'indian',
        ],

        'CAD' => [
            'name' => 'Canadian Dollar',
            'symbol' => 'C$',
            'decimals' => 2,
            'grouping' => 'western',
        ],

        'EUR' => [
            'name' => 'Euro',
            'symbol' => '€',
            'decimals' => 2,
            'grouping' => 'western',
        ],

        'GBP' => [
            'name' => 'Pound Sterling',
            'symbol' => '£',
            'decimals' => 2,
            'grouping' => 'western',
        ],

        'LKR' => [
            'name' => 'Sri Lankan Rupee',
            'symbol' => 'Rs',
            'decimals' => 2,
            'grouping' => 'indian',
        ],

        'NPR' => [
            'name' => 'Nepalese Rupee',
            'symbol' => 'रू',
            'decimals' => 2,
            'grouping' => 'indian',
        ],

        'PKR' => [
            'name' => 'Pakistani Rupee',
            'symbol' => '₨',
            'decimals' => 2,
            'grouping' => 'indian',
        ],

        'SAR' => [
            'name' => 'Saudi Riyal',
            'symbol' => '﷼',
            'decimals' => 2,
            'grouping' => 'western',
        ],

        'SGD' => [
            'name' => 'Singapore Dollar',
            'symbol' => 'S$',
            'decimals' => 2,
            'grouping' => 'western',
        ],

        'USD' => [
            'name' => 'US Dollar',
            'symbol' => '$',
            'decimals' => 2,
            'grouping' => 'western',
        ],
    ],

    /*
     * The floor.
     *
     * Enabled whatever the operator does, because an account row already
     * carries `currency_code` and turning the last currency off would leave
     * every existing account pointing at something the pickers refuse to show.
     * `Currency::enabled()` forces this back into the list.
     */
    'fallback' => 'INR',
];
