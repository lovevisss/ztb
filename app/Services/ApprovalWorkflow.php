<?php

namespace App\Services;

use App\Models\ProcurementApplication;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ApprovalWorkflow
{
    public function start(ProcurementApplication $application): void
    {
        $template = DB::table('approval_templates')
            ->where('is_active', true)
            ->where('purchase_type', $application->purchase_type)
            ->where('min_budget_cents', '<=', $application->budget_cents)
            ->where(function ($query) use ($application) {
                $query->whereNull('max_budget_cents')->orWhere('max_budget_cents', '>', $application->budget_cents);
            })
            ->where(function ($query) use ($application) {
                $query->whereNull('applicant_department_id')->orWhere('applicant_department_id', $application->department_id);
            })
            ->where(function ($query) use ($application) {
                $query->whereNull('responsible_department')->orWhere('responsible_department', $application->responsible_department);
            })
            ->orderByRaw('CASE WHEN applicant_department_id IS NOT NULL THEN 1 ELSE 0 END + CASE WHEN responsible_department IS NOT NULL THEN 1 ELSE 0 END DESC')
            ->orderByDesc('version')
            ->first();

        if ($template === null) {
            throw ValidationException::withMessages(['budget' => '当前项目没有可用的审批流程，请联系采购管理部门。']);
        }

        $resolved = [];
        if ($application->purchase_type === 'self_purchase') {
            $resolved = $this->selfPurchaseSteps($application, $template->id);
        } else {
            if ($application->application_form === 'central_tender' && $application->has_usage_department && $application->usage_department_id !== null) {
                $resolved[] = ['role_code' => 'usage_department_head', 'assignee_id' => $this->departmentHead($application->usage_department_id, '使用部门')];
            }
            $resolved[] = ['role_code' => 'department_head', 'assignee_id' => $this->departmentHead($application->department_id, '申请部门')];

            array_push($resolved, ...$this->budgetDirectors($application));
            foreach (['procurement_head', 'procurement_manager', 'asset_head'] as $role) {
                $configured = DB::table('approval_template_steps')->where('template_id', $template->id)
                    ->where('role_code', $role)->value('assignee_id');
                if ($configured !== null && ! DB::table('users')->where('id', $configured)->where('is_active', true)->exists()) {
                    throw ValidationException::withMessages(['approvers' => '审批岗位'.$this->roleName($role).'的流程指定账号已停用。']);
                }
                $default = $configured === null
                    ? DB::table('approval_role_defaults')->where('role_code', $role)->value('user_id') : null;
                if ($default !== null && ! DB::table('users')->where('id', $default)->where('is_active', true)->exists()) {
                    throw ValidationException::withMessages(['approvers' => '审批岗位'.$this->roleName($role).'的默认审批人账号已停用。']);
                }
                $resolved[] = ['role_code' => $role, 'assignee_id' => $configured !== null
                    ? (int) $configured : ($default !== null ? (int) $default : $this->roleUser($role))];
            }
            $mapping = DB::table('procurement_department_approvers')->where('department_id', $application->department_id)->first();
            if ($mapping === null) {
                throw ValidationException::withMessages(['department_id' => '申请人所在部门尚未配置经费分管院领导。']);
            }
            if (! DB::table('users')->where('id', $mapping->supervising_leader_id)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['department_id' => '经费分管院领导账号已停用，请联系管理员。']);
            }
            $resolved[] = ['role_code' => 'supervising_leader', 'assignee_id' => (int) $mapping->supervising_leader_id];

            $representative = DB::table('approval_role_defaults')->where('role_code', 'tender_group_representative')->value('user_id');
            if ($representative === null) {
                throw ValidationException::withMessages(['approvers' => '尚未配置招投标领导小组代表，请联系系统管理员在“其他审批人”中设置。']);
            }
            if (! DB::table('users')->where('id', $representative)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['approvers' => '招投标领导小组代表账号已停用，请联系系统管理员更换。']);
            }
            $resolved[] = ['role_code' => 'tender_group_representative', 'assignee_id' => (int) $representative];
        }

        $attempt = $application->approval_attempt + 1;
        $seen = [];
        $skipped = [];
        $tasks = [];
        foreach ($resolved as $index => $step) {
            $person = $step['assignee_id'];
            // A prior decision in another role cannot supply the manager's mandatory evidence.
            $requiresEvidence = $application->purchase_method === '单一来源' && $step['role_code'] === 'procurement_manager';
            if (isset($seen[$person]) && ! $requiresEvidence) {
                $skipped[] = $step + [
                    'attempt' => $attempt, 'position' => $index + 1,
                    'source_role' => $seen[$person]['role_code'],
                    'source_position' => $seen[$person]['position'],
                ];
                continue;
            }
            $seen[$person] = ['role_code' => $step['role_code'], 'position' => $index + 1];
            $tasks[] = $step;
        }

        $application->update([
            'status' => 'submitted',
            'approval_template_id' => $template->id,
            'approval_attempt' => $attempt,
            'submitted_at' => now(),
        ]);

        foreach ($tasks as $index => $step) {
            DB::table('approval_steps')->insert([
                'application_id' => $application->id,
                'template_id' => $template->id,
                'attempt' => $attempt,
                'position' => $index + 1,
                'role_code' => $step['role_code'],
                'assignee_id' => $step['assignee_id'],
                'status' => $index === 0 ? 'pending' : 'queued',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('approval_events')->insert([
            'application_id' => $application->id,
            'actor_id' => $application->applicant_id,
            'event' => $attempt === 1 ? 'submitted' : 'resubmitted',
            'details' => "第 {$attempt} 轮审批，流程版本 {$template->version}",
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if (! $skipped) {
            return;
        }
        $names = DB::table('users')->whereIn('id', array_column($skipped, 'assignee_id'))->pluck('name', 'id');
        foreach ($skipped as $context) {
            $context['assignee_name'] = $names[$context['assignee_id']] ?? '未记录';
            DB::table('approval_events')->insert([
                'application_id' => $application->id, 'actor_id' => $application->applicant_id,
                'event' => 'duplicate_skipped', 'details' => ApprovalTimeline::label($context['role_code']).'：'.ApprovalTimeline::reason($context['source_role']),
                'skip_context' => json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function departmentHead(int $departmentId, string $kind): int
    {
        $name = DB::table('departments')->where('id', $departmentId)->value('name') ?? (string) $departmentId;
        $manual = DB::table('department_head_assignments')->where('department_id', $departmentId)->value('user_id');
        if ($manual !== null) {
            if (! DB::table('users')->where('id', $manual)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['approvers' => "{$kind}「{$name}」手动指定的负责人账号已停用，请联系管理员。"]);
            }

            return (int) $manual;
        }

        $id = DB::table('users')->join('role_user', 'role_user.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->where('roles.code', 'department_head')->where('users.is_active', true)
            ->where('users.department_id', $departmentId)->min('users.id');
        if ($id === null) {
            throw ValidationException::withMessages(['approvers' => "{$kind}「{$name}」尚未配置有效负责人，请联系管理员在“部门负责人”中设置。"]);
        }

        return (int) $id;
    }

    private function budgetDirectors(ProcurementApplication $application): array
    {
        $steps = [];
        $allocations = DB::table('procurement_budget_allocations')->where('application_id', $application->id)
            ->orderBy('id')->get(['name', 'charge_sno']);
        if ($allocations->isEmpty()) {
            throw ValidationException::withMessages(['allocations' => '请先填写经费代码及金额明细。']);
        }
        $accounts = $allocations->map(fn ($allocation) => trim((string) $allocation->charge_sno))->unique();
        $users = DB::table('users')->where('is_active', true)->whereIn('school_account', $accounts)
            ->pluck('id', 'school_account');
        foreach ($allocations as $allocation) {
            $account = trim((string) $allocation->charge_sno);
            $userId = $account === '' ? null : $users->get($account);
            if ($userId === null) {
                throw ValidationException::withMessages(['allocations' => "经费「{$allocation->name}」的负责人缺少有效工号或系统账号。"]);
            }
            $steps[] = ['role_code' => 'budget_director', 'assignee_id' => (int) $userId];
        }

        return $steps;
    }

    private function selfPurchaseSteps(ProcurementApplication $application, int $templateId): array
    {
        $steps = [['role_code' => 'department_head', 'assignee_id' => $this->departmentHead($application->department_id, '申请部门')]];
        array_push($steps, ...$this->budgetDirectors($application));
        $responsible = $application->responsible_department_id ?? $application->department_id;
        $assetResponsible = $responsible !== $application->department_id
            && app(SelfPurchaseDepartments::class)->isAssetDepartment($responsible);
        if ($responsible !== $application->department_id && ! $assetResponsible) {
            $steps[] = ['role_code' => 'responsible_department', 'assignee_id' => $this->departmentHead($responsible, '归口部门')];
        }
        // Asset-department routing and furniture/equipment routing share the same two reviewers.
        if ($assetResponsible || $application->has_furniture || $application->has_equipment_asset) {
            $steps[] = ['role_code' => 'asset_manager', 'assignee_id' => $this->configuredRoleUser('asset_manager', $templateId)];
            $steps[] = ['role_code' => 'asset_head', 'assignee_id' => $this->configuredRoleUser('asset_head', $templateId)];
        }
        $steps[] = ['role_code' => 'procurement_manager', 'assignee_id' => $this->configuredRoleUser('procurement_manager', $templateId)];
        $steps[] = ['role_code' => 'finance', 'assignee_id' => $this->configuredRoleUser('finance', $templateId)];
        if ($application->budget_cents > ProcurementThreshold::SELF_LEADER_CENTS) {
            $mapping = DB::table('procurement_department_approvers')->where('department_id', $application->department_id)->first();
            if ($mapping === null || ! DB::table('users')->where('id', $mapping->supervising_leader_id)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['approvers' => '申请部门尚未配置有效的经费分管院领导。']);
            }
            $steps[] = ['role_code' => 'supervising_leader', 'assignee_id' => (int) $mapping->supervising_leader_id];
        }

        return $steps;
    }

    private function configuredRoleUser(string $role, int $templateId): int
    {
        $id = DB::table('approval_template_steps')->where('template_id', $templateId)->where('role_code', $role)->value('assignee_id')
            ?? DB::table('approval_role_defaults')->where('role_code', $role)->value('user_id');
        if ($id !== null) {
            if (! DB::table('users')->where('id', $id)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['approvers' => '审批岗位'.$this->roleName($role).'的指定账号已停用。']);
            }

            return (int) $id;
        }

        return $this->roleUser($role);
    }

    private function roleUser(string $roleCode, ?int $departmentId = null): int
    {
        $query = DB::table('users')
            ->join('role_user', 'role_user.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->where('roles.code', $roleCode)
            ->where('users.is_active', true);

        if ($departmentId !== null) {
            $query->where('users.department_id', $departmentId);
        }
        $ids = $query->distinct()->pluck('users.id');
        if ($roleCode === 'department_head' && $ids->isNotEmpty()) {
            return (int) $ids->min();
        }
        if ($ids->count() !== 1) {
            $reason = $ids->isEmpty() ? '尚无有效人员' : '匹配到多名有效人员';
            throw ValidationException::withMessages(['approvers' => '审批岗位'.$this->roleName($roleCode)."{$reason}，请联系管理员配置默认审批人。"]);
        }

        return (int) $ids->first();
    }

    private function roleName(string $roleCode): string
    {
        return match ($roleCode) {
            'procurement_head' => '采购管理部门领导',
            'procurement_manager' => '采购管理人员',
            'asset_head' => '资产管理部领导',
            'asset_manager' => '资产管理员',
            'finance' => '财务负责人',
            default => $roleCode,
        };
    }
}
