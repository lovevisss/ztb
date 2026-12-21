<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ProcurementArchiveHistory
{
    private const STEP_RESULTS = [
        'queued' => '尚未轮到', 'pending' => '待审批', 'approved' => '已通过',
        'returned' => '已退回修改', 'rejected' => '已驳回', 'cancelled' => '已取消',
    ];

    private const APPROVAL_ACTIONS = [
        'submitted' => '提交申请', 'resubmitted' => '重新提交', 'approved' => '审批通过',
        'returned' => '退回修改', 'withdrawn' => '撤回申请', 'rejected' => '驳回申请',
        'reassigned' => '调整审批人', 'duplicate_skipped' => '跳过重复审批',
    ];

    private const EXECUTION_ACTIONS = [
        'draft_saved' => '保存采购结果草稿', 'completed' => '保存采购结果',
        'executor_assigned' => '指定或调整执行人', 'archived' => '归档办结',
    ];

    public function forDisplay(int $applicationId): array
    {
        $rounds = DB::table('approval_steps')
            ->leftJoin('users', 'users.id', '=', 'approval_steps.assignee_id')
            ->where('approval_steps.application_id', $applicationId)
            ->orderBy('attempt')->orderBy('position')
            ->get(['approval_steps.id', 'attempt', 'role_code', 'status', 'opinion', 'acted_at', 'users.name as assignee_name'])
            ->groupBy('attempt')->map(fn (Collection $steps, int $attempt) => [
                'attempt' => $attempt,
                'steps' => $steps->map(fn (object $step) => [
                    'id' => $step->id,
                    'role' => $this->role($step->role_code),
                    'status' => $step->status,
                    'result' => self::STEP_RESULTS[$step->status] ?? '状态未记录',
                    'assignee_name' => $step->assignee_name ?: '姓名未记录',
                    'acted_at' => $step->acted_at,
                    'opinion' => filled($step->opinion) ? $step->opinion : null,
                ]),
            ])->values();

        $approval = $this->events('approval_events', $applicationId);
        $execution = $this->events('procurement_execution_events', $applicationId);
        $ids = $approval->concat($execution)->flatMap(fn (object $event) => array_filter($this->assignment($event)))->unique()->values();
        $names = $ids->isEmpty() ? collect() : DB::table('users')->whereIn('id', $ids)->pluck('name', 'id');

        return [
            'approvalRounds' => $rounds,
            'approvalEvents' => $approval->map(fn (object $event) => $this->displayEvent($event, $names, self::APPROVAL_ACTIONS, '其他审批操作')),
            'executionEvents' => $execution->map(fn (object $event) => $this->displayEvent($event, $names, self::EXECUTION_ACTIONS, '其他执行操作')),
        ];
    }

    private function events(string $table, int $applicationId): Collection
    {
        return DB::table($table.' as events')
            ->leftJoin('users', 'users.id', '=', 'events.actor_id')
            ->where('events.application_id', $applicationId)
            ->orderBy('events.created_at')->orderBy('events.id')
            ->get(['events.id', 'events.event', 'events.details', 'events.created_at', 'users.name as actor_name']);
    }

    private function displayEvent(object $event, Collection $names, array $labels, string $fallback): array
    {
        $details = $event->details;
        $assignment = $this->assignment($event);
        if ($assignment !== []) {
            [$old, $new] = $assignment;
            $newName = $names->get($new) ?: '姓名未记录';
            $oldName = $names->get($old) ?: '姓名未记录';
            $details = match (true) {
                $event->event === 'reassigned' => "审批人由{$oldName}调整为{$newName}",
                $old === '' => "指定{$newName}为执行人",
                default => "执行人由{$oldName}调整为{$newName}",
            };
        } elseif ($event->event === 'duplicate_skipped'
            && preg_match('/^([a-z_]+)：与 ([a-z_]+) 为同一审批人，已跳过$/u', $details ?? '', $roles)) {
            $details = $this->role($roles[1]).'与'.$this->role($roles[2]).'是同一审批人，无需重复审批';
        }

        return [
            'id' => $event->id,
            'label' => $labels[$event->event] ?? $fallback,
            'actor_name' => $event->event === 'duplicate_skipped' ? '系统' : ($event->actor_name ?: '姓名未记录'),
            'created_at' => $event->created_at,
            'details' => filled($details) ? $details : null,
        ];
    }

    private function assignment(object $event): array
    {
        $pattern = match ($event->event) {
            'reassigned' => '/^审批人由\s+([0-9]+)\s+调整为\s+([0-9]+)$/u',
            'executor_assigned' => '/^执行人由\s+([0-9]*)\s+调整为\s+([0-9]+)$/u',
            default => null,
        };

        return $pattern !== null && preg_match($pattern, $event->details ?? '', $matches)
            ? [$matches[1], $matches[2]] : [];
    }

    private function role(string $code): string
    {
        $label = ApprovalTimeline::label($code);

        return $label === $code ? '审批环节' : $label;
    }
}
