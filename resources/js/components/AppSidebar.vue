<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import AppLogo from '@/components/AppLogo.vue';
import NavMain from '@/components/NavMain.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { dashboard } from '@/routes';

const { isMobile, setOpenMobile } = useSidebar();
</script>

<template>
    <Sidebar
        collapsible="icon"
        variant="sidebar"
        :class="isMobile ? 'admin-app procurement-drawer' : undefined"
    >
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="dashboard()" @click="setOpenMobile(false)">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain />
        </SidebarContent>
    </Sidebar>
    <slot />
</template>

<style>
.procurement-drawer.admin-app {
    background: var(--brand-sidebar);
    color: var(--brand-sidebar-text);
}
</style>
