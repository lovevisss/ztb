<?php

namespace App\Services;

use App\Models\ProcurementApplication;
use Illuminate\Support\Collection;

final class ApprovalTimeline
{
    private const LABELS = [
        'usage_department_head' => '使用部门负责人', 'department_head' => '部门负责人',
        'budget_director' => '经费负责人', 'responsible_department' => '归口部门负责人',
        'procurement_head' => '采购管理部门领导', 'procurement_manager' => '采购管理部门',
        'asset_head' => '资产管理部领导', 'asset_manager' => '资产管理员',
        'supervising_leader' => '经费分管院领导', 'finance' => '财务负责人',
        'tender_group_representative' => '招投标领导小组代表', 'school_leader' => '校领导',
    ];

    public static function label(string $role): string
    {
        return self::LABELS[$role] ?? $role;
    }

    public static function reason(string $source): string
    {
        return '与'.self::label($source).'为同一审批人，无需重复审批';
    }

    // Display only. Never use these rows to authorize actions or evaluate completion.
    public static function rows(ProcurementApplication $application, Collection $steps, Collection $events, Collection $allocations): Collection
    {
        $self = $application->purchase_type === 'self_purchase' || $application->application_form === 'self_purchase';
        $attempt = 0;
        $skips = [];
        $reassigned = [];
        foreach ($events as $event) {
            if (in_array($event->event, ['submitted', 'resubmitted'], true)) {
                $attempt = preg_match('/第\s*(\d+)\s*轮/u', $event->details ?? '', $matches) ? (int) $matches[1] : $attempt + 1;
            } elseif ($event->event === 'duplicate_skipped') {
                $context = json_decode($event->skip_context ?? 'null', true);
                $skips[$context['attempt'] ?? $attempt][] = [$event, $context];
            } elseif ($event->event === 'reassigned') {
                $reassigned[$event->step_id] = true;
            }
        }

        $result = collect();
        foreach ($steps->groupBy('attempt') as $round => $tasks) {
            $rows = $tasks->values()->all();
            foreach ($skips[$round] ?? [] as [$event, $context]) {
                $source = $context['source_role'] ?? null;
                if ($context) {
                    $role = $context['role_code'];
                    $name = $context['assignee_name'];
                    $reason = self::reason($source);
                    $offset = $context['position'] - 1;
                } else {
                    // Older events only recorded the two role codes, without an assignee snapshot.
                    $role = '审批节点';
                    $name = null;
                    $reason = '原记录未注明重复岗位';
                    if (preg_match('/^([a-z_]+)：与 ([a-z_]+) 为同一审批人，已跳过$/u', $event->details ?? '', $matches)) {
                        [, $role, $source] = $matches;
                        $reason = self::reason($source);
                        $sources = $tasks->where('role_code', $source);
                        if ($sources->count() === 1 && ! isset($reassigned[$sources->first()->id])) {
                            $name = $sources->first()->assignee_name;
                        }
                    }
                    $offset = self::legacyOffset($rows, $role, $self);
                }
                $row = self::displayRow($round, $role, $name, 'skipped', $reason);
                $row->source_role = $source;
                array_splice($rows, $offset, 0, [$row]);
            }

            if ($self && ! in_array('budget_director', array_column($rows, 'role_code'), true)) {
                // The current allocation snapshot cannot establish who held the role before an edit.
                $names = null;
                if ($round === (int) $application->approval_attempt && ! in_array($application->status, ['draft', 'withdrawn', 'returned'], true)) {
                    $names = $allocations->pluck('director')->filter()->unique()->implode('、');
                }
                $offset = self::legacyOffset($rows, 'budget_director', true);
                array_splice($rows, $offset, 0, [self::displayRow($round, 'budget_director', $names, 'unset', '该轮未设置经费负责人审批')]);
            }
            $result->push(...$rows);
        }

        return $result;
    }

    private static function displayRow(int $attempt, string $role, ?string $name, string $status, string $reason): object
    {
        return (object) [
            'attempt' => $attempt, 'role_code' => $role, 'assignee_name' => $name ?: '未记录',
            'status' => $status, 'result' => $status === 'skipped' ? '已跳过' : '原流程未设置',
            'reason' => $reason,
        ];
    }

    private static function legacyOffset(array $rows, string $role, bool $self): int
    {
        $order = $self
            ? ['department_head', 'budget_director', 'responsible_department', 'asset_manager', 'asset_head', 'procurement_manager', 'finance', 'supervising_leader']
            : ['usage_department_head', 'department_head', 'budget_director', 'procurement_head', 'procurement_manager', 'asset_head', 'supervising_leader', 'tender_group_representative'];
        $rank = array_flip($order);
        foreach ($rows as $index => $row) {
            if (($rank[$row->role_code] ?? PHP_INT_MAX) > ($rank[$role] ?? PHP_INT_MAX)) {
                return $index;
            }
        }

        return count($rows);
    }
}
