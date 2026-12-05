<?php

namespace Tests\Feature\Payments;

use Payments;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\AbstractTestCase;
use Tests\Concerns\HoldsPaymentInvoiceLock;

#[CoversClass(Payments::class)]
class PaymentsControllerTest extends AbstractTestCase
{
    use HoldsPaymentInvoiceLock;

    protected function setUp(): void
    {
        parent::setUp();
    }

    // -------------------------------------------------------------------------
    // List
    // -------------------------------------------------------------------------

    #[Test]
    public function it_lists_payments(): void
    {
        $this->arrangeAdmin();
        /* Arrange */
        $clientId           = $this->seedClient(['client_name' => 'Payment List Client']);
        $invoiceId          = $this->seedInvoice($clientId);
        $paymentCountBefore = $this->databaseCount('ip_payments');
        $this->seedPayment($invoiceId, ['payment_amount' => '99.00']);

        /* Act */
        $response = $this->get('/payments');

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyContains($response, '99.00');

        /* Assert: Business Logic (A) */
        $this->assertDatabaseHas('ip_payments', ['invoice_id' => $invoiceId, 'payment_amount' => '99.00']);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore + 1, $paymentCountAfter);

        /* Assert: Data Integrity (D) */
        $payment = $this->databaseFetchOne('ip_payments', ['invoice_id' => $invoiceId, 'payment_amount' => '99.00']);
        $this->assertSame($invoiceId, (int) $payment['invoice_id']);

        /* Assert: Boundary Cases (F) */
        // No $0.00 payment was created in this test — this listing must not spuriously
        // introduce one.
        $zeroPaymentCheck = $this->databaseCount('ip_payments', ['payment_amount' => '0.00']);
        $this->assertSame(0, $zeroPaymentCheck);

        /* Assert: Idempotency (E) */
        $response2 = $this->get('/payments');
        $this->assertResponseStatusCode($response2, 200);
        $this->assertResponseBodyContains($response2, '99.00');
    }

    // -------------------------------------------------------------------------
    // Create
    // -------------------------------------------------------------------------

    #[Test]
    public function it_creates_a_payment_and_links_it_to_the_invoice(): void
    {
        $this->arrangeAdmin();
        /**
         * POST /payments/form
         * {
         *     "invoice_id": "<invoiceId>",
         *     "payment_method_id": "1",
         *     "payment_amount": "250.00",
         *     "payment_date": "2026-06-21",
         *     "payment_note": "Test payment",
         *     "btn_submit": "1"
         * }.
         */

        /* Arrange */
        $clientId  = $this->seedClient(['client_name' => 'Payment Create Client']);
        $invoiceId = $this->seedInvoice($clientId, [], [
            'invoice_total'   => '250.00',
            'invoice_balance' => '250.00',
        ]);

        /* Act */
        $response = $this->post('/payments/form', [
            'invoice_id'        => $invoiceId,
            'payment_method_id' => '1',
            'payment_amount'    => '250.00',
            'payment_date'      => date('Y-m-d'),
            'payment_note'      => 'Test payment',
            'btn_submit'        => '1',
        ]);

        /* Assert */
        self::assertTrue($response->isRedirect(), 'Successful create must redirect.');
        $this->assertDatabaseHas('ip_payments', [
            'invoice_id'     => $invoiceId,
            'payment_amount' => '250.00',
        ]);
    }

    // -------------------------------------------------------------------------
    // Update
    // -------------------------------------------------------------------------

    #[Test]
    public function it_renders_the_edit_payment_form_showing_existing_amount(): void
    {
        $this->arrangeAdmin();
        /* Arrange */
        $clientId           = $this->seedClient(['client_name' => 'Payment Edit Client']);
        $invoiceId          = $this->seedInvoice($clientId);
        $paymentId          = $this->seedPayment($invoiceId, ['payment_amount' => '175.50']);
        $paymentCountBefore = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->get('/payments/form/' . $paymentId);

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 200);
        $this->assertResponseBodyContains($response, '175');

        /* Assert: Business Logic (A) */
        $this->assertDatabaseHas('ip_payments', ['payment_id' => $paymentId, 'payment_amount' => '175.50']);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Data Integrity (D) */
        $payment = $this->databaseFetchOne('ip_payments', ['payment_id' => $paymentId]);
        $this->assertSame($invoiceId, (int) $payment['invoice_id']);
        $this->assertSame('175.50', $payment['payment_amount']);

        /* Assert: Boundary Cases (F) */
        $nonExistentPayment = $this->databaseFetchOne('ip_payments', ['payment_id' => 999999]);
        $this->assertNull($nonExistentPayment);

        /* Assert: Idempotency (E) */
        $response2 = $this->get('/payments/form/' . $paymentId);
        $this->assertResponseStatusCode($response2, 200);
        $this->assertResponseBodyContains($response2, '175');
    }

    #[Test]
    public function it_updates_a_payment(): void
    {
        $this->arrangeAdmin();
        /**
         * POST /payments/form/{id}
         * {
         *     "invoice_id": "<invoiceId>",
         *     "payment_method_id": "1",
         *     "payment_amount": "300.00",
         *     "payment_date": "2026-06-21",
         *     "payment_note": "Updated payment",
         *     "btn_submit": "1"
         * }.
         */

        /* Arrange */
        $clientId  = $this->seedClient(['client_name' => 'Payment Update Client']);
        $invoiceId = $this->seedInvoice($clientId, [], ['invoice_total' => '300.00', 'invoice_balance' => '300.00']);
        $paymentId = $this->seedPayment($invoiceId, ['payment_amount' => '100.00']);

        /* Act */
        $response = $this->post('/payments/form/' . $paymentId, [
            'invoice_id'        => $invoiceId,
            'payment_method_id' => '1',
            'payment_amount'    => '300.00',
            'payment_date'      => date('Y-m-d'),
            'payment_note'      => 'Updated payment',
            'btn_submit'        => '1',
        ]);

        /* Assert */
        self::assertTrue($response->isRedirect(), 'Successful update must redirect.');
        $this->assertDatabaseHas('ip_payments', ['payment_id' => $paymentId, 'payment_amount' => '300.00']);
        $this->assertDatabaseMissing('ip_payments', ['payment_id' => $paymentId, 'payment_amount' => '100.00']);
    }

    // -------------------------------------------------------------------------
    // Delete
    // -------------------------------------------------------------------------

    #[Test]
    public function it_deletes_a_payment(): void
    {
        $this->arrangeAdmin();
        /* Arrange */
        $clientId  = $this->seedClient(['client_name' => 'Payment Delete Client']);
        $invoiceId = $this->seedInvoice($clientId);
        $paymentId = $this->seedPayment($invoiceId, ['payment_amount' => '50.00']);
        $this->assertDatabaseHas('ip_payments', ['payment_id' => $paymentId]);
        $paymentCountBefore = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->post('/payments/delete/' . $paymentId, []);

        /* Assert: Error Semantics (C) */
        self::assertTrue($response->isRedirect(), 'Delete must redirect.');

        /* Assert: Business Logic (A) */
        $this->assertDatabaseMissing('ip_payments', ['payment_id' => $paymentId]);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore - 1, $paymentCountAfter);

        /* Assert: Data Integrity (D) */
        $deletedPayment = $this->databaseFetchOne('ip_payments', ['payment_id' => $paymentId]);
        $this->assertNull($deletedPayment);
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId]);
        $this->assertNotNull($invoice, 'Deleting a payment must not cascade-delete its parent invoice.');

        /* Assert: Boundary Cases (F) */
        $response2 = $this->post('/payments/delete/999999', []);
        $this->assertTrue($response2->isRedirect());

        /* Assert: Idempotency (E) */
        $response3 = $this->post('/payments/delete/' . $paymentId, []);
        $this->assertTrue($response3->isRedirect());
        $this->assertDatabaseMissing('ip_payments', ['payment_id' => $paymentId]);
    }

    // -------------------------------------------------------------------------
    // Validation failures — missing required fields
    // -------------------------------------------------------------------------

    #[Test]
    public function it_fails_to_create_without_invoice_id(): void
    {
        $this->arrangeAdmin();
        /**
         * POST /payments/form
         * {
         *     "invoice_id": "",
         *     "payment_amount": "100.00",
         *     "payment_date": "2026-06-21",
         *     "btn_submit": "1"
         * }.
         */

        /* Arrange */
        $paymentCountBefore = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->post('/payments/form', [
            'invoice_id'     => '',
            'payment_amount' => '100.00',
            'payment_date'   => date('Y-m-d'),
            'btn_submit'     => '1',
        ]);

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 200);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Business Logic (A) */
        $this->assertDatabaseCount('ip_payments', 0);

        /* Assert: Data Integrity (D) */
        $this->assertDatabaseMissing('ip_payments', ['payment_amount' => '100.00']);

        /* Assert: Boundary Cases (F) */
        $this->post('/payments/form', ['invoice_id' => null, 'payment_amount' => '100.00', 'payment_date' => date('Y-m-d'), 'btn_submit' => '1']);
        $this->assertDatabaseCount('ip_payments', 0);

        /* Assert: Idempotency (E) */
        $response2 = $this->post('/payments/form', [
            'invoice_id'     => '',
            'payment_amount' => '100.00',
            'payment_date'   => date('Y-m-d'),
            'btn_submit'     => '1',
        ]);
        $this->assertResponseStatusCode($response2, 200);
        $this->assertDatabaseCount('ip_payments', 0);
    }

    #[Test]
    public function it_fails_to_create_without_payment_amount(): void
    {
        $this->arrangeAdmin();
        /**
         * POST /payments/form
         * {
         *     "invoice_id": "<invoiceId>",
         *     "payment_amount": "",
         *     "payment_date": "2026-06-21",
         *     "btn_submit": "1"
         * }.
         */

        /* Arrange */
        $clientId           = $this->seedClient(['client_name' => 'Payment Fail Client']);
        $invoiceId          = $this->seedInvoice($clientId);
        $paymentCountBefore = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->post('/payments/form', [
            'invoice_id'     => $invoiceId,
            'payment_amount' => '',
            'payment_date'   => date('Y-m-d'),
            'btn_submit'     => '1',
        ]);

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 200);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Business Logic (A) */
        $this->assertDatabaseCount('ip_payments', 0);
        $this->assertDatabaseMissing('ip_payments', ['invoice_id' => $invoiceId]);

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId]);
        $this->assertSame($invoiceId, (int) $invoice['invoice_id']);

        /* Assert: Boundary Cases (F) */
        // Mdl_payments::validate_payment_amount() only rejects amounts that exceed the
        // invoice balance ($amount > $invoice_balance); '0' passes both that and CI3's
        // required rule (which only rejects an empty string), so — unlike the missing
        // ('') case above — a $0.00 payment is valid and does get created.
        $this->post('/payments/form', ['invoice_id' => $invoiceId, 'payment_amount' => '0', 'payment_date' => date('Y-m-d'), 'btn_submit' => '1']);
        $this->assertDatabaseCount('ip_payments', 1);
        $this->assertDatabaseHas('ip_payments', ['invoice_id' => $invoiceId, 'payment_amount' => '0.00']);

        /* Assert: Idempotency (E) */
        $response2 = $this->post('/payments/form', [
            'invoice_id'     => $invoiceId,
            'payment_amount' => '',
            'payment_date'   => date('Y-m-d'),
            'btn_submit'     => '1',
        ]);
        $this->assertResponseStatusCode($response2, 200);
        // Still 1: the boundary-case $0.00 payment above did get created; this repeat of
        // the empty-amount case must still be rejected and not add a second row.
        $this->assertDatabaseCount('ip_payments', 1);
    }

    #[Test]
    public function it_fails_to_create_without_payment_date(): void
    {
        $this->arrangeAdmin();
        /**
         * POST /payments/form
         * {
         *     "invoice_id": "<invoiceId>",
         *     "payment_amount": "100.00",
         *     "payment_date": "",
         *     "btn_submit": "1"
         * }.
         */

        /* Arrange */
        $clientId           = $this->seedClient(['client_name' => 'Payment No Date Client']);
        $invoiceId          = $this->seedInvoice($clientId);
        $paymentCountBefore = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->post('/payments/form', [
            'invoice_id'     => $invoiceId,
            'payment_amount' => '100.00',
            'payment_date'   => '',
            'btn_submit'     => '1',
        ]);

        /* Assert: Error Semantics (C) */
        $this->assertResponseStatusCode($response, 200);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Business Logic (A) */
        $this->assertDatabaseCount('ip_payments', 0);
        $this->assertDatabaseMissing('ip_payments', ['invoice_id' => $invoiceId, 'payment_amount' => '100.00']);

        /* Assert: Data Integrity (D) */
        $invoice = $this->databaseFetchOne('ip_invoices', ['invoice_id' => $invoiceId]);
        $this->assertSame($invoiceId, (int) $invoice['invoice_id']);

        /* Assert: Boundary Cases (F) */
        $this->post('/payments/form', ['invoice_id' => $invoiceId, 'payment_amount' => '100.00', 'payment_date' => '0000-00-00', 'btn_submit' => '1']);
        $this->assertDatabaseCount('ip_payments', 0);

        /* Assert: Idempotency (E) */
        $response2 = $this->post('/payments/form', [
            'invoice_id'     => $invoiceId,
            'payment_amount' => '100.00',
            'payment_date'   => '',
            'btn_submit'     => '1',
        ]);
        $this->assertResponseStatusCode($response2, 200);
        $this->assertDatabaseCount('ip_payments', 0);
    }

    // -------------------------------------------------------------------------
    // payment_external_id field (nullable: only gateway payments have values)
    // -------------------------------------------------------------------------

    #[Test]
    public function it_creates_manual_payment_with_null_external_id(): void
    {
        $this->arrangeAdmin();
        /* Manual payments (no gateway) have NULL external_id; duplicates allowed */
        $clientId  = $this->seedClient(['client_name' => 'Manual Payment Client']);
        $invoiceId = $this->seedInvoice($clientId, [], [
            'invoice_total'   => '75.00',
            'invoice_balance' => '75.00',
        ]);
        // Mdl_invoice_amounts::calculate() (run by every payment save) recomputes the
        // balance from real ip_invoice_items rows, not the amountOverrides above — and
        // this test saves two 75.00 payments, so it needs 150.00 of real balance behind
        // it or the second save would be correctly rejected as exceeding the balance
        // (a different bug from the "duplicates allowed" behavior this test is about).
        $itemId = $this->databaseInsert('ip_invoice_items', [
            'invoice_id'       => $invoiceId,
            'item_tax_rate_id' => 0,
            'item_date_added'  => date('Y-m-d'),
            'item_name'        => 'Test item',
            'item_quantity'    => '1.00',
            'item_price'       => '150.00',
            'item_order'       => 1,
        ]);
        $this->databaseInsert('ip_invoice_item_amounts', [
            'item_id'        => $itemId,
            'item_subtotal'  => '150.00',
            'item_tax_total' => '0.00',
            'item_discount'  => '0.00',
            'item_total'     => '150.00',
        ]);
        $paymentCountBefore = $this->databaseCount('ip_payments');

        $response = $this->post('/payments/form', [
            'invoice_id'        => $invoiceId,
            'payment_method_id' => '1',
            'payment_amount'    => '75.00',
            'payment_date'      => date('Y-m-d'),
            'payment_note'      => 'Manual payment',
            'btn_submit'        => '1',
        ]);

        /* Assert: Error Semantics (C) */
        self::assertTrue($response->isRedirect());

        /* Assert: Business Logic (A) */
        $this->assertDatabaseHas('ip_payments', [
            'invoice_id'          => $invoiceId,
            'payment_amount'      => '75.00',
            'payment_external_id' => null,
        ]);

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore + 1, $paymentCountAfter);

        /* Assert: Data Integrity (D) */
        $payment = $this->databaseFetchOne('ip_payments', ['invoice_id' => $invoiceId, 'payment_amount' => '75.00']);
        $this->assertSame($invoiceId, (int) $payment['invoice_id']);
        $this->assertNull($payment['payment_external_id']);

        /* Assert: Boundary Cases (F) */
        $secondManualPayment = $this->post('/payments/form', [
            'invoice_id'        => $invoiceId,
            'payment_method_id' => '1',
            'payment_amount'    => '75.00',
            'payment_date'      => date('Y-m-d'),
            'payment_note'      => 'Manual payment 2',
            'btn_submit'        => '1',
        ]);
        $this->assertTrue($secondManualPayment->isRedirect());

        /* Assert: Idempotency (E) */
        $paymentCountAfter2 = $this->databaseCount('ip_payments', ['invoice_id' => $invoiceId]);
        $this->assertSame(2, $paymentCountAfter2);
    }

    // -------------------------------------------------------------------------
    // Guest redirect — always last
    // -------------------------------------------------------------------------

    #[Test]
    public function it_redirects_an_unauthenticated_visitor_away_from_the_payments_list(): void
    {
        $this->arrangeAdmin();
        /* Arrange */
        $this->actingAsGuest();
        $paymentCountBefore = $this->databaseCount('ip_payments');

        /* Act */
        $response = $this->get('/payments');

        /* Assert: Error Semantics (C) */
        self::assertTrue($response->isRedirect(), 'Unauthenticated request must redirect to login.');

        /* Assert: State Isolation (B) */
        $paymentCountAfter = $this->databaseCount('ip_payments');
        $this->assertSame($paymentCountBefore, $paymentCountAfter);

        /* Assert: Business Logic (A) */
        // This app's redirect() issues 307 (Temporary Redirect), not the classic CI3
        // default of 302 — see the "Debugging a Feature-test request subprocess"
        // section in CLAUDE.md, which traced this exact behavior.
        $this->assertResponseStatusCode($response, 307);

        /* Assert: Data Integrity (D) */
        $this->assertResponseStatusCode($response, 307);

        /* Assert: Boundary Cases (F) */
        $response2 = $this->get('/payments/form/999999');
        $this->assertTrue($response2->isRedirect());

        /* Assert: Idempotency (E) */
        $response3 = $this->get('/payments');
        $this->assertTrue($response3->isRedirect());
        $this->assertResponseStatusCode($response3, 307);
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
    public function it_blocks_a_concurrent_admin_form_payment_until_a_racing_submission_releases_the_invoice_lock(): void
    {
        $this->arrangePaymentLock();
        /* Arrange: same setup, but through the non-ajax Payments::form() entry point */
        $invoiceId  = $this->seedPayableInvoice(500.00);
        $lockName   = 'ip:payment:invoice:' . $invoiceId;
        $lockHolder = $this->openSecondaryConnection();

        $acquired = $lockHolder->prepare('SELECT GET_LOCK(?, ?) AS acquired');
        $acquired->execute([$lockName, 5]);
        self::assertSame(1, (int) $acquired->fetch(PDO::FETCH_ASSOC)['acquired'], 'Test setup could not acquire the named lock.');

        /* Act: dispatch the real form submission without waiting for it */
        $handle = $this->startAsyncPost('/payments/form', [
            'invoice_id'     => (string) $invoiceId,
            'payment_date'   => date('Y-m-d'),
            'payment_amount' => '400.00',
            'btn_submit'     => '1',
        ]);

        usleep((int) (self::LOCK_HOLD_SECONDS * 1_000_000));

        /* Assert: the request must still be waiting on the lock at this point —
         * same non-blocking process-status discriminator as the ajax test. */
        $status = proc_get_status($handle['proc']);
        self::assertTrue(
            $status['running'],
            'The admin form payment request already completed before the racing submission released the '
            . 'invoice lock — Payments::form() is not serializing on PaymentCallbackLock.'
        );

        $lockHolder->exec(sprintf(
            'INSERT INTO ip_payments (invoice_id, payment_date, payment_amount, payment_method_id) VALUES (%d, CURDATE(), 400.00, 1)',
            $invoiceId
        ));
        $lockHolder->exec(sprintf(
            'UPDATE ip_invoice_amounts SET invoice_paid = 400.00, invoice_balance = 100.00 WHERE invoice_id = %d',
            $invoiceId
        ));

        $release = $lockHolder->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);

        $result = $this->finishAsyncRequestFull($handle);

        /* Assert: once unblocked, it must re-validate against the now-current
         * balance (100.00) and reject the 400.00 — i.e. NOT redirect to the
         * payments list the way a successful save does. */
        $redirected = array_filter($result['headers'], static fn ($h) => stripos((string) $h, 'Location:') === 0);
        self::assertSame([], array_values($redirected), 'The form submission redirected as if it had succeeded, despite the balance no longer covering the payment.');

        /* Assert: Data Integrity — only the racing payment landed, balance never went negative */
        $this->resetDatabaseConnection();
        $this->assertDatabaseCount('ip_payments', 1, ['invoice_id' => $invoiceId]);
        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        self::assertEqualsWithDelta(100.00, (float) $amounts['invoice_balance'], 0.001);
        self::assertGreaterThanOrEqual(-0.001, (float) $amounts['invoice_balance']);
    }

    /**
     * Intentionally slow (~10s): PaymentCallbackLock::acquire() is called with
     * no explicit timeout, so it uses GET_LOCK's default of 10 seconds. Holding
     * the named lock for the whole request is the only way to make acquire()
     * actually return false and exercise Payments::form()'s "! $lock_acquired"
     * branch -- every other test in this file releases the lock quickly and so
     * only ever exercises the lock-SUCCEEDED-but-then-rejected-on-balance path
     * (CodeIgniter's own validation_errors() rendering), never this one.
     */
    #[Test]
    public function it_renders_a_distinct_message_when_the_invoice_lock_cannot_be_acquired(): void
    {
        $this->arrangePaymentLock();
        /* Arrange: hold the named lock for the entire request */
        $invoiceId  = $this->seedPayableInvoice(500.00);
        $lockName   = 'ip:payment:invoice:' . $invoiceId;
        $lockHolder = $this->openSecondaryConnection();

        $acquired = $lockHolder->prepare('SELECT GET_LOCK(?, ?) AS acquired');
        $acquired->execute([$lockName, 5]);
        self::assertSame(1, (int) $acquired->fetch(PDO::FETCH_ASSOC)['acquired'], 'Test setup could not acquire the named lock.');

        /* Act: the request blocks in PaymentCallbackLock::acquire()'s default
         * 10s GET_LOCK timeout, since the lock above is never released early. */
        $handle = $this->startAsyncPost('/payments/form', [
            'invoice_id'     => (string) $invoiceId,
            'payment_date'   => date('Y-m-d'),
            'payment_amount' => '400.00',
            'btn_submit'     => '1',
        ]);

        $result = $this->finishAsyncRequestFull($handle);

        $release = $lockHolder->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);

        /* Assert: no save happened, so no redirect to the payments list */
        $redirected = array_filter($result['headers'], static fn ($h) => stripos((string) $h, 'Location:') === 0);
        self::assertSame([], array_values($redirected), 'The form submission redirected despite the invoice lock never being acquired.');

        /* Assert: the lock-contention message is actually rendered in the page,
         * and the (wrong, pre-review-fix) balance message is not -- this is the
         * concrete claim the reviewer asked to see verified, not just reasoned
         * about from the CodeIgniter Session source. */
        self::assertStringContainsString(
            'Another payment for this invoice is being processed',
            $result['body'],
            'The lock-contention flash message was not found in the rendered form.'
        );
        self::assertStringNotContainsString(
            'Payment amount cannot exceed invoice balance',
            $result['body'],
            'The lock-contention path rendered the over-balance validation message instead of its own.'
        );

        /* Assert: Data Integrity — nothing was saved while the lock was held */
        $this->resetDatabaseConnection();
        $this->assertDatabaseCount('ip_payments', 0, ['invoice_id' => $invoiceId]);
    }

    #[Test]
    public function it_counts_the_amount_of_the_payment_being_edited_when_it_belongs_to_the_same_invoice(): void
    {
        $this->arrangePaymentLock();
        /* Arrange: invoice owes 100.00 and already holds its own 400.00 payment */
        $invoiceId = $this->seedPayableInvoice(100.00);
        $ownId     = $this->seedPayment($invoiceId, ['payment_amount' => '400.00']);

        /* Act: edit that payment through the edit form, which posts its id, to 450.00; that fits within 100.00 + its own 400.00 */
        $response = $this->post('/payments/form/' . $ownId, [
            'invoice_id'        => (string) $invoiceId,
            'payment_id'        => (string) $ownId,
            'payment_method_id' => '1',
            'payment_date'      => date('Y-m-d'),
            'payment_amount'    => '450.00',
            'btn_submit'        => '1',
        ]);

        /* Assert: the payment itself was edited, and the invoice still holds one payment */
        $this->assertTrue($response->isRedirect(), 'Body: ' . $response->body());
        $this->assertDatabaseHas('ip_payments', ['payment_id' => $ownId, 'payment_amount' => '450.00']);
        $this->assertDatabaseCount('ip_payments', 1, ['invoice_id' => $invoiceId]);
    }

    private function arrangeAdmin(): void
    {
        $this->actingAsAdmin();
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'decimal_point', 'setting_value' => '.']);
        $this->databaseInsertOrIgnore('ip_settings', ['setting_key' => 'tax_rate_decimal_places', 'setting_value' => '2']);
    }

    private function arrangePaymentLock(): void
    {
        $this->actingAsAdmin();
    }
}
