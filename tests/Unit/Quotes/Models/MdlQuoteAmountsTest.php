<?php

namespace Tests\Unit\Quotes\Models;

use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\FreezesDatabaseClock;
use Tests\Concerns\UsesCodeIgniterModels;
use Tests\Support\StatusTotalPeriods;

/**
 * Mdl_quote_amounts, run in process against the test database.
 */
final class MdlQuoteAmountsTest extends AbstractTestCase
{
    use FreezesDatabaseClock;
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
        $this->app->load->model(['quotes/mdl_quotes', 'quotes/mdl_quote_amounts']);
    }

    protected function tearDown(): void
    {
        $this->releaseDatabaseClock($this->app->db);
        $this->tearDownCodeIgniter();
        parent::tearDown();
    }

    /*
     * get_status_totals(): "last month" and "last quarter" pinned the year to the current year, so the
     * totals were empty in January and in the first quarter, and a document from the same month a year
     * earlier would have been counted in the summer.
     */

    /**
     * @param list<string> $counted
     * @param list<string> $left_out
     */
    #[Test]
    #[DataProviderExternal(StatusTotalPeriods::class, 'lastMonthAndLastQuarter')]
    public function it_totals_the_quotes_of_the_right_period(string $clock, string $period, array $counted, array $left_out): void
    {
        /* Arrange */
        foreach ($counted as $date) {
            $this->seedQuoteWithTotal($date, '100.00');
        }
        foreach ($left_out as $date) {
            $this->seedQuoteWithTotal($date, '7.00');
        }
        $this->freezeDatabaseClock($this->app->db, $clock);

        /* Act */
        $totals = $this->app->mdl_quote_amounts->get_status_totals($period);

        /* Assert: only the quotes of the period, none of the others, in the sent status */
        self::assertEquals(count($counted), $totals[2]['num_total']);
        self::assertEquals(100 * count($counted), $totals[2]['sum_total']);
        self::assertEquals(2, $totals[2]['quote_status_id']);
    }

    #[Test]
    public function it_keeps_this_month_and_last_year_on_the_right_year_in_january(): void
    {
        /* Arrange: positive control, the periods that were already right must stay right */
        $this->seedQuoteWithTotal('2027-01-05', '100.00');
        $this->seedQuoteWithTotal('2026-12-05', '7.00');
        $this->freezeDatabaseClock($this->app->db, '2027-01-15 12:00:00');

        /* Act */
        $month    = $this->app->mdl_quote_amounts->get_status_totals('this-month');
        $lastYear = $this->app->mdl_quote_amounts->get_status_totals('last-year');

        /* Assert */
        self::assertEquals(100, $month[2]['sum_total']);
        self::assertEquals(7, $lastYear[2]['sum_total']);
    }

    private function seedQuoteWithTotal(string $created, string $total): int
    {
        $quoteId = $this->seedQuote(['quote_status_id' => 2, 'quote_date_created' => $created]);
        $this->databaseInsert('ip_quote_amounts', [
            'quote_id' => $quoteId, 'quote_item_subtotal' => $total, 'quote_item_tax_total' => '0.00', 'quote_tax_total' => '0.00', 'quote_total' => $total,
        ]);

        return $quoteId;
    }

    /** @param array<string, mixed> $overrides */
    private function seedQuote(array $overrides = []): int
    {
        return $this->databaseInsert('ip_quotes', array_merge([
            'user_id'             => 1,
            'client_id'           => $this->seedClient(),
            'invoice_id'          => 0,
            'invoice_group_id'    => 1,
            'quote_status_id'     => 1,
            'quote_date_created'  => '2026-01-01',
            'quote_date_modified' => '2026-01-01 00:00:00',
            'quote_date_expires'  => '2026-01-31',
            'quote_number'        => 'Q-' . bin2hex(random_bytes(4)),
            'quote_url_key'       => bin2hex(random_bytes(16)),
        ], $overrides));
    }
}
