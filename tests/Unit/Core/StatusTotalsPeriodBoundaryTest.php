<?php

namespace Tests\Unit\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\UsesCodeIgniterModels;

/**
 * The dashboard's "last month" and "last quarter" totals (Mdl_invoice_amounts::get_status_totals and
 * Mdl_quote_amounts::get_status_totals) pinned the year to the current year. In January the last
 * month is December of the previous year, and in the first quarter the last quarter is the fourth
 * quarter of the previous year, so the totals were empty exactly then, while a document from the same
 * month a year earlier would have been counted in the summer. The tests move the database clock
 * (SET SESSION timestamp on the connection the models use) so that they do not depend on the day they run.
 */
final class StatusTotalsPeriodBoundaryTest extends AbstractTestCase
{
    use UsesCodeIgniterModels;

    private object $app;

    protected function setUp(): void
    {
        parent::setUp();
        require_once APPPATH . 'core/Password_Encryption_Trait.php';

        $this->app = $this->bootCodeIgniter();
        // The harness has no language library; trans() only needs line() to return a non-empty string.
        $this->app->lang = new class {
            public function line(string $key): string
            {
                return $key;
            }
        };
        $this->app->load->helper(['date', 'settings', 'trans']);
        $this->app->load->model('settings/mdl_settings');
        $this->app->mdl_settings->load_settings();
        $this->app->load->model(['invoices/mdl_invoices', 'invoices/mdl_invoice_amounts', 'quotes/mdl_quotes', 'quotes/mdl_quote_amounts']);
    }

    protected function tearDown(): void
    {
        $this->app->db->query('SET SESSION timestamp = DEFAULT');
        $this->tearDownCodeIgniter();
        parent::tearDown();
    }

    /**
     * clock, period, dates that must be counted, dates that must be left out
     *
     * @return array<string, array{string, string, list<string>, list<string>}>
     */
    public static function periods(): array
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

    /**
     * @param list<string> $counted
     * @param list<string> $left_out
     */
    #[Test]
    #[DataProvider('periods')]
    public function it_totals_the_invoices_of_the_right_period(string $clock, string $period, array $counted, array $left_out): void
    {
        /* Arrange */
        $client = $this->seedClient();
        foreach ($counted as $date) {
            $this->seedInvoice($client, ['invoice_status_id' => 2, 'invoice_date_created' => $date], ['invoice_balance' => '100.00', 'invoice_total' => '100.00']);
        }
        foreach ($left_out as $date) {
            $this->seedInvoice($client, ['invoice_status_id' => 2, 'invoice_date_created' => $date], ['invoice_balance' => '7.00', 'invoice_total' => '7.00']);
        }
        $this->freezeClock($clock);

        /* Act */
        $totals = $this->app->mdl_invoice_amounts->get_status_totals($period);

        /* Assert: only the documents of the period, none of the others, in the sent status */
        self::assertEquals(count($counted), $totals[2]['num_total']);
        self::assertEquals(100 * count($counted), $totals[2]['sum_total']);
        self::assertEquals(2, $totals[2]['invoice_status_id']);
    }

    /**
     * @param list<string> $counted
     * @param list<string> $left_out
     */
    #[Test]
    #[DataProvider('periods')]
    public function it_totals_the_quotes_of_the_right_period(string $clock, string $period, array $counted, array $left_out): void
    {
        /* Arrange */
        $client = $this->seedClient();
        foreach ($counted as $date) {
            $this->seedQuote($client, $date, '100.00');
        }
        foreach ($left_out as $date) {
            $this->seedQuote($client, $date, '7.00');
        }
        $this->freezeClock($clock);

        /* Act */
        $totals = $this->app->mdl_quote_amounts->get_status_totals($period);

        /* Assert */
        self::assertEquals(count($counted), $totals[2]['num_total']);
        self::assertEquals(100 * count($counted), $totals[2]['sum_total']);
        self::assertEquals(2, $totals[2]['quote_status_id']);
    }

    #[Test]
    public function it_keeps_this_month_and_this_year_on_the_current_year_in_january(): void
    {
        /* Arrange: positive control, the periods that were already right must stay right */
        $client = $this->seedClient();
        $this->seedInvoice($client, ['invoice_status_id' => 2, 'invoice_date_created' => '2027-01-05'], ['invoice_balance' => '100.00']);
        $this->seedInvoice($client, ['invoice_status_id' => 2, 'invoice_date_created' => '2026-12-05'], ['invoice_balance' => '7.00']);
        $this->seedQuote($client, '2027-01-05', '100.00');
        $this->seedQuote($client, '2026-12-05', '7.00');
        $this->freezeClock('2027-01-15 12:00:00');

        /* Act */
        $invoiceMonth = $this->app->mdl_invoice_amounts->get_status_totals('this-month');
        $invoiceYear  = $this->app->mdl_invoice_amounts->get_status_totals('this-year');
        $quoteMonth   = $this->app->mdl_quote_amounts->get_status_totals('this-month');
        $lastYear     = $this->app->mdl_quote_amounts->get_status_totals('last-year');

        /* Assert */
        self::assertEquals(100, $invoiceMonth[2]['sum_total']);
        self::assertEquals(100, $invoiceYear[2]['sum_total']);
        self::assertEquals(100, $quoteMonth[2]['sum_total']);
        self::assertEquals(7, $lastYear[2]['sum_total']);
    }

    private function freezeClock(string $datetime): void
    {
        $this->app->db->query('SET SESSION timestamp = UNIX_TIMESTAMP(' . $this->app->db->escape($datetime) . ')');
        $now = $this->app->db->query('SELECT NOW() AS now_value')->row()->now_value;
        self::assertSame($datetime, $now, 'the database clock must be frozen for the periods to be deterministic');
    }

    private function seedQuote(int $clientId, string $created, string $total): int
    {
        $quoteId = $this->databaseInsert('ip_quotes', [
            'user_id'             => 1,
            'client_id'           => $clientId,
            'invoice_id'          => 0,
            'invoice_group_id'    => 1,
            'quote_status_id'     => 2,
            'quote_date_created'  => $created,
            'quote_date_modified' => $created . ' 00:00:00',
            'quote_date_expires'  => date('Y-m-d', strtotime($created . ' +30 days')),
            'quote_number'        => 'Q-' . bin2hex(random_bytes(4)),
            'quote_url_key'       => bin2hex(random_bytes(16)),
        ]);
        $this->databaseInsert('ip_quote_amounts', [
            'quote_id' => $quoteId, 'quote_item_subtotal' => $total, 'quote_item_tax_total' => '0.00', 'quote_tax_total' => '0.00', 'quote_total' => $total,
        ]);

        return $quoteId;
    }
}
