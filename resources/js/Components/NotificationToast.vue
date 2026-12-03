<script setup lang="ts">
import { onMounted, onUnmounted } from 'vue';
import { useToast, type Toast } from '@/composables/useToast';

const { toasts, confirmState, removeToast, resolveConfirm } = useToast();

const toastAccentClasses: Record<Toast['type'], string> = {
    success: 'border-r-4 border-r-emerald-500',
    error: 'border-r-4 border-r-rose-500',
    warning: 'border-r-4 border-r-amber-500',
    info: 'border-r-4 border-r-sky-500',
};

const toastDotClasses: Record<Toast['type'], string> = {
    success: 'bg-emerald-500',
    error: 'bg-rose-500',
    warning: 'bg-amber-500',
    info: 'bg-sky-500',
};

function handleKeydown(event: KeyboardEvent) {
    if (event.key === 'Escape' && confirmState.value) {
        resolveConfirm(false);
    }
}

onMounted(() => {
    window.addEventListener('keydown', handleKeydown);
});

onUnmounted(() => {
    window.removeEventListener('keydown', handleKeydown);
});
</script>

<template>
    <Teleport to="body">
        <div class="fixed bottom-4 right-4 z-[90] flex flex-col gap-2 pointer-events-none">
            <TransitionGroup
                enter-active-class="transition duration-300 ease-out"
                enter-from-class="translate-y-4 opacity-0"
                enter-to-class="translate-y-0 opacity-100"
                leave-active-class="transition duration-200 ease-in"
                leave-from-class="opacity-100"
                leave-to-class="opacity-0"
            >
                <div
                    v-for="toast in toasts"
                    :key="toast.id"
                    class="pointer-events-auto flex w-80 max-w-[calc(100vw-2rem)] flex-col rounded-xl bg-white dark:bg-slate-900 p-4 shadow-xl ring-1 ring-black/10 dark:ring-white/10"
                    :class="toastAccentClasses[toast.type]"
                    dir="rtl"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div class="flex items-start gap-2.5 min-w-0">
                            <span
                                class="mt-1.5 h-2 w-2 shrink-0 rounded-full"
                                :class="toastDotClasses[toast.type]"
                            />
                            <div class="min-w-0">
                                <p class="font-bold text-sm text-stone-900 dark:text-white">{{ toast.title }}</p>
                                <p class="mt-1 text-xs sm:text-sm text-stone-600 dark:text-slate-300 leading-relaxed">{{ toast.message }}</p>
                            </div>
                        </div>
                        <button
                            type="button"
                            class="inline-flex shrink-0 rounded-lg p-1 text-stone-400 hover:bg-stone-100 hover:text-stone-600 dark:hover:bg-slate-800 dark:hover:text-slate-200 focus:outline-none transition-colors"
                            @click="removeToast(toast.id)"
                        >
                            <span class="sr-only">إغلاق</span>
                            <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                                <path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd" />
                            </svg>
                        </button>
                    </div>
                </div>
            </TransitionGroup>
        </div>

        <Transition
            enter-active-class="transition duration-200 ease-out"
            enter-from-class="opacity-0"
            enter-to-class="opacity-100"
            leave-active-class="transition duration-150 ease-in"
            leave-from-class="opacity-100"
            leave-to-class="opacity-0"
        >
            <div
                v-if="confirmState"
                class="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 backdrop-blur-xs p-4"
                dir="rtl"
                role="dialog"
                aria-modal="true"
                @click.self="resolveConfirm(false)"
            >
                <div class="w-full max-w-md rounded-2xl bg-white dark:bg-[#0d1424] border border-stone-200 dark:border-slate-800 p-6 shadow-2xl">
                    <div class="flex items-start gap-3">
                        <div
                            class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl"
                            :class="confirmState.danger
                                ? 'bg-rose-100 text-rose-600 dark:bg-rose-950/60 dark:text-rose-400'
                                : 'bg-amber-100 text-amber-600 dark:bg-amber-950/60 dark:text-amber-400'"
                        >
                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z" />
                            </svg>
                        </div>
                        <div class="min-w-0 flex-1">
                            <h3 class="text-base font-extrabold text-stone-900 dark:text-white">
                                {{ confirmState.title }}
                            </h3>
                            <p class="mt-2 text-sm text-stone-600 dark:text-slate-300 leading-relaxed whitespace-pre-line">
                                {{ confirmState.message }}
                            </p>
                        </div>
                    </div>

                    <div class="mt-6 flex items-center justify-end gap-2.5">
                        <button
                            type="button"
                            class="px-4 py-2 rounded-xl text-sm font-bold text-stone-700 dark:text-slate-300 bg-stone-100 hover:bg-stone-200 dark:bg-slate-800 dark:hover:bg-slate-700 transition-colors cursor-pointer"
                            @click="resolveConfirm(false)"
                        >
                            {{ confirmState.cancelText }}
                        </button>
                        <button
                            type="button"
                            class="px-4 py-2 rounded-xl text-sm font-bold text-white shadow-md transition-colors cursor-pointer"
                            :class="confirmState.danger
                                ? 'bg-rose-600 hover:bg-rose-700 shadow-rose-600/20'
                                : 'bg-amber-600 hover:bg-amber-700 shadow-amber-600/20'"
                            @click="resolveConfirm(true)"
                        >
                            {{ confirmState.confirmText }}
                        </button>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
