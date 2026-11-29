<?php

/**
 * Runs Mdl_Setup's SQL runner in a process where ENABLE_DEBUG is on (IP_DEBUG === true), which the
 * PHPUnit process itself cannot be: the constant is fixed once the test bootstrap has run.
 *
 * It applies a file whose first statement fails and whose second creates a table, then prints one
 * JSON object: the collected errors, whether the second statement ran, and db_debug afterwards.
 * Before the fix the failing statement ended the process inside CodeIgniter's error page, so no JSON
 * was printed at all.
 *
 * Connection details come from the PROBE_DB_* environment variables; the database must exist.
 */
define('IP_DEBUG', true);

require_once dirname(__DIR__) . '/bootstrap.php';

require_once BASEPATH . 'core/Common.php';
require_once BASEPATH . 'database/DB.php';
require_once BASEPATH . 'core/Model.php';
require_once APPPATH . 'helpers/sql_helper.php';
require_once APPPATH . 'modules/setup/models/Mdl_setup.php';

$ci     = new stdClass();
$ci->db = DB([
    'dsn'      => '', 'hostname' => getenv('PROBE_DB_HOSTNAME'), 'port' => (int) getenv('PROBE_DB_PORT'), 'username' => getenv('PROBE_DB_USERNAME'),
    'password' => getenv('PROBE_DB_PASSWORD'), 'database' => getenv('PROBE_DB_DATABASE'), 'dbdriver' => 'mysqli', 'dbprefix' => '', 'pconnect' => false,
    'db_debug' => true, 'cache_on' => false, 'cachedir' => '', 'char_set' => 'utf8mb4', 'dbcollat' => 'utf8mb4_general_ci', 'swap_pre' => '',
    'encrypt'  => false, 'compress' => false, 'stricton' => false, 'failover' => [], 'save_queries' => false,
]);
$ci->load = new class () {
    public function helper(string|array $helpers): void
    {
        foreach ((array) $helpers as $helper) {
            require_once APPPATH . 'helpers/' . $helper . '_helper.php';
        }
    }
};
$GLOBALS['unitCiInstance'] = $ci;

$setup  = new Mdl_Setup();
$runner = new ReflectionMethod($setup, 'execute_contents');
$runner->invoke($setup, "SELECT * FROM ip_does_not_exist;\nCREATE TABLE ip_after_debug (id INT);", 'probe.sql');

$debugAfter = $ci->db->db_debug;

$ci->db->db_debug = false;

$created = $ci->db->query("SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ip_after_debug'")->row();

echo json_encode([
    'ip_debug'       => IP_DEBUG,
    'errors'         => $setup->errors,
    'second_ran'     => (int) $created->c === 1,
    'db_debug_after' => $debugAfter,
]);
