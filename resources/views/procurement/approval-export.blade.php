@php
    $show = fn ($value) => filled($value) ? (string) $value : '—';
    $money = fn ($cents) => $cents === null ? '—' : number_format($cents / 100, 2);
    $date = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->format('Y年m月d日 H:i') : '—';
    // Dompdf cannot split a table row. Allow breaks between bounded blocks of long text.
    $blocks = static function ($value, int $columns = 34): array {
        $result = [];
        $linesPerBlock = 12;
        $row = 0;
        foreach (preg_split('/\R/u', (string) $value) as $line) {
            foreach (mb_str_split($line, $columns) ?: [''] as $i => $part) {
                $block = intdiv($row++, $linesPerBlock);
                if (! isset($result[$block])) {
                    $result[$block] = '';
                } elseif ($i === 0) {
                    $result[$block] .= "\n";
                }
                $result[$block] .= $part;
            }
        }
        return $result;
    };
    $requirements = \App\Services\TenderRequirements::rows($application) ?: [
        ['采购要求', $application->procurement_requirements], ['服务要求', $application->service_requirements],
        ['验收标准', $application->acceptance_criteria],
    ];
    $details = [];
    foreach ($requirements as [$label, $value]) {
        if (filled($value)) {
            $details[] = $label === '采购要求' ? $value : $label.'：'.$value;
        }
    }
    $departments = new \App\Services\ApprovalExportDepartments(
        $application, $steps, $departmentName, $usageDepartmentName,
        $responsibleDepartmentName ?? $application->responsible_department,
    );
    $extra = [
        ['需求部门', $departments->demand, '归口管理部门', $departments->responsible],
        ['经办人电话', $application->contact_phone, '项目负责人', $application->project_leader],
        ['经费列支', $application->funding_source, null, null],
    ];
@endphp
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <style>
        @font-face { font-family: 'Noto Sans SC'; src: url('{{ $fontUrl }}') format('truetype'); }
        @page { margin: 14mm 15mm 17mm; }
        body { margin: 0; font-family: 'Noto Sans SC', sans-serif; font-size: 10.5pt; line-height: 1.2; color: black; }
        h1 { text-align: center; font-size: 18pt; font-weight: bold; margin: 0 0 4mm; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        th, td { border: 0.6pt solid black; padding: 2mm; vertical-align: middle; word-wrap: break-word; }
        th { font-weight: normal; text-align: center; width: 20%; }
        .meta td { border: none; padding: 0 0 2.5mm; }
        .right { text-align: right; }
        .items { font-size: 9.5pt; }
        .items th, .items td { padding: 1.6mm 1mm; }
        .items td { height: 7mm; }
        .center { text-align: center; }
        .text { white-space: pre-wrap; }
        .role { font-size: 10pt; padding: 1mm; }
        .opinion { min-height: 9mm; }
        .signature { text-align: right; font-size: 9.5pt; }
        .footer { position: fixed; bottom: -10mm; width: 100%; text-align: center; font-size: 9pt; }
        .page:before { content: counter(page); }
        tr { page-break-inside: avoid; }
        thead { display: table-header-group; }
    </style>
</head>
<body>
<div class="footer">项目编号：{{ $show($application->project_number) }}　　第 {{ $attempt }} 轮审批　　第 <span class="page"></span> 页</div>
<h1>{{ ($application->application_form ?? $application->purchase_type) === 'central_tender' ? '统一招标采购申请审批表' : '部门自行采购申请审批表' }}</h1>
<table class="meta">
    <tr><td style="width: 62%">申购部门：{{ $show($departmentName) }}</td><td class="right">申请日期：{{ $date($submittedAt) }}</td></tr>
</table>
<table>
    <tr><th>申报采购项目</th><td style="width: 30%">{{ $show($application->title) }}</td><th>项目经办人</th><td>{{ $show($applicantName) }}</td></tr>
    <tr><th>项目预算</th><td>¥{{ $money($application->budget_cents) }}</td><th>项目归属</th><td>{{ $show($application->category) }}</td></tr>
    @forelse ($allocations as $allocation)
        <tr>
            <th>经费名称及代码</th>
            <td colspan="3">{{ $show($allocation->name) }}（{{ $show($allocation->code) }}）　负责人：{{ $show($allocation->director) }}　¥{{ $money($allocation->amount_cents) }}</td>
        </tr>
    @empty
        <tr><th>经费名称及代码</th><td colspan="3">—</td></tr>
    @endforelse
    @foreach ($extra as [$left, $a, $right, $b])
        @if (filled($a) && filled($b))
            <tr><th>{{ $left }}</th><td>{{ $a }}</td><th>{{ $right }}</th><td>{{ $b }}</td></tr>
        @elseif (filled($a) || filled($b))
            <tr><th>{{ filled($a) ? $left : $right }}</th><td colspan="3">{{ filled($a) ? $a : $b }}</td></tr>
        @endif
    @endforeach
    <tr><th>采购方式</th><td colspan="3">{{ $show($application->purchase_method) }}</td></tr>
    @if ($application->is_special_purchase)
        @foreach ($blocks($application->special_purchase_reason) as $part)
            <tr><th>特殊采购方式<br>申请理由</th><td class="text" colspan="3">{{ $part }}</td></tr>
        @endforeach
    @endif
</table>
@if ($application->category === '工程类')
    <table>
        @foreach ([['工程名称', $engineering?->project_name], ['项目建设内容', $engineering?->construction_content], ['项目概况', $engineering?->project_overview], ['项目工期要求', $engineering?->schedule_requirements], ['工程总造价', $engineering?->estimated_cost_cents === null ? null : '¥'.$money($engineering->estimated_cost_cents)]] as [$label, $value])
            @foreach ($blocks($show($value)) as $part)
                <tr><th>{{ $label }}</th><td class="text">{{ $part }}</td></tr>
            @endforeach
        @endforeach
    </table>
@else
    <table class="items">
        <thead><tr>
            <th style="width: 6%">序号</th><th style="width: 14%">项目名称</th><th style="width: 28%">技术参数、配置</th>
            <th style="width: 10%">数量</th><th style="width: 14%">单价（元）</th><th style="width: 14%">总价（元）</th><th style="width: 14%">备注</th>
        </tr></thead>
        <tbody>
        @forelse ($items as $item)
            @php
                $names = $blocks($item->name, 6);
                $specs = $blocks($item->specification, 12);
                $remarks = $blocks($item->remarks, 6);
                $count = max(count($names), count($specs), count($remarks));
            @endphp
            @for ($i = 0; $i < $count; $i++)
                <tr>
                    <td class="center">{{ $loop->iteration }}{{ $i ? '续' : '' }}</td>
                    <td class="text">{{ $names[$i] ?? '' }}</td><td class="text">{{ $specs[$i] ?? '' }}</td>
                    <td class="center">{{ $i ? '' : preg_replace('/\.?0+$/', '', number_format($item->quantity, 3, '.', '')).$item->unit }}</td>
                    <td class="right">{{ $i ? '' : $money($item->unit_price_cents) }}</td>
                    <td class="right">{{ $i ? '' : $money($item->total_cents) }}</td>
                    <td class="text">{{ $remarks[$i] ?? '' }}</td>
                </tr>
            @endfor
        @empty
            <tr><td colspan="7">—</td></tr>
        @endforelse
        </tbody>
    </table>
@endif
<table>
    @foreach ([['采购要求', implode("\n", $details)], ['采购理由', $application->reason], ['预算测算说明', $application->budget_basis_note], ['备注', $application->remarks]] as [$label, $value])
        @if (filled($value))
            @foreach ($blocks($value) as $part)
                <tr><th>{{ $label }}{{ $loop->first ? '' : '（续）' }}</th><td class="text">{{ $part }}</td></tr>
            @endforeach
        @endif
    @endforeach
    @foreach ($departments->rows($steps) as $step)
        @php($role = $departments->label($step->role_code))
        @if (($step->status ?? null) === 'missing')
            <tr><th class="role">{{ $role }}<br>意见</th><td>未记录</td></tr>
            @continue
        @endif
        @if (isset($step->reason))
            @php($reason = isset($step->source_role) ? '与'.$departments->label($step->source_role).'为同一审批人，无需重复审批' : $step->reason)
            <tr>
                <th class="role">{{ $role }}</th>
                <td>{{ $step->assignee_name }}　{{ $step->result }}（{{ $reason }}）</td>
            </tr>
            @continue
        @endif
        @php($opinion = ($step->status ?? null) === 'approved' && ! preg_match('/\S/u', (string) $step->opinion) ? '同意' : $step->opinion)
        @foreach ($blocks($opinion) as $part)
            <tr>
                <th class="role">{{ $role }}<br>意见{{ $loop->first ? '' : '（续）' }}</th>
                <td>
                    <div class="opinion text">{{ $part }}</div>
                    @if ($loop->last)
                        <div class="signature">{{ $show($step->assignee_name) }}　{{ $date($step->acted_at) }}</div>
                    @endif
                </td>
            </tr>
        @endforeach
    @endforeach
</table>
</body>
</html>
