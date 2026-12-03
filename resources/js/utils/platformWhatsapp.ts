import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import type { PageProps } from '@/types';

const DEFAULT_PLATFORM_WHATSAPP = '963947064593';

function formatDisplayPhone(digits: string): string {
    const match12 = digits.match(/^(\d{3})(\d{3})(\d{3})(\d{3})$/);
    if (match12) {
        return `+${match12[1]} ${match12[2]} ${match12[3]} ${match12[4]}`;
    }

    const match11 = digits.match(/^(\d{3})(\d{2})(\d{3})(\d{3})$/);
    if (match11) {
        return `+${match11[1]} ${match11[2]} ${match11[3]} ${match11[4]}`;
    }

    return `+${digits}`;
}

export function usePlatformWhatsapp() {
    const page = usePage<PageProps>();

    const digits = computed(() => {
        const raw = String(page?.props?.platformWhatsapp ?? DEFAULT_PLATFORM_WHATSAPP);
        const cleaned = raw.replace(/[^0-9]/g, '');
        return cleaned || DEFAULT_PLATFORM_WHATSAPP;
    });

    const displayPhone = computed(() => formatDisplayPhone(digits.value));

    const telHref = computed(() => `tel:+${digits.value}`);

    function whatsappUrl(message?: string): string {
        const base = `https://wa.me/${digits.value}`;
        if (message && message.trim().length > 0) {
            return `${base}?text=${encodeURIComponent(message)}`;
        }
        return base;
    }

    return {
        digits,
        displayPhone,
        telHref,
        whatsappUrl,
    };
}
