<?php

namespace Tests\Feature\Procurement;

use App\Models\ProcurementApplication;
use App\Models\User;
use App\Services\TenderRequirements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ApprovalExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_export_uses_only_actual_entries_and_falls_back_for_old_applications(): void
    {
        $application = new ProcurementApplication([
            'application_form' => 'central_tender', 'category' => '货物类',
            'procurement_requirements' => '旧要求',
            'tender_requirements' => array_map(fn ($label) => $label.'实填内容', TenderRequirements::LABELS),
        ]);
        $data = [
            'application' => $application, 'attempt' => 1, 'submittedAt' => null, 'fontUrl' => '',
            'applicantName' => '申请人', 'departmentName' => '教务处', 'usageDepartmentName' => null,
            'engineering' => null, 'items' => collect(), 'allocations' => collect(), 'steps' => collect(),
        ];
        $export = $this->view('procurement.approval-export', $data);
        foreach (TenderRequirements::LABELS as $label) {
            $export->assertSee($label.'实填内容');
        }
        $export->assertDontSee('旧要求')->assertDontSee('履约保证金的收取');
        $application->tender_requirements = null;
        $this->view('procurement.approval-export', $data)->assertSee('旧要求');
    }

    public function test_print_form_keeps_actual_signatures_and_continues_long_entries(): void
    {
        $application = new ProcurementApplication([
            'application_form' => 'self_purchase', 'category' => '货物类',
            'purchase_method' => '询价', 'special_purchase_reason' => '不适用的理由',
        ]);
        $data = [
            'application' => $application, 'attempt' => 2, 'submittedAt' => '2026-11-11 09:59', 'fontUrl' => '',
            'applicantName' => '经办人甲', 'departmentName' => '教务处', 'usageDepartmentName' => null,
            'engineering' => null,
            'allocations' => collect(['A01', 'B02'])->map(fn ($code) => (object) [
                'code' => $code, 'name' => '专项经费', 'director' => '负责人甲', 'amount_cents' => 2000,
            ]),
            'items' => collect([(object) [
                'name' => '设备', 'specification' => str_repeat('参数', 400).'参数末尾', 'remarks' => null,
                'quantity' => '10.000', 'unit' => '台', 'unit_price_cents' => 400, 'total_cents' => 4000,
            ]]),
            'steps' => collect([(object) [
                'role_code' => 'department_head', 'status' => 'approved', 'opinion' => null,
                'assignee_name' => '审批人乙', 'acted_at' => '2026-11-12 10:30',
            ], (object) [
                'role_code' => 'budget_director', 'assignee_name' => '审批人乙',
                'status' => 'skipped', 'source_role' => 'department_head', 'result' => '已跳过', 'reason' => '与部门负责人为同一审批人，无需重复审批',
            ]]),
        ];
        $this->view('procurement.approval-export', $data)
            ->assertSeeInOrder(['部门自行采购申请审批表', 'A01', 'B02', '询价', '10台', '参数末尾', '需求部门负责人', '同意', '审批人乙', '2026年11月12日 10:30', '经费负责人', '已跳过', '与需求部门负责人为同一审批人'])
            ->assertDontSee('不适用的理由')->assertDontSee('资产管理部领导');

        $application->application_form = 'central_tender';
        $application->category = '工程类';
        $application->is_special_purchase = true;
        $application->special_purchase_reason = '特殊理由';
        $data['engineering'] = (object) [
            'project_name' => '维修工程', 'construction_content' => '墙面修复', 'project_overview' => null,
            'schedule_requirements' => '三周', 'estimated_cost_cents' => 123400,
        ];
        $this->view('procurement.approval-export', $data)
            ->assertSeeInOrder(['统一招标采购申请审批表', '特殊理由', '维修工程', '墙面修复', '三周', '1,234.00'])
            ->assertDontSee('参数末尾');
    }

    public function test_export_maps_department_signatures_and_defaults_only_blank_approved_opinions(): void
    {
        $application = new ProcurementApplication([
            'application_form' => 'central_tender', 'department_id' => 1,
            'has_usage_department' => true, 'usage_department_id' => 2,
        ]);
        $usage = (object) [
            'role_code' => 'usage_department_head', 'status' => 'approved', 'opinion' => " \t\n　",
            'assignee_name' => '需求签署人', 'acted_at' => '2026-12-17 10:30',
        ];
        $head = (object) [
            'role_code' => 'department_head', 'status' => 'approved', 'opinion' => '请按规定执行',
            'assignee_name' => '申请签署人', 'acted_at' => '2026-12-17 11:20',
        ];
        $data = [
            'application' => $application, 'attempt' => 2, 'submittedAt' => null, 'fontUrl' => '',
            'applicantName' => '经办人甲', 'departmentName' => '信息技术部', 'usageDepartmentName' => '会计学院',
            'items' => collect(), 'allocations' => collect(), 'steps' => collect([$usage, $head]),
        ];
        $view = 'procurement.approval-export';
        $this->view($view, $data)->assertSeeInOrder([
            '申购部门：信息技术部', '需求部门', '会计学院', '归口管理部门', '信息技术部',
            '需求部门负责人', '同意', '需求签署人', '10:30', '归口管理部门负责人', '请按规定执行', '申请签署人', '11:20',
        ]);
        $this->assertSame(" \t\n　", $usage->opinion);

        $data['steps'] = collect([$usage, (object) [
            'role_code' => 'department_head', 'status' => 'skipped', 'source_role' => 'usage_department_head',
            'assignee_name' => '需求签署人', 'result' => '已跳过', 'reason' => '与使用部门负责人为同一审批人',
        ]]);
        $export = $this->view($view, $data);
        $export->assertSeeInOrder(['需求部门负责人', '同意', '归口管理部门负责人', '已跳过', '与需求部门负责人为同一审批人']);
        $this->assertSame(1, substr_count((string) $export, '同意'));
        $application->usage_department_id = 1;
        $this->view($view, $data)->assertSee('信息技术部（归口部门自用）')->assertDontSee('归口管理部门负责人');

        $application->usage_department_id = 2;
        $data['steps'] = collect([$head]);
        $this->view($view, $data)->assertSeeInOrder(['需求部门负责人', '未记录', '归口管理部门负责人', '申请签署人'])
            ->assertDontSee('同意');
        $application->has_usage_department = false;
        $application->usage_department_id = null;
        $data['usageDepartmentName'] = null;
        $this->view($view, $data)->assertSee('信息技术部（归口部门自用）')
            ->assertSeeInOrder(['需求部门负责人', '请按规定执行', '申请签署人'])->assertDontSee('归口管理部门负责人');

        $application->application_form = 'self_purchase';
        $application->responsible_department_id = 2;
        $application->responsible_department = '信息技术部';
        $data['departmentName'] = '会计学院';
        $data['steps'] = collect([$head, (object) [
            'role_code' => 'budget_director', 'status' => 'unset', 'assignee_name' => '未记录',
            'result' => '原流程未设置', 'reason' => '该轮未设置经费负责人审批',
        ], (object) [
            'role_code' => 'responsible_department', 'status' => 'approved', 'opinion' => '按预算执行',
            'assignee_name' => '归口签署人', 'acted_at' => '2026-12-17 11:50',
        ]]);
        $this->view($view, $data)->assertSeeInOrder([
            '需求部门', '会计学院', '归口管理部门', '信息技术部', '需求部门负责人', '申请签署人',
            '原流程未设置', '归口管理部门负责人', '按预算执行', '归口签署人',
        ])->assertDontSee('同意');
        $application->responsible_department_id = 1;
        $data['steps'] = collect([$head]);
        $this->view($view, $data)->assertSee('需求部门负责人')->assertDontSee('归口管理部门负责人')->assertDontSee('归口部门自用');
    }

    public function test_completed_round_exports_pdf_for_both_forms_and_later_states(): void
    {
        $department = DB::table('departments')->insertGetId(['name' => '信息技术部', 'created_at' => now(), 'updated_at' => now()]);
        $applicant = User::factory()->create(['name' => '申请人', 'department_id' => $department]);
        $approver = User::factory()->create(['name' => '审批人', 'department_id' => $department]);
        $outsider = User::factory()->create();

        foreach (['central_tender', 'self_purchase'] as $form) {
            foreach (['approved', 'executing', 'execution_completed', 'archived'] as $status) {
                $application = ProcurementApplication::create([
                    'applicant_id' => $applicant->id, 'department_id' => $department,
                    'project_number' => 'CG-'.$form.'-'.$status, 'title' => '中文测试项目',
                    'application_form' => $form, 'status' => $status, 'budget_cents' => 123456,
                    'category' => '服务类',
                    'tender_requirements' => $form === 'central_tender' && $status === 'approved'
                        ? array_map(fn ($label) => $label."\n实际填写", TenderRequirements::LABELS) : null,
                    'approval_attempt' => 2, 'purchase_method' => '公开招标',
                ]);
                $template = DB::table('approval_templates')->where('purchase_type', $form)->value('id');
                foreach ([1, 2] as $attempt) {
                    DB::table('approval_steps')->insert([
                        'application_id' => $application->id, 'template_id' => $template,
                        'attempt' => $attempt, 'position' => 1, 'role_code' => 'department_head',
                        'assignee_id' => $approver->id, 'status' => $attempt === 2 ? 'approved' : 'returned',
                        'opinion' => $attempt === 2 ? '同意采购' : '旧轮次意见',
                        'acted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    DB::table('approval_events')->insert([
                        'application_id' => $application->id, 'actor_id' => $applicant->id,
                        'event' => $attempt === 1 ? 'submitted' : 'resubmitted',
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                $response = $this->actingAs($applicant)->get(route('procurement.applications.approval-export', $application));
                $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
                $this->assertStringStartsWith('%PDF-', $response->getContent());
                $this->assertSame(1, preg_match_all('~/Type\s*/Page\b~', $response->getContent()));
                $this->actingAs($outsider)->get(route('procurement.applications.approval-export', $application))->assertForbidden();
            }
        }
    }

    public function test_unapproved_application_cannot_export(): void
    {
        $department = DB::table('departments')->insertGetId(['name' => '信息技术部', 'created_at' => now(), 'updated_at' => now()]);
        $applicant = User::factory()->create(['department_id' => $department]);
        foreach (['draft', 'submitted', 'returned', 'withdrawn', 'rejected'] as $status) {
            $application = ProcurementApplication::create(['applicant_id' => $applicant->id, 'department_id' => $department, 'status' => $status]);
            $this->actingAs($applicant)->get(route('procurement.applications.approval-export', $application))->assertForbidden();
        }
    }
}
