<?php
namespace Tests\Feature;
use App\Models\{User,BranchStore,Employee};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;
class EmployeeManagementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'face_enrollment','database.connections.face_enrollment'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'']]);
        DB::purge('face_enrollment');
        Schema::create('branch_stores',function(Blueprint $t) { $t->id();$t->string('name'); });
        Schema::create('users',function(Blueprint $t) { $t->id();$t->string('full_name'); });
        DB::table('users')->insert(['id'=>99,'full_name'=>'Login only']);
        DB::table('branch_stores')->insert([['id'=>1,'name'=>'One'],['id'=>2,'name'=>'Two']]);
        require_once database_path('migrations/2026_10_15_000001_create_face_enrollment_profiles.php');
        (new \CreateFaceEnrollmentProfiles)->up();
        require_once database_path('migrations/2026_11_04_000001_create_independent_employees.php');
        (new \CreateIndependentEmployees)->up();
        require_once database_path('migrations/2026_11_05_000001_add_born_to_employees.php');(new \AddBornToEmployees)->up();
        require_once database_path('migrations/2026_11_13_000001_add_employment_details_to_employees.php');(new \AddEmploymentDetailsToEmployees)->up();
        require_once database_path('migrations/2026_11_13_000002_add_all_branch_to_employees.php');(new \AddAllBranchToEmployees)->up();
    }
    private function actor(string $role='OWNER'): User
    {
        $actor=new User(['role'=>$role,'full_name'=>'Operator','branch_store_id'=>1]);$actor->id=7;
        $actor->setRelation('branchStore',new BranchStore(['name'=>'One','face_enrollment_enabled'=>true]));
        return $actor;
    }
    private function payload(): array
    {
        return ['employee_code'=>'EMP001','full_name'=>'Pegawai baru','position'=>'Kasir','phone'=>'08123456789','is_active'=>1];
    }
    public function test_create_update_and_soft_delete_never_create_login_user(): void
    {
        $this->actingAs($this->actor())->post('/employees',$this->payload()+['branch_store_id'=>2])->assertRedirect(route('employees.index'))->assertSessionHasNoErrors();
        $employee=Employee::firstOrFail();$this->assertEquals(1,$employee->branch_store_id);
        DB::table('face_attendance_employees')->insert(['source_employee_id'=>$employee->id,'employee_code'=>'EMP-'.$employee->id,'name'=>'Old name','department'=>'Old department']);
        $this->put('/employees/'.$employee->id,array_merge($this->payload(),['full_name'=>'Nama baru','is_active'=>0,'branch_store_id'=>2]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('employees',['id'=>$employee->id,'full_name'=>'Nama baru','is_active'=>0,'branch_store_id'=>1]);
        $this->assertDatabaseHas('face_attendance_employees',['source_employee_id'=>$employee->id,'name'=>'Nama baru','department'=>'Kasir · One']);
        $this->delete('/employees/'.$employee->id)->assertRedirect();
        $this->assertNotNull(Employee::withTrashed()->findOrFail($employee->id)->deleted_at);
        $this->assertDatabaseCount('users',1);$this->assertDatabaseCount('face_attendance_employees',1);
    }
    public function test_cannot_list_edit_update_or_delete_another_branch_employee(): void
    {
        $other=Employee::create($this->payload()+['branch_store_id'=>2]);
        $this->actingAs($this->actor())->get('/employees?branch_store_id=2')->assertOk()->assertDontSee('Pegawai baru');
        $this->get('/employees/'.$other->id.'/edit')->assertNotFound();
        $this->get('/employees?edit_employee='.$other->id)->assertNotFound();
        $this->put('/employees/'.$other->id,$this->payload())->assertNotFound();
        $this->delete('/employees/'.$other->id)->assertNotFound();
        $this->assertNull($other->fresh()->deleted_at);
    }

    public function test_deleted_employee_can_be_restored_with_same_machine_id_and_status(): void
    {
        $employee=Employee::create(array_merge($this->payload(),['branch_store_id'=>1,'is_active'=>false]));
        $employee->delete();
        $archive=route('employees.index',['tab'=>'deleted']);
        $restore=route('employees.restore',$employee->id);

        $this->actingAs($this->actor())->get('/employees')->assertOk()->assertDontSee($employee->full_name);
        $this->get($archive.'&search='.$employee->employee_code)->assertOk()
            ->assertSee($employee->full_name)->assertSee('ID Mesin')->assertSee($restore,false);
        $this->post($restore)->assertRedirect($archive);
        $this->assertDatabaseHas('employees',[
            'id'=>$employee->id,'employee_code'=>$employee->employee_code,'is_active'=>false,'deleted_at'=>null,
        ]);
        $this->get('/employees')->assertOk()->assertSee($employee->full_name);
        $this->get($archive)->assertOk()->assertDontSee($employee->full_name);
        $this->post($restore)->assertNotFound();
    }

    public function test_recovery_requires_update_permission_and_respects_branch_access(): void
    {
        $foreign=Employee::create($this->payload()+['branch_store_id'=>2]);
        $foreign->delete();
        $own=Employee::create(['employee_code'=>'OWN','full_name'=>'Archived Here','branch_store_id'=>1]);
        $own->delete();
        $archive=route('employees.index',['tab'=>'deleted']);
        $restore=route('employees.restore',$own->id);

        $this->actingAs($this->actor())->get($archive)->assertOk()
            ->assertSee($own->full_name)->assertDontSee($foreign->full_name);
        $this->post(route('employees.restore',$foreign->id))->assertNotFound();

        require_once database_path('migrations/2026_11_10_000001_create_role_feature_permissions.php');
        (new \CreateRoleFeaturePermissions)->up();
        require_once database_path('migrations/2026_11_13_000003_add_crud_to_role_feature_permissions.php');
        (new \AddCrudToRoleFeaturePermissions)->up();
        DB::table('role_feature_permissions')->insert([
            'branch_store_id'=>1,'role'=>'HRD','feature_key'=>'employees','is_allowed'=>1,'can_read'=>1,'can_update'=>0,
        ]);
        $this->actingAs($this->actor('HRD'))->get($archive)->assertOk()
            ->assertSee($own->full_name)->assertDontSee($restore,false);
        $this->post($restore)->assertForbidden();
        $this->assertTrue(Employee::withTrashed()->findOrFail($own->id)->trashed());
    }

    public function test_only_owner_can_permanently_delete_an_archived_employee_in_scope(): void
    {
        Storage::fake('local');
        $photo='employees/photo/permanent-delete.jpg';
        $ktp='employees/ktp_photo/permanent-delete.jpg';
        Storage::disk('local')->put($photo,'photo');
        Storage::disk('local')->put($ktp,'ktp');
        $employee=Employee::create($this->payload()+['branch_store_id'=>1,'photo_path'=>$photo,'ktp_photo_path'=>$ktp]);
        $foreign=Employee::create(['employee_code'=>'FOREIGN','full_name'=>'Foreign Employee','branch_store_id'=>2]);
        $foreign->delete();
        $archive=route('employees.index',['tab'=>'deleted']);
        $delete=route('employees.force-delete',$employee->id);

        $this->actingAs($this->actor())->delete($delete)->assertNotFound();
        $employee->delete();
        $this->delete(route('employees.force-delete',$foreign->id))->assertNotFound();
        $this->actingAs($this->actor('ADMIN'))->get($archive)->assertOk()->assertDontSee('Hapus Permanen');
        $this->delete($delete)->assertForbidden();
        Storage::disk('local')->assertExists($photo);

        DB::table('face_attendance_employees')->insert([
            'source_employee_id'=>$employee->id,'employee_code'=>$employee->employee_code,'name'=>$employee->full_name,'department'=>'CS',
        ]);
        $this->actingAs($this->actor())->get($archive)->assertOk()->assertSee('Hapus Permanen');
        $this->delete($delete)->assertRedirect($archive)->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('employees',['id'=>$employee->id]);
        $this->assertDatabaseMissing('face_attendance_employees',['source_employee_id'=>$employee->id]);
        $this->assertDatabaseHas('employees',['id'=>$foreign->id]);
        Storage::disk('local')->assertMissing($photo);
        Storage::disk('local')->assertMissing($ktp);
    }

    public function test_permanent_deletion_preserves_employees_linked_to_attendance_history(): void
    {
        Schema::create('face_attendance_records',function (Blueprint $table) {
            $table->id();$table->unsignedBigInteger('employee_id');
        });
        (require database_path('migrations/2026_11_14_000001_create_employee_attendance_management.php'))->up();
        (require database_path('migrations/2026_12_07_000001_create_adms_attendance_tables.php'))->up();
        $actor=$this->actor();
        $this->actingAs($actor);

        foreach (['attendance','punch','legacy','shift','leave'] as $kind) {
            $employee=Employee::create(['employee_code'=>$kind,'full_name'=>$kind,'branch_store_id'=>1]);
            $employee->delete();
            if ($kind==='attendance') {
                $profile=DB::table('face_attendance_employees')->insertGetId([
                    'source_employee_id'=>$employee->id,'employee_code'=>$kind,'name'=>$kind,'department'=>'CS',
                ]);
                DB::table('face_attendance_records')->insert(['employee_id'=>$profile]);
            } elseif (in_array($kind,['punch','legacy'])) {
                $pin=$kind==='punch' ? '00'.$employee->id : '99';
                DB::table('adms_punches')->insert([
                    'device_id'=>1,'pin'=>$pin,'punched_at'=>'2026-12-08 12:00:00','punch_state'=>0,
                ]);
                if ($kind==='legacy') {
                    DB::table('adms_employee_links')->insert(['device_id'=>1,'pin'=>$pin,'employee_id'=>$employee->id]);
                }
            } elseif ($kind==='shift') {
                DB::table('employee_shift_schedules')->insert([
                    'employee_id'=>$employee->id,'branch_store_id'=>2,'work_date'=>'2026-12-08','shift_name'=>'Pagi','created_by'=>$actor->id,
                ]);
            } else {
                DB::table('employee_attendance_leaves')->insert([
                    'employee_id'=>$employee->id,'branch_store_id'=>1,'type'=>'izin','start_date'=>'2026-12-08',
                    'end_date'=>'2026-12-08','reason'=>'Test leave','status'=>'cancelled','created_by'=>$actor->id,
                ]);
            }
            $this->deleteJson(route('employees.force-delete',$employee->id))->assertStatus(422)->assertJsonValidationErrors('employee');
            $this->assertTrue(Employee::withTrashed()->findOrFail($employee->id)->trashed());
        }
        $this->assertDatabaseCount('face_attendance_records',1);
        $this->assertDatabaseCount('adms_punches',2);
        $this->assertDatabaseCount('employee_shift_schedules',1);
        $this->assertDatabaseCount('employee_attendance_leaves',1);
    }
    public function test_mobile_employees_can_be_managed_across_branches_without_changing_home_branch(): void
    {
        $mobile=Employee::create($this->payload()+['branch_store_id'=>1,'all_branch'=>true]);
        $fixed=Employee::create(array_merge($this->payload(),['employee_code'=>'FIXED','full_name'=>'Only One','branch_store_id'=>1]));
        $actor=$this->actor();$actor->branch_store_id=2;
        $this->actingAs($actor)->get('/employees')->assertOk()->assertSee('Pegawai baru')->assertSee('Semua cabang')->assertDontSee('Only One');
        $this->get('/employees?search=not-found')->assertOk()->assertDontSee('Pegawai baru');
        $this->get('/employees/'.$mobile->id.'/edit')->assertOk();
        $this->put('/employees/'.$mobile->id,$this->payload()+['all_branch'=>1,'branch_store_id'=>2])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1,(int)$mobile->fresh()->branch_store_id);
        $this->put('/employees/'.$mobile->id,$this->payload()+['all_branch'=>0])->assertRedirect()->assertSessionHasNoErrors();
        $this->get('/employees/'.$mobile->id.'/edit')->assertNotFound();
        $this->delete('/employees/'.$fixed->id)->assertNotFound();
        $this->assertFalse($fixed->fresh()->all_branch);
        $this->assertFalse($mobile->fresh()->all_branch);
        $this->assertSame(1,(int)$mobile->fresh()->branch_store_id);
    }

    public function test_mobile_flag_is_validated_and_migration_keeps_existing_employees_local(): void
    {
        $this->actingAs($this->actor())->postJson('/employees',$this->payload()+['all_branch'=>'yes'])->assertUnprocessable()->assertJsonValidationErrors('all_branch');
        $employee=Employee::create($this->payload()+['branch_store_id'=>1]);
        $migration=new \AddAllBranchToEmployees;$migration->up();$migration->up();
        $this->assertFalse($employee->fresh()->all_branch);
        $employee->update(['all_branch'=>true]);$migration->up();
        $this->assertTrue($employee->fresh()->all_branch);
    }

    public function test_only_enabled_branch_owner_and_admin_can_manage_employees(): void
    {
        $this->get('/employees')->assertRedirect(route('login'));
        foreach(['CS','FC','PT'] as $role) {
            $this->actingAs($this->actor($role))->postJson('/employees',$this->payload())->assertForbidden();
        }
        $actor=$this->actor();$actor->branchStore->face_enrollment_enabled=false;
        $this->actingAs($actor)->get('/employees')->assertNotFound();
        $this->postJson('/employees',$this->payload())->assertNotFound();
        $this->actingAs($actor)->view('admin.includes.sidebar')->assertDontSee('Data Pegawai');
        $this->actingAs($this->actor('ADMIN'))->post('/employees',$this->payload())->assertRedirect()->assertSessionHasNoErrors();
    }
    public function test_validates_unique_employee_code_and_filters_search(): void
    {
        $employee=Employee::create($this->payload()+['branch_store_id'=>1]);
        $this->actingAs($this->actor())->postJson('/employees',$this->payload())->assertStatus(422)->assertJsonValidationErrors('employee_code');
        $this->postJson('/employees',['employee_code'=>'X','is_active'=>1])->assertStatus(422)->assertJsonValidationErrors('full_name');
        $this->get('/employees?search=EMP001&per_page=50')->assertOk()->assertSee('Pegawai baru');
        $this->get('/employees?search='.str_pad((string)$employee->id,8,'0',STR_PAD_LEFT))
            ->assertOk()->assertSee('ID Mesin')->assertSee('Pegawai baru');
        $this->get('/employees/'.$employee->id)->assertOk()->assertSee('ID Mesin (User ID X606-S)');
        $this->get('/employees?search=missing')->assertOk()->assertDontSee('Pegawai baru');
    }
    public function test_failed_create_reopens_add_modal_without_overwriting_edit_fields(): void
    {
        $employee=Employee::create($this->payload()+['branch_store_id'=>1]);
        $this->actingAs($this->actor())->from('/employees')->post('/employees',array_merge($this->payload(),[
            'employee_code'=>'NEW-CODE','full_name'=>'','_employee_id'=>'',
        ]))->assertRedirect('/employees')->assertSessionHasErrors('full_name');
        $response=$this->get('/employees')->assertOk()->assertSee('document.getElementById("modalAddEmployee")',false);
        $dom=new \DOMDocument();@$dom->loadHTML($response->getContent());
        $this->assertSame('NEW-CODE',$dom->getElementById('modalAddEmployeeCode')->getAttribute('value'));
        $this->assertSame('EMP001',$dom->getElementById('modalEditEmployee'.$employee->id.'Code')->getAttribute('value'));
        $this->assertSame('Pegawai baru',$dom->getElementById('modalEditEmployee'.$employee->id.'Name')->getAttribute('value'));
    }

    public function test_failed_update_reopens_correct_modal_even_when_employee_is_filtered_out(): void
    {
        $employee=Employee::create($this->payload()+['branch_store_id'=>1]);
        $this->actingAs($this->actor())->from('/employees?search=missing')->put('/employees/'.$employee->id,array_merge($this->payload(),[
            'employee_code'=>'EDITED-CODE','full_name'=>'','born'=>'1995-05-06','_employee_id'=>$employee->id,
        ]))->assertRedirect('/employees?search=missing')->assertSessionHasErrors('full_name');
        $response=$this->get('/employees?search=missing')->assertOk()
            ->assertSee('document.getElementById("modalEditEmployee'.$employee->id.'")',false);
        $this->assertCount(0,$response->viewData('employees')->items());
        $dom=new \DOMDocument();@$dom->loadHTML($response->getContent());
        $this->assertSame('EDITED-CODE',$dom->getElementById('modalEditEmployee'.$employee->id.'Code')->getAttribute('value'));
        $this->assertSame('',$dom->getElementById('modalEditEmployee'.$employee->id.'Name')->getAttribute('value'));
        $this->assertSame('1995-05-06',$dom->getElementById('modalEditEmployee'.$employee->id.'Born')->getAttribute('value'));
        $this->assertSame('',$dom->getElementById('modalAddEmployeeCode')->getAttribute('value'));
        $this->assertDatabaseHas('employees',['id'=>$employee->id,'employee_code'=>'EMP001','full_name'=>'Pegawai baru']);
    }

    public function test_employment_details_and_private_photos_can_be_created_and_viewed(): void
    {
        Storage::fake('local');
        $this->actingAs($this->actor())->post('/employees',$this->payload()+[
            'position_category'=>'FINANCE','employment_start_date'=>'2025-01-01','resign_date'=>'2026-11-01',
            'note'=>'Catatan <script>test</script>','photo'=>UploadedFile::fake()->image('pegawai.jpg'),
            'ktp_photo'=>UploadedFile::fake()->image('ktp.png'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $employee=Employee::firstOrFail();
        $this->assertSame('FINANCE',$employee->position_category);
        $this->assertSame('2025-01-01',$employee->employment_start_date->format('Y-m-d'));
        $this->assertSame('2026-11-01',$employee->resign_date->format('Y-m-d'));
        $this->assertSame('Catatan <script>test</script>',$employee->note);
        Storage::disk('local')->assertExists([$employee->photo_path,$employee->ktp_photo_path]);
        foreach (['photo','ktp'] as $kind) {
            $response=$this->get(route('employees.photo',[$employee->id,$kind]))->assertOk()->assertHeader('X-Content-Type-Options','nosniff');
            $this->assertStringContainsString('no-store',$response->headers->get('Cache-Control'));
        }
        $this->get('/employees')->assertOk()->assertSee('Finance')->assertSee('01 Jan 2025')
            ->assertSee('Catatan &lt;script&gt;test&lt;/script&gt;',false)->assertSee('enctype="multipart/form-data"',false);
        $this->assertDatabaseCount('users',1);
    }

    public function test_update_keeps_existing_files_until_replacements_are_saved(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('employees/photo/old.jpg','old photo');
        Storage::disk('local')->put('employees/ktp_photo/old.jpg','old ktp');
        $employee=Employee::create($this->payload()+['branch_store_id'=>1,'photo_path'=>'employees/photo/old.jpg','ktp_photo_path'=>'employees/ktp_photo/old.jpg']);
        $this->actingAs($this->actor())->put('/employees/'.$employee->id,$this->payload()+[
            'position_category'=>'PT','employment_start_date'=>'2025-02-01','note'=>'Updated',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $employee->refresh();
        $this->assertSame('employees/photo/old.jpg',$employee->photo_path);
        $this->assertSame('employees/ktp_photo/old.jpg',$employee->ktp_photo_path);
        $this->put('/employees/'.$employee->id,$this->payload()+[
            'photo'=>UploadedFile::fake()->image('replacement.jpg'),'ktp_photo'=>UploadedFile::fake()->image('replacement-ktp.jpg'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $employee->refresh();
        Storage::disk('local')->assertMissing(['employees/photo/old.jpg','employees/ktp_photo/old.jpg']);
        Storage::disk('local')->assertExists([$employee->photo_path,$employee->ktp_photo_path]);
        $this->assertSame('PT',$employee->position_category);
        $this->delete('/employees/'.$employee->id)->assertRedirect();
        Storage::disk('local')->assertExists([$employee->photo_path,$employee->ktp_photo_path]);
        $this->get(route('employees.photo',[$employee->id,'ktp']))->assertNotFound();
    }

    public function test_employee_documents_require_branch_feature_and_role_access(): void
    {
        Storage::fake('local');Storage::disk('local')->put('employees/ktp_photo/test.jpg','test');
        $employee=Employee::create($this->payload()+['branch_store_id'=>1,'ktp_photo_path'=>'employees/ktp_photo/test.jpg']);
        $other=Employee::create(array_merge($this->payload(),['employee_code'=>'OTHER','branch_store_id'=>2,'ktp_photo_path'=>$employee->ktp_photo_path]));
        $this->get(route('employees.photo',[$employee->id,'ktp']))->assertRedirect(route('login'));
        $this->actingAs($this->actor())->get(route('employees.photo',[$other->id,'ktp']))->assertNotFound();
        $other->update(['all_branch'=>true]);
        $this->get(route('employees.photo',[$other->id,'ktp']))->assertOk();
        $this->get(route('employees.photo',[$employee->id,'photo']))->assertNotFound();
        $this->get('/employees/'.$employee->id.'/photos/invalid')->assertNotFound();
        $this->actingAs($this->actor('CS'))->get(route('employees.photo',[$employee->id,'ktp']))->assertForbidden();
        $actor=$this->actor();$actor->branchStore->face_enrollment_enabled=false;
        $this->actingAs($actor)->get(route('employees.photo',[$employee->id,'ktp']))->assertNotFound();
    }

    public function test_validates_employment_category_dates_note_and_images(): void
    {
        Storage::fake('local');$this->actingAs($this->actor());
        foreach ([
            ['position_category'=>'OTHER'],['employment_start_date'=>'invalid'],['resign_date'=>'2026-02-30'],
            ['employment_start_date'=>'2026-11-01','resign_date'=>'2026-10-31'],['note'=>str_repeat('x',5001)],
            ['photo'=>UploadedFile::fake()->create('document.pdf',10,'application/pdf')],
            ['ktp_photo'=>UploadedFile::fake()->image('large.jpg')->size(5121)],
        ] as $extra) $this->postJson('/employees',array_merge($this->payload(),$extra))->assertUnprocessable();
        $this->assertDatabaseCount('employees',0);
        $this->assertCount(0,Storage::disk('local')->allFiles('employees'));
        foreach (['PT','CS','HR','FINANCE'] as $category) {
            $this->post('/employees',array_merge($this->payload(),['employee_code'=>$category,'position_category'=>$category]))->assertRedirect()->assertSessionHasNoErrors();
        }
    }

    public function test_failed_database_update_removes_new_upload_and_keeps_original(): void
    {
        Storage::fake('local');Storage::disk('local')->put('employees/photo/original.jpg','old');
        $employee=Employee::create($this->payload()+['branch_store_id'=>1,'photo_path'=>'employees/photo/original.jpg']);
        Schema::drop('face_attendance_employees');
        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->actor())->put('/employees/'.$employee->id,$this->payload()+['photo'=>UploadedFile::fake()->image('new.jpg')]);
            $this->fail('Missing profile table should roll back the update.');
        } catch (\Illuminate\Database\QueryException $error) {
            $this->assertSame('employees/photo/original.jpg',$employee->fresh()->photo_path);
            $this->assertSame(['employees/photo/original.jpg'],Storage::disk('local')->allFiles('employees'));
        }
    }

    public function test_employment_migration_is_repeatable_and_preserves_legacy_data(): void
    {
        $employee=Employee::create($this->payload()+['branch_store_id'=>1]);
        $migration=new \AddEmploymentDetailsToEmployees;$migration->up();$migration->up();$migration->down();
        $employee->refresh();
        $this->assertSame('Kasir',$employee->position);
        $this->assertNull($employee->position_category);
        $this->assertNull($employee->photo_path);
        $this->assertNull($employee->employment_start_date);
    }

    public function test_pt_can_manage_employees_only_after_explicit_owner_grant(): void
    {
        require_once database_path('migrations/2026_11_10_000001_create_role_feature_permissions.php');(new \CreateRoleFeaturePermissions)->up();
        require_once database_path('migrations/2026_11_13_000003_add_crud_to_role_feature_permissions.php');(new \AddCrudToRoleFeaturePermissions)->up();
        $pt=$this->actor('PT');
        $this->actingAs($pt)->post('/employees',$this->payload())->assertForbidden();
        DB::table('role_feature_permissions')->insert(['branch_store_id'=>1,'role'=>'PT','feature_key'=>'employees',
            'is_allowed'=>true,'can_create'=>true,'can_read'=>true,'can_update'=>true,'can_delete'=>true]);
        $this->post('/employees',$this->payload())->assertSessionHasNoErrors()->assertRedirect();
        $employee=Employee::firstOrFail();
        $this->get('/employees')->assertOk()->assertSee('Pegawai baru');
        $this->put('/employees/'.$employee->id,array_merge($this->payload(),['full_name'=>'Updated by PT']))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Updated by PT',$employee->fresh()->full_name);
        $pt->branchStore->face_enrollment_enabled=false;
        $this->get('/employees')->assertNotFound();
        $pt->branchStore->face_enrollment_enabled=true;
        $this->delete('/employees/'.$employee->id)->assertRedirect();
        $this->assertSoftDeleted('employees',['id'=>$employee->id]);
    }

    public function test_birthday_can_be_saved_edited_and_cleared(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-11-05 10:00:00','Asia/Jakarta'));
        $this->actingAs($this->actor())->post('/employees',$this->payload()+['born'=>'1995-11-05'])->assertRedirect()->assertSessionHasNoErrors();
        $employee=Employee::firstOrFail();$this->assertEquals('1995-11-05',$employee->born->format('Y-m-d'));
        $this->get('/employees/'.$employee->id.'/edit')->assertOk()->assertSee('1995-11-05');
        $this->put('/employees/'.$employee->id,$this->payload()+['born'=>'1995-12-01'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals('1995-12-01',$employee->fresh()->born->format('Y-m-d'));
        $this->put('/employees/'.$employee->id,$this->payload()+['born'=>''])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($employee->fresh()->born);
    }
    public function test_birthday_rejects_invalid_dates_and_future_dates(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-11-05 10:00:00','Asia/Jakarta'));
        $this->actingAs($this->actor());
        foreach(['2026-11-06','2001-02-29','not-a-date','31/12/2000'] as $born) {
            $this->postJson('/employees',$this->payload()+['born'=>$born])->assertStatus(422)->assertJsonValidationErrors('born');
        }
        $this->assertDatabaseCount('employees',0);
    }
    public function test_birthday_alerts_cover_all_active_branch_employees_independent_of_search_and_page(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-31 10:00:00','Asia/Jakarta'));
        foreach([
            ['name'=>'Birthday Today','born'=>'1990-12-31','branch'=>1,'active'=>1,'deleted'=>null],
            ['name'=>'Birthday Tomorrow','born'=>'1990-01-01','branch'=>1,'active'=>1,'deleted'=>null],
            ['name'=>'Birthday Two Days','born'=>'1990-01-02','branch'=>1,'active'=>1,'deleted'=>null],
            ['name'=>'Outside Window','born'=>'1990-01-03','branch'=>1,'active'=>1,'deleted'=>null],
            ['name'=>'Inactive Birthday','born'=>'1990-12-31','branch'=>1,'active'=>0,'deleted'=>null],
            ['name'=>'Other Branch Birthday','born'=>'1990-12-31','branch'=>2,'active'=>1,'deleted'=>null],
            ['name'=>'Deleted Birthday','born'=>'1990-12-31','branch'=>1,'active'=>1,'deleted'=>'2026-12-01'],
            ['name'=>'Unknown Birthday','born'=>null,'branch'=>1,'active'=>1,'deleted'=>null],
        ] as $i=>$row) {
            DB::table('employees')->insert(['employee_code'=>'E'.$i,'full_name'=>$row['name'],'born'=>$row['born'],
                'branch_store_id'=>$row['branch'],'is_active'=>$row['active'],'deleted_at'=>$row['deleted']]);
        }
        $response=$this->actingAs($this->actor())->get('/employees?search=no-matching-name&per_page=10&page=2')->assertOk();
        $response->assertViewHas('birthdayMessages',function($messages) {
            return array_values($messages[0])===['Birthday Today'] && array_values($messages[1])===['Birthday Tomorrow']
                && array_values($messages[2])===['Birthday Two Days'];
        });
        $response->assertSee('Hari ini ulang tahun')->assertSee('Birthday Today')->assertSee('Besok ulang tahun')
            ->assertSee('Birthday Tomorrow')->assertSee('Birthday Two Days')->assertDontSee('Inactive Birthday')
            ->assertDontSee('Other Branch Birthday')->assertDontSee('Deleted Birthday')->assertDontSee('Outside Window');
    }
    public function test_leap_day_birthdays_and_escaped_employee_names(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2027-02-28 10:00:00','Asia/Jakarta'));
        $employee=Employee::create(array_merge($this->payload(),['full_name'=>'<script>alert(1)</script>','born'=>'2000-02-29','branch_store_id'=>1]));
        $this->actingAs($this->actor())->get('/employees?search=missing')->assertOk()->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;',false)
            ->assertDontSee('<script>alert(1)</script>',false)->assertViewHas('birthdayMessages',function($messages) use($employee) { return isset($messages[1][$employee->id]); });
        $this->travelTo(\Carbon\Carbon::parse('2028-02-28 10:00:00','Asia/Jakarta'));
        $this->get('/employees')->assertOk()->assertViewHas('birthdayMessages',function($messages) use($employee) { return isset($messages[1][$employee->id]); });
        $this->travelTo(\Carbon\Carbon::parse('2028-03-01 10:00:00','Asia/Jakarta'));
        $this->get('/employees')->assertOk()->assertViewHas('birthdayMessages',[0=>[],1=>[],2=>[]]);
    }
    public function test_birthday_migration_is_repeatable_and_preserves_existing_employee(): void
    {
        $employee=Employee::create($this->payload()+['branch_store_id'=>1]);
        $migration=new \AddBornToEmployees;$migration->up();$migration->up();$migration->down();
        $this->assertNull($employee->fresh()->born);
        $this->assertDatabaseCount('employees',1);
    }
    public function test_migration_can_create_profiles_on_database_without_attendance_tables(): void
    {
        Schema::drop('face_attendance_employees');
        $migration=new \CreateIndependentEmployees;$migration->up();$migration->up();
        $this->assertTrue(Schema::hasTable('face_attendance_employees'));
        $this->assertTrue(Schema::hasColumn('face_attendance_employees','source_employee_id'));
        $this->assertDatabaseCount('employees',0);
        $this->assertDatabaseCount('face_attendance_employees',0);
    }
    public function test_migration_keeps_old_profiles_unlinked_and_is_repeatable(): void
    {
        DB::table('face_attendance_employees')->insert(['source_user_id'=>99,'employee_code'=>'USER-99','name'=>'Historical','department'=>'Legacy','face_embedding'=>'[1]']);
        $migration=new \CreateIndependentEmployees;$migration->up();$migration->up();$migration->down();
        $this->assertDatabaseCount('employees',0);
        $this->assertDatabaseHas('face_attendance_employees',['source_user_id'=>99,'source_employee_id'=>null,'face_embedding'=>'[1]']);
        $this->assertDatabaseCount('users',1);
    }

    public function test_employee_details_keep_schedule_access_and_protect_other_branches(): void
    {
        $employee=Employee::create($this->payload()+['branch_store_id'=>1]);
        $this->actingAs($this->actor())->get('/employees')->assertOk()->assertSee(route('employees.show',$employee->id),false)->assertSee(route('employee-schedules.calendar',$employee->id),false);
        $this->get('/employees/'.$employee->id)->assertOk()->assertSee('Detail Employee')->assertDontSee('Pendaftaran Wajah');
        $employee->update(['branch_store_id'=>2,'is_active'=>true]);
        $this->get('/employees/'.$employee->id)->assertNotFound();
        $employee->update(['all_branch'=>true]);
        $this->get('/employees/'.$employee->id)->assertOk();
    }

    private function positionMigration()
    {
        $migration=require database_path('migrations/2026_11_14_000002_create_employee_position_categories.php');$migration->up();return $migration;
    }
    public function test_position_category_crud_is_used_by_employee_forms_and_preserves_existing_values(): void
    {
        $migration=$this->positionMigration();
        $this->assertDatabaseCount('employee_position_categories',4);
        $this->actingAs($this->actor())->get('/employee-positions')->assertOk()->assertSee('Kategori Jabatan')->assertSee('Finance');
        $this->post('/employee-positions',['code'=>'security','name'=>'Security','is_active'=>1])->assertSessionHasNoErrors()->assertRedirect(route('employee-positions.index'));
        $category=DB::table('employee_position_categories')->where('code','SECURITY')->first();$this->assertNotNull($category);
        $this->get('/employees')->assertOk()->assertSee('Security');
        $this->post('/employees',$this->payload()+['position_category'=>'SECURITY'])->assertSessionHasNoErrors();
        $employee=Employee::first();$this->assertSame('SECURITY',$employee->position_category);
        $this->put('/employee-positions/'.$category->id,['name'=>'Petugas Keamanan','is_active'=>1])->assertSessionHasNoErrors();
        $migration->up();$this->assertSame('Petugas Keamanan',DB::table('employee_position_categories')->where('id',$category->id)->value('name'));
        $this->get('/employees/'.$employee->id)->assertOk()->assertSee('Petugas Keamanan');
        $this->delete('/employee-positions/'.$category->id)->assertSessionHasErrors('category');
        $this->put('/employee-positions/'.$category->id,['name'=>'Petugas Keamanan','is_active'=>0])->assertSessionHasNoErrors();
        $this->postJson('/employees',array_merge($this->payload(),['employee_code'=>'NEW','position_category'=>'SECURITY']))->assertStatus(422)->assertJsonValidationErrors('position_category');
        $this->put('/employees/'.$employee->id,array_merge($this->payload(),['full_name'=>'Updated','position_category'=>'SECURITY']))->assertSessionHasNoErrors();
        $this->get('/employees')->assertSee('Petugas Keamanan (Nonaktif)');
        $this->put('/employees/'.$employee->id,array_merge($this->payload(),['position_category'=>'PT']))->assertSessionHasNoErrors();
        $this->delete('/employee-positions/'.$category->id)->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('employee_position_categories',['id'=>$category->id]);
    }
    public function test_position_migration_retains_legacy_categories_and_used_categories_cannot_be_deleted(): void
    {
        $employee=Employee::create($this->payload()+['branch_store_id'=>2,'position_category'=>'LEGACY']);$employee->delete();
        $migration=$this->positionMigration();$migration->up();
        $this->assertDatabaseHas('employee_position_categories',['code'=>'LEGACY','name'=>'LEGACY']);
        $category=DB::table('employee_position_categories')->where('code','LEGACY')->first();
        $this->actingAs($this->actor())->delete('/employee-positions/'.$category->id)->assertSessionHasErrors('category');
        $this->putJson('/employee-positions/'.$category->id,['code'=>'RENAME','name'=>'Legacy renamed','is_active'=>1])->assertStatus(422);
        $this->assertDatabaseHas('employees',['id'=>$employee->id,'position_category'=>'LEGACY']);
    }
    public function test_position_category_validation_and_branch_gate(): void
    {
        $this->get('/employee-positions')->assertRedirect(route('login'));
        $this->actingAs($this->actor())->get('/employee-positions')->assertStatus(503);
        $this->positionMigration();
        $this->postJson('/employee-positions',['code'=>'PT','name'=>'Duplicate','is_active'=>1])->assertStatus(422);
        $this->postJson('/employee-positions',['code'=>'INVALID CODE','name'=>'Invalid','is_active'=>1])->assertStatus(422);
        foreach (['CS','FINANCE','PT'] as $role) $this->actingAs($this->actor($role))->get('/employee-positions')->assertForbidden();
        $this->actingAs($this->actor('HRD'))->get('/employee-positions')->assertOk();
        $this->view('admin.includes.sidebar')->assertSee(route('employee-positions.index'),false);
        $actor=$this->actor();$actor->branchStore->face_enrollment_enabled=false;
        $this->actingAs($actor)->get('/employee-positions')->assertNotFound();
        $this->postJson('/employee-positions',['code'=>'DENIED','name'=>'Denied','is_active'=>1])->assertNotFound();
        $this->view('admin.includes.sidebar')->assertDontSee(route('employee-positions.index'),false);
    }
    public function test_position_category_crud_respects_granular_permissions(): void
    {
        $this->positionMigration();
        require_once database_path('migrations/2026_11_10_000001_create_role_feature_permissions.php');(new \CreateRoleFeaturePermissions)->up();
        require_once database_path('migrations/2026_11_13_000003_add_crud_to_role_feature_permissions.php');(new \AddCrudToRoleFeaturePermissions)->up();
        DB::table('role_feature_permissions')->insert(['branch_store_id'=>1,'role'=>'FINANCE','feature_key'=>'attendance_positions','is_allowed'=>1,
            'can_read'=>1,'can_create'=>0,'can_update'=>1,'can_delete'=>0]);
        $id=DB::table('employee_position_categories')->where('code','CS')->value('id');
        $this->actingAs($this->actor('FINANCE'))->get('/employee-positions')->assertOk()->assertDontSee('+ Tambah Jabatan')->assertSee('Ubah');
        $this->postJson('/employee-positions',['code'=>'DENIED','name'=>'Denied','is_active'=>1])->assertForbidden();
        $this->put('/employee-positions/'.$id,['name'=>'Customer Service','is_active'=>1])->assertSessionHasNoErrors();
        $this->deleteJson('/employee-positions/'.$id)->assertForbidden();
        $this->assertDatabaseHas('employee_position_categories',['id'=>$id,'name'=>'Customer Service']);
    }

    public function test_employment_duration_uses_calendar_units_and_stops_at_resignation(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-11-13 10:00:00','Asia/Jakarta'));
        foreach ([
            ['2025-09-10',null,'1 tahun 2 bulan 3 hari'],
            ['2026-09-10',null,'2 bulan 3 hari'],
            ['2026-11-10',null,'3 hari'],
            ['2026-11-13',null,'0 hari'],
            ['2025-11-13',null,'1 tahun 0 hari'],
            ['2025-09-10','2026-11-01','1 tahun 1 bulan 22 hari'],
            ['2026-11-10','2026-12-01','3 hari'],
            ['2026-12-01',null,'-'],
            [null,null,'-'],
        ] as [$start,$resign,$expected]) {
            $employee=new Employee(['employment_start_date'=>$start,'resign_date'=>$resign]);
            $this->assertSame($expected,$employee->employment_duration);
        }
        Employee::create($this->payload()+['branch_store_id'=>1,'employment_start_date'=>'2025-09-10']);
        $this->actingAs($this->actor())->get('/employees')->assertOk()->assertSee('Lama kerja:')->assertSee('1 tahun 2 bulan 3 hari');
    }
}
