<?php

namespace Tests\Feature\Procurement;

use App\Models\ProcurementApplication;
use App\Models\User;
use App\Services\TenderRequirements;
use App\Services\ApprovalWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ConditionalAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $department = DB::table('departments')->insertGetId(['name' => '测试学院']);
        $this->owner = User::factory()->create(['department_id' => $department]);
        $this->manager = User::factory()->create(['department_id' => $department]);
    }

    private function pending(string $form = 'self_purchase', string $method = '单一来源', string $role = 'procurement_manager'): int
    {
        $app = ProcurementApplication::create([
            'applicant_id' => $this->owner->id, 'department_id' => $this->owner->department_id,
            'application_form' => $form, 'purchase_method' => $method, 'status' => 'submitted', 'approval_attempt' => 1,
        ]);

        return DB::table('approval_steps')->insertGetId([
            'application_id' => $app->id, 'template_id' => DB::table('approval_templates')->where('purchase_type', $form)->value('id'),
            'attempt' => 1, 'position' => 1, 'role_code' => $role, 'assignee_id' => $this->manager->id, 'status' => 'pending',
        ]);
    }

    public function test_only_current_manager_can_approve_with_fresh_evidence_for_either_form(): void
    {
        foreach (['self_purchase', 'central_tender'] as $form) {
            $step = $this->pending($form);
            $url = route('procurement.approvals.decide', $step);
            $payload = ['action' => 'approve', 'single_source_basis' => UploadedFile::fake()->create('制度.png', 10, 'image/png')];
            $this->actingAs($this->owner)->post($url, $payload)->assertForbidden();
            $this->actingAs($this->manager)->post($url, ['action' => 'approve'])->assertSessionHasErrors('single_source_basis');
            $this->post($url, ['action' => 'approve', 'single_source_basis' => UploadedFile::fake()->create('材料.pdf', 20481, 'application/pdf')])->assertSessionHasErrors('single_source_basis');
            $this->assertDatabaseHas('approval_steps', ['id' => $step, 'status' => 'pending']);
            $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
            $this->post($url, $payload)->assertForbidden();
            $id = DB::table('approval_steps')->where('id', $step)->value('application_id');
            $file = DB::table('procurement_attachments')->where('application_id', $id)->sole();
            $this->assertSame('single_source_basis', $file->kind);
            $this->assertSame($this->manager->id, $file->uploaded_by);
            Storage::disk('local')->assertExists($file->path);
            $this->assertStringContainsString('#'.$file->id, DB::table('approval_events')->where('step_id', $step)->value('details'));
            $this->actingAs($this->owner)->get(route('procurement.applications.show', $id))->assertInertia(fn ($page) => $page
                ->where('attachments.0.uploader_name', $this->manager->name)->where('attachments.0.kind', 'single_source_basis'));
            $this->get(route('procurement.attachments.preview', $file->id))->assertOk();
        }
    }

    public function test_other_nodes_and_methods_and_negative_decisions_do_not_require_or_accept_evidence(): void
    {
        foreach (['return', 'reject'] as $action) {
            $this->actingAs($this->manager)->post(route('procurement.approvals.decide', $this->pending()), ['action' => $action, 'opinion' => '请修改'])->assertSessionHasNoErrors();
        }
        foreach ([$this->pending(method: '询价'), $this->pending(role: 'finance')] as $id) {
            $url = route('procurement.approvals.decide', $id);
            $this->post($url, ['action' => 'approve', 'single_source_basis' => UploadedFile::fake()->create('论证.pdf', 1, 'application/pdf')])->assertSessionHasErrors('single_source_basis');
            $this->post($url, ['action' => 'approve'])->assertSessionHasNoErrors();
        }
        $this->assertDatabaseCount('procurement_attachments', 0);
    }

    public function test_failed_storage_does_not_advance_approval(): void
    {
        $id = $this->pending();
        Storage::shouldReceive('disk')->with('local')->andReturnSelf();
        Storage::shouldReceive('putFileAs')->andReturn(false);
        $this->actingAs($this->manager)->post(route('procurement.approvals.decide', $id), [
            'action' => 'approve', 'single_source_basis' => UploadedFile::fake()->create('论证.pdf', 5, 'application/pdf'),
        ])->assertSessionHasErrors('single_source_basis');
        $this->assertDatabaseHas('approval_steps', ['id' => $id, 'status' => 'pending']);
        $this->assertDatabaseCount('approval_events', 0);
        $this->assertDatabaseCount('procurement_attachments', 0);
    }

    public function test_self_purchase_accepts_empty_notice_and_can_replace_other_files(): void
    {
        $this->actingAs($this->owner)->post(route('procurement.applications.sections.create'), [
            'section' => 'attachments', 'meeting_notice' => null,
            'files' => [
                UploadedFile::fake()->create('申请表.docx', 10, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
                UploadedFile::fake()->create('扫描件.pdf', 20, 'application/pdf'),
            ],
        ])->assertSessionHasNoErrors();
        $files = DB::table('procurement_attachments')->orderBy('id')->get();
        $this->assertSame(['申请表.docx', '扫描件.pdf'], $files->pluck('original_name')->all());
        $this->assertSame(['other', 'other'], $files->pluck('kind')->all());
        $url = route('procurement.applications.sections.update', $files[0]->application_id);
        $this->post($url, [
            'section' => 'attachments', 'meeting_notice' => UploadedFile::fake()->create('抄告单.pdf', 2, 'application/pdf'),
        ])->assertSessionHasErrors(['meeting_notice' => '部门自行采购无需上传党政联席会抄告单，请移除该文件。']);
        $this->post($url, [
            'section' => 'attachments', 'delete_ids' => [$files[0]->id],
            'files' => [UploadedFile::fake()->create('新版.pdf', 5, 'application/pdf')],
        ])->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($files[0]->path)->assertExists($files[1]->path);
        $this->assertDatabaseCount('procurement_attachments', 2);
        $this->assertDatabaseHas('procurement_attachments', ['original_name' => '新版.pdf']);
    }

    public function test_attachment_errors_identify_invalid_files_in_chinese_before_saving(): void
    {
        $this->actingAs($this->owner)->post(route('procurement.tenders.sections.create'), [
            'section' => 'attachments',
            'meeting_notice' => UploadedFile::fake()->create('抄告单.pdf', 20481, 'application/pdf'),
            'files' => [
                UploadedFile::fake()->create('申请表.pdf', 20481, 'application/pdf'),
                UploadedFile::fake()->create('说明.txt', 1, 'text/plain'),
            ],
        ])->assertSessionHasErrors([
            'meeting_notice' => '党政联席会抄告单超过 20 MB，请压缩后重新上传。',
            'files.0' => '附件超过 20 MB，请压缩后重新上传。',
            'files.1' => '附件格式不支持，请选择 PDF、Word、Excel 或 PNG/JPG 文件。',
        ]);
        $this->assertDatabaseCount('procurement_attachments', 0);
    }

    public function test_notice_depends_on_saved_total_and_real_file_even_on_resubmission(): void
    {
        $this->actingAs($this->owner);
        $indicator = DB::table('budget_indicators')->insertGetId(['source_id' => 'school_source:notice', 'source' => 'school_source', 'name' => '教学经费', 'status' => '1']);
        $this->mock(ApprovalWorkflow::class, fn ($mock) => $mock->shouldReceive('start')->times(3));
        foreach (['499999.99', '500000.00', '500000.01'] as $amount) {
            $this->post(route('procurement.tenders.sections.create'), [
                'section' => 'basic', 'title' => '设备', 'category' => '货物类', 'contact_phone' => '123',
                'purchase_method' => '单一来源', 'is_special_purchase' => true, 'is_non_expenditure' => false,
                'tender_requirements' => array_fill_keys(array_keys(TenderRequirements::LABELS), '实际填写'),
                'has_usage_department' => false, 'reason' => '教学需要',
            ])->assertSessionHasNoErrors();
            $id = DB::table('procurement_applications')->max('id');
            $save = route('procurement.tenders.sections.update', $id);
            $submit = route('procurement.tenders.sections.submit', $id);
            $this->post($save, ['section' => 'items', 'items' => [['name' => '设备', 'unit_price' => $amount, 'quantity' => 1]]])->assertSessionHasNoErrors();
            $this->post($save, ['section' => 'budget', 'allocations' => [['budget_indicator_id' => $indicator, 'amount' => $amount]]])->assertSessionHasNoErrors();
            if ($amount === '500000.01') {
                $this->post($save, ['section' => 'attachments', 'files' => [UploadedFile::fake()->create('抄告单.pdf', 2, 'application/pdf')]])->assertSessionHasNoErrors();
                $this->post($submit)->assertSessionHasErrors('meeting_notice');
                $this->post($save, ['section' => 'attachments', 'meeting_notice' => UploadedFile::fake()->create('抄告单.pdf', 2, 'application/pdf')])->assertSessionHasNoErrors();
                $file = DB::table('procurement_attachments')->where('kind', 'meeting_notice')->sole();
                Storage::disk('local')->delete($file->path);
                DB::table('procurement_applications')->where('id', $id)->update(['status' => 'returned']);
                $this->post($submit)->assertSessionHasErrors('meeting_notice');
                $this->post($save, ['section' => 'attachments', 'delete_ids' => [$file->id], 'meeting_notice' => UploadedFile::fake()->create('新抄告单.pdf', 3, 'application/pdf')])->assertSessionHasNoErrors();
            }
            $this->post($submit)->assertSessionHasNoErrors();
        }
    }
}
