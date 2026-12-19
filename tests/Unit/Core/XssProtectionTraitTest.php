<?php

namespace Tests\Unit\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use XSS_Protection_Trait;

require_once APPPATH . 'core/XSS_Protection_Trait.php';

/**
 * XSS_Protection_Trait::filter_input() runs xss_clean() over every posted field before the controller sees it.
 * Invoice and quote numbers are validated by a strict character check in the save path; xss_clean() rewrote
 * "<script>" into "[removed]" first, so that check never saw markup and a corrupted number was stored.
 * These fields must reach the controller exactly as posted.
 */
final class XssProtectionTraitTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $postBackup = [];

    protected function setUp(): void
    {
        $this->postBackup = $_POST;
    }

    protected function tearDown(): void
    {
        $_POST = $this->postBackup;
    }

    /** @return array<string, array{string}> */
    public static function fieldsValidatedByTheirOwnSavePath(): array
    {
        return [
            'invoice number'  => ['invoice_number'],
            'quote number'    => ['quote_number'],
            'password'        => ['user_password'],
            'password repeat' => ['user_passwordv'],
        ];
    }

    #[Test]
    #[DataProvider('fieldsValidatedByTheirOwnSavePath')]
    public function it_never_passes_a_bypassed_field_through_xss_clean(string $field): void
    {
        /* Arrange */
        $host = $this->host([$field => 'INV<script>alert(1)</script>', 'notes' => 'plain notes']);

        /* Act */
        $host->run();

        /* Assert: the bypassed field was never cleaned, an ordinary field still was (positive control) */
        self::assertNotContains('INV<script>alert(1)</script>', $host->security->cleaned);
        self::assertContains('plain notes', $host->security->cleaned);
        self::assertSame('INV<script>alert(1)</script>', $_POST[$field]);
    }

    #[Test]
    public function it_still_cleans_every_other_scalar_and_nested_field(): void
    {
        /* Arrange */
        $host = $this->host([
            'invoice_terms'  => 'terms',
            'payment_method' => '3',
            'custom'         => ['label' => 'nested', 'deeper' => ['x' => 'deepest']],
        ]);

        /* Act */
        $host->run();

        /* Assert */
        self::assertSame(['terms', '3', 'nested', 'deepest'], $host->security->cleaned);
    }

    #[Test]
    public function it_bypasses_the_document_number_fields_by_exact_name_only(): void
    {
        /* Arrange: a lookalike key must not ride on the exemption */
        $host = $this->host(['invoice_number_x' => 'a', 'Invoice_Number' => 'b', 'quote_numbers' => 'c']);

        /* Act */
        $host->run();

        /* Assert */
        self::assertSame(['a', 'b', 'c'], $host->security->cleaned);
    }

    /** @param array<string, mixed> $post */
    private function host(array $post): object
    {
        $_POST = $post;

        $security = new class () {
            /** @var list<string> */
            public array $cleaned = [];

            public function xss_clean($value)
            {
                $this->cleaned[] = $value;

                return $value;
            }
        };

        $input = new class () {
            public function post()
            {
                return $_POST;
            }
        };

        $loader = new class () {
            public function helper(string $name): void {}
        };

        return new class ($security, $input, $loader) {
            use XSS_Protection_Trait;

            public function __construct(public object $security, public object $input, public object $load) {}

            public function run(): void
            {
                $this->filter_input();
            }
        };
    }
}
