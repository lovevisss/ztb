<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import {
    IconAdjustments,
    IconChevronRight,
    IconClipboardList,
    IconFolders,
    IconLayoutDashboard,
    IconSettings,
} from '@tabler/icons-vue';
import { computed, ref, watch } from 'vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    SidebarGroup,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { dashboard } from '@/routes';

const page = usePage();
const { state, isMobile, setOpenMobile } = useSidebar();
const compact = computed(() => !isMobile.value && state.value === 'collapsed');
const entry = (title: string, href: string, visible = true) => ({
    title,
    href,
    visible,
});
const groups = computed(() => {
    const approvals = page.props.canManageApprovals === true;
    return [
        {
            id: 'business',
            title: '采购业务',
            icon: IconClipboardList,
            items: [
                entry('采购申请', '/procurement/applications'),
                entry('待我审批', '/procurement/approvals'),
                entry('材料归档与结果登记', '/procurement/pending-work'),
                entry('供应商库', '/procurement/suppliers'),
            ],
        },
        {
            id: 'projects',
            title: '项目管理',
            icon: IconFolders,
            items: [
                entry('项目总览', '/procurement/projects', approvals),
                entry('流程进度', '/procurement/approval-progress', approvals),
                entry('历史项目', '/procurement/history'),
                entry('采购统计', '/procurement/statistics'),
            ],
        },
        {
            id: 'rules',
            title: '业务配置',
            icon: IconAdjustments,
            items: [
                entry(
                    '分类规则',
                    '/procurement/classification-rules',
                    page.props.canManageClassification === true,
                ),
                entry('审批流程', '/procurement/approval-templates', approvals),
                entry('归档规则', '/procurement/archive-rules', approvals),
            ],
        },
        {
            id: 'system',
            title: '系统管理',
            icon: IconSettings,
            items:
                page.props.canManageSchoolUsers === true
                    ? [
                          entry('校内账号', '/admin/school-identities'),
                          entry('部门负责人', '/admin/department-heads'),
                          entry('其他审批人', '/admin/approval-assignees'),
                          entry('组织同步', '/admin/organization'),
                          entry('经费同步', '/admin/budget-indicators'),
                          entry('操作记录', '/admin/operation-records'),
                      ]
                    : [],
        },
    ]
        .map((group) => ({
            ...group,
            items: group.items.filter((item) => item.visible),
        }))
        .filter((group) => group.items.length);
});

const current = computed(() => {
    const url = new URL(page.url, 'http://localhost');
    const path = url.pathname.replace(/\/$/, '');
    if (/^\/procurement\/applications\/\d+\/(execution|archive)$/.test(path))
        return '/procurement/pending-work';
    if (/^\/procurement\/applications\/\d+$/.test(path)) {
        if (
            page.props.canManageApprovals &&
            url.searchParams.get('from') === 'workflow'
        )
            return '/procurement/approval-progress';
        const steps = page.props.steps as
            | { status: string; assignee_id: number }[]
            | undefined;
        if (
            steps?.some(
                (step) =>
                    step.status === 'pending' &&
                    step.assignee_id === page.props.auth.user.id,
            )
        )
            return '/procurement/approvals';
    }
    if (path.startsWith('/procurement/tenders/'))
        return '/procurement/applications';
    if (path.startsWith('/procurement/supplier-deals'))
        return '/procurement/suppliers';
    if (path.startsWith('/procurement/legacy-history'))
        return '/procurement/history';
    return (
        groups.value
            .flatMap((group) => group.items)
            .find(
                (item) =>
                    path === item.href || path.startsWith(item.href + '/'),
            )?.href ?? path
    );
});
const activeGroup = computed(
    () =>
        groups.value.find((group) =>
            group.items.some((item) => item.href === current.value),
        )?.id,
);
const expanded = ref<string | null>(null);
watch(
    [() => page.url, activeGroup],
    () => {
        expanded.value = activeGroup.value ?? 'business';
    },
    { immediate: true },
);
</script>

<template>
    <nav aria-label="采购管理" class="procurement-nav">
        <SidebarGroup class="px-2 py-0">
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton
                        as-child
                        :is-active="current === dashboard().url"
                        tooltip="工作台"
                    >
                        <Link
                            :href="dashboard()"
                            aria-label="工作台"
                            :aria-current="
                                current === dashboard().url ? 'page' : undefined
                            "
                            @click="setOpenMobile(false)"
                        >
                            <IconLayoutDashboard />
                            <span v-if="!compact">工作台</span>
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
                <SidebarMenuItem v-for="group in groups" :key="group.id">
                    <DropdownMenu v-if="compact" :modal="false">
                        <DropdownMenuTrigger as-child>
                            <SidebarMenuButton
                                :aria-label="group.title"
                                :title="group.title"
                                :is-active="activeGroup === group.id"
                            >
                                <component :is="group.icon" />
                            </SidebarMenuButton>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent
                            side="right"
                            align="start"
                            :side-offset="12"
                            class="admin-app nav-popup w-56 rounded-2xl p-2"
                        >
                            <DropdownMenuLabel
                                class="px-3 py-2 text-xs text-[var(--brand-muted)]"
                                >{{ group.title }}</DropdownMenuLabel
                            >
                            <DropdownMenuItem
                                v-for="item in group.items"
                                :key="item.href"
                                as-child
                            >
                                <Link
                                    :href="item.href"
                                    class="nav-child"
                                    :aria-current="
                                        current === item.href
                                            ? 'page'
                                            : undefined
                                    "
                                    >{{ item.title }}</Link
                                >
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                    <template v-else>
                        <SidebarMenuButton
                            type="button"
                            :aria-expanded="expanded === group.id"
                            :aria-controls="'nav-' + group.id"
                            :is-active="
                                activeGroup === group.id &&
                                expanded !== group.id
                            "
                            @click="
                                expanded =
                                    expanded === group.id ? null : group.id
                            "
                        >
                            <component :is="group.icon" />
                            <span>{{ group.title }}</span>
                            <IconChevronRight
                                aria-hidden="true"
                                class="ml-auto transition-transform duration-200 motion-reduce:transition-none"
                                :class="{ 'rotate-90': expanded === group.id }"
                            />
                        </SidebarMenuButton>
                        <div
                            :id="'nav-' + group.id"
                            class="nav-panel"
                            :inert="expanded !== group.id"
                        >
                            <div class="min-h-0 overflow-hidden">
                                <ul
                                    class="ml-4 space-y-1 border-l border-[var(--brand-border)] pl-3"
                                >
                                    <li
                                        v-for="item in group.items"
                                        :key="item.href"
                                    >
                                        <Link
                                            :href="item.href"
                                            class="nav-child"
                                            :title="item.title"
                                            :aria-current="
                                                current === item.href
                                                    ? 'page'
                                                    : undefined
                                            "
                                            @click="setOpenMobile(false)"
                                        >
                                            <span class="truncate">{{
                                                item.title
                                            }}</span>
                                        </Link>
                                    </li>
                                </ul>
                            </div>
                        </div>
                    </template>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarGroup>
    </nav>
</template>

<style scoped>
.nav-panel {
    display: grid;
    grid-template-rows: 1fr;
    transition: grid-template-rows 200ms ease;
}
.nav-panel[inert] {
    grid-template-rows: 0fr;
}
.nav-child {
    display: flex;
    align-items: center;
    min-height: 40px;
    padding: 8px 12px;
    border-radius: var(--brand-radius-md);
    font-size: 14px;
    color: var(--brand-sidebar-text);
    cursor: pointer;
}
.nav-child:hover,
.nav-child:focus-visible,
.nav-child[data-highlighted],
.nav-child[aria-current] {
    background: var(--brand-sidebar-active);
    color: var(--brand-primary);
}
.nav-child[aria-current] {
    font-weight: 600;
}
.nav-popup {
    background: var(--brand-card);
    border-color: var(--brand-border);
}
.procurement-nav :deep([data-sidebar='menu-button']) {
    min-height: 40px;
    gap: 12px;
    border-radius: var(--brand-radius-md);
}
@media (prefers-reduced-motion: reduce) {
    .nav-panel {
        transition: none;
    }
}
</style>
