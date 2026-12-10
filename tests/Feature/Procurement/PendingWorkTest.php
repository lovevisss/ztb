<?php

namespace Tests\Feature\Procurement;

use App\Models\ProcurementApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PendingWorkTest extends TestCase
{
    use RefreshDatabase;

    private function project(User $user, string $status, ?User $executor = null): ProcurementApplication
    {
        return ProcurementApplication::create([
            'applicant_id' => $user->id, 'department_id' => $user->department_id,
            'executor_id' => $executor?->id, 'status' => $status,
            'application_form' => 'central_tender', 'title' => '设备采购',
        ]);
    }

    public function test_pending_list_is_paginated_and_only_includes_executable_unfinished_projects(): void
    {
        $department = DB::table('departments')->insertGetId(['name' => '测试学院']);
        $owner = User::factory()->create(['department_id' => $department]);
        $other = User::factory()->create(['department_id' => $department]);
        foreach (['approved', 'executing', 'execution_completed'] as $status) {
            $this->project($owner, $status);
        }
        $this->project($other, 'approved', $owner);
        foreach (['draft', 'submitted', 'returned', 'withdrawn', 'rejected', 'archived'] as $status) {
            $this->project($owner, $status);
        }
        $hidden = $this->project($other, 'approved');
        $this->actingAs($owner)->get(route('dashboard'))->assertInertia(fn ($page) => $page->where('pendingWorkCount', 4));
        $this->get(route('procurement.pending-work'))->assertInertia(fn ($page) => $page
            ->component('procurement/PendingWork')->where('projects.total', 4)->has('projects.data', 4));
        $this->put(route('procurement.executions.save', $hidden), ['intent' => 'draft'])->assertForbidden();
        for ($i = 0; $i < 15; $i++) {
            $this->project($owner, 'approved');
        }
        $this->get(route('procurement.pending-work'))->assertInertia(fn ($page) => $page
            ->where('projects.total', 19)->has('projects.data', 15)->where('projects.last_page', 2));
        $this->get(route('procurement.pending-work', ['page' => 2]))->assertInertia(fn ($page) => $page->has('projects.data', 4));
        DB::table('role_user')->insert(['user_id' => $other->id, 'role_id' => DB::table('roles')->where('code', 'procurement_manager')->value('id')]);
        $this->actingAs($other->fresh())->get(route('procurement.pending-work'))->assertInertia(fn ($page) => $page->where('projects.total', 20));
    }

    public function test_registration_stays_pending_until_archive_and_missing_physical_files_are_reported(): void
    {
        Storage::fake('local');
        $department = DB::table('departments')->insertGetId(['name' => '测试学院']);
        $user = User::factory()->create(['department_id' => $department]);
        $project = $this->project($user, 'approved');
        DB::table('procurement_archive_rules')->where('application_form', 'central_tender')->delete();
        DB::table('procurement_archive_rules')->insert(['application_form' => 'central_tender', 'kind' => 'contract', 'required' => true]);
        DB::table('procurement_attachments')->insert([
            'application_id' => $project->id, 'uploaded_by' => $user->id, 'kind' => 'contract',
            'original_name' => '合同.pdf', 'disk' => 'local', 'path' => 'missing-contract.pdf', 'mime_type' => 'application/pdf', 'size' => 4,
        ]);
        $this->actingAs($user)->get(route('procurement.executions.show', $project))->assertInertia(fn ($page) => $page->where('missingArchiveMaterials', ['contract']));
        $this->put(route('procurement.executions.save', $project), [
            'intent' => 'complete', 'actual_amount' => 100, 'supplier' => '测试供应商', 'completed_on' => '2026-12-10', 'result_note' => '成交登记',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('procurement.pending-work'))->assertInertia(fn ($page) => $page->where('projects.data.0.status', 'execution_completed'));
        $this->get(route('procurement.applications.show', $project))->assertInertia(fn ($page) => $page->where('missingArchiveMaterials', ['contract']));
        $this->post(route('procurement.archives.store', $project))->assertSessionHasErrors('materials');
        Storage::disk('local')->put('missing-contract.pdf', 'file');
        $this->post(route('procurement.archives.store', $project))->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('dashboard'))->assertInertia(fn ($page) => $page->where('pendingWorkCount', 0));
        $this->get(route('procurement.pending-work'))->assertInertia(fn ($page) => $page->where('projects.total', 0));
        $this->put(route('procurement.executions.save', $project), ['intent' => 'draft'])->assertForbidden();
    }
}
