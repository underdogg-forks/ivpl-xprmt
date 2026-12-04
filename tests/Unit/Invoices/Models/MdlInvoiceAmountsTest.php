<?php

namespace Tests\Unit\Invoices\Models;

use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\FreezesDatabaseClock;
use Tests\Concerns\UsesCodeIgniterModels;
use Tests\Support\StatusTotalPeriods;

/**
 * Mdl_invoice_amounts, run in process against the test database.
 */
final class MdlInvoiceAmountsTest extends AbstractTestCase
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
        $this->app->load->model(['invoices/mdl_invoices', 'invoices/mdl_invoice_amounts']);
    }

    protected function tearDown(): void
    {
        $this->releaseDatabaseClock($this->app->db);
        $this->tearDownCodeIgniter();
        parent::tearDown();
    }

    /*
     * calculate(), GHSA-jvcw-w8pr-j92c: a negative total is refused for a regular invoice. The callers
     * read the refusal from the returned boolean and from negative_total_refused; the HTTP-level tests
     * only look at the stored amounts, so a guard that stored nothing but reported success went unnoticed.
     */

    #[Test]
    public function it_reports_a_refusal_for_a_negative_total_on_a_regular_invoice(): void
    {
        /* Arrange */
        $invoiceId = $this->seedInvoice($this->seedClient());
        $this->seedItem($invoiceId, '-500.00');
        $model = $this->app->mdl_invoice_amounts;

        /* Act */
        $result = $model->calculate($invoiceId, ['item' => 0.0, 'amount' => 0.0]);

        /* Assert */
        self::assertFalse($result);
        self::assertTrue($model->negative_total_refused);
    }

    #[Test]
    public function it_reports_success_and_stores_the_amounts_for_a_positive_total(): void
    {
        /* Arrange: positive control, same shape with a positive line */
        $invoiceId = $this->seedInvoice($this->seedClient());
        $this->seedItem($invoiceId, '500.00');
        $model = $this->app->mdl_invoice_amounts;

        /* Act */
        $result = $model->calculate($invoiceId, ['item' => 0.0, 'amount' => 0.0]);

        /* Assert */
        self::assertTrue($result);
        self::assertFalse($model->negative_total_refused);
        $this->assertDatabaseHas('ip_invoice_amounts', ['invoice_id' => $invoiceId, 'invoice_total' => '500.00']);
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
        $this->freezeDatabaseClock($this->app->db, $clock);

        /* Act */
        $totals = $this->app->mdl_invoice_amounts->get_status_totals($period);

        /* Assert: only the invoices of the period, none of the others, in the sent status */
        self::assertEquals(count($counted), $totals[2]['num_total']);
        self::assertEquals(100 * count($counted), $totals[2]['sum_total']);
        self::assertEquals(2, $totals[2]['invoice_status_id']);
    }

    #[Test]
    public function it_keeps_this_month_and_this_year_on_the_current_year_in_january(): void
    {
        /* Arrange: positive control, the periods that were already right must stay right */
        $client = $this->seedClient();
        $this->seedInvoice($client, ['invoice_status_id' => 2, 'invoice_date_created' => '2027-01-05'], ['invoice_balance' => '100.00']);
        $this->seedInvoice($client, ['invoice_status_id' => 2, 'invoice_date_created' => '2026-12-05'], ['invoice_balance' => '7.00']);
        $this->freezeDatabaseClock($this->app->db, '2027-01-15 12:00:00');

        /* Act */
        $month = $this->app->mdl_invoice_amounts->get_status_totals('this-month');
        $year  = $this->app->mdl_invoice_amounts->get_status_totals('this-year');

        /* Assert */
        self::assertEquals(100, $month[2]['sum_total']);
        self::assertEquals(100, $year[2]['sum_total']);
    }

    private function seedItem(int $invoiceId, string $subtotal): void
    {
        $itemId = $this->databaseInsert('ip_invoice_items', [
            'invoice_id' => $invoiceId, 'item_name' => 'Line', 'item_description' => '', 'item_quantity' => '1', 'item_price' => $subtotal,
            'item_order' => 1, 'item_date_added' => date('Y-m-d'),
        ]);
        $this->databaseInsert('ip_invoice_item_amounts', [
            'item_id' => $itemId, 'item_subtotal' => $subtotal, 'item_tax_total' => '0.00', 'item_discount' => '0.00', 'item_total' => $subtotal,
        ]);
    }
}
