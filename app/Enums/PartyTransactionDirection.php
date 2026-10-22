<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * One row of a party's ledger, from the USER's side.
 *
 *   Gave — you gave them money or goods. They owe you more.  (+)
 *   Got  — you got money or goods from them. They owe you less. (−)
 *
 * The same two words Khatabook taught this market; a positive balance reads
 * "you will get", a negative one "you will give".
 */
enum PartyTransactionDirection: string
{
    case Gave = 'gave';
    case Got = 'got';

    public function label(): string
    {
        return (string) __('party.direction.'.$this->value);
    }

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
