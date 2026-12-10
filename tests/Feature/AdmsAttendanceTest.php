<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Services\AdmsAttendance;
use App\Services\EmployeeAttendanceReport;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdmsAttendanceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.connections.face_enrollment' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'face.adms_bridge_token' => str_repeat('a', 64),
            'face.adms_bridge_serial' => 'TEST-ADMS',
            'face.adms_device_tokens' => [],
            'face.attendance_timezone' => 'Asia/Jakarta',
        ]);
        DB::purge('face_enrollment');
        $db = DB::connection('face_enrollment');
        $schema = $db->getSchemaBuilder();

        require_once database_path('migrations/2026_11_04_000001_create_independent_employees.php');
        require_once database_path('migrations/2026_11_13_000001_add_employment_details_to_employees.php');
        require_once database_path('migrations/2026_11_13_000002_add_all_branch_to_employees.php');
        (new \CreateIndependentEmployees)->up();
        (new \AddEmploymentDetailsToEmployees)->up();
        (new \AddAllBranchToEmployees)->up();
        $schema->create('face_attendance_records', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedInteger('branch_store_id');
            $table->string('type');
            $table->string('photo_path');
            $table->boolean('face_verified');
            $table->date('attendance_date');
            $table->dateTime('attended_at');
            $table->timestamps();
            $table->unique(['employee_id', 'type', 'attendance_date']);
        });
        foreach (['2026_11_14_000001_create_employee_attendance_management.php', '2026_12_07_000001_create_adms_attendance_tables.php'] as $file) {
            $migration = require database_path('migrations/'.$file);
            $migration->up();
        }
        $db->table('adms_devices')->insert([
            'serial' => 'TEST-ADMS',
            'branch_store_id' => 3,
            'source_ip' => '192.168.100.201',
            'accept_from' => '2026-12-07 12:00:00',
        ]);
        $db->table('employees')->insert(['id' => 12, 'employee_code' => 'EMP12', 'branch_store_id' => 3, 'full_name' => 'Test']);
    }

    private function headers(): array
    {
        return ['X-Adms-Token' => config('face.adms_bridge_token'), 'X-Adms-Source' => '192.168.100.201'];
    }

    private function push(string $data, string $stamp = '99')
    {
        return $this->call('POST', '/iclock/cdata?SN=TEST-ADMS&table=ATTLOG&Stamp='.$stamp, [], [], [],
            $this->transformHeadersToServerVars($this->headers()), $data);
    }

    public function test_handshake_requires_the_bridge_and_registered_source(): void
    {
        $url = '/iclock/cdata?SN=TEST-ADMS&options=all';
        $this->get($url)->assertForbidden();
        $this->get($url, ['X-Adms-Source' => '192.168.100.222'] + $this->headers())->assertForbidden();
        $this->get($url, $this->headers())->assertOk()->assertSee('GET OPTION FROM:TEST-ADMS')
            ->assertSee('TimeZone=420')->assertSee('TransFlag=TransData AttLog');
        $this->push("001\t2026-02-31 22:00:00\t0\t15\n")->assertStatus(400);
        $this->assertDatabaseCount('adms_punches', 0, 'face_enrollment');
    }

    public function test_vps_tokens_are_scoped_to_the_device_serial(): void
    {
        $token = str_repeat('b', 64);
        config(['face.adms_device_tokens' => ['TEST-ADMS' => $token]]);
        $url = '/iclock/cdata?SN=TEST-ADMS&options=all';

        $this->get($url, $this->headers())->assertForbidden();
        $this->get($url, ['X-Adms-Token' => $token] + $this->headers())->assertOk();
        $this->get('/iclock/cdata?SN=OTHER&options=all', ['X-Adms-Token' => $token] + $this->headers())->assertForbidden();
    }

    public function test_matching_employee_id_preserves_overnight_shift_and_ignores_old_punches(): void
    {
        $db = DB::connection('face_enrollment');
        $db->table('employee_shift_schedules')->insert([
            'id' => 17, 'employee_id' => 12, 'branch_store_id' => 3, 'work_date' => '2026-12-07',
            'shift_name' => 'Malam', 'starts_at' => '2026-12-07 22:00:00', 'ends_at' => '2026-12-08 06:00:00',
            'grace_minutes' => 5, 'created_by' => 1,
        ]);
        $batch = "0012\t2026-12-08 05:45:00\t1\t15\n12\t2026-12-07 22:15:00\t0\t15\n12\t2026-12-06 10:00:00\t0\t15\n";
        $this->push($batch)->assertOk();
        $this->push($batch, '21')->assertOk();
        $this->assertSame('99', $db->table('adms_devices')->value('attlog_stamp'));
        $this->assertDatabaseCount('adms_punches', 3, 'face_enrollment');
        $import = app(AdmsAttendance::class);
        $this->assertSame(2, $import->importPending());
        $this->assertSame(0, $import->importPending());
        $this->assertDatabaseHas('face_attendance_records', [
            'type' => 'check_in', 'attendance_date' => '2026-12-07', 'schedule_id' => 17, 'late_minutes' => 10,
        ], 'face_enrollment');
        $this->assertDatabaseHas('face_attendance_records', [
            'type' => 'check_out', 'attendance_date' => '2026-12-07', 'schedule_id' => 17, 'early_leave_minutes' => 15,
        ], 'face_enrollment');
        $this->assertDatabaseHas('adms_punches', ['result' => 'before_activation'], 'face_enrollment');
        $this->assertDatabaseCount('face_attendance_records', 2, 'face_enrollment');
        [$row] = app(EmployeeAttendanceReport::class)->rows(Employee::all(), 3, '2026-12-07', '2026-12-07');
        $this->assertSame('Terlambat', $row['status']);
        $this->assertSame('2026-12-08 05:45:00', $row['check_out']);
        $this->assertSame(450, $row['work_minutes']);
    }

    public function test_direct_id_checks_branch_activity_and_conflicting_legacy_links(): void
    {
        $db = DB::connection('face_enrollment');
        foreach ([[13, 1, true, false], [14, 1, true, true], [15, 3, false, false], [16, 3, true, false]] as [$id, $branch, $active, $mobile]) {
            $db->table('employees')->insert([
                'id' => $id, 'employee_code' => 'EMP'.$id, 'full_name' => 'Employee '.$id,
                'branch_store_id' => $branch, 'is_active' => $active, 'all_branch' => $mobile,
            ]);
        }
        $db->table('adms_employee_links')->insert(['device_id' => 1, 'pin' => '16', 'employee_id' => 12]);
        $payload = '';
        foreach (['13', '14', '15', '0016', '99999999999999999999999999999999'] as $pin) {
            $payload .= $pin."\t2026-12-08 09:00:00\t0\t15\n";
        }
        $this->push($payload)->assertOk();
        $this->assertSame(1, app(AdmsAttendance::class)->importPending());
        $this->assertDatabaseCount('face_attendance_records', 1, 'face_enrollment');
        $this->assertDatabaseHas('face_attendance_employees', ['source_employee_id' => 14], 'face_enrollment');
        foreach (['13', '15', '99999999999999999999999999999999'] as $pin) {
            $this->assertDatabaseHas('adms_punches', ['pin' => $pin, 'result' => 'employee_unavailable'], 'face_enrollment');
        }
        $this->assertDatabaseHas('adms_punches', ['pin' => '0016', 'result' => 'employee_id_conflict'], 'face_enrollment');
    }
}
