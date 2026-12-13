<?php

namespace Tests\Support;

/**
 * The period cases shared by the invoice and the quote status totals: the clock, the period asked
 * for, the document dates that belong to it and the dates that do not.
 */
final class StatusTotalPeriods
{
    /**
     * @return array<string, array{string, string, list<string>, list<string>}>
     */
    public static function lastMonthAndLastQuarter(): array
    {
        return [
            'last month in January is December of the year before' => [
                '2027-01-15 12:00:00', 'last-month',
                ['2026-12-01', '2026-12-31'],
                ['2025-12-15', '2027-01-15', '2026-11-30', '2027-02-01'],
            ],
            'last month in March is February of the same year' => [
                '2027-03-10 12:00:00', 'last-month',
                ['2027-02-01', '2027-02-28'],
                ['2026-02-15', '2027-03-10', '2027-01-31'],
            ],
            'last month in the summer stays in the same year' => [
                '2026-08-15 12:00:00', 'last-month',
                ['2026-07-01', '2026-07-31'],
                ['2025-07-15', '2026-08-15', '2026-06-30'],
            ],
            'last quarter in the first quarter is the fourth quarter of the year before' => [
                '2027-02-10 12:00:00', 'last-quarter',
                ['2026-10-01', '2026-12-31'],
                ['2025-11-15', '2027-02-10', '2026-09-30', '2027-04-01'],
            ],
            'last quarter in January is the fourth quarter of the year before' => [
                '2027-01-01 00:30:00', 'last-quarter',
                ['2026-10-01', '2026-12-31'],
                ['2025-10-01', '2027-01-01'],
            ],
            'last quarter in the third quarter is the second quarter of the same year' => [
                '2026-08-15 12:00:00', 'last-quarter',
                ['2026-04-01', '2026-06-30'],
                ['2025-05-15', '2026-08-15', '2026-03-31', '2026-07-01'],
            ],
        ];
    }
}
