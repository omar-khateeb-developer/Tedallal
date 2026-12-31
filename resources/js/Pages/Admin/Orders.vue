<script setup lang="ts">
import AdminNav from '@/Components/Admin/AdminNav.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import NotificationToast from '@/Components/NotificationToast.vue';
import ConnectionBanner from '@/Components/ConnectionBanner.vue';
import { useRestaurantOrders } from '@/composables/useRealtimeOrders';
import { useToast } from '@/composables/useToast';
import { useWakeLock } from '@/composables/useWakeLock';
import { useLiveConnection } from '@/composables/useLiveConnection';
import { soundAlerts } from '@/utils/soundAlerts';
import { formatMoney, normalizeCurrency } from '@/utils/money';
import { Head, usePage } from '@inertiajs/vue3';
import { computed, ref, onMounted, onUnmounted } from 'vue';
import axios from 'axios';

interface OrderItem {
    id: number;
    item_name_snapshot: string;
    selected_flavor?: string | null;
    unit_price?: string;
    quantity: number;
    subtotal: string;
    note?: string;
}

interface Order {
    id: number;
    order_number: string;
    status: string;
    status_label: string;
    service_type?: string;
    pickup_window?: number | null;
    paid_at?: string | null;
    restaurant_type?: string;
    windows_count?: number;
    subtotal?: string;
    discount_amount?: string;
    promo_code?: string | null;
    total: string;
    table?: { name: string };
    customer_note?: string | null;
    created_at?: string | null;
    items?: OrderItem[];
}

interface ServiceCallItem {
    id: number;
    table_id: number;
    table_name?: string;
    table?: { id: number; name: string };
    type: 'waiter_call' | 'bill_request';
    status: string;
    payment_method?: string | null;
    reason?: string | null;
    notes?: string | null;
    created_at?: string;
}

interface ActiveSessionItem {
    id: number;
    table_id: number;
    table_name: string;
    table_capacity: number;
    operational_stage: string;
    started_at: string | null;
    billing_started_at: string | null;
    occupied_seats: number;
    seat_fee_rate: string;
    hourly_fee_rate: string;
    elapsed_minutes: number;
    estimated_seat_fee: string;
    estimated_hourly_fee: string;
    estimated_fee_total: string;
    orders_count: number;
    unfinished_orders_count: number;
    orders_total: string;
    orders_unpaid_total: string;
    grand_estimated_total: string;
    can_close: boolean;
    is_mini_coffee: boolean;
    session_end_method: 'final_payment' | 'cashier_close';
}

const orders = ref<Order[]>([]);
const activeSessions = ref<ActiveSessionItem[]>([]);
const serviceCalls = ref<ServiceCallItem[]>([]);
const attendingCallIds = ref<Set<number>>(new Set());
const searchQuery = ref('');
const selectedStatus = ref<string>('all');
const selectedPeriod = ref<'today' | 'yesterday' | 'date'>('today');
const selectedDate = ref('');
const isLoadingOrders = ref(false);
const todayIsoDate = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
const page = usePage();
const restaurantId = computed(() => page.props.restaurantId as number | undefined);
const authRestaurant = computed(() => (page.props.auth as any)?.restaurant);
const authUser = computed(() => (page.props.auth as any)?.user);
const isPrepaid = computed(() => authRestaurant.value?.payment_mode === 'prepaid'
    || (authRestaurant.value?.type === 'prepaid' && !authRestaurant.value?.payment_mode));
const isAdminUser = computed(() => {
    const role = authUser.value?.role;
    return role === 'admin' || role === 'super_admin' || authUser.value?.is_super_admin;
});
const isCashierUser = computed(() => {
    return authUser.value?.role === 'cashier';
});

const statusTabs = computed(() => [
    { key: 'all', label: 'الكل' },
    { key: 'pending', label: isPrepaid.value ? 'بانتظار الدفع 💳' : 'قيد الانتظار ⏳' },
    { key: 'accepted', label: isPrepaid.value ? 'مدفوع ⏳' : 'مقبول ✓' },
    { key: 'preparing', label: 'قيد التحضير 👨‍🍳' },
    { key: 'ready', label: 'جاهز 🔔' },
    { key: 'served', label: 'تم التسليم ✓' },
    { key: 'cancelled', label: 'ملغي ✕' },
]);

const statusCounts = computed<Record<string, number>>(() => {
    const counts: Record<string, number> = {
        all: orders.value.length,
        pending: 0,
        accepted: 0,
        preparing: 0,
        ready: 0,
        served: 0,
        cancelled: 0,
    };
    for (const o of orders.value) {
        if (counts[o.status] !== undefined) {
            counts[o.status]++;
        }
    }
    return counts;
});

const filteredOrders = computed(() => {
    const q = searchQuery.value.trim().toLowerCase();
    return orders.value.filter(o => {
        if (selectedStatus.value !== 'all' && o.status !== selectedStatus.value) {
            return false;
        }
        if (!q) return true;
        return (
            o.order_number.toLowerCase().includes(q) ||
            Boolean(o.table?.name && o.table.name.toLowerCase().includes(q))
        );
    });
});

const pendingCashierOrdersCount = computed(() => 
    orders.value.filter(o => o.status === 'pending' && !o.paid_at).length
);

const { showToast, askConfirm } = useToast();

function playSound() {
    soundAlerts.playCashierAlert();
}

function sortOrdersNewestFirst(list: Order[]): Order[] {
    return [...list].sort((a, b) => {
        const timeA = a.created_at ? new Date(a.created_at).getTime() : 0;
        const timeB = b.created_at ? new Date(b.created_at).getTime() : 0;
        if (timeB !== timeA) return timeB - timeA;
        return b.id - a.id;
    });
}

function formatOrderTime(isoStr?: string | null): string {
    if (!isoStr) return '';
    try {
        const d = new Date(isoStr);
        const time = d.toLocaleTimeString('ar-SY-u-nu-latn', { hour: '2-digit', minute: '2-digit' });
        const localDate = new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
        if (selectedPeriod.value === 'today' && localDate < todayIsoDate) {
            return `${d.toLocaleDateString('ar-SY-u-nu-latn', { month: 'short', day: 'numeric' })} · ${time}`;
        }
        return time;
    } catch {
        return '';
    }
}

async function loadOrders() {
    isLoadingOrders.value = true;
    try {
        const params: Record<string, string> = {};
        if (selectedPeriod.value === 'date' && selectedDate.value) {
            params.date = selectedDate.value;
        } else {
            params.period = selectedPeriod.value;
        }
        const { data } = await axios.get('/api/admin/orders', { params });
        orders.value = sortOrdersNewestFirst(data.data?.data ?? data.data ?? []);
    } finally {
        isLoadingOrders.value = false;
    }
}

function selectPeriod(period: 'today' | 'yesterday') {
    selectedPeriod.value = period;
    selectedDate.value = '';
    loadOrders();
}

function onCustomDateChange() {
    if (selectedDate.value) {
        selectedPeriod.value = 'date';
    } else {
        selectedPeriod.value = 'today';
    }
    loadOrders();
}

async function loadServiceCalls() {
    try {
        const { data } = await axios.get('/api/admin/service-calls');
        serviceCalls.value = data.data ?? [];
    } catch (_) {}
}

async function loadActiveSessions() {
    try {
        const { data } = await axios.get('/api/admin/orders/active-sessions');
        activeSessions.value = data.data ?? [];
    } catch (_) {}
}

const closingSessionModal = ref<ActiveSessionItem | null>(null);
const closingSeats = ref(1);
const closingPaymentConfirmed = ref(true);
const closingSessionSubmitting = ref(false);

function openCloseSessionModal(session: ActiveSessionItem) {
    closingSessionModal.value = session;
    closingSeats.value = Math.max(1, session.occupied_seats || 1);
    closingPaymentConfirmed.value = session.session_end_method === 'final_payment' || !session.is_mini_coffee;
}

function closeSessionModal() {
    if (closingSessionSubmitting.value) return;
    closingSessionModal.value = null;
}

function liveModalSeatFee(session: ActiveSessionItem): string {
    const rate = parseFloat(session.seat_fee_rate || '0') || 0;
    return session.billing_started_at ? (rate * closingSeats.value).toFixed(2) : '0.00';
}

function liveModalTotalDue(session: ActiveSessionItem): string {
    const seat = parseFloat(liveModalSeatFee(session));
    const hourly = parseFloat(session.estimated_hourly_fee || '0') || 0;
    const unpaid = parseFloat(session.orders_unpaid_total || '0') || 0;
    return (seat + hourly + unpaid).toFixed(2);
}

async function confirmCloseSession() {
    const session = closingSessionModal.value;
    if (!session || closingSessionSubmitting.value) return;
    closingSessionSubmitting.value = true;
    try {
        const payload: Record<string, unknown> = {
            payment_confirmed: closingPaymentConfirmed.value,
        };
        if (session.is_mini_coffee) {
            payload.occupied_seats = closingSeats.value;
        }
        const { data } = await axios.post(`/api/admin/orders/tables/${session.table_id}/close-session`, payload);
        closingSessionModal.value = null;
        await Promise.all([loadActiveSessions(), loadOrders()]);
        const invoiceUrl = data.data?.invoice_url;
        showToast('تم إنهاء الجلسة', data.data?.message || `تم إنهاء جلسة ${session.table_name} بنجاح.`, 'success');
        if (invoiceUrl) {
            window.open(invoiceUrl, '_blank');
        }
    } catch (e: any) {
        showToast('تعذر إنهاء الجلسة', e.response?.data?.message || 'تحقق من اكتمال الطلبات النشطة أو تأكيد الدفع.', 'error');
    } finally {
        closingSessionSubmitting.value = false;
    }
}

async function attendCall(call: ServiceCallItem) {
    if (attendingCallIds.value.has(call.id)) return;
    attendingCallIds.value.add(call.id);

    try {
        await axios.post(`/api/admin/service-calls/${call.id}/attend`);
        serviceCalls.value = serviceCalls.value.filter(c => c.id !== call.id);
        const tableName = call.table?.name || call.table_name || 'الطاولة';
        showToast('تمت التلبية', `تمت تلبية نداء ${tableName} بنجاح ✓`, 'success');
    } catch (e: any) {
        showToast('خطأ', e.response?.data?.message || 'تعذر تسجيل التلبية', 'error');
    } finally {
        attendingCallIds.value.delete(call.id);
    }
}

const { isSupported: isWakeLockSupported, isActive: isWakeLockActive, toggleLock: toggleWakeLock } = useWakeLock();
const { isOnline, isSocketConnected, showReconnectedBanner, reconnectNow } = useLiveConnection(loadOrders);

function shareOnWhatsApp(order: Order) {
    const origin = window.location.origin;
    const printUrl = `${origin}/admin/orders/${order.id}/print`;
    const currency = normalizeCurrency((page.props.auth as any)?.restaurant?.currency);
    const restName = (page.props.auth as any)?.restaurant?.name ?? 'المطعم';
    const tableInfo = order.table?.name ? ` (طاولة ${order.table.name})` : (order.service_type === 'takeaway' ? ' (سفري)' : '');
    const itemsText = order.items && order.items.length > 0
        ? '\n📋 تفاصيل الأصناف:\n' + order.items.map(i => `• ${i.quantity}x ${i.item_name_snapshot}${i.selected_flavor ? ` (${i.selected_flavor})` : ''}`).join('\n')
        : '';
    const text = `فاتورة وتتبع طلب #${order.order_number}${tableInfo} من ${restName} 🍽️\n` +
        `• الحالة: ${order.status_label}\n` +
        `• الإجمالي: ${order.total} ${currency}${itemsText}\n\n` +
        `📄 رابط الفاتورة الإلكترونية:\n${printUrl}`;
    window.open(`https://wa.me/?text=${encodeURIComponent(text)}`, '_blank');
}

// حالة نافذة المعاينة التفاعلية للفاتورة الحرارية (80mm)
const receiptOrder = ref<Order | null>(null);
const showReceiptModal = ref(false);

function openReceiptModal(order: Order) {
    receiptOrder.value = order;
    showReceiptModal.value = true;
}

function closeReceiptModal() {
    showReceiptModal.value = false;
    receiptOrder.value = null;
}

function printReceipt(orderId: number) {
    window.open(`/admin/orders/${orderId}/print`, '_blank');
}

function formatReceiptTime(isoStr?: string | null): string {
    if (!isoStr) return new Date().toLocaleTimeString('ar-SY-u-nu-latn', { hour: '2-digit', minute: '2-digit' });
    try {
        const d = new Date(isoStr);
        return d.toLocaleDateString('ar-SY-u-nu-latn', { year: 'numeric', month: 'short', day: 'numeric' }) + ' ' +
               d.toLocaleTimeString('ar-SY-u-nu-latn', { hour: '2-digit', minute: '2-digit' });
    } catch {
        return String(isoStr);
    }
}

function onKeyDown(e: KeyboardEvent) {
    if (e.key === 'Escape') {
        if (closingSessionModal.value) {
            closeSessionModal();
        } else if (showReceiptModal.value) {
            closeReceiptModal();
        }
    }
}

let sessionRefreshTimer: ReturnType<typeof setInterval> | null = null;

onMounted(() => {
    if (typeof window !== 'undefined') {
        window.addEventListener('keydown', onKeyDown);
        sessionRefreshTimer = setInterval(() => {
            if (document.visibilityState === 'visible' && activeSessions.value.some(s => s.is_mini_coffee && s.billing_started_at)) {
                void loadActiveSessions();
            }
        }, 30000);
    }
});

onUnmounted(() => {
    if (typeof window !== 'undefined') {
        window.removeEventListener('keydown', onKeyDown);
    }
    if (sessionRefreshTimer) {
        clearInterval(sessionRefreshTimer);
    }
});

// الطباعة التلقائية للفاتورة (معطّلة / عند جاهزية المطبخ / عند التسليم النهائي)
type AutoPrintTrigger = 'off' | 'on_ready' | 'on_served';
const initialAutoPrintFeatures = (page.props.auth as any)?.restaurant?.effective_features ?? (page.props.auth as any)?.restaurant?.features;
const autoPrintTrigger = ref<AutoPrintTrigger>(
    initialAutoPrintFeatures?.auto_print_trigger === 'on_ready' || initialAutoPrintFeatures?.auto_print_trigger === 'on_served' || initialAutoPrintFeatures?.auto_print_trigger === 'off'
        ? initialAutoPrintFeatures.auto_print_trigger
        : (initialAutoPrintFeatures?.auto_print_on_ready ? 'on_ready' : 'off')
);
const savingAutoPrint = ref(false);

function maybeAutoPrint(orderId: number, newStatus: string, prevStatus?: string | null) {
    if (autoPrintTrigger.value === 'on_ready' && newStatus === 'ready' && prevStatus !== 'ready') {
        triggerAutoPrint(orderId);
    } else if (autoPrintTrigger.value === 'on_served' && newStatus === 'served' && prevStatus !== 'served') {
        triggerAutoPrint(orderId);
    }
}

async function onAutoPrintModeChange(nextMode: AutoPrintTrigger) {
    const previous = autoPrintTrigger.value;
    autoPrintTrigger.value = nextMode;

    if (authUser.value?.role !== 'admin') {
        showToast('تم التحديث للجلسة', 'تم تغيير وضع الطباعة التلقائية لهذه الجلسة (الحفظ الدائم متاح لمدير المطعم)', 'info');
        return;
    }

    savingAutoPrint.value = true;
    try {
        await axios.patch('/api/admin/restaurant', { auto_print_trigger: nextMode });
        const labels: Record<AutoPrintTrigger, string> = {
            off: 'تم تعطيل الطباعة التلقائية وحفظ الإعداد',
            on_ready: 'تم تفعيل الطباعة التلقائية عند جاهزية المطبخ (جاهز)',
            on_served: 'تم تفعيل الطباعة التلقائية عند التسليم من المطبخ (تم التسليم)',
        };
        showToast('إعدادات الطباعة', labels[nextMode], 'success');
    } catch (e: any) {
        autoPrintTrigger.value = previous;
        showToast('خطأ', e.response?.data?.message ?? 'تعذر حفظ إعداد الطباعة التلقائية', 'error');
    } finally {
        savingAutoPrint.value = false;
    }
}

function triggerAutoPrint(orderId: number) {
    let iframe = document.getElementById('auto-print-receipt-frame') as HTMLIFrameElement;
    if (!iframe) {
        iframe = document.createElement('iframe');
        iframe.id = 'auto-print-receipt-frame';
        iframe.style.position = 'fixed';
        iframe.style.right = '0';
        iframe.style.bottom = '0';
        iframe.style.width = '0';
        iframe.style.height = '0';
        iframe.style.border = '0';
        iframe.style.opacity = '0';
        document.body.appendChild(iframe);
    }
    iframe.src = `/admin/orders/${orderId}/print`;
}

const updatingIds = ref<Set<number>>(new Set());

async function updateStatus(order: Order, status: string, pickupWindow?: number | null) {
    if (updatingIds.value.has(order.id)) return;
    updatingIds.value.add(order.id);

    try {
        const payload: { status: string; pickup_window?: number | null } = { status };
        if (pickupWindow !== undefined && pickupWindow !== null) {
            payload.pickup_window = pickupWindow;
        }

        const prevStatus = order.status;
        const { data } = await axios.patch(`/api/admin/orders/${order.id}/status`, payload);
        const index = orders.value.findIndex(o => o.id === order.id);
        if (index !== -1) {
            orders.value[index] = data.data ?? { ...order, status, pickup_window: payload.pickup_window };
        }

        if (status === 'cancelled') {
            showToast('تم إلغاء الطلب', `تم إلغاء الطلب #${order.order_number}`, 'success');
        }

        void loadActiveSessions();

        // تشغيل الطباعة التلقائية حسب توقيت المطعم المحدد (عند الجاهزية أو عند التسليم)
        maybeAutoPrint(order.id, status, prevStatus);
    } catch (error: any) {
        showToast('خطأ', error.response?.data?.message ?? 'تعذّر تحديث حالة الطلب', 'error');
        await loadOrders();
    } finally {
        updatingIds.value.delete(order.id);
    }
}

function canCancelOrder(order: Order): boolean {
    return order.status === 'pending' && !order.paid_at;
}

async function cancelOrder(order: Order) {
    const confirmed = await askConfirm({
        title: 'تأكيد إلغاء الطلب',
        message: `هل تريد إلغاء الطلب #${order.order_number}؟ يمكن إلغاؤه قبل الدفع فقط وقبل إرساله إلى المطبخ.`,
        confirmText: 'إلغاء الطلب',
        danger: true,
    });

    if (confirmed) await updateStatus(order, 'cancelled');
}


useRestaurantOrders(restaurantId.value, {
    onInitialLoad: () => {
        loadOrders();
        loadServiceCalls();
        loadActiveSessions();
    },
    onOrderCreated: (newOrder) => {
        if (selectedPeriod.value === 'today') {
            const exists = orders.value.find(o => o.id === newOrder.id);
            if (!exists) {
                orders.value = sortOrdersNewestFirst([newOrder as Order, ...orders.value]);
            }
        }
        void loadActiveSessions();
        playSound();
        showToast('طلب جديد', `تم استلام طلب جديد #${newOrder.order_number} ${newOrder.table ? 'من ' + newOrder.table.name : ''}`, 'success');
    },
    onOrderUpdated: (updatedOrder) => {
        const index = orders.value.findIndex(o => o.id === updatedOrder.id);
        const prevStatus = index !== -1 ? orders.value[index].status : null;
        if (index !== -1) {
            const nextList = [...orders.value];
            nextList[index] = updatedOrder as Order;
            orders.value = sortOrdersNewestFirst(nextList);
        } else if (selectedPeriod.value === 'today') {
            orders.value = sortOrdersNewestFirst([updatedOrder as Order, ...orders.value]);
        }
        void loadActiveSessions();

        // إذا وصل تحديث الحالة (مثلاً من شاشة المطبخ KDS) وكان وضع الطباعة التلقائية مطابقاً
        maybeAutoPrint(updatedOrder.id, updatedOrder.status, prevStatus);
    },
    onTableUpdated: () => {
        void loadActiveSessions();
    },
    onServiceCalled: ({ service_call }) => {
        const exists = serviceCalls.value.some(c => c.id === service_call.id);
        if (!exists) {
            serviceCalls.value.unshift(service_call as ServiceCallItem);
        }
        soundAlerts.playWaiterCallAlert(service_call.type === 'bill_request' ? 'bill' : 'waiter');
        const tableName = service_call.table_name ? `طاولة ${service_call.table_name}` : 'طاولة';
        showToast(
            service_call.type === 'bill_request' ? '🧾 طلب حساب' : '🛎️ استدعاء نادل',
            `${tableName}: ${service_call.reason || (service_call.payment_method === 'card' ? 'بطاقة/مدى' : 'نقداً') || 'طلب خدمة'}`,
            'info'
        );
    },
    onServiceAttended: ({ service_call_id }) => {
        serviceCalls.value = serviceCalls.value.filter(c => c.id !== service_call_id);
    }
});
</script>

<template>
    <Head title="الطلبات" />

    <ConnectionBanner :is-online="isOnline" :is-socket-connected="isSocketConnected" :show-reconnected="showReconnectedBanner" @reconnect="reconnectNow" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800 dark:text-white">إدارة الطلبات</h2>
        </template>

        <div class="py-8" dir="rtl">
            <div class="mx-auto max-w-5xl px-4">
                <AdminNav />
            </div>
            <div class="mx-auto max-w-5xl space-y-4 px-4">
                <!-- شريط بحث الكاشير وتنبيه الطلبات بانتظار الدفع -->
                <div class="flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3 bg-white dark:bg-[#0a0f1d] p-3.5 rounded-2xl border border-stone-200 dark:border-slate-800 shadow-xs">
                    <div class="relative flex-1">
                        <input
                            v-model="searchQuery"
                            type="text"
                            class="w-full rounded-xl border-stone-200 dark:border-slate-700 bg-stone-50 dark:bg-slate-900 pr-10 pl-8 py-2 text-sm text-stone-900 dark:text-white placeholder:text-stone-400 focus:border-amber-500 focus:ring-amber-500 transition-colors"
                            placeholder="🔎 ابحث برقم الطلب لمحاسبة الزبون فوراً (مثال: ORD-1042)..."
                        />
                        <button
                            v-if="searchQuery"
                            @click="searchQuery = ''"
                            class="absolute left-3 top-2.5 text-xs text-stone-400 hover:text-stone-600 dark:hover:text-stone-200"
                        >
                            ✕
                        </button>
                    </div>

                    <div v-if="isPrepaid" class="flex items-center gap-2 px-3 py-1.5 rounded-xl bg-amber-50 dark:bg-amber-950/40 border border-amber-200 dark:border-amber-800/60 text-xs font-bold text-amber-800 dark:text-amber-300 shrink-0">
                        <span>💳 بانتظار المحاسبة:</span>
                        <span
                            class="rounded-full bg-amber-500 text-white px-2 py-0.5 text-xs font-black transition-all"
                            :class="{ 'animate-pulse shadow-md shadow-amber-500/40 ring-2 ring-amber-400': pendingCashierOrdersCount > 0 }"
                        >
                            {{ pendingCashierOrdersCount }}
                        </span>
                    </div>

                    <!-- تقرير إغلاق الوردية Z-Report -->
                    <a
                        href="/admin/orders/shift-report"
                        target="_blank"
                        class="flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-purple-50 dark:bg-purple-950/40 border border-purple-200 dark:border-purple-800/60 text-xs font-bold text-purple-800 dark:text-purple-300 hover:bg-purple-100 dark:hover:bg-purple-900/60 transition-all select-none cursor-pointer shrink-0"
                        title="طباعة تقرير إغلاق الوردية اليومي (Z-Report) ومطابقة الصندوق"
                    >
                        <span>📊</span>
                        <span>تقرير الوردية (Z)</span>
                    </a>

                    <!-- إبقاء الشاشة مضاءة -->
                    <button
                        v-if="isWakeLockSupported"
                        @click="toggleWakeLock"
                        type="button"
                        :class="[
                            'flex items-center gap-1.5 px-3 py-1.5 rounded-xl border text-xs font-bold transition-all select-none cursor-pointer shrink-0',
                            isWakeLockActive
                                ? 'bg-amber-500/15 text-amber-600 dark:text-amber-400 border-amber-500/40'
                                : 'bg-stone-50 dark:bg-slate-900 text-stone-600 dark:text-slate-400 border-stone-200 dark:border-slate-800'
                        ]"
                        :title="isWakeLockActive ? 'الشاشة لن تنطفئ (مفعل)' : 'انقر لإبقاء الشاشة مضاءة دائماً'"
                    >
                        <span>{{ isWakeLockActive ? '💡 الشاشة نشطة' : '💤 شاشة عادية' }}</span>
                    </button>

                    <!-- اختيار وضع الطباعة التلقائية (حفظ مباشر للمدير) -->
                    <div
                        :class="[
                            'flex items-center gap-1.5 px-2.5 py-1 rounded-xl border text-xs font-bold transition-all shrink-0',
                            autoPrintTrigger !== 'off'
                                ? 'bg-amber-500/15 text-amber-800 dark:text-amber-300 border-amber-500/40'
                                : 'bg-stone-50 dark:bg-slate-900 text-stone-600 dark:text-slate-400 border-stone-200 dark:border-slate-800'
                        ]"
                        title="اختيار توقيت الطباعة التلقائية للفاتورة"
                    >
                        <span>🖨️</span>
                        <select
                            :value="autoPrintTrigger"
                            :disabled="savingAutoPrint"
                            @change="onAutoPrintModeChange(($event.target as HTMLSelectElement).value as AutoPrintTrigger)"
                            class="bg-transparent border-0 p-0 pl-5 text-xs font-bold focus:ring-0 cursor-pointer text-current"
                            aria-label="وضع الطباعة التلقائية"
                        >
                            <option value="off" class="bg-white dark:bg-slate-900 text-stone-800 dark:text-stone-200">طباعة تلقائية: متوقفة</option>
                            <option value="on_ready" class="bg-white dark:bg-slate-900 text-stone-800 dark:text-stone-200">طباعة تلقائية: عند الجاهزية</option>
                            <option value="on_served" class="bg-white dark:bg-slate-900 text-stone-800 dark:text-stone-200">طباعة تلقائية: عند التسليم</option>
                        </select>
                    </div>

                    <button
                        @click="soundAlerts.playCashierAlert()"
                        type="button"
                        class="flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-emerald-50 dark:bg-emerald-950/40 border border-emerald-200 dark:border-emerald-800/60 text-xs font-bold text-emerald-800 dark:text-emerald-300 hover:bg-emerald-100 dark:hover:bg-emerald-900/60 transition-all select-none cursor-pointer shrink-0"
                        title="التنبيه الصوتي مفعّل، انقر لتجربة نغمة الكاشير الصاخبة"
                    >
                        <span>🔊</span>
                        <span>صوت الكاشير</span>
                    </button>
                </div>

                <!-- فلترة الفترة الزمنية وحالة الطلب -->
                <div class="bg-white dark:bg-[#0a0f1d] p-3 rounded-2xl border border-stone-200 dark:border-slate-800 shadow-xs space-y-2.5">
                    <div class="flex flex-wrap items-center justify-between gap-2 pb-2.5 border-b border-stone-100 dark:border-slate-800/80">
                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="text-xs font-extrabold text-stone-500 dark:text-slate-400">📅 الفترة:</span>
                            <button
                                type="button"
                                @click="selectPeriod('today')"
                                :class="[
                                    'px-3 py-1.5 rounded-xl text-xs font-bold transition-all cursor-pointer border',
                                    selectedPeriod === 'today'
                                        ? 'bg-stone-900 dark:bg-amber-500 text-white dark:text-stone-950 border-stone-900 dark:border-amber-500 shadow-xs'
                                        : 'bg-stone-50 dark:bg-slate-900 text-stone-600 dark:text-slate-300 border-stone-200 dark:border-slate-700 hover:bg-stone-100 dark:hover:bg-slate-800'
                                ]"
                            >
                                اليوم والنشطة
                            </button>
                            <button
                                type="button"
                                @click="selectPeriod('yesterday')"
                                :class="[
                                    'px-3 py-1.5 rounded-xl text-xs font-bold transition-all cursor-pointer border',
                                    selectedPeriod === 'yesterday'
                                        ? 'bg-stone-900 dark:bg-amber-500 text-white dark:text-stone-950 border-stone-900 dark:border-amber-500 shadow-xs'
                                        : 'bg-stone-50 dark:bg-slate-900 text-stone-600 dark:text-slate-300 border-stone-200 dark:border-slate-700 hover:bg-stone-100 dark:hover:bg-slate-800'
                                ]"
                            >
                                أمس
                            </button>
                            <label
                                :class="[
                                    'inline-flex items-center gap-1.5 px-2.5 py-1 rounded-xl text-xs font-bold border transition-all',
                                    selectedPeriod === 'date'
                                        ? 'bg-amber-500/15 text-amber-700 dark:text-amber-300 border-amber-500/50'
                                        : 'bg-stone-50 dark:bg-slate-900 text-stone-600 dark:text-slate-300 border-stone-200 dark:border-slate-700'
                                ]"
                            >
                                <span>تاريخ محدد:</span>
                                <input
                                    v-model="selectedDate"
                                    type="date"
                                    :max="todayIsoDate"
                                    @change="onCustomDateChange"
                                    class="bg-transparent border-0 p-0 text-xs font-bold text-stone-800 dark:text-slate-200 focus:ring-0 cursor-pointer"
                                />
                            </label>
                        </div>
                        <div class="flex items-center gap-2 text-[11px] font-bold text-stone-500 dark:text-slate-400">
                            <span v-if="isLoadingOrders" class="text-amber-600 dark:text-amber-400 animate-pulse">⏳ جاري التحديث...</span>
                            <span>↓ الأحدث إلى الأقدم</span>
                        </div>
                    </div>

                    <div class="flex items-center gap-2 overflow-x-auto sm:flex-wrap">
                        <button
                            v-for="tab in statusTabs"
                            :key="tab.key"
                            type="button"
                            @click="selectedStatus = tab.key"
                            :class="[
                                'shrink-0 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-bold transition-all cursor-pointer select-none border',
                                selectedStatus === tab.key
                                    ? 'bg-gradient-to-r from-amber-500 to-orange-500 text-stone-950 border-amber-500 shadow-sm shadow-amber-500/25 font-black'
                                    : 'bg-stone-50 dark:bg-slate-900 text-stone-600 dark:text-slate-300 border-stone-200 dark:border-slate-700 hover:bg-stone-100 dark:hover:bg-slate-800'
                            ]"
                        >
                            <span>{{ tab.label }}</span>
                            <span
                                :class="[
                                    'px-1.5 py-0.5 rounded-full text-[10px] font-black',
                                    selectedStatus === tab.key
                                        ? 'bg-stone-950/15 text-stone-950'
                                        : 'bg-stone-200 dark:bg-slate-800 text-stone-700 dark:text-slate-300'
                                ]"
                            >
                                {{ statusCounts[tab.key] ?? 0 }}
                            </span>
                        </button>
                    </div>
                </div>

                <!-- الجلسات النشطة للطاولات (إنهاء الجلسة واحتساب التدفئة) -->
                <div v-if="activeSessions.length > 0" class="rounded-2xl bg-white dark:bg-[#0a0f1d] p-4 border border-emerald-200 dark:border-emerald-800/60 shadow-xs space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <span class="relative flex h-2.5 w-2.5">
                                <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                                <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-emerald-500"></span>
                            </span>
                            <h3 class="text-sm font-black text-stone-900 dark:text-white">الجلسات النشطة للطاولات</h3>
                            <span class="rounded-full bg-emerald-100 dark:bg-emerald-950/60 text-emerald-800 dark:text-emerald-300 px-2 py-0.5 text-xs font-black">{{ activeSessions.length }}</span>
                        </div>
                        <span class="text-[11px] text-stone-500 dark:text-slate-400">يمكن للكاشير إنهاء الجلسة واحتساب رسوم التدفئة والجلوس مباشرة</span>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
                        <div
                            v-for="session in activeSessions"
                            :key="session.id"
                            class="rounded-xl border border-stone-200 dark:border-slate-800 bg-stone-50/80 dark:bg-slate-900/70 p-3 flex flex-col justify-between gap-2.5"
                        >
                            <div class="space-y-1">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-black text-sm text-stone-900 dark:text-white">🪑 {{ session.table_name }}</span>
                                    <span class="text-[11px] font-bold text-stone-500 dark:text-slate-400">
                                        ⏱️ {{ session.elapsed_minutes }} دقيقة
                                    </span>
                                </div>
                                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-stone-600 dark:text-slate-300">
                                    <span>الطلبات: <strong>{{ session.orders_count }}</strong></span>
                                    <span v-if="parseFloat(session.orders_unpaid_total) > 0" class="text-amber-700 dark:text-amber-400 font-bold">
                                        غير مدفوع: {{ formatMoney(session.orders_unpaid_total, authRestaurant?.currency) }}
                                    </span>
                                    <span v-if="session.is_mini_coffee && parseFloat(session.estimated_fee_total) > 0" class="text-orange-700 dark:text-orange-300 font-bold">
                                        تدفئة/جلسة: {{ formatMoney(session.estimated_fee_total, authRestaurant?.currency) }}
                                    </span>
                                </div>
                                <p v-if="!session.can_close" class="text-[11px] font-semibold text-amber-700 dark:text-amber-400">
                                    ⏳ يوجد {{ session.unfinished_orders_count }} طلب قيد التنفيذ (أكمل التسليم لإنهاء الجلسة)
                                </p>
                            </div>

                            <button
                                type="button"
                                @click="openCloseSessionModal(session)"
                                class="w-full rounded-xl px-3 py-2 text-xs font-black transition active:scale-95 cursor-pointer"
                                :class="session.can_close
                                    ? 'bg-emerald-600 hover:bg-emerald-500 text-white shadow-xs'
                                    : 'bg-stone-200 dark:bg-slate-800 text-stone-700 dark:text-slate-300 hover:bg-stone-300 dark:hover:bg-slate-700'"
                            >
                                🏁 إنهاء الجلسة{{ session.is_mini_coffee ? ' والفاتورة' : '' }}
                            </button>
                        </div>
                    </div>
                </div>

                <!-- نداءات الخدمة الصامتة وطلبات الحساب الحية للطاولات -->
                <div v-if="serviceCalls.length > 0" class="p-4 rounded-2xl bg-gradient-to-r from-amber-500/10 via-amber-500/5 to-purple-500/10 border-2 border-amber-500/60 shadow-lg shadow-amber-500/10">
                    <div class="flex items-center justify-between mb-3">
                        <div class="flex items-center gap-2">
                            <span class="flex h-3 w-3 rounded-full bg-amber-500 animate-ping"></span>
                            <h3 class="text-sm font-black text-amber-600 dark:text-amber-400 flex items-center gap-1.5">
                                <span>🛎️ نداءات خدمة وطلبات حساب نشطة</span>
                                <span class="bg-amber-500 text-stone-950 px-2 py-0.5 rounded-full text-xs font-black">{{ serviceCalls.length }}</span>
                            </h3>
                        </div>
                        <span class="text-[11px] text-stone-500 dark:text-stone-400">تحديث لحظي مباشر من هواتف الزبائن</span>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                        <div
                            v-for="call in serviceCalls"
                            :key="call.id"
                            class="p-3.5 rounded-xl border transition-all flex items-center justify-between gap-3 shadow-xs"
                            :class="call.type === 'bill_request'
                                ? 'bg-purple-950/40 border-purple-500/50 text-purple-200'
                                : 'bg-amber-950/40 border-amber-500/50 text-amber-200'"
                        >
                            <div class="flex items-center gap-2.5 min-w-0">
                                <span class="text-2xl shrink-0">{{ call.type === 'bill_request' ? '🧾' : '🛎️' }}</span>
                                <div class="min-w-0">
                                    <div class="flex items-center gap-2">
                                        <span class="font-black text-sm text-white">{{ call.table?.name || call.table_name || 'طاولة' }}</span>
                                        <span class="text-[10px] px-1.5 py-0.2 rounded font-bold" :class="call.type === 'bill_request' ? 'bg-purple-500/30 text-purple-300' : 'bg-amber-500/30 text-amber-300'">
                                            {{ call.type === 'bill_request' ? 'طلب حساب' : 'استدعاء نادل' }}
                                        </span>
                                    </div>
                                    <p class="text-xs truncate text-stone-300 mt-0.5">
                                        {{ call.reason || (call.payment_method === 'card' ? '💳 بطاقة / مدى' : (call.payment_method === 'cash' ? '💵 نقداً' : '')) || call.notes || 'طلب خدمة' }}
                                    </p>
                                </div>
                            </div>

                            <button
                                type="button"
                                :disabled="attendingCallIds.has(call.id)"
                                @click="attendCall(call)"
                                class="shrink-0 px-3 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-500 active:scale-95 text-white font-bold text-xs shadow-md transition-all flex items-center gap-1 disabled:opacity-50"
                            >
                                <span v-if="!attendingCallIds.has(call.id)">تمت التلبية ✓</span>
                                <span v-else class="animate-pulse">⏳...</span>
                            </button>
                        </div>
                    </div>
                </div>

                <div v-if="filteredOrders.length === 0" class="rounded-2xl bg-white dark:bg-[#0a0f1d] p-8 text-center text-gray-500 dark:text-gray-400 shadow-xs border border-dashed border-gray-300 dark:border-slate-800 space-y-3">
                    <p>{{ searchQuery || selectedStatus !== 'all' ? 'لم يتم العثور على طلبات مطابقة للتصفية الحالية' : 'لا يوجد طلبات حالياً' }}</p>
                    <button
                        v-if="searchQuery || selectedStatus !== 'all'"
                        type="button"
                        @click="selectedStatus = 'all'; searchQuery = ''"
                        class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-xl bg-amber-500/15 text-amber-700 dark:text-amber-300 border border-amber-500/30 text-xs font-bold hover:bg-amber-500/25 transition cursor-pointer"
                    >
                        <span>عرض كل الطلبات</span>
                    </button>
                </div>
                <article
                    v-for="order in filteredOrders"
                    :key="order.id"
                    class="rounded-2xl bg-white dark:bg-[#0a0f1d] p-4 shadow-xs border transition-all duration-300"
                    :class="[
                        order.status === 'pending' && !order.paid_at
                            ? 'border-amber-400 dark:border-amber-500/80 ring-2 ring-amber-400/40 dark:ring-amber-500/30 shadow-lg shadow-amber-500/10'
                            : 'border-slate-100 dark:border-slate-800'
                    ]"
                >
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <div class="flex items-center gap-2">
                                <span v-if="order.status === 'pending' && !order.paid_at" class="relative flex h-2.5 w-2.5" title="طلب بانتظار المحاسبة الفورية">
                                    <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-amber-400 opacity-75"></span>
                                    <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-amber-500"></span>
                                </span>
                                <p class="font-black text-gray-900 dark:text-white text-base">{{ order.order_number }}</p>
                                <span class="text-xs font-bold text-amber-700 dark:text-amber-400 bg-amber-50 dark:bg-amber-950/50 px-2 py-0.5 rounded-full border border-amber-200/50 dark:border-amber-800/40">
                                    {{ (order.service_type ?? 'dine_in') === 'takeaway' ? (order.table?.name ? `🥡 سفري (${order.table.name})` : '🥡 سفري') : (order.table?.name ? `🍽️ محلي (${order.table.name})` : '🍽️ محلي') }}
                                </span>
                                <span v-if="order.pickup_window" class="text-xs font-bold text-sky-700 dark:text-sky-300 bg-sky-50 dark:bg-sky-950/60 px-2 py-0.5 rounded-full border border-sky-200 dark:border-sky-800/40">
                                    🏢 نافذة {{ order.pickup_window }}
                                </span>
                                <span v-if="order.paid_at" class="text-xs font-bold text-emerald-700 dark:text-emerald-300 bg-emerald-50 dark:bg-emerald-950/60 px-2 py-0.5 rounded-full border border-emerald-200 dark:border-emerald-800/40">
                                    ✓ مدفوع
                                </span>
                                <span v-if="order.created_at" class="text-xs font-semibold text-stone-500 dark:text-slate-400 bg-stone-100 dark:bg-slate-800 px-2 py-0.5 rounded-full">
                                    🕒 {{ formatOrderTime(order.created_at) }}
                                </span>
                            </div>
                            <p class="text-sm font-semibold text-stone-600 dark:text-stone-300 mt-1">
                                القيمة: <span class="font-extrabold text-amber-600 dark:text-amber-400">{{ formatMoney(order.total, authRestaurant?.currency) }}</span>
                            </p>
                        </div>
                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="rounded-full bg-amber-100 dark:bg-amber-950/60 text-amber-800 dark:text-amber-300 border border-amber-200/50 dark:border-amber-700/50 px-3 py-1 text-xs font-bold">
                                {{ order.status_label }}
                            </span>

                            <!-- دور المحاسب / الإدارة حسب نظام المطعم: دفع مسبق vs دفع لاحق -->
                            <button
                                v-if="order.status === 'pending' && (isPrepaid ? !order.paid_at : true)"
                                type="button"
                                :disabled="updatingIds.has(order.id)"
                                class="rounded-xl bg-emerald-600 hover:bg-emerald-700 px-3 py-2 text-xs font-bold text-white shadow-xs disabled:opacity-50 transition-all flex items-center gap-1 cursor-pointer"
                                @click="updateStatus(order, 'accepted')"
                            >
                                {{ isPrepaid ? '💳 تحديد أن الطلب تم دفعه' : '✓ قبول الطلب' }}
                            </button>

                            <!-- الحالات التالية: مؤشرات توضيحية -->
                            <span
                                v-else-if="order.status === 'accepted'"
                                class="rounded-xl bg-blue-50 dark:bg-blue-950/60 text-blue-700 dark:text-blue-300 border border-blue-200 dark:border-blue-800/60 px-3 py-1.5 text-xs font-bold flex items-center gap-1"
                            >
                                {{ isPrepaid ? '⏳ مدفوع • بانتظار استلام المطبخ' : '⏳ مقبول • بانتظار استلام المطبخ' }}
                            </span>

                            <span
                                v-else-if="order.status === 'preparing'"
                                class="rounded-xl bg-purple-50 dark:bg-purple-950/60 text-purple-700 dark:text-purple-300 border border-purple-200 dark:border-purple-800/60 px-3 py-1.5 text-xs font-bold flex items-center gap-1"
                            >
                                👨‍🍳 قيد التحضير {{ order.pickup_window ? `(نافذة ${order.pickup_window})` : '' }}
                            </span>

                            <div v-else-if="order.status === 'ready'" class="flex items-center gap-1.5 flex-wrap">
                                <span
                                    class="rounded-xl bg-emerald-50 dark:bg-emerald-950/60 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-800/60 px-2.5 py-1.5 text-xs font-bold flex items-center gap-1"
                                >
                                    🔔 جاهز {{ order.pickup_window ? `(نافذة ${order.pickup_window})` : '' }}
                                </span>
                                <button
                                    @click="updateStatus(order, 'served')"
                                    type="button"
                                    class="rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white px-3 py-1.5 text-xs font-black shadow-xs active:scale-95 transition-all flex items-center gap-1 cursor-pointer select-none"
                                    title="تأكيد تسليم الطلب للزبون"
                                >
                                    <span>✓</span>
                                    <span>تسليم للزبون</span>
                                </button>
                            </div>

                            <span
                                v-else-if="order.status === 'served'"
                                class="rounded-xl bg-stone-100 dark:bg-slate-800 text-stone-600 dark:text-stone-300 border border-stone-200 dark:border-slate-700 px-3 py-1.5 text-xs font-bold flex items-center gap-1"
                            >
                                ✓ تم تسليم الطلب
                            </span>

                            <span
                                v-else-if="order.status === 'cancelled'"
                                class="rounded-xl bg-red-50 dark:bg-red-950/60 text-red-700 dark:text-red-300 border border-red-200 dark:border-red-800/60 px-3 py-1.5 text-xs font-bold flex items-center gap-1"
                            >
                                ✕ تم إلغاء الطلب
                            </span>

                            <!-- معاينة الفاتورة الحرارية 80mm -->
                            <button
                                v-if="canCancelOrder(order)"
                                @click="cancelOrder(order)"
                                type="button"
                                :disabled="updatingIds.has(order.id)"
                                class="rounded-lg bg-red-50 hover:bg-red-100 disabled:opacity-50 dark:bg-red-950/50 dark:hover:bg-red-900/60 text-red-700 dark:text-red-300 px-2.5 py-2 text-xs font-bold border border-red-200 dark:border-red-800/60 transition-colors flex items-center gap-1 cursor-pointer disabled:cursor-not-allowed"
                                :aria-label="`إلغاء الطلب ${order.order_number}`"
                            >
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18 18 6M6 6l12 12" /></svg>
                                <span>إلغاء</span>
                            </button>

                            <button
                                @click="openReceiptModal(order)"
                                type="button"
                                class="rounded-lg bg-stone-100 hover:bg-amber-500/10 hover:text-amber-600 hover:border-amber-300 dark:bg-slate-800 dark:hover:bg-amber-500/15 dark:hover:text-amber-300 dark:hover:border-amber-500/40 px-2.5 py-2 text-xs font-bold text-stone-700 dark:text-stone-200 border border-stone-200 dark:border-slate-700 transition-all flex items-center gap-1.5 cursor-pointer shadow-2xs select-none"
                                title="معاينة إيصال الفاتورة الحرارية (80mm)"
                            >
                                <span>🧾</span>
                                <span class="hidden sm:inline">معاينة الإيصال</span>
                            </button>

                            <!-- مشاركة الفاتورة عبر واتساب -->
                            <button
                                @click="shareOnWhatsApp(order)"
                                type="button"
                                class="rounded-lg bg-emerald-50 dark:bg-emerald-950/60 text-emerald-700 dark:text-emerald-300 hover:bg-emerald-100 dark:hover:bg-emerald-900/60 border border-emerald-200 dark:border-emerald-800/50 px-2.5 py-2 text-xs font-bold transition-colors flex items-center gap-1 cursor-pointer"
                                title="إرسال الفاتورة وتتبع الطلب للزبون عبر واتساب"
                            >
                                <span>💬</span>
                                <span class="hidden sm:inline">واتساب</span>
                            </button>

                            <!-- طباعة الفاتورة (فقط عند مرحلة التسليم: جاهز أو مسلّم) -->
                            <a
                                v-if="['ready', 'served'].includes(order.status)"
                                :href="`/admin/orders/${order.id}/print`"
                                target="_blank"
                                class="rounded-lg bg-stone-100 dark:bg-slate-800 px-3 py-2 text-sm text-stone-700 dark:text-stone-200 hover:bg-stone-200 dark:hover:bg-slate-700 transition-colors flex items-center gap-1 border border-stone-200 dark:border-slate-700"
                                title="طباعة الفاتورة"
                            >
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"></path></svg>
                                <span class="hidden sm:inline">طباعة</span>
                            </a>
                        </div>
                    </div>

                    <!-- ملاحظة الزبون على الطلب -->
                    <div v-if="order.customer_note" class="mt-3 rounded-xl bg-amber-50 dark:bg-amber-950/40 p-2.5 border border-amber-200 dark:border-amber-800/60 text-amber-900 dark:text-amber-200 text-xs shadow-xs">
                        <div class="flex items-center gap-1 font-bold mb-1 text-amber-800 dark:text-amber-300">
                            <span>📝 ملاحظة الزبون على الطلب:</span>
                        </div>
                        <p class="font-bold text-amber-950 dark:text-amber-100 pr-4 bg-amber-100/50 dark:bg-amber-900/40 p-1.5 rounded-lg border border-amber-200/50 dark:border-amber-800/40">{{ order.customer_note }}</p>
                    </div>

                    <!-- أصناف الطلب مع الملاحظات -->
                    <div v-if="order.items && order.items.length > 0" class="mt-3 pt-2.5 border-t border-stone-100 dark:border-slate-800 space-y-1.5">
                        <div v-for="item in order.items" :key="item.id" class="text-xs text-stone-700 dark:text-stone-300 py-0.5">
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span class="font-bold text-amber-700 dark:text-amber-400 bg-amber-50 dark:bg-amber-950/60 px-1.5 py-0.5 rounded border border-amber-200/40 dark:border-amber-800/40">{{ item.quantity }}x</span>
                                <span class="font-medium text-stone-800 dark:text-stone-200">{{ item.item_name_snapshot }}</span>
                                <span v-if="item.selected_flavor" class="rounded-full bg-amber-100 dark:bg-amber-950/60 px-2 py-0.5 text-[10px] font-bold text-amber-900 dark:text-amber-300 border border-amber-300/60 dark:border-amber-700/50">{{ item.selected_flavor }}</span>
                            </div>
                            <div v-if="item.note" class="mt-0.5 flex items-start gap-1 mr-6 text-[11px] text-amber-800 dark:text-amber-300 bg-amber-50 dark:bg-amber-950/40 rounded px-2 py-0.5 border border-amber-200/60 dark:border-amber-800/50 inline-flex">
                                <span class="font-bold shrink-0">↳ ملاحظة:</span>
                                <span>{{ item.note }}</span>
                            </div>
                        </div>
                    </div>
                </article>
            </div>
        </div>

        <!-- نافذة معاينة الفاتورة الحرارية الواقعية (80mm Thermal Receipt Modal) -->
        <Teleport to="body">
            <div
                v-if="showReceiptModal && receiptOrder"
                class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/75 backdrop-blur-sm transition-opacity duration-300 overflow-y-auto"
                dir="rtl"
                @click.self="closeReceiptModal"
            >
                <div class="relative w-full max-w-[390px] my-auto flex flex-col items-center animate-in fade-in zoom-in-95 duration-200">
                    <!-- أزرار الإجراءات السريعة العلوية -->
                    <div class="w-full flex items-center justify-between mb-2 px-1 text-white text-xs">
                        <span class="font-bold flex items-center gap-1.5 text-amber-300">
                            <span>🧾</span>
                            <span>معاينة إيصال طابعة 80mm</span>
                        </span>
                        <button
                            type="button"
                            @click="closeReceiptModal"
                            class="p-1.5 rounded-full bg-white/20 hover:bg-white/30 text-white transition cursor-pointer"
                            title="إغلاق النافذة (Esc)"
                        >
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>
                    </div>

                    <!-- ورقة الإيصال الحراري الواقعية -->
                    <div class="relative w-full bg-[#fbfbf8] text-stone-900 rounded-lg shadow-2xl p-5 border-t-8 border-dashed border-stone-300 select-text font-mono text-xs overflow-hidden">
                        <!-- ترويسة المطعم -->
                        <div class="text-center pb-3 border-b border-dashed border-stone-300">
                            <h3 class="text-lg font-black tracking-tight text-stone-950 font-sans">
                                {{ authRestaurant?.name || 'مطعم قلعة حلب' }}
                            </h3>
                            <p class="text-[11px] text-stone-600 font-sans mt-0.5">
                                منظومة ضيافة سحابية متطورة • تدلّل
                            </p>
                            <div class="mt-2.5 inline-block border-2 border-stone-900 rounded-md px-3 py-1 bg-stone-100">
                                <span class="text-[10px] block font-bold text-stone-600">رقم الطلب</span>
                                <span class="text-xl font-black tracking-wider text-stone-950">{{ receiptOrder.order_number }}</span>
                            </div>
                        </div>

                        <!-- تفاصيل الجلسة والخدمة -->
                        <div class="py-2.5 border-b border-dashed border-stone-300 space-y-1 text-[11px]">
                            <div class="flex justify-between">
                                <span class="text-stone-500">التاريخ والوقت:</span>
                                <span class="font-bold">{{ formatReceiptTime(receiptOrder.created_at) }}</span>
                            </div>
                            <div class="flex justify-between">
                                <span class="text-stone-500">نوع الطلب:</span>
                                <span class="font-bold">
                                    {{ receiptOrder.service_type === 'takeaway' ? (receiptOrder.table?.name ? `🥡 سفري (${receiptOrder.table.name})` : '🥡 سفري') : (receiptOrder.table?.name ? `🍽️ محلي (${receiptOrder.table.name})` : '🍽️ محلي') }}
                                    <span v-if="receiptOrder.pickup_window" class="text-stone-700"> - نافذة {{ receiptOrder.pickup_window }}</span>
                                </span>
                            </div>
                            <div class="flex justify-between">
                                <span class="text-stone-500">حالة الدفع:</span>
                                <span class="font-bold" :class="receiptOrder.paid_at ? 'text-emerald-700' : 'text-amber-700'">
                                    {{ receiptOrder.paid_at ? '✓ تم الدفع' : '⏳ بانتظار المحاسبة' }}
                                </span>
                            </div>
                        </div>

                        <!-- جدول الأصناف -->
                        <div class="py-3 border-b border-dashed border-stone-300">
                            <div class="flex justify-between font-bold text-stone-700 pb-1.5 border-b border-stone-200 text-[11px]">
                                <span>الصنف / الكمية</span>
                                <span>الإجمالي</span>
                            </div>
                            <div class="divide-y divide-stone-100">
                                <div
                                    v-for="item in (receiptOrder.items ?? [])"
                                    :key="item.id"
                                    class="py-1.5"
                                >
                                    <div class="flex justify-between items-start gap-2">
                                        <div class="min-w-0">
                                            <span class="font-black text-stone-950 ml-1">{{ item.quantity }}x</span>
                                            <span class="font-semibold text-stone-800">{{ item.item_name_snapshot }}</span>
                                        </div>
                                        <span class="font-black text-stone-900 shrink-0">
                                            {{ formatMoney(item.subtotal, authRestaurant?.currency) }}
                                        </span>
                                    </div>
                                    <div v-if="item.selected_flavor" class="text-[10px] text-stone-700 mt-0.5 pr-4 font-bold">
                                        ↳ النكهة: {{ item.selected_flavor }}
                                    </div>
                                    <div v-if="item.note" class="text-[10px] text-stone-500 mt-0.5 pr-4 italic">
                                        ↳ {{ item.note }}
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- الإجماليات المالية -->
                        <div class="py-3 border-b-2 border-dashed border-stone-400 space-y-1.5">
                            <div v-if="receiptOrder.subtotal" class="flex justify-between text-stone-600 text-[11px]">
                                <span>المجموع الفرعي:</span>
                                <span>{{ formatMoney(receiptOrder.subtotal, authRestaurant?.currency) }}</span>
                            </div>
                            <div v-if="parseFloat(String(receiptOrder.discount_amount || '0')) > 0" class="flex justify-between text-emerald-700 font-bold text-[11px]">
                                <span>
                                    خصم الكوبون
                                    <span v-if="receiptOrder.promo_code" dir="ltr" class="font-mono">({{ receiptOrder.promo_code }})</span>:
                                </span>
                                <span dir="ltr">-{{ formatMoney(receiptOrder.discount_amount, authRestaurant?.currency) }}</span>
                            </div>
                            <div class="flex justify-between items-center text-sm font-black text-stone-950 pt-1">
                                <span class="text-base">المجموع النهائي:</span>
                                <span class="text-lg bg-stone-100 px-2 py-0.5 rounded border border-stone-300">
                                    {{ formatMoney(receiptOrder.total, authRestaurant?.currency) }}
                                </span>
                            </div>
                        </div>

                        <!-- ملاحظة الزبون إن وجدت -->
                        <div v-if="receiptOrder.customer_note" class="py-2 border-b border-dashed border-stone-300 text-[10px] text-stone-600">
                            <span class="font-bold text-stone-800">ملاحظة الزبون:</span>
                            <p class="mt-0.5 italic bg-amber-50/60 p-1 rounded">{{ receiptOrder.customer_note }}</p>
                        </div>

                        <!-- كود باركود محاكى للطابعات الحرارية -->
                        <div class="py-3 text-center">
                            <div class="flex items-center justify-center gap-[2px] h-8 max-w-[220px] mx-auto opacity-80">
                                <div class="w-[2px] h-full bg-stone-900"></div>
                                <div class="w-[1px] h-full bg-stone-900"></div>
                                <div class="w-[3px] h-full bg-stone-900"></div>
                                <div class="w-[1px] h-full bg-stone-900"></div>
                                <div class="w-[2px] h-full bg-stone-900"></div>
                                <div class="w-[4px] h-full bg-stone-900"></div>
                                <div class="w-[1px] h-full bg-stone-900"></div>
                                <div class="w-[3px] h-full bg-stone-900"></div>
                                <div class="w-[2px] h-full bg-stone-900"></div>
                                <div class="w-[1px] h-full bg-stone-900"></div>
                                <div class="w-[3px] h-full bg-stone-900"></div>
                                <div class="w-[2px] h-full bg-stone-900"></div>
                                <div class="w-[4px] h-full bg-stone-900"></div>
                                <div class="w-[1px] h-full bg-stone-900"></div>
                                <div class="w-[2px] h-full bg-stone-900"></div>
                            </div>
                            <p class="text-[9px] tracking-widest text-stone-500 mt-1 font-mono">{{ receiptOrder.order_number }}</p>
                        </div>

                        <!-- خاتمة الإيصال -->
                        <div class="text-center pt-1 pb-1 text-[11px] font-sans text-stone-600">
                            <p class="font-bold">شكراً لزيارتكم الكريمة ✨</p>
                            <p class="text-[10px] text-stone-500">نسعد دائماً بخدمتكم وتلبية طلباتكم</p>
                        </div>

                        <!-- الحافة السفلية المشرشرة -->
                        <div class="absolute -bottom-1 left-0 right-0 h-2 bg-transparent border-b-8 border-dashed border-stone-300"></div>
                    </div>

                    <!-- أزرار التحكم والطباعة أسفل الإيصال -->
                    <div class="w-full mt-3 flex items-center gap-2">
                        <button
                            type="button"
                            @click="printReceipt(receiptOrder.id)"
                            class="flex-1 flex items-center justify-center gap-2 py-2.5 px-4 rounded-xl bg-amber-500 hover:bg-amber-600 text-stone-950 font-bold text-xs shadow-lg shadow-amber-500/25 transition active:scale-95 cursor-pointer"
                        >
                            <span>🖨️</span>
                            <span>طباعة الفاتورة الآن</span>
                        </button>
                        <button
                            type="button"
                            @click="shareOnWhatsApp(receiptOrder)"
                            class="flex items-center justify-center gap-1.5 py-2.5 px-3 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-md transition active:scale-95 cursor-pointer"
                            title="إرسال الفاتورة عبر واتساب"
                        >
                            <span>💬</span>
                            <span class="hidden sm:inline">واتساب</span>
                        </button>
                        <button
                            type="button"
                            @click="closeReceiptModal"
                            class="py-2.5 px-3 rounded-xl bg-stone-800 hover:bg-stone-700 text-stone-300 font-bold text-xs transition active:scale-95 cursor-pointer border border-stone-700"
                        >
                            إغلاق
                        </button>
                    </div>
                </div>
            </div>
        </Teleport>
        <!-- نافذة إنهاء الجلسة واحتساب رسوم التدفئة للكاشير -->
        <Teleport to="body">
            <div
                v-if="closingSessionModal"
                class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/70 backdrop-blur-xs"
                dir="rtl"
                @click.self="closeSessionModal"
            >
                <div class="w-full max-w-md rounded-2xl bg-white dark:bg-[#0a0f1d] border border-stone-200 dark:border-slate-800 p-5 shadow-2xl space-y-4">
                    <div class="flex items-center justify-between border-b border-stone-100 dark:border-slate-800 pb-3">
                        <h3 class="text-base font-black text-stone-900 dark:text-white">
                            🏁 إنهاء جلسة {{ closingSessionModal.table_name }}
                        </h3>
                        <button type="button" @click="closeSessionModal" class="text-stone-400 hover:text-stone-600 dark:hover:text-slate-200 font-bold cursor-pointer">✕</button>
                    </div>

                    <div v-if="!closingSessionModal.can_close" class="rounded-xl bg-amber-50 dark:bg-amber-950/40 border border-amber-300 dark:border-amber-800/60 p-3 text-xs font-bold text-amber-900 dark:text-amber-200">
                        ⚠️ يوجد {{ closingSessionModal.unfinished_orders_count }} طلب قيد التنفيذ على هذه الطاولة. قم بتسليم الطلبات أولاً لتتمكن من إغلاق الجلسة.
                    </div>

                    <div class="space-y-2.5 rounded-xl bg-stone-50 dark:bg-slate-900/80 border border-stone-200 dark:border-slate-800 p-3.5 text-xs">
                        <div class="flex justify-between">
                            <span class="text-stone-500 dark:text-slate-400">مدة الجلسة المحتسبة:</span>
                            <strong class="text-stone-900 dark:text-white">{{ closingSessionModal.elapsed_minutes }} دقيقة</strong>
                        </div>
                        <div v-if="closingSessionModal.is_mini_coffee" class="flex items-center justify-between gap-3">
                            <label for="cashier-occupied-seats" class="text-stone-500 dark:text-slate-400">عدد الكراسي المشغولة:</label>
                            <input
                                id="cashier-occupied-seats"
                                v-model.number="closingSeats"
                                type="number"
                                min="1"
                                :max="closingSessionModal.table_capacity || 50"
                                class="w-20 rounded-lg border-stone-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-center font-bold text-stone-900 dark:text-white py-1 text-base sm:text-xs"
                            />
                        </div>
                        <div v-if="closingSessionModal.is_mini_coffee && parseFloat(closingSessionModal.seat_fee_rate) > 0" class="flex justify-between">
                            <span class="text-stone-500 dark:text-slate-400">رسم الكراسي ({{ closingSeats }} × {{ formatMoney(closingSessionModal.seat_fee_rate, authRestaurant?.currency) }}):</span>
                            <strong class="text-stone-900 dark:text-white">{{ formatMoney(liveModalSeatFee(closingSessionModal), authRestaurant?.currency) }}</strong>
                        </div>
                        <div v-if="closingSessionModal.is_mini_coffee && (parseFloat(closingSessionModal.hourly_fee_rate) > 0 || parseFloat(closingSessionModal.estimated_hourly_fee) > 0)" class="flex justify-between">
                            <span class="text-stone-500 dark:text-slate-400">رسوم التدفئة / الجلوس ({{ formatMoney(closingSessionModal.hourly_fee_rate, authRestaurant?.currency) }}/س):</span>
                            <strong class="text-orange-700 dark:text-orange-300">{{ formatMoney(closingSessionModal.estimated_hourly_fee, authRestaurant?.currency) }}</strong>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-stone-500 dark:text-slate-400">طلبات غير مدفوعة:</span>
                            <strong class="text-stone-900 dark:text-white">{{ formatMoney(closingSessionModal.orders_unpaid_total, authRestaurant?.currency) }}</strong>
                        </div>
                        <div class="flex justify-between border-t border-stone-200 dark:border-slate-800 pt-2 text-sm font-black">
                            <span class="text-stone-900 dark:text-white">المستحق الإجمالي:</span>
                            <span class="text-amber-700 dark:text-amber-400">{{ formatMoney(liveModalTotalDue(closingSessionModal), authRestaurant?.currency) }}</span>
                        </div>
                    </div>

                    <label class="flex items-center gap-2.5 text-xs font-bold text-stone-700 dark:text-slate-200 cursor-pointer">
                        <input
                            v-model="closingPaymentConfirmed"
                            type="checkbox"
                            class="rounded border-stone-300 dark:border-slate-700 text-emerald-600 focus:ring-emerald-500"
                        />
                        <span>تأكيد استلام الحساب النهائي وإغلاق الذمة</span>
                    </label>

                    <div class="flex gap-2.5 pt-1">
                        <button
                            type="button"
                            @click="closeSessionModal"
                            class="flex-1 rounded-xl bg-stone-100 dark:bg-slate-800 hover:bg-stone-200 dark:hover:bg-slate-700 py-2.5 text-xs font-bold text-stone-700 dark:text-slate-300 cursor-pointer"
                        >
                            إلغاء
                        </button>
                        <button
                            type="button"
                            :disabled="closingSessionSubmitting || !closingSessionModal.can_close"
                            @click="confirmCloseSession"
                            class="flex-1 rounded-xl bg-emerald-600 hover:bg-emerald-500 disabled:opacity-50 py-2.5 text-xs font-black text-white shadow-md cursor-pointer"
                        >
                            {{ closingSessionSubmitting ? 'جاري الإنهاء...' : 'تأكيد وإنهاء الجلسة' }}
                        </button>
                    </div>
                </div>
            </div>
        </Teleport>
        <NotificationToast />
    </AuthenticatedLayout>
</template>
