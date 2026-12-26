<?php

namespace Tests\Feature\Products;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\InteractsWithDatabase;

/**
 * ProductsController - application/modules/products/controllers/Products.php.
 *
 * Tests for product management: view, edit, and delete.
 *
 * @see application/modules/products/controllers/Products.php
 */
#[Group('products')]
#[Group('security')]
final class ProductsControllerTest extends AbstractTestCase
{
    use InteractsWithDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAdmin(1);
    }

    #[Test]
    public function it_shows_a_product(): void
    {
        /* Arrange: insert a product directly */
        $productId = $this->databaseInsert('ip_products', [
            'product_name' => 'Test Product',
            'product_description' => 'A test product',
        ]);

        /* Act: load the product form */
        $response = $this->get('/products/form/' . $productId);

        /* Assert */
        $this->assertSame(200, $response->statusCode());
    }

    #[Test]
    public function it_edits_a_product(): void
    {
        /* Arrange */
        $productId = $this->databaseInsert('ip_products', [
            'product_name' => 'Original Product',
            'product_description' => 'Original description',
        ]);

        /* Act */
        $response = $this->post('/products/form/' . $productId, [
            'product_name' => 'Updated Product',
            'product_description' => 'Updated description',
            'product_price' => '10.00',
            'btn_submit' => '1',
        ]);

        /* Assert */
        $this->assertSame(303, $response->statusCode());
        $this->assertDatabaseHas('ip_products', ['product_id' => $productId, 'product_name' => 'Updated Product']);
    }

    #[Test]
    public function it_deletes_a_product(): void
    {
        /* Arrange */
        $productId = $this->databaseInsert('ip_products', [
            'product_name' => 'To Delete',
            'product_description' => 'Will be deleted',
        ]);

        /* Act */
        $response = $this->post('/products/delete/' . $productId, []);

        /* Assert */
        $this->assertSame(303, $response->statusCode());
        $this->assertDatabaseMissing('ip_products', ['product_id' => $productId]);
    }
}
