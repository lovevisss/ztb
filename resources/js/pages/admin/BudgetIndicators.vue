<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { IconRefresh } from '@tabler/icons-vue';
import { computed, reactive, ref } from 'vue';

type Indicator = {
    id: number;
    code: string;
    name: string;
    director: string | null;
    directors: {
        name: string | null;
        account: string;
        resolved: boolean;
    }[];
    department_code: string | null;
    department_name: string | null;
    status: string | null;
};

const props = defineProps<{
    summary: {
        lastSyncedAt: string | null;
        total: number;
        active: number;
        inactive: number;
        unresolved: number;
    };
    listing: {
        data: Indicator[];
        current_page: number;
        last_page: number;
        total: number;
        departments: { code: string; name: string | null }[];
    };
    filters: { q?: string; department?: string; status?: string };
    flash?: { status?: string };
}>();
const metrics = computed(() => [
    { label: '经费指标总数', value: props.summary.total },
    { label: '已启用', value: props.summary.active },
    { label: '已停用', value: props.summary.inactive },
    { label: '负责人账号异常', value: props.summary.unresolved },
]);
const filters = reactive({
    q: props.filters.q ?? '',
    department: props.filters.department ?? '',
    status: props.filters.status ?? '',
});
const sync = useForm({ budget_sync: '' });
const searching = ref(false);
const busy = computed(() => sync.processing || searching.value);

function search(page = 1) {
    if (busy.value) return;
    sync.clearErrors();
    searching.value = true;
    router.get(
        '/admin/budget-indicators',
        { ...filters, page },
        {
            preserveScroll: true,
            preserveState: true,
            onFinish: () => {
                searching.value = false;
            },
        },
    );
}

function synchronize() {
    if (busy.value) return;
    sync.clearErrors();
    sync.post('/admin/budget-indicators/sync', {
        preserveScroll: true,
        onNetworkError: () => {
            sync.setError(
                'budget_sync',
                '网络连接中断，请刷新页面核对最近同步时间。',
            );
            return false;
        },
    });
}
</script>

<template>
    <Head title="经费同步" />
    <main class="admin-page text-sm text-[var(--brand-body)]">
        <header class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h1>经费同步</h1>
                <p class="admin-description flex flex-wrap gap-x-2">
                    <span>每天凌晨 3 点自动同步学校经费指标。</span>
                    <span class="tabular-nums">{{
                        summary.lastSyncedAt
                            ? '最近同步于 ' + summary.lastSyncedAt
                            : '尚未同步'
                    }}</span>
                </p>
            </div>
            <button
                type="button"
                class="admin-button admin-button-primary"
                :disabled="busy"
                :aria-busy="sync.processing"
                @click="synchronize"
            >
                <IconRefresh
                    :size="18"
                    aria-hidden="true"
                    :class="{ 'animate-spin': sync.processing }"
                />
                {{ sync.processing ? '正在同步…' : '手动同步' }}
            </button>
        </header>
        <p
            v-if="sync.errors.budget_sync"
            role="alert"
            class="text-[var(--brand-danger)]"
        >
            {{ sync.errors.budget_sync }}
        </p>
        <p
            v-else-if="flash?.status && !sync.processing"
            role="status"
            class="text-[var(--brand-success)]"
        >
            {{ flash.status }}
        </p>
        <dl class="admin-card grid grid-cols-2 gap-6 lg:grid-cols-4">
            <div v-for="metric in metrics" :key="metric.label">
                <dt class="admin-muted">{{ metric.label }}</dt>
                <dd
                    class="mt-2 text-2xl font-semibold text-[var(--brand-title)] tabular-nums"
                >
                    {{ metric.value.toLocaleString('zh-CN') }}
                </dd>
            </div>
        </dl>
        <section class="admin-card min-w-0">
            <h2>经费指标明细</h2>
            <form
                class="my-6 grid gap-4 md:grid-cols-2 xl:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_9rem_auto]"
                @submit.prevent="search()"
            >
                <input
                    v-model.trim="filters.q"
                    type="search"
                    placeholder="搜索经费编码、项目名称或负责人"
                    aria-label="搜索经费编码、项目名称或负责人"
                    maxlength="100"
                />
                <select v-model="filters.department" aria-label="所属部门">
                    <option value="">全部部门</option>
                    <option
                        v-for="department in listing.departments"
                        :key="department.code"
                        :value="department.code"
                    >
                        {{ department.name || department.code }}
                    </option>
                </select>
                <select v-model="filters.status" aria-label="启用状态">
                    <option value="">全部状态</option>
                    <option value="1">已启用</option>
                    <option value="0">已停用</option>
                </select>
                <button
                    class="admin-button admin-button-primary"
                    type="submit"
                    :disabled="busy"
                >
                    {{ searching ? '查询中…' : '查询' }}
                </button>
            </form>
            <div v-if="listing.data.length" class="admin-table-scroll">
                <table class="admin-table">
                    <thead>
                        <tr>
                            <th>经费编码</th>
                            <th>项目名称</th>
                            <th>所属部门</th>
                            <th>负责人</th>
                            <th>负责人工号</th>
                            <th>状态</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in listing.data" :key="row.id">
                            <td class="whitespace-nowrap tabular-nums">
                                {{ row.code }}
                            </td>
                            <td class="max-w-xs wrap-anywhere">
                                {{ row.name }}
                            </td>
                            <td>
                                {{
                                    row.department_name ||
                                    row.department_code ||
                                    '未记录'
                                }}
                            </td>
                            <td>
                                <template v-if="row.directors[0]?.name != null">
                                    <div
                                        v-for="person in row.directors"
                                        :key="person.account"
                                        class="whitespace-nowrap"
                                        :class="{ 'pb-4': !person.resolved }"
                                    >
                                        {{ person.name || '未记录' }}
                                    </div>
                                </template>
                                <span v-else>{{
                                    row.director || '未记录'
                                }}</span>
                            </td>
                            <td class="whitespace-nowrap tabular-nums">
                                <div
                                    v-for="person in row.directors"
                                    :key="person.account"
                                >
                                    {{ person.account }}
                                    <span
                                        v-if="!person.resolved"
                                        class="block text-xs leading-4 text-[var(--brand-warning)]"
                                        >未匹配到有效账号</span
                                    >
                                </div>
                                <span
                                    v-if="!row.directors.length"
                                    class="text-xs text-[var(--brand-warning)]"
                                    >未记录负责人工号</span
                                >
                            </td>
                            <td>
                                <span
                                    class="admin-status"
                                    :data-tone="
                                        row.status === '1'
                                            ? 'success'
                                            : undefined
                                    "
                                    >{{
                                        row.status === '1' ? '已启用' : '已停用'
                                    }}</span
                                >
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-else class="admin-empty">
                {{
                    summary.total
                        ? '没有匹配的经费指标，请调整筛选条件。'
                        : '暂无经费指标，请先同步。'
                }}
            </p>
            <footer
                class="mt-4 flex flex-wrap items-center justify-between gap-4"
            >
                <span class="admin-muted">共 {{ listing.total }} 条</span>
                <div
                    v-if="listing.last_page > 1 || listing.current_page > 1"
                    class="flex items-center gap-2"
                >
                    <button
                        type="button"
                        class="admin-button border border-[var(--brand-border)]"
                        :disabled="busy || listing.current_page <= 1"
                        @click="search(listing.current_page - 1)"
                    >
                        上一页
                    </button>
                    <span class="tabular-nums"
                        >{{ listing.current_page }} /
                        {{ listing.last_page }}</span
                    >
                    <button
                        type="button"
                        class="admin-button border border-[var(--brand-border)]"
                        :disabled="
                            busy || listing.current_page >= listing.last_page
                        "
                        @click="search(listing.current_page + 1)"
                    >
                        下一页
                    </button>
                </div>
            </footer>
        </section>
    </main>
</template>

<style scoped>
input,
select {
    min-width: 0;
    min-height: 40px;
    padding: 0 12px;
    border: 1px solid var(--brand-border);
}
button:disabled {
    cursor: not-allowed;
    opacity: 0.55;
}
:is(input, select, button):focus-visible {
    outline: 2px solid var(--brand-primary);
    outline-offset: 2px;
}
</style>
