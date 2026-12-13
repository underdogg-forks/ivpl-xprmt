<?php

namespace Tests\Unit\Core\Libraries;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\If_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Sumex;
use Tests\Support\FakeCiSettings;

/**
 * GHSA-65qw-2ppj-gjvm / GHSA-583r-4pw9-6rc9: Sumex wrote the invoice XML (patient and billing data) to
 * storage/temp/<invoice>_<number>.xml, a name derived only from the invoice number, readable by anyone who could reach
 * the directory. The name now carries random bytes and the file is owner-only. The previous tests only searched the
 * source text for STORAGE_TEMP_FOLDER, so they proved nothing about the file that is actually created.
 *
 * The owner-only mode is enforced twice: the file is created under umask(0177), and chmod(0600) must succeed before
 * the path is handed out. Either alone leaves a 0600 file behind, so no test of the finished file can tell when one
 * is missing. The umask closes the window between the write and the chmod; the chmod covers a file system that
 * ignores the umask. Both are therefore pinned on the syntax tree of writeTempXml().
 */
final class SumexTest extends TestCase
{
    private mixed $ciBackup = null;

    /** @var list<string> */
    private array $created = [];

    protected function setUp(): void
    {
        require_once APPPATH . 'helpers/invoice_helper.php';
        require_once APPPATH . 'libraries/Sumex.php';

        $this->ciBackup            = $GLOBALS['unitCiInstance'] ?? null;
        $settings                  = new FakeCiSettings();
        $settings->_data           = ['sumex_sliptype' => '0', 'currency_code' => 'CHF', 'sumex_role' => '1', 'sumex_place' => '0', 'sumex_canton' => '24'];
        $GLOBALS['unitCiInstance'] = (object) [
            'mdl_settings' => $settings,
            'load'         => new class () {
                public function helper(mixed $h): void {}
            },
        ];
    }

    protected function tearDown(): void
    {
        foreach ($this->created as $file) {
            @unlink($file);
        }
        $GLOBALS['unitCiInstance'] = $this->ciBackup;
    }

    #[Test]
    public function it_writes_the_xml_under_a_random_name_inside_the_storage_temp_folder(): void
    {
        /* Act */
        $first  = $this->write('Invoice_INV-7');
        $second = $this->write('Invoice_INV-7');

        /* Assert: inside the folder, readable XML, and the two names differ although the invoice is the same */
        self::assertStringStartsWith(STORAGE_TEMP_FOLDER, $first);
        self::assertMatchesRegularExpression('/Invoice_INV-7_[0-9a-f]{16}\.xml$/', $first);
        self::assertNotSame($first, $second, 'The file name must not be derivable from the invoice number alone.');
        self::assertStringContainsString('<invoice:request', (string) file_get_contents($first));
    }

    #[Test]
    public function it_makes_the_temporary_xml_readable_only_by_its_owner(): void
    {
        /* Act */
        $path = $this->write('Invoice_INV-7');

        /* Assert */
        self::assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
    }

    #[Test]
    public function it_creates_the_file_owner_only_even_when_the_process_umask_is_open(): void
    {
        /* Arrange: a permissive umask would make a plain create world-readable */
        $previous = umask(0);

        try {
            /* Act */
            $path = $this->write('Invoice_INV-7');
        } finally {
            umask($previous);
        }

        /* Assert */
        self::assertIsString($path);
        self::assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
    }

    #[Test]
    public function it_reports_failure_and_leaves_no_file_when_the_temp_folder_is_not_writable(): void
    {
        /* Arrange */
        if ( ! is_dir(STORAGE_TEMP_FOLDER)) {
            mkdir(STORAGE_TEMP_FOLDER, 0755, true);
        }
        $before = scandir(STORAGE_TEMP_FOLDER);
        $mode   = fileperms(STORAGE_TEMP_FOLDER) & 0777;
        chmod(STORAGE_TEMP_FOLDER, 0500);

        if (is_writable(STORAGE_TEMP_FOLDER)) {
            chmod(STORAGE_TEMP_FOLDER, $mode);
            self::markTestSkipped('The process can write to a 0500 directory (running as root); the failure path cannot be exercised.');
        }

        try {
            /* Act */
            $path = $this->write('Invoice_INV-7');
        } finally {
            chmod(STORAGE_TEMP_FOLDER, $mode);
        }

        /* Assert: no path is handed out for a file that does not exist, and nothing was left behind */
        self::assertNull($path);
        self::assertSame($before, scandir(STORAGE_TEMP_FOLDER));
    }

    #[Test]
    public function it_creates_the_temporary_xml_under_an_umask_that_masks_every_group_and_other_bit(): void
    {
        /* Arrange */
        $finder = new NodeFinder();
        $method = $this->writeTempXmlMethod();
        $write  = $this->firstCall($method, 'file_put_contents');

        /* Act */
        $umasks = $finder->find($method, fn (Node $n): bool => $n instanceof FuncCall
            && $this->isCallTo($n, 'umask')
            && isset($n->args[0])
            && $n->args[0]->value instanceof Int_
            && ($n->args[0]->value->value & 0077) === 0077
            && $n->getStartFilePos() < $write->getStartFilePos());

        /* Assert */
        self::assertNotEmpty($umasks, 'writeTempXml() must create the file under an umask that masks all group and other bits.');
    }

    #[Test]
    public function it_hands_out_the_temporary_xml_only_after_chmod_0600_succeeded(): void
    {
        /* Arrange */
        $finder = new NodeFinder();
        $method = $this->writeTempXmlMethod();

        /* Act: a chmod($path, 0600) whose result decides an if() that refuses the path */
        $guards = $finder->find($method, fn (Node $n): bool => $n instanceof If_
            && $finder->findFirst($n->cond, fn (Node $c): bool => $c instanceof FuncCall
                && $this->isCallTo($c, 'chmod')
                && isset($c->args[1])
                && $c->args[1]->value instanceof Int_
                && $c->args[1]->value->value === 0600) !== null
            && $finder->findFirst($n->stmts, static fn (Node $s): bool => $s instanceof Node\Stmt\Return_
                && $s->expr instanceof Node\Expr\ConstFetch
                && $s->expr->name->toLowerString() === 'null') !== null);

        /* Assert */
        self::assertNotEmpty($guards, 'writeTempXml() must return null unless chmod($path, 0600) succeeded.');
    }

    private function writeTempXmlMethod(): ClassMethod
    {
        $code   = (string) file_get_contents(APPPATH . 'libraries/Sumex.php');
        $ast    = (new ParserFactory())->createForHostVersion()->parse($code) ?? [];
        $method = (new NodeFinder())->findFirst($ast, static fn (Node $n): bool => $n instanceof ClassMethod && $n->name->toString() === 'writeTempXml');
        self::assertInstanceOf(ClassMethod::class, $method, 'Sumex::writeTempXml() not found.');

        return $method;
    }

    private function firstCall(ClassMethod $method, string $function): FuncCall
    {
        $call = (new NodeFinder())->findFirst($method, fn (Node $n): bool => $n instanceof FuncCall && $this->isCallTo($n, $function));
        self::assertInstanceOf(FuncCall::class, $call, "writeTempXml() no longer calls {$function}().");

        return $call;
    }

    private function isCallTo(FuncCall $call, string $function): bool
    {
        return $call->name instanceof Node\Name && $call->name->toLowerString() === $function;
    }

    private function write(string $filename): ?string
    {
        if ( ! is_dir(STORAGE_TEMP_FOLDER)) {
            mkdir(STORAGE_TEMP_FOLDER, 0755, true);
        }

        $invoice = (object) [
            'invoice_id'            => 7, 'invoice_number' => 'INV-7', 'invoice_total' => '150.00', 'invoice_date_modified' => '2026-03-02 10:00:00',
            'client_id'             => 3, 'client_name' => 'Anna', 'client_surname' => 'Muster', 'client_birthdate' => '1980-05-06', 'client_gender' => '1',
            'client_address_1'      => 'Hauptstrasse 1', 'client_zip' => '8000', 'client_city' => 'Zurich', 'client_phone' => '',
            'client_avs'            => '7561234567890', 'client_insurednumber' => '999', 'user_company' => 'Praxis AG', 'user_address_1' => 'Via Cantonale 5',
            'user_zip'              => '6900', 'user_city' => 'Lugano', 'user_phone' => '091', 'user_gln' => '7601000000001', 'user_rcc' => 'C000002',
            'user_subscribernumber' => '01-123456-7', 'sumex_casedate' => '2026-02-01', 'sumex_casenumber' => '42',
            'sumex_treatmentstart'  => '2026-02-01', 'sumex_treatmentend' => '2026-02-10', 'sumex_reason' => 0, 'sumex_diagnosis' => 'Flu', 'sumex_observations' => '',
        ];
        $item = (object) ['item_name' => 'Consult', 'product_sku' => '120', 'item_quantity' => '1.00', 'item_price' => '50.00', 'item_total' => '50.00', 'item_date' => '2026-02-03'];

        $sumex  = new Sumex(['invoice' => $invoice, 'items' => [$item], 'options' => []]);
        $method = new ReflectionMethod(Sumex::class, 'writeTempXml');
        $method->setAccessible(true);
        $path = $method->invoke($sumex, $filename);
        if (is_string($path)) {
            $this->created[] = $path;
        }

        return $path;
    }
}
