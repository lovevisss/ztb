<script lang="ts">
export type ArchiveEvent = {
    id: number;
    label: string;
    actor_name: string;
    created_at: string | null;
    details: string | null;
};
</script>

<script setup lang="ts">
defineProps<{ events: ArchiveEvent[] }>();
</script>

<template>
    <ol class="divide-y divide-[var(--brand-border)] text-sm">
        <li
            v-for="event in events"
            :key="event.id"
            class="py-[var(--brand-space-16)]"
        >
            <p class="font-medium text-[var(--brand-title)]">
                {{ event.label }}
            </p>
            <div
                class="mt-[var(--brand-space-8)] flex flex-wrap items-baseline gap-x-[var(--brand-space-16)] text-xs text-[var(--brand-muted)]"
            >
                <span class="wrap-anywhere">{{ event.actor_name }}</span>
                <time
                    v-if="event.created_at"
                    :datetime="event.created_at.replace(' ', 'T')"
                    class="tabular-nums"
                >
                    {{ event.created_at.slice(0, 16).replace('T', ' ') }}
                </time>
                <span v-else>时间未记录</span>
            </div>
            <p
                v-if="event.details"
                class="mt-[var(--brand-space-8)] wrap-anywhere whitespace-pre-wrap text-[var(--brand-body)]"
            >
                {{ event.details }}
            </p>
        </li>
    </ol>
</template>
