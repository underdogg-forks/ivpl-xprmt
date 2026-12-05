<?php

namespace Tests\Unit\Core\Integrations;

use IntegrationResponseNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * IntegrationResponseNormalizer::extractItems() turns the different shapes a provider answers with (one entity, a
 * list, or either of them wrapped under a collection key) into a list of arrays, and returns an empty list for
 * anything it cannot read, so a malformed answer never reaches the synchroniser as an item.
 */
#[Group('unit')]
final class IntegrationResponseNormalizerTest extends TestCase
{
    #[Test]
    public function it_returns_a_single_entity_with_an_id_as_a_one_item_list(): void
    {
        /* Arrange */
        $response = ['response' => ['id' => 'inv-1', 'status' => 'sent']];

        /* Act */
        $items = IntegrationResponseNormalizer::extractItems($response, ['data']);

        /* Assert */
        self::assertSame([['id' => 'inv-1', 'status' => 'sent']], $items);
    }

    #[Test]
    public function it_treats_an_entity_with_only_an_external_id_as_one_item(): void
    {
        /* Arrange */
        $response = ['response' => ['external_id' => 'ext-9']];

        /* Act */
        $items = IntegrationResponseNormalizer::extractItems($response, []);

        /* Assert */
        self::assertSame([['external_id' => 'ext-9']], $items);
    }

    #[Test]
    public function it_returns_a_list_and_drops_the_members_that_are_not_arrays(): void
    {
        /* Arrange */
        $response = ['response' => [['id' => 1], 'text', 7, null, ['id' => 2]]];

        /* Act */
        $items = IntegrationResponseNormalizer::extractItems($response, []);

        /* Assert: reindexed, only the arrays remain */
        self::assertSame([['id' => 1], ['id' => 2]], $items);
    }

    #[Test]
    public function it_unwraps_the_collection_key_it_finds(): void
    {
        /* Arrange */
        $response = ['response' => ['meta' => ['page' => 1], 'items' => [['id' => 'a'], ['id' => 'b']]]];

        /* Act */
        $items = IntegrationResponseNormalizer::extractItems($response, ['documents', 'items']);

        /* Assert */
        self::assertSame([['id' => 'a'], ['id' => 'b']], $items);
    }

    #[Test]
    public function it_uses_the_first_collection_key_that_is_present(): void
    {
        /* Arrange */
        $response = ['response' => ['second' => [['id' => 'from-second']], 'first' => [['id' => 'from-first']]]];

        /* Act */
        $items = IntegrationResponseNormalizer::extractItems($response, ['first', 'second']);

        /* Assert: the order of $collectionKeys decides, not the order in the payload */
        self::assertSame([['id' => 'from-first']], $items);
    }

    #[Test]
    public function it_unwraps_one_level_of_collection_keys_and_no_more(): void
    {
        /* Arrange: the second key is nested inside the first */
        $response = ['response' => ['data' => ['items' => [['id' => 'deep']]]]];

        /* Act */
        $items = IntegrationResponseNormalizer::extractItems($response, ['data', 'items']);

        /* Assert: after `data` the payload is a map without an id, so there is nothing to return */
        self::assertSame([], $items);
    }

    #[Test]
    public function it_returns_one_item_when_the_collection_key_holds_a_single_entity(): void
    {
        /* Arrange */
        $response = ['response' => ['data' => ['id' => 'only']]];

        /* Act */
        $items = IntegrationResponseNormalizer::extractItems($response, ['data']);

        /* Assert */
        self::assertSame([['id' => 'only']], $items);
    }

    #[Test]
    #[DataProvider('answersThatYieldNoItems')]
    public function it_returns_an_empty_list_for_an_answer_it_cannot_read(array $response, array $keys): void
    {
        /* Act */
        $items = IntegrationResponseNormalizer::extractItems($response, $keys);

        /* Assert */
        self::assertSame([], $items);
    }

    public static function answersThatYieldNoItems(): array
    {
        return [
            'no response key'                         => [[], ['data']],
            'response is a string'                    => [['response' => 'oops'], ['data']],
            'response is null'                        => [['response' => null], ['data']],
            'collection key holds a scalar'           => [['response' => ['data' => 'oops']], ['data']],
            'collection key holds null'               => [['response' => ['data' => null]], ['data']],
            'associative array without an id'         => [['response' => ['name' => 'x', 'total' => 3]], ['data']],
            'collection key holds an associative map' => [['response' => ['data' => ['name' => 'x']]], ['data']],
            'map that only holds arrays'              => [['response' => ['meta' => ['page' => 1], 'links' => ['next' => 'x']]], ['data']],
            'empty list'                              => [['response' => []], []],
        ];
    }
}
