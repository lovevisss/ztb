<?php

namespace App\Http\Controllers;

use App\Models\ProcurementApplication;
use App\Services\ProcurementAccess;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ProcurementApprovalExportController extends Controller
{
    public function __invoke(Request $request, ProcurementApplication $application, ProcurementAccess $access): Response
    {
        abort_unless($access->canView($request->user(), $application), 403);
        abort_unless(in_array($application->status, ['approved', 'executing', 'execution_completed', 'archived'], true), 403);

        $attempt = (int) $application->approval_attempt;
        $steps = DB::table('approval_steps as steps')
            ->leftJoin('users as assignees', 'assignees.id', '=', 'steps.assignee_id')
            ->where('steps.application_id', $application->id)->where('steps.attempt', $attempt)
            ->orderBy('steps.position')
            ->get(['steps.role_code', 'steps.status', 'steps.opinion', 'steps.acted_at', 'assignees.name as assignee_name']);
        abort_if($steps->isEmpty() || $steps->contains(fn ($step) => $step->status !== 'approved'), 409, '该项目没有完整的通过审批记录。');

        $submission = DB::table('approval_events')->where('application_id', $application->id)
            ->whereIn('event', ['submitted', 'resubmitted'])->orderBy('id')->skip($attempt - 1)->first();
        $nextSubmissionId = $submission === null ? null : DB::table('approval_events')
            ->where('application_id', $application->id)->whereIn('event', ['submitted', 'resubmitted'])
            ->where('id', '>', $submission->id)->orderBy('id')->value('id');
        $skipped = $submission === null ? collect() : DB::table('approval_events')
            ->where('application_id', $application->id)->where('event', 'duplicate_skipped')
            ->where('id', '>', $submission->id)
            ->when($nextSubmissionId !== null, fn ($query) => $query->where('id', '<', $nextSubmissionId))
            ->orderBy('id')->pluck('details');

        $data = [
            'application' => $application,
            'applicantName' => DB::table('users')->where('id', $application->applicant_id)->value('name'),
            'departmentName' => DB::table('departments')->where('id', $application->department_id)->value('name'),
            'usageDepartmentName' => $application->usage_department_id === null ? null : DB::table('departments')->where('id', $application->usage_department_id)->value('name'),
            'allocations' => DB::table('procurement_budget_allocations')->where('application_id', $application->id)->orderBy('id')->get(),
            'items' => DB::table('procurement_line_items')->where('application_id', $application->id)->orderBy('position')->get(),
            'engineering' => DB::table('procurement_engineering_details')->where('application_id', $application->id)->first(),
            'steps' => $steps,
            'skipped' => $skipped,
            'attempt' => $attempt,
            'submittedAt' => $submission?->created_at ?? $application->submitted_at,
            'fontUrl' => str_replace('\\', '/', base_path('resources/fonts/NotoSansSC-Regular.ttf')),
        ];

        $options = new Options();
        $options->set('chroot', base_path());
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'Noto Sans SC');
        $options->set('isFontSubsettingEnabled', true);
        ini_set('memory_limit', '512M');
        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('procurement.approval-export', $data)->render(), 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();

        $name = preg_replace('/[^A-Za-z0-9_-]/', '_', $application->project_number ?: 'CG-'.$application->id);

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$name.'-approval.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
