<?php
namespace Tests\Feature;

use App\Models\{Employee,User,BranchStore};
use App\Services\EmployeeAttendanceReport;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
use Tests\TestCase;

class EmployeeAttendanceManagementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'face_enrollment','database.connections.face_enrollment'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'']]);DB::purge('face_enrollment');
        Schema::create('branch_stores',function(Blueprint $t) { $t->id();$t->string('name'); });
        Schema::create('users',function(Blueprint $t) { $t->id();$t->string('full_name'); });
        DB::table('branch_stores')->insert([['id'=>1,'name'=>'One'],['id'=>2,'name'=>'Two']]);
        foreach (['2026_10_15_000001_create_face_enrollment_profiles.php'=>'CreateFaceEnrollmentProfiles','2026_11_04_000001_create_independent_employees.php'=>'CreateIndependentEmployees',
            '2026_11_13_000001_add_employment_details_to_employees.php'=>'AddEmploymentDetailsToEmployees','2026_11_13_000002_add_all_branch_to_employees.php'=>'AddAllBranchToEmployees',
            '2026_11_10_000001_create_role_feature_permissions.php'=>'CreateRoleFeaturePermissions',
            '2026_11_13_000003_add_crud_to_role_feature_permissions.php'=>'AddCrudToRoleFeaturePermissions'] as $file=>$class) {
            require_once database_path('migrations/'.$file);(new $class)->up();
        }
        Schema::create('face_attendance_records',function(Blueprint $t) {
            $t->id();$t->unsignedBigInteger('employee_id');$t->unsignedInteger('branch_store_id');$t->string('type');$t->date('attendance_date');$t->dateTime('attended_at');$t->timestamps();
        });
        $migration=require database_path('migrations/2026_11_14_000001_create_employee_attendance_management.php');$migration->up();$migration->up();
        Employee::create(['id'=>1,'employee_code'=>'EMP1','full_name'=>'Andi','is_active'=>true,'branch_store_id'=>1]);
        Employee::create(['id'=>2,'employee_code'=>'EMP2','full_name'=>'Other','is_active'=>true,'branch_store_id'=>2]);
    }
    private function actor(string $role='OWNER', int $branch=1): User
    {
        $u=new User(['role'=>$role,'full_name'=>'Operator','branch_store_id'=>$branch]);$u->id=7;
        $u->setRelation('branchStore',new BranchStore(['name'=>'One','face_enrollment_enabled'=>true]));return $u;
    }
    private function template(string $start='06:00', string $end='13:00'): int
    {
        $this->actingAs($this->actor())->post('/employee-shifts',['name'=>'Pagi','start_time'=>$start,'end_time'=>$end,'grace_minutes'=>5,'is_active'=>1])->assertRedirect()->assertSessionHasNoErrors();
        return DB::table('employee_shift_templates')->max('id');
    }
    private function schedule(int $template, array $data=[]): array
    {
        return $data+['employee_ids'=>[1],'start_date'=>'2026-11-13','end_date'=>'2026-11-13','weekdays'=>[1,2,3,4,5,6,7],'template_id'=>$template,'is_day_off'=>0];
    }
    public function test_templates_bulk_schedule_snapshot_overnight_and_rendering(): void
    {
        $id=$this->template('22:00','06:00');
        $this->post('/employee-schedules',$this->schedule($id))->assertRedirect()->assertSessionHasNoErrors();
        $s=DB::table('employee_shift_schedules')->first();$this->assertSame('2026-11-14 06:00:00',$s->ends_at);
        $this->put('/employee-shifts/'.$id,['name'=>'Updated','start_time'=>'21:00','end_time'=>'05:00','grace_minutes'=>10,'is_active'=>1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('2026-11-13 22:00:00',DB::table('employee_shift_schedules')->value('starts_at'));
        foreach (['employee-shifts','employee-schedules','employee-leaves','employee-attendance'] as $url) $this->get('/'.$url.'?from=2026-11-13&to=2026-11-14')->assertOk();
        $this->delete('/employee-shifts/'.$id)->assertSessionHasErrors('attendance');
        $this->postJson('/employee-schedules',$this->schedule($id))->assertStatus(422);
        $this->delete('/employee-schedules/'.$s->id)->assertRedirect()->assertSessionHasNoErrors();
        $this->delete('/employee-shifts/'.$id)->assertSessionHasNoErrors();
    }
    public function test_bulk_assignment_is_atomic_and_mobile_employee_has_one_schedule_across_branches(): void
    {
        $id=$this->template();
        $this->postJson('/employee-schedules',$this->schedule($id,['employee_ids'=>[1,2]]))->assertNotFound();
        $this->assertDatabaseCount('employee_shift_schedules',0);
        Employee::find(1)->update(['all_branch'=>true]);
        $this->post('/employee-schedules',$this->schedule($id))->assertSessionHasNoErrors();
        $this->actingAs($this->actor('OWNER',2))->postJson('/employee-schedules',$this->schedule($id,['is_day_off'=>1]))->assertStatus(422);
        $this->delete('/employee-schedules/1')->assertNotFound();
        $this->putJson('/employee-shifts/'.$id,['name'=>'Hack','start_time'=>'01:00','end_time'=>'02:00','grace_minutes'=>0,'is_active'=>1])->assertNotFound();
    }
    public function test_leave_review_overlap_cancellation_and_attendance_lock(): void
    {
        $this->actingAs($this->actor());
        $data=['employee_id'=>1,'type'=>'cuti','start_date'=>'2026-11-13','end_date'=>'2026-11-14','reason'=>'Keluarga'];
        $this->post('/employee-leaves',$data)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('employee_attendance_leaves',['status'=>'pending','created_by'=>7]);
        $this->postJson('/employee-leaves',$data)->assertStatus(422);
        $this->put('/employee-leaves/1',['status'=>'approved','review_note'=>'OK'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('employee_attendance_leaves',['status'=>'approved','reviewed_by'=>7]);
        $this->putJson('/employee-leaves/1',['status'=>'rejected'])->assertStatus(422);
        $this->put('/employee-leaves/1',['status'=>'cancelled'])->assertSessionHasNoErrors();
        DB::table('face_attendance_employees')->insert(['id'=>1,'source_employee_id'=>1,'employee_code'=>'EMP1','name'=>'Andi','department'=>'CS']);
        DB::table('face_attendance_records')->insert(['employee_id'=>1,'branch_store_id'=>1,'type'=>'check_in','attended_at'=>'2026-11-13 06:10:00','attendance_date'=>'2026-11-13']);
        $this->postJson('/employee-leaves',$data)->assertStatus(422);
        $id=$this->template();$this->post('/employee-schedules',$this->schedule($id,['is_day_off'=>1]))->assertSessionHasErrors('attendance');
        $this->post('/employee-schedules',$this->schedule($id))->assertSessionHasNoErrors();
    }
    public function test_recap_absence_leave_unscheduled_and_csv(): void
    {
        $id=$this->template();$this->post('/employee-schedules',$this->schedule($id))->assertSessionHasNoErrors();
        $this->travelTo(\Carbon\Carbon::parse('2026-11-15 10:00:00','Asia/Jakarta'));
        $rows=app(EmployeeAttendanceReport::class)->rows(Employee::where('id',1)->get(),1,'2026-11-13','2026-11-14');
        $this->assertSame('Tidak hadir',$rows[0]['status']);$this->assertSame('Tanpa jadwal',$rows[1]['status']);
        $this->post('/employee-leaves',['employee_id'=>1,'type'=>'izin','start_date'=>'2026-11-14','end_date'=>'2026-11-14','reason'=>'Izin'])->assertSessionHasNoErrors();
        $this->put('/employee-leaves/1',['status'=>'approved'])->assertSessionHasNoErrors();
        $this->get('/employee-attendance?from=2026-11-13&to=2026-11-14')->assertOk()->assertSee('Tidak hadir')->assertSee('Izin');
        Employee::find(1)->update(['full_name'=>'=FORMULA()']);
        $response=$this->get('/employee-attendance/export?from=2026-11-13&to=2026-11-14')->assertOk();
        $this->assertStringContainsString("'=FORMULA()",$response->streamedContent());
        $this->getJson('/employee-attendance?from=2026-01-01&to=2026-12-31')->assertStatus(422);
    }
    public function test_branch_gate_and_role_defaults(): void
    {
        $this->get('/employee-attendance')->assertRedirect(route('login'));
        foreach (['CS','FINANCE','PT'] as $role) $this->actingAs($this->actor($role))->get('/employee-attendance')->assertForbidden();
        $this->actingAs($this->actor('HRD'))->get('/employee-attendance')->assertOk();
        $u=$this->actor();$u->branchStore->face_enrollment_enabled=false;
        $this->actingAs($u)->get('/employee-attendance')->assertNotFound();
        $this->post('/employee-shifts',['name'=>'Denied'])->assertNotFound();
    }

    public function test_owner_keeps_shift_navigation_without_legacy_phone_or_camera_pages(): void
    {
        $this->actingAs($this->actor())->view('admin.includes.sidebar')
            ->assertSee('Shift template')->assertSee('Kategori Jabatan')->assertSee('Attendance Report')
            ->assertDontSee('Perangkat absensi')->assertDontSee('/attendance-device');

        foreach (['/attendance-device','/enroll','/enroll/samples'] as $url) {
            $this->get($url)->assertNotFound();
        }
        foreach (['/attendance-device/pair','/attendance-device/revoke','/enroll'] as $url) {
            $this->post($url)->assertNotFound();
        }
    }

    public function test_device_logs_show_only_selected_date_pin_and_login_branch(): void
    {
        $migration = require database_path('migrations/2026_12_07_000001_create_adms_attendance_tables.php');
        $migration->up();
        foreach ([1 => 'LOCAL-MACHINE', 2 => 'OTHER-MACHINE'] as $branch => $serial) {
            DB::table('adms_devices')->insert([
                'id' => $branch, 'serial' => $serial, 'branch_store_id' => $branch,
                'source_ip' => '192.168.100.20'.$branch, 'accept_from' => '2026-12-07 00:00:00',
            ]);
        }
        foreach ([
            [1, '01', '2026-12-08 11:04:39', 0],
            [1, '01', '2026-12-08 17:01:38', 1],
            [1, '1', '2026-12-08 12:33:21', 0],
            [1, '01', '2026-12-07 14:55:22', 0],
            [2, '01', '2026-12-08 16:33:21', 0],
        ] as [$device, $pin, $time, $state]) {
            DB::table('adms_punches')->insert([
                'device_id' => $device, 'pin' => $pin, 'punched_at' => $time, 'punch_state' => $state,
            ]);
        }

        $url = '/employee-attendance/device-logs?date=2026-12-08&pin=01&branch_store_id=2';
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs($this->actor('CS'))->get($url)->assertForbidden();
        $this->actingAs($this->actor())->get($url)->assertOk()
            ->assertSee('Log Mesin ADMS')->assertSee('LOCAL-MACHINE')->assertSee('Menunggu impor')->assertSee('Andi')
            ->assertSee('08/12/2026 11:04:39')->assertSee('08/12/2026 17:01:38')
            ->assertDontSee('OTHER-MACHINE')->assertDontSee('12:33:21')->assertDontSee('14:55:22')->assertDontSee('16:33:21');
        $this->assertDatabaseCount('face_attendance_records', 0);
    }

    public function test_device_logs_display_employee_names_independently_of_import_status(): void
    {
        (require database_path('migrations/2026_12_07_000001_create_adms_attendance_tables.php'))->up();
        DB::table('adms_devices')->insert([
            'id'=>1,'serial'=>'LOCAL-MACHINE','branch_store_id'=>1,'source_ip'=>'192.168.100.201',
            'accept_from'=>'2026-12-07 00:00:00',
        ]);
        Employee::create(['employee_code'=>'DELETED','full_name'=>'Deleted Employee','branch_store_id'=>1])->delete();
        Employee::create(['employee_code'=>'INACTIVE','full_name'=>'Inactive Employee','branch_store_id'=>1,'is_active'=>false]);
        Employee::create(['employee_code'=>'CONFLICT','full_name'=>'Ambiguous Employee','branch_store_id'=>1]);

        foreach ([
            ['01','missing_check_in'],['1','duplicate_or_open_shift'],['2','employee_unavailable'],
            ['3','employee_unavailable'],['4','employee_unavailable'],['5','employee_id_conflict'],['999','pending'],
        ] as $index=>[$pin,$result]) {
            DB::table('adms_punches')->insert([
                'device_id'=>1,'pin'=>$pin,'punched_at'=>'2026-12-08 11:04:0'.$index,'punch_state'=>1,'result'=>$result,
            ]);
        }

        $response=$this->actingAs($this->actor())->get('/employee-attendance/device-logs?date=2026-12-08')->assertOk()
            ->assertSee('Dihapus sementara')->assertSee('Nonaktif')->assertSee('ID pegawai belum ditemukan')
            ->assertDontSee('Ambiguous Employee');
        $logs=$response->viewData('logs')->getCollection()->keyBy('pin');
        $this->assertSame('Andi',$logs['01']->full_name);
        $this->assertSame('Andi',$logs['1']->full_name);
        $this->assertNull($logs['2']->full_name);
        $this->assertSame('Deleted Employee',$logs['3']->full_name);
        $this->assertSame('Inactive Employee',$logs['4']->full_name);
        $this->assertNull($logs['5']->full_name);
        $this->assertDatabaseCount('face_attendance_records',0);
    }

    public function test_granular_permissions_prevent_review_and_branch_switch_hides_features(): void
    {
        DB::table('role_feature_permissions')->insert(['branch_store_id'=>1,'role'=>'FINANCE','feature_key'=>'attendance_leaves','is_allowed'=>1,
            'can_read'=>1,'can_create'=>1,'can_update'=>0,'can_delete'=>0]);
        $u=$this->actor('FINANCE');$this->actingAs($u)->get('/employee-leaves')->assertOk();
        $this->post('/employee-leaves',['employee_id'=>1,'type'=>'izin','start_date'=>'2026-11-13','end_date'=>'2026-11-13','reason'=>'Izin'])->assertSessionHasNoErrors();
        $this->putJson('/employee-leaves/1',['status'=>'approved'])->assertForbidden();
        $this->get('/employee-shifts')->assertForbidden();
        $this->actingAs($this->actor('HRD'))->view('admin.includes.sidebar')->assertSee('Shift template')->assertSee('Attendance Report');
        $u=$this->actor();$u->branchStore->face_enrollment_enabled=false;
        $features=app(\App\Support\RoleFeatureAccess::class)->featuresForBranch($u->branchStore);
        $this->assertArrayNotHasKey('attendance_shifts',$features);$this->assertArrayNotHasKey('attendance_leaves',$features);
        $this->actingAs($u)->view('admin.includes.sidebar')->assertDontSee('Shift template')->assertDontSee('Attendance Report');
    }
    public function test_recap_uses_paired_mobile_records_and_used_schedule_is_locked(): void
    {
        Employee::find(1)->update(['all_branch'=>true]);$id=$this->template();
        $this->post('/employee-schedules',$this->schedule($id))->assertSessionHasNoErrors();
        DB::table('face_attendance_employees')->insert(['id'=>1,'source_employee_id'=>1,'employee_code'=>'EMP1','name'=>'Andi','department'=>'CS']);
        foreach (['check_in'=>[2,'2026-11-13 06:12:00',7,0],'check_out'=>[1,'2026-11-13 12:50:00',0,10]] as $type=>$data) {
            DB::table('face_attendance_records')->insert(['employee_id'=>1,'branch_store_id'=>$data[0],'type'=>$type,'attendance_date'=>'2026-11-13',
                'attended_at'=>$data[1],'schedule_id'=>1,'scheduled_start'=>'2026-11-13 06:00:00','scheduled_end'=>'2026-11-13 13:00:00','late_minutes'=>$data[2],'early_leave_minutes'=>$data[3]]);
        }
        $this->deleteJson('/employee-schedules/1')->assertStatus(422);
        foreach ([1,2] as $branch) {
            $rows=app(EmployeeAttendanceReport::class)->rows(Employee::where('id',1)->get(),$branch,'2026-11-13','2026-11-13');
            $this->assertSame('Terlambat',$rows[0]['status']);$this->assertSame(398,$rows[0]['work_minutes']);
            $this->assertSame(7,$rows[0]['late']);$this->assertSame(10,$rows[0]['early']);
        }
    }

    public function test_overnight_overlap_and_cleanup_for_inactive_employee(): void
    {
        $night=$this->template('22:00','06:00');$morning=$this->template('05:00','13:00');
        $this->post('/employee-schedules',$this->schedule($night))->assertSessionHasNoErrors();
        $this->postJson('/employee-schedules',$this->schedule($morning,['start_date'=>'2026-11-14','end_date'=>'2026-11-14']))->assertStatus(422);
        $this->assertDatabaseCount('employee_shift_schedules',1);
        $this->post('/employee-leaves',['employee_id'=>1,'type'=>'izin','start_date'=>'2026-11-15','end_date'=>'2026-11-15','reason'=>'Izin'])->assertSessionHasNoErrors();
        Employee::find(1)->update(['is_active'=>false]);
        $this->put('/employee-leaves/1',['status'=>'cancelled'])->assertSessionHasNoErrors();
        $this->delete('/employee-schedules/1')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('employee_shift_schedules',0);
    }

    private function attendanceRecords(int $employee=1, string $date='2026-11-13', int $branch=1): array
    {
        $profile=DB::table('face_attendance_employees')->where('source_employee_id',$employee)->value('id');
        if (!$profile) $profile=DB::table('face_attendance_employees')->insertGetId(['source_employee_id'=>$employee,'employee_code'=>'EMP'.$employee,'name'=>'Employee','department'=>'CS']);
        $ids=[];
        foreach (['check_in'=>'06:00:00','check_out'=>'13:00:00'] as $type=>$time) $ids[]=DB::table('face_attendance_records')->insertGetId([
            'employee_id'=>$profile,'branch_store_id'=>$branch,'type'=>$type,'attendance_date'=>$date,'attended_at'=>$date.' '.$time]);
        return $ids;
    }
    public function test_owner_deletes_daily_attendance_pair_preserves_schedule_and_filter(): void
    {
        $template=$this->template();$this->post('/employee-schedules',$this->schedule($template))->assertSessionHasNoErrors();
        $ids=$this->attendanceRecords();$other=$this->attendanceRecords(1,'2026-11-14');
        \Illuminate\Support\Facades\Log::spy();
        $this->get('/employee-attendance?from=2026-11-13&to=2026-11-14')->assertOk()->assertSee('Hapus Attendance');
        $this->delete('/employee-attendance/1/2026-11-13',['record_ids'=>$ids,'from'=>'2026-11-13','to'=>'2026-11-14','employee_id'=>1])->assertSessionHasNoErrors()
            ->assertRedirect(route('employee-attendance.report',['from'=>'2026-11-13','to'=>'2026-11-14','employee_id'=>1]));
        foreach ($ids as $id) $this->assertDatabaseMissing('face_attendance_records',['id'=>$id]);
        foreach ($other as $id) $this->assertDatabaseHas('face_attendance_records',['id'=>$id]);
        $this->assertDatabaseCount('employee_shift_schedules',1);$this->assertDatabaseCount('employees',2);$this->assertDatabaseCount('face_attendance_employees',1);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('info')->once()->with('Employee attendance deleted',\Mockery::on(fn($context)=>$context['actor_id']===7 && count($context['records'])===2));
    }
    public function test_attendance_delete_requires_explicit_role_delete_permission(): void
    {
        $ids=$this->attendanceRecords();
        foreach (['ADMIN','HRD','FINANCE','CS','PT'] as $role) $this->actingAs($this->actor($role))->deleteJson('/employee-attendance/1/2026-11-13',['record_ids'=>$ids])->assertForbidden();
        DB::table('role_feature_permissions')->insert(['branch_store_id'=>1,'role'=>'HRD','feature_key'=>'attendance_reports','is_allowed'=>1,
            'can_read'=>1,'can_create'=>0,'can_update'=>0,'can_delete'=>0]);
        $this->actingAs($this->actor('HRD'))->get('/employee-attendance?from=2026-11-13&to=2026-11-13')->assertOk()->assertDontSee('Hapus Attendance');
        $this->deleteJson('/employee-attendance/1/2026-11-13',['record_ids'=>$ids])->assertForbidden();
        DB::table('role_feature_permissions')->where('role','HRD')->update(['can_delete'=>1]);
        $this->get('/employee-attendance?from=2026-11-13&to=2026-11-13')->assertSee('Hapus Attendance');
        $this->delete('/employee-attendance/1/2026-11-13',['record_ids'=>$ids])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('face_attendance_records',0);
    }
    public function test_attendance_delete_protects_branch_scope_and_handles_mobile_pair(): void
    {
        $ids=$this->attendanceRecords(2,'2026-11-13',2);$this->actingAs($this->actor());
        $this->deleteJson('/employee-attendance/2/2026-11-13',['record_ids'=>$ids])->assertNotFound();
        Employee::find(2)->update(['all_branch'=>true]);
        $this->deleteJson('/employee-attendance/2/2026-11-13',['record_ids'=>$ids])->assertNotFound();
        DB::table('face_attendance_records')->where('id',$ids[1])->update(['branch_store_id'=>1]);
        $this->delete('/employee-attendance/2/2026-11-13',['record_ids'=>$ids])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('face_attendance_records',0);
    }
    public function test_attendance_delete_rejects_stale_records_and_disabled_branch(): void
    {
        $ids=$this->attendanceRecords();$this->actingAs($this->actor());
        $this->deleteJson('/employee-attendance/1/2026-11-13',['record_ids'=>[$ids[0]]])->assertStatus(422);
        $this->deleteJson('/employee-attendance/1/2026-11-13',['record_ids'=>[999]])->assertStatus(422);
        $this->deleteJson('/employee-attendance/1/not-a-date',['record_ids'=>$ids])->assertStatus(422);
        $this->assertDatabaseCount('face_attendance_records',2);
        $u=$this->actor();$u->branchStore->face_enrollment_enabled=false;
        $this->actingAs($u)->deleteJson('/employee-attendance/1/2026-11-13',['record_ids'=>$ids])->assertNotFound();
        $this->assertDatabaseCount('face_attendance_records',2);
    }

    public function test_schedule_filters_combine_date_position_and_search_within_branch(): void
    {
        Employee::find(1)->update(['position_category'=>'PT']);
        $third=Employee::create(['employee_code'=>'CS003','full_name'=>'Budi','is_active'=>true,'branch_store_id'=>1,'position_category'=>'CS']);
        $template=$this->template();
        $this->post('/employee-schedules',$this->schedule($template,['employee_ids'=>[1,$third->id]]))->assertSessionHasNoErrors();
        $this->actingAs($this->actor('OWNER',2))->post('/employee-schedules',$this->schedule($template,['employee_ids'=>[2],'is_day_off'=>1]))->assertSessionHasNoErrors();
        $this->actingAs($this->actor());
        foreach ([
            ['search=Andi',['Andi']],['search=CS003',['Budi']],['position_category=PT',['Andi']],
            ['position_category=CS&search=Andi',[]],['search=EMP2',[]],
        ] as [$filter,$names]) {
            $response=$this->get('/employee-schedules?from=2026-11-13&to=2026-11-13&'.$filter)->assertOk();
            $this->assertSame($names,$response->viewData('schedules')->pluck('full_name')->all());
        }
        $this->get('/employee-schedules?from=2026-11-14&to=2026-11-14')->assertOk()->assertViewHas('schedules',fn($schedules)=>$schedules->total()===0);
        $this->getJson('/employee-schedules?search='.str_repeat('x',151))->assertStatus(422);
    }
    public function test_schedule_creation_shows_entered_dates_and_validation_reopens_modal(): void
    {
        $template=$this->template();
        $payload=$this->schedule($template,['start_date'=>'2026-12-15','end_date'=>'2026-12-15','_schedule_form'=>1]);
        $this->post('/employee-schedules',$payload)->assertSessionHasNoErrors()->assertRedirect(route('employee-schedules.index',['from'=>'2026-12-15','to'=>'2026-12-15']));
        $this->get('/employee-schedules?from=2026-12-15&to=2026-12-15')->assertOk()->assertViewHas('schedules',fn($schedules)=>$schedules->total()===1);
        $this->from('/employee-schedules')->post('/employee-schedules',array_merge($payload,['end_date'=>'2026-12-14','note'=>'Remember me']))->assertSessionHasErrors('end_date');
        $this->get('/employee-schedules')->assertOk()->assertSee("new bootstrap.Modal(document.getElementById('createSchedule')).show()",false)->assertSee('Remember me');
        $this->assertDatabaseCount('employee_shift_schedules',1);
    }

    private function calendarData(array $dates, string $operation='shift', ?int $template=null): array
    {
        return ['month'=>'2026-11','dates'=>$dates,'operation'=>$operation,'template_id'=>$template,'note'=>'Calendar note','_calendar_form'=>1];
    }
    public function test_employee_calendar_renders_month_and_sets_only_selected_dates(): void
    {
        $template=$this->template();
        $response=$this->get('/employee-schedules/employee/1?month=2026-11')->assertOk()->assertSee('November 2026')->assertSee('Andi');
        $this->assertCount(30,$response->viewData('days'));
        $dom=new \DOMDocument();@$dom->loadHTML($response->getContent());
        $choices=(new \DOMXPath($dom))->query('//input[@name="dates[]"]');$this->assertCount(30,$choices);
        $this->assertSame('employeeCalendarForm',$choices->item(0)->getAttribute('form'));
        $this->post('/employee-schedules/employee/1',$this->calendarData(['2026-11-01','2026-11-03'],'shift',$template))->assertSessionHasNoErrors()->assertRedirect(route('employee-schedules.calendar',[1,'month'=>'2026-11']));
        $this->assertDatabaseCount('employee_shift_schedules',2);
        $this->assertDatabaseMissing('employee_shift_schedules',['work_date'=>'2026-11-02']);
        $this->post('/employee-schedules/employee/1',$this->calendarData(['2026-11-03'],'libur'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('employee_shift_schedules',['work_date'=>'2026-11-03','is_day_off'=>1,'shift_name'=>'Libur']);
        $this->assertDatabaseHas('employee_shift_schedules',['work_date'=>'2026-11-01','template_id'=>$template]);
    }
    public function test_calendar_leave_groups_only_consecutive_selected_dates_and_requires_approval(): void
    {
        $this->actingAs($this->actor());
        $this->post('/employee-leaves/employee/1',$this->calendarData(['2026-11-05','2026-11-02','2026-11-01'],'izin'))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('employee_attendance_leaves',2);
        $this->assertDatabaseHas('employee_attendance_leaves',['start_date'=>'2026-11-01','end_date'=>'2026-11-02','status'=>'pending','type'=>'izin']);
        $this->assertDatabaseHas('employee_attendance_leaves',['start_date'=>'2026-11-05','end_date'=>'2026-11-05','status'=>'pending']);
        $response=$this->get('/employee-schedules/employee/1?month=2026-11')->assertOk()->assertSee('Menunggu');
        $days=collect($response->viewData('days'))->keyBy('date');$this->assertTrue($days['2026-11-01']['locked']);$this->assertFalse($days['2026-11-03']['locked']);
        $this->postJson('/employee-schedules/employee/1',$this->calendarData(['2026-11-01'],'libur'))->assertStatus(422);
        $this->postJson('/employee-leaves/employee/1',$this->calendarData(['2026-11-05'],'cuti'))->assertStatus(422);
        $this->postJson('/employee-leaves/employee/1',array_merge($this->calendarData(['2026-11-06'],'sakit'),['note'=>'']))->assertStatus(422);
        $this->assertDatabaseCount('employee_attendance_leaves',2);
    }

    public function test_calendar_displays_attendance_details_and_colors_only_with_report_access(): void
    {
        foreach ([
            '2026-11-10'=>[12,0,'late'],
            '2026-11-11'=>[0,18,'early'],
            '2026-11-12'=>[0,0,'on-time'],
            '2026-11-13'=>[15,27,'late-early'],
        ] as $date=>[$late,$early,$timing]) {
            [$in,$out]=$this->attendanceRecords(1,$date);
            $scheduled=['scheduled_start'=>$date.' 06:00:00','scheduled_end'=>$date.' 13:00:00'];
            DB::table('face_attendance_records')->where('id',$in)->update($scheduled+['late_minutes'=>$late]);
            DB::table('face_attendance_records')->where('id',$out)->update($scheduled+['early_leave_minutes'=>$early]);
        }

        $url='/employee-schedules/employee/1?month=2026-11';
        $response=$this->actingAs($this->actor())->get($url)->assertOk()
            ->assertSee('Merah: Terlambat')->assertSee('Kuning: Pulang awal')
            ->assertSee('Hijau: Masuk dan pulang sesuai shift')->assertSee('Ungu: Terlambat dan pulang awal')
            ->assertSee('2026-11-13 06:00:00')->assertSee('2026-11-13 13:00:00')
            ->assertSee('Terlambat 15 menit')->assertSee('Pulang awal 27 menit');
        $days=collect($response->viewData('days'))->keyBy('date');
        $this->assertSame(['late','early','on-time','late-early'], $days->slice(9,4)->pluck('timing')->all());

        DB::table('role_feature_permissions')->insert([
            'branch_store_id'=>1,'role'=>'CS','feature_key'=>'attendance_schedules','is_allowed'=>1,'can_read'=>1,
        ]);
        $this->actingAs($this->actor('CS'))->get($url)->assertOk()->assertSee('Sudah absen')
            ->assertDontSee('Keterangan warna')->assertDontSee('2026-11-13 06:00:00')->assertDontSee('Pulang awal 27 menit');
    }
    public function test_calendar_batch_is_atomic_for_attendance_foreign_branch_and_night_overlap(): void
    {
        $template=$this->template();$this->attendanceRecords();
        $this->postJson('/employee-schedules/employee/1',$this->calendarData(['2026-11-12','2026-11-13'],'libur'))->assertStatus(422);
        $this->postJson('/employee-leaves/employee/1',$this->calendarData(['2026-11-13'],'izin'))->assertStatus(422);
        $this->assertDatabaseCount('employee_shift_schedules',0);
        Employee::find(1)->update(['all_branch'=>true]);
        $this->actingAs($this->actor('OWNER',2))->post('/employee-schedules/employee/1',$this->calendarData(['2026-11-15'],'libur'))->assertSessionHasNoErrors();
        $this->actingAs($this->actor())->postJson('/employee-schedules/employee/1',$this->calendarData(['2026-11-14','2026-11-15'],'libur'))->assertStatus(422);
        $this->postJson('/employee-leaves/employee/1',$this->calendarData(['2026-11-15'],'izin'))->assertStatus(422);
        $this->assertDatabaseCount('employee_shift_schedules',1);
        $night=$this->template('22:00','06:00');$early=$this->template('05:00','13:00');
        $this->post('/employee-schedules/employee/1',$this->calendarData(['2026-11-20'],'shift',$night))->assertSessionHasNoErrors();
        $this->postJson('/employee-schedules/employee/1',$this->calendarData(['2026-11-19','2026-11-21'],'shift',$early))->assertStatus(422);
        $this->assertDatabaseCount('employee_shift_schedules',2);
        $this->assertDatabaseMissing('employee_shift_schedules',['work_date'=>'2026-11-19']);
    }
    public function test_calendar_enforces_scope_month_and_granular_actions(): void
    {
        $this->actingAs($this->actor())->get('/employee-schedules/employee/2?month=2026-11')->assertNotFound();
        $this->getJson('/employee-schedules/employee/1?month=invalid')->assertStatus(422);
        $this->postJson('/employee-schedules/employee/1',$this->calendarData(['2026-12-01'],'libur'))->assertStatus(422);
        $this->postJson('/employee-schedules/employee/1',$this->calendarData(['2026-11-01'],'izin'))->assertStatus(422);
        $this->actingAs($this->actor('CS'))->get('/employee-schedules/employee/1')->assertForbidden();
        DB::table('role_feature_permissions')->insert(['branch_store_id'=>1,'role'=>'CS','feature_key'=>'attendance_schedules','is_allowed'=>1,
            'can_read'=>1,'can_create'=>1,'can_update'=>0,'can_delete'=>0]);
        $this->get('/employee-schedules/employee/1?month=2026-11')->assertOk()->assertDontSee('Ajukan izin');
        $this->post('/employee-schedules/employee/1',$this->calendarData(['2026-11-01'],'libur'))->assertSessionHasNoErrors();
        $this->postJson('/employee-schedules/employee/1',$this->calendarData(['2026-11-01'],'libur'))->assertStatus(422);
        $this->postJson('/employee-leaves/employee/1',$this->calendarData(['2026-11-02'],'izin'))->assertForbidden();
        $actor=$this->actor();$actor->branchStore->face_enrollment_enabled=false;
        $this->actingAs($actor)->get('/employee-schedules/employee/1')->assertNotFound();
        $this->postJson('/employee-schedules/employee/1',$this->calendarData(['2026-11-02'],'libur'))->assertNotFound();
    }

    public function test_adding_and_replacing_a_shift_after_attendance_recalculates_the_report(): void
    {
        $date='2026-11-13';
        $template=$this->template('06:00','14:00');
        [$in,$out]=$this->attendanceRecords();
        DB::table('face_attendance_records')->where('id',$in)->update(['attended_at'=>$date.' 06:20:00']);

        $this->post('/employee-schedules',$this->schedule($template))->assertSessionHasNoErrors();
        $id=DB::table('employee_shift_schedules')->value('id');
        $this->assertDatabaseHas('face_attendance_records',['id'=>$in,'schedule_id'=>$id,'late_minutes'=>15]);
        $this->assertDatabaseHas('face_attendance_records',['id'=>$out,'schedule_id'=>$id,'early_leave_minutes'=>60]);

        $calendar=route('employee-schedules.calendar',[1,'month'=>'2026-11','date'=>$date]);
        $this->get('/employee-schedules?from='.$date.'&to='.$date)->assertOk()->assertSee('Ganti Shift')->assertSee($calendar);
        $days=collect($this->get($calendar)->assertOk()->viewData('days'))->keyBy('date');
        $this->assertTrue($days[$date]['recorded']);
        $this->assertFalse($days[$date]['shift_locked']);

        $corrected=$this->template('07:00','13:00');
        $this->post('/employee-schedules/employee/1',$this->calendarData([$date],'shift',$corrected))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('employee_shift_schedules',['id'=>$id,'template_id'=>$corrected]);
        $this->assertDatabaseHas('face_attendance_records',['id'=>$in,'schedule_id'=>$id,'late_minutes'=>0,
            'scheduled_start'=>$date.' 07:00:00','attendance_date'=>$date,'attended_at'=>$date.' 06:20:00']);
        $this->assertDatabaseHas('face_attendance_records',['id'=>$out,'schedule_id'=>$id,'early_leave_minutes'=>0,
            'scheduled_end'=>$date.' 13:00:00','attendance_date'=>$date,'attended_at'=>$date.' 13:00:00']);
        [$row]=app(EmployeeAttendanceReport::class)->rows(Employee::whereKey(1)->get(),1,$date,$date);
        $this->assertSame('Hadir',$row['status']);
        $this->assertSame(400,$row['work_minutes']);
    }
}
