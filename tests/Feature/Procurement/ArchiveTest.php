<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ArchiveTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $department, ?string $role = null): User
    {
        $departmentId = DB::table('departments')->insertGetId(['name' => $department, 'created_at' => now(), 'updated_at' => now()]);
        $user = User::factory()->create(['department_id' => $departmentId]);
        if ($role !== null) {
            DB::table('role_user')->insert([
                'user_id' => $user->id,
                'role_id' => DB::table('roles')->where('code', $role)->value('id'),
            ]);
        }

        return $user;
    }

    private function application(User $applicant, string $form = 'self_purchase', string $status = 'execution_completed'): int
    {
        $id = DB::table('procurement_applications')->insertGetId([
            'applicant_id' => $applicant->id,
            'department_id' => $applicant->department_id,
            'application_form' => $form,
            'title' => '归档采购项目',
            'budget_cents' => 90_000_00,
            'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('procurement_applications')->where('id', $id)->update(['project_number' => 'CG2026-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT)]);
        if ($status === 'execution_completed') {
            DB::table('procurement_executions')->insert([
                'application_id' => $id, 'actual_amount_cents' => 80_000_00,
                'supplier' => '示例供应商', 'completed_on' => '2026-11-04',
                'result_note' => '已验收', 'status' => 'completed',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $id;
    }

    private function attachment(int $applicationId, User $user, string $kind): int
    {
        $path = "procurement/{$applicationId}/{$kind}.pdf";
        Storage::disk('local')->put($path, 'sample archive content');

        return DB::table('procurement_attachments')->insertGetId([
            'application_id' => $applicationId, 'uploaded_by' => $user->id,
            'kind' => $kind, 'original_name' => "{$kind}.pdf", 'disk' => 'local',
            'path' => $path, 'mime_type' => 'application/pdf', 'size' => 22,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_missing_required_material_and_unfinished_execution_block_archive(): void
    {
        Storage::fake('local');
        $applicant = $this->user('信息中心');
        $unfinished = $this->application($applicant, status: 'executing');
        $completed = $this->application($applicant);

        $this->actingAs($applicant)->post(route('procurement.archives.store', $unfinished))->assertForbidden();
        $this->actingAs($applicant)->post(route('procurement.archives.store', $completed))
            ->assertSessionHasErrors('materials');
        $this->assertDatabaseCount('procurement_archives', 0);
        $this->assertDatabaseHas('procurement_applications', ['id' => $completed, 'status' => 'execution_completed']);
    }

    public function test_small_self_purchase_only_requires_materials_outside_the_budget_exemption(): void
    {
        Storage::fake('local');
        $applicant = $this->user('信息中心');
        $id = $this->application($applicant);
        DB::table('procurement_applications')->where('id', $id)->update(['budget_cents' => 8_400_00]);
        DB::table('procurement_executions')->where('application_id', $id)->update(['actual_amount_cents' => 8_400_00]);
        DB::table('procurement_archive_rules')->where('application_form', 'self_purchase')
            ->whereIn('kind', ['result_announcement', 'acceptance'])->update(['required' => true]);

        $this->actingAs($applicant)->get(route('procurement.executions.show', $id))
            ->assertInertia(fn ($page) => $page->where('missingArchiveMaterials', ['acceptance']));
        $this->post(route('procurement.archives.store', $id))->assertSessionHasErrors('materials');

        $acceptance = $this->attachment($id, $applicant, 'acceptance');
        $process = $this->attachment($id, $applicant, 'purchase_process');
        $this->get(route('procurement.applications.show', $id))
            ->assertInertia(fn ($page) => $page->where('missingArchiveMaterials', []));
        $this->post(route('procurement.archives.store', $id))
            ->assertRedirect(route('procurement.archives.show', $id))->assertSessionHasNoErrors();

        $archive = DB::table('procurement_archives')->where('application_id', $id)->first();
        $this->assertSame(['acceptance'], json_decode($archive->required_kinds_snapshot, true));
        $this->assertEqualsCanonicalizing([$acceptance, $process], json_decode($archive->attachment_ids_snapshot, true));
    }

    public function test_self_purchase_at_the_budget_threshold_requires_configured_materials_even_with_a_lower_actual_amount(): void
    {
        Storage::fake('local');
        $applicant = $this->user('信息中心');
        $id = $this->application($applicant);
        DB::table('procurement_applications')->where('id', $id)->update(['budget_cents' => 10_000_00]);
        DB::table('procurement_executions')->where('application_id', $id)->update(['actual_amount_cents' => 8_400_00]);

        $this->actingAs($applicant)->get(route('procurement.executions.show', $id))
            ->assertInertia(fn ($page) => $page->where('missingArchiveMaterials', ['contract', 'purchase_process']));
        $this->post(route('procurement.archives.store', $id))->assertSessionHasErrors('materials');
    }

    public function test_complete_archive_is_read_only_and_preserves_history_and_private_attachments(): void
    {
        Storage::fake('local');
        $applicant = $this->user('信息中心');
        $outsider = $this->user('后勤处');
        $id = $this->application($applicant);
        $fileIds = [];
        foreach (['contract', 'purchase_process', 'acceptance', 'invoice'] as $kind) {
            $fileIds[] = $this->attachment($id, $applicant, $kind);
        }
        $this->actingAs($outsider)->post(route('procurement.archives.store', $id))->assertForbidden();
        DB::table('approval_events')->insert([
            'application_id' => $id, 'step_id' => null, 'actor_id' => $applicant->id,
            'event' => 'submitted', 'details' => '原始审批记录', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($applicant)->post(route('procurement.archives.store', $id))->assertRedirect();
        $this->assertDatabaseHas('procurement_applications', ['id' => $id, 'status' => 'archived']);
        $this->assertDatabaseHas('procurement_archives', ['application_id' => $id, 'archived_by' => $applicant->id]);
        $this->actingAs($applicant)->get(route('procurement.archives.show', $id))
            ->assertSuccessful()->assertInertia(fn ($page) => $page->component('procurement/ArchiveDetail')
            ->where('application.status', 'archived')->where('approvalEvents.0.details', '原始审批记录')
            ->has('attachments', 4));
        $this->actingAs($applicant)->get(route('procurement.attachments.download', $fileIds[0]))->assertSuccessful();
        $this->actingAs($outsider)->get(route('procurement.attachments.download', $fileIds[0]))->assertForbidden();
        $this->actingAs($outsider)->get(route('procurement.archives.show', $id))->assertForbidden();
        $this->actingAs($applicant)->post(route('procurement.archives.store', $id))->assertForbidden();
        $this->actingAs($applicant)->put(route('procurement.executions.save', $id), ['intent' => 'draft'])->assertForbidden();
        $this->assertDatabaseHas('approval_events', ['application_id' => $id, 'details' => '原始审批记录']);
    }

    public function test_archive_displays_approval_rounds_and_operations_in_plain_language(): void
    {
        $this->travelTo(Carbon::parse('2026-11-05 09:10:00'));
        Storage::fake('local');
        $applicant = $this->user('信息中心');
        $original = $this->user('资产处');
        $approver = $this->user('采购处');
        $original->update(['name' => '张三']);
        $approver->update(['name' => '李四']);
        $id = $this->application($applicant);
        $template = DB::table('approval_templates')->where('purchase_type', 'self_purchase')->value('id');
        $first = DB::table('approval_steps')->insertGetId([
            'application_id' => $id, 'template_id' => $template, 'attempt' => 1, 'position' => 1,
            'role_code' => 'department_head', 'assignee_id' => $original->id, 'status' => 'returned',
            'opinion' => '请补充说明', 'acted_at' => '2026-11-04 09:00:00',
        ]);
        $second = DB::table('approval_steps')->insertGetId([
            'application_id' => $id, 'template_id' => $template, 'attempt' => 2, 'position' => 1,
            'role_code' => 'old_role', 'assignee_id' => $approver->id, 'status' => 'approved',
            'opinion' => '同意', 'acted_at' => '2026-11-04 11:00:00',
        ]);

        DB::table('approval_events')->insert([
            ['application_id' => $id, 'step_id' => $first, 'actor_id' => $original->id,
                'event' => 'returned', 'details' => '请补充说明', 'created_at' => '2026-11-04 09:00:00'],
            ['application_id' => $id, 'step_id' => null, 'actor_id' => $applicant->id,
                'event' => 'resubmitted', 'details' => '第 2 轮审批，流程版本 1', 'created_at' => '2026-11-04 10:00:00'],
            ['application_id' => $id, 'step_id' => $second, 'actor_id' => $applicant->id,
                'event' => 'reassigned', 'details' => "审批人由 {$original->id} 调整为 {$approver->id}", 'created_at' => '2026-11-04 10:00:00'],
            ['application_id' => $id, 'step_id' => $second, 'actor_id' => $applicant->id,
                'event' => 'reassigned', 'details' => "审批人由 999999 调整为 {$approver->id}", 'created_at' => '2026-11-04 10:01:00'],
            ['application_id' => $id, 'step_id' => $second, 'actor_id' => $approver->id,
                'event' => 'approved', 'details' => "审批人由 {$original->id} 调整为 {$approver->id}", 'created_at' => '2026-11-04 11:00:00'],
            ['application_id' => $id, 'step_id' => null, 'actor_id' => $applicant->id,
                'event' => 'old_action', 'details' => null, 'created_at' => '2026-11-04 11:01:00'],
        ]);
        DB::table('procurement_execution_events')->insert([
            ['application_id' => $id, 'actor_id' => $applicant->id, 'event' => 'completed',
                'details' => null, 'created_at' => '2026-11-05 09:00:00'],
            ['application_id' => $id, 'actor_id' => $applicant->id, 'event' => 'executor_assigned',
                'details' => "执行人由  调整为 {$approver->id}", 'created_at' => '2026-11-04 14:00:00'],
            ['application_id' => $id, 'actor_id' => $approver->id, 'event' => 'draft_saved',
                'details' => null, 'created_at' => '2026-11-04 17:00:00'],
        ]);
        foreach (['contract', 'purchase_process'] as $kind) {
            $this->attachment($id, $applicant, $kind);
        }

        $this->actingAs($applicant)->post(route('procurement.archives.store', $id))->assertSessionHasNoErrors();
        $this->get(route('procurement.archives.show', $id))->assertInertia(fn ($page) => $page
            ->has('approvalRounds', 2)
            ->where('approvalRounds.0.attempt', 1)
            ->where('approvalRounds.0.steps.0.role', '部门负责人')
            ->where('approvalRounds.0.steps.0.result', '已退回修改')
            ->where('approvalRounds.0.steps.0.acted_at', '2026-11-04 09:00:00')
            ->where('approvalRounds.0.steps.0.opinion', '请补充说明')
            ->where('approvalRounds.1.attempt', 2)
            ->where('approvalRounds.1.steps.0.role', '审批环节')
            ->where('approvalRounds.1.steps.0.assignee_name', '李四')
            ->where('approvalEvents.0.actor_name', '张三')
            ->where('approvalEvents.1.label', '重新提交')
            ->where('approvalEvents.2.details', '审批人由张三调整为李四')
            ->where('approvalEvents.3.details', '审批人由姓名未记录调整为李四')
            ->where('approvalEvents.4.details', "审批人由 {$original->id} 调整为 {$approver->id}")
            ->where('approvalEvents.5.label', '其他审批操作')
            ->where('executionEvents.0.details', '指定李四为执行人')
            ->where('executionEvents.1.label', '保存采购结果草稿')
            ->where('executionEvents.2.label', '保存采购结果')
            ->where('executionEvents.3.label', '归档办结')
            ->where('executionEvents.3.details', null));
    }

    public function test_archive_can_display_an_empty_historical_record(): void
    {
        $applicant = $this->user('信息中心');
        $id = $this->application($applicant);
        DB::table('procurement_applications')->where('id', $id)->update(['status' => 'archived']);
        DB::table('procurement_archives')->insert([
            'application_id' => $id, 'archived_by' => $applicant->id, 'archived_at' => now(),
            'required_kinds_snapshot' => '[]', 'attachment_ids_snapshot' => '[]',
        ]);

        $this->actingAs($applicant)->get(route('procurement.archives.show', $id))
            ->assertInertia(fn ($page) => $page->has('approvalRounds', 0)->has('approvalEvents', 0)->has('executionEvents', 0));
    }

    public function test_attachment_preview_allows_browser_formats_only_for_authorized_users(): void
    {
        Storage::fake('local');
        $applicant = $this->user('信息中心');
        $outsider = $this->user('后勤处');
        $applicationId = $this->application($applicant);

        foreach (['application/pdf', 'image/png', 'image/jpeg'] as $index => $mimeType) {
            $attachmentId = $this->attachment($applicationId, $applicant, 'preview_'.$index);
            DB::table('procurement_attachments')->where('id', $attachmentId)->update(['mime_type' => $mimeType]);

            $response = $this->actingAs($applicant)->get(route('procurement.attachments.preview', $attachmentId))
                ->assertOk()
                ->assertHeader('Content-Type', $mimeType)
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('Cache-Control', 'no-store, private');
            $this->assertStringStartsWith('inline;', $response->headers->get('Content-Disposition'));
            $this->actingAs($outsider)->get(route('procurement.attachments.preview', $attachmentId))->assertForbidden();
        }

        $documentId = $this->attachment($applicationId, $applicant, 'document');
        DB::table('procurement_attachments')->where('id', $documentId)->update(['mime_type' => 'application/msword']);
        $this->actingAs($applicant)->get(route('procurement.attachments.preview', $documentId))->assertStatus(415);
        $this->actingAs($applicant)->get(route('procurement.attachments.download', $documentId))->assertOk();
        $this->actingAs($outsider)->get(route('procurement.attachments.preview', $documentId))->assertForbidden();
    }

    public function test_admin_can_configure_distinct_required_materials_and_archive_keeps_rule_snapshot(): void
    {
        Storage::fake('local');
        $admin = $this->user('采购处', 'system_admin');
        $applicant = $this->user('信息中心');
        $selfId = $this->application($applicant);
        $tenderId = $this->application($applicant, 'central_tender');

        $this->actingAs($applicant)->put(route('procurement.archive-rules.update'), [
            'application_form' => 'self_purchase', 'required_kinds' => ['contract'],
        ])->assertForbidden();
        $manager = $this->user('资产处', 'procurement_manager');
        $this->actingAs($manager)->put(route('procurement.archive-rules.update'), [
            'application_form' => 'self_purchase', 'required_kinds' => [],
        ])->assertForbidden();
        $this->actingAs($admin)->put(route('procurement.archive-rules.update'), [
            'application_form' => 'self_purchase', 'required_kinds' => ['contract'],
        ])->assertRedirect();
        $this->actingAs($admin)->put(route('procurement.archive-rules.update'), [
            'application_form' => 'central_tender', 'required_kinds' => ['contract', 'result_announcement'],
        ])->assertRedirect();
        $this->actingAs($admin)->get(route('procurement.archive-rules.index'))
            ->assertSuccessful()->assertInertia(fn ($page) => $page->component('procurement/ArchiveRules')->has('rules'));

        $this->attachment($selfId, $applicant, 'contract');
        $this->attachment($tenderId, $applicant, 'contract');
        $this->actingAs($applicant)->post(route('procurement.archives.store', $selfId))->assertRedirect();
        $this->actingAs($applicant)->post(route('procurement.archives.store', $tenderId))->assertSessionHasErrors('materials');
        $this->attachment($tenderId, $applicant, 'result_announcement');
        $this->actingAs($applicant)->post(route('procurement.archives.store', $tenderId))->assertRedirect();

        $this->actingAs($admin)->put(route('procurement.archive-rules.update'), [
            'application_form' => 'self_purchase', 'required_kinds' => ['contract', 'invoice'],
        ])->assertRedirect();
        $archive = DB::table('procurement_archives')->where('application_id', $selfId)->first();
        $this->assertSame(['contract'], json_decode($archive->required_kinds_snapshot, true));
    }

    public function test_archived_projects_are_searchable_by_status(): void
    {
        Storage::fake('local');
        $applicant = $this->user('信息中心');
        $id = $this->application($applicant);
        foreach (['contract', 'purchase_process'] as $kind) {
            $this->attachment($id, $applicant, $kind);
        }
        $this->actingAs($applicant)->post(route('procurement.archives.store', $id))->assertRedirect();
        $this->actingAs($applicant)->get(route('procurement.history.index', ['status' => 'archived']))
            ->assertSuccessful()->assertInertia(fn ($page) => $page->where('projects.total', 1)
            ->where('projects.data.0.id', $id));
    }

    public function test_missing_private_file_blocks_archive_even_when_attachment_record_exists(): void
    {
        Storage::fake('local');
        $applicant = $this->user('信息中心');
        $id = $this->application($applicant);
        foreach (['contract', 'purchase_process'] as $kind) {
            $this->attachment($id, $applicant, $kind);
        }
        Storage::disk('local')->delete("procurement/{$id}/contract.pdf");

        $this->actingAs($applicant)->post(route('procurement.archives.store', $id))
            ->assertSessionHasErrors('materials');
        $this->assertDatabaseCount('procurement_archives', 0);
    }

    public function test_registration_upgrade_preserves_customized_rules_and_archived_snapshot(): void
    {
        $admin = $this->user('采购处', 'system_admin');
        $id = $this->application($admin);
        DB::table('procurement_archives')->insert([
            'application_id' => $id, 'archived_by' => $admin->id, 'archived_at' => now(),
            'required_kinds_snapshot' => '["contract","result_announcement"]', 'attachment_ids_snapshot' => '[]',
        ]);
        $migration = require database_path('migrations/2026_11_20_000000_add_self_purchase_result_registration.php');
        $migration->down();
        $rules = DB::table('procurement_archive_rules')->where('application_form', 'self_purchase');
        (clone $rules)->where('kind', 'invoice')->update(['required' => false, 'updated_by' => $admin->id]);

        $migration->up();

        $this->assertEquals(['acceptance', 'contract', 'result_announcement'], (clone $rules)->where('required', true)->orderBy('kind')->pluck('kind')->all());
        $this->assertDatabaseHas('procurement_archive_rules', ['application_form' => 'self_purchase', 'kind' => 'purchase_process', 'required' => false]);
        $this->assertSame('["contract","result_announcement"]', DB::table('procurement_archives')->where('application_id', $id)->value('required_kinds_snapshot'));
    }
}
