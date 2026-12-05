<?php

namespace Tests\Unit\Core\Integrations;

use FrenchEReportingValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FrenchEReportingValidator checks an F10 e-reporting file against the bundled DGFiP v3.2 schema and answers with a
 * list of readable problems, an empty list meaning the file is valid.
 */
#[Group('unit')]
final class FrenchEReportingValidatorTest extends TestCase
{
    /** @var string[] */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    #[Test]
    public function it_accepts_a_report_that_conforms_to_the_schema(): void
    {
        /* Arrange */
        $path = $this->writeFile(<<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Report>
  <ReportDocument>
    <Id>REPORT-1</Id>
    <IssueDateTime><DateTimeString>20261203</DateTimeString></IssueDateTime>
    <TypeCode>IN</TypeCode>
    <Sender><Id schemeId="0009">123456789</Id><Name>Sender</Name><RoleCode>WK</RoleCode></Sender>
    <Issuer><Id schemeId="0002">123456789</Id><Name>Issuer</Name><RoleCode>SE</RoleCode></Issuer>
  </ReportDocument>
</Report>
XML);

        /* Act */
        $problems = (new FrenchEReportingValidator())->validate($path);

        /* Assert */
        self::assertSame([], $problems);
    }

    #[Test]
    #[DataProvider('filesThatAreMissingOrEmpty')]
    public function it_reports_a_file_that_is_missing_or_empty(?string $content): void
    {
        /* Arrange */
        $path = $content === null ? sys_get_temp_dir() . '/does-not-exist-' . bin2hex(random_bytes(4)) . '.xml' : $this->writeFile($content);

        /* Act */
        $problems = (new FrenchEReportingValidator())->validate($path);

        /* Assert */
        self::assertSame(['French e-reporting document is missing or empty.'], $problems);
    }

    #[Test]
    #[DataProvider('documentsThatAreNotAnEReportingReport')]
    public function it_rejects_a_document_that_is_not_an_f10_report(string $content): void
    {
        /* Arrange */
        $path = $this->writeFile($content);

        /* Act */
        $problems = (new FrenchEReportingValidator())->validate($path);

        /* Assert */
        self::assertSame(['Document is not a French F10 e-reporting XML report.'], $problems);
    }

    #[Test]
    public function it_lists_where_a_report_departs_from_the_schema(): void
    {
        /* Arrange: a Report root whose ReportDocument lacks every required child */
        $path = $this->writeFile("<Report>\n<ReportDocument><Id>1</Id></ReportDocument>\n</Report>");

        /* Act */
        $problems = (new FrenchEReportingValidator())->validate($path);

        /* Assert */
        self::assertNotEmpty($problems);
        foreach ($problems as $problem) {
            self::assertStringStartsWith('DGFiP e-reporting v3.2 XSD at line ', $problem);
        }
        self::assertStringContainsString('ReportDocument', $problems[0]);
        self::assertSame(array_values(array_unique($problems)), $problems, 'The same message must not be listed twice.');
    }

    #[Test]
    public function it_gives_the_same_answer_for_the_same_file_when_asked_twice(): void
    {
        /* Arrange: libxml keeps its own error buffer, which the validator must leave clean */
        $path      = $this->writeFile('<Report><ReportDocument><Id>1</Id></ReportDocument></Report>');
        $validator = new FrenchEReportingValidator();

        /* Act */
        $first  = $validator->validate($path);
        $second = $validator->validate($path);

        /* Assert */
        self::assertSame($first, $second);
    }

    #[Test]
    #[DataProvider('settingsOfTheCaller')]
    public function it_leaves_the_libxml_error_buffer_and_the_setting_of_the_caller_as_it_found_them(bool $callerSetting): void
    {
        /* Arrange: libxml keeps its errors and its internal-errors switch globally, so the validator must hand both back */
        $path     = $this->writeFile('<Report><ReportDocument><Id>1</Id></ReportDocument></Report>');
        $previous = libxml_use_internal_errors($callerSetting);
        libxml_clear_errors();

        /* Act */
        try {
            (new FrenchEReportingValidator())->validate($path);
            $bufferAfter  = libxml_get_errors();
            $settingAfter = libxml_use_internal_errors();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        /* Assert */
        self::assertSame([], $bufferAfter, 'The schema errors must not be left in the global libxml buffer.');
        self::assertSame($callerSetting, $settingAfter, 'The switch of the caller must be restored.');
    }

    public static function settingsOfTheCaller(): array
    {
        return ['internal errors on' => [true], 'internal errors off' => [false]];
    }

    public static function filesThatAreMissingOrEmpty(): array
    {
        return ['no such file' => [null], 'zero bytes' => ['']];
    }

    public static function documentsThatAreNotAnEReportingReport(): array
    {
        return [
            'another root element' => ['<Invoice><Id>1</Id></Invoice>'],
            'plain text'           => ['this is not xml'],
            'truncated xml'        => ['<Report><ReportDocument>'],
        ];
    }

    private function writeFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ereport');
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    }
}
