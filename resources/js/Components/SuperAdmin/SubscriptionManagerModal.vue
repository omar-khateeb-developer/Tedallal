<script setup lang="ts">
import { ref, watch } from 'vue';
import axios from 'axios';

const props = defineProps<{
    open: boolean;
    restaurant: any | null;
}>();

const emit = defineEmits<{
    (e: 'close'): void;
    (e: 'updated'): void;
}>();

const activeTab = ref<'renew' | 'whatsapp' | 'history'>('renew');
const loadingDetails = ref(false);
const saving = ref(false);
const sendingWa = ref(false);
const loadingPreview = ref(false);
const feedback = ref<{ type: 'success' | 'error'; text: string } | null>(null);

const details = ref<{
    metrics: any;
    payments: any[];
    notifications: any[];
    stages: Record<string, string>;
    due_stage: string | null;
} | null>(null);

const renewForm = ref({
    plan: 'pro',
    billing_cycle: 'monthly',
    days_added: 30,
    amount: 0,
    currency: 'SYP',
    payment_method: 'cash',
    reference_note: '',
    agreed_price: '' as string | number,
    billing_currency: 'SYP',
    grace_hours: 72,
    send_whatsapp: true,
});

const selectedStage = ref('expiry_7d');
const messageDraft = ref('');
const recipientPhone = ref('');

const cyclePresets: Record<string, { label: string; days: number }> = {
    trial: { label: 'تجربة مجانية (14 يوماً)', days: 14 },
    monthly: { label: 'شهري (30 يوماً)', days: 30 },
    quarterly: { label: 'ربع سنوي (90 يوماً)', days: 90 },
    yearly: { label: 'سنوي (365 يوماً)', days: 365 },
    custom: { label: 'مدة مخصصة', days: 30 },
};

function onCycleChange() {
    const preset = cyclePresets[renewForm.value.billing_cycle];
    if (preset && renewForm.value.billing_cycle !== 'custom') {
        renewForm.value.days_added = preset.days;
    }
    if (renewForm.value.billing_cycle === 'trial') {
        renewForm.value.amount = 0;
    }
}

async function fetchDetails() {
    if (!props.restaurant?.id) return;
    loadingDetails.value = true;
    feedback.value = null;
    try {
        const { data } = await axios.get(`/api/super-admin/restaurants/${props.restaurant.id}/subscription`);
        details.value = data.data;
        const r = data.data.restaurant || props.restaurant;
        renewForm.value = {
            plan: r.plan || 'pro',
            billing_cycle: r.is_trial ? 'monthly' : 'monthly',
            days_added: 30,
            amount: r.agreed_price ? Number(r.agreed_price) : 0,
            currency: r.billing_currency || r.currency || 'SYP',
            payment_method: 'cash',
            reference_note: '',
            agreed_price: r.agreed_price ?? '',
            billing_currency: r.billing_currency || r.currency || 'SYP',
            grace_hours: r.grace_hours ?? 72,
            send_whatsapp: true,
        };
        selectedStage.value = data.data.due_stage || (r.subscription_status === 'trial' ? 'welcome' : 'expiry_7d');
        await loadPreview(selectedStage.value);
    } catch (e: any) {
        feedback.value = {
            type: 'error',
            text: e.response?.data?.message || 'تعذر تحميل تفاصيل الاشتراك.',
        };
    } finally {
        loadingDetails.value = false;
    }
}

async function loadPreview(stage: string) {
    if (!props.restaurant?.id) return;
    loadingPreview.value = true;
    try {
        const { data } = await axios.post(`/api/super-admin/restaurants/${props.restaurant.id}/subscription/preview-message`, {
            stage,
        });
        messageDraft.value = data.data.message || '';
        recipientPhone.value = data.data.recipient_phone || '';
    } catch (e: any) {
        messageDraft.value = '';
    } finally {
        loadingPreview.value = false;
    }
}

async function submitRenew() {
    if (!props.restaurant?.id) return;
    saving.value = true;
    feedback.value = null;
    try {
        const payload = {
            ...renewForm.value,
            agreed_price: renewForm.value.agreed_price === '' ? null : Number(renewForm.value.agreed_price),
        };
        const { data } = await axios.post(`/api/super-admin/restaurants/${props.restaurant.id}/subscription/renew`, payload);
        const notifOk = data.data?.notification?.success;
        const notifErr = data.data?.notification?.error;
        let text = 'تم تسجيل التجديد وتحديث الصلاحية بنجاح.';
        if (renewForm.value.send_whatsapp) {
            text += notifOk ? ' وأُرسل إيصال الواتساب.' : ` (تعذر إرسال الواتساب: ${notifErr || 'تحقق من الاتصال'})`;
        }
        feedback.value = { type: 'success', text };
        emit('updated');
        await fetchDetails();
    } catch (e: any) {
        feedback.value = {
            type: 'error',
            text: e.response?.data?.message || 'حدث خطأ أثناء حفظ التجديد.',
        };
    } finally {
        saving.value = false;
    }
}

async function submitSendWhatsapp() {
    if (!props.restaurant?.id || !messageDraft.value.trim()) return;
    sendingWa.value = true;
    feedback.value = null;
    try {
        await axios.post(`/api/super-admin/restaurants/${props.restaurant.id}/subscription/send-message`, {
            stage: selectedStage.value,
            message_body: messageDraft.value,
        });
        feedback.value = { type: 'success', text: 'تم إرسال رسالة الواتساب وتوثيقها في السجل.' };
        await fetchDetails();
        emit('updated');
    } catch (e: any) {
        feedback.value = {
            type: 'error',
            text: e.response?.data?.message || 'فشل إرسال رسالة الواتساب.',
        };
    } finally {
        sendingWa.value = false;
    }
}

watch(
    () => [props.open, props.restaurant?.id],
    ([isOpen]) => {
        if (isOpen && props.restaurant?.id) {
            activeTab.value = 'renew';
            fetchDetails();
        }
    }
);
</script>

<template>
    <Teleport to="body">
        <div
            v-if="open && restaurant"
            class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 backdrop-blur-xs p-3 sm:p-5 overflow-y-auto"
            dir="rtl"
            @click.self="emit('close')"
        >
            <div class="w-full max-w-3xl rounded-2xl bg-white dark:bg-[#0a0f1d] text-gray-900 dark:text-slate-100 border border-gray-200 dark:border-slate-800 shadow-2xl overflow-hidden my-auto">
                <!-- Header -->
                <div class="flex items-center justify-between px-5 py-4 bg-gradient-to-l from-amber-50 to-white dark:from-amber-950/30 dark:to-[#0a0f1d] border-b border-gray-200 dark:border-slate-800">
                    <div>
                        <h3 class="text-base sm:text-lg font-black flex items-center gap-2">
                            <span>💳</span>
                            <span>إدارة الاشتراك والرسائل — {{ restaurant.name }}</span>
                        </h3>
                        <p class="text-xs text-gray-500 dark:text-slate-400 mt-0.5">
                            الباقة: <strong>{{ restaurant.plan_label }}</strong>
                            <span v-if="restaurant.subscription_expires_at"> • الانتهاء: <span dir="ltr">{{ restaurant.subscription_expires_at }}</span></span>
                            <span v-if="restaurant.is_in_grace_period" class="text-amber-600 font-bold"> • 🛡️ فترة سماح (متبقي {{ restaurant.grace_hours_remaining }} ساعة)</span>
                        </p>
                    </div>
                    <button
                        type="button"
                        @click="emit('close')"
                        class="h-8 w-8 rounded-xl bg-gray-100 dark:bg-slate-800 hover:bg-gray-200 dark:hover:bg-slate-700 text-gray-600 dark:text-slate-300 font-bold flex items-center justify-center"
                    >
                        ✕
                    </button>
                </div>

                <!-- Real Performance + Utilization Strip -->
                <div v-if="details?.metrics" class="px-5 py-3 bg-gray-50/90 dark:bg-slate-900/50 border-b border-gray-200 dark:border-slate-800 flex flex-wrap items-center justify-between gap-3 text-xs">
                    <div class="flex flex-wrap items-center gap-4">
                        <span>📦 طلبات 30 يوم: <strong class="text-amber-700 dark:text-amber-400">{{ details.metrics.orders_30d }}</strong></span>
                        <span>💰 المبيعات: <strong class="text-emerald-700 dark:text-emerald-400">{{ details.metrics.revenue_display }} {{ details.metrics.currency_display }}</strong></span>
                        <span>👥 عملاء CRM: <strong>{{ details.metrics.customers_total }}</strong></span>
                        <span>⚡ استغلال الميزات:
                            <strong :class="details.metrics.utilization_score >= 70 ? 'text-emerald-600' : 'text-amber-600'">
                                {{ details.metrics.utilization_score }}%
                            </strong>
                        </span>
                    </div>
                    <div v-if="details.metrics.unused_features?.length" class="text-[11px] text-amber-800 dark:text-amber-300 bg-amber-100/80 dark:bg-amber-950/60 px-2.5 py-1 rounded-lg">
                        💡 غير مستغلة: {{ details.metrics.unused_features.slice(0, 2).join('، ') }}
                    </div>
                </div>

                <!-- Tabs -->
                <div class="flex border-b border-gray-200 dark:border-slate-800 px-5 gap-2 bg-white dark:bg-[#0a0f1d]">
                    <button
                        type="button"
                        @click="activeTab = 'renew'"
                        class="px-3.5 py-2.5 text-xs sm:text-sm font-bold border-b-2 transition"
                        :class="activeTab === 'renew' ? 'border-amber-600 text-amber-700 dark:text-amber-400' : 'border-transparent text-gray-500 hover:text-gray-800'"
                    >
                        💳 تجديد / ترقية وتسجيل دفعة
                    </button>
                    <button
                        type="button"
                        @click="activeTab = 'whatsapp'"
                        class="px-3.5 py-2.5 text-xs sm:text-sm font-bold border-b-2 transition"
                        :class="activeTab === 'whatsapp' ? 'border-emerald-600 text-emerald-700 dark:text-emerald-400' : 'border-transparent text-gray-500 hover:text-gray-800'"
                    >
                        💬 رسائل الواتساب النفسية
                    </button>
                    <button
                        type="button"
                        @click="activeTab = 'history'"
                        class="px-3.5 py-2.5 text-xs sm:text-sm font-bold border-b-2 transition"
                        :class="activeTab === 'history' ? 'border-blue-600 text-blue-700 dark:text-blue-400' : 'border-transparent text-gray-500 hover:text-gray-800'"
                    >
                        📜 السجل المالي والرسائل
                    </button>
                </div>

                <div class="p-5 max-h-[70vh] overflow-y-auto space-y-4">
                    <div
                        v-if="feedback"
                        class="rounded-xl p-3 text-xs sm:text-sm font-bold border"
                        :class="feedback.type === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-800 dark:bg-emerald-950/40 dark:border-emerald-800 dark:text-emerald-300' : 'bg-rose-50 border-rose-200 text-rose-800 dark:bg-rose-950/40 dark:border-rose-800 dark:text-rose-300'"
                    >
                        {{ feedback.text }}
                    </div>

                    <div v-if="loadingDetails" class="py-8 text-center text-sm text-gray-500">
                        جاري تحميل ملف الاشتراك...
                    </div>

                    <!-- Tab 1: Renew & Payment -->
                    <form v-else-if="activeTab === 'renew'" @submit.prevent="submitRenew" class="space-y-4">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                            <div>
                                <label class="block text-xs font-bold text-gray-700 dark:text-slate-300 mb-1">الباقة</label>
                                <select v-model="renewForm.plan" class="w-full rounded-xl border-gray-300 dark:border-slate-700 dark:bg-slate-900 text-sm">
                                    <option value="basic">الأساسية (Basic)</option>
                                    <option value="pro">المتقدمة (Pro)</option>
                                    <option value="max">الشاملة (Max)</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-gray-700 dark:text-slate-300 mb-1">دورة الفوترة</label>
                                <select v-model="renewForm.billing_cycle" @change="onCycleChange" class="w-full rounded-xl border-gray-300 dark:border-slate-700 dark:bg-slate-900 text-sm">
                                    <option v-for="(cfg, key) in cyclePresets" :key="key" :value="key">{{ cfg.label }}</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-gray-700 dark:text-slate-300 mb-1">عدد الأيام المضافة</label>
                                <input v-model.number="renewForm.days_added" type="number" min="1" max="3650" required class="w-full rounded-xl border-gray-300 dark:border-slate-700 dark:bg-slate-900 text-sm" dir="ltr" />
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-gray-700 dark:text-slate-300 mb-1">المبلغ المدفوع والعملة</label>
                                <div class="flex gap-2">
                                    <input v-model.number="renewForm.amount" type="number" min="0" step="0.01" required class="flex-1 rounded-xl border-gray-300 dark:border-slate-700 dark:bg-slate-900 text-sm" dir="ltr" />
                                    <select v-model="renewForm.currency" class="w-24 rounded-xl border-gray-300 dark:border-slate-700 dark:bg-slate-900 text-sm">
                                        <option value="SYP">ل.س</option>
                                        <option value="USD">USD</option>
                                        <option value="SAR">SAR</option>
                                        <option value="AED">AED</option>
                                        <option value="TRY">TRY</option>
                                    </select>
                                </div>
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-gray-700 dark:text-slate-300 mb-1">طريقة الدفع</label>
                                <select v-model="renewForm.payment_method" class="w-full rounded-xl border-gray-300 dark:border-slate-700 dark:bg-slate-900 text-sm">
                                    <option value="cash">نقدي (Cash)</option>
                                    <option value="syriatel_cash">سيريتل كاش</option>
                                    <option value="sham_cash">شام كاش</option>
                                    <option value="mtn_cash">MTN كاش</option>
                                    <option value="bank_transfer">حوالة بنكية / صرافة</option>
                                    <option value="other">اتفاق آخر</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-gray-700 dark:text-slate-300 mb-1">سعر متفق عليه في التذكير (اختياري)</label>
                                <input v-model="renewForm.agreed_price" type="number" min="0" step="0.01" placeholder="يُترك فارغاً لإبقائه مرناً" class="w-full rounded-xl border-gray-300 dark:border-slate-700 dark:bg-slate-900 text-sm" dir="ltr" />
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-gray-700 dark:text-slate-300 mb-1">فترة السماح (ساعة)</label>
                                <input v-model.number="renewForm.grace_hours" type="number" min="0" max="336" class="w-full rounded-xl border-gray-300 dark:border-slate-700 dark:bg-slate-900 text-sm" dir="ltr" />
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-gray-700 dark:text-slate-300 mb-1">ملاحظة / رقم الإيصال</label>
                                <input v-model="renewForm.reference_note" type="text" placeholder="مثال: تحويل رقم #4412" class="w-full rounded-xl border-gray-300 dark:border-slate-700 dark:bg-slate-900 text-sm" />
                            </div>
                        </div>

                        <label class="flex items-center gap-2 cursor-pointer text-xs sm:text-sm font-semibold text-emerald-700 dark:text-emerald-400">
                            <input v-model="renewForm.send_whatsapp" type="checkbox" class="rounded border-gray-300 text-emerald-600 focus:ring-emerald-500" />
                            <span>إرسال إيصال تأكيد التجديد عبر واتساب المنصة تلقائياً</span>
                        </label>

                        <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-200 dark:border-slate-800">
                            <button type="button" @click="emit('close')" class="px-4 py-2 rounded-xl text-xs sm:text-sm text-gray-600 hover:bg-gray-100 dark:hover:bg-slate-800">
                                إغلاق
                            </button>
                            <button
                                type="submit"
                                :disabled="saving"
                                class="px-5 py-2.5 rounded-xl bg-amber-600 hover:bg-amber-700 text-white text-xs sm:text-sm font-black shadow-sm disabled:opacity-50"
                            >
                                {{ saving ? 'جاري التنفيذ...' : 'اعتماد التجديد وتسجيل الدفعة ✓' }}
                            </button>
                        </div>
                    </form>

                    <!-- Tab 2: Psychological WhatsApp Templates -->
                    <div v-else-if="activeTab === 'whatsapp'" class="space-y-3">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 items-end">
                            <div>
                                <label class="block text-xs font-bold text-gray-700 dark:text-slate-300 mb-1">مرحلة التذكير / الرسالة</label>
                                <select
                                    v-model="selectedStage"
                                    @change="loadPreview(selectedStage)"
                                    class="w-full rounded-xl border-gray-300 dark:border-slate-700 dark:bg-slate-900 text-sm"
                                >
                                    <option v-for="(label, key) in (details?.stages || {})" :key="key" :value="key">
                                        {{ label }}
                                    </option>
                                </select>
                            </div>
                            <div class="text-xs text-gray-600 dark:text-slate-400 pb-2">
                                هاتف الاستلام: <strong dir="ltr" class="text-gray-900 dark:text-white">{{ recipientPhone || 'غير مسجل' }}</strong>
                            </div>
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-700 dark:text-slate-300 mb-1">معاينة الرسالة (يمكنك التعديل قبل الإرسال)</label>
                            <textarea
                                v-model="messageDraft"
                                rows="10"
                                :disabled="loadingPreview"
                                class="w-full rounded-xl border-gray-300 dark:border-slate-700 dark:bg-slate-900 text-xs sm:text-sm leading-relaxed"
                            ></textarea>
                        </div>

                        <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-200 dark:border-slate-800">
                            <button
                                type="button"
                                @click="loadPreview(selectedStage)"
                                :disabled="loadingPreview"
                                class="px-3.5 py-2 rounded-xl border border-gray-300 dark:border-slate-700 text-xs font-bold hover:bg-gray-50 dark:hover:bg-slate-800"
                            >
                                ↻ تحديث القالب بالأرقام الحية
                            </button>
                            <button
                                type="button"
                                @click="submitSendWhatsapp"
                                :disabled="sendingWa || !recipientPhone || !messageDraft.trim()"
                                class="px-5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs sm:text-sm font-black shadow-sm disabled:opacity-50"
                            >
                                {{ sendingWa ? 'جاري الإرسال...' : 'إرسال عبر واتساب المنصة الآن 💬' }}
                            </button>
                        </div>
                    </div>

                    <!-- Tab 3: Billing & Notification Logs -->
                    <div v-else class="space-y-5">
                        <div>
                            <h4 class="text-xs font-black text-gray-700 dark:text-slate-300 mb-2">💰 سجل الدفعات والتجديدات</h4>
                            <div v-if="!details?.payments?.length" class="text-xs text-gray-500 py-3 bg-gray-50 dark:bg-slate-900/40 rounded-xl px-3">
                                لا توجد دفعات مسجلة لهذا المطعم بعد.
                            </div>
                            <div v-else class="space-y-2">
                                <div
                                    v-for="p in details.payments"
                                    :key="p.id"
                                    class="flex flex-wrap items-center justify-between gap-2 p-2.5 rounded-xl bg-gray-50 dark:bg-slate-900/60 border border-gray-200 dark:border-slate-800 text-xs"
                                >
                                    <div>
                                        <strong class="text-amber-700 dark:text-amber-400">{{ p.plan.toUpperCase() }}</strong>
                                        <span> • +{{ p.days_added }} يوم</span>
                                        <span class="text-gray-500"> ({{ p.payment_method }})</span>
                                        <span v-if="p.reference_note" class="text-gray-500"> — {{ p.reference_note }}</span>
                                    </div>
                                    <div class="font-bold">
                                        <span class="text-emerald-700 dark:text-emerald-400">{{ Number(p.amount).toLocaleString() }} {{ p.currency }}</span>
                                        <span class="text-gray-400 font-normal ms-2" dir="ltr">{{ (p.created_at || '').slice(0, 10) }}</span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div>
                            <h4 class="text-xs font-black text-gray-700 dark:text-slate-300 mb-2">💬 سجل رسائل الواتساب المرسلة</h4>
                            <div v-if="!details?.notifications?.length" class="text-xs text-gray-500 py-3 bg-gray-50 dark:bg-slate-900/40 rounded-xl px-3">
                                لم تُرسل أي رسائل اشتراك لهذا المطعم بعد.
                            </div>
                            <div v-else class="space-y-2">
                                <div
                                    v-for="n in details.notifications"
                                    :key="n.id"
                                    class="p-2.5 rounded-xl border text-xs"
                                    :class="n.status === 'sent' ? 'bg-emerald-50/50 border-emerald-200 dark:bg-emerald-950/20 dark:border-emerald-900/50' : 'bg-rose-50/50 border-rose-200 dark:bg-rose-950/20 dark:border-rose-900/50'"
                                >
                                    <div class="flex items-center justify-between font-bold mb-1">
                                        <span>{{ details.stages?.[n.stage] || n.stage }}</span>
                                        <span dir="ltr" class="text-[11px]">{{ n.status === 'sent' ? '✅ أُرسلت' : '❌ فشلت' }} • {{ (n.sent_at || '').slice(0, 16).replace('T', ' ') }}</span>
                                    </div>
                                    <p class="text-[11px] text-gray-600 dark:text-slate-400 line-clamp-2 whitespace-pre-line">{{ n.message_body }}</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </Teleport>
</template>
