<?php

namespace Tests\Concerns;

use PDO;
use RuntimeException;

/**
 * Hold the per-invoice payment lock (PaymentCallbackLock, a MySQL advisory lock) from a second database
 * connection and dispatch the real HTTP request while it is held. The ordering is then deterministic: the
 * request cannot complete before the test releases the lock, which is asserted from wall-clock time instead
 * of hoping two processes interleave inside the few-millisecond validate-and-save window.
 */
trait HoldsPaymentInvoiceLock
{
    private const LOCK_HOLD_SECONDS = 0.5;

    /**
     * A real line item behind the balance, so Mdl_invoice_amounts::calculate()
     * (run by every payment save) recomputes invoice_total/invoice_balance to
     * a real figure instead of collapsing to zero.
     */
    protected function seedPayableInvoice(float $balance): int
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

    /**
     * A brand-new PDO connection, distinct from the cached test connection:
     * MySQL's GET_LOCK/RELEASE_LOCK are scoped per connection, so simulating a
     * concurrent session requires a genuinely separate connection.
     */
    private function openSecondaryConnection(): PDO
    {
        $basePath = dirname(__DIR__, 2);
        require_once $basePath . '/bootstrap/kernel.php';

        $active_group = null;
        $db           = [];
        require $basePath . '/application/config/database.php';

        $cfg = $db[$active_group ?? 'default'] ?? [];

        return new PDO(
            sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8',
                (string) ($cfg['hostname'] ?? '127.0.0.1'),
                (int) ($cfg['port'] ?? 3306),
                (string) ($cfg['database'] ?? '')
            ),
            (string) ($cfg['username'] ?? ''),
            (string) ($cfg['password'] ?? ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{proc: resource, pipes: array<int, resource>}
     */
    private function startAsyncAjaxPost(string $uri, array $data): array
    {
        return $this->startAsyncPost($uri, $data, true);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{proc: resource, pipes: array<int, resource>}
     */
    private function startAsyncPost(string $uri, array $data, bool $ajax = false): array
    {
        $this->actingAsAdmin();
        $this->resetDatabaseConnection();

        $payload = [
            'method'  => 'POST',
            'uri'     => $uri,
            'query'   => [],
            'post'    => $data,
            'cookies' => [],
            'session' => $this->sessionData,
            'env'     => [],
            'ajax'    => $ajax,
        ];

        $command      = sprintf('php %s', escapeshellarg(dirname(__DIR__) . '/Integration/bin/request.php'));
        $inheritedEnv = getenv();
        foreach (['DB_HOSTNAME', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DB_DRIVER'] as $dbEnvKey) {
            unset($inheritedEnv[$dbEnvKey]);
        }
        $env = array_merge($inheritedEnv, [
            'CI_TEST_REQUEST' => base64_encode((string) json_encode($payload, JSON_THROW_ON_ERROR)),
        ]);

        $proc = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            $env,
        );

        if ( ! is_resource($proc)) {
            throw new RuntimeException('Unable to start async request process.');
        }

        fclose($pipes[0]);

        return ['proc' => $proc, 'pipes' => $pipes];
    }

    /**
     * @param array{proc: resource, pipes: array<int, resource>} $handle
     */
    private function finishAsyncRequest(array $handle): string
    {
        return $this->finishAsyncRequestFull($handle)['body'];
    }

    /**
     * @param array{proc: resource, pipes: array<int, resource>} $handle
     *
     * @return array{body: string, status: int, headers: array<int, string>}
     */
    private function finishAsyncRequestFull(array $handle): array
    {
        $stdout = stream_get_contents($handle['pipes'][1]);
        fclose($handle['pipes'][1]);
        stream_get_contents($handle['pipes'][2]);
        fclose($handle['pipes'][2]);
        proc_close($handle['proc']);

        $this->resetDatabaseConnection();

        preg_match('/__CI_TEST_RESULT_START__(.*?)__CI_TEST_RESULT_END__/s', $stdout ?: '', $matches);
        if ( ! isset($matches[1])) {
            throw new RuntimeException('Async request produced no CI result envelope. STDOUT: ' . $stdout);
        }

        $result = json_decode(base64_decode($matches[1], true), true, 512, JSON_THROW_ON_ERROR);

        return [
            'body'    => base64_decode((string) ($result['output'] ?? ''), true) ?: '',
            'status'  => (int) ($result['status'] ?? 200),
            'headers' => $result['headers'] ?? [],
        ];
    }
}
