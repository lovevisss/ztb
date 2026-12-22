<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BudgetIndicatorSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('database.connections.school_source', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]);
        DB::purge('school_source');
        Schema::connection('school_source')->create('t_ejxyybt_jfdmb', function (Blueprint $table) {
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->string('charge_name')->nullable();
            $table->string('charge_sno')->nullable();
            $table->string('departcode')->nullable();
            $table->string('departname')->nullable();
            $table->string('validity')->nullable();
        });
    }

    public function test_sync_maps_school_codes_and_preserves_legacy_rows(): void
    {
        DB::table('budget_indicators')->insert([
            'source_id' => '7', 'code' => '13100', 'name' => '旧库经费',
            'status' => '1', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::connection('school_source')->table('t_ejxyybt_jfdmb')->insert([
            ['code' => ' 1SKT90131001 ', 'name' => ' 项目一   ', 'charge_name' => ' 张老师 ',
                'departcode' => '0031', 'departname' => ' 金融学院 ', 'validity' => 'Y'],
            ['code' => '2SKT90131002', 'name' => '项目二', 'charge_name' => null,
                'departcode' => null, 'departname' => null, 'validity' => 'N'],
        ]);

        $this->artisan('procurement:sync-budgets')->assertExitCode(0);
        $this->assertDatabaseHas('budget_indicators', [
            'source_id' => 'school_source:1SKT90131001', 'source' => 'school_source',
            'code' => '1SKT90131001', 'name' => '项目一', 'director' => '张老师',
            'department_code' => '0031', 'department_name' => '金融学院',
            'status' => '1', 'available_cents' => null,
        ]);
        $this->assertDatabaseHas('budget_indicators', ['source_id' => 'school_source:2SKT90131002', 'status' => '0']);
        $this->assertDatabaseHas('budget_indicators', ['source_id' => '7', 'source' => 'legacy_purchase']);
        $this->artisan('procurement:sync-budgets')->assertExitCode(0);
        $this->assertDatabaseCount('budget_indicators', 3);

        $user = User::factory()->create();
        $this->actingAs($user)->getJson(route('procurement.budgets.index', ['q' => '13100']))
            ->assertOk()->assertJsonPath('source_total', 2)->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.code', '1SKT90131001');
        $this->actingAs($user)->getJson(route('procurement.budgets.index', ['department' => '0031', 'status' => '1']))
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.department_name', '金融学院');
        $this->actingAs($user)->getJson(route('procurement.budgets.index', ['status' => '0']))
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.code', '2SKT90131002');
    }

    public function test_removed_school_code_becomes_inactive_without_deleting_its_row(): void
    {
        $source = DB::connection('school_source')->table('t_ejxyybt_jfdmb');
        $source->insert([
            ['code' => 'A', 'name' => '经费A', 'validity' => 'Y'],
            ['code' => 'B', 'name' => '经费B', 'validity' => 'Y'],
        ]);
        $this->artisan('procurement:sync-budgets')->assertExitCode(0);
        $source->where('code', 'A')->delete();
        $this->artisan('procurement:sync-budgets')->assertExitCode(0);

        $this->assertDatabaseHas('budget_indicators', ['source_id' => 'school_source:A', 'status' => '0']);
        $this->assertDatabaseHas('budget_indicators', ['source_id' => 'school_source:B', 'status' => '1']);
    }

    public function test_empty_or_unavailable_source_does_not_modify_local_data(): void
    {
        DB::table('budget_indicators')->insert([
            'source_id' => 'school_source:existing', 'source' => 'school_source',
            'code' => 'existing', 'name' => '已有经费', 'status' => '1',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->artisan('procurement:sync-budgets')->assertExitCode(1);
        $this->assertDatabaseHas('budget_indicators', ['source_id' => 'school_source:existing', 'status' => '1']);

        Schema::connection('school_source')->drop('t_ejxyybt_jfdmb');
        $this->artisan('procurement:sync-budgets')->assertExitCode(1);
        $this->assertDatabaseHas('budget_indicators', ['source_id' => 'school_source:existing', 'status' => '1']);
    }

    public function test_only_system_admin_can_view_and_run_sync_and_failures_are_reported(): void
    {
        $user = User::factory()->create();
        $show = route('admin.budget-indicators.index');
        $sync = route('admin.budget-indicators.sync');
        $this->actingAs($user)->get($show)->assertForbidden();
        $this->post($sync)->assertForbidden();
        $this->post('/procurement/budgets/sync')->assertNotFound();

        DB::table('role_user')->insert([
            'user_id' => $user->id,
            'role_id' => DB::table('roles')->where('code', 'procurement_manager')->value('id'),
        ]);
        $this->actingAs($user->fresh())->get($show)->assertForbidden();
        $this->post($sync)->assertForbidden();

        $admin = User::factory()->create(['school_account' => 'A001']);
        DB::table('role_user')->insert([
            'user_id' => $admin->id,
            'role_id' => DB::table('roles')->where('code', 'system_admin')->value('id'),
        ]);
        $this->actingAs($admin)->get($show)->assertInertia(fn ($page) => $page
            ->component('admin/BudgetIndicators')->where('summary.lastSyncedAt', null));
        $this->from($show)->post($sync)->assertRedirect($show)->assertSessionHasErrors('budget_sync');

        DB::connection('school_source')->table('t_ejxyybt_jfdmb')->insert([
            'code' => 'A', 'name' => '新经费', 'validity' => 'Y', 'charge_sno' => 'A001', 'charge_name' => '李老师',
        ]);
        $lock = Cache::lock('procurement:sync-budgets', 60);
        $this->assertTrue($lock->get());
        $this->post($sync)->assertSessionHasErrors('budget_sync');
        $this->artisan('procurement:sync-budgets')->assertExitCode(2);
        $this->assertDatabaseCount('budget_indicators', 0);
        $lock->release();
        $this->post($sync)->assertRedirect($show)->assertSessionHasNoErrors()
            ->assertSessionHas('status', '同步完成，新增 1 条，更新 0 条，停用 0 条。');
        $this->assertDatabaseHas('operation_records', ['action' => 'budget_synced']);
        $this->get($show.'?q=李老师')->assertInertia(fn ($page) => $page
            ->where('summary.total', 1)->where('summary.active', 1)->where('summary.unresolved', 0)
            ->where('listing.total', 1)->where('listing.data.0.resolved', true)
            ->where('listing.data.0.charge_sno', 'A001'));
    }

    public function test_director_accounts_are_matched_individually_and_errors_count_once_per_indicator(): void
    {
        $admin = User::factory()->create(['school_account' => '20140508']);
        DB::table('role_user')->insert([
            'user_id' => $admin->id,
            'role_id' => DB::table('roles')->where('code', 'system_admin')->value('id'),
        ]);
        User::factory()->create(['school_account' => '20020075']);
        User::factory()->create(['school_account' => '001']);
        User::factory()->create(['school_account' => 'OFF', 'is_active' => false]);
        foreach ([
            ['A', '甲,乙', '20140508,20020075'],
            ['B', '乙，甲', '20020075， 20140508'],
            ['C', '甲,,甲,丙', ' 20140508 , ,20140508，　001 '],
            ['D', '甲,丁', '20140508,OFF'],
            ['E', '多人', 'UNKNOWN,OFF'],
            ['F', null, ' ,， '],
            ['G', null, null],
        ] as [$code, $director, $accounts]) {
            DB::table('budget_indicators')->insert([
                'source_id' => $code, 'source' => 'school_source', 'code' => $code, 'name' => $code,
                'director' => $director, 'charge_sno' => $accounts, 'status' => '1',
            ]);
        }

        $this->actingAs($admin)->get(route('admin.budget-indicators.index'))->assertInertia(fn ($page) => $page
            ->where('summary.unresolved', 4)
            ->where('listing.data.0.resolved', true)
            ->where('listing.data.0.directors', [
                ['name' => '甲', 'account' => '20140508', 'resolved' => true],
                ['name' => '乙', 'account' => '20020075', 'resolved' => true],
            ])
            ->where('listing.data.1.resolved', true)
            ->where('listing.data.1.directors.0.account', '20020075')
            ->where('listing.data.2.resolved', true)->has('listing.data.2.directors', 2)
            ->where('listing.data.2.directors.1.name', '丙')->where('listing.data.2.directors.1.account', '001')
            ->where('listing.data.3.resolved', false)->where('listing.data.3.directors.0.resolved', true)
            ->where('listing.data.3.directors.1.resolved', false)
            ->where('listing.data.4.directors.0.name', null)
            ->where('listing.data.5.directors', [])->where('listing.data.6.directors', []));
        $this->get(route('approval-assignees.index'))->assertInertia(fn ($page) => $page
            ->where('budgetIndicatorSummary.unresolved', 4));

        $this->actingAs(User::factory()->create())->getJson(route('procurement.budgets.index'))
            ->assertOk()->assertJsonMissingPath('data.0.charge_sno')->assertJsonMissingPath('data.0.directors');
    }

    public function test_sync_counts_changes_once_and_keeps_application_snapshots(): void
    {
        $source = DB::connection('school_source')->table('t_ejxyybt_jfdmb');
        $source->insert([
            ['code' => 'A', 'name' => '旧名称', 'validity' => 'Y'],
            ['code' => 'B', 'name' => '经费B', 'validity' => 'Y'],
            ['code' => 'C', 'name' => '经费C', 'validity' => 'Y'],
        ]);
        $this->artisan('procurement:sync-budgets')->assertSuccessful();
        $id = DB::table('budget_indicators')->where('code', 'A')->value('id');
        $user = User::factory()->create();
        $department = DB::table('departments')->insertGetId(['name' => '测试部门']);
        foreach (['draft', 'submitted', 'archived'] as $status) {
            $application = DB::table('procurement_applications')->insertGetId([
                'applicant_id' => $user->id, 'department_id' => $department, 'status' => $status, 'title' => '项目',
            ]);
            DB::table('procurement_budget_allocations')->insert([
                'application_id' => $application, 'budget_indicator_id' => $id,
                'code' => 'A', 'name' => '旧名称', 'amount_cents' => 100,
            ]);
        }
        (clone $source)->where('code', 'A')->update([
            'name' => '新名称', 'charge_sno' => '002', 'charge_name' => '李老师', 'departcode' => '001', 'departname' => '新部门',
        ]);
        (clone $source)->where('code', 'B')->delete();
        (clone $source)->where('code', 'C')->update(['validity' => 'N']);
        $source->insert(['code' => 'D', 'name' => '经费D', 'validity' => 'Y']);
        $this->artisan('procurement:sync-budgets')->expectsOutput('同步完成，新增 1 条，更新 1 条，停用 2 条。')->assertSuccessful();
        $this->artisan('procurement:sync-budgets')->expectsOutput('同步完成，新增 0 条，更新 0 条，停用 0 条。')->assertSuccessful();
        $this->assertDatabaseHas('budget_indicators', ['id' => $id, 'charge_sno' => '002', 'name' => '新名称', 'department_name' => '新部门']);
        $this->assertSame(3, DB::table('procurement_budget_allocations')->whereNull('charge_sno')->where('name', '旧名称')->count());
        $this->actingAs($user)->getJson(route('procurement.budgets.index', ['q' => '经费D', 'selected' => [$id]]))
            ->assertJsonPath('total', 1)->assertJsonPath('selected.0.name', '新名称')->assertJsonMissingPath('selected.0.charge_sno');
        $source->insert(['code' => ' D ', 'name' => '重复', 'validity' => 'Y']);
        $this->artisan('procurement:sync-budgets')->assertFailed();
        $this->assertDatabaseHas('budget_indicators', ['code' => 'D', 'name' => '经费D']);
    }
}
