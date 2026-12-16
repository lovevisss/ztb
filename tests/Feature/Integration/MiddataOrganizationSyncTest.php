<?php

namespace Tests\Feature\Integration;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MiddataOrganizationSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('database.connections.school_source', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]);
        DB::purge('school_source');
        Schema::connection('school_source')->create('t_cx_xyxx', function (Blueprint $table) {
            $table->string('dwbm');
            $table->string('dwmc');
            $table->string('lsdwh')->nullable();
        });
        Schema::connection('school_source')->create('t_cx_zzqxryxx', function (Blueprint $table) {
            $table->string('xgh');
            $table->string('xm');
            $table->string('rylx');
            $table->string('dwbm');
            $table->string('dzyx')->nullable();
            $table->string('yddh')->nullable();
        });
    }

    public function test_department_sync_keeps_old_units_and_personnel_and_only_updates_names(): void
    {
        $id = DB::table('departments')->insertGetId(['external_code' => '100405', 'name' => '原学工', 'is_active' => false]);
        DB::table('departments')->insert(['external_code' => '100414', 'name' => '团委']);
        $user = User::factory()->create(['department_id' => $id, 'school_synced_at' => now()]);
        $source = DB::connection('school_source');
        $source->table('t_cx_xyxx')->insert([
            ['dwbm' => '100405', 'dwmc' => '学生工作部、校友工作办公室、人武部'],
            ['dwbm' => '100418', 'dwmc' => '学生工作部、人民武装部、团委'],
            ['dwbm' => '100419', 'dwmc' => '招生就业部、校友工作办公室、创业学院'],
        ]);
        $this->artisan('school:sync-departments')->assertSuccessful();
        $this->assertDatabaseHas('organization_sync_runs', ['departments_created' => 2, 'departments_updated' => 1]);
        $this->artisan('school:sync-departments')->assertSuccessful();
        $this->assertDatabaseHas('organization_sync_runs', ['departments_created' => 0, 'departments_updated' => 0]);
        $this->assertDatabaseCount('departments', 4);
        $this->assertDatabaseHas('departments', ['id' => $id, 'name' => '学生工作部、校友工作办公室、人武部', 'is_active' => false]);
        $this->assertDatabaseHas('departments', ['external_code' => '100414', 'is_active' => true]);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'department_id' => $id, 'is_active' => true]);
        $this->assertDatabaseCount('procurement_department_approvers', 0);
        $this->assertDatabaseCount('department_head_assignments', 0);
    }

    public function test_department_sync_requires_admin_and_records_failures_without_partial_import(): void
    {
        $user = User::factory()->create();
        $url = route('organization.sync-departments');
        $this->actingAs($user)->post($url)->assertForbidden();
        $this->assertDatabaseCount('organization_sync_runs', 0);
        DB::table('role_user')->insert([
            'user_id' => $user->id, 'role_id' => DB::table('roles')->where('code', 'system_admin')->value('id'),
        ]);
        $this->actingAs($user->fresh())->post($url)->assertSessionHasErrors('departments');
        $this->assertDatabaseHas('organization_sync_runs', [
            'actor_id' => $user->id, 'source' => 'middata_departments', 'status' => 'failed',
            'error' => '来源部门数据为空，已取消同步。',
        ]);
        $source = DB::connection('school_source')->table('t_cx_xyxx');
        $source->insert(['dwbm' => '100311', 'dwmc' => '数字贸易学院']);
        $this->post($url)->assertRedirect(route('organization.index'))->assertSessionHas('status');
        $this->assertDatabaseHas('organization_sync_runs', ['actor_id' => $user->id, 'departments_created' => 1]);
        $source->insert(['dwbm' => '100311', 'dwmc' => '重复部门']);
        $this->artisan('school:sync-departments')->assertFailed();
        $this->assertDatabaseHas('departments', ['external_code' => '100311', 'name' => '数字贸易学院']);
    }

    public function test_sync_is_repeatable_and_deactivates_people_leaving_the_feed(): void
    {
        $source = DB::connection('school_source');
        $source->table('t_cx_xyxx')->insert(['dwbm' => '100', 'dwmc' => '信息部']);
        $source->table('t_cx_zzqxryxx')->insert([
            ['xgh' => '001', 'xm' => '张老师', 'rylx' => '1', 'dwbm' => '100', 'dzyx' => 'same@example.edu.cn', 'yddh' => '13800138000'],
            ['xgh' => '002', 'xm' => '李老师', 'rylx' => '2', 'dwbm' => '900', 'dzyx' => 'same@example.edu.cn', 'yddh' => null],
        ]);

        $this->artisan('school:sync-organization')->assertExitCode(0);
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseHas('users', ['school_account' => '001', 'mobile_phone' => '13800138000']);
        $this->assertDatabaseHas('departments', ['external_code' => '900', 'name' => '未分配院系']);
        $this->assertDatabaseHas('users', ['school_account' => '002', 'email' => hash('sha256', '002').'@school.invalid']);
        $this->artisan('school:sync-organization')->assertExitCode(0);
        $this->assertDatabaseCount('users', 2);

        $source->table('t_cx_zzqxryxx')->where('xgh', '001')->update(['xm' => '张老师新', 'dwbm' => '900', 'yddh' => '13900139000']);
        $source->table('t_cx_zzqxryxx')->where('xgh', '002')->update(['rylx' => '3']);
        $this->artisan('school:sync-organization')->assertExitCode(0);
        $this->assertDatabaseHas('users', ['school_account' => '001', 'name' => '张老师新', 'mobile_phone' => '13900139000', 'is_active' => true]);
        $this->assertDatabaseHas('users', ['school_account' => '002', 'is_active' => false]);
        $this->assertDatabaseHas('organization_sync_runs', ['source' => 'middata', 'status' => 'success', 'people_count' => 1, 'deactivated_count' => 1]);
    }

    public function test_invalid_source_does_not_change_local_data_and_records_failure(): void
    {
        DB::connection('school_source')->table('t_cx_xyxx')->insert(['dwbm' => '100', 'dwmc' => '信息部']);
        DB::connection('school_source')->table('t_cx_zzqxryxx')->insert(['xgh' => '001', 'xm' => '张老师', 'rylx' => '1', 'dwbm' => 'missing']);

        $this->artisan('school:sync-organization')->assertExitCode(1);
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('departments', 0);
        $this->assertDatabaseHas('organization_sync_runs', ['source' => 'middata', 'status' => 'failed']);
    }

    public function test_unavailable_source_does_not_change_local_data(): void
    {
        config()->set('database.connections.school_source.database', 'Z:/missing/source.sqlite');
        DB::purge('school_source');

        $this->artisan('school:sync-organization')->assertExitCode(1);
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('departments', 0);
        $this->assertDatabaseHas('organization_sync_runs', ['source' => 'middata', 'status' => 'failed']);
    }
}
