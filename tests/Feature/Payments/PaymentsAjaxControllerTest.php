<?php

namespace Tests\Feature\Payments;

use Ajax;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\HoldsPaymentInvoiceLock;

#[CoversClass(Ajax::class)]
class PaymentsAjaxControllerTest extends AbstractTestCase
{
    use HoldsPaymentInvoiceLock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAdmin();
    }

    #[Test]
    public function it_adds_a_payment_with_all_required_fields(): void
    {
        /* Arrange */
        $clientId  = $this->seedClient();
        $invoiceId = $this->seedInvoice($clientId, [], ['invoice_balance' => '100.00']);
        // A real line item behind the balance: the idempotency check below saves a
        // second 25.00 payment, and Mdl_invoice_amounts::calculate() (run after the
        // first save) would otherwise recompute the balance from nothing and reject it.
        $this->seedInvoiceItem($invoiceId, '100.00');
        $paymentCountBefore = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->ajax('POST', '/payments/ajax/add', $this->validPayload($invoiceId));

        /* Assert: Business Logic (A) */
        $json = json_decode($response->body(), true);
        self::assertSame(1, $json['success'] ?? null, 'Body: ' . $response->body());
        $this->assertDatabaseHas('ip_payments', ['invoice_id' => $invoiceId, 'payment_amount' => '25.00']);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore + 1, $paymentCountAfter);

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 200);

        /* Assert: Data Integrity (D) */
        $payment = $this->databaseFetchOne('ip_payments', ['invoice_id' => $invoiceId, 'payment_amount' => '25.00']);
        $this->assertNotNull($payment);

        /* Assert: Idempotency (E) */
        // "Idempotency" here means the endpoint keeps succeeding on repeat submission,
        // not that it dedupes — a second manual payment is a legitimately distinct row.
        $response2 = $this->ajax('POST', '/payments/ajax/add', $this->validPayload($invoiceId));
        $json2     = json_decode($response2->body(), true);
        $this->assertSame(1, $json2['success'] ?? null, 'Body: ' . $response2->body());
        $this->assertSame($paymentCountBefore + 2, $this->databaseCount('ip_payments'));
    }

    #[Test]
    public function it_fails_to_add_a_payment_without_invoice_id(): void
    {
        /* Arrange */
        $clientId  = $this->seedClient();
        $invoiceId = $this->seedInvoice($clientId, [], ['invoice_balance' => '100.00']);
        $payload   = $this->validPayload($invoiceId);
        unset($payload['invoice_id']);
        $paymentCountBefore = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->ajax('POST', '/payments/ajax/add', $payload);

        /* Assert: Business Logic (A) */
        $json = json_decode($response->body(), true);
        self::assertSame(0, $json['success'] ?? null);
        $this->assertDatabaseCount('ip_payments', 0);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 200);

        /* Assert: Boundary Cases (F) */
        $payload2 = $this->validPayload($invoiceId);
        unset($payload2['invoice_id']);
        $response2 = $this->ajax('POST', '/payments/ajax/add', $payload2);
        $json2     = json_decode($response2->body(), true);
        $this->assertSame(0, $json2['success'] ?? null);

        /* Assert: Idempotency (E) */
        $response3 = $this->ajax('POST', '/payments/ajax/add', $payload);
        $this->assertDatabaseCount('ip_payments', 0);
    }

    #[Test]
    public function it_fails_to_add_a_payment_without_payment_date(): void
    {
        /* Arrange */
        $clientId  = $this->seedClient();
        $invoiceId = $this->seedInvoice($clientId, [], ['invoice_balance' => '100.00']);
        $payload   = $this->validPayload($invoiceId);
        unset($payload['payment_date']);
        $paymentCountBefore = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->ajax('POST', '/payments/ajax/add', $payload);

        /* Assert: Business Logic (A) */
        $json = json_decode($response->body(), true);
        self::assertSame(0, $json['success'] ?? null);
        $this->assertDatabaseCount('ip_payments', 0);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 200);

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId]);
        $this->assertSame($invoiceId, (int) $invoice['invoice_id']);

        /* Assert: Idempotency (E) */
        $response2 = $this->ajax('POST', '/payments/ajax/add', $payload);
        $this->assertDatabaseCount('ip_payments', 0);
    }

    #[Test]
    public function it_fails_to_add_a_payment_without_payment_amount(): void
    {
        /* Arrange */
        $clientId  = $this->seedClient();
        $invoiceId = $this->seedInvoice($clientId, [], ['invoice_balance' => '100.00']);
        $payload   = $this->validPayload($invoiceId);
        unset($payload['payment_amount']);
        $paymentCountBefore = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->ajax('POST', '/payments/ajax/add', $payload);

        /* Assert: Business Logic (A) */
        $json = json_decode($response->body(), true);
        self::assertSame(0, $json['success'] ?? null);
        $this->assertDatabaseCount('ip_payments', 0);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 200);

        /* Assert: Data Integrity (D) — invoice_balance lives on ip_invoice_amounts, not ip_invoices */
        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        $this->assertSame('100.00', $amounts['invoice_balance']);

        /* Assert: Idempotency (E) */
        $response2 = $this->ajax('POST', '/payments/ajax/add', $payload);
        $this->assertDatabaseCount('ip_payments', 0);
    }

    #[Test]
    public function it_fails_to_add_a_payment_exceeding_the_invoice_balance(): void
    {
        /* Arrange */
        $clientId                  = $this->seedClient();
        $invoiceId                 = $this->seedInvoice($clientId, [], ['invoice_balance' => '10.00']);
        $payload                   = $this->validPayload($invoiceId);
        $payload['payment_amount'] = '999.00';
        $paymentCountBefore        = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->ajax('POST', '/payments/ajax/add', $payload);

        /* Assert: Business Logic (A) */
        $json = json_decode($response->body(), true);
        self::assertSame(0, $json['success'] ?? null);
        $this->assertDatabaseCount('ip_payments', 0);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 200);

        /* Assert: Data Integrity (D) — invoice_balance lives on ip_invoice_amounts, not ip_invoices */
        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        $this->assertSame('10.00', $amounts['invoice_balance']);

        /* Assert: Boundary Cases (F) */
        // $0.00 is never > the invoice balance, so — unlike the excessive 999.00
        // above — validate_payment_amount() accepts it and a payment row is created.
        $payload2                   = $this->validPayload($invoiceId);
        $payload2['payment_amount'] = '0.00';
        $response2                  = $this->ajax('POST', '/payments/ajax/add', $payload2);
        $json2                      = json_decode($response2->body(), true);
        $this->assertSame(1, $json2['success'] ?? null, 'Body: ' . $response2->body());
        $this->assertDatabaseCount('ip_payments', 1);

        /* Assert: Idempotency (E) */
        $response3 = $this->ajax('POST', '/payments/ajax/add', $payload);
        $this->assertDatabaseCount('ip_payments', 1);
    }

    #[Test]
    public function it_accepts_a_payment_exactly_equal_to_the_invoice_balance(): void
    {
        /* Arrange: validate_payment_amount() rejects strictly amount > balance, so
         * amount == balance (not just the sub-balance / excessive cases covered
         * above) must be accepted -- a careless >= would wrongly reject this. */
        $clientId                  = $this->seedClient();
        $invoiceId                 = $this->seedInvoice($clientId, [], ['invoice_balance' => '10.00']);
        $payload                   = $this->validPayload($invoiceId);
        $payload['payment_amount'] = '10.00';
        $paymentCountBefore        = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->ajax('POST', '/payments/ajax/add', $payload);

        /* Assert: Business Logic (A) */
        $json = json_decode($response->body(), true);
        self::assertSame(1, $json['success'] ?? null, 'Body: ' . $response->body());

        /* Assert: State Isolation (B) */
        $this->assertSame($paymentCountBefore + 1, $this->databaseCount('ip_payments'));

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 200);

        /* Assert: Data Integrity (D) */
        $this->assertDatabaseHas('ip_payments', ['invoice_id' => $invoiceId, 'payment_amount' => '10.00']);
    }

    #[Test]
    public function it_renders_the_add_payment_modal(): void
    {
        /* Arrange */
        $clientId           = $this->seedClient();
        $invoiceId          = $this->seedInvoice($clientId, [], ['invoice_balance' => '100.00']);
        $paymentCountBefore = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->ajax('POST', '/payments/ajax/modal_add_payment', [
            'invoice_id'      => (string) $invoiceId,
            'invoice_balance' => '100.00',
        ]);

        /* Assert: Error Semantics (C) */
        $this->assertResponseHasNoPhpErrors($response);
        $this->assertResponseStatusCode($response, 200);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Business Logic (A) */
        $this->assertResponseBodyContains($response, 'payment');

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId]);
        $this->assertSame($invoiceId, (int) $invoice['invoice_id']);

        /* Assert: Idempotency (E) */
        $response2 = $this->ajax('POST', '/payments/ajax/modal_add_payment', [
            'invoice_id'      => (string) $invoiceId,
            'invoice_balance' => '100.00',
        ]);
        $this->assertResponseHasNoPhpErrors($response2);
    }

    #[Test]
    public function it_requires_an_ajax_request(): void
    {
        /* Arrange */
        $clientId           = $this->seedClient();
        $invoiceId          = $this->seedInvoice($clientId, [], ['invoice_balance' => '100.00']);
        $paymentCountBefore = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->post('/payments/ajax/add', $this->validPayload($invoiceId));

        /* Assert: Business Logic (A) */
        self::assertSame('', $response->body());
        $this->assertDatabaseCount('ip_payments', 0);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 200);

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId]);
        $this->assertNotNull($invoice);

        /* Assert: Boundary Cases (F) */
        $response2 = $this->post('/payments/ajax/modal_add_payment', ['invoice_id' => (string) $invoiceId]);
        self::assertSame('', $response2->body());

        /* Assert: Idempotency (E) */
        $response3 = $this->post('/payments/ajax/add', $this->validPayload($invoiceId));
        self::assertSame('', $response3->body());
        $this->assertDatabaseCount('ip_payments', 0);
    }

    /*
     * TOCTOU race in the admin payment form/ajax endpoints (CWE-362/367).
     *
     * Mdl_Payments::validate_payment_amount() reads invoice_balance, checks it,
     * and returns pass/fail; the controller then calls Mdl_Payments::save(),
     * which inserts the payment row, as a separate non-atomic step. Two
     * concurrent submissions from distinct authenticated sessions can both read
     * the same stale balance and both pass validate_payment_amount() before
     * either commits, recording more payments than the invoice balance allows
     * and driving invoice_balance negative.
     *
     * The fix serializes concurrent writers on the same invoice with
     * PaymentCallbackLock — the same connection-scoped MySQL advisory
     * (GET_LOCK/RELEASE_LOCK) lock already used to close the equivalent
     * gateway-callback race — so a second submission blocks until the first
     * commits, then re-reads the now-current balance.
     *
     * Rather than hoping two independently-scheduled OS processes happen to
     * interleave inside the few-millisecond validate+save window (unreliable:
     * confirmed empirically that even the unpatched code rarely loses that race
     * under this harness's process-spawn overhead), these tests hold the named
     * lock from a second, directly-opened database connection *before* the real
     * HTTP request is dispatched. This makes the ordering deterministic: if the
     * controller calls PaymentCallbackLock::acquire() first (the fix), its
     * request cannot complete before the test releases the lock, which is
     * asserted directly from wall-clock elapsed time — a signal that does not
     * depend on winning a timing race, so it reliably fails on the unprotected
     * (pre-fix) code and reliably passes once the lock is in place.
     */

    #[Test]
    public function it_blocks_a_concurrent_admin_payment_until_a_racing_submission_releases_the_invoice_lock(): void
    {
        /* Arrange: a 500.00 invoice, and a second connection holding the exact
         * named lock PaymentCallbackLock uses, simulating a concurrent admin
         * session that is mid-save on the same invoice. */
        $invoiceId  = $this->seedPayableInvoice(500.00);
        $lockName   = 'ip:payment:invoice:' . $invoiceId;
        $lockHolder = $this->openSecondaryConnection();

        $acquired = $lockHolder->prepare('SELECT GET_LOCK(?, ?) AS acquired');
        $acquired->execute([$lockName, 5]);
        self::assertSame(1, (int) $acquired->fetch(PDO::FETCH_ASSOC)['acquired'], 'Test setup could not acquire the named lock.');

        /* Act: dispatch the real admin ajax request without waiting for it */
        $handle = $this->startAsyncAjaxPost('/payments/ajax/add', [
            'invoice_id'     => (string) $invoiceId,
            'payment_date'   => date('Y-m-d'),
            'payment_amount' => '400.00',
        ]);

        // While the request is (if fixed) blocked waiting on the lock, perform the
        // concurrent payment that the real race would have committed first: record
        // its own 400.00 payment and bring the balance down to 100.00, exactly as
        // Mdl_Payments::save() + Mdl_invoice_amounts::calculate() would.
        usleep((int) (self::LOCK_HOLD_SECONDS * 1_000_000));

        /* Assert: Error Semantics (C) — the request must still be waiting on the
         * lock at this point, not have already run unprotected to completion.
         * This is checked with a non-blocking process-status poll, not elapsed
         * wall-clock time (which would also pass a 0.5s sleep performed here
         * regardless of whether the subprocess actually waited for anything) —
         * so it reliably distinguishes the fix from the pre-fix code. */
        $status = proc_get_status($handle['proc']);
        self::assertTrue(
            $status['running'],
            'The admin payment request already completed before the racing submission released the invoice '
            . 'lock — it is not serializing on PaymentCallbackLock and is vulnerable to the balance-overrun race.'
        );

        $lockHolder->exec(sprintf(
            'INSERT INTO ip_payments (invoice_id, payment_date, payment_amount, payment_method_id, payment_note) VALUES (%d, CURDATE(), 400.00, 1, \'\')',
            $invoiceId
        ));
        $lockHolder->exec(sprintf(
            'UPDATE ip_invoice_amounts SET invoice_paid = 400.00, invoice_balance = 100.00 WHERE invoice_id = %d',
            $invoiceId
        ));

        $release = $lockHolder->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);

        $body = $this->finishAsyncRequest($handle);

        /* Assert: Business Logic (A) — once unblocked, it must re-validate against
         * the now-current balance (100.00) and reject the 400.00 as oversized. */
        $json = json_decode($body, true);
        self::assertSame(0, $json['success'] ?? null, 'Body: ' . $body);

        /* Assert: Data Integrity (D) — only the racing payment landed, balance never went negative */
        $this->resetDatabaseConnection();
        $this->assertDatabaseCount('ip_payments', 1, ['invoice_id' => $invoiceId]);
        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        self::assertEqualsWithDelta(100.00, (float) $amounts['invoice_balance'], 0.001);
        self::assertGreaterThanOrEqual(-0.001, (float) $amounts['invoice_balance']);
    }

    #[Test]
    public function it_still_allows_a_single_legitimate_payment_to_succeed(): void
    {
        /* Arrange */
        $invoiceId = $this->seedPayableInvoice(500.00);

        /* Act: one legitimate payment within the balance, no contention */
        $response = $this->ajax('POST', '/payments/ajax/add', [
            'invoice_id'     => (string) $invoiceId,
            'payment_date'   => date('Y-m-d'),
            'payment_amount' => '400.00',
        ]);

        /* Assert: Business Logic (A) */
        $json = json_decode($response->body(), true);
        $this->assertSame(1, $json['success'] ?? null, 'Body: ' . $response->body());

        /* Assert: Data Integrity (D) */
        $this->assertDatabaseHas('ip_payments', ['invoice_id' => $invoiceId, 'payment_amount' => '400.00']);
        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        self::assertEqualsWithDelta(100.00, (float) $amounts['invoice_balance'], 0.001);
    }

    #[Test]
    public function it_does_not_add_the_amount_of_a_payment_from_another_invoice_to_the_balance_check(): void
    {
        /* Arrange: invoice A owes 100.00; invoice B has an unrelated 400.00 payment */
        $invoiceA  = $this->seedPayableInvoice(100.00);
        $invoiceB  = $this->seedPayableInvoice(500.00);
        $foreignId = $this->seedPayment($invoiceB, ['payment_amount' => '400.00']);

        /* Act: pay 450.00 on A while naming B's payment as the one being edited */
        $response = $this->ajax('POST', '/payments/ajax/add', [
            'invoice_id'     => (string) $invoiceA,
            'payment_id'     => (string) $foreignId,
            'payment_date'   => date('Y-m-d'),
            'payment_amount' => '450.00',
        ]);

        /* Assert: refused, and no payment was recorded against A */
        $json = json_decode($response->body(), true);
        $this->assertSame(0, $json['success'] ?? null, 'Body: ' . $response->body());
        $this->assertDatabaseCount('ip_payments', 0, ['invoice_id' => $invoiceA]);
    }

    #[Test]
    public function it_ignores_a_payment_id_that_does_not_exist_in_the_balance_check(): void
    {
        /* Arrange */
        $invoiceId = $this->seedPayableInvoice(100.00);

        /* Act */
        $response = $this->ajax('POST', '/payments/ajax/add', [
            'invoice_id'     => (string) $invoiceId,
            'payment_id'     => '999999',
            'payment_date'   => date('Y-m-d'),
            'payment_amount' => '150.00',
        ]);

        /* Assert: refused on the real balance */
        $json = json_decode($response->body(), true);
        $this->assertSame(0, $json['success'] ?? null, 'Body: ' . $response->body());
        $this->assertDatabaseCount('ip_payments', 0, ['invoice_id' => $invoiceId]);
    }

    private function validPayload(int $invoiceId): array
    {
        return [
            'invoice_id'     => (string) $invoiceId,
            'payment_date'   => date('Y-m-d'),
            'payment_amount' => '25.00',
        ];
    }

    /**
     * Mdl_invoice_amounts::calculate() (run by every payment save) recomputes
     * invoice_total/invoice_balance purely from real ip_invoice_items /
     * ip_invoice_item_amounts rows — it ignores whatever value seedInvoice()'s
     * amountOverrides set directly on ip_invoice_amounts. A test that saves more
     * than one payment against the same invoice needs a real line item behind it,
     * or the balance collapses to 0 (and then negative) the moment the first
     * payment is saved.
     */
    private function seedInvoiceItem(int $invoiceId, string $amount): void
    {
        $itemId = $this->databaseInsert('ip_invoice_items', [
            'invoice_id'       => $invoiceId,
            'item_tax_rate_id' => 0,
            'item_date_added'  => date('Y-m-d'),
            'item_name'        => 'Test item',
            'item_quantity'    => '1.00',
            'item_price'       => $amount,
            'item_order'       => 1,
        ]);

        $this->databaseInsert('ip_invoice_item_amounts', [
            'item_id'        => $itemId,
            'item_subtotal'  => $amount,
            'item_tax_total' => '0.00',
            'item_discount'  => '0.00',
            'item_total'     => $amount,
        ]);
    }
}
