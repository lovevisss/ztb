<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
defineProps<{
    projects: {
        data: { id: number; title: string | null; project_number: string | null; application_form: string; status: string }[];
        current_page: number; last_page: number; total: number;
        prev_page_url: string | null; next_page_url: string | null;
    };
}>();
</script>

<template>
    <Head title="材料归档与结果登记" />
    <main class="admin-page">
        <header class="admin-page-header">
            <div><Link href="/dashboard" class="text-[var(--brand-primary)]">← 返回工作台</Link><h1>材料归档与结果登记</h1><p class="admin-description">共有 {{ projects.total }} 个待办项目。完成成交结果登记并归档后，项目才办结。</p></div>
        </header>
        <section class="admin-card p-6">
            <div v-if="projects.data.length" class="divide-y divide-[var(--brand-border)]">
                <article v-for="project in projects.data" :key="project.id" class="flex flex-wrap items-center justify-between gap-4 py-6 first:pt-0">
                    <div class="min-w-0 flex-1 basis-64">
                        <p class="admin-muted">{{ project.project_number ?? '—' }} · {{ project.application_form === 'self_purchase' ? '部门自行采购' : '学院统一采购' }}</p>
                        <h2 class="break-words">{{ project.title ?? '未命名项目' }}</h2>
                        <p class="text-sm text-[var(--brand-warning)]">{{ project.status === 'execution_completed' ? '待材料归档' : '待结果登记' }}</p>
                    </div>
                    <Link :href="`/procurement/applications/${project.id}/execution`" class="admin-button admin-button-primary">{{ project.status === 'execution_completed' ? '补充材料并归档' : '登记结果与上传材料' }}</Link>
                </article>
            </div>
            <p v-else class="admin-muted py-8 text-center">暂无待登记或待归档项目。</p>
            <nav v-if="projects.last_page > 1" aria-label="待办分页" class="flex flex-wrap items-center justify-end gap-4 border-t border-[var(--brand-border)] pt-6">
                <Link v-if="projects.prev_page_url" :href="projects.prev_page_url" class="admin-button">上一页</Link>
                <span class="admin-muted">{{ projects.current_page }} / {{ projects.last_page }}</span>
                <Link v-if="projects.next_page_url" :href="projects.next_page_url" class="admin-button">下一页</Link>
            </nav>
        </section>
    </main>
</template>
