<?php

namespace Tests\Unit\Payments\Helpers;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The integer a payment gateway receives must be the source decimal at the receiving system's declared scale, exactly.
 * A gateway can be handed an integer 100 times too large and divide by 100 when it reads the amount back, so the
 * displayed decimal still matches; only a comparison of the integer itself with the source decimal sees it.
 *
 * tests/Fixtures/money/minor-unit-readback.csv holds one case per row: scale, source decimal, the integer observed at
 * the handoff. The expected verdict of each row is listed in rowVerdicts().
 */
#[Group('payments')]
final class CurrencyHelperTest extends TestCase
{
    protected function setUp(): void
    {
        if ( ! defined('BASEPATH')) {
            define('BASEPATH', dirname(__DIR__, 4) . '/system/');
        }

        require_once dirname(__DIR__, 4) . '/application/helpers/currency_helper.php';
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: int, 3: string}>
     */
    public static function readbackRows(): array
    {
        $verdicts = self::rowVerdicts();
        $rows     = [];

        foreach (self::csvRows(dirname(__DIR__, 3) . '/Fixtures/money/minor-unit-readback.csv', ',') as $index => [$scale, $source, $observed]) {
            $rows['row ' . ($index + 1) . ': scale ' . $scale . ', ' . $source . ' observed as ' . $observed] = [(int) $scale, $source, (int) $observed, $verdicts[$index]];
        }

        return $rows;
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: int}>
     */
    public static function exactConversions(): array
    {
        return [
            'scale 0, whole number'               => ['500', 1, 500],
            'scale 0, trailing zero decimals'     => ['500.00', 1, 500],
            'scale 3 keeps all three decimals'    => ['1.005', 1000, 1005],
            'scale 2 negative keeps its sign'     => ['-14.20', 100, -1420],
            'scale 3 negative'                    => ['-2.500', 1000, -2500],
            'scale 2 fewer decimals than scale'   => ['7.5', 100, 750],
            'scale 2 no decimals'                 => ['12', 100, 1200],
            'zero'                                => ['0.00', 100, 0],
            'negative zero is zero'               => ['-0.00', 100, 0],
            'a float that is the nearest of 1.15' => ['1.15', 100, 115],
            'a value float arithmetic gets wrong' => ['0.29', 100, 29],
            'a large balance'                     => ['9999999999999.99', 100, 999999999999999],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function notRepresentable(): array
    {
        return [
            'three decimals at scale 2'     => ['0.001', 100],
            'half a minor unit rounds up'   => ['19.995', 100],
            'half a minor unit rounds down' => ['19.994', 100],
            'one decimal at scale 0'        => ['500.5', 1],
            'negative below the scale'      => ['-0.001', 100],
            'four decimals at scale 3'      => ['1.0051', 1000],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function malformedAmounts(): array
    {
        return [
            'empty'                   => [''],
            'letters'                 => ['abc'],
            'exponent'                => ['1e3'],
            'thousands separator'     => ['1,000.00'],
            'decimal comma'           => ['14,20'],
            'two points'              => ['1.2.3'],
            'embedded space'          => ['1 2'],
            'sign only'               => ['-'],
            'leading plus then minus' => ['+-5'],
            'more than int range'     => ['99999999999999999999'],
        ];
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: int}>
     */
    public static function decimalCommaRows(): array
    {
        $rows = [];

        foreach (self::csvRows(dirname(__DIR__, 3) . '/Fixtures/money/minor-unit-readback-decimal-comma.csv', ';') as $index => [$scale, $source, $observed]) {
            $rows['row ' . ($index + 1) . ': ' . $source] = [(int) $scale, $source, (int) $observed];
        }

        return $rows;
    }

    #[Test]
    #[DataProvider('readbackRows')]
    public function it_compares_the_handoff_integer_with_the_source_decimal_at_the_declared_scale(int $scale, string $source, int $observed, string $verdict): void
    {
        /* Act */
        $result = minor_units_readback_verdict($observed, $source, 10 ** $scale);

        /* Assert */
        self::assertSame($verdict, $result);
    }

    #[Test]
    public function it_counts_two_matches_two_differences_and_one_unchecked_row_in_the_exercise(): void
    {
        /* Act */
        $counts = array_count_values(array_map(
            static fn (array $row): string => minor_units_readback_verdict($row[2], $row[1], 10 ** $row[0]),
            array_values(self::readbackRows())
        ));

        /* Assert */
        self::assertSame(['differs' => 2, 'match' => 2, 'unchecked' => 1], $counts);
    }

    #[Test]
    #[DataProvider('exactConversions')]
    public function it_converts_a_decimal_to_the_exact_integer_at_the_scale(string $amount, int $multiplier, int $expected): void
    {
        self::assertSame($expected, amount_to_minor_units($amount, $multiplier));
    }

    #[Test]
    #[DataProvider('notRepresentable')]
    public function it_refuses_an_amount_that_is_not_an_integer_at_the_scale_instead_of_rounding_it(string $amount, int $multiplier): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/not exactly representable/');

        amount_to_minor_units($amount, $multiplier);
    }

    #[Test]
    #[DataProvider('malformedAmounts')]
    public function it_refuses_an_amount_that_is_not_a_plain_decimal(string $amount): void
    {
        $this->expectException(InvalidArgumentException::class);

        amount_to_minor_units($amount, 100);
    }

    #[Test]
    #[DataProvider('decimalCommaRows')]
    public function it_does_not_guess_the_meaning_of_a_decimal_comma(int $scale, string $source, int $observed): void
    {
        /* Arrange: "1,005" is one thousand and five or one and five thousandths; only the locale knows, the gateway handoff never sees it. */
        if ( ! str_contains($source, ',')) {
            self::assertSame('differs', minor_units_readback_verdict($observed, $source, 10 ** $scale), 'A plain row is still judged.');

            return;
        }

        /* Act / Assert */
        $this->expectException(InvalidArgumentException::class);

        minor_units_readback_verdict($observed, $source, 10 ** $scale);
    }

    #[Test]
    public function it_accepts_an_int_and_a_float_source_amount_without_float_noise(): void
    {
        self::assertSame(500, amount_to_minor_units(500, 1));
        self::assertSame(1999, amount_to_minor_units(19.99, 100));
        self::assertSame(30, amount_to_minor_units(0.1 + 0.2, 100));
        self::assertSame('match', minor_units_readback_verdict(1999, 19.99, 100));
    }

    #[Test]
    public function it_refuses_a_multiplier_that_is_not_a_power_of_ten(): void
    {
        $this->expectException(InvalidArgumentException::class);

        amount_to_minor_units('10.00', 50);
    }

    #[Test]
    public function it_refuses_a_multiplier_below_one_in_the_verdict_too(): void
    {
        $this->expectException(InvalidArgumentException::class);

        minor_units_readback_verdict(1000, '10.00', 0);
    }

    /**
     * @return list<string>
     */
    private static function rowVerdicts(): array
    {
        return [
            'differs',   // 500 at scale 0 observed as 50000: 100 times too large
            'match',     // 1.005 at scale 3 observed as 1005
            'differs',   // -14.20 at scale 2 observed as 1420: sign flipped
            'unchecked', // 0.001 at scale 2 is not an integer at that scale: never rounded into a verdict
            'match',     // -2.500 at scale 3 observed as -2500
        ];
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function csvRows(string $path, string $separator): array
    {
        $rows  = [];
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertNotFalse($lines, 'The fixture must be readable.');
        array_shift($lines);

        foreach ($lines as $line) {
            $rows[] = str_getcsv($line, $separator, '"', '');
        }

        return $rows;
    }
}
