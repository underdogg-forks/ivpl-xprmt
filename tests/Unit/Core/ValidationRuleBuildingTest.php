<?php

namespace Tests\Unit\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\UsesCodeIgniterModels;

/**
 * Direct-model backstop for the validation-rule injection in invoices/quotes save (CWE-94, reported by Rick Weng
 * (@rickwengdev) and, independently, by pANz0e (@pANz0e)): Mdl_Invoices::validation_rules_save_invoice() and Mdl_Quotes::validation_rules_save_quote()
 * concatenate $this->id into a CodeIgniter validation-rule string. The controllers now cast the posted id to int
 * before calling set_id(), but set_id() itself stores whatever it is given (MY_Model::set_id()), so this tests the
 * model directly with the same malicious string the controller fix now keeps out, in case a future caller of
 * set_id() forgets that cast.
 */
#[Group('security')]
final class ValidationRuleBuildingTest extends AbstractTestCase
{
    use UsesCodeIgniterModels;

    protected function tearDown(): void
    {
        $this->tearDownCodeIgniter();
        parent::tearDown();
    }

    #[Test]
    public function it_drops_a_non_integer_id_from_the_invoice_number_uniqueness_rule(): void
    {
        /* Arrange */
        $model = $this->model('invoices/models/Mdl_invoices');
        $model->set_id('1]|strtoupper|trim[');

        /* Act */
        $rules = $model->validation_rules_save_invoice()['invoice_number']['rules'];

        /* Assert: no part of the attacker string reaches the rule; the clause that adds the uniqueness scope is omitted entirely */
        self::assertSame('is_unique[ip_invoices.invoice_number]', $this->uniquenessRule($rules));
        self::assertStringNotContainsString('call_user_func', $rules);
    }

    #[Test]
    public function it_keeps_the_uniqueness_scope_for_a_plain_integer_id(): void
    {
        /* Arrange: positive control */
        $model = $this->model('invoices/models/Mdl_invoices');
        $model->set_id(42);

        /* Act */
        $rules = $model->validation_rules_save_invoice()['invoice_number']['rules'];

        /* Assert */
        self::assertSame('is_unique[ip_invoices.invoice_number.invoice_id.42]', $this->uniquenessRule($rules));
    }

    #[Test]
    public function it_drops_a_non_integer_id_from_the_quote_number_uniqueness_rule(): void
    {
        /* Arrange */
        $model = $this->model('quotes/models/Mdl_quotes');
        $model->set_id('1]|system|trim[');

        /* Act */
        $rules = $model->validation_rules_save_quote()['quote_number']['rules'];

        /* Assert */
        self::assertSame('regex_match[/^[^\x00-\x1F\x7F<>"\']+$/]|is_unique[ip_quotes.quote_number]', $rules);
    }

    #[Test]
    public function it_keeps_the_uniqueness_scope_for_a_plain_integer_quote_id(): void
    {
        /* Arrange: positive control */
        $model = $this->model('quotes/models/Mdl_quotes');
        $model->set_id(7);

        /* Act */
        $rules = $model->validation_rules_save_quote()['quote_number']['rules'];

        /* Assert */
        self::assertSame('regex_match[/^[^\x00-\x1F\x7F<>"\']+$/]|is_unique[ip_quotes.quote_number.quote_id.7]', $rules);
    }

    #[Test]
    #[DataProvider('idsThatAreNotPlainIntegers')]
    public function it_keeps_every_id_that_is_not_a_plain_integer_out_of_the_invoice_number_rule(string $id): void
    {
        /* Arrange */
        $model = $this->model('invoices/models/Mdl_invoices');
        $model->set_id($id);

        /* Act */
        $rules = $model->validation_rules_save_invoice()['invoice_number']['rules'];

        /* Assert: nothing of the id reaches the rule string, whatever shape it has */
        self::assertSame('is_unique[ip_invoices.invoice_number]', $this->uniquenessRule($rules));
        self::assertStringNotContainsString('call_user_func', $rules);
    }

    #[Test]
    #[DataProvider('idsThatAreNotPlainIntegers')]
    public function it_keeps_every_id_that_is_not_a_plain_integer_out_of_the_quote_number_rule(string $id): void
    {
        /* Arrange */
        $model = $this->model('quotes/models/Mdl_quotes');
        $model->set_id($id);

        /* Act */
        $rules = $model->validation_rules_save_quote()['quote_number']['rules'];

        /* Assert */
        self::assertSame('regex_match[/^[^\x00-\x1F\x7F<>"\']+$/]|is_unique[ip_quotes.quote_number]', $rules);
    }

    /**
     * The first three break out of is_unique[...] and add a rule that carries a bracketed parameter, so
     * Form_validation would call $rule($postdata, $param); the last two are the boundary cases of the digit check.
     */
    public static function idsThatAreNotPlainIntegers(): array
    {
        return [
            'readfile through call_user_func'      => ['1]|call_user_func[/etc/passwd'],
            'after a valid rule, with a closer'    => ['42]|call_user_func[/etc/passwd]|trim['],
            'two parameters'                       => ['1]|call_user_func_array[x,y'],
            'integer followed by text'             => ['7abc'],
            'negative number'                      => ['-1'],
        ];
    }

    /**
     * The is_unique[...] part of a rule string: the part an id reaches. A branch may put its own rules in front of it
     * (xprmt adds a regex_match on the invoice number), so the whole string is not compared.
     */
    private function uniquenessRule(string $rules): string
    {
        foreach (explode('|', $rules) as $rule) {
            if (str_starts_with($rule, 'is_unique[')) {
                return $rule;
            }
        }

        return '';
    }

    private function model(string $relative): object
    {
        require_once APPPATH . 'helpers/trans_helper.php';
        require_once APPPATH . 'core/Password_Encryption_Trait.php';
        $ci       = $this->bootCodeIgniter();
        $ci->lang = new class () {
            public function line(string $key): string
            {
                return $key;
            }
        };

        return $this->ciModel($relative);
    }
}
