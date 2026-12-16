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
        $head = User::factory()->create(['department_id' => $department]);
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
            'source_id' => 'self-test', 'source' => 'school_source', 'code' => 'S001', 'name' => '测试经费',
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
