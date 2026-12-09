<?php

namespace Tests\Unit\Core;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use RuntimeException;
use Tests\AbstractTestCase;
use Tests\Concerns\UsesCodeIgniterModels;

/**
 * MY_Model::only_known_columns() is the allow-list that Mdl_Items::save() / Mdl_Quote_Items::save() apply before
 * inserting a request-decoded item into the database (CWE-915, reported by Rick Weng / @rickwengdev; see
 * ItemSaveColumnInjectionTest for the end-to-end reproduction). This drives it directly to pin the edge cases
 * the HTTP-level test cannot reach: a null/scalar $db_array, and an object whose keys are not all real columns.
 */
#[Group('security')]
final class OnlyKnownColumnsFilterTest extends AbstractTestCase
{
    use UsesCodeIgniterModels;

    protected function tearDown(): void
    {
        $this->tearDownCodeIgniter();
        parent::tearDown();
    }

    #[Test]
    public function it_drops_a_key_that_is_not_a_real_column_of_the_items_table(): void
    {
        /* Arrange */
        $model    = $this->itemsModel();
        $db_array = (object) ['invoice_id' => 1, 'item_name' => 'Widget', 'item_description) VALUES (1)-- -' => 'x'];

        /* Act */
        $filtered = $this->invoke($model, $db_array);

        /* Assert: only real columns survive, and the attacker-chosen key is gone outright */
        self::assertSame(['invoice_id' => 1, 'item_name' => 'Widget'], (array) $filtered);
    }

    #[Test]
    public function it_keeps_every_key_when_all_of_them_are_real_columns(): void
    {
        /* Arrange: positive control, a legitimate save must not lose any of its data */
        $model    = $this->itemsModel();
        $db_array = (object) ['invoice_id' => 1, 'item_name' => 'Widget', 'item_price' => '10.00'];

        /* Act */
        $filtered = $this->invoke($model, $db_array);

        /* Assert */
        self::assertSame(['invoice_id' => 1, 'item_name' => 'Widget', 'item_price' => '10.00'], (array) $filtered);
    }

    #[Test]
    public function it_filters_a_plain_array_the_same_way_as_an_object(): void
    {
        /* Arrange */
        $model    = $this->itemsModel();
        $db_array = ['invoice_id' => 1, 'item_name' => 'Widget', 'not_a_column) VALUES (1)-- -' => 'x'];

        /* Act */
        $filtered = $this->invoke($model, $db_array);

        /* Assert */
        self::assertSame(['invoice_id' => 1, 'item_name' => 'Widget'], $filtered);
    }

    #[Test]
    public function it_returns_a_null_db_array_unchanged(): void
    {
        /* Arrange: Mdl_Items::save($id, null) takes the "update, no column changes" path in MY_Model::save() */
        $model = $this->itemsModel();

        /* Act */
        $filtered = $this->invoke($model, null);

        /* Assert */
        self::assertNull($filtered);
    }

    #[Test]
    public function it_returns_an_empty_array_unchanged(): void
    {
        /* Arrange: an explicitly empty $db_array must still take MY_Model::save()'s own "falsy -> build from
         * db_array()" fallback, same as before this filter existed. */
        $model = $this->itemsModel();

        /* Act */
        $filtered = $this->invoke($model, []);

        /* Assert */
        self::assertSame([], $filtered);
    }

    #[Test]
    public function it_rejects_a_non_empty_array_whose_keys_are_all_unknown_instead_of_returning_it_empty(): void
    {
        /* Arrange: every key here is bogus. Silently returning [] would make save() treat this exactly like the
         * "nothing was passed" case above and build the row from db_array() (the request's raw POST fields)
         * instead -- a different, unintended write path, not merely "nothing saved" (CWE-915 follow-up). */
        $model = $this->itemsModel();

        /* Act + Assert */
        $this->expectException(RuntimeException::class);
        $this->invoke($model, ['not_a_column) VALUES (1)-- -' => 'x', 'also_not_a_column' => 'y']);
    }

    #[Test]
    public function it_rejects_a_non_empty_object_whose_keys_are_all_unknown_instead_of_returning_it_empty(): void
    {
        /* Arrange: same as above, for the object shape the controller actually passes */
        $model = $this->itemsModel();

        /* Act + Assert */
        $this->expectException(RuntimeException::class);
        $this->invoke($model, (object) ['not_a_column) VALUES (1)-- -' => 'x']);
    }

    #[Test]
    public function it_reads_the_columns_of_a_table_once_however_many_items_are_saved(): void
    {
        /* Arrange: an invoice with many items saves each one through this filter */
        $model                      = $this->itemsModel();
        $this->ci->db->save_queries = true;
        $this->ci->db->queries      = [];

        /* Act */
        foreach (range(1, 5) as $item) {
            $this->invoke($model, (object) ['invoice_id' => $item, 'item_name' => 'Widget']);
        }

        /* Assert: one SHOW COLUMNS, not five */
        $lookups = array_filter($this->ci->db->queries, static fn (string $sql): bool => stripos($sql, 'SHOW COLUMNS') !== false);
        self::assertCount(1, $lookups);
    }

    #[Test]
    public function it_keeps_the_columns_of_the_invoice_items_and_the_quote_items_apart(): void
    {
        /* Arrange: both models extend the same base, so a cache that is not keyed by table would mix them up */
        $invoiceItems = $this->itemsModel();
        $quoteItems   = $this->ciModel('quotes/models/Mdl_quote_items');

        /* Act: the invoice items model fills its cache first */
        $this->invoke($invoiceItems, (object) ['invoice_id' => 1, 'item_name' => 'Widget']);
        $filtered = $this->invoke($quoteItems, (object) ['quote_id' => 1, 'invoice_id' => 9, 'item_name' => 'Widget']);

        /* Assert */
        self::assertSame(['quote_id' => 1, 'item_name' => 'Widget'], (array) $filtered);
    }

    #[Test]
    public function it_does_not_reuse_the_columns_of_the_table_a_model_pointed_at_before(): void
    {
        /* Arrange: one model object, filled for the invoice items table */
        $model = $this->itemsModel();
        $this->invoke($model, (object) ['invoice_id' => 1, 'item_name' => 'Widget']);

        /* Act: the same object now works on the quote items table */
        $model->table = 'ip_quote_items';
        $filtered     = $this->invoke($model, (object) ['quote_id' => 1, 'invoice_id' => 9, 'item_name' => 'Widget']);

        /* Assert: the cached invoice columns would drop quote_id and keep invoice_id */
        self::assertSame(['quote_id' => 1, 'item_name' => 'Widget'], (array) $filtered);
    }

    private function itemsModel(): object
    {
        $this->bootCodeIgniter();

        return $this->ciModel('invoices/models/Mdl_items');
    }

    private function invoke(object $model, $db_array)
    {
        $method = new ReflectionMethod($model, 'only_known_columns');
        $method->setAccessible(true);

        return $method->invoke($model, $db_array);
    }
}
