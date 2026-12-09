<?php

namespace Tests\Unit\Core;

use MY_Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * application/core/MY_Log.php. The log file is log-<date>.php and its lines carry request data, so the
 * "No direct script access" line at the top is what keeps a direct request from running logged PHP.
 */
final class MyLogTest extends TestCase
{
    private const GUARD = "<?php defined('BASEPATH') OR exit('No direct script access allowed'); ?>\n\n";

    private string $dir;

    /** @var array<string, mixed> */
    private array $configBackup = [];

    protected function setUp(): void
    {
        require_once BASEPATH . 'core/Common.php';
        require_once BASEPATH . 'core/Log.php';
        require_once APPPATH . 'core/MY_Log.php';

        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ip_log_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);

        $config = get_config();
        foreach (['log_path', 'log_threshold', 'log_file_extension'] as $key) {
            $this->configBackup[$key] = $config[$key] ?? '';
        }
        get_config(['log_path' => $this->dir, 'log_threshold' => 1, 'log_file_extension' => '']);
    }

    protected function tearDown(): void
    {
        get_config($this->configBackup);

        foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    #[Test]
    public function it_writes_the_direct_access_line_when_it_creates_the_log_file(): void
    {
        /* Arrange */
        $log = new MY_Log();

        /* Act */
        $written = $log->write_log('error', 'first entry');

        /* Assert */
        self::assertTrue($written);
        self::assertStringStartsWith(self::GUARD, $this->logContents());
        self::assertStringContainsString('first entry', $this->logContents());
    }

    #[Test]
    public function it_puts_the_direct_access_line_back_in_a_log_file_that_was_emptied(): void
    {
        /* Arrange: the file exists but is empty, as after logrotate copytruncate */
        $log = new MY_Log();
        $log->write_log('error', 'before rotation');
        file_put_contents($this->logFile(), '');

        /* Act */
        $log->write_log('error', 'after rotation');

        /* Assert */
        self::assertStringStartsWith(self::GUARD, $this->logContents());
        self::assertStringContainsString('after rotation', $this->logContents());
    }

    #[Test]
    public function it_puts_the_direct_access_line_in_front_of_existing_lines_without_losing_them(): void
    {
        /* Arrange: a file that something else created, with a line already in it */
        file_put_contents($this->logFile(), "ERROR - 2026-01-01 00:00:00 --> kept line\n");
        $log = new MY_Log();

        /* Act */
        $log->write_log('error', 'new line');

        /* Assert: the line is first, and both entries are still there in their order */
        $contents = $this->logContents();
        self::assertStringStartsWith(self::GUARD, $contents);
        self::assertStringContainsString('kept line', $contents);
        self::assertLessThan(mb_strpos($contents, 'new line'), mb_strpos($contents, 'kept line'));
    }

    #[Test]
    public function it_keeps_a_large_log_byte_for_byte_behind_the_direct_access_line(): void
    {
        /* Arrange: about 2 MB of earlier lines, far more than one copy chunk */
        $earlier = str_repeat("ERROR - 2026-01-01 00:00:00 --> earlier line with some text in it\n", 32000);
        file_put_contents($this->logFile(), $earlier);
        $log = new MY_Log();

        /* Act */
        $log->write_log('error', 'latest line');

        /* Assert: nothing lost or reordered, and no working copy left in the log folder */
        $contents = $this->logContents();
        self::assertStringStartsWith(self::GUARD . $earlier, $contents);
        self::assertStringContainsString('latest line', mb_substr($contents, mb_strlen(self::GUARD . $earlier)));
        self::assertSame([$this->logFile()], glob($this->dir . DIRECTORY_SEPARATOR . '*'));
    }

    #[Test]
    public function it_does_not_repeat_the_direct_access_line(): void
    {
        /* Arrange */
        $log = new MY_Log();

        /* Act */
        $log->write_log('error', 'one');
        $log->write_log('error', 'two');
        $log->write_log('error', 'three');

        /* Assert */
        self::assertSame(1, mb_substr_count($this->logContents(), self::GUARD));
        self::assertSame(3, mb_substr_count($this->logContents(), 'ERROR - '));
    }

    #[Test]
    public function it_logs_php_tags_as_text(): void
    {
        /* Arrange */
        $log = new MY_Log();

        /* Act */
        $log->write_log('error', 'User-Agent: <?php system(array_pop($_GET));?> and <?= 1 ?>');

        /* Assert: the only PHP tag in the file is the direct access line */
        $contents = $this->logContents();
        self::assertSame(1, mb_substr_count($contents, '<?'));
        self::assertSame(1, mb_substr_count($contents, '?>'));
        self::assertStringContainsString('User-Agent: &lt;?php system(array_pop($_GET));?&gt; and &lt;?= 1 ?&gt;', $contents);
    }

    /** @return array<string, array{string}> */
    public static function logFilesWithoutTheDirectAccessLine(): array
    {
        return [
            'emptied in place'          => [''],
            'created by something else' => ["ERROR - 2026-01-01 00:00:00 --> older line\n"],
        ];
    }

    #[Test]
    #[DataProvider('logFilesWithoutTheDirectAccessLine')]
    public function it_runs_no_logged_php_when_the_log_file_is_run_directly(string $existingContents): void
    {
        /* Arrange: a log file without the line, then a request whose logged text is PHP */
        file_put_contents($this->logFile(), $existingContents);
        $log = new MY_Log();
        $log->write_log('error', 'User-Agent: <?php echo "LOGGED-CODE-RAN"; ?>');

        /* Act: what the PHP handler of a web server does with the file */
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->logFile()) . ' 2>&1');

        /* Assert: the entry is in the file (positive control), and running the file stops at the first line */
        self::assertStringContainsString('LOGGED-CODE-RAN', $this->logContents());
        self::assertSame('No direct script access allowed', $output);
    }

    #[Test]
    public function it_writes_nothing_to_a_log_file_it_could_not_give_the_direct_access_line(): void
    {
        /* Arrange: a log file without the line, and a repair that fails (full disk, read-only folder) */
        $existing = "ERROR - 2026-01-01 00:00:00 --> older line\n";
        file_put_contents($this->logFile(), $existing);
        $log = new class () extends MY_Log {
            protected function prepend_direct_access_guard($handle): bool
            {
                return false;
            }
        };

        /* Act */
        $written = $log->write_log('error', 'User-Agent: anything');

        /* Assert: the entry is refused and the unguarded file does not grow */
        self::assertFalse($written);
        self::assertSame($existing, $this->logContents());
    }

    #[Test]
    public function it_still_writes_to_a_log_file_that_has_the_direct_access_line_when_a_repair_would_fail(): void
    {
        /* Arrange: positive control for the test above, the file is in order so no repair is attempted */
        $log = new class () extends MY_Log {
            protected function prepend_direct_access_guard($handle): bool
            {
                return false;
            }
        };
        $log->write_log('error', 'first entry');

        /* Act */
        $written = $log->write_log('error', 'second entry');

        /* Assert */
        self::assertTrue($written);
        self::assertStringStartsWith(self::GUARD, $this->logContents());
        self::assertStringContainsString('second entry', $this->logContents());
    }

    #[Test]
    public function it_writes_nothing_that_is_logged_while_the_log_file_is_being_repaired(): void
    {
        /* Arrange: a PHP notice raised during the repair reaches the logger while it holds the file lock */
        $log = new MY_Log();
        $log->write_log('error', 'before');
        $before    = $this->logContents();
        $repairing = new \ReflectionProperty(MY_Log::class, 'repairing');
        $repairing->setValue($log, true);

        /* Act */
        $written = $log->write_log('error', 'raised during the repair');

        /* Assert: the nested entry is refused instead of waiting on the lock, and logging works again afterwards */
        self::assertFalse($written);
        self::assertSame($before, $this->logContents());
        $repairing->setValue($log, false);
        self::assertTrue($log->write_log('error', 'after'));
        self::assertStringContainsString('after', $this->logContents());
    }

    #[Test]
    public function it_leaves_the_file_alone_for_an_entry_below_the_threshold(): void
    {
        /* Arrange: threshold 1 writes errors and warnings only */
        file_put_contents($this->logFile(), '');
        $log = new MY_Log();

        /* Act */
        $written = $log->write_log('debug', 'not written');

        /* Assert */
        self::assertFalse($written);
        self::assertSame('', $this->logContents());
    }

    #[Test]
    public function it_writes_a_warning_at_the_production_threshold(): void
    {
        /* Arrange */
        $log = new MY_Log();

        /* Act */
        $written = $log->write_log('warning', 'rate limit reached');

        /* Assert */
        self::assertTrue($written);
        self::assertStringContainsString('WARNING - ', $this->logContents());
        self::assertStringContainsString('rate limit reached', $this->logContents());
    }

    #[Test]
    public function it_adds_no_php_line_to_a_log_file_that_is_not_a_php_file(): void
    {
        /* Arrange: a deployment that logs to .log files */
        get_config(['log_file_extension' => 'log']);
        $file = $this->dir . DIRECTORY_SEPARATOR . 'log-' . date('Y-m-d') . '.log';
        file_put_contents($file, '');
        $log = new MY_Log();

        /* Act */
        $log->write_log('error', 'plain entry');

        /* Assert */
        $contents = (string) file_get_contents($file);
        self::assertStringNotContainsString('<?php', $contents);
        self::assertStringContainsString('plain entry', $contents);
    }

    private function logFile(): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . 'log-' . date('Y-m-d') . '.php';
    }

    private function logContents(): string
    {
        return (string) file_get_contents($this->logFile());
    }
}
