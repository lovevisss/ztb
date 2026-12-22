<?php

namespace Tests\Feature\Procurement;

use App\Models\ProcurementApplication;
use App\Models\User;
use App\Services\ApprovalWorkflow;
use App\Services\TenderRequirements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SelfPurchaseSectionsTest extends TestCase
{
    use RefreshDatabase;

    private function department(string $name): int
    {
        return DB::table('departments')->insertGetId(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function assign(User $user, string $role): void
    {
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => DB::table('roles')->where('code', $role)->value('id')]);
    }

    private function setupPeople(): array
    {
        $department = $this->department('会计学院');
        $responsible = $this->department('信息技术部、实验室建设管理办公室');
        $applicant = User::factory()->create(['department_id' => $department]);
        $head = User::factory()->create(['department_id' => $department, 'school_account' => 'SELF-HEAD']);
        $responsibleHead = User::factory()->create(['department_id' => $responsible]);
        $manager = User::factory()->create(['department_id' => $department]);
        $finance = User::factory()->create(['department_id' => $department]);
        $assetManager = User::factory()->create(['department_id' => $department]);
        $assetHead = User::factory()->create(['department_id' => $department]);
        $leader = User::factory()->create(['department_id' => $department]);
        foreach (compact('head', 'responsibleHead', 'manager', 'finance', 'assetManager', 'assetHead') as $name => $person) {
            $this->assign($person, match ($name) {
                'head', 'responsibleHead' => 'department_head',
                'manager' => 'procurement_manager',
                'finance' => 'finance',
                'assetManager' => 'asset_manager',
                'assetHead' => 'asset_head',
            });
        }
        DB::table('procurement_department_approvers')->insert([
            'department_id' => $department, 'supervising_leader_id' => $leader->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $indicator = DB::table('budget_indicators')->insertGetId([
            'source_id' => 'self-test', 'charge_sno' => 'SELF-HEAD', 'source' => 'school_source', 'code' => 'S001', 'name' => '测试经费',
            'status' => '1', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return compact('department', 'responsible', 'applicant', 'head', 'responsibleHead', 'manager', 'finance', 'assetManager', 'assetHead', 'leader', 'indicator');
    }

    private function draft(array $people, int $price, bool $furniture = false, bool $equipment = false, bool $hasResponsible = false, ?string $reason = '用于教学'): int
    {
        $this->actingAs($people['applicant'])->post(route('procurement.applications.sections.create'), [
            'section' => 'basic', 'title' => '设备采购', 'category' => '货物类', 'contact_phone' => '12345678901',
            'purchase_method' => '询价', 'is_special_purchase' => false, 'is_non_expenditure' => false,
            'has_usage_department' => false, 'procurement_requirements' => null, 'reason' => $reason,
            'responsible_department_id' => $hasResponsible ? $people['responsible'] : $people['department'],
            'reason_category' => '原设备损坏或已无法满足现有需求，需重新采购',
            'has_furniture' => $furniture, 'has_equipment_asset' => $equipment,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $id = (int) DB::table('procurement_applications')->max('id');
        $this->actingAs($people['applicant'])->post(route('procurement.applications.sections.update', $id), [
            'section' => 'items', 'items' => [['name' => '采购品', 'quantity' => 1, 'unit_price' => $price]],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($people['applicant'])->post(route('procurement.applications.sections.update', $id), [
            'section' => 'budget', 'allocations' => [['budget_indicator_id' => $people['indicator'], 'amount' => $price]],
        ])->assertRedirect()->assertSessionHasNoErrors();

        return $id;
    }

    public function test_policy_and_form_use_same_sections_and_mapped_department(): void
    {
        $people = $this->setupPeople();
        $this->actingAs($people['applicant'])->get(route('procurement.applications.create'))
            ->assertInertia(fn ($page) => $page->component('procurement/SelfPurchasePolicy'));
        $this->actingAs($people['applicant'])->get(route('procurement.applications.new-form'))
            ->assertInertia(fn ($page) => $page->component('procurement/TenderForm')->where('selfPurchase', true)
                ->where('responsibleDepartments.2.id', $people['responsible']));
    }

    public function test_asset_purchase_adds_asset_and_responsible_approvers(): void
    {
        $people = $this->setupPeople();
        $id = $this->draft($people, 1001, false, true, true);
        $this->actingAs($people['applicant'])->post(route('procurement.applications.sections.submit', $id))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(
            [$people['head']->id, $people['responsibleHead']->id, $people['assetManager']->id, $people['assetHead']->id, $people['manager']->id, $people['finance']->id],
            DB::table('approval_steps')->where('application_id', $id)->orderBy('position')->pluck('assignee_id')->all(),
        );
        $this->assertDatabaseHas('procurement_applications', ['id' => $id, 'purchase_type' => 'self_purchase', 'classification_threshold_cents' => 10_000_000]);
    }

    public function test_confirmed_budget_update_preserves_amount_and_routes_to_the_new_director(): void
    {
        $people = $this->setupPeople();
        $id = $this->draft($people, 10000);
        $newDirector = User::factory()->create(['school_account' => 'NEW-001']);
        $indicator = DB::table('budget_indicators')->where('id', $people['indicator']);
        $indicator->update(['name' => '新名称', 'director' => '新负责人', 'charge_sno' => 'NEW-001']);
        $page = $this->get(route('procurement.applications.edit', $id))->assertInertia(fn ($page) => $page
            ->missing('canSyncBudgets')->where('allocations.0.name', '测试经费')
            ->where('currentIndicators.0.name', '新名称'))->viewData('page')['props'];
        $payload = ['section' => 'budget', 'allocations' => [[
            'budget_indicator_id' => $people['indicator'], 'amount' => 10000,
            'version' => $page['allocations'][0]->version,
        ]]];
        $url = route('procurement.applications.sections.update', $id);
        $this->post($url, $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('procurement_budget_allocations', [
            'application_id' => $id, 'name' => '测试经费', 'director' => null, 'charge_sno' => 'SELF-HEAD',
        ]);

        $payload['allocations'][0]['version'] = $page['currentIndicators'][0]->version;
        $indicator->update(['charge_sno' => 'OTHER']);
        $this->post($url, $payload)->assertSessionHasErrors('allocations.0.budget_indicator_id');
        $this->assertDatabaseHas('procurement_budget_allocations', ['application_id' => $id, 'charge_sno' => 'SELF-HEAD']);
        $indicator->update(['charge_sno' => 'NEW-001']);
        $this->post($url, $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('procurement_budget_allocations', [
            'application_id' => $id, 'name' => '新名称', 'director' => '新负责人',
            'charge_sno' => 'NEW-001', 'amount_cents' => 1_000_000,
        ]);
        $this->post(route('procurement.applications.sections.submit', $id))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('approval_steps', [
            'application_id' => $id, 'role_code' => 'budget_director', 'assignee_id' => $newDirector->id,
        ]);
    }

    public function test_small_amount_and_method_boundaries_are_enforced(): void
    {
        $people = $this->setupPeople();
        $ordinary = $this->draft($people, 9999);
        $this->actingAs($people['applicant'])->post(route('procurement.applications.sections.submit', $ordinary))
            ->assertSessionHasErrors('items');
        $furniture = $this->draft($people, 200, true);
        $this->actingAs($people['applicant'])->post(route('procurement.applications.sections.submit', $furniture))
            ->assertSessionHasErrors('items');
        $this->actingAs($people['applicant'])->post(route('procurement.applications.sections.update', $ordinary), [
            'section' => 'basic', 'title' => '无效方式', 'category' => '货物类', 'contact_phone' => '123',
            'purchase_method' => '公开招标', 'is_special_purchase' => false, 'is_non_expenditure' => false,
            'has_usage_department' => false, 'responsible_department_id' => $people['department'],
            'reason_category' => '上述都不是，请自行列明', 'reason' => '项目需要', 'has_furniture' => false, 'has_equipment_asset' => false,
        ])->assertSessionHasErrors('purchase_method');
    }

    public function test_ten_thousand_is_allowed_without_assets_and_hundred_thousand_is_redirected(): void
    {
        $people = $this->setupPeople();
        $allowed = $this->draft($people, 10000);
        $this->actingAs($people['applicant'])->post(route('procurement.applications.sections.submit', $allowed))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(
            [$people['head']->id, $people['manager']->id, $people['finance']->id],
            DB::table('approval_steps')->where('application_id', $allowed)->orderBy('position')->pluck('assignee_id')->all(),
        );
        $tooLarge = $this->draft($people, 100000);
        $this->actingAs($people['applicant'])->post(route('procurement.applications.sections.submit', $tooLarge))
            ->assertSessionHasErrors('items');
        $this->assertDatabaseHas('procurement_applications', ['id' => $tooLarge, 'status' => 'draft']);
    }

    public function test_furniture_threshold_and_missing_approver_are_checked(): void
    {
        $people = $this->setupPeople();
        $furniture = $this->draft($people, 201, true);
        DB::table('role_user')->where('user_id', $people['assetManager']->id)->delete();
        $this->actingAs($people['applicant'])->post(route('procurement.applications.sections.submit', $furniture))
            ->assertSessionHasErrors('approvers');
        $this->assign($people['assetManager'], 'asset_manager');
        $this->actingAs($people['applicant'])->post(route('procurement.applications.sections.submit', $furniture))
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_other_users_and_tender_routes_cannot_change_self_purchase_draft(): void
    {
        $people = $this->setupPeople();
        $id = $this->draft($people, 10000);
        $other = User::factory()->create(['department_id' => $people['department']]);
        $this->actingAs($other)->post(route('procurement.applications.sections.update', $id), [
            'section' => 'items', 'items' => [],
        ])->assertForbidden();
        $this->actingAs($people['applicant'])->post(route('procurement.tenders.sections.update', $id), [
            'section' => 'items', 'items' => [],
        ])->assertForbidden();
        $this->actingAs($people['applicant'])->post(route('procurement.applications.sections.submit', $id))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($people['applicant'])->post(route('procurement.applications.sections.update', $id), [
            'section' => 'items', 'items' => [],
        ])->assertForbidden();
    }

    public function test_reason_is_required_only_on_submission_for_both_forms_and_legacy_requirements_are_optional(): void
    {
        $people = $this->setupPeople();
        foreach (['self_purchase', 'central_tender'] as $form) {
            $id = $this->draft($people, 10000, reason: null);
            DB::table('procurement_applications')->where('id', $id)->update([
                'application_form' => $form, 'reason' => null, 'procurement_requirements' => null,
            ]);
            if ($form === 'central_tender') {
                ProcurementApplication::findOrFail($id)->update([
                    'tender_requirements' => array_fill_keys(array_keys(TenderRequirements::LABELS), '实际填写'),
                ]);
                DB::table('procurement_line_items')->where('application_id', $id)->update(['unit_price_cents' => 10_000_000, 'total_cents' => 10_000_000]);
                DB::table('procurement_budget_allocations')->where('application_id', $id)->update(['amount_cents' => 10_000_000]);
            }
            $route = $form === 'self_purchase' ? 'procurement.applications.sections.submit' : 'procurement.tenders.sections.submit';
            $this->actingAs($people['applicant'])->post(route($route, $id))->assertSessionHasErrors('reason');
            $this->assertDatabaseHas('procurement_applications', ['id' => $id, 'status' => 'draft']);
            DB::table('procurement_applications')->where('id', $id)->update(['reason' => '教学设备更新']);
            $this->mock(ApprovalWorkflow::class, function ($mock) {
                $mock->shouldReceive('start')->once()->andReturnUsing(function ($application) {
                    $application->update(['status' => 'submitted']);
                });
            });
            $this->actingAs($people['applicant'])->post(route($route, $id))->assertRedirect()->assertSessionHasNoErrors();
            $this->assertDatabaseHas('procurement_applications', ['id' => $id, 'status' => 'submitted', 'procurement_requirements' => null]);
        }
    }

    public static function routingCases(): array
    {
        $cases = [];
        foreach (['none', 'asset', 'other'] as $department) {
            foreach ([[false, false], [true, false], [false, true], [true, true]] as [$furniture, $equipment]) {
                $cases[$department.'-'.(int) $furniture.(int) $equipment] = [$department, $furniture, $equipment];
            }
        }

        return $cases;
    }

    #[DataProvider('routingCases')]
    public function test_responsible_department_and_asset_routes(string $department, bool $furniture, bool $equipment): void
    {
        $people = $this->setupPeople();
        $id = $this->draft($people, 50000, $furniture, $equipment);
        $responsible = match ($department) {
            'asset' => $this->department('资产管理部、采购中心、经营发展中心'),
            'other' => $people['responsible'],
            default => null,
        };
        DB::table('procurement_applications')->where('id', $id)->update(['responsible_department_id' => $responsible ?? $people['department']]);
        $this->actingAs($people['applicant'])->post(route('procurement.applications.sections.submit', $id))->assertRedirect()->assertSessionHasNoErrors();
        $roles = ['department_head'];
        if ($department === 'other') {
            $roles[] = 'responsible_department';
        }
        if ($department === 'asset' || $furniture || $equipment) {
            array_push($roles, 'asset_manager', 'asset_head');
        }
        array_push($roles, 'procurement_manager', 'finance');
        $this->assertSame($roles, DB::table('approval_steps')->where('application_id', $id)->orderBy('position')->pluck('role_code')->all());
    }

    public static function leaderBoundaryCases(): array
    {
        return [[49999.99, false], [50000, false], [50000.01, true]];
    }

    #[DataProvider('leaderBoundaryCases')]
    public function test_leader_boundary_and_missing_mapping(float $amount, bool $needsLeader): void
    {
        $people = $this->setupPeople();
        $id = $this->draft($people, 50000);
        $cents = (int) round($amount * 100);
        DB::table('procurement_line_items')->where('application_id', $id)->update(['unit_price_cents' => $cents, 'total_cents' => $cents]);
        DB::table('procurement_budget_allocations')->where('application_id', $id)->update(['amount_cents' => $cents]);
        DB::table('procurement_department_approvers')->where('department_id', $people['department'])->delete();
        $response = $this->actingAs($people['applicant'])->post(route('procurement.applications.sections.submit', $id));
        if ($needsLeader) {
            $response->assertSessionHasErrors('approvers');
            $this->assertDatabaseMissing('approval_steps', ['application_id' => $id]);
            DB::table('procurement_department_approvers')->insert(['department_id' => $people['department'], 'supervising_leader_id' => $people['leader']->id]);
            $this->post(route('procurement.applications.sections.submit', $id))->assertRedirect()->assertSessionHasNoErrors();
        } else {
            $response->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertSame($needsLeader, DB::table('approval_steps')->where('application_id', $id)->where('role_code', 'supervising_leader')->exists());
    }

    public function test_directors_follow_allocation_order_and_only_distinct_people_receive_tasks(): void
    {
        $people = $this->setupPeople();
        $id = $this->draft($people, 40000);
        $allocations = [['budget_indicator_id' => $people['indicator'], 'amount' => 10000]];
        foreach (['D1', 'D2'] as $account) {
            User::factory()->create(['school_account' => $account, 'name' => $account]);
        }
        foreach (['D2', 'D1', 'D2'] as $i => $account) {
            $indicator = DB::table('budget_indicators')->insertGetId([
                'source_id' => 'fund-'.$i, 'source' => 'school_source', 'name' => '经费'.$i,
                'charge_sno' => $account, 'status' => '1',
            ]);
            $allocations[] = ['budget_indicator_id' => $indicator, 'amount' => 10000];
        }
        $this->post(route('procurement.applications.sections.update', $id), [
            'section' => 'budget', 'allocations' => $allocations,
        ])->assertSessionHasNoErrors();
        $this->post(route('procurement.applications.sections.submit', $id))->assertSessionHasNoErrors();
        $this->get(route('procurement.applications.show', $id))->assertInertia(fn ($page) => $page
            ->has('steps', 5)->has('flowSteps', 7)
            ->where('flowSteps.1.status', 'skipped')->where('flowSteps.1.reason', '与部门负责人为同一审批人，无需重复审批')
            ->where('flowSteps.2.assignee_name', 'D2')->where('flowSteps.3.assignee_name', 'D1')
            ->where('flowSteps.4.status', 'skipped')->where('flowSteps.4.assignee_name', 'D2')
            ->where('flowSteps.5.role_code', 'procurement_manager')->where('flowSteps.6.role_code', 'finance'));
        $tasks = DB::table('approval_steps')->where('application_id', $id)->orderBy('position')->get();
        foreach ($tasks as $task) {
            $this->assertDatabaseHas('approval_steps', ['id' => $task->id, 'status' => 'pending']);
            $this->actingAs(User::findOrFail($task->assignee_id))->post(route('procurement.approvals.decide', $task->id),
                ['action' => 'approve'])->assertSessionHasNoErrors();
        }
        $this->assertDatabaseHas('procurement_applications', ['id' => $id, 'status' => 'approved']);
        $this->actingAs($people['applicant'])->get(route('procurement.applications.approval-export', $id))->assertOk();
    }

    public function test_multi_director_snapshot_requires_all_accounts_and_routes_in_source_order(): void
    {
        $people = $this->setupPeople();
        $second = User::factory()->create(['school_account' => '20020075', 'is_active' => false]);
        $first = User::factory()->create(['school_account' => '20140508']);
        $indicator = DB::table('budget_indicators')->where('id', $people['indicator']);
        $indicator->update(['charge_sno' => '20140508, 20020075，20140508,,SELF-HEAD']);
        $id = $this->draft($people, 10000);
        $indicator->update(['charge_sno' => 'SELF-HEAD']);
        $submit = route('procurement.applications.sections.submit', $id);
        $this->post($submit)->assertSessionHasErrors([
            'allocations' => '经费「测试经费」有负责人未匹配到有效账号，请联系系统管理员核对负责人工号。',
        ]);
        $this->assertDatabaseCount('approval_steps', 0);
        $this->assertDatabaseHas('procurement_applications', ['id' => $id, 'status' => 'draft']);

        $second->update(['is_active' => true]);
        $this->post($submit)->assertSessionHasNoErrors();
        $this->assertSame([$first->id, $second->id], DB::table('approval_steps')
            ->where('application_id', $id)->where('role_code', 'budget_director')
            ->orderBy('position')->pluck('assignee_id')->all());
        $this->assertSame(1, DB::table('approval_events')->where('application_id', $id)
            ->where('event', 'duplicate_skipped')->count());
    }

    public function test_invalid_director_blocks_submission_without_creating_tasks(): void
    {
        $people = $this->setupPeople();
        $id = $this->draft($people, 10000);
        User::factory()->create(['school_account' => 'DISABLED', 'is_active' => false]);
        foreach ([null, 'UNKNOWN', 'DISABLED'] as $account) {
            DB::table('procurement_budget_allocations')->where('application_id', $id)->update(['charge_sno' => $account]);
            $this->post(route('procurement.applications.sections.submit', $id))->assertSessionHasErrors([
                'allocations' => '经费「测试经费」的负责人缺少有效工号或系统账号。',
            ]);
        }
        $this->assertDatabaseCount('approval_steps', 0);
        $this->assertDatabaseHas('procurement_applications', ['id' => $id, 'status' => 'draft']);
    }

    public function test_legacy_round_displays_missing_role_and_recorded_skip_without_new_tasks(): void
    {
        $people = $this->setupPeople();
        $id = $this->draft($people, 10000);
        $this->post(route('procurement.applications.sections.submit', $id))->assertSessionHasNoErrors();
        DB::table('approval_events')->where('application_id', $id)->where('event', 'duplicate_skipped')->update([
            'skip_context' => null, 'details' => 'asset_manager：与 department_head 为同一审批人，已跳过',
        ]);
        DB::table('procurement_budget_allocations')->where('application_id', $id)->update(['director' => '原负责人']);
        $this->get(route('procurement.applications.show', $id))->assertInertia(fn ($page) => $page
            ->has('steps', 3)->has('flowSteps', 5)
            ->where('flowSteps.1.result', '原流程未设置')->where('flowSteps.1.assignee_name', '原负责人')
            ->where('flowSteps.2.role_code', 'asset_manager')->where('flowSteps.2.result', '已跳过')
            ->where('flowSteps.2.assignee_name', $people['head']->name));
        $this->assertDatabaseCount('approval_steps', 3);
        app(ApprovalWorkflow::class)->start(ProcurementApplication::findOrFail($id));
        $this->get(route('procurement.applications.show', $id))->assertInertia(fn ($page) => $page
            ->has('steps', 6)->has('flowSteps', 9)
            ->where('flowSteps.1.assignee_name', '未记录')->where('flowSteps.1.result', '原流程未设置')
            ->where('flowSteps.6.attempt', 2)->where('flowSteps.6.result', '已跳过'));
    }

    public function test_finance_steps_are_serial_and_approval_does_not_archive_the_project(): void
    {
        $people = $this->setupPeople();
        $id = $this->draft($people, 50000);
        $this->actingAs($people['applicant'])->post(route('procurement.applications.sections.submit', $id))->assertSessionHasNoErrors();
        $steps = DB::table('approval_steps')->where('application_id', $id)->orderBy('position')->get();
        $this->assertSame(['department_head', 'procurement_manager', 'finance'], $steps->pluck('role_code')->all());
        foreach ($steps as $step) {
            $this->assertDatabaseHas('approval_steps', ['id' => $step->id, 'status' => 'pending']);
            $this->actingAs(User::findOrFail($step->assignee_id))->post(route('procurement.approvals.decide', $step->id), ['action' => 'approve'])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertDatabaseHas('procurement_applications', ['id' => $id, 'status' => 'approved']);
        $this->assertDatabaseMissing('procurement_archives', ['application_id' => $id]);
        $this->actingAs($people['applicant'])->get(route('procurement.pending-work'))->assertInertia(fn ($page) => $page->where('projects.data.0.id', $id)->where('projects.data.0.status', 'approved'));
    }

    public function test_new_round_uses_current_budget_without_rewriting_old_steps_and_skips_repeated_people(): void
    {
        $people = $this->setupPeople();
        $id = $this->draft($people, 60000);
        $this->actingAs($people['applicant'])->post(route('procurement.applications.sections.submit', $id))->assertSessionHasNoErrors();
        $old = DB::table('approval_steps')->where('application_id', $id)->orderBy('id')->get()->toJson();
        DB::table('procurement_applications')->where('id', $id)->update(['status' => 'returned', 'budget_cents' => 5_000_000]);
        DB::table('approval_role_defaults')->updateOrInsert(['role_code' => 'asset_manager'], ['user_id' => $people['head']->id]);
        $application = ProcurementApplication::findOrFail($id);
        $application->update(['has_furniture' => true]);
        app(ApprovalWorkflow::class)->start($application);
        $this->assertSame($old, DB::table('approval_steps')->where('application_id', $id)->where('attempt', 1)->orderBy('id')->get()->toJson());
        $this->assertSame(['department_head', 'asset_head', 'procurement_manager', 'finance'], DB::table('approval_steps')->where('application_id', $id)->where('attempt', 2)->orderBy('position')->pluck('role_code')->all());
        $this->assertDatabaseHas('approval_events', ['application_id' => $id, 'event' => 'duplicate_skipped']);
    }

    public function test_single_source_keeps_manager_evidence_step_even_if_the_same_person_approved_earlier(): void
    {
        $people = $this->setupPeople();
        $id = $this->draft($people, 10000);
        DB::table('procurement_applications')->where('id', $id)->update(['purchase_method' => '单一来源']);
        DB::table('approval_role_defaults')->updateOrInsert(['role_code' => 'procurement_manager'], ['user_id' => $people['head']->id]);
        $this->actingAs($people['applicant'])->post(route('procurement.applications.sections.submit', $id))->assertSessionHasNoErrors();
        $steps = DB::table('approval_steps')->where('application_id', $id)->orderBy('position')->get();
        $this->assertSame(['department_head', 'procurement_manager', 'finance'], $steps->pluck('role_code')->all());
        $this->actingAs($people['head'])->post(route('procurement.approvals.decide', $steps[0]->id), ['action' => 'approve'])->assertSessionHasNoErrors();
        $this->post(route('procurement.approvals.decide', $steps[1]->id), ['action' => 'approve'])->assertSessionHasErrors('single_source_basis');
    }
}
