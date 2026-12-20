<?php

namespace Tests\Unit\Helpers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * application/helpers/mailer_helper.php. validate_email_address() decides whether an invoice or quote can be
 * sent at all, by hand and from the recurring-invoice cron. The client form accepts an address list through
 * the form validation rule valid_emails, which allows spaces around each address.
 */
final class MailerHelperTest extends TestCase
{
    protected function setUp(): void
    {
        require_once APPPATH . 'helpers/mailer_helper.php';
    }

    /** @return array<string, array{string}> */
    public static function addressesTheClientFormAccepts(): array
    {
        return [
            'one address'                        => ['client@legit.test'],
            'comma separated'                    => ['first@legit.test,second@legit.test'],
            'comma and space, as people type it' => ['first@legit.test, second@legit.test'],
            'spaces on both sides of the comma'  => ['first@legit.test , second@legit.test'],
            'surrounding spaces'                 => [' client@legit.test '],
            'three addresses'                    => ['a@legit.test, b@legit.test, c@legit.test'],
        ];
    }

    #[Test]
    #[DataProvider('addressesTheClientFormAccepts')]
    public function it_accepts_every_address_list_the_client_form_accepts(string $addresses): void
    {
        /* Arrange */

        /* Act */
        $valid = validate_email_address($addresses);

        /* Assert */
        self::assertTrue($valid);
    }

    #[Test]
    public function it_accepts_a_semicolon_separated_list_with_spaces(): void
    {
        /* Arrange: the separator the CC and BCC fields have always allowed */

        /* Act */
        $valid = validate_email_address('first@legit.test; second@legit.test');

        /* Assert */
        self::assertTrue($valid);
    }

    /** @return array<string, array{string|null}> */
    public static function valuesThatAreNotAnAddressList(): array
    {
        return [
            'no address stored'           => [null],
            'empty'                       => [''],
            'only spaces'                 => ['   '],
            'not an address'              => ['not-an-email'],
            'one bad address in the list' => ['first@legit.test, not-an-email'],
            'trailing comma'              => ['first@legit.test,'],
            'two commas'                  => ['first@legit.test,,second@legit.test'],
            'space inside an address'     => ['first @legit.test'],
            'markup'                      => ['<script>@legit.test'],
        ];
    }

    #[Test]
    #[DataProvider('valuesThatAreNotAnAddressList')]
    public function it_refuses_a_value_that_is_not_a_list_of_addresses(?string $addresses): void
    {
        /* Arrange */

        /* Act */
        $valid = validate_email_address($addresses);

        /* Assert */
        self::assertFalse($valid);
    }
}
