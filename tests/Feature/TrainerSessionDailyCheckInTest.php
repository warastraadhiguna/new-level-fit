<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class TrainerSessionDailyCheckInTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->travelToJakarta('2026-12-16 10:00:00');

        Schema::create('branch_stores', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_payment_strict')->default(true);
        });
        Schema::create('members', function (Blueprint $table) {
            $table->id();
            $table->string('full_name');
            $table->string('card_number');
        });
        Schema::create('trainer_packages', function (Blueprint $table) {
            $table->id();
            $table->string('status')->nullable();
            $table->softDeletes();
        });
        Schema::create('trainer_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('member_id');
            $table->unsignedInteger('trainer_package_id')->default(1);
            $table->unsignedInteger('branch_store_id')->default(1);
            $table->boolean('is_pt_free')->default(false);
        });
        Schema::create('check_in_trainer_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('trainer_session_id');
            $table->unsignedInteger('branch_store_id')->nullable();
            $table->unsignedInteger('pt_id');
            $table->unsignedInteger('user_id');
            $table->dateTime('check_in_time');
            $table->dateTime('check_out_time')->nullable();
            $table->timestamps();
        });

        DB::table('branch_stores')->insert(['id' => 1]);
        DB::table('members')->insert([
            ['id' => 1, 'full_name' => 'Member A', 'card_number' => '1001'],
            ['id' => 2, 'full_name' => 'Member B', 'card_number' => '1002'],
        ]);
        DB::table('trainer_packages')->insert([['id' => 1, 'status' => null], ['id' => 2, 'status' => 'LGT']]);
        DB::table('trainer_sessions')->insert([
            ['id' => 1, 'member_id' => 1],
            ['id' => 2, 'member_id' => 1],
            ['id' => 3, 'member_id' => 2],
        ]);

        $owner = new User(['role' => 'OWNER', 'branch_store_id' => 1]);
        $owner->id = 1;
        $this->actingAs($owner);
    }

    public function test_scan_and_list_button_share_the_daily_limit(): void
    {
        $this->stubEligiblePackage(1, 1);
        $scanUrl = route('trainer-session-check-in.store');
        $listUrl = route('trainer-session.index');
        $packageUrl = route('PTSecondCheckIn', 1);

        $this->post($scanUrl, ['card_number' => '1001'])->assertOk()
            ->assertViewHas('message', 'Trainer Session Checked In Successfully');
        $this->get($packageUrl)->assertOk()->assertViewHas('message', 'Duplicate scan ignored');
        $this->assertDatabaseHas('check_in_trainer_sessions', ['trainer_session_id' => 1, 'check_out_time' => null]);

        $this->travelToJakarta('2026-12-16 11:00:00');
        $this->get($packageUrl)->assertOk()->assertViewHas('message', 'Trainer Session Checked Out Successfully');
        $this->assertDatabaseHas('check_in_trainer_sessions', [
            'trainer_session_id' => 1, 'check_out_time' => '2026-12-16 11:00:00',
        ]);

        $this->travelToJakarta('2026-12-16 16:00:00');
        $message = ['pt_session' => 'Member A sudah melakukan PT Session hari ini.'];
        $this->from($scanUrl)->post($scanUrl, ['card_number' => '1001'])
            ->assertRedirect($scanUrl)->assertSessionHasErrors($message);
        $this->from($listUrl)->get(route('PTSecondCheckIn', 2))
            ->assertRedirect($listUrl)->assertSessionHasErrors($message);
        $this->assertDatabaseCount('check_in_trainer_sessions', 1);

        $this->travelToJakarta('2026-12-17 00:00:00');
        $this->post($scanUrl, ['card_number' => '1001'])->assertOk()
            ->assertViewHas('message', 'Trainer Session Checked In Successfully');
        $this->assertDatabaseCount('check_in_trainer_sessions', 2);
    }

    public function test_completed_session_is_reported_even_without_an_eligible_package(): void
    {
        $this->recordCheckIn(1, '2026-12-16 09:00:00', '2026-12-16 09:45:00');

        $this->postJson(route('trainer-session-check-in.store'), ['card_number' => '1001'])
            ->assertStatus(422)->assertJsonValidationErrors('pt_session');
        $this->getJson(route('PTSecondCheckIn', 1))
            ->assertStatus(422)->assertJsonPath('errors.pt_session.0', 'Member A sudah melakukan PT Session hari ini.');
        $this->assertDatabaseCount('check_in_trainer_sessions', 1);
    }

    public function test_an_open_session_blocks_a_second_package_for_the_same_member(): void
    {
        $this->recordCheckIn(1, '2026-12-16 09:00:00');
        $this->stubEligiblePackage(2, 1);

        $this->getJson(route('PTSecondCheckIn', 2))->assertStatus(422)
            ->assertJsonPath('errors.pt_session.0', 'Member A masih check-in di paket PT lain. Selesaikan sesi tersebut terlebih dahulu.');
        $this->assertDatabaseCount('check_in_trainer_sessions', 1);
    }

    public function test_other_members_pt_free_and_lgt_do_not_block_regular_pt(): void
    {
        DB::table('trainer_sessions')->where('id', 1)->update(['is_pt_free' => true]);
        DB::table('trainer_sessions')->insert(['id' => 4, 'member_id' => 1, 'trainer_package_id' => 2]);
        foreach ([1, 3, 4] as $sessionId) {
            $this->recordCheckIn($sessionId, '2026-12-16 09:00:00', '2026-12-16 09:45:00');
        }
        $this->stubEligiblePackage(2, 1);

        $this->get(route('PTSecondCheckIn', 2))->assertOk()
            ->assertViewHas('message', 'Trainer Session Checked In Successfully');
        $this->assertDatabaseCount('check_in_trainer_sessions', 4);
    }

    private function travelToJakarta(string $timestamp): void
    {
        $this->travelTo(Carbon::parse($timestamp, 'Asia/Jakarta'));
    }

    private function recordCheckIn(int $sessionId, string $checkIn, ?string $checkOut = null): void
    {
        DB::table('check_in_trainer_sessions')->insert([
            'trainer_session_id' => $sessionId,
            'pt_id' => 1,
            'user_id' => 1,
            'check_in_time' => $checkIn,
            'check_out_time' => $checkOut,
        ]);
    }

    private function stubEligiblePackage(int $sessionId, int $memberId): void
    {
        // Only the existing MySQL-specific eligibility queries are stubbed; the state changes use SQLite.
        $database = Mockery::mock(DB::getFacadeRoot());
        $database->shouldReceive('select')->with(Mockery::on(function ($sql) {
            return strpos($sql, 'FROM members AS mbr') !== false;
        }))->andReturn([(object) array_merge(array_fill_keys([
            'photos', 'nickname', 'phone_number', 'member_code', 'gender', 'born',
            'email', 'ig', 'emergency_contact', 'address', 'check_out_time',
            'current_check_in_trainer_sessions_id',
        ], null), [
            'id' => $sessionId, 'member_id' => $memberId, 'member_name' => 'Member A',
            'trainer_id' => 1, 'leave_day_status' => 'No Leave Days', 'payment_summary' => 100,
            'ts_package_price' => 100, 'ts_admin_price' => 0, 'package_name' => 'PT',
            'days' => 30, 'start_date' => '2026-12-01', 'expired_date' => '2026-12-31',
        ])]);
        $database->shouldReceive('select')->with(Mockery::on(function ($sql) {
            return strpos($sql, 'from members as mbr') !== false;
        }))->andReturn([(object) ['is_all_club' => '1']]);
        DB::swap($database);
    }
}
