<?php

namespace Tests\Feature\Clients;

use Clients;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\PerformsCsrfProtectedRequests;

/**
 * Clients controller — application/modules/clients/controllers/Clients.php.
 *
 * Required fields (Mdl_Clients::validation_rules): client_name.
 * Absorbs Issue1694ClientsDeleteCsrfTest. AJAX endpoints (client notes,
 * preferences) live in ClientsAjaxControllerTest.
 */
#[Group('clients')]
#[CoversClass(Clients::class)]
class ClientsControllerTest extends AbstractTestCase
{
    use PerformsCsrfProtectedRequests;

    private const MARKUP = '<xmp><p title="</xmp><svg onload=alert(1)>">';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAdmin();
    }

    // -------------------------------------------------------------------------
    // List
    // -------------------------------------------------------------------------

    #[Test]
    public function it_lists_every_active_client(): void
    {
        /* Arrange */
        $this->seedClient(['client_name' => 'Northwind Traders', 'client_active' => 1]);
        $this->seedClient(['client_name' => 'Acme Industries', 'client_active' => 1]);

        /* Act */
        $response = $this->get('/clients/status/active');

        /* Assert */
        $this->assertResponseBodyContains($response, 'Northwind Traders');
        $this->assertResponseBodyContains($response, 'Acme Industries');
    }

    // -------------------------------------------------------------------------
    // Create — happy path
    // -------------------------------------------------------------------------

    #[Test]
    public function it_creates_a_client(): void
    {
        /* Arrange */

        /* Act */
        $response = $this->post('/clients/form', [
            'client_name' => 'Globex Corporation',
            'is_update'   => '0',
            'btn_submit'  => '1',
        ]);

        /* Assert */
        self::assertTrue($response->isRedirect(), 'A successful create redirects to the new client.');
        $this->assertDatabaseHas('ip_clients', ['client_name' => 'Globex Corporation']);
    }

    // -------------------------------------------------------------------------
    // Create — validation (one omitted required field per test)
    // -------------------------------------------------------------------------

    #[Test]
    public function it_fails_to_create_without_client_name(): void
    {
        /* Arrange */

        /* Act */
        $response = $this->post('/clients/form', [
            'client_name'    => '',
            'client_surname' => 'Nameless',
            'is_update'      => '0',
            'btn_submit'     => '1',
        ]);

        /* Assert */
        self::assertFalse($response->isRedirect(), 'Invalid create must re-render the form, not redirect.');
        $this->assertDatabaseMissing('ip_clients', ['client_surname' => 'Nameless']);
    }

    // -------------------------------------------------------------------------
    // Update — happy path
    // -------------------------------------------------------------------------

    #[Test]
    public function it_renders_the_edit_form_for_the_requested_client_only(): void
    {
        /* Arrange */
        $target = $this->seedClient(['client_name' => 'Editable Client Ltd']);
        $this->seedClient(['client_name' => 'Other Client Ltd']);

        /* Act */
        $response = $this->get('/clients/form/' . $target);

        /* Assert */
        $this->assertResponseBodyContains($response, 'Editable Client Ltd');
        $this->assertResponseBodyNotContains($response, 'Other Client Ltd');
    }

    #[Test]
    public function it_updates_a_client(): void
    {
        /* Arrange */
        $id = $this->seedClient(['client_name' => 'Original Client']);

        /* Act */
        $response = $this->post('/clients/form/' . $id, [
            'client_name' => 'Renamed Client',
            'is_update'   => '1',
            'btn_submit'  => '1',
        ]);

        /* Assert */
        self::assertTrue($response->isRedirect(), 'A successful update redirects.');
        $this->assertDatabaseHas('ip_clients', ['client_id' => $id, 'client_name' => 'Renamed Client']);
        $this->assertDatabaseMissing('ip_clients', ['client_name' => 'Original Client']);
    }

    // -------------------------------------------------------------------------
    // Update — validation (one omitted required field per test)
    // -------------------------------------------------------------------------

    #[Test]
    public function it_fails_to_update_without_client_name(): void
    {
        /* Arrange */
        $id = $this->seedClient(['client_name' => 'Keep This Client']);

        /* Act */
        $response = $this->post('/clients/form/' . $id, [
            'client_name' => '',
            'is_update'   => '1',
            'btn_submit'  => '1',
        ]);

        /* Assert */
        self::assertFalse($response->isRedirect(), 'Invalid update must re-render the form, not redirect.');
        $this->assertDatabaseHas('ip_clients', ['client_id' => $id, 'client_name' => 'Keep This Client']);
    }

    // -------------------------------------------------------------------------
    // Delete — happy path
    // -------------------------------------------------------------------------

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('unmerged-fix')]
    public function it_deletes_a_client(): void
    {
        /* Arrange */
        $id   = $this->seedClient(['client_name' => 'Deletable Client']);
        $keep = $this->seedClient(['client_name' => 'Kept Client']);

        /* Act */
        $response = $this->post('/clients/delete/' . $id, []);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'clients/status/active');
        $this->assertDatabaseMissing('ip_clients', ['client_id' => $id]);
        $this->assertDatabaseHas('ip_clients', ['client_id' => $keep]);
    }

    // -------------------------------------------------------------------------
    // Delete — CSRF regression (#1694)
    // -------------------------------------------------------------------------

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('unmerged-fix')]
    public function it_still_deletes_a_client_when_csrf_protection_is_on_and_the_token_is_valid(): void
    {
        /* Arrange */
        $this->enableCsrfProtection();
        $id = $this->seedClient(['client_name' => 'CSRF Client']);

        /* Act */
        $response = $this->postWithValidCsrfToken('/clients/delete/' . $id);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'clients/status/active');
        $this->assertDatabaseMissing('ip_clients', ['client_id' => $id]);
    }

    #[Test]
    public function it_does_not_delete_a_client_when_the_csrf_token_is_missing(): void
    {
        /* Arrange */
        $this->enableCsrfProtection();
        $id = $this->seedClient(['client_name' => 'CSRF Client Kept']);

        /* Act */
        $response = $this->postWithoutCsrfToken('/clients/delete/' . $id);

        /* Assert */
        self::assertFalse($response->isRedirect(), 'A token-less delete must not reach the controller.');
        $this->assertDatabaseHas('ip_clients', ['client_id' => $id, 'client_name' => 'CSRF Client Kept']);
    }

    // -------------------------------------------------------------------------
    // Edge cases
    // -------------------------------------------------------------------------

    #[Test]
    public function it_rejects_a_duplicate_client_name_and_surname_on_create(): void
    {
        /* Arrange */
        $this->seedClient(['client_name' => 'Duplicate Co', 'client_surname' => 'Dup']);

        /* Act */
        $response = $this->post('/clients/form', [
            'client_name'    => 'Duplicate Co',
            'client_surname' => 'Dup',
            'is_update'      => '0',
            'btn_submit'     => '1',
        ]);

        /* Assert */
        self::assertTrue($response->isRedirect(), 'A duplicate create redirects back to the form with a flash error.');
        $this->assertDatabaseCount('ip_clients', 1, ['client_name' => 'Duplicate Co']);
    }

    // -------------------------------------------------------------------------
    // Country and assigned-user output
    // -------------------------------------------------------------------------

    #[Test]
    public function it_escapes_a_stored_country_that_is_not_a_country_code_on_the_client_page(): void
    {
        /* Arrange: a value that reached the column without going through the form (import, older version) */
        $id = $this->seedClient(['client_name' => 'Markup Country Ltd', 'client_country' => self::MARKUP]);

        /* Act */
        $response = $this->get('/clients/view/' . $id);

        /* Assert: the page is the right one, the value is shown as text and no tag from it reaches the browser */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyContains($response, 'Markup Country Ltd');
        $this->assertResponseBodyContains($response, '&lt;svg onload=alert(1)&gt;');
        $this->assertResponseBodyNotContains($response, '<svg onload=alert(1)>');
        $this->assertResponseBodyNotContains($response, '<xmp>');
    }

    #[Test]
    public function it_shows_the_country_name_for_a_stored_country_code_on_the_client_page(): void
    {
        /* Arrange */
        $id = $this->seedClient(['client_name' => 'Dutch Client BV', 'client_country' => 'NL']);

        /* Act */
        $response = $this->get('/clients/view/' . $id);

        /* Assert: escaping the output must not replace the translated name by the code */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyContains($response, 'Netherlands');
    }

    #[Test]
    public function it_escapes_the_user_name_in_the_e_invoicing_user_list_on_the_client_page(): void
    {
        /* Arrange: the user list is only rendered with e-invoicing switched on */
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'einvoicing', 'setting_value' => '1']);
        $this->databaseUpdate('ip_settings', ['setting_value' => '1'], ['setting_key' => 'einvoicing']);
        $this->databaseUpdate('ip_users', ['user_name' => self::MARKUP], ['user_id' => 1]);
        $id = $this->seedClient(['client_name' => 'User List Client']);

        /* Act */
        $response = $this->get('/clients/view/' . $id);

        /* Assert: the link to the user is there (positive control) and its text is escaped */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyContains($response, 'users/form/1"');
        $this->assertResponseBodyContains($response, '&lt;svg onload=alert(1)&gt;');
        $this->assertResponseBodyNotContains($response, '<svg onload=alert(1)>');
        $this->assertResponseBodyNotContains($response, '<xmp>');
    }

    #[Test]
    public function it_saves_a_client_with_a_country_code_from_the_country_list(): void
    {
        /* Arrange */

        /* Act */
        $response = $this->post('/clients/form', [
            'client_name'    => 'Listed Country GmbH',
            'client_country' => 'DE',
            'is_update'      => '0',
            'btn_submit'     => '1',
        ]);

        /* Assert */
        self::assertTrue($response->isRedirect(), 'A listed country code must be accepted.');
        $this->assertDatabaseHas('ip_clients', ['client_name' => 'Listed Country GmbH', 'client_country' => 'DE']);
    }

    #[Test]
    public function it_saves_a_client_without_a_country(): void
    {
        /* Arrange */

        /* Act */
        $response = $this->post('/clients/form', [
            'client_name'    => 'No Country Ltd',
            'client_country' => '',
            'is_update'      => '0',
            'btn_submit'     => '1',
        ]);

        /* Assert: the country stays optional */
        self::assertTrue($response->isRedirect(), 'An empty country must be accepted.');
        $this->assertDatabaseHas('ip_clients', ['client_name' => 'No Country Ltd']);
    }

    #[Test]
    #[DataProvider('valuesThatAreNotCountryCodes')]
    public function it_refuses_to_save_a_client_whose_country_is_not_in_the_country_list(string $country): void
    {
        /* Arrange */

        /* Act */
        $response = $this->post('/clients/form', [
            'client_name'    => 'Unlisted Country Inc',
            'client_country' => $country,
            'is_update'      => '0',
            'btn_submit'     => '1',
        ]);

        /* Assert: the form comes back with the reason and nothing is stored */
        self::assertFalse($response->isRedirect(), 'An unlisted country must re-render the form, not redirect.');
        $this->assertResponseBodyContains($response, 'The submitted value is not valid.');
        $this->assertDatabaseMissing('ip_clients', ['client_name' => 'Unlisted Country Inc']);
    }

    /** @return array<string, array{string}> */
    public static function valuesThatAreNotCountryCodes(): array
    {
        return [
            'free text'                => ['Atlantis'],
            'markup'                   => [self::MARKUP],
            'a listed code, lowercase' => ['de'],
            'a listed code and more'   => ['DE<b>'],
        ];
    }

    #[Test]
    public function it_refuses_to_update_a_client_to_a_country_that_is_not_in_the_country_list(): void
    {
        /* Arrange */
        $id = $this->seedClient(['client_name' => 'Keeps Its Country', 'client_country' => 'NL']);

        /* Act */
        $response = $this->post('/clients/form/' . $id, [
            'client_name'    => 'Keeps Its Country',
            'client_country' => 'Atlantis',
            'is_update'      => '1',
            'btn_submit'     => '1',
        ]);

        /* Assert: the stored country is untouched */
        self::assertFalse($response->isRedirect(), 'An unlisted country must re-render the form, not redirect.');
        $this->assertDatabaseHas('ip_clients', ['client_id' => $id, 'client_country' => 'NL']);
    }

    // -------------------------------------------------------------------------
    // Guest access — always last
    // -------------------------------------------------------------------------

    #[Test]
    public function it_redirects_a_guest_to_login_and_leaks_no_client(): void
    {
        /* Arrange */
        $this->seedClient(['client_name' => 'Secret Client']);
        $this->actingAsGuest();

        /* Act */
        $response = $this->get('/clients/status/active');

        /* Assert */
        self::assertTrue($response->isRedirect(), 'Unauthenticated request must redirect to login.');
        $this->assertResponseBodyNotContains($response, 'Secret Client');
    }

    #[Test]
    public function it_saves_an_existing_client_whose_email_is_a_comma_separated_list(): void
    {
        /* Arrange: the mailer accepts "a@x, b@x" for the client address, and records saved before the
         * valid_email rule (1e74c032) hold such lists */
        $emails = 'billing@example.test, owner@example.test';
        $id     = $this->seedClient(['client_name' => 'Two Mailboxes Ltd', 'client_email' => $emails]);

        /* Act: re-save the unchanged record, as the edit form does */
        $response = $this->post('/clients/form/' . $id, [
            'client_name'  => 'Two Mailboxes Ltd',
            'client_email' => $emails,
            'is_update'    => '1',
            'btn_submit'   => '1',
        ]);

        /* Assert */
        self::assertTrue($response->isRedirect(), 'A client with a comma separated email list must still save.');
        $this->assertDatabaseHas('ip_clients', ['client_id' => $id, 'client_email' => $emails]);
    }

    #[Test]
    public function it_still_refuses_markup_hidden_in_a_comma_separated_email_list(): void
    {
        /* Arrange */
        $id = $this->seedClient(['client_name' => 'Safe Client', 'client_email' => 'safe@example.test']);

        /* Act: one valid address does not excuse a second, hostile one */
        $this->post('/clients/form/' . $id, [
            'client_name'  => 'Safe Client',
            'client_email' => 'ok@example.test, "><script>alert(1)</script>@example.test',
            'is_update'    => '1',
            'btn_submit'   => '1',
        ]);

        /* Assert */
        $this->assertDatabaseHas('ip_clients', ['client_id' => $id, 'client_email' => 'safe@example.test']);
    }
}
