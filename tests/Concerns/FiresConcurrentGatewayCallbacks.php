<?php

namespace Tests\Concerns;

use RuntimeException;

/**
 * Fire guest gateway callbacks (Stripe callback, PayPal capture) as genuinely parallel subprocesses against one
 * invoice and assert the money invariant afterwards: at most one payment per invoice, balance never negative,
 * paid never above total.
 */
trait FiresConcurrentGatewayCallbacks
{
    /** Rounds to fire the concurrent pair, the race is timing-dependent, so retry. */
    private const RACE_ROUNDS = 8;

    /**
     * A guest-visible invoice with one line item worth $balance, so that
     * Mdl_invoice_amounts::calculate() (run by the payment save) recomputes
     * invoice_total / invoice_balance to real figures instead of zero.
     */
    protected function seedInvoiceWithLineItem(float $balance): int
    {
        $money     = number_format($balance, 2, '.', '');
        $clientId  = $this->seedClient();
        $invoiceId = $this->seedInvoice(
            $clientId,
            ['invoice_status_id' => 2],
            [
                'invoice_total'         => $money,
                'invoice_balance'       => $money,
                'invoice_item_subtotal' => $money,
            ],
        );

        $itemId = $this->databaseInsert('ip_invoice_items', [
            'invoice_id'       => $invoiceId,
            'item_tax_rate_id' => 0,
            'item_date_added'  => date('Y-m-d'),
            'item_name'        => 'Race test item',
            'item_quantity'    => '1.00',
            'item_price'       => $money,
            'item_order'       => 1,
        ]);

        $this->databaseInsert('ip_invoice_item_amounts', [
            'item_id'        => $itemId,
            'item_subtotal'  => $money,
            'item_tax_total' => '0.00',
            'item_discount'  => '0.00',
            'item_total'     => $money,
        ]);

        return $invoiceId;
    }

    // -------------------------------------------------------------------------

    private function assertMoneyInvariant(int $invoiceId, int $round): void
    {
        $this->resetDatabaseConnection();

        // At most one payment row per invoice — a raced double-record makes this 2.
        $this->assertDatabaseCount('ip_payments', 1, ['invoice_id' => $invoiceId]);

        $amounts = $this->databaseFetchOne('ip_invoice_amounts', ['invoice_id' => $invoiceId]);
        self::assertNotNull($amounts);
        $paid    = (float) $amounts['invoice_paid'];
        $balance = (float) $amounts['invoice_balance'];
        $total   = (float) $amounts['invoice_total'];

        self::assertGreaterThanOrEqual(-0.001, $balance, sprintf('Round %d: invoice_balance went negative (%.2f) — the callbacks over-credited.', $round, $balance));
        self::assertLessThanOrEqual($total + 0.001, $paid, sprintf('Round %d: invoice_paid (%.2f) exceeds invoice_total (%.2f).', $round, $paid, $total));
    }

    /**
     * @param array<int, array{method: string, uri: string, env: array<string, string>}> $requests
     */
    private function fireConcurrently(array $requests): void
    {
        $this->resetDatabaseConnection();

        $command = sprintf('php %s', escapeshellarg(dirname(__DIR__) . '/Integration/bin/request.php'));
        $baseEnv = getenv();

        $procs = [];
        foreach ($requests as $i => $request) {
            $payload = [
                'method'  => mb_strtoupper($request['method']),
                'uri'     => $request['uri'],
                'query'   => [],
                'post'    => [],
                'cookies' => [],
                'session' => [],
                'env'     => $request['env'],
                'ajax'    => false,
            ];

            $env = array_merge($baseEnv, [
                'CI_TEST_REQUEST' => base64_encode((string) json_encode($payload, JSON_THROW_ON_ERROR)),
            ]);

            $proc = proc_open(
                $command,
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__),
                $env,
            );

            if ( ! is_resource($proc)) {
                throw new RuntimeException('Unable to start concurrent request process ' . $i);
            }

            fclose($pipes[0]);
            $procs[] = ['proc' => $proc, 'pipes' => $pipes];
        }

        foreach ($procs as $entry) {
            stream_get_contents($entry['pipes'][1]);
            fclose($entry['pipes'][1]);
            stream_get_contents($entry['pipes'][2]);
            fclose($entry['pipes'][2]);
            proc_close($entry['proc']);
        }

        $this->resetDatabaseConnection();
    }

    /**
     * @return array{method: string, uri: string, env: array<string, string>}
     */
    private function stripeCallbackRequest(string $urlKey, string $paymentIntent, int $amountTotalMinor): array
    {
        $session = ['status' => 200, 'body' => json_encode([
            'id'                  => 'cs_' . bin2hex(random_bytes(6)),
            'object'              => 'checkout.session',
            'status'              => 'complete',
            'mode'                => 'payment',
            'payment_status'      => 'paid',
            'client_reference_id' => $urlKey,
            'payment_intent'      => $paymentIntent,
            'currency'            => 'eur',
            'amount_total'        => $amountTotalMinor,
            'amount_received'     => $amountTotalMinor,
            'livemode'            => false,
        ])];

        return [
            'method' => 'GET',
            'uri'    => '/guest/gateways/stripe/callback/cs_test_' . bin2hex(random_bytes(4)),
            'env'    => ['STRIPE_MOCK_RESPONSES' => json_encode([$session])],
        ];
    }

    /**
     * @return array{method: string, uri: string, env: array<string, string>}
     */
    private function paypalCaptureRequest(int $invoiceId, string $captureId, string $amount): array
    {
        $auth = ['status' => 200, 'body' => json_encode(['access_token' => 'fake-bearer-token'])];
        // paypal_capture_payment() reads the order back via showOrderDetails() to verify
        // it against the current invoice BEFORE capturing (GHSA-m2c5-pmxf-qfh5) — this
        // precedes captureOrder() in the request sequence, so the mock queue needs it too.
        $orderDetails = ['status' => 200, 'body' => json_encode([
            'purchase_units' => [[
                'invoice_id' => $invoiceId,
                'amount'     => ['value' => $amount, 'currency_code' => 'EUR'],
            ]],
            'id' => 'PAYPAL-ORDER' . $captureId,
        ])];
        $capture = ['status' => 200, 'body' => json_encode([
            'purchase_units' => [[
                'payments' => [
                    'captures' => [[
                        'status'     => 'COMPLETED',
                        'invoice_id' => $invoiceId,
                        'id'         => $captureId,
                        'amount'     => ['value' => $amount, 'currency_code' => 'EUR'],
                    ]],
                ],
            ]],
            'id' => 'PAYPAL-ORDER' . $captureId,
        ])];

        return [
            'method' => 'POST',
            'uri'    => '/guest/gateways/paypal/paypal_capture_payment/ORDER' . preg_replace('/[^A-Za-z0-9]/', '', $captureId),
            'env'    => ['PAYPAL_MOCK_RESPONSES' => json_encode([$auth, $orderDetails, $capture])],
        ];
    }
}
