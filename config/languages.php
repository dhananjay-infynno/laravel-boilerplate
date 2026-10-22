<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| Languages
|------------------------------------------------------------------------------
|
| Every language the product is TRANSLATED into — server messages in
| `resources/lang/{code}`, and the matching dictionaries in both clients
| (`fintrack-rn/lib/i18n`, `fintrack-web/src/lib/i18n`).
|
| ── This list is the CATALOGUE, not what customers see ──────────────────────
|
| An operator chooses which of these are on offer, in Admin → Settings. See
| `AppSetting::EnabledLanguages`. Adding a language here makes it available to
| be enabled; it does not enable it — and it must not be added here before all
| three translation sets exist, or customers get a picker option that renders
| half in English.
|
| `native` is what the picker shows, so a Gujarati speaker looking for their
| language finds "ગુજરાતી", not a word in a script they may not read.
|
| `intl` is the BCP 47 tag for dates and numbers. Every `-IN` tag here formats
| digits as 0–9 by default, which is what a ledger wants.
|
| Same reasoning as `config/currencies.php` for why this is a config array: it
| compiles into the config cache and costs nothing to read.
|
*/

return [

    'fallback' => 'en',

    'catalogue' => [
        'en' => ['name' => 'English', 'native' => 'English', 'intl' => 'en-IN', 'dir' => 'ltr'],
        'hi' => ['name' => 'Hindi', 'native' => 'हिन्दी', 'intl' => 'hi-IN', 'dir' => 'ltr'],
        'gu' => ['name' => 'Gujarati', 'native' => 'ગુજરાતી', 'intl' => 'gu-IN', 'dir' => 'ltr'],
    ],

];
