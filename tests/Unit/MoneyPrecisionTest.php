<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Money;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `App\Support\Money` — the arithmetic every rupee in this product passes
 * through.
 *
 * Extends PHPUnit's TestCase directly, not Laravel's: none of this needs a
 * database, an application container or a migration run, and keeping it out of
 * the Feature suite means it stays fast enough to run on every save.
 *
 * ── What these tests are actually defending against ─────────────────────────
 *
 * Floating point. `0.1 + 0.2 !== 0.3` is a curiosity in most software and a
 * defect in a cashbook: a shopkeeper who records a hundred small sales and
 * finds their total off by four paise does not conclude the computer has
 * rounding limitations, they conclude the app lost their money.
 *
 * Every case below is one that a float implementation gets wrong.
 */
final class MoneyPrecisionTest extends TestCase
{
    /* ---------------------------------------------------------------- add */

    #[Test]
    public function it_adds_without_binary_floating_point_error(): void
    {
        // The canonical example. `0.1 + 0.2` in floats is 0.30000000000000004.
        $this->assertSame('0.3000', Money::add('0.1', '0.2'));
    }

    #[Test]
    public function it_survives_a_thousand_additions_of_a_recurring_value(): void
    {
        /*
         * 0.07 has no exact binary representation. Added a thousand times as a
         * float the error is visible; through bcmath the result is exact.
         *
         * This is the shape of a real ledger — many small entries — which is
         * why it is asserted rather than assumed.
         */
        $total = Money::ZERO;

        for ($i = 0; $i < 1000; $i++) {
            $total = Money::add($total, '0.07');
        }

        $this->assertSame('70.0000', $total);
    }

    #[Test]
    public function it_handles_amounts_larger_than_float_precision(): void
    {
        // Beyond 2^53 a float silently loses integer precision. DECIMAL(18,4)
        // holds this exactly, and so must the arithmetic.
        $this->assertSame('99999999999999.9999', Money::add('99999999999999.9998', '0.0001'));
    }

    /* ---------------------------------------------------------------- sub */

    #[Test]
    public function it_subtracts_to_exactly_zero(): void
    {
        $result = Money::sub('0.3', '0.1');
        $result = Money::sub($result, '0.2');

        $this->assertTrue(Money::isZero($result), "Expected zero, got {$result}");
    }

    #[Test]
    public function it_produces_negative_values_rather_than_clamping(): void
    {
        /*
         * Overdraft is a POLICY decision made in EntryService, not an
         * arithmetic one. Money must be able to represent a negative balance,
         * or an account with overdraft enabled could not be modelled at all.
         */
        $result = Money::sub('100', '250.5');

        $this->assertSame('-150.5000', $result);
        $this->assertTrue(Money::isNegative($result));
    }

    /* -------------------------------------------------------- comparison */

    #[Test]
    public function equality_is_by_value_not_by_string(): void
    {
        // '10' and '10.0000' are the same amount and different strings. A `===`
        // comparison anywhere in the app would get this wrong.
        $this->assertTrue(Money::equals('10', '10.0000'));
        $this->assertTrue(Money::equals('10.00', '10'));
        $this->assertFalse(Money::equals('10.0001', '10'));
    }

    #[Test]
    public function comparison_orders_correctly_across_scales(): void
    {
        $this->assertSame(1, Money::compare('10.0001', '10'));
        $this->assertSame(-1, Money::compare('9.9999', '10'));
        $this->assertSame(0, Money::compare('10.00', '10.0000'));
    }

    #[Test]
    public function it_compares_beyond_four_decimal_places_by_truncating_not_rounding(): void
    {
        /*
         * Scale is 4. A fifth decimal place is not "nearly a paisa", it is
         * outside what the column can store — so it is discarded, not rounded
         * up into a value the database would then disagree with.
         */
        $this->assertTrue(Money::equals('10.00001', '10.0000'));
    }

    /* --------------------------------------------------------- normalise */

    #[Test]
    #[DataProvider('scientificNotationProvider')]
    public function it_rejects_scientific_notation(string $input): void
    {
        /*
         * `(string) 1e5` is `1.0E+5`, and bcmath reads that as 1. An amount
         * that arrives in exponent form — from a JSON float, a spreadsheet
         * paste, a JS client — must be REFUSED, not silently turned into a
         * hundred-thousandth of itself.
         */
        $this->expectException(InvalidArgumentException::class);

        Money::normalise($input);
    }

    /** @return array<string, array{string}> */
    public static function scientificNotationProvider(): array
    {
        return [
            'lowercase e' => ['1e5'],
            'uppercase E' => ['1E5'],
            'signed exponent' => ['1.5e+10'],
            'negative exponent' => ['2.5e-3'],
        ];
    }

    #[Test]
    public function it_normalises_to_four_decimal_places(): void
    {
        $this->assertSame('10.0000', Money::normalise('10'));
        $this->assertSame('10.5000', Money::normalise('10.5'));
        $this->assertSame('0.0000', Money::normalise(null));
    }

    /* ------------------------------------------------------------- paise */

    #[Test]
    public function it_converts_to_paise_as_an_integer(): void
    {
        // Razorpay takes paise as an int. This is the ONLY place the
        // conversion may happen — a stray `* 100` elsewhere overcharges 100x.
        $this->assertSame(9900, Money::toPaise('99'));
        $this->assertSame(129900, Money::toPaise('1299'));
        $this->assertSame(1, Money::toPaise('0.01'));
    }

    #[Test]
    public function paise_conversion_round_trips(): void
    {
        foreach (['99', '129', '999', '1299', '0.01', '123456.78'] as $amount) {
            $this->assertTrue(
                Money::equals($amount, Money::fromPaise(Money::toPaise($amount))),
                "{$amount} did not survive a paise round trip.",
            );
        }
    }

    #[Test]
    public function it_truncates_sub_paise_amounts_rather_than_rounding_up(): void
    {
        /*
         * Rounding UP here would charge the customer more than the displayed
         * price. Truncating charges them at most a fraction of a paisa less,
         * which is the direction an error should always fall.
         */
        $this->assertSame(9900, Money::toPaise('99.009'));
    }

    /* ------------------------------------------------------------ format */

    #[Test]
    public function it_formats_with_indian_digit_grouping(): void
    {
        // Lakhs and crores group as 1,00,000 — not 100,000. Getting this wrong
        // makes every figure in the app look foreign to the target market.
        $this->assertSame('1,00,000.00', Money::format('100000'));
        $this->assertSame('10,00,000.00', Money::format('1000000'));
    }

    #[Test]
    public function display_formatting_truncates_rather_than_rounding(): void
    {
        /*
         * `.789` displays as `.78`, not `.79`.
         *
         * This is `bcadd($value, '0', $decimals)`, which truncates. Asserted
         * explicitly because it is a deliberate choice and an easy thing for
         * someone to "fix" into rounding: a displayed figure should never be
         * larger than the stored one, or a user reading two decimal places will
         * add up a column and find it a paisa over what the app says.
         */
        $this->assertSame('1,23,456.78', Money::format('123456.789'));
        $this->assertSame('0.99', Money::format('0.999'));
    }

    #[Test]
    public function it_formats_negative_amounts_with_the_sign_outside_the_grouping(): void
    {
        $this->assertSame('-1,00,000.00', Money::format('-100000'));
    }

    /* --------------------------------------------------------------- sum */

    #[Test]
    public function sum_of_an_empty_set_is_zero_not_null(): void
    {
        $this->assertSame('0.0000', Money::sum([]));
    }

    #[Test]
    public function sum_matches_repeated_addition(): void
    {
        $values = ['10.05', '20.10', '0.85', '1000', '0.0001'];

        $manual = Money::ZERO;
        foreach ($values as $value) {
            $manual = Money::add($manual, $value);
        }

        $this->assertTrue(Money::equals($manual, Money::sum($values)));
    }

    /* --------------------------------------------------------- GST split */

    #[Test]
    public function gst_split_reconciles_to_the_original_total(): void
    {
        /*
         * Prices are GST-INCLUSIVE, so the taxable value is backed out and the
         * tax is the REMAINDER. Computing both independently
         * (`taxable = total / 1.18`, `tax = taxable * 0.18`) produces halves
         * that miss the total by a paisa — and an invoice whose parts do not
         * add up is a rejected filing.
         *
         * This mirrors InvoiceService::split() and asserts the property that
         * matters: the pieces always sum back to the whole.
         */
        foreach (['99', '999', '129', '1299', '1', '0.01', '12345.67'] as $total) {
            $divisor = Money::add('1', Money::div('18', '100'));
            $taxable = Money::div($total, $divisor);
            $tax = Money::sub($total, $taxable);

            $this->assertTrue(
                Money::equals(Money::add($taxable, $tax), $total),
                "GST split of {$total} does not reconcile: {$taxable} + {$tax}",
            );
        }
    }

    /* ------------------------------------------------------------- misc */

    #[Test]
    public function abs_and_negate_are_inverses_for_non_zero_values(): void
    {
        $this->assertSame('150.5000', Money::abs('-150.5'));
        $this->assertSame('-150.5000', Money::negate('150.5'));
        $this->assertTrue(Money::equals('150.5', Money::abs(Money::negate('150.5'))));
    }

    #[Test]
    public function zero_is_neither_positive_nor_negative(): void
    {
        $this->assertTrue(Money::isZero('0'));
        $this->assertTrue(Money::isZero('0.0000'));
        $this->assertFalse(Money::isPositive('0'));
        $this->assertFalse(Money::isNegative('0'));
    }

    #[Test]
    public function multiplication_and_division_hold_scale(): void
    {
        $this->assertTrue(Money::equals('300', Money::mul('100', '3')));
        $this->assertTrue(Money::equals('33.3333', Money::div('100', '3')));
    }
}
