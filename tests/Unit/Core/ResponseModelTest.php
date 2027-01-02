<?php

namespace Tests\Unit\Core;

use PHPUnit\Framework\Attributes\Test;
use Response_Model;
use stdClass;
use Tests\AbstractTestCase;
use Tests\Concerns\UsesCodeIgniterModels;

/**
 * Response_Model, through Mdl_Units. delete() tells the user the record is gone, so it may only say so when the
 * database really removed it. With db_debug off (production) CodeIgniter's delete() returns false for a query the
 * database rejects instead of stopping the request.
 */
final class ResponseModelTest extends AbstractTestCase
{
    use UsesCodeIgniterModels;

    protected function tearDown(): void
    {
        $this->tearDownCodeIgniter();
        parent::tearDown();
    }

    #[Test]
    public function it_reports_success_and_removes_the_row_when_the_delete_works(): void
    {
        /* Arrange */
        $unitId            = $this->databaseInsert('ip_units', ['unit_name' => 'Delete probe', 'unit_name_plrl' => 'Delete probes']);
        [$model, $session] = $this->unitsModel();

        /* Act */
        $model->delete($unitId);

        /* Assert */
        $this->assertDatabaseMissing('ip_units', ['unit_id' => $unitId]);
        self::assertSame(['alert_success' => 'record_successfully_deleted'], $session->flash);
    }

    #[Test]
    public function it_does_not_report_success_when_the_database_rejects_the_delete(): void
    {
        /* Arrange: production setting (db_debug off) and a delete the database rejects (unknown table) */
        $unitId            = $this->databaseInsert('ip_units', ['unit_name' => 'Survivor', 'unit_name_plrl' => 'Survivors']);
        [$model, $session] = $this->unitsModel();
        $model->table      = 'ip_no_such_table';

        /* Act */
        $model->delete($unitId);

        /* Assert: no success message for a record that is still there */
        $this->assertDatabaseHas('ip_units', ['unit_id' => $unitId]);
        self::assertSame([], $session->flash);
    }

    /** @return array{0: Response_Model, 1: stdClass} */
    private function unitsModel(): array
    {
        $ci               = $this->bootCodeIgniter();
        $ci->db->db_debug = false;
        $ci->lang         = new class () {
            public function line(string $key): string
            {
                return $key;
            }
        };
        $session = new class () {
            /** @var array<string, string> */
            public array $flash = [];

            public function set_flashdata(string $key, mixed $value): void
            {
                $this->flash[$key] = (string) $value;
            }
        };
        $ci->session = $session;
        $ci->load->helper('trans');
        $ci->load->model('units/mdl_units');

        return [$ci->mdl_units, $session];
    }
}
