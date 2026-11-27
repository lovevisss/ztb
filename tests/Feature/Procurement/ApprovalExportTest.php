<?php

namespace Tests\Feature\Procurement;

use App\Models\ProcurementApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ApprovalExportTest extends TestCase
{
    use RefreshDatabase;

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
