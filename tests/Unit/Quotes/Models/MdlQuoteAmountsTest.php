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

    private ?array $configBackup = null;

    protected function setUp(): void
    {
        parent::setUp();
        require_once APPPATH . 'core/Password_Encryption_Trait.php';

        $this->configBackup = $GLOBALS['unitCiConfig'] ?? null;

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
        $this->app->mdl_settings->settings['tax_rate_decimal_places'] = '2';
        $this->app->load->model(['quotes/mdl_quotes', 'quotes/mdl_quote_amounts', 'quotes/mdl_quote_tax_rates']);
    }

    protected function tearDown(): void
    {
        $this->releaseDatabaseClock($this->app->db);
        $GLOBALS['unitCiConfig'] = $this->configBackup ?? [];
        $this->tearDownCodeIgniter();
        parent::tearDown();
    }

    /*
     * calculate() and calculate_quote_taxes() turn the item amounts of a quote into the stored totals, in
     * two modes: the legacy calculation (item discounts and the quote discount applied to the total,
     * quote-level tax rates honoured) and the current one (a global discount spread over the items,
     * quote-level tax rates ignored). Every expectation is worked out by hand from the seeded rows:
     * item A = 100.00 + 21.00 tax, item B = 50.00 with a 10.00 item discount and no tax.
     */

    #[Test]
    public function it_stores_item_totals_with_the_item_discount_taken_off_in_legacy_mode(): void
    {
        /* Arrange */
        $quoteId = $this->seedQuoteWithItems();
        $this->legacy(true);

        /* Act */
        $this->app->mdl_quote_amounts->calculate($quoteId, ['item' => 0]);

        /* Assert: 150 - 10 discount = 140 subtotal, 21 tax, nothing at quote level */
        $this->assertAmounts($quoteId, subtotal: '140.00', itemTax: '21.00', quoteTax: '0.00', total: '161.00');
    }

    #[Test]
    public function it_applies_the_quote_discount_amount_before_the_percentage_in_legacy_mode(): void
    {
        /* Arrange */
        $quoteId = $this->seedQuoteWithItems(['quote_discount_amount' => '11.00', 'quote_discount_percent' => '10.00']);
        $this->legacy(true);

        /* Act */
        $this->app->mdl_quote_amounts->calculate($quoteId, ['item' => 0]);

        /* Assert: 161 - 11 = 150, minus 10% of 150 = 135 */
        $this->assertAmounts($quoteId, subtotal: '140.00', itemTax: '21.00', quoteTax: '0.00', total: '135.00');
    }

    #[Test]
    public function it_adds_a_quote_tax_rate_on_the_subtotal_only_when_it_does_not_include_the_item_tax(): void
    {
        /* Arrange */
        $quoteId   = $this->seedQuoteWithItems();
        $taxRateId = $this->seedTaxRate('Service', '10.00');
        $rowId     = $this->seedQuoteTaxRate($quoteId, $taxRateId, 0);
        $this->legacy(true);

        /* Act */
        $this->app->mdl_quote_amounts->calculate($quoteId, ['item' => 0]);

        /* Assert: 10% of 140 = 14.00; 140 + 21 + 14 = 175 */
        self::assertSame('14.00', $this->quoteTaxRateAmount($rowId));
        $this->assertAmounts($quoteId, subtotal: '140.00', itemTax: '21.00', quoteTax: '14.00', total: '175.00');
    }

    #[Test]
    public function it_adds_a_quote_tax_rate_on_subtotal_plus_item_tax_when_it_includes_the_item_tax(): void
    {
        /* Arrange */
        $quoteId   = $this->seedQuoteWithItems();
        $taxRateId = $this->seedTaxRate('Service', '10.00');
        $rowId     = $this->seedQuoteTaxRate($quoteId, $taxRateId, 1);
        $this->legacy(true);

        /* Act */
        $this->app->mdl_quote_amounts->calculate($quoteId, ['item' => 0]);

        /* Assert: 10% of (140 + 21) = 16.10; 140 + 21 + 16.10 = 177.10 */
        self::assertSame('16.10', $this->quoteTaxRateAmount($rowId));
        $this->assertAmounts($quoteId, subtotal: '140.00', itemTax: '21.00', quoteTax: '16.10', total: '177.10');
    }

    #[Test]
    public function it_sums_several_quote_tax_rates_and_discounts_the_total_including_them_in_legacy_mode(): void
    {
        /* Arrange */
        $quoteId = $this->seedQuoteWithItems(['quote_discount_amount' => '0.00', 'quote_discount_percent' => '20.00']);
        $first   = $this->seedQuoteTaxRate($quoteId, $this->seedTaxRate('Service', '10.00'), 0);
        $second  = $this->seedQuoteTaxRate($quoteId, $this->seedTaxRate('Levy', '5.00'), 1);
        $this->legacy(true);

        /* Act */
        $this->app->mdl_quote_amounts->calculate($quoteId, ['item' => 0]);

        /* Assert: 14.00 + 8.05 = 22.05 tax; (140 + 21 + 22.05) = 183.05; minus 20% (36.61) = 146.44 */
        self::assertSame('14.00', $this->quoteTaxRateAmount($first));
        self::assertSame('8.05', $this->quoteTaxRateAmount($second));
        $this->assertAmounts($quoteId, subtotal: '140.00', itemTax: '21.00', quoteTax: '22.05', total: '146.44');
    }

    #[Test]
    public function it_takes_the_global_discount_off_the_subtotal_and_ignores_quote_tax_rates_in_current_mode(): void
    {
        /* Arrange */
        $quoteId = $this->seedQuoteWithItems(['quote_discount_amount' => '11.00', 'quote_discount_percent' => '10.00']);
        $rowId   = $this->seedQuoteTaxRate($quoteId, $this->seedTaxRate('Service', '10.00'), 0);
        $this->legacy(false);

        /* Act */
        $this->app->mdl_quote_amounts->calculate($quoteId, ['item' => 5]);

        /* Assert: 150 - 10 - 5 = 135 subtotal, 21 tax, total 156; the quote discount columns and the quote tax rate are not used */
        $this->assertAmounts($quoteId, subtotal: '135.00', itemTax: '21.00', quoteTax: '0.00', total: '156.00');
        self::assertSame('0.00', $this->quoteTaxRateAmount($rowId), 'a stored quote tax rate row must not be recalculated in current mode');
    }

    #[Test]
    public function it_updates_the_existing_amounts_row_instead_of_adding_a_second_one(): void
    {
        /* Arrange */
        $quoteId = $this->seedQuoteWithItems();
        $this->legacy(true);

        /* Act */
        $this->app->mdl_quote_amounts->calculate($quoteId, ['item' => 0]);
        $this->app->mdl_quote_amounts->calculate($quoteId, ['item' => 0]);

        /* Assert */
        self::assertSame(1, $this->app->db->where('quote_id', $quoteId)->count_all_results('ip_quote_amounts'));
        $this->assertAmounts($quoteId, subtotal: '140.00', itemTax: '21.00', quoteTax: '0.00', total: '161.00');
    }

    #[Test]
    public function it_clears_the_quote_tax_total_when_the_last_quote_tax_rate_is_gone(): void
    {
        /* Arrange: totals that were calculated with a tax rate applied */
        $quoteId = $this->seedQuoteWithItems();
        $rowId   = $this->seedQuoteTaxRate($quoteId, $this->seedTaxRate('Service', '10.00'), 0);
        $this->legacy(true);
        $this->app->mdl_quote_amounts->calculate($quoteId, ['item' => 0]);
        self::assertSame('14.00', $this->amountsRow($quoteId)->quote_tax_total);
        $this->app->db->where('quote_tax_rate_id', $rowId)->delete('ip_quote_tax_rates');

        /* Act */
        $this->app->mdl_quote_amounts->calculate($quoteId, ['item' => 0]);

        /* Assert */
        $this->assertAmounts($quoteId, subtotal: '140.00', itemTax: '21.00', quoteTax: '0.00', total: '161.00');
    }

    #[Test]
    public function it_does_not_touch_the_tax_rates_or_amounts_of_another_quote(): void
    {
        /* Arrange */
        $quoteId = $this->seedQuoteWithItems();
        $other   = $this->seedQuoteWithItems();
        $rowId   = $this->seedQuoteTaxRate($other, $this->seedTaxRate('Service', '10.00'), 0);
        $this->legacy(true);

        /* Act */
        $this->app->mdl_quote_amounts->calculate($quoteId, ['item' => 0]);

        /* Assert: the other quote has no amounts row and an untouched tax rate row */
        self::assertSame(0, $this->app->db->where('quote_id', $other)->count_all_results('ip_quote_amounts'));
        self::assertSame('0.00', $this->quoteTaxRateAmount($rowId));
        $this->assertAmounts($quoteId, subtotal: '140.00', itemTax: '21.00', quoteTax: '0.00', total: '161.00');
    }

    #[Test]
    public function it_stores_zero_totals_for_a_quote_without_items(): void
    {
        /* Arrange */
        $quoteId = $this->seedQuote();
        $this->legacy(true);

        /* Act */
        $this->app->mdl_quote_amounts->calculate($quoteId, ['item' => 0]);

        /* Assert: SUM() over no rows is NULL, which must not reach the stored totals */
        $row = $this->amountsRow($quoteId);
        self::assertNotNull($row->quote_item_subtotal);
        self::assertNotNull($row->quote_item_tax_total);
        self::assertNotNull($row->quote_total);
        $this->assertAmounts($quoteId, subtotal: '0.00', itemTax: '0.00', quoteTax: '0.00', total: '0.00');
    }

    #[Test]
    public function it_derives_the_global_discount_from_the_difference_between_subtotal_and_total(): void
    {
        /* Arrange: item totals that were stored after a 5.00 global discount: 150 subtotal, 10 item discount, 21 tax */
        $quoteId = $this->seedQuote();
        $this->seedItem($quoteId, 100, 21, 121, 0);
        $this->seedItem($quoteId, 50, 0, 35, 10);

        /* Act */
        $discount = $this->app->mdl_quote_amounts->get_global_discount($quoteId);

        /* Assert: 150 - (156 - 21 + 10) = 5 */
        self::assertEquals(5, $discount);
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

    private function legacy(bool $on): void
    {
        $GLOBALS['unitCiConfig'] = array_merge($GLOBALS['unitCiConfig'] ?? [], ['legacy_calculation' => $on]);
    }

    private function assertAmounts(int $quoteId, string $subtotal, string $itemTax, string $quoteTax, string $total): void
    {
        $row = $this->amountsRow($quoteId);
        self::assertSame($subtotal, $row->quote_item_subtotal, 'quote_item_subtotal');
        self::assertSame($itemTax, $row->quote_item_tax_total, 'quote_item_tax_total');
        self::assertSame($quoteTax, $row->quote_tax_total, 'quote_tax_total');
        self::assertSame($total, $row->quote_total, 'quote_total');
    }

    private function amountsRow(int $quoteId): object
    {
        $row = $this->app->db->where('quote_id', $quoteId)->get('ip_quote_amounts')->row();
        self::assertNotNull($row, 'calculate() must leave an amounts row for the quote');

        return $row;
    }

    private function quoteTaxRateAmount(int $rowId): string
    {
        return $this->app->db->where('quote_tax_rate_id', $rowId)->get('ip_quote_tax_rates')->row()->quote_tax_rate_amount;
    }

    /** @param array<string, mixed> $quote */
    private function seedQuoteWithItems(array $quote = []): int
    {
        $quoteId = $this->seedQuote($quote);
        $this->seedItem($quoteId, 100, 21, 121, 0);
        $this->seedItem($quoteId, 50, 0, 40, 10);

        return $quoteId;
    }

    private function seedItem(int $quoteId, float $subtotal, float $tax, float $total, float $discount): void
    {
        $itemId = $this->databaseInsert('ip_quote_items', [
            'quote_id' => $quoteId, 'item_tax_rate_id' => 0, 'item_date_added' => '2026-01-01', 'item_name' => 'Line',
            'item_description' => '', 'item_quantity' => '1.00', 'item_price' => (string) $subtotal, 'item_order' => 0,
        ]);
        $this->databaseInsert('ip_quote_item_amounts', [
            'item_id' => $itemId, 'item_subtotal' => (string) $subtotal, 'item_tax_total' => (string) $tax,
            'item_total' => (string) $total, 'item_discount' => (string) $discount,
        ]);
    }

    private function seedTaxRate(string $name, string $percent): int
    {
        return $this->databaseInsert('ip_tax_rates', ['tax_rate_name' => $name, 'tax_rate_percent' => $percent]);
    }

    private function seedQuoteTaxRate(int $quoteId, int $taxRateId, int $includeItemTax): int
    {
        return $this->databaseInsert('ip_quote_tax_rates', [
            'quote_id' => $quoteId, 'tax_rate_id' => $taxRateId, 'include_item_tax' => $includeItemTax, 'quote_tax_rate_amount' => '0.00',
        ]);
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
