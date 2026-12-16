@php
    $show = fn ($value) => filled($value) ? (string) $value : '—';
    $money = fn ($cents) => $cents === null ? '—' : number_format($cents / 100, 2);
    $date = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->format('Y-m-d H:i') : '—';
    $roles = [
        'usage_department_head' => '使用部门负责人', 'department_head' => '申请部门负责人',
        'budget_director' => '经费负责人', 'procurement_head' => '采购管理部门领导',
        'procurement_manager' => '采购管理人员', 'asset_head' => '资产管理部领导',
        'asset_manager' => '资产管理员', 'supervising_leader' => '经费分管院领导',
        'tender_group_representative' => '招投标领导小组代表', 'responsible_department' => '归口部门负责人',
        'finance' => '财务人员', 'school_leader' => '校领导',
    ];
@endphp
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <style>
        @font-face { font-family: 'Noto Sans SC'; src: url('{{ $fontUrl }}') format('truetype'); font-weight: normal; }
        @font-face { font-family: 'Noto Sans SC'; src: url('{{ $fontUrl }}') format('truetype'); font-weight: bold; }
        @page { margin: 17mm 15mm 18mm; }
        body { font-family: 'Noto Sans SC', sans-serif; font-size: 10pt; color: #1f2937; line-height: 1.55; }
        h1 { text-align: center; font-size: 17pt; margin: 0 0 4mm; color: #172339; }
        h2 { font-size: 11pt; margin: 7mm 0 2mm; padding-bottom: 1.5mm; border-bottom: 1px solid #b5c1d1; color: #172339; page-break-after: avoid; }
        p { margin: 0 0 2mm; }
        .meta { text-align: center; margin-bottom: 5mm; color: #4e5267; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        th, td { border: 1px solid #9ca9b9; padding: 2mm 2.4mm; vertical-align: top; word-wrap: break-word; }
        th { background: #edf2f8; font-weight: normal; text-align: left; }
        tr { page-break-inside: avoid; }
        thead { display: table-header-group; }
        .label { background: #f5f7fa; width: 18%; }
        .amount { text-align: right; white-space: nowrap; }
        .text { white-space: pre-wrap; }
        .note { color: #4e5267; font-size: 9pt; margin-top: 2mm; }
        .footer { position: fixed; bottom: -11mm; width: 100%; text-align: center; font-size: 8pt; color: #697187; }
    </style>
</head>
<body>
<div class="footer">{{ $application->project_number }} · 系统审批记录</div>
<h1>{{ $application->application_form === 'central_tender' ? '统一招标采购申请审批表' : '部门自行采购申请审批表' }}</h1>
<p class="meta">项目编号：{{ $show($application->project_number) }}　｜　第 {{ $attempt }} 轮审批　｜　提交时间：{{ $date($submittedAt) }}</p>

<table>
    <tr><td class="label">申报项目</td><td colspan="3">{{ $show($application->title) }}</td></tr>
    <tr><td class="label">申请部门</td><td>{{ $show($departmentName) }}</td><td class="label">项目经办人</td><td>{{ $show($applicantName) }}</td></tr>
    <tr><td class="label">使用部门</td><td>{{ $show($usageDepartmentName) }}</td><td class="label">经办人电话</td><td>{{ $show($application->contact_phone) }}</td></tr>
    <tr><td class="label">项目预算</td><td>¥{{ $money($application->budget_cents) }}</td><td class="label">拟采购方式</td><td>{{ $show($application->purchase_method) }}</td></tr>
    <tr><td class="label">项目负责人</td><td>{{ $show($application->project_leader) }}</td><td class="label">项目归属</td><td>{{ $show($application->category) }}</td></tr>
    <tr><td class="label">经费列支</td><td>{{ $show($application->funding_source) }}</td><td class="label">归口部门</td><td>{{ $show($application->responsible_department) }}</td></tr>
</table>

<h2>经费明细</h2>
<table>
    <thead><tr><th style="width: 22%">经费代码</th><th>经费名称</th><th style="width: 20%">负责人</th><th style="width: 22%">使用金额（元）</th></tr></thead>
    <tbody>
    @forelse ($allocations as $allocation)
        <tr><td>{{ $show($allocation->code) }}</td><td>{{ $show($allocation->name) }}</td><td>{{ $show($allocation->director) }}</td><td class="amount">{{ $money($allocation->amount_cents) }}</td></tr>
    @empty
        <tr><td colspan="4">—</td></tr>
    @endforelse
    </tbody>
</table>

<h2>{{ $application->category === '工程类' ? '工程信息' : '采购清单' }}</h2>
@if ($application->category === '工程类')
    <table>
        @foreach ([['工程名称', $engineering?->project_name], ['项目建设内容', $engineering?->construction_content], ['项目概况', $engineering?->project_overview], ['项目工期要求', $engineering?->schedule_requirements], ['工程总造价', $engineering?->estimated_cost_cents === null ? null : '¥'.$money($engineering->estimated_cost_cents)]] as [$label, $value])
            <tr><td class="label">{{ $label }}</td><td class="text">{{ $show($value) }}</td></tr>
        @endforeach
    </table>
@else
    <table>
        <thead><tr><th style="width: 7%">序号</th><th style="width: 17%">名称</th><th>技术参数</th><th style="width: 10%">数量</th><th style="width: 14%">单价（元）</th><th style="width: 14%">总价（元）</th><th style="width: 14%">备注</th></tr></thead>
        <tbody>
        @forelse ($items as $item)
            <tr><td>{{ $loop->iteration }}</td><td>{{ $show($item->name) }}</td><td class="text">{{ $show($item->specification) }}</td><td>{{ $item->quantity }} {{ $item->unit }}</td><td class="amount">{{ $money($item->unit_price_cents) }}</td><td class="amount">{{ $money($item->total_cents) }}</td><td class="text">{{ $show($item->remarks) }}</td></tr>
        @empty
            <tr><td colspan="7">—</td></tr>
        @endforelse
        </tbody>
    </table>
@endif

<h2>采购要求与说明</h2>
<table>
    @php
        $requirements = \App\Services\TenderRequirements::rows($application) ?: [
            ['采购要求', $application->procurement_requirements], ['服务要求', $application->service_requirements],
            ['验收标准', $application->acceptance_criteria],
        ];
    @endphp
    @foreach ([...$requirements, ['采购理由', $application->reason], ['特殊采购方式理由', $application->special_purchase_reason], ['预算测算说明', $application->budget_basis_note], ['备注', $application->remarks]] as [$label, $value])
        @if (filled($value)) <tr><td class="label">{{ $label }}</td><td class="text">{{ $value }}</td></tr> @endif
    @endforeach
</table>

<h2>审批意见</h2>
<table>
    <thead><tr><th style="width: 24%">审批节点</th><th>意见</th><th style="width: 18%">审批人</th><th style="width: 22%">处理时间</th></tr></thead>
    <tbody>
    @foreach ($steps as $step)
        <tr><td>{{ $roles[$step->role_code] ?? $step->role_code }}</td><td class="text">{{ $show($step->opinion) }}</td><td>{{ $show($step->assignee_name) }}</td><td>{{ $date($step->acted_at) }}</td></tr>
    @endforeach
    </tbody>
</table>
@if ($skipped->isNotEmpty())
    <p class="note">同一审批人兼任的节点已跳过：{{ $skipped->implode('；') }}</p>
@endif
</body>
</html>
