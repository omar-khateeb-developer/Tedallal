<script setup lang="ts">
import { ref } from 'vue';
import { usePwa } from '@/composables/usePwa';
import PwaInstallModal from './PwaInstallModal.vue';

defineOptions({ inheritAttrs: false });

const props = withDefaults(
    defineProps<{
        variant?: 'compact' | 'full' | 'floating' | 'menu';
        className?: string;
        externalModal?: boolean;
    }>(),
    {
        variant: 'compact',
        className: '',
        externalModal: false,
    }
);

const emit = defineEmits<{
    (e: 'install'): void;
}>();

const { isStandalone } = usePwa();
const showModal = ref(false);

const handleTriggerClick = () => {
    if (props.externalModal) {
        emit('install');
    } else {
        showModal.value = true;
    }
};
</script>

<template>
    <!-- Always render in normal browser tabs until running as installed standalone app -->
    <template v-if="!isStandalone">
        <!-- Menu Item Button (for User Account Dropdown & Mobile Menu) -->
        <button
            v-if="variant === 'menu'"
            v-bind="$attrs"
            type="button"
            @click="handleTriggerClick"
            :class="[
                'flex w-full items-center gap-2 px-4 py-2 text-start text-sm leading-5 font-bold text-amber-700 dark:text-amber-300 hover:bg-amber-50 dark:hover:bg-amber-950/30 transition duration-150 ease-in-out cursor-pointer',
                props.className
            ]"
            title="تثبيت منصة تدلّل كتطبيق أصلي على جهازك"
        >
            <svg class="w-4 h-4 text-amber-600 dark:text-amber-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
            </svg>
            <span>تثبيت المنصة كتطبيق</span>
        </button>

        <!-- Compact Pill Button (for Navigation Bars) -->
        <button
            v-else-if="variant === 'compact'"
            v-bind="$attrs"
            type="button"
            @click="handleTriggerClick"
            :class="[
                'group flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-amber-500/15 hover:bg-amber-500/25 border border-amber-500/40 hover:border-amber-500/60 text-amber-800 dark:text-amber-300 text-xs font-bold transition shadow-sm font-cairo active:scale-95 whitespace-nowrap shrink-0 cursor-pointer',
                props.className
            ]"
            title="تثبيت منصة تدلّل كتطبيق أصلي على جهازك"
        >
            <span class="text-amber-600 dark:text-amber-400 group-hover:scale-110 transition-transform">📲</span>
            <span>تثبيت التطبيق</span>
        </button>

        <!-- Full Button (for Sidebars or Hero Sections) -->
        <button
            v-else-if="variant === 'full'"
            v-bind="$attrs"
            type="button"
            @click="handleTriggerClick"
            :class="[
                'w-full flex items-center justify-center gap-2 px-4 py-3 rounded-2xl bg-gradient-to-r from-amber-500 via-amber-400 to-yellow-500 text-zinc-950 font-bold text-sm shadow-lg shadow-amber-500/20 hover:brightness-110 active:scale-[0.98] transition font-cairo cursor-pointer',
                props.className
            ]"
        >
            <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
            </svg>
            <span>تثبيت تطبيق تدلّل كـ تطبيق أصلي</span>
        </button>

        <!-- Floating Action Button (Mobile Corner) -->
        <button
            v-else-if="variant === 'floating'"
            v-bind="$attrs"
            type="button"
            @click="handleTriggerClick"
            :class="[
                'fixed bottom-20 left-4 z-40 flex items-center gap-2 rounded-full bg-gradient-to-r from-amber-500 to-amber-600 px-4 py-2.5 text-zinc-950 font-bold text-xs shadow-xl shadow-amber-500/30 hover:scale-105 active:scale-95 transition font-cairo border border-amber-300 cursor-pointer',
                props.className
            ]"
        >
            <span class="animate-bounce">📲</span>
            <span>ثبّت التطبيق</span>
        </button>

        <!-- Install Instruction / Confirmation Modal -->
        <PwaInstallModal v-if="!props.externalModal" :show="showModal" @close="showModal = false" />
    </template>
</template>
