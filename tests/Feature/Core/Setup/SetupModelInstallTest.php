<?php

namespace Tests\Feature\Core\Setup;

use Mdl_Setup;
use mysqli;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Concerns\UsesCodeIgniterModels;

/**
 * Mdl_setup against a throwaway schema: the real 000_1.0.0.sql install, every
 * later migration in order, the default data and default settings. A scratch
 * database keeps the shared invoiceplane_test schema untouched.
 */
#[Group('setup')]
final class SetupModelInstallTest extends TestCase
{
    use UsesCodeIgniterModels;

    private const SCRATCH = 'invoiceplane_setup_scratch';

    /** MySQL 8's default sql_mode as the setup wizard leaves it: CodeIgniter's 'stricton' => false strips only the STRICT_* modes. */
    private const WIZARD_SQL_MODE = 'ONLY_FULL_GROUP_BY,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

    private ?object $db = null;

    private ?object $session = null;

    protected function setUp(): void
    {
        require_once BASEPATH . 'core/Common.php';
        require_once BASEPATH . 'database/DB.php';
        require_once BASEPATH . 'core/Model.php';
        require_once BASEPATH . 'helpers/directory_helper.php';
        require_once APPPATH . 'helpers/sql_helper.php';
        require_once APPPATH . 'helpers/ip_security_helper.php';
        require_once APPPATH . 'modules/setup/models/Mdl_setup.php';

        $admin = new mysqli(env('DB_HOSTNAME'), env('DB_USERNAME'), env('DB_PASSWORD'), '', (int) env('DB_PORT', 3306));
        $admin->query('DROP DATABASE IF EXISTS `' . self::SCRATCH . '`');
        self::assertTrue($admin->query('CREATE DATABASE `' . self::SCRATCH . '` CHARACTER SET utf8mb4'), 'The DB user must be allowed to CREATE DATABASE: ' . $admin->error);
        $admin->close();

        $this->session = new class () {
            /** @var array<string, mixed> */
            public array $data = ['ip_lang' => 'english'];

            public function userdata(string $key): mixed
            {
                return $this->data[$key] ?? null;
            }

            public function set_userdata(string $key, mixed $value): void
            {
                $this->data[$key] = $value;
            }
        };

        $ci          = $this->bootCodeIgniter();
        $this->db    = $ci->db;
        $ci->session = $this->session;
    }

    protected function tearDown(): void
    {
        $this->tearDownCodeIgniter();
        $admin = new mysqli(env('DB_HOSTNAME'), env('DB_USERNAME'), env('DB_PASSWORD'), '', (int) env('DB_PORT', 3306));
        $admin->query('DROP DATABASE IF EXISTS `' . self::SCRATCH . '`');
        $admin->close();
    }

    #[Test]
    public function it_installs_the_base_schema_with_default_groups_and_payment_methods(): void
    {
        $model = new Mdl_Setup();

        self::assertTrue($model->install_tables(), implode('; ', $model->errors));

        self::assertSame([], $model->errors);
        self::assertSame(
            ['Invoice Default', 'Quote Default'],
            array_column($this->db->order_by('invoice_group_id')->get('ip_invoice_groups')->result_array(), 'invoice_group_name')
        );
        self::assertSame(
            ['Cash', 'Credit Card'],
            array_column($this->db->order_by('payment_method_id')->get('ip_payment_methods')->result_array(), 'payment_method_name')
        );
        self::assertSame(1, $this->db->where('version_file', '000_1.0.0.sql')->count_all_results('ip_versions'));
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('unmerged-fix')]
    public function it_seeds_default_settings_without_overwriting_existing_ones(): void
    {
        $model = new Mdl_Setup();
        $model->install_tables();
        $this->db->where('setting_key', 'currency_code')->update('ip_settings', ['setting_value' => 'EUR']);

        $model->upgrade_tables();

        self::assertSame(1, $this->db->where('setting_key', 'currency_code')->count_all_results('ip_settings'), 'A re-run must not duplicate a setting.');
        self::assertSame('EUR', $this->setting('currency_code'), 'An operator-chosen value must survive a re-run.');
        self::assertSame('english', $this->setting('default_language'));
        self::assertSame('0', $this->setting('invoice_reminders_enabled'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $this->setting('cron_key'));
    }

    #[Test]
    public function it_applies_every_migration_file_exactly_once_in_order(): void
    {
        $model = new Mdl_Setup();
        $model->install_tables();

        self::assertTrue($model->upgrade_tables(), implode('; ', $model->errors));

        $files = array_values(array_filter(scandir(APPPATH . 'modules/setup/sql'), static fn ($f) => str_ends_with($f, '.sql')));
        sort($files);
        $applied = array_column($this->db->order_by('version_id')->get('ip_versions')->result_array(), 'version_file');
        self::assertSame($files, $applied);

        $before        = $this->db->count_all('ip_versions');
        $model->errors = [];
        self::assertTrue($model->upgrade_tables(), implode('; ', $model->errors));
        self::assertSame($before, $this->db->count_all('ip_versions'), 'A second run must not re-apply anything.');
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('unmerged-fix')]
    public function it_converts_every_table_to_innodb(): void
    {
        $model = new Mdl_Setup();
        $model->install_tables();
        $model->upgrade_tables();

        $myisam = $this->db->query(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'MyISAM'"
        )->result_array();

        self::assertSame([], $myisam);
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\Group('unmerged-fix')]
    public function it_converts_a_leftover_myisam_table_when_the_hook_runs_again(): void
    {
        $model = new Mdl_Setup();
        $model->install_tables();
        $model->upgrade_tables();
        $this->db->query('CREATE TABLE ip_legacy_probe (id INT) ENGINE=MyISAM');
        self::assertTrue($model->upgrade_046_innodb_conversion());

        $engine = $this->db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ip_legacy_probe'")->row()->ENGINE;
        self::assertSame('InnoDB', $engine);
    }

    #[Test]
    public function it_records_an_error_when_a_migration_file_cannot_be_read(): void
    {
        $model = new Mdl_Setup();

        $this->invoke($model, 'execute_contents', [false, '999_missing.sql']);

        self::assertCount(1, $model->errors);
        self::assertStringContainsString("'999_missing.sql'", $model->errors[0]);
        self::assertStringContainsString('boolean', $model->errors[0]);
    }

    #[Test]
    public function it_records_the_database_error_of_a_failing_statement_and_carries_on(): void
    {
        $model = new Mdl_Setup();

        $this->invoke($model, 'execute_contents', ["SELECT * FROM ip_does_not_exist;\nCREATE TABLE ip_after (id INT);", 'bad.sql']);

        self::assertCount(1, $model->errors);
        self::assertStringContainsString('ip_does_not_exist', $model->errors[0]);
        self::assertSame(1, $this->db->query("SELECT COUNT(*) c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ip_after'")->row()->c + 0);
    }

    #[Test]
    public function it_stores_the_error_count_with_the_version_row(): void
    {
        $model = new Mdl_Setup();
        $model->install_tables();
        $model->errors = ['x', 'y'];

        $this->invoke($model, 'save_version', ['zzz_test.sql']);

        self::assertSame(2, (int) $this->db->where('version_file', 'zzz_test.sql')->get('ip_versions')->row()->version_sql_errors);
    }

    #[Test]
    public function it_applies_the_sql_without_the_zero_date_modes_and_restores_the_session_mode(): void
    {
        /* Arrange */
        $model = new Mdl_Setup();
        $this->setSessionSqlMode(self::WIZARD_SQL_MODE);

        /* Act */
        $this->invoke($model, 'execute_contents', ['CREATE TABLE ip_mode_probe AS SELECT @@SESSION.sql_mode AS sql_mode;', 'probe.sql']);

        /* Assert */
        self::assertSame([], $model->errors);
        $during = $this->modeSet((string) $this->db->query('SELECT sql_mode FROM ip_mode_probe')->row()->sql_mode);
        self::assertSame(
            ['ERROR_FOR_DIVISION_BY_ZERO', 'NO_ENGINE_SUBSTITUTION', 'ONLY_FULL_GROUP_BY'],
            $during,
            'The SQL runs without NO_ZERO_DATE and NO_ZERO_IN_DATE and keeps every other mode.'
        );
        self::assertSame($this->modeSet(self::WIZARD_SQL_MODE), $this->sessionSqlMode(), 'The session mode is back as it was.');
    }

    #[Test]
    public function it_restores_the_session_mode_when_a_statement_fails(): void
    {
        /* Arrange */
        $model = new Mdl_Setup();
        $this->setSessionSqlMode(self::WIZARD_SQL_MODE);

        /* Act */
        $this->invoke($model, 'execute_contents', ["SELECT * FROM ip_does_not_exist;\nCREATE TABLE ip_mode_probe AS SELECT @@SESSION.sql_mode AS sql_mode;", 'bad.sql']);

        /* Assert */
        self::assertCount(1, $model->errors);
        self::assertStringContainsString('ip_does_not_exist', $model->errors[0]);
        $during = $this->modeSet((string) $this->db->query('SELECT sql_mode FROM ip_mode_probe')->row()->sql_mode);
        self::assertNotContains('NO_ZERO_DATE', $during, 'The statements after the failing one still run relaxed.');
        self::assertSame($this->modeSet(self::WIZARD_SQL_MODE), $this->sessionSqlMode());
    }

    #[Test]
    public function it_leaves_a_session_mode_without_the_zero_date_modes_as_it_is(): void
    {
        /* Arrange */
        $model = new Mdl_Setup();
        $mode  = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION';
        $this->setSessionSqlMode($mode);

        /* Act */
        $this->invoke($model, 'execute_contents', ['CREATE TABLE ip_mode_probe AS SELECT @@SESSION.sql_mode AS sql_mode;', 'probe.sql']);

        /* Assert */
        self::assertSame([], $model->errors);
        $during = $this->modeSet((string) $this->db->query('SELECT sql_mode FROM ip_mode_probe')->row()->sql_mode);
        self::assertSame($this->modeSet($mode), $during);
        self::assertSame($this->modeSet($mode), $this->sessionSqlMode());
    }

    #[Test]
    public function it_installs_and_upgrades_without_errors_under_the_mysql_8_default_mode(): void
    {
        /* Arrange */
        $model = new Mdl_Setup();
        $this->setSessionSqlMode(self::WIZARD_SQL_MODE);

        /* Act */
        $installed = $model->install_tables();
        $upgraded  = $model->upgrade_tables();

        /* Assert */
        self::assertTrue($installed, implode('; ', $model->errors));
        self::assertTrue($upgraded, implode('; ', $model->errors));
        self::assertSame([], $model->errors, 'No migration, 043_1.7.2.sql included, reports an SQL error.');
        self::assertSame(0, (int) $this->db->query('SELECT SUM(version_sql_errors) AS errors FROM ip_versions')->row()->errors);
        self::assertSame($this->modeSet(self::WIZARD_SQL_MODE), $this->sessionSqlMode());
    }

    #[Test]
    public function it_runs_the_released_043_migration_on_a_zero_birthdate_without_errors_and_clears_it(): void
    {
        /* Arrange */
        $model = new Mdl_Setup();
        $model->install_tables();
        $model->upgrade_tables();
        $this->setSessionSqlMode('');
        $this->db->query("INSERT INTO ip_clients (client_name, client_date_created, client_date_modified, client_birthdate) VALUES ('Zero', NOW(), NOW(), '0000-00-00')");
        $this->setSessionSqlMode(self::WIZARD_SQL_MODE);
        $model->errors = [];

        // upgrade_tables() has applied the whole file already, so only its birthdate cleanup is replayed:
        // the schema changes in the same file cannot run twice.
        $cleanup = array_values(array_filter(
            split_sql_statements((string) file_get_contents(APPPATH . 'modules/setup/sql/043_1.7.2.sql')),
            static fn (string $statement): bool => str_contains($statement, "`client_birthdate` = '0000-00-00'")
        ));
        self::assertCount(1, $cleanup, 'The released 043_1.7.2.sql still holds the zero-date comparison.');

        /* Act */
        $this->invoke($model, 'execute_contents', [$cleanup[0] . ';', '043_1.7.2.sql']);

        /* Assert */
        self::assertSame([], $model->errors, 'The cleanup statement of the released 043_1.7.2.sql runs without an SQL error.');
        $row = $this->db->query("SELECT client_birthdate FROM ip_clients WHERE client_name = 'Zero'")->row();
        self::assertNotNull($row);
        self::assertNull($row->client_birthdate, 'The old zero date is NULL afterwards.');
        self::assertSame($this->modeSet(self::WIZARD_SQL_MODE), $this->sessionSqlMode());
    }

    protected function ciDatabaseName(): string
    {
        return self::SCRATCH;
    }

    /** @param array<int, mixed> $args */
    private function invoke(object $obj, string $method, array $args): mixed
    {
        $m = new ReflectionMethod($obj, $method);

        return $m->invoke($obj, ...$args);
    }

    private function setSessionSqlMode(string $mode): void
    {
        $this->db->query('SET SESSION sql_mode = ' . $this->db->escape($mode));
    }

    /** @return list<string> */
    private function sessionSqlMode(): array
    {
        return $this->modeSet((string) $this->db->query('SELECT @@SESSION.sql_mode AS sql_mode')->row()->sql_mode);
    }

    /** @return list<string> */
    private function modeSet(string $modes): array
    {
        $set = array_values(array_filter(explode(',', $modes), static fn (string $mode): bool => $mode !== ''));
        sort($set);

        return $set;
    }

    private function setting(string $key): string
    {
        $row = $this->db->where('setting_key', $key)->get('ip_settings')->row();
        self::assertNotNull($row, "Setting {$key} missing.");

        return (string) $row->setting_value;
    }
}
