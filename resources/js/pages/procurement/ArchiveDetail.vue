<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import ArchiveEventList, {
    type ArchiveEvent,
} from '@/components/procurement/ArchiveEventList.vue';
import { canPreviewAttachment } from '@/lib/procurement-attachment';

type Step = {
    id: number;
    role: string;
    status: string;
    result: string;
    assignee_name: string;
    acted_at: string | null;
    opinion: string | null;
};
type Attachment = { uploader_name: string; created_at: string | null;
    id: number;
    kind: string;
    original_name: string;
    size: number;
    mime_type: string | null;
};
defineProps<{
    application: {
        id: number;
        title: string;
        project_number: string;
        budget_cents: number;
        application_form: string;
        status: string;
        reason: string | null;
        submitted_at: string | null;
    };
    archive: {
        archived_at: string;
        required_kinds_snapshot: string;
        attachment_ids_snapshot: string;
    };
    execution: {
        actual_amount_cents: number;
        supplier: string;
        supplier_contact_name: string | null;
        supplier_contact_phone: string | null;
        registered_at: string | null;
        completed_on: string;
        result_note: string;
    };
    approvalRounds: { attempt: number; steps: Step[] }[];
    approvalEvents: ArchiveEvent[];
    executionEvents: ArchiveEvent[];
    attachments: Attachment[];
}>();
const stepTones: Record<string, string> = {
    approved: 'success',
    returned: 'warning',
    pending: 'warning',
    rejected: 'danger',
};
const kindLabels: Record<string, string> = {
    single_source_basis: '单一来源采购依据',
    meeting_notice: '党政联席会抄告单',
    contract: '采购合同',
    result_announcement: '结果公告',
    acceptance: '验收材料',
    invoice: '发票',
    other_execution: '其他执行材料',
    purchase_process: '采购过程文件',
    requirement: '采购需求',
    budget_basis: '预算依据',
};
</script>

<template>
    <Head :title="`项目档案 · ${application.title}`" />
    <main
        class="mx-auto max-w-6xl px-[var(--brand-space-24)] py-[var(--brand-space-32)] md:px-[var(--brand-space-32)] md:py-[var(--brand-space-32)]"
    >
        <Link
            href="/procurement/history?status=archived"
            class="text-sm text-[var(--brand-primary)] hover:underline"
            >← 返回已归档项目</Link
        >
        <header
            class="mt-[var(--brand-space-32)] flex flex-wrap justify-between gap-[var(--brand-space-24)] border-b border-[var(--brand-border)] pb-[var(--brand-space-32)]"
        >
            <div>
                <p class="font-mono text-xs text-[var(--brand-primary)]">
                    {{ application.project_number }}
                </p>
                <h1
                    class="mt-[var(--brand-space-8)] font-sans text-3xl font-semibold text-[var(--brand-title)]"
                >
                    {{ application.title }}
                </h1>
                <p
                    class="mt-[var(--brand-space-16)] text-sm text-[var(--brand-muted)]"
                >
                    {{
                        application.application_form === 'central_tender'
                            ? '统一招标'
                            : '部门自行采购'
                    }}
                    · 已归档 · {{ archive.archived_at.slice(0, 10) }}
                </p>
            </div>
            <div class="text-right text-sm text-[var(--brand-body)]">
                申请预算
                <strong
                    class="block font-sans text-2xl text-[var(--brand-title)]"
                    >¥{{
                        (application.budget_cents / 100).toLocaleString('zh-CN')
                    }}</strong
                >
            </div>
        </header>
        <div
            class="mt-[var(--brand-space-32)] grid gap-[var(--brand-space-32)] lg:grid-cols-2"
        >
            <section
                class="rounded-[var(--brand-radius-lg)] border border-[var(--brand-border)] bg-[var(--brand-card)] p-[var(--brand-space-24)] shadow-sm"
            >
                <h2 class="font-sans text-xl text-[var(--brand-title)]">
                    申请与执行
                </h2>
                <dl
                    class="mt-[var(--brand-space-24)] grid grid-cols-2 gap-[var(--brand-space-24)] text-sm"
                >
                    <div>
                        <dt class="text-[var(--brand-muted)]">申请提交</dt>
                        <dd
                            class="mt-[var(--brand-space-8)] text-[var(--brand-title)]"
                        >
                            {{ application.submitted_at?.slice(0, 10) ?? '—' }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-[var(--brand-muted)]">完成日期</dt>
                        <dd
                            class="mt-[var(--brand-space-8)] text-[var(--brand-title)]"
                        >
                            {{ execution.completed_on.slice(0, 10) }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-[var(--brand-muted)]">实际金额</dt>
                        <dd
                            class="mt-[var(--brand-space-8)] text-[var(--brand-title)]"
                        >
                            ¥{{
                                (
                                    execution.actual_amount_cents / 100
                                ).toLocaleString('zh-CN')
                            }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-[var(--brand-muted)]">成交供应商</dt>
                        <dd
                            class="mt-[var(--brand-space-8)] text-[var(--brand-title)]"
                        >
                            {{ execution.supplier }}
                        </dd>
                    </div>
                    <div v-if="execution.supplier_contact_name">
                        <dt class="text-[var(--brand-muted)]">供应商联系人</dt>
                        <dd class="mt-2 break-words text-[var(--brand-title)]">{{ execution.supplier_contact_name }}</dd>
                    </div>
                    <div v-if="execution.supplier_contact_phone">
                        <dt class="text-[var(--brand-muted)]">供应商联系电话</dt>
                        <dd class="mt-2 break-words text-[var(--brand-title)]">{{ execution.supplier_contact_phone }}</dd>
                    </div>
                    <div v-if="application.application_form === 'self_purchase' && execution.registered_at">
                        <dt class="text-[var(--brand-muted)]">登记时间</dt>
                        <dd class="mt-2 text-[var(--brand-title)]">{{ execution.registered_at.slice(0, 19) }}</dd>
                    </div>
                </dl>
                <p
                    v-if="application.reason"
                    class="mt-[var(--brand-space-24)] text-sm whitespace-pre-wrap text-[var(--brand-body)]"
                >
                    {{ application.reason }}
                </p>
                <p
                    class="mt-[var(--brand-space-24)] text-sm whitespace-pre-wrap text-[var(--brand-body)]"
                >
                    {{ execution.result_note }}
                </p>
                <Link
                    :href="`/procurement/applications/${application.id}`"
                    class="mt-[var(--brand-space-24)] inline-block text-sm text-[var(--brand-primary)] underline"
                    >查看完整申请内容</Link
                >
            </section>
            <section
                class="rounded-[var(--brand-radius-lg)] border border-[var(--brand-border)] bg-[var(--brand-card)] p-[var(--brand-space-24)] shadow-sm"
            >
                <h2 class="font-sans text-xl text-[var(--brand-title)]">
                    归档附件
                </h2>
                <ul
                    class="mt-[var(--brand-space-24)] divide-y divide-[var(--brand-border)]"
                >
                    <li
                        v-for="file in attachments"
                        :key="file.id"
                        class="flex flex-wrap justify-between gap-[var(--brand-space-8)] py-[var(--brand-space-16)] text-sm"
                    >
                        <span class="text-[var(--brand-muted)]">{{
                            kindLabels[file.kind] ?? file.kind
                        }}</span>
                        <span class="flex flex-wrap items-center gap-[var(--brand-space-16)]">
                            <span class="break-all text-[var(--brand-body)]">{{ file.original_name }}<small class="mt-1 block text-xs text-[var(--brand-muted)]">{{ file.uploader_name }} · {{ file.created_at?.slice(0, 16) }}</small></span>
                            <a v-if="canPreviewAttachment(file.mime_type)" :href="`/procurement/attachments/${file.id}/preview`" target="_blank" rel="noopener noreferrer" class="font-medium text-[var(--brand-primary)] hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--brand-primary)]">预览</a>
                            <a :href="`/procurement/attachments/${file.id}/download`" class="font-medium text-[var(--brand-primary)] hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--brand-primary)]">下载</a>
                        </span>
                    </li>
                </ul>
            </section>
            <section
                class="min-w-0 rounded-[var(--brand-radius-lg)] border border-[var(--brand-border)] bg-[var(--brand-card)] p-[var(--brand-space-24)] shadow-sm"
            >
                <h2 class="font-sans text-xl text-[var(--brand-title)]">
                    审批记录
                </h2>
                <p
                    v-if="!approvalRounds.length"
                    class="mt-[var(--brand-space-24)] text-sm text-[var(--brand-muted)]"
                >
                    暂无审批环节记录
                </p>
                <div
                    v-for="round in approvalRounds"
                    :key="round.attempt"
                    class="mt-[var(--brand-space-24)]"
                >
                    <h3 class="text-sm font-semibold text-[var(--brand-title)]">
                        第 {{ round.attempt }} 轮审批
                    </h3>
                    <ol
                        class="mt-[var(--brand-space-8)] divide-y divide-[var(--brand-border)] border-l border-[var(--brand-border)] pl-[var(--brand-space-16)] text-sm"
                    >
                        <li
                            v-for="step in round.steps"
                            :key="step.id"
                            class="py-[var(--brand-space-16)]"
                        >
                            <div
                                class="flex flex-wrap items-center gap-[var(--brand-space-8)]"
                            >
                                <span
                                    class="font-medium text-[var(--brand-title)]"
                                    >{{ step.role }}</span
                                >
                                <span
                                    class="admin-status text-xs"
                                    :data-tone="stepTones[step.status]"
                                    >{{ step.result }}</span
                                >
                            </div>
                            <div
                                class="mt-[var(--brand-space-8)] flex flex-wrap items-baseline gap-x-[var(--brand-space-16)] text-xs text-[var(--brand-muted)]"
                            >
                                <span class="wrap-anywhere"
                                    >审批人：{{ step.assignee_name }}</span
                                >
                                <time
                                    v-if="step.acted_at"
                                    :datetime="step.acted_at.replace(' ', 'T')"
                                    class="tabular-nums"
                                >
                                    {{
                                        step.acted_at
                                            .slice(0, 16)
                                            .replace('T', ' ')
                                    }}
                                </time>
                            </div>
                            <p
                                v-if="step.opinion"
                                class="mt-[var(--brand-space-8)] wrap-anywhere whitespace-pre-wrap text-[var(--brand-body)]"
                            >
                                {{ step.opinion }}
                            </p>
                        </li>
                    </ol>
                </div>
                <details
                    v-if="approvalEvents.length"
                    class="mt-[var(--brand-space-16)] border-t border-[var(--brand-border)] pt-[var(--brand-space-8)]"
                >
                    <summary
                        class="cursor-pointer rounded-[var(--brand-radius-sm)] py-[var(--brand-space-8)] text-sm font-medium text-[var(--brand-primary)] hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--brand-primary)]"
                    >
                        查看审批操作明细
                    </summary>
                    <ArchiveEventList :events="approvalEvents" />
                </details>
            </section>
            <section
                class="min-w-0 rounded-[var(--brand-radius-lg)] border border-[var(--brand-border)] bg-[var(--brand-card)] p-[var(--brand-space-24)] shadow-sm"
            >
                <h2 class="font-sans text-xl text-[var(--brand-title)]">
                    执行与归档记录
                </h2>
                <ArchiveEventList
                    v-if="executionEvents.length"
                    :events="executionEvents"
                    class="mt-[var(--brand-space-8)]"
                />
                <p
                    v-else
                    class="mt-[var(--brand-space-24)] text-sm text-[var(--brand-muted)]"
                >
                    暂无执行与归档记录
                </p>
            </section>
        </div>
    </main>
</template>
