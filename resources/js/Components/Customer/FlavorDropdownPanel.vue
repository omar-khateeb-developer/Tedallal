<script setup lang="ts">
import { computed } from 'vue';
import { formatAmount } from '@/utils/money';

export interface FlavorSelection {
    selected_flavor: string;
    quantity: number;
}

const props = withDefaults(defineProps<{
    flavors: string[];
    unitPrice: string | number;
    currency: string;
    modelValue: Record<string, number>;
    loading?: boolean;
    showFooter?: boolean;
    hidePrices?: boolean;
}>(), {
    loading: false,
    showFooter: true,
    hidePrices: false,
});

const emit = defineEmits<{
    'update:modelValue': [value: Record<string, number>];
    submit: [selections: FlavorSelection[]];
}>();

const parsedUnitPrice = computed(() => {
    const n = parseFloat(String(props.unitPrice).replace(/,/g, ''));
    return Number.isNaN(n) ? 0 : n;
});

const totalQuantity = computed(() =>
    Object.values(props.modelValue).reduce((sum, qty) => sum + (qty > 0 ? qty : 0), 0)
);

const totalMoney = computed(() => {
    const total = Math.round(parsedUnitPrice.value * totalQuantity.value * 100) / 100;
    return formatAmount(total);
});

const selectionsList = computed<FlavorSelection[]>(() =>
    props.flavors
        .map((flavor) => ({ selected_flavor: flavor, quantity: props.modelValue[flavor] ?? 0 }))
        .filter((entry) => entry.quantity > 0)
);

function stepFlavor(flavor: string, delta: number) {
    const current = props.modelValue[flavor] ?? 0;
    const nextQty = Math.min(99, Math.max(0, current + delta));
    const next = { ...props.modelValue };
    if (nextQty === 0) {
        delete next[flavor];
    } else {
        next[flavor] = nextQty;
    }
    emit('update:modelValue', next);
}

function lineMoney(qty: number): string {
    const val = Math.round(parsedUnitPrice.value * qty * 100) / 100;
    return formatAmount(val);
}
</script>

<template>
    <div class="rounded-xl border border-amber-200/80 dark:border-amber-800/50 bg-white dark:bg-slate-900/95 overflow-hidden shadow-xs" dir="rtl" @click.stop>
        <div class="max-h-56 overflow-y-auto divide-y divide-stone-100 dark:divide-slate-800/80">
            <div
                v-for="flavor in flavors"
                :key="flavor"
                class="flex items-center justify-between gap-2 px-3 py-2 transition-colors"
                :class="(modelValue[flavor] ?? 0) > 0 ? 'bg-amber-50/70 dark:bg-amber-950/30' : ''"
            >
                <div class="min-w-0 flex items-center gap-1.5">
                    <span class="text-xs sm:text-sm font-bold text-stone-800 dark:text-slate-100 truncate">{{ flavor }}</span>
                    <span
                        v-if="!hidePrices && (modelValue[flavor] ?? 0) > 0"
                        class="text-[11px] font-bold text-amber-700 dark:text-amber-400 whitespace-nowrap"
                    >
                        ({{ lineMoney(modelValue[flavor]) }} {{ currency }})
                    </span>
                </div>

                <div class="flex items-center gap-1.5 shrink-0">
                    <template v-if="(modelValue[flavor] ?? 0) > 0">
                        <button
                            type="button"
                            class="h-8 w-8 rounded-lg border border-stone-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-stone-800 dark:text-slate-100 font-bold text-sm flex items-center justify-center hover:bg-stone-100 dark:hover:bg-slate-700 active:scale-90 transition cursor-pointer select-none"
                            :disabled="loading"
                            :aria-label="`إنقاص ${flavor}`"
                            @click="stepFlavor(flavor, -1)"
                        >
                            −
                        </button>
                        <span class="w-5 text-center text-xs sm:text-sm font-black text-stone-900 dark:text-white font-mono">
                            {{ modelValue[flavor] }}
                        </span>
                    </template>
                    <button
                        type="button"
                        class="h-8 w-8 rounded-lg bg-amber-600 dark:bg-amber-500 text-white dark:text-stone-950 font-bold text-sm flex items-center justify-center hover:bg-amber-700 dark:hover:bg-amber-400 active:scale-90 transition cursor-pointer select-none disabled:opacity-50"
                        :disabled="loading"
                        :aria-label="`زيادة ${flavor}`"
                        @click="stepFlavor(flavor, 1)"
                    >
                        +
                    </button>
                </div>
            </div>
        </div>

        <div
            v-if="showFooter"
            class="flex items-center justify-between gap-2 px-3 py-2.5 bg-stone-50 dark:bg-slate-950/60 border-t border-stone-100 dark:border-slate-800"
        >
            <div class="text-xs text-stone-600 dark:text-slate-300 min-w-0 truncate">
                <span>المجموع:</span>
                <strong class="mr-1 font-black text-stone-900 dark:text-white">
                    {{ totalQuantity }} {{ totalQuantity === 1 ? 'قطعة' : 'قطع' }}<template v-if="!hidePrices"> • {{ totalMoney }} {{ currency }}</template>
                </strong>
            </div>
            <button
                type="button"
                class="shrink-0 rounded-xl bg-gradient-to-r from-amber-600 to-amber-500 hover:from-amber-700 hover:to-amber-600 px-3.5 py-2 text-xs font-black text-white shadow-xs active:scale-95 transition disabled:opacity-45 cursor-pointer"
                :disabled="loading || totalQuantity === 0"
                @click="emit('submit', selectionsList)"
            >
                {{ loading ? 'جاري الإضافة...' : (totalQuantity > 0 ? `أضف (${totalQuantity})` : 'أضف للسلة') }}
            </button>
        </div>
    </div>
</template>
