<?php

namespace Tests\Unit\Core\Integrations;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ProviderResponseNormalizer;

/**
 * ProviderResponseNormalizer lifts the id, status and message out of the different envelopes providers use, and
 * adds them next to the transport result without dropping the raw body.
 */
#[Group('unit')]
final class ProviderResponseNormalizerTest extends TestCase
{
    #[Test]
    public function it_lifts_the_id_status_and_message_out_of_the_entity(): void
    {
        /* Arrange */
        $transport = ['success' => true, 'http_code' => 200, 'response' => ['id' => 'abc', 'status' => 'delivered', 'message' => 'All good']];

        /* Act */
        $result = ProviderResponseNormalizer::entity($transport);

        /* Assert */
        self::assertSame('abc', $result['external_id']);
        self::assertSame('delivered', $result['status']);
        self::assertSame('All good', $result['message']);
        self::assertTrue($result['success']);
        self::assertSame(200, $result['http_code']);
    }

    #[Test]
    public function it_keeps_the_raw_body_next_to_the_normalised_entity(): void
    {
        /* Arrange */
        $transport = ['response' => ['id' => 'abc', 'extra' => 'kept']];

        /* Act */
        $result = ProviderResponseNormalizer::entity($transport);

        /* Assert */
        self::assertSame('kept', $result['response']['extra']);
        self::assertSame(['id' => 'abc', 'extra' => 'kept'], $result['response']['entity']);
    }

    #[Test]
    public function it_unwraps_the_first_envelope_key_that_holds_an_array(): void
    {
        /* Arrange */
        $transport = ['response' => ['meta' => 'x', 'data' => 'not an array', 'invoice' => ['id' => 'inner'], 'other' => ['id' => 'ignored']]];

        /* Act */
        $result = ProviderResponseNormalizer::entity($transport, ['data', 'invoice', 'other']);

        /* Assert: a scalar under the first key is skipped, the first array wins */
        self::assertSame('inner', $result['external_id']);
        self::assertSame(['id' => 'inner'], $result['response']['entity']);
    }

    #[Test]
    public function it_unwraps_one_envelope_level_and_no_more(): void
    {
        /* Arrange: the second envelope key is nested inside the first */
        $transport = ['response' => ['inner' => ['id' => 'deep'], 'id' => 'outer']];

        /* Act */
        $result = ProviderResponseNormalizer::entity($transport, ['outer', 'inner']);

        /* Assert: `outer` is absent, `inner` is found once and is not unwrapped again */
        self::assertSame(['id' => 'deep'], $result['response']['entity']);

        /* Arrange */
        $nested = ['response' => ['data' => ['inner' => ['id' => 'deep'], 'id' => 'outer']]];

        /* Act */
        $once = ProviderResponseNormalizer::entity($nested, ['data', 'inner']);

        /* Assert: after `data` the walk stops, so `inner` inside it is not opened */
        self::assertSame('outer', $once['external_id']);
    }

    #[Test]
    public function it_lets_the_attributes_of_the_entity_override_its_top_level_fields(): void
    {
        /* Arrange */
        $transport = ['response' => ['id' => 'outer', 'status' => 'old', 'attributes' => ['status' => 'new', 'message' => 'from attributes']]];

        /* Act */
        $result = ProviderResponseNormalizer::entity($transport);

        /* Assert */
        self::assertSame('outer', $result['external_id']);
        self::assertSame('new', $result['status']);
        self::assertSame('from attributes', $result['message']);
    }

    #[Test]
    public function it_takes_the_external_id_from_the_first_key_in_priority_order(): void
    {
        /* Arrange */
        $transport = ['response' => ['transmission_id' => 't', 'document_id' => 'd', 'external_id' => 'e', 'id' => 'i']];

        /* Act */
        $result = ProviderResponseNormalizer::entity($transport);

        /* Assert */
        self::assertSame('i', $result['external_id']);
    }

    #[Test]
    public function it_falls_back_through_the_other_id_keys(): void
    {
        /* Act */
        $fromInvoice = ProviderResponseNormalizer::entity(['response' => ['invoice_id' => 'inv']]);
        $fromDoc     = ProviderResponseNormalizer::entity(['response' => ['document_id' => 'doc']]);
        $fromTrans   = ProviderResponseNormalizer::entity(['response' => ['transmission_id' => 'trn']]);

        /* Assert */
        self::assertSame('inv', $fromInvoice['external_id']);
        self::assertSame('doc', $fromDoc['external_id']);
        self::assertSame('trn', $fromTrans['external_id']);
    }

    #[Test]
    public function it_keeps_an_integer_id_as_an_integer(): void
    {
        /* Act */
        $result = ProviderResponseNormalizer::entity(['response' => ['id' => 42]]);

        /* Assert */
        self::assertSame(42, $result['external_id']);
    }

    #[Test]
    public function it_ignores_an_id_that_is_not_a_string_or_an_integer(): void
    {
        /* Act */
        $result = ProviderResponseNormalizer::entity(['response' => ['id' => ['nested'], 'external_id' => 1.5, 'invoice_id' => true]]);

        /* Assert */
        self::assertArrayNotHasKey('external_id', $result);
    }

    #[Test]
    public function it_prefers_the_status_code_over_the_status_text(): void
    {
        /* Arrange */
        $transport = ['response' => ['status_code' => 'ACK', 'status' => 'delivered']];

        /* Act */
        $result = ProviderResponseNormalizer::entity($transport);

        /* Assert */
        self::assertSame('ACK', $result['status']);
        self::assertSame('ACK', $result['status_code']);
    }

    #[Test]
    public function it_reads_the_status_from_the_other_status_keys_when_there_is_no_code(): void
    {
        /* Act */
        $fromEinvoicing = ProviderResponseNormalizer::entity(['response' => ['einvoicing_status' => 'sent']]);
        $fromState      = ProviderResponseNormalizer::entity(['response' => ['state' => 'queued']]);

        /* Assert */
        self::assertSame('sent', $fromEinvoicing['status']);
        self::assertSame('queued', $fromState['status']);
        self::assertArrayNotHasKey('status_code', $fromEinvoicing);
    }

    #[Test]
    public function it_reads_the_message_from_the_first_message_key_in_priority_order(): void
    {
        /* Act */
        $result = ProviderResponseNormalizer::entity(['response' => ['detail' => 'd', 'reason' => 'r', 'message' => 'm']]);
        $other  = ProviderResponseNormalizer::entity(['response' => ['detail' => 'd', 'reason' => 'r']]);

        /* Assert */
        self::assertSame('m', $result['message']);
        self::assertSame('r', $other['message']);
    }

    #[Test]
    public function it_adds_nothing_when_the_entity_has_no_known_keys(): void
    {
        /* Arrange */
        $transport = ['success' => true, 'response' => ['unrelated' => 'x']];

        /* Act */
        $result = ProviderResponseNormalizer::entity($transport);

        /* Assert */
        self::assertArrayNotHasKey('external_id', $result);
        self::assertArrayNotHasKey('status', $result);
        self::assertArrayNotHasKey('message', $result);
        self::assertSame(['unrelated' => 'x'], $result['response']['entity']);
    }

    #[Test]
    public function it_returns_the_transport_result_untouched_when_the_response_is_not_an_array(): void
    {
        /* Arrange */
        $transport = ['success' => false, 'http_code' => 502, 'response' => '<html>Bad gateway</html>'];

        /* Act */
        $result = ProviderResponseNormalizer::entity($transport);

        /* Assert */
        self::assertSame($transport, $result);
    }

    #[Test]
    public function it_wraps_a_plain_list_under_the_normalised_key(): void
    {
        /* Arrange */
        $transport = ['success' => true, 'response' => [['id' => 1], ['id' => 2]]];

        /* Act */
        $result = ProviderResponseNormalizer::collection($transport, ['items'], 'documents');

        /* Assert */
        self::assertSame(['documents' => [['id' => 1], ['id' => 2]]], $result['response']);
        self::assertTrue($result['success']);
    }

    #[Test]
    public function it_copies_a_collection_found_under_a_key_to_the_normalised_key_and_keeps_the_rest(): void
    {
        /* Arrange */
        $transport = ['response' => ['page' => 3, 'items' => [['id' => 1]]]];

        /* Act */
        $result = ProviderResponseNormalizer::collection($transport, ['items'], 'documents');

        /* Assert */
        self::assertSame([['id' => 1]], $result['response']['documents']);
        self::assertSame(3, $result['response']['page']);
        self::assertSame([['id' => 1]], $result['response']['items']);
    }

    #[Test]
    public function it_finds_a_collection_nested_one_level_below_a_key(): void
    {
        /* Arrange */
        $transport = ['response' => ['data' => ['items' => [['id' => 'deep']]]]];

        /* Act */
        $result = ProviderResponseNormalizer::collection($transport, ['data', 'items'], 'documents');

        /* Assert */
        self::assertSame([['id' => 'deep']], $result['response']['documents']);
    }

    #[Test]
    public function it_leaves_the_transport_result_alone_when_no_collection_is_found(): void
    {
        /* Arrange */
        $assoc = ['response' => ['data' => ['name' => 'not a list']]];
        $text  = ['response' => 'plain text'];

        /* Act */
        $fromAssoc = ProviderResponseNormalizer::collection($assoc, ['data'], 'documents');
        $fromText  = ProviderResponseNormalizer::collection($text, ['data'], 'documents');

        /* Assert */
        self::assertSame($assoc, $fromAssoc);
        self::assertSame($text, $fromText);
    }
}
