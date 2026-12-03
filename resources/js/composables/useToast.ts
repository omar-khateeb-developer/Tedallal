import { ref } from 'vue';

export interface Toast {
    id: number;
    title: string;
    message: string;
    type: 'success' | 'info' | 'warning' | 'error';
}

export interface ConfirmOptions {
    title?: string;
    message: string;
    confirmText?: string;
    confirmLabel?: string;
    cancelText?: string;
    danger?: boolean;
}

export interface ConfirmState {
    title: string;
    message: string;
    confirmText: string;
    cancelText: string;
    danger: boolean;
}

const toasts = ref<Toast[]>([]);
const confirmState = ref<ConfirmState | null>(null);
let nextId = 1;
let pendingConfirmResolve: ((confirmed: boolean) => void) | null = null;

export function useToast() {
    function showToast(
        title: string,
        message: string,
        type: 'success' | 'info' | 'warning' | 'error' = 'info',
        duration = 4000
    ) {
        const id = nextId++;
        toasts.value.push({ id, title, message, type });

        setTimeout(() => {
            removeToast(id);
        }, duration);
    }

    function removeToast(id: number) {
        const index = toasts.value.findIndex((t) => t.id === id);
        if (index > -1) {
            toasts.value.splice(index, 1);
        }
    }

    function askConfirm(options: ConfirmOptions): Promise<boolean> {
        if (pendingConfirmResolve) {
            pendingConfirmResolve(false);
            pendingConfirmResolve = null;
        }

        confirmState.value = {
            title: options.title ?? 'تأكيد الإجراء',
            message: options.message,
            confirmText: options.confirmText ?? options.confirmLabel ?? 'تأكيد',
            cancelText: options.cancelText ?? 'إلغاء',
            danger: Boolean(options.danger),
        };

        return new Promise<boolean>((resolve) => {
            pendingConfirmResolve = resolve;
        });
    }

    function resolveConfirm(confirmed: boolean) {
        confirmState.value = null;
        const resolve = pendingConfirmResolve;
        pendingConfirmResolve = null;
        resolve?.(confirmed);
    }

    return {
        toasts,
        confirmState,
        showToast,
        removeToast,
        askConfirm,
        resolveConfirm,
    };
}
