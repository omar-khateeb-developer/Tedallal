<script setup lang="ts">
import CartDrawer from '@/Components/Customer/CartDrawer.vue';
import FlavorDropdownPanel, { type FlavorSelection } from '@/Components/Customer/FlavorDropdownPanel.vue';
import CustomerLayout from '@/Layouts/CustomerLayout.vue';
import { router, Head } from '@inertiajs/vue3';
import { computed, defineAsyncComponent, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { normalizeVisualViewport } from '@/composables/useVisualViewport';
import { formatArabicCount } from '@/utils/arabic';
import { formatMoney } from '@/utils/money';
import axios from 'axios';

const AddItemModal = defineAsyncComponent(() => import('@/Components/Customer/AddItemModal.vue'));
const AiWaiterModal = defineAsyncComponent(() => import('@/Components/Customer/AiWaiterModal.vue'));
const CheckoutModal = defineAsyncComponent(() => import('@/Components/Customer/CheckoutModal.vue'));
const ServiceCallModal = defineAsyncComponent(() => import('@/Components/Customer/ServiceCallModal.vue'));

interface MenuItem {
    id: number;
    name: string;
    description: string | null;
    flavors?: string[] | null;
    price: string;
    compare_at_price?: string | null;
    image: string | null;
    category_name?: string;
}

function hasFlavors(item: MenuItem): boolean {
    return Array.isArray(item.flavors) && item.flavors.length > 0;
}

interface Category {
    id: number;
    name: string;
    active_items?: MenuItem[];
}

const props = defineProps<{
    restaurant: {
        name: string;
        currency: string;
        type?: string;
        payment_mode?: 'prepaid' | 'postpaid';
        hide_item_prices?: boolean;
        mini_coffee_session_fees?: { seat_fee?: string; hourly_fee?: string };
        windows_count?: number;
        navbar_image?: string | null;
        logo?: string | null;
        features?: Record<string, any>;
    };
    table: { name: string; public_token: string; table_type?: 'dine_in' | 'takeaway' };
    categories: Category[];
    sessionToken?: string;
    openCart?: boolean;
    activeOrders?: {
        id: number;
        order_number: string;
        status: string;
        total: string;
    }[];
    urlPromo?: {
        code: string;
        discount_label: string;
        discount_type: string;
        discount_value: number;
        min_order_value: number;
        max_discount_amount?: number | null;
        valid: boolean;
        reason_code: string;
        reason_message: string;
        expires_at?: string | null;
    } | null;
    tableNotice?: {
        type: 'cleaning' | 'vip_reserved';
        title: string;
        message: string;
    } | null;
}>();

const activeCategory = ref<number | 'all' | 'offers'>('all');
const viewMode = ref<'grid' | 'list'>(
    typeof window !== 'undefined' && localStorage.getItem('tedallal_menu_view') === 'list' ? 'list' : 'grid'
);

function triggerHaptic(type: 'light' | 'medium' | 'success' | 'warning' = 'light') {
    if (typeof window !== 'undefined' && 'vibrate' in navigator) {
        try {
            if (type === 'light') navigator.vibrate(10);
            else if (type === 'medium') navigator.vibrate(22);
            else if (type === 'success') navigator.vibrate([15, 35, 20]);
            else if (type === 'warning') navigator.vibrate([30, 50, 30]);
        } catch {}
    }
}

function selectCategory(id: number | 'all' | 'offers', event?: MouseEvent) {
    activeCategory.value = id;
    triggerHaptic('light');
    if (event?.currentTarget) {
        (event.currentTarget as HTMLElement).scrollIntoView({
            behavior: 'smooth',
            inline: 'center',
            block: 'nearest',
        });
    }
}

function setViewMode(mode: 'grid' | 'list') {
    viewMode.value = mode;
    try {
        localStorage.setItem('tedallal_menu_view', mode);
    } catch {}
}

function getOfferInfo(item: MenuItem): { hasOffer: boolean; discountPercent: number } {
    const compareAt = Number(item.compare_at_price ?? 0);
    const current = Number(item.price ?? 0);
    if (!compareAt || compareAt <= current || compareAt <= 0) {
        return { hasOffer: false, discountPercent: 0 };
    }
    const pct = Math.round(((compareAt - current) / compareAt) * 100);
    return pct > 0 ? { hasOffer: true, discountPercent: pct } : { hasOffer: false, discountPercent: 0 };
}

const offerItemsCount = computed(() => {
    const seen = new Set<number>();
    let count = 0;
    for (const cat of props.categories) {
        for (const item of (cat.active_items ?? [])) {
            if (!seen.has(item.id) && getOfferInfo(item).hasOffer) {
                seen.add(item.id);
                count++;
            }
        }
    }
    return count;
});

function getDishBadge(item: MenuItem, index: number): { label: string; icon: string; style: string } | null {
    const offer = getOfferInfo(item);
    if (offer.hasOffer) {
        return { label: `خصم ${offer.discountPercent}%`, icon: '🔥', style: 'bg-rose-600 text-white font-black' };
    }
    const text = (item.name + ' ' + (item.description || '')).toLowerCase();
    if (text.includes('شيف') || text.includes('chef') || text.includes('توصية') || text.includes('مميز')) {
        return { label: 'توصية الشيف', icon: '⭐', style: 'bg-amber-500 text-stone-950 font-black' };
    }
    if (text.includes('حار') || text.includes('سبايسي') || text.includes('spicy')) {
        return { label: 'حار', icon: '🌶️', style: 'bg-red-600 text-white font-black' };
    }
    if (text.includes('نباتي') || text.includes('صحي') || text.includes('سلطة') || text.includes('vegan') || text.includes('salad')) {
        return { label: 'نباتي / صحي', icon: '🥗', style: 'bg-emerald-700 text-white font-bold' };
    }
    if (index === 0) {
        return { label: 'الأكثر طلباً', icon: '👑', style: 'bg-amber-700 text-white font-bold' };
    }
    return null;
}
const cartCount = ref(0);
const cartOpen = ref(false);
const checkoutOpen = ref(false);
const selectedItem = ref<MenuItem | null>(null);
const adding = ref(false);
const submitting = ref(false);
const isTakeawayPoint = computed(() => props.table?.table_type === 'takeaway');
const isPrepaid = computed(() => props.restaurant.payment_mode === 'prepaid'
    || (props.restaurant.type === 'prepaid' && !props.restaurant.payment_mode));
const hideItemPrices = computed(() => Boolean(props.restaurant.hide_item_prices));
const miniCoffeeFeesVisible = computed(() => !hideItemPrices.value && props.restaurant.type === 'mini_coffee' && (
    Number(props.restaurant.mini_coffee_session_fees?.seat_fee ?? 0) > 0
    || Number(props.restaurant.mini_coffee_session_fees?.hourly_fee ?? 0) > 0
));
const customerNote = ref('');
const serviceType = ref<'dine_in' | 'takeaway'>(
    props.table?.table_type === 'takeaway' ? 'takeaway' : 'dine_in'
);
const promoCode = ref('');
const cartSubtotal = ref('0.00');
const cartDrawerRef = ref<InstanceType<typeof CartDrawer> | null>(null);
const errorMessage = ref('');
const searchQuery = ref('');

// خريطة لتتبع الأصناف المضافة في السلة وكمياتها لعرضها مباشرة على البطاقة
const cartItemsByMenuItemId = ref<Record<number, { id: number; quantity: number; note: string | null; linesCount: number }>>({});
const expandedFlavorItemId = ref<number | null>(null);
const pendingFlavorsByItemId = ref<Record<number, Record<string, number>>>({});

function toggleFlavorDropdown(itemId: number) {
    expandedFlavorItemId.value = expandedFlavorItemId.value === itemId ? null : itemId;
    triggerHaptic('light');
}

function getPendingFlavors(itemId: number): Record<string, number> {
    return pendingFlavorsByItemId.value[itemId] ?? {};
}

function updatePendingFlavors(itemId: number, next: Record<string, number>) {
    pendingFlavorsByItemId.value = {
        ...pendingFlavorsByItemId.value,
        [itemId]: next,
    };
}

function pendingFlavorCount(itemId: number): number {
    return Object.values(getPendingFlavors(itemId)).reduce((sum, q) => sum + (q > 0 ? q : 0), 0);
}

function pendingFlavorSummary(itemId: number): string {
    const entries = Object.entries(getPendingFlavors(itemId)).filter(([, q]) => q > 0);
    if (entries.length === 0) return 'اختر النكهات والكميات';
    return entries.map(([flavor, q]) => `${q}× ${flavor}`).join('، ');
}
const updatingItemIds = ref<Set<number>>(new Set());

// حالات التأثيرات الحركية والتنبيه العائم السلس
const isCartBumping = ref(false);
const toastInfo = ref<{ show: boolean; name: string } | null>(null);
let toastTimeout: any = null;

function reloadSession() {
    window.location.reload();
}

const defaultDishLogo = '/images/tedallal-golden-logo-pure.png';

function onDishImageError(event: Event) {
    const img = event.target as HTMLImageElement;
    if (img && !img.dataset.fallbackApplied) {
        img.dataset.fallbackApplied = 'true';
        img.src = defaultDishLogo;
        img.classList.remove('object-cover');
        img.classList.add('object-contain', 'p-3', 'bg-gradient-to-br', 'from-amber-950/30', 'via-stone-900', 'to-black');
    }
}

const visibleItems = computed<MenuItem[]>(() => {
    let items: MenuItem[] = [];
    if (activeCategory.value === 'all' || activeCategory.value === 'offers') {
        const seenIds = new Set<number>();
        for (const cat of props.categories) {
            for (const item of (cat.active_items ?? [])) {
                if (!seenIds.has(item.id)) {
                    seenIds.add(item.id);
                    if (activeCategory.value === 'offers' && !getOfferInfo(item).hasOffer) {
                        continue;
                    }
                    items.push({
                        ...item,
                        category_name: cat.name,
                    });
                }
            }
        }
    } else {
        const cat = props.categories.find((c) => c.id === activeCategory.value);
        items = (cat?.active_items ?? []).map((item) => ({
            ...item,
            category_name: cat?.name,
        }));
    }

    if (searchQuery.value.trim()) {
        const q = searchQuery.value.trim().toLowerCase();
        items = items.filter((item) => {
            const nameMatch = item.name.toLowerCase().includes(q);
            const descMatch = item.description?.toLowerCase().includes(q) ?? false;
            const catMatch = item.category_name?.toLowerCase().includes(q) ?? false;
            return nameMatch || descMatch || catMatch;
        });
    }

    return items;
});

const timeGreeting = computed(() => {
    const hour = new Date().getHours();
    if (hour >= 5 && hour < 12) {
        return { icon: '☀️', label: 'صباح الخير' };
    }
    if (hour >= 12 && hour < 17) {
        return { icon: '🍽️', label: 'طاب يومكم' };
    }
    return { icon: '✨', label: 'مساء الخير' };
});

const featuredHighlights = computed<MenuItem[]>(() => {
    const unique: (MenuItem & { catId: number })[] = [];
    const seen = new Set<number>();
    for (const cat of props.categories) {
        for (const item of (cat.active_items ?? [])) {
            if (!seen.has(item.id)) {
                seen.add(item.id);
                unique.push({ ...item, category_name: cat.name, catId: cat.id });
            }
        }
    }
    if (unique.length < 3) {
        return [];
    }

    // أولوية للعروض المخصومة، ثم انتقاء صنف بارز مختلف من كل قسم لمنع التكرار مع بداية الشبكة
    const offers = unique.filter((item) => getOfferInfo(item).hasOffer);
    const picked: MenuItem[] = [...offers];
    const pickedIds = new Set(picked.map((i) => i.id));
    const usedCats = new Set<number>();

    const firstCatId = props.categories[0]?.id;
    const firstCatTopTwo = new Set((props.categories[0]?.active_items ?? []).slice(0, 2).map((i) => i.id));

    for (const item of unique) {
        if (picked.length >= 5) break;
        if (pickedIds.has(item.id) || usedCats.has(item.catId)) continue;
        if (item.catId === firstCatId && firstCatTopTwo.has(item.id)) continue;
        if (getDishBadge(item, 1) || props.categories.length >= 3) {
            picked.push(item);
            pickedIds.add(item.id);
            usedCats.add(item.catId);
        }
    }

    return picked.slice(0, 5);
});

async function refreshCartSummary() {
    try {
        const { data } = await axios.get('/api/public/cart');
        cartCount.value = data.data?.count ?? 0;
        cartSubtotal.value = data.data?.subtotal ?? '0.00';

        const map: Record<number, { id: number; quantity: number; note: string | null; linesCount: number }> = {};
        (data.data?.items ?? []).forEach((ci: any) => {
            const existing = map[ci.menu_item_id];
            if (existing) {
                existing.quantity += ci.quantity;
                existing.linesCount += 1;
            } else {
                map[ci.menu_item_id] = {
                    id: ci.id,
                    quantity: ci.quantity,
                    note: ci.note,
                    linesCount: 1,
                };
            }
        });
        cartItemsByMenuItemId.value = map;
        cartDrawerRef.value?.load();
    } catch {
        cartCount.value = 0;
        cartItemsByMenuItemId.value = {};
    }
}

function triggerCartAnimation() {
    isCartBumping.value = true;
    setTimeout(() => {
        isCartBumping.value = false;
    }, 450);
}

function showAddFeedback(itemName: string) {
    triggerCartAnimation();
    if (toastTimeout) clearTimeout(toastTimeout);
    toastInfo.value = { show: true, name: itemName };
    toastTimeout = setTimeout(() => {
        if (toastInfo.value) {
            toastInfo.value.show = false;
        }
    }, 2400);
}

function openAddModal(item: MenuItem) {
    selectedItem.value = item;
}

// تأكيد الإضافة من نافذة تفاصيل الصنف والملاحظات
async function confirmAdd(payload: { quantity: number; note: string | null; selections?: FlavorSelection[] }) {
    if (!selectedItem.value) return;
    const item = selectedItem.value;
    adding.value = true;
    errorMessage.value = '';
    try {
        if (payload.selections && payload.selections.length > 0) {
            await axios.post('/api/public/cart/items', {
                menu_item_id: item.id,
                note: payload.note,
                selections: payload.selections,
            });
            selectedItem.value = null;
            await refreshCartSummary();
            showAddFeedback(`${payload.quantity}× ${item.name}`);
        } else {
            await axios.post('/api/public/cart/items', {
                menu_item_id: item.id,
                quantity: payload.quantity,
                note: payload.note,
            });
            selectedItem.value = null;
            await refreshCartSummary();
            showAddFeedback(item.name);
        }
        triggerHaptic('success');
        // تجربة مستخدم عصرية: نبقي السلة عائمة دون حجب الشاشة بالنافذة الكبيرة
    } catch (e: any) {
        if (e.response?.status === 404 || e.response?.data?.message?.includes('Model') || e.response?.data?.message?.includes('query results')) {
            errorMessage.value = 'عذراً، هذا الصنف غير متوفر حالياً.';
        } else {
            errorMessage.value = e.response?.data?.message || 'تعذر إضافة الصنف. قد يكون غير متاح.';
        }
    } finally {
        adding.value = false;
    }
}

// إضافة عدة نكهات مباشرة من القائمة المنسدلة على البطاقة (النموذج F)
async function submitFlavorSelections(item: MenuItem, selections: FlavorSelection[]) {
    if (selections.length === 0 || updatingItemIds.value.has(item.id)) return;
    updatingItemIds.value.add(item.id);
    errorMessage.value = '';
    try {
        await axios.post('/api/public/cart/items', {
            menu_item_id: item.id,
            selections,
        });
        const totalQty = selections.reduce((sum, s) => sum + s.quantity, 0);
        const nextPending = { ...pendingFlavorsByItemId.value };
        delete nextPending[item.id];
        pendingFlavorsByItemId.value = nextPending;
        expandedFlavorItemId.value = null;
        await refreshCartSummary();
        showAddFeedback(`${totalQty}× ${item.name}`);
        triggerHaptic('success');
    } catch (e: any) {
        errorMessage.value = e.response?.data?.message || 'تعذر إضافة النكهات المختارة.';
    } finally {
        updatingItemIds.value.delete(item.id);
    }
}

// إضافة سريعة بلمسة واحدة من بطاقة الصنف
async function quickAdd(item: MenuItem) {
    if (hasFlavors(item)) {
        openAddModal(item);
        return;
    }
    if (updatingItemIds.value.has(item.id)) return;
    updatingItemIds.value.add(item.id);
    errorMessage.value = '';
    try {
        await axios.post('/api/public/cart/items', {
            menu_item_id: item.id,
            quantity: 1,
        });
        await refreshCartSummary();
        showAddFeedback(item.name);
        triggerHaptic('medium');
    } catch (e: any) {
        if (e.response?.status === 404 || e.response?.data?.message?.includes('Model') || e.response?.data?.message?.includes('query results')) {
            errorMessage.value = 'عذراً، هذا الصنف غير متوفر حالياً.';
        } else {
            errorMessage.value = e.response?.data?.message || 'تعذر إضافة الصنف.';
        }
    } finally {
        updatingItemIds.value.delete(item.id);
    }
}

// زيادة سريعة للكمية
async function quickIncrement(item: MenuItem) {
    if (hasFlavors(item)) {
        openAddModal(item);
        return;
    }
    const existing = cartItemsByMenuItemId.value[item.id];
    if (!existing) {
        return quickAdd(item);
    }
    if (updatingItemIds.value.has(item.id)) return;
    updatingItemIds.value.add(item.id);
    errorMessage.value = '';
    try {
        await axios.patch(`/api/public/cart/items/${existing.id}`, {
            quantity: existing.quantity + 1,
            note: existing.note,
        });
        await refreshCartSummary();
        triggerCartAnimation();
        triggerHaptic('light');
    } catch (e: any) {
        if (e.response?.status === 404 || e.response?.data?.message?.includes('Model') || e.response?.data?.message?.includes('query results')) {
            errorMessage.value = 'عذراً، هذا الصنف غير متوفر حالياً.';
        } else {
            errorMessage.value = e.response?.data?.message || 'تعذر زيادة الكمية.';
        }
    } finally {
        updatingItemIds.value.delete(item.id);
    }
}

// تقليل سريع للكمية
async function quickDecrement(item: MenuItem) {
    const existing = cartItemsByMenuItemId.value[item.id];
    if (!existing) return;
    if (hasFlavors(item) && existing.linesCount > 1) {
        openCartDrawer();
        return;
    }
    if (updatingItemIds.value.has(item.id)) return;
    updatingItemIds.value.add(item.id);
    errorMessage.value = '';
    try {
        const newQty = existing.quantity - 1;
        if (newQty <= 0) {
            await axios.delete(`/api/public/cart/items/${existing.id}`);
        } else {
            await axios.patch(`/api/public/cart/items/${existing.id}`, {
                quantity: newQty,
                note: existing.note,
            });
        }
        await refreshCartSummary();
        triggerCartAnimation();
        triggerHaptic('light');
    } catch (e: any) {
        errorMessage.value = e.response?.data?.message || 'تعذر تقليل الكمية.';
    } finally {
        updatingItemIds.value.delete(item.id);
    }
}

function openCheckout() {
    normalizeVisualViewport();
    cartOpen.value = false;
    nextTick(() => {
        checkoutOpen.value = true;
    });
}

function openCartDrawer() {
    normalizeVisualViewport();
    cartOpen.value = true;
}

watch(cartOpen, (isOpen) => {
    if (isOpen) normalizeVisualViewport();
});

watch(checkoutOpen, (isOpen) => {
    if (isOpen) normalizeVisualViewport();
});

async function handleDirectOrderSubmit(payload: { serviceType: string; customerNote: string; promoCode: string }) {
    if (submitting.value) return;
    submitting.value = true;
    errorMessage.value = '';
    try {
        const { data } = await axios.post('/api/public/orders', {
            customer_note: payload.customerNote || null,
            service_type: isTakeawayPoint.value ? 'takeaway' : payload.serviceType,
            promo_code: payload.promoCode || null,
        });
        cartOpen.value = false;
        customerNote.value = '';
        promoCode.value = '';
        triggerHaptic('success');
        router.visit(`/t/${props.table.public_token}/orders/${data.data.order_number}`);
    } catch (e: any) {
        if (e.response?.status === 401) {
            errorMessage.value = 'انتهت صلاحية جلسة الطاولة. جاري تحديث الصفحة تلقائياً...';
            setTimeout(() => window.location.reload(), 1200);
            return;
        }
        errorMessage.value = e.response?.data?.message || 'تعذر إرسال الطلب. تحقق من السلة وحاول مرة أخرى.';
    } finally {
        submitting.value = false;
    }
}

async function submitOrder() {
    submitting.value = true;
    errorMessage.value = '';
    try {
        const { data } = await axios.post('/api/public/orders', {
            customer_note: customerNote.value || null,
            service_type: isTakeawayPoint.value ? 'takeaway' : serviceType.value,
            promo_code: promoCode.value || null,
        });
        checkoutOpen.value = false;
        customerNote.value = '';
        promoCode.value = '';
        triggerHaptic('success');
        router.visit(`/t/${props.table.public_token}/orders/${data.data.order_number}`);
    } catch (e: any) {
        errorMessage.value = e.response?.data?.message || 'تعذر إرسال الطلب. تحقق من السلة وحاول مرة أخرى.';
        checkoutOpen.value = false;
        cartOpen.value = true;
    } finally {
        submitting.value = false;
    }
}

function formatPrice(price: string | number) {
    return formatMoney(price, props.restaurant.currency);
}

watch(cartOpen, (isOpen) => {
    if (!isOpen) {
        refreshCartSummary();
    }
});

// ================= SERVICE CALL MODAL STATE (SILENT WAITER & BILL) =================
const showServiceModal = ref(false);
const serviceModalDefaultTab = ref<'waiter' | 'bill'>('waiter');
const activePendingCall = ref<any>(null);
const serviceAlertToast = ref<string | null>(null);

const activeOrdersTotal = computed(() => {
    if (!props.activeOrders || props.activeOrders.length === 0) return undefined;
    const sum = props.activeOrders.reduce((acc, o) => acc + parseFloat(o.total || '0'), 0);
    return sum > 0 ? sum.toFixed(2) : undefined;
});

async function checkServiceStatus() {
    if (isTakeawayPoint.value) return;
    try {
        const { data } = await axios.get(`/api/public/tables/${props.table.public_token}/service-status`);
        if (data.data?.has_active_call && data.data.calls?.length > 0) {
            activePendingCall.value = data.data.calls[0];
        } else {
            activePendingCall.value = null;
        }
    } catch (_) {}
}

function openServiceModal(tab: 'waiter' | 'bill' = 'waiter') {
    if (isTakeawayPoint.value) return;
    serviceModalDefaultTab.value = tab;
    showServiceModal.value = true;
    triggerHaptic('light');
}

function onServiceCallSent(type: 'waiter' | 'bill', data: any) {
    activePendingCall.value = data.service_call;
    serviceAlertToast.value = type === 'bill'
        ? 'تم إرسال طلب الفاتورة إلى الكاشير بنجاح! 🧾'
        : 'تم استدعاء النادل، وهو في طريقه إليكم الآن 🛎️';
    setTimeout(() => {
        serviceAlertToast.value = null;
    }, 4500);
}

async function cancelPendingServiceCall() {
    try {
        await axios.post(`/api/public/tables/${props.table.public_token}/cancel-service-call`);
        activePendingCall.value = null;
        serviceAlertToast.value = 'تم إلغاء الطلب بنجاح.';
        setTimeout(() => {
            serviceAlertToast.value = null;
        }, 3000);
    } catch (_) {}
}

onMounted(() => {
    if (props.sessionToken) {
        axios.defaults.headers.common['X-Session-Token'] = props.sessionToken;
    }
    refreshCartSummary();
    checkServiceStatus();
    if (props.openCart) {
        cartOpen.value = true;
    }

    // Auto-apply coupon from server-resolved prop or URL query param (?coupon=XYZ or ?promo=XYZ)
    try {
        if (props.urlPromo) {
            if (props.urlPromo.valid || props.urlPromo.reason_code === 'future_start') {
                promoCode.value = props.urlPromo.code;
            }
        } else {
            const urlParams = new URLSearchParams(window.location.search);
            const urlPromoParam = urlParams.get('coupon') || urlParams.get('promo');
            if (urlPromoParam) {
                promoCode.value = urlPromoParam.trim().toUpperCase();
            }
        }
    } catch (_) {}

    window.addEventListener('focus', onTabFocus);
    document.addEventListener('visibilitychange', onVisibilityChange);
});

function onTabFocus() {
    refreshCartSummary();
    checkServiceStatus();
}

function onVisibilityChange() {
    if (document.visibilityState === 'visible') {
        onTabFocus();
    }
}

onUnmounted(() => {
    window.removeEventListener('focus', onTabFocus);
    document.removeEventListener('visibilitychange', onVisibilityChange);
});
</script>

<template>
    <Head :title="restaurant.name" />

    <CustomerLayout :navbar-image="restaurant.navbar_image" :logo="restaurant.logo" :hide-banner="true" :flush-top="true">
        <template #title>
            <h1 class="text-lg font-bold text-stone-900 dark:text-white">{{ restaurant.name }}</h1>
            <p
                class="text-sm"
                :class="isTakeawayPoint ? 'text-sky-600 dark:text-sky-400 font-bold' : 'text-stone-500 dark:text-slate-400'"
            >
                {{ isTakeawayPoint ? `🥡 ${table.name} • طلب سفري` : table.name }}
            </p>
        </template>

        <!-- أزرار الإجراءات في شريط التنقل العلوي -->
        <template #actions>
            <div class="flex items-center gap-1.5">
                <!-- زر طلب النادل / الفاتورة السريع (لطاولات الصالة فقط) -->
                <button
                    v-if="!isTakeawayPoint"
                    type="button"
                    class="relative flex h-10 items-center justify-center gap-1.5 px-3 rounded-xl bg-amber-500/15 text-amber-800 hover:bg-amber-500/25 dark:bg-amber-500/20 dark:text-amber-300 dark:hover:bg-amber-500/30 transition-all border border-amber-500/40 active:scale-95 shadow-2xs font-bold text-xs"
                    title="طلب النادل أو الفاتورة"
                    @click="openServiceModal('waiter')"
                >
                    <span class="text-sm">🛎️</span>
                    <span class="hidden sm:inline">الخدمة</span>
                    <span
                        v-if="activePendingCall"
                        class="absolute -top-1 -right-1 flex h-2.5 w-2.5 rounded-full bg-amber-500 animate-ping"
                    ></span>
                </button>

                <!-- زر السلة العلوي في شريط التنقل -->
                <button
                    v-if="cartCount > 0"
                    type="button"
                    class="relative flex h-10 w-10 items-center justify-center rounded-xl bg-amber-50 text-amber-700 hover:bg-amber-100 dark:bg-amber-950/40 dark:text-amber-300 dark:hover:bg-amber-900/60 transition-colors border border-amber-200/80 dark:border-amber-700/60 active:scale-95 shadow-2xs"
                    title="عرض السلة"
                    @click="openCartDrawer"
                >
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 11V7a4 4 0 00-8 0v4M5 9h14l1 12H4L5 9z" />
                    </svg>
                    <span class="absolute -top-1 -right-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-amber-600 px-1 text-[0.625rem] font-black text-white shadow">
                        {{ cartCount }}
                    </span>
                </button>
            </div>
        </template>

        <!-- هيدر الضيافة التفاعلي مع شريط بحث عائم متقاطع مع الحافة المنحنية -->
        <div v-if="miniCoffeeFeesVisible" class="mt-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/30 dark:text-amber-200">
            رسوم الجلسة: {{ formatMoney(restaurant.mini_coffee_session_fees?.seat_fee ?? '0', restaurant.currency) }} للكرسي مرة واحدة<span v-if="Number(restaurant.mini_coffee_session_fees?.hourly_fee ?? 0) > 0">، و{{ formatMoney(restaurant.mini_coffee_session_fees?.hourly_fee ?? '0', restaurant.currency) }} لكل ساعة</span>.
        </div>

        <section class="-mx-4 sm:mx-0 sm:mt-3 mb-3 sm:rounded-3xl sm:overflow-hidden sm:shadow-sm">
            <div
                class="relative overflow-hidden px-4 pt-4 pb-10 bg-cover bg-center"
                :style="restaurant.navbar_image ? { backgroundImage: `url(${restaurant.navbar_image})` } : undefined"
                :class="!restaurant.navbar_image ? 'bg-gradient-to-br from-amber-800 via-amber-900 to-stone-900 dark:from-stone-900 dark:via-amber-950/85 dark:to-[#060913]' : ''"
            >
                <div class="absolute inset-0 bg-gradient-to-b from-stone-900/55 via-stone-900/40 to-stone-950/65 dark:from-stone-950/70 dark:via-stone-950/55 dark:to-[#060913]/90 backdrop-blur-[1px]"></div>
                <div class="relative z-10 flex items-center justify-between gap-3">
                    <div class="min-w-0">
                        <span class="inline-flex items-center gap-1.5 rounded-full bg-amber-500/25 border border-amber-300/45 px-2.5 py-0.5 text-[11px] font-bold text-amber-100 backdrop-blur-md">
                            <span>{{ timeGreeting.icon }}</span>
                            <span>{{ timeGreeting.label }}</span>
                        </span>
                        <p class="mt-1.5 text-sm sm:text-base font-extrabold text-white drop-shadow-sm">
                            ضيافة مختارة على ذوقكم
                        </p>
                        <p class="mt-0.5 text-[11px] text-stone-100/90 font-medium">
                            {{ isTakeawayPoint ? 'طلب سفري سريع التحضير بلمسة واحدة' : 'اطلبوا من الطاولة بلمسة واحدة دون انتظار' }}
                        </p>
                    </div>
                </div>
            </div>

            <!-- الورقة المنحنية وشريط البحث العائم -->
            <div class="relative rounded-t-[26px] bg-stone-50 dark:bg-[#060913] px-4 pt-2 -mt-5 border-t border-white/60 dark:border-amber-500/15 transition-colors duration-300">
                <div class="-mt-6 pb-1">
                    <div class="relative flex items-center">
                        <input
                            v-model="searchQuery"
                            type="search"
                            dir="rtl"
                            aria-label="ابحث عن وجبة أو مشروب"
                            placeholder="ابحث عن وجبة أو مشروب..."
                            class="w-full rounded-2xl border border-stone-200/95 dark:border-amber-500/25 bg-white dark:bg-[#0e1526] text-stone-900 dark:text-white placeholder:text-stone-500 dark:placeholder:text-slate-400 text-xs sm:text-sm pr-10 pl-9 py-2.5 shadow-lg shadow-stone-900/10 dark:shadow-black/45 focus:border-amber-500 focus:ring-amber-500 transition-all"
                        />
                        <span class="absolute right-3.5 text-amber-600 dark:text-amber-400 text-sm pointer-events-none" aria-hidden="true">
                            🔍
                        </span>
                        <button
                            v-if="searchQuery"
                            type="button"
                            @click="searchQuery = ''"
                            aria-label="مسح البحث"
                            class="absolute left-3 text-stone-500 hover:text-stone-700 dark:hover:text-stone-200 text-xs font-bold p-1 rounded-full hover:bg-stone-100 dark:hover:bg-slate-800 transition-colors cursor-pointer"
                            title="مسح البحث"
                        >
                            ✕
                        </button>
                    </div>
                    <div v-if="searchQuery.trim()" class="mt-2 text-[11px] font-semibold text-amber-700 dark:text-amber-400 px-1 flex items-center justify-between">
                        <span>نتائج البحث عن: "{{ searchQuery }}"</span>
                        <span class="text-stone-600 dark:text-slate-400">({{ formatArabicCount(visibleItems.length, 'صنف مطابق', 'صنفان مطابقان', 'أصناف مطابقة', 'صنفاً مطابقاً', 'صنف واحد مطابق') }})</span>
                    </div>
                </div>
            </div>
        </section>

        <!-- تنبيه حالة الطاولة عند مسح QR (مثل التنظيف أو حجز VIP قريب) -->
        <div
            v-if="tableNotice && !isTakeawayPoint"
            class="mb-3 p-3.5 rounded-2xl border text-xs shadow-xs flex items-start gap-2.5"
            :class="tableNotice.type === 'vip_reserved'
                ? 'bg-amber-50 dark:bg-amber-950/50 border-amber-400/60 text-amber-950 dark:text-amber-100'
                : 'bg-sky-50 dark:bg-sky-950/50 border-sky-400/60 text-sky-950 dark:text-sky-100'"
        >
            <span class="text-lg shrink-0">{{ tableNotice.type === 'vip_reserved' ? '👑' : '✨' }}</span>
            <div>
                <p class="font-black">{{ tableNotice.title }}</p>
                <p class="mt-0.5 font-semibold opacity-90 leading-relaxed">{{ tableNotice.message }}</p>
            </div>
        </div>

        <!-- إشعار نجاح طلب الخدمة المؤقت -->
        <transition name="toast-slide">
            <div
                v-if="serviceAlertToast"
                class="mb-3 p-3.5 rounded-2xl bg-gradient-to-r from-emerald-600 to-teal-700 text-white text-xs font-bold shadow-lg flex items-center justify-between gap-2"
            >
                <div class="flex items-center gap-2">
                    <span class="text-base">✅</span>
                    <span>{{ serviceAlertToast }}</span>
                </div>
                <button type="button" @click="serviceAlertToast = null" class="text-white/80 hover:text-white text-sm font-black">✕</button>
            </div>
        </transition>

        <!-- بطاقة متابعة نداء الخدمة النشط للطاولة -->
        <div
            v-if="activePendingCall && !isTakeawayPoint"
            class="mb-4 p-3.5 rounded-2xl bg-amber-500/10 border border-amber-500/40 text-stone-900 dark:text-white flex items-center justify-between gap-3 shadow-xs"
        >
            <div class="flex items-center gap-2.5">
                <div class="w-8 h-8 rounded-full bg-amber-500/20 text-amber-500 flex items-center justify-center shrink-0">
                    <span class="animate-pulse">{{ activePendingCall.type === 'bill_request' ? '🧾' : '🛎️' }}</span>
                </div>
                <div>
                    <p class="text-xs font-black text-amber-700 dark:text-amber-400">
                        {{ activePendingCall.type === 'bill_request' ? 'تم طلب الفاتورة' : 'النداء قيد التلبية' }}
                    </p>
                    <p class="text-[11px] text-stone-600 dark:text-stone-300">
                        {{ activePendingCall.type === 'bill_request' ? 'الكاشير يجهز الحساب الآن' : 'النادل في طريقه إلى طاولتكم' }}
                        <span v-if="activePendingCall.reason">({{ activePendingCall.reason }})</span>
                    </p>
                </div>
            </div>
            <button
                type="button"
                @click="cancelPendingServiceCall"
                class="px-2.5 py-1.5 rounded-xl bg-stone-200 dark:bg-stone-800 hover:bg-rose-500/20 hover:text-rose-400 text-[10px] font-bold text-stone-600 dark:text-stone-400 border border-stone-300 dark:border-stone-700 transition-all shrink-0 active:scale-95"
            >
                إلغاء الطلب
            </button>
        </div>

        <!-- شريط استدعاء النادل والفاتورة السريع لطاولات الصالة / تنبيه نقطة السفري -->
        <div v-if="!isTakeawayPoint" class="mb-3 grid grid-cols-2 gap-2">
            <button
                type="button"
                @click="openServiceModal('waiter')"
                class="py-2 px-3 rounded-xl bg-white dark:bg-stone-900/90 hover:bg-amber-50 dark:hover:bg-amber-950/30 border border-amber-200/80 dark:border-amber-800/50 text-stone-800 dark:text-stone-200 font-bold text-xs flex items-center justify-center gap-2 transition-all shadow-2xs active:scale-98"
            >
                <span class="text-amber-500" aria-hidden="true">🛎️</span>
                <span>استدعاء النادل</span>
            </button>
            <button
                type="button"
                @click="openServiceModal('bill')"
                class="py-2 px-3 rounded-xl bg-white dark:bg-stone-900/90 hover:bg-emerald-50 dark:hover:bg-emerald-950/30 border border-emerald-200/80 dark:border-emerald-800/50 text-stone-800 dark:text-stone-200 font-bold text-xs flex items-center justify-center gap-2 transition-all shadow-2xs active:scale-98"
            >
                <span class="text-emerald-500" aria-hidden="true">🧾</span>
                <span>طلب الفاتورة</span>
            </button>
        </div>
        <div
            v-else
            class="mb-4 flex items-center justify-between gap-2.5 rounded-2xl bg-sky-50/90 dark:bg-sky-950/30 border border-sky-200/80 dark:border-sky-800/60 px-3.5 py-2.5 text-xs text-sky-900 dark:text-sky-200 shadow-2xs"
        >
            <div class="flex items-center gap-2 min-w-0">
                <span class="text-base shrink-0">🥡</span>
                <p class="font-bold">نقطة استلام سفري — اطلب من المنيو واستلم طلبك عند جاهزيته مباشرة</p>
            </div>
            <span class="shrink-0 rounded-full bg-sky-600 text-white px-2.5 py-0.5 text-[10px] font-black">سفري</span>
        </div>

        <!-- شارة تفعيل كود الخصم القادم من الرابط مع توضيح قيمته -->
        <div
            v-if="urlPromo && urlPromo.valid"
            class="mb-4 flex items-center justify-between gap-2.5 rounded-2xl bg-emerald-50/90 dark:bg-emerald-950/30 border border-emerald-200/80 dark:border-emerald-800/60 px-3.5 py-2.5 text-xs text-emerald-900 dark:text-emerald-200 shadow-2xs"
        >
            <div class="flex items-center gap-2 min-w-0">
                <span class="text-base shrink-0">🎟️</span>
                <div class="min-w-0">
                    <p class="font-bold">
                        تم تجهيز كود الخصم (<span dir="ltr" class="font-mono">{{ urlPromo.code }}</span>)
                        <span class="text-emerald-700 dark:text-emerald-300 font-black">بقيمة {{ urlPromo.discount_label }}</span>
                        — سيُطبق تلقائياً على فاتورتك عند فتح السلة!
                    </p>
                    <p v-if="urlPromo.min_order_value > 0 || (urlPromo.max_discount_amount && urlPromo.max_discount_amount > 0)" class="text-[11px] opacity-80 mt-0.5 flex flex-wrap gap-x-3">
                        <span v-if="urlPromo.min_order_value > 0">الحد الأدنى للطلب لتفعيل الخصم: {{ urlPromo.min_order_value }} {{ restaurant.currency }}</span>
                        <span v-if="urlPromo.max_discount_amount && urlPromo.max_discount_amount > 0">الحد الأقصى للخصم: {{ urlPromo.max_discount_amount }} {{ restaurant.currency }}</span>
                    </p>
                </div>
            </div>
            <span class="shrink-0 rounded-full bg-emerald-600 text-white px-2.5 py-0.5 text-[10px] font-black">{{ urlPromo.discount_label }}</span>
        </div>
        <div
            v-else-if="urlPromo && !urlPromo.valid"
            class="mb-4 flex items-center justify-between gap-2.5 rounded-2xl bg-amber-50/90 dark:bg-amber-950/30 border border-amber-200/80 dark:border-amber-800/60 px-3.5 py-2.5 text-xs text-amber-900 dark:text-amber-200 shadow-2xs"
        >
            <div class="flex items-center gap-2 min-w-0">
                <span class="text-base shrink-0">🎟️</span>
                <div class="min-w-0">
                    <p class="font-bold">
                        كود الخصم (<span dir="ltr" class="font-mono">{{ urlPromo.code }}</span>) — {{ urlPromo.discount_label }}
                    </p>
                    <p class="text-[11px] opacity-85 mt-0.5">{{ urlPromo.reason_message }}</p>
                </div>
            </div>
            <span class="shrink-0 rounded-full bg-amber-600 text-white px-2.5 py-0.5 text-[10px] font-black">تنبيه</span>
        </div>
        <div
            v-else-if="promoCode"
            class="mb-4 flex items-center justify-between gap-2.5 rounded-2xl bg-amber-50/90 dark:bg-amber-950/30 border border-amber-200/80 dark:border-amber-800/60 px-3.5 py-2.5 text-xs text-amber-900 dark:text-amber-200 shadow-2xs"
        >
            <div class="flex items-center gap-2 min-w-0">
                <span class="text-base shrink-0">🎟️</span>
                <p class="font-bold">كود الخصم (<span dir="ltr" class="font-mono">{{ promoCode }}</span>) غير مسجل أو غير صالح لهذا المطعم.</p>
            </div>
            <span class="shrink-0 rounded-full bg-amber-600 text-white px-2.5 py-0.5 text-[10px] font-black">غير صالح</span>
        </div>

        <!-- خطأ -->
        <div v-if="errorMessage" class="mb-4 rounded-2xl bg-red-50 dark:bg-red-950/40 border border-red-200 dark:border-red-800/60 px-4 py-3 text-sm text-red-700 dark:text-red-300 flex items-center justify-between gap-2 shadow-2xs">
            <div class="flex items-center gap-2">
                <svg class="w-4 h-4 shrink-0" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>
                <span>{{ errorMessage }}</span>
            </div>
            <button
                v-if="errorMessage.includes('جلسة')"
                @click="reloadSession"
                type="button"
                class="shrink-0 px-3 py-1 rounded-xl bg-red-600 hover:bg-red-700 text-white font-bold text-xs shadow-xs transition"
            >
                تحديث الجلسة ↻
            </button>
        </div>

        <!-- طلبات نشطة -->
        <div v-if="activeOrders && activeOrders.length > 0" class="mb-4 space-y-2">
            <button
                v-for="order in activeOrders"
                :key="order.id"
                class="w-full flex items-center justify-between rounded-2xl bg-gradient-to-l from-amber-500 to-orange-500 dark:from-amber-600 dark:to-amber-700 p-4 shadow-lg shadow-amber-200 dark:shadow-amber-950/40 text-white transition-all active:scale-95"
                @click="router.visit(`/t/${props.table.public_token}/orders/${order.order_number}`)"
            >
                <div class="flex items-center gap-3">
                    <div class="h-10 w-10 flex items-center justify-center rounded-full bg-white/20 animate-pulse">
                        <svg class="h-5 w-5 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                    </div>
                    <div class="text-right">
                        <p class="font-bold text-sm">طلب {{ order.order_number }}</p>
                        <p class="text-xs text-white/80">اضغط لمتابعة حالة طلبك</p>
                    </div>
                </div>
                <svg class="h-5 w-5 text-white/70 rotate-180" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                </svg>
            </button>
        </div>

        <!-- مختارات تفتح الشهية (الأكثر طلباً والعروض المميزة بتصوير حقيقي) -->
        <section
            v-if="activeCategory === 'all' && !searchQuery.trim() && featuredHighlights.length > 0"
            class="mb-4"
        >
            <div class="mb-2.5 flex items-center justify-between gap-2">
                <div class="flex items-center gap-1.5">
                    <span class="text-sm">👑</span>
                    <h2 class="text-sm font-extrabold text-stone-900 dark:text-white">مختارات تفتح الشهية</h2>
                </div>
                <button
                    v-if="offerItemsCount > 0"
                    type="button"
                    class="text-xs font-bold text-rose-600 dark:text-rose-400 hover:underline flex items-center gap-1"
                    @click="selectCategory('offers')"
                >
                    <span>عرض العروض</span>
                    <span>({{ offerItemsCount }})</span>
                </button>
                <span v-else class="text-[11px] font-semibold text-amber-700 dark:text-amber-400">
                    الأكثر طلباً اليوم
                </span>
            </div>

            <div class="-mx-4 px-4 flex gap-3 overflow-x-auto pb-1.5 scrollbar-hide snap-x scroll-smooth">
                <article
                    v-for="item in featuredHighlights"
                    :key="'highlight-' + item.id"
                    class="group w-40 shrink-0 snap-start flex flex-col rounded-2xl bg-white dark:bg-[#0a0f1d] overflow-hidden shadow-xs ring-1 ring-stone-200/80 dark:ring-amber-500/20 hover:ring-amber-500/50 transition-all duration-200 cursor-pointer"
                    @click="openAddModal(item)"
                >
                    <div class="relative h-24 w-full bg-gradient-to-br from-amber-50 to-stone-100 dark:from-slate-900 dark:to-slate-800 overflow-hidden">
                        <img
                            :src="item.image || defaultDishLogo"
                            :alt="item.name"
                            width="160"
                            height="96"
                            decoding="async"
                            loading="lazy"
                            :class="(item.image && !item.image.includes('tedallal-golden-logo'))
                                ? 'h-full w-full object-cover group-hover:scale-105 transition-transform duration-300'
                                : 'h-full w-full object-contain p-3 bg-gradient-to-br from-amber-500/10 via-stone-900 to-[#070709]'"
                            @error="onDishImageError"
                        />
                        <span
                            v-if="getDishBadge(item, 1)"
                            class="absolute top-1.5 start-1.5 inline-flex items-center gap-0.5 rounded-full px-1.5 py-0.5 text-[9px] shadow-sm backdrop-blur-md"
                            :class="getDishBadge(item, 1)?.style"
                        >
                            <span>{{ getDishBadge(item, 1)?.icon }}</span>
                            <span>{{ getDishBadge(item, 1)?.label }}</span>
                        </span>
                    </div>

                    <div class="p-2.5 flex-1 flex flex-col justify-between">
                        <h3 class="text-xs font-bold text-stone-900 dark:text-white line-clamp-1">
                            {{ item.name }}
                        </h3>
                        <div class="mt-2 flex items-center justify-between gap-1.5">
                            <span v-if="!hideItemPrices" class="text-xs font-black text-amber-700 dark:text-amber-400 truncate">
                                {{ formatPrice(item.price) }}
                            </span>
                            <span v-else class="text-[11px] font-semibold text-stone-400 dark:text-slate-500">
                                اضغط للاختيار
                            </span>
                            <div @click.stop>
                                <div
                                    v-if="cartItemsByMenuItemId[item.id]"
                                    class="flex items-center gap-0.5 bg-amber-50 dark:bg-amber-950/50 border border-amber-200/90 dark:border-amber-700/60 rounded-full p-0.5"
                                >
                                    <button
                                        type="button"
                                        class="h-5 w-5 rounded-full bg-white dark:bg-slate-800 text-amber-800 dark:text-amber-300 font-bold flex items-center justify-center hover:bg-amber-100 active:scale-90 transition-all text-[11px]"
                                        :disabled="updatingItemIds.has(item.id)"
                                        :aria-label="`تقليل كمية ${item.name}`"
                                        @click="quickDecrement(item)"
                                    >
                                        −
                                    </button>
                                    <span class="text-[11px] font-black text-amber-900 dark:text-amber-200 min-w-[14px] text-center">
                                        {{ cartItemsByMenuItemId[item.id].quantity }}
                                    </span>
                                    <button
                                        type="button"
                                        class="h-5 w-5 rounded-full bg-amber-700 dark:bg-amber-500 text-white dark:text-stone-950 font-bold flex items-center justify-center hover:bg-amber-800 active:scale-90 transition-all text-[11px]"
                                        :disabled="updatingItemIds.has(item.id)"
                                        :aria-label="`زيادة كمية ${item.name}`"
                                        @click="quickIncrement(item)"
                                    >
                                        +
                                    </button>
                                </div>
                                <button
                                    v-else
                                    type="button"
                                    class="h-6 w-6 shrink-0 rounded-full bg-amber-700 dark:bg-amber-500 text-white dark:text-stone-950 font-black flex items-center justify-center shadow-xs hover:bg-amber-800 dark:hover:bg-amber-400 active:scale-90 transition-transform text-xs"
                                    :disabled="updatingItemIds.has(item.id)"
                                    :aria-label="`+ ${item.name}`"
                                    @click="quickAdd(item)"
                                >
                                    +
                                </button>
                            </div>
                        </div>
                    </div>
                </article>
            </div>
        </section>

        <!-- تبويبات الأصناف - تثبت بسلاسة تحت الهيدر عند التمرير مع تأثير زجاجي فاخر -->
        <div class="sticky top-16 z-10 -mx-4 bg-stone-50/95 dark:bg-[#060913]/95 backdrop-blur-xl px-4 pt-2.5 pb-3 mb-3 border-b border-stone-200/70 dark:border-slate-800/80 shadow-xs transition-all">
            <div class="flex gap-2 overflow-x-auto pb-1 scrollbar-hide scroll-smooth">
                <!-- تبويب الكل -->
                <button
                    type="button"
                    class="whitespace-nowrap rounded-full px-4 py-2 text-sm font-semibold transition-all duration-200 shrink-0 flex items-center gap-1.5 active:scale-95 select-none"
                    :class="activeCategory === 'all'
                        ? 'bg-gradient-to-r from-amber-500 to-amber-600 text-white font-bold shadow-md shadow-amber-500/25 ring-1 ring-amber-400/50 scale-[1.02]'
                        : 'bg-white/90 text-stone-600 ring-1 ring-stone-200 dark:bg-slate-900/90 dark:text-slate-300 dark:ring-slate-800 hover:dark:bg-slate-800'"
                    @click="selectCategory('all', $event)"
                >
                    <span>الكل</span>
                </button>

                <!-- تبويب العروض (يظهر تلقائياً عند وجود أصناف بسعر مشطوب) -->
                <button
                    v-if="offerItemsCount > 0"
                    type="button"
                    class="whitespace-nowrap rounded-full px-4 py-2 text-sm font-semibold transition-all duration-200 shrink-0 flex items-center gap-1.5 active:scale-95 select-none"
                    :class="activeCategory === 'offers'
                        ? 'bg-gradient-to-r from-rose-600 to-amber-500 text-white font-bold shadow-md shadow-rose-500/25 ring-1 ring-rose-400/50 scale-[1.02]'
                        : 'bg-rose-50/90 text-rose-700 ring-1 ring-rose-200 dark:bg-rose-950/40 dark:text-rose-300 dark:ring-rose-800/60 hover:dark:bg-rose-900/40'"
                    @click="selectCategory('offers', $event)"
                >
                    <span>🔥 العروض</span>
                    <span class="text-[11px] opacity-90 font-black">({{ offerItemsCount }})</span>
                </button>

                <button
                    v-for="category in categories"
                    :key="category.id"
                    type="button"
                    class="whitespace-nowrap rounded-full px-4 py-2 text-sm font-semibold transition-all duration-200 shrink-0 active:scale-95 select-none"
                    :class="activeCategory === category.id
                        ? 'bg-gradient-to-r from-amber-500 to-amber-600 text-white font-bold shadow-md shadow-amber-500/25 ring-1 ring-amber-400/50 scale-[1.02]'
                        : 'bg-white/90 text-stone-600 ring-1 ring-stone-200 dark:bg-slate-900/90 dark:text-slate-300 dark:ring-slate-800 hover:dark:bg-slate-800'"
                    @click="selectCategory(category.id, $event)"
                >
                    {{ category.name }}
                </button>
            </div>

            <!-- شريط أدوات العرض: عدد الأصناف + مبدل نمط الشبكة/القائمة (مستوحى من Restoria) -->
            <div class="flex items-center justify-between mt-2 pt-2 border-t border-stone-200/40 dark:border-slate-800/40 text-xs text-stone-600 dark:text-slate-400">
                <span class="font-medium">
                    {{ formatArabicCount(visibleItems.length, 'صنف', 'صنفان', 'أصناف', 'صنفاً', 'صنف واحد') }}
                </span>
                <div class="flex items-center bg-stone-200/70 dark:bg-slate-800/80 p-0.5 rounded-lg gap-0.5">
                    <button
                        type="button"
                        class="flex items-center gap-1 px-2 py-1 rounded-md transition-all font-medium"
                        :class="viewMode === 'grid' ? 'bg-white dark:bg-stone-900 text-amber-700 dark:text-amber-400 shadow-2xs font-bold' : 'text-stone-600 dark:text-slate-400 hover:text-stone-900 dark:hover:text-white'"
                        title="عرض شبكي (Restoria Grid)"
                        :aria-pressed="viewMode === 'grid'"
                        @click="setViewMode('grid')"
                    >
                        <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M3 3h8v8H3V3zm10 0h8v8h-8V3zM3 13h8v8H3v-8zm10 0h8v8h-8v-8z"/>
                        </svg>
                        <span class="text-[0.6875rem]">شبكي</span>
                    </button>
                    <button
                        type="button"
                        class="flex items-center gap-1 px-2 py-1 rounded-md transition-all font-medium"
                        :class="viewMode === 'list' ? 'bg-white dark:bg-stone-900 text-amber-700 dark:text-amber-400 shadow-2xs font-bold' : 'text-stone-600 dark:text-slate-400 hover:text-stone-900 dark:hover:text-white'"
                        title="عرض قائمة (Compact List)"
                        :aria-pressed="viewMode === 'list'"
                        @click="setViewMode('list')"
                    >
                        <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M4 6h16v2H4V6zm0 5h16v2H4v-2zm0 5h16v2H4v-2z"/>
                        </svg>
                        <span class="text-[0.6875rem]">قائمة</span>
                    </button>
                </div>
            </div>
        </div>

        <!-- قائمة الأصناف: النمط الشبكي الفاخر (عمودان مريحان للموبايل) أو القائمة الأفقية -->
        <div
            :class="viewMode === 'grid'
                ? 'grid grid-cols-2 gap-3.5 pb-32'
                : 'grid grid-cols-1 gap-3 pb-32'"
        >
            <!-- بطاقة النمط الشبكي (Restoria Luxury Grid) -->
            <template v-if="viewMode === 'grid'">
                <article
                    v-for="(item, idx) in visibleItems"
                    :key="'grid-' + item.id"
                    :class="[
                        'group flex flex-col rounded-2xl bg-white dark:bg-[#0a0f1d] overflow-hidden shadow-2xs ring-1 ring-stone-100/90 dark:ring-slate-800/80 hover:shadow-lg hover:dark:ring-amber-500/40 transition-all duration-200 cursor-pointer',
                        hasFlavors(item) && expandedFlavorItemId === item.id ? 'col-span-2 ring-2 ring-amber-500/60' : ''
                    ]"
                    @click="openAddModal(item)"
                >
                    <!-- صورة الصنف مع شارة تذوق Restoria الفاخرة -->
                    <div class="relative w-full aspect-[4/3] bg-gradient-to-br from-amber-50 to-stone-100 dark:from-slate-900 dark:to-slate-800 overflow-hidden flex items-center justify-center">
                        <img
                            :src="item.image || defaultDishLogo"
                            :alt="item.name"
                            width="320"
                            height="240"
                            decoding="async"
                            loading="lazy"
                            :class="[
                                (item.image && !item.image.includes('tedallal-golden-logo'))
                                    ? 'h-full w-full object-cover group-hover:scale-105 transition-transform duration-300'
                                    : 'h-full w-full object-contain p-4 bg-gradient-to-br from-amber-500/10 via-stone-900 to-[#070709] drop-shadow-[0_4px_12px_rgba(218,165,32,0.35)]'
                            ]"
                            @error="onDishImageError"
                        />

                        <!-- شارة الطهي الفاخرة (Restoria Badge) -->
                        <span
                            v-if="getDishBadge(item, idx)"
                            class="absolute top-2 start-2 inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[0.625rem] shadow-sm backdrop-blur-md"
                            :class="getDishBadge(item, idx)?.style"
                        >
                            <span>{{ getDishBadge(item, idx)?.icon }}</span>
                            <span>{{ getDishBadge(item, idx)?.label }}</span>
                        </span>

                        <!-- شارة الكمية في السلة -->
                        <span
                            v-if="cartItemsByMenuItemId[item.id]"
                            class="absolute top-2 end-2 flex h-5 min-w-5 items-center justify-center rounded-full bg-amber-500 px-1 text-[0.6875rem] font-black text-stone-950 shadow-md ring-2 ring-white dark:ring-slate-900"
                        >
                            {{ cartItemsByMenuItemId[item.id].quantity }}
                        </span>
                    </div>

                    <!-- تفاصيل البطاقة الشبكية -->
                    <div class="flex-1 p-3 flex flex-col justify-between">
                        <div>
                            <span
                                v-if="activeCategory === 'all' && item.category_name"
                                class="inline-block text-[0.6875rem] font-bold text-amber-700 dark:text-amber-400/90 mb-1"
                            >
                                {{ item.category_name }}
                            </span>
                            <h3 class="font-bold text-gray-900 dark:text-white text-sm sm:text-base line-clamp-2 leading-snug group-hover:text-amber-700 dark:group-hover:text-amber-400 transition-colors">
                                {{ item.name }}
                            </h3>
                            <p v-if="item.description" class="mt-1 text-xs text-stone-600 dark:text-slate-400 line-clamp-2 leading-relaxed">
                                {{ item.description }}
                            </p>
                            <span
                                v-if="hasFlavors(item)"
                                class="mt-1.5 inline-flex items-center gap-1 rounded-full bg-amber-50 dark:bg-amber-950/40 border border-amber-200/70 dark:border-amber-800/50 px-2 py-0.5 text-[10px] font-bold text-amber-800 dark:text-amber-300"
                            >
                                اختر النكهة ({{ item.flavors!.length }})
                            </span>
                        </div>

                        <div class="flex items-center justify-between mt-3 pt-2 border-t border-stone-100 dark:border-slate-800/60 gap-2">
                            <div v-if="!hideItemPrices" class="flex flex-col leading-tight min-w-0">
                                <span
                                    v-if="getOfferInfo(item).hasOffer && item.compare_at_price"
                                    class="text-[11px] line-through text-stone-400 dark:text-slate-500 font-semibold truncate"
                                >
                                    {{ formatPrice(item.compare_at_price) }}
                                </span>
                                <p class="font-black text-amber-700 dark:text-amber-400 text-sm sm:text-base">
                                    {{ formatPrice(item.price) }}
                                </p>
                            </div>
                            <span v-else class="text-[11px] font-semibold text-stone-400 dark:text-slate-500">
                                متاح للطلب
                            </span>

                            <!-- أزرار الإضافة السريعة أو زر القائمة المنسدلة للنكهات -->
                            <div @click.stop>
                                <button
                                    v-if="hasFlavors(item)"
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded-xl border border-amber-300/80 dark:border-amber-700/60 bg-amber-50 dark:bg-amber-950/40 px-2.5 py-1.5 text-[11px] font-bold text-amber-900 dark:text-amber-300 hover:bg-amber-100 dark:hover:bg-amber-900/50 transition cursor-pointer"
                                    @click="toggleFlavorDropdown(item.id)"
                                >
                                    <span class="truncate max-w-[92px]">
                                        {{ pendingFlavorCount(item.id) > 0 ? pendingFlavorSummary(item.id) : 'النكهات' }}
                                    </span>
                                    <span
                                        v-if="pendingFlavorCount(item.id) > 0"
                                        class="rounded-full bg-amber-600 text-white px-1.5 py-0.2 text-[10px] font-black font-mono"
                                    >
                                        {{ pendingFlavorCount(item.id) }}
                                    </span>
                                    <span>{{ expandedFlavorItemId === item.id ? '▴' : '▾' }}</span>
                                </button>
                                <div
                                    v-else-if="cartItemsByMenuItemId[item.id]"
                                    class="flex items-center gap-1 bg-amber-50 dark:bg-amber-950/50 border border-amber-200/90 dark:border-amber-700/60 rounded-full p-0.5 shadow-2xs"
                                >
                                    <button
                                        type="button"
                                        class="h-7 w-7 rounded-full bg-white dark:bg-slate-800 text-amber-800 dark:text-amber-300 font-bold flex items-center justify-center hover:bg-amber-100 dark:hover:bg-slate-700 active:scale-90 transition-all text-xs"
                                        :disabled="updatingItemIds.has(item.id)"
                                        :aria-label="`تقليل كمية ${item.name}`"
                                        @click="quickDecrement(item)"
                                    >
                                        −
                                    </button>
                                    <span class="text-xs font-black text-amber-900 dark:text-amber-200 min-w-[16px] text-center">
                                        {{ cartItemsByMenuItemId[item.id].quantity }}
                                    </span>
                                    <button
                                        type="button"
                                        class="h-7 w-7 rounded-full bg-amber-700 dark:bg-amber-500 text-white dark:text-stone-950 font-bold flex items-center justify-center hover:bg-amber-800 dark:hover:bg-amber-400 active:scale-90 transition-all text-xs"
                                        :disabled="updatingItemIds.has(item.id)"
                                        :aria-label="`زيادة كمية ${item.name}`"
                                        @click="quickIncrement(item)"
                                    >
                                        +
                                    </button>
                                </div>
                                <button
                                    v-else
                                    type="button"
                                    class="h-8 w-8 rounded-full bg-amber-700 dark:bg-amber-500 text-white dark:text-stone-950 flex items-center justify-center shadow-md shadow-amber-200 dark:shadow-amber-950/50 hover:bg-amber-800 dark:hover:bg-amber-400 active:scale-90 transition-transform disabled:opacity-50"
                                    :disabled="updatingItemIds.has(item.id)"
                                    title="إضافة سريعة"
                                    :aria-label="`إضافة ${item.name} إلى السلة`"
                                    @click="quickAdd(item)"
                                >
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"/>
                                    </svg>
                                </button>
                            </div>
                        </div>

                        <div v-if="hasFlavors(item) && expandedFlavorItemId === item.id" class="mt-2.5">
                            <FlavorDropdownPanel
                                :flavors="item.flavors!"
                                :unit-price="item.price"
                                :currency="restaurant.currency"
                                :model-value="getPendingFlavors(item.id)"
                                :loading="updatingItemIds.has(item.id)"
                                :hide-prices="hideItemPrices"
                                @update:model-value="updatePendingFlavors(item.id, $event)"
                                @submit="submitFlavorSelections(item, $event)"
                            />
                        </div>
                    </div>
                </article>
            </template>

            <!-- بطاقة النمط الأفقي (List Mode) -->
            <template v-else>
                <article
                    v-for="(item, idx) in visibleItems"
                    :key="'list-' + item.id"
                    class="group flex flex-col gap-3 rounded-2xl bg-white dark:bg-[#0a0f1d] p-3.5 shadow-2xs ring-1 ring-stone-100/90 dark:ring-slate-800/80 hover:shadow-md hover:dark:ring-amber-500/40 transition-all duration-200 cursor-pointer"
                    @click="openAddModal(item)"
                >
                    <div class="flex gap-4">
                    <!-- صورة الصنف -->
                    <div class="shrink-0 relative">
                        <div class="h-24 w-24 rounded-xl overflow-hidden shadow-2xs border border-stone-100 dark:border-slate-800 flex items-center justify-center bg-gradient-to-br from-amber-50 to-stone-100 dark:from-slate-900 dark:to-[#070709]">
                            <img
                                :src="item.image || defaultDishLogo"
                                :alt="item.name"
                            width="120"
                            height="90"
                            decoding="async"
                                loading="lazy"
                                :class="[
                                    (item.image && !item.image.includes('tedallal-golden-logo'))
                                        ? 'h-full w-full object-cover group-hover:scale-105 transition-transform duration-300'
                                        : 'h-full w-full object-contain p-2 bg-gradient-to-br from-amber-500/10 via-stone-900 to-[#070709] drop-shadow-[0_2px_8px_rgba(218,165,32,0.3)]'
                                ]"
                                @error="onDishImageError"
                            />
                        </div>

                        <!-- شارة الكمية في زاوية الصورة -->
                        <span
                            v-if="cartItemsByMenuItemId[item.id]"
                            class="absolute -top-1.5 -right-1.5 flex h-5 min-w-5 items-center justify-center rounded-full bg-amber-500 px-1 text-[0.6875rem] font-black text-stone-950 shadow-md ring-2 ring-white dark:ring-slate-900"
                        >
                            {{ cartItemsByMenuItemId[item.id].quantity }}
                        </span>
                    </div>

                    <!-- تفاصيل الصنف -->
                    <div class="flex-1 flex flex-col justify-between min-w-0">
                        <div>
                            <span
                                v-if="activeCategory === 'all' && item.category_name"
                                class="inline-block text-[0.625rem] font-bold text-amber-700 dark:text-amber-400/90 mb-0.5"
                            >
                                {{ item.category_name }}
                            </span>
                            <div class="flex items-center gap-2 flex-wrap">
                                <h3 class="font-bold text-gray-900 dark:text-white text-base leading-tight group-hover:text-amber-700 dark:group-hover:text-amber-400 transition-colors">
                                    {{ item.name }}
                                </h3>
                                <span
                                    v-if="getDishBadge(item, idx)"
                                    class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[0.625rem] shadow-2xs"
                                    :class="getDishBadge(item, idx)?.style"
                                >
                                    <span>{{ getDishBadge(item, idx)?.icon }}</span>
                                    <span>{{ getDishBadge(item, idx)?.label }}</span>
                                </span>
                            </div>
                            <p v-if="item.description" class="mt-1 text-xs text-stone-500 dark:text-slate-400 line-clamp-2 leading-relaxed">
                                {{ item.description }}
                            </p>
                            <span
                                v-if="hasFlavors(item)"
                                class="mt-1 inline-flex items-center gap-1 rounded-full bg-amber-50 dark:bg-amber-950/40 border border-amber-200/70 dark:border-amber-800/50 px-2 py-0.5 text-[10px] font-bold text-amber-800 dark:text-amber-300"
                            >
                                اختر النكهة ({{ item.flavors!.length }})
                            </span>
                        </div>

                        <div class="flex items-center justify-between mt-2 pt-1 border-t border-stone-50 dark:border-slate-800/60 gap-2">
                            <div v-if="!hideItemPrices" class="flex items-baseline gap-2 flex-wrap">
                                <p class="font-black text-amber-700 dark:text-amber-400 text-sm sm:text-base">
                                    {{ formatPrice(item.price) }}
                                </p>
                                <span
                                    v-if="getOfferInfo(item).hasOffer && item.compare_at_price"
                                    class="text-xs line-through text-stone-400 dark:text-slate-500 font-semibold"
                                >
                                    {{ formatPrice(item.compare_at_price) }}
                                </span>
                            </div>
                            <span v-else class="text-xs font-semibold text-stone-400 dark:text-slate-500">
                                متاح للطلب
                            </span>

                            <!-- أزرار الإضافة السريعة أو القائمة المنسدلة للنكهات -->
                            <div @click.stop>
                                <button
                                    v-if="hasFlavors(item)"
                                    type="button"
                                    class="inline-flex items-center gap-1.5 rounded-xl border border-amber-300/80 dark:border-amber-700/60 bg-amber-50 dark:bg-amber-950/40 px-3 py-1.5 text-xs font-bold text-amber-900 dark:text-amber-300 hover:bg-amber-100 dark:hover:bg-amber-900/50 transition cursor-pointer"
                                    @click="toggleFlavorDropdown(item.id)"
                                >
                                    <span class="truncate max-w-[140px]">
                                        {{ pendingFlavorSummary(item.id) }}
                                    </span>
                                    <span
                                        v-if="pendingFlavorCount(item.id) > 0"
                                        class="rounded-full bg-amber-600 text-white px-1.5 py-0.2 text-[10px] font-black font-mono"
                                    >
                                        {{ pendingFlavorCount(item.id) }}
                                    </span>
                                    <span>{{ expandedFlavorItemId === item.id ? '▴' : '▾' }}</span>
                                </button>
                                <div
                                    v-else-if="cartItemsByMenuItemId[item.id]"
                                    class="flex items-center gap-1.5 bg-amber-50 dark:bg-amber-950/40 border border-amber-200/90 dark:border-amber-700/60 rounded-full p-0.5 shadow-2xs"
                                >
                                    <button
                                        type="button"
                                        class="h-7 w-7 rounded-full bg-white dark:bg-slate-800 text-amber-800 dark:text-amber-300 font-bold flex items-center justify-center hover:bg-amber-100 dark:hover:bg-slate-700 active:scale-90 transition-all shadow-2xs disabled:opacity-50"
                                        :disabled="updatingItemIds.has(item.id)"
                                        title="تقليل"
                                        :aria-label="`تقليل كمية ${item.name}`"
                                        @click="quickDecrement(item)"
                                    >
                                        −
                                    </button>
                                    <span class="text-xs font-black text-amber-900 dark:text-amber-200 min-w-[16px] text-center">
                                        {{ cartItemsByMenuItemId[item.id].quantity }}
                                    </span>
                                    <button
                                        type="button"
                                        class="h-7 w-7 rounded-full bg-amber-700 dark:bg-amber-500 text-white dark:text-stone-950 font-bold flex items-center justify-center hover:bg-amber-800 dark:hover:bg-amber-400 active:scale-90 transition-all shadow-2xs disabled:opacity-50"
                                        :disabled="updatingItemIds.has(item.id)"
                                        title="زيادة"
                                        :aria-label="`زيادة كمية ${item.name}`"
                                        @click="quickIncrement(item)"
                                    >
                                        +
                                    </button>
                                </div>

                                <button
                                    v-else
                                    type="button"
                                    class="h-8 w-8 rounded-full bg-amber-700 dark:bg-amber-500 text-white dark:text-stone-950 flex items-center justify-center shadow-md shadow-amber-200 dark:shadow-amber-950/50 hover:bg-amber-800 dark:hover:bg-amber-400 active:scale-90 transition-transform disabled:opacity-50"
                                    :disabled="updatingItemIds.has(item.id)"
                                    title="إضافة سريعة للطلب"
                                    :aria-label="`إضافة ${item.name} إلى السلة`"
                                    @click="quickAdd(item)"
                                >
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"/>
                                    </svg>
                                </button>
                            </div>
                        </div>
                    </div>
                    </div>

                    <FlavorDropdownPanel
                        v-if="hasFlavors(item) && expandedFlavorItemId === item.id"
                        :flavors="item.flavors!"
                        :unit-price="item.price"
                        :currency="restaurant.currency"
                        :model-value="getPendingFlavors(item.id)"
                        :loading="updatingItemIds.has(item.id)"
                        :hide-prices="hideItemPrices"
                        @update:model-value="updatePendingFlavors(item.id, $event)"
                        @submit="submitFlavorSelections(item, $event)"
                    />
                </article>
            </template>

            <!-- حالة فارغة -->
            <div v-if="visibleItems.length === 0" class="col-span-full py-16 text-center text-stone-400 dark:text-slate-500">
                <svg class="w-16 h-16 mx-auto mb-3 text-stone-200 dark:text-slate-700" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9.172 16.172a4 4 0 015.656 0M9 10h.01M15 10h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
                <p class="font-medium">{{ activeCategory === 'all' ? 'لا توجد أصناف متاحة في المنيو حالياً' : 'لا توجد أصناف في هذا القسم حالياً' }}</p>
            </div>
        </div>

        <!-- تنبيه عائم سريع وأنيق عند الإضافة لا يحجب الأصناف -->
        <Transition name="toast-slide">
            <div
                v-if="toastInfo && toastInfo.show && !cartOpen && !checkoutOpen"
                class="fixed bottom-24 inset-x-0 mx-auto max-w-sm z-40 px-4 pointer-events-none"
            >
                <div class="flex items-center justify-between gap-3 bg-stone-900/95 text-white backdrop-blur-md px-4 py-3 rounded-2xl shadow-2xl border border-stone-700/60 pointer-events-auto">
                    <div class="flex items-center gap-2.5 min-w-0">
                        <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-emerald-500 text-white text-xs font-bold shadow-sm">
                            ✓
                        </span>
                        <p class="text-xs sm:text-sm font-medium truncate">
                            تمت إضافة <strong class="text-amber-400 font-bold">«{{ toastInfo.name }}»</strong> للسلة
                        </p>
                    </div>
                    <button
                        type="button"
                        class="text-xs font-bold text-amber-400 hover:text-amber-300 underline shrink-0 px-1 py-0.5"
                        @click="openCartDrawer"
                    >
                        عرض السلة
                    </button>
                </div>
            </div>
        </Transition>

        <!-- سلة عائمة عصرية وأنيقة تظهر بالأسفل دون حجب الشاشة -->
        <Transition name="cart-bar">
            <div
                v-if="cartCount > 0 && !cartOpen && !checkoutOpen"
                class="fixed inset-x-0 bottom-3 z-30 mx-auto max-w-2xl px-4 pb-[env(safe-area-inset-bottom,0px)]"
            >
                <button
                    type="button"
                    class="group relative flex w-full items-center justify-between rounded-2xl bg-gradient-to-r from-stone-900 via-stone-850 to-stone-900 px-4 py-3 text-white shadow-2xl shadow-stone-900/40 border border-stone-700/50 active:scale-[0.98] transition-all duration-300"
                    :class="{ 'ring-2 ring-amber-500/80 scale-[1.02] shadow-amber-500/20': isCartBumping }"
                    @click="openCartDrawer"
                >
                    <!-- الأيقونة والعدد المختار المنبثق منها -->
                    <div class="flex items-center gap-3">
                        <div class="relative flex h-11 w-11 items-center justify-center rounded-xl bg-amber-500/15 border border-amber-500/30 text-amber-400">
                            <!-- أيقونة حقيبة التسوق / السلة -->
                            <svg class="h-6 w-6 transition-transform group-hover:scale-110" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 11V7a4 4 0 00-8 0v4M5 9h14l1 12H4L5 9z" />
                            </svg>
                            <!-- شارة العدد المنبثقة من السلة -->
                            <span
                                :key="cartCount"
                                class="absolute -top-1.5 -right-1.5 flex h-5 min-w-5 items-center justify-center rounded-full bg-amber-500 px-1 text-[0.6875rem] font-black text-stone-950 shadow-md animate-bounce-short"
                            >
                                {{ cartCount }}
                            </span>
                        </div>
                        <div class="text-right">
                            <p class="font-bold text-sm sm:text-base leading-tight flex items-center gap-1.5">
                                <span>عرض السلة</span>
                                <span class="text-xs font-semibold text-stone-300">({{ formatArabicCount(cartCount, 'صنف', 'صنفان', 'أصناف', 'صنفاً', 'صنف واحد') }})</span>
                            </p>
                            <p class="text-[0.6875rem] text-amber-400/90 font-medium">اضغط للمراجعة وتأكيد الطلب</p>
                        </div>
                    </div>

                    <!-- السعر الإجمالي وسهم التوسيع -->
                    <div class="flex items-center gap-2 bg-white/10 px-3.5 py-2 rounded-xl border border-white/10">
                        <span v-if="!hideItemPrices" class="font-black text-sm sm:text-base text-amber-400">
                            {{ formatPrice(cartSubtotal) }}
                        </span>
                        <span v-else class="font-black text-xs sm:text-sm text-amber-400">
                            تأكيد
                        </span>
                        <svg class="h-4 w-4 text-stone-300 transition-transform group-hover:-translate-x-1" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M15 19l-7-7 7-7" />
                        </svg>
                    </div>
                </button>
            </div>
        </Transition>

        <AddItemModal
            :item="selectedItem"
            :currency="restaurant.currency"
            :loading="adding"
            :hide-prices="hideItemPrices"
            @close="selectedItem = null"
            @confirm="confirmAdd"
        />

        <CartDrawer
            ref="cartDrawerRef"
            v-model:open="cartOpen"
            :currency="restaurant.currency"
            :is-prepaid="isPrepaid || (restaurant as any).restaurant_type === 'prepaid'"
            :is-takeaway-point="isTakeawayPoint"
            :initial-promo-code="promoCode"
            :submitting="submitting"
            :hide-prices="hideItemPrices"
            @submit-order="handleDirectOrderSubmit"
            @updated="refreshCartSummary"
            @checkout="openCheckout"
        />

        <CheckoutModal
            v-model:customer-note="customerNote"
            v-model:service-type="serviceType"
            v-model:promo-code="promoCode"
            :open="checkoutOpen"
            :subtotal="cartSubtotal"
            :currency="restaurant.currency"
            :item-count="cartCount"
            :loading="submitting"
            :is-prepaid="isPrepaid"
            :is-takeaway-point="isTakeawayPoint"
            :hide-prices="hideItemPrices"
            @close="checkoutOpen = false"
            @confirm="submitOrder"
        />

        <AiWaiterModal
            v-if="restaurant.features?.ai_waiter"
            :restaurant-name="restaurant.name"
            :currency="restaurant.currency"
            :has-cart-bar="cartCount > 0 && !cartOpen && !checkoutOpen"
            :hide-prices="hideItemPrices"
            @item-added="refreshCartSummary"
        />

        <ServiceCallModal
            v-if="!isTakeawayPoint"
            :show="showServiceModal"
            :table="table"
            :currency="restaurant.currency"
            :active-orders-total="activeOrdersTotal"
            @close="showServiceModal = false"
            @call-sent="onServiceCallSent"
        />
    </CustomerLayout>
</template>

<style scoped>
.scrollbar-hide::-webkit-scrollbar { display: none; }
.scrollbar-hide { -ms-overflow-style: none; scrollbar-width: none; }

@keyframes bounce-short {
    0%, 100% {
        transform: translateY(0) scale(1);
    }
    50% {
        transform: translateY(-4px) scale(1.2);
    }
}
.animate-bounce-short {
    animation: bounce-short 0.35s cubic-bezier(0.34, 1.56, 0.64, 1);
}

.toast-slide-enter-active, .toast-slide-leave-active {
    transition: all 0.3s cubic-bezier(0.34, 1.56, 0.64, 1);
}
.toast-slide-enter-from, .toast-slide-leave-to {
    opacity: 0;
    transform: translateY(15px) scale(0.95);
}

.cart-bar-enter-active, .cart-bar-leave-active {
    transition: all 0.35s cubic-bezier(0.34, 1.56, 0.64, 1);
}
.cart-bar-enter-from, .cart-bar-leave-to {
    opacity: 0;
    transform: translateY(100%) scale(0.95);
}
</style>
