<script setup>
import { useUiStore } from '../stores/ui';
import AppIcon from './AppIcon.vue';

const ui = useUiStore();
const tones = {
    success: 'bg-ink text-white',
    error: 'bg-sale text-white',
    info: 'bg-white text-ink ring-1 ring-slate-200',
};
</script>

<template>
    <div class="pointer-events-none fixed inset-x-0 bottom-4 z-[60] flex flex-col items-center gap-2 px-4 sm:items-end" aria-live="polite">
        <TransitionGroup enter-from-class="translate-y-3 opacity-0" leave-to-class="opacity-0"
                         enter-active-class="transition" leave-active-class="transition">
            <div v-for="toast in ui.toasts" :key="toast.id" role="status" data-testid="toast"
                 class="pointer-events-auto flex max-w-md items-center gap-3 rounded-xl px-4 py-3 text-sm shadow-lg"
                 :class="tones[toast.tone]">
                <AppIcon :name="toast.tone === 'error' ? 'close' : 'check'" class="h-4 w-4 shrink-0" />
                <span>{{ toast.message }}</span>
                <button type="button" class="ml-1 opacity-70 hover:opacity-100" aria-label="Dismiss" @click="ui.dismiss(toast.id)">
                    <AppIcon name="close" class="h-4 w-4" />
                </button>
            </div>
        </TransitionGroup>
    </div>
</template>
