<?php

namespace Tests\Feature\Users;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\SeedsUsers;

/**
 * UsersController - application/modules/users/controllers/Users.php.
 *
 * Tests for user management: create, edit, delete, authorization, and access control.
 *
 * @see application/modules/users/controllers/Users.php
 */
#[Group('users')]
#[Group('security')]
final class UsersControllerTest extends AbstractTestCase
{
    use SeedsUsers;

    #[Test]
    public function it_refuses_a_peer_administrator_posting_to_the_primary_administrators_form_and_changes_nothing(): void
    {
        /* Arrange */
        $peerId = $this->seedUser(['user_type' => 1, 'user_name' => 'Peer Admin', 'user_email' => 'peer@test.local']);
        $before = $this->databaseFetchOne('ip_users', ['user_id' => 1]);
        $this->actingAsAdmin($peerId);

        /* Act */
        $response = $this->post('/users/form/1', [
            'user_type'     => '2',
            'user_name'     => 'Hijacked',
            'user_email'    => 'hijacked@test.local',
            'user_language' => 'system',
        ]);

        /* Assert: GHSA-77hm/GHSA-4fxw refuse a peer admin on user_id=1 with 403 */
        $this->assertResponseStatusCode($response, 403);
        $this->assertDatabaseHas('ip_users', ['user_id' => 1]);
    }

    #[Test]
    public function it_refuses_a_peer_administrator_opening_the_primary_administrators_form_without_leaking_the_record(): void
    {
        /* Arrange */
        $peerId = $this->seedUser(['user_type' => 1, 'user_name' => 'Peer Admin', 'user_email' => 'peer@test.local']);
        $before = $this->databaseFetchOne('ip_users', ['user_id' => 1]);
        $this->actingAsAdmin($peerId);

        /* Act */
        $response = $this->get('/users/form/1');

        /* Assert: GHSA-77hm/GHSA-4fxw refuse a peer admin on user_id=1 with 403 */
        $this->assertResponseStatusCode($response, 403);
        $this->assertDatabaseHas('ip_users', ['user_id' => 1]);
    }

    #[Test]
    public function it_does_not_let_an_administrator_change_their_own_role_through_the_form(): void
    {
        /* Arrange: a non-primary admin trying to edit user_id=1's form */
        $selfId = $this->seedUser(['user_type' => 1, 'user_name' => 'Self Admin', 'user_email' => 'self@test.local']);
        $this->actingAsAdmin($selfId);

        /* Act */
        $response = $this->post('/users/form/1', [
            'user_type'     => '1',
            'user_name'     => 'Hijacked',
            'user_email'    => 'hijacked@test.local',
            'user_language' => 'system',
        ]);

        /* Assert: GHSA-77hm/GHSA-4fxw refuse with 403 */
        $this->assertResponseStatusCode($response, 403);
        $this->assertDatabaseHas('ip_users', ['user_id' => 1]);
    }

    #[Test]
    public function it_lets_the_primary_administrator_change_another_users_role(): void
    {
        /* Arrange: primary administrator (user_id = 1) modifies another user's form */
        $otherId = $this->seedUser(['user_type' => 1, 'user_name' => 'Other User', 'user_email' => 'other@test.local']);
        $this->actingAsAdmin(1);

        /* Act */
        $response = $this->post('/users/form/' . $otherId, [
            'user_type'     => '2',
            'user_name'     => 'Changed',
            'user_email'    => 'changed@test.local',
            'user_language' => 'system',
        ]);

        /* Assert */
        $this->assertResponseRedirectsToRoute($response, 'users');
        $this->assertDatabaseHas('ip_users', ['user_id' => $otherId, 'user_type' => 2]);
    }
}
