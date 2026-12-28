<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import axios from 'axios';
import { Head, usePage } from '@inertiajs/vue3';
import AdminNav from '@/Components/Admin/AdminNav.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { useToast } from '@/composables/useToast';

const { showToast, askConfirm } = useToast();

interface Category { id: number; name: string }
interface MenuItemRow { id: number; name: string; external_sku?: string | null; description: string; flavors?: string[] | null; price: string; compare_at_price?: string | null; discount_percent?: number | null; is_available: boolean; is_active: boolean; category_id: number; image: string | null }

const page = usePage<any>();
const isMiniCoffee = computed(() => page.props.auth?.restaurant?.type === 'mini_coffee');
const categories = ref<Category[]>([]);
const items = ref<MenuItemRow[]>([]);
const form = ref({ category_id: '', name: '', external_sku: '', description: '', flavorsText: '', price: '', compare_at_price: '', image: null as File | null });

function parseFlavors(raw: string): string[] {
    const seen = new Set<string>();
    const list: string[] = [];
    for (const part of raw.split(/[,،\n]+/)) {
        const clean = part.trim();
        if (clean && !seen.has(clean)) {
            seen.add(clean);
            list.push(clean);
        }
    }
    return list;
}
const toastMessage = ref('');
const selectedImage = ref<string | null>(null);
const creatingItem = ref(false);

async function load() {
    const [itemsRes, catsRes] = await Promise.all([
        axios.get('/api/admin/menu/items'),
        axios.get('/api/admin/menu/categories'),
    ]);
    items.value = itemsRes.data.data ?? [];
    categories.value = catsRes.data.data ?? [];
    if (categories.value.length && !form.value.category_id) {
        form.value.category_id = String(categories.value[0].id);
    }
}

async function createItem() {
    if (!form.value.category_id || !form.value.name || !form.value.price) return;
    
    creatingItem.value = true;
    try {
        const formData = new FormData();
        formData.append('category_id', form.value.category_id);
        formData.append('name', form.value.name);
        if (!isMiniCoffee.value && form.value.external_sku) {
            formData.append('external_sku', form.value.external_sku);
        }
        formData.append('description', form.value.description);
        const parsedFlavors = parseFlavors(form.value.flavorsText);
        if (parsedFlavors.length > 0) {
            formData.append('flavors', JSON.stringify(parsedFlavors));
        }
        formData.append('price', form.value.price);
        if (!isMiniCoffee.value && form.value.compare_at_price !== '') {
            formData.append('compare_at_price', form.value.compare_at_price);
        }
        if (form.value.image) {
            formData.append('image', form.value.image);
        }

        await axios.post('/api/admin/menu/items', formData, {
            headers: { 'Content-Type': 'multipart/form-data' }
        });
        
        form.value.name = '';
        form.value.external_sku = '';
        form.value.price = '';
        form.value.compare_at_price = '';
        form.value.description = '';
        form.value.flavorsText = '';
        form.value.image = null;
        const fileInput = document.getElementById('createImageInput') as HTMLInputElement;
        if (fileInput) fileInput.value = '';
        
        await load();
        toastMessage.value = 'تمت إضافة الصنف بنجاح';
        setTimeout(() => toastMessage.value = '', 3000);
    } catch (error: any) {
        showToast('تعذر الإضافة', error.response?.data?.message || 'تعذر إضافة الصنف، تحقق من القيم المدخلة.', 'error');
    } finally {
        creatingItem.value = false;
    }
}

async function updateItem(item: MenuItemRow, field: string, value: unknown) {
    try {
        if (value instanceof File) {
            const formData = new FormData();
            formData.append('_method', 'PATCH');
            formData.append(field, value);
            await axios.post(`/api/admin/menu/items/${item.id}`, formData, {
                headers: { 'Content-Type': 'multipart/form-data' }
            });
        } else {
            await axios.patch(`/api/admin/menu/items/${item.id}`, { [field]: value });
        }
        await load();
        toastMessage.value = 'تم حفظ التعديل بنجاح';
        setTimeout(() => toastMessage.value = '', 3000);
    } catch (error: any) {
        showToast('تعذر الحفظ', error.response?.data?.message || 'حدث خطأ أثناء حفظ التعديلات.', 'error');
    }
}

async function deleteItem(item: MenuItemRow) {
    const confirmed = await askConfirm({
        title: 'حذف الصنف',
        message: `هل أنت متأكد من حذف صنف "${item.name}"؟`,
        confirmText: 'حذف',
        danger: true,
    });
    if (!confirmed) return;
    await axios.delete(`/api/admin/menu/items/${item.id}`);
    showToast('تم الحذف', `تم حذف صنف "${item.name}" بنجاح.`, 'success');
    await load();
}

onMounted(load);
</script>

<template>
    <Head title="أصناف القائمة" />
    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold text-gray-800 dark:text-white">أصناف القائمة</h2>
        </template>
        <div class="mx-auto max-w-4xl p-6" dir="rtl">
            <AdminNav />
            <div class="mb-4 space-y-2">
                <div class="grid gap-2 sm:grid-cols-12">
                    <select v-model="form.category_id" :class="isMiniCoffee ? 'sm:col-span-3' : 'sm:col-span-2'" class="rounded-xl border-stone-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-stone-900 dark:text-white text-sm focus:border-amber-500 focus:ring-amber-500">
                        <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
                    </select>
                    <input v-model="form.name" :class="isMiniCoffee ? 'sm:col-span-6' : 'sm:col-span-3'" class="rounded-xl border-stone-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-stone-900 dark:text-white text-base sm:text-sm focus:border-amber-500 focus:ring-amber-500" placeholder="اسم الصنف" />
                    <input v-if="!isMiniCoffee" v-model="form.external_sku" class="sm:col-span-2 rounded-xl border-stone-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-stone-900 dark:text-white text-xs font-mono focus:border-amber-500 focus:ring-amber-500" placeholder="رمز SKU (محاسبة)" dir="ltr" title="رمز المادة في برنامج المحاسبة (الأمين / البيان) لخصم المخزون" />
                    <input v-model="form.price" :class="isMiniCoffee ? 'sm:col-span-3' : 'sm:col-span-2'" class="rounded-xl border-stone-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-stone-900 dark:text-white text-base sm:text-sm focus:border-amber-500 focus:ring-amber-500" placeholder="السعر الفعلي" dir="ltr" />
                    <input v-if="!isMiniCoffee" v-model="form.compare_at_price" class="sm:col-span-3 rounded-xl border-stone-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-stone-900 dark:text-white text-sm focus:border-amber-500 focus:ring-amber-500" placeholder="قبل الخصم (مشطوب اختياري)" dir="ltr" title="اتركه فارغاً إذا لم يكن عليه عرض — يجب أن يكون أكبر من السعر الفعلي" />
                </div>
                <div class="flex flex-col sm:flex-row gap-2 items-stretch sm:items-center">
                    <textarea v-model="form.description" class="flex-1 rounded-xl border-stone-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-stone-900 dark:text-white text-base sm:text-sm focus:border-amber-500 focus:ring-amber-500" rows="1" placeholder="مواصفات الصنف ومكوناته (اختياري)"></textarea>
                    <input v-model="form.flavorsText" class="flex-1 rounded-xl border-stone-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-stone-900 dark:text-white text-base sm:text-sm focus:border-amber-500 focus:ring-amber-500" placeholder="نكهات الصنف (اختياري، افصل بفاصلة: برتقال، مانجو)" />
                    <input type="file" id="createImageInput" accept="image/*" class="sm:w-56 rounded-xl border border-stone-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-stone-700 dark:text-stone-300 text-xs file:mr-2 file:py-1.5 file:px-3 file:rounded-full file:border-0 file:text-xs file:font-semibold file:bg-amber-50 dark:file:bg-amber-950/60 file:text-amber-700 dark:file:text-amber-400 hover:file:bg-amber-100" @change="e => form.image = (e.target as HTMLInputElement).files?.[0] ?? null" />
                    <button class="sm:w-28 py-2 rounded-xl bg-amber-600 dark:bg-amber-500 text-white dark:text-slate-950 font-bold flex items-center justify-center transition-all disabled:opacity-50 hover:bg-amber-700 dark:hover:bg-amber-400" :disabled="creatingItem" @click="createItem">
                        <span v-if="creatingItem" class="inline-block h-4 w-4 border-2 border-white dark:border-slate-950 border-t-transparent rounded-full animate-spin ml-2"></span>
                        إضافة
                    </button>
                </div>
            </div>
            <ul class="space-y-2">
                <li
                    v-for="(item, index) in items"
                    :key="item.id"
                    class="rounded-xl bg-white dark:bg-[#0a0f1d] p-4 shadow-xs border border-stone-100 dark:border-slate-800 animate-stagger transition-colors"
                    :style="`animation-delay: ${index * 50}ms`"
                >
                    <div class="flex flex-col gap-2">
                        <div class="flex flex-wrap items-center gap-3">
                            <img 
                                v-if="item.image"
                                :src="item.image" 
                                class="h-12 w-12 object-cover rounded-lg border border-stone-200 dark:border-slate-700 cursor-pointer hover:opacity-80 transition" 
                                alt="صورة الصنف" 
                                @click="selectedImage = item.image"
                                @error="e => { const target = e.target as HTMLImageElement; if (target && !target.dataset.fallbackApplied) { target.dataset.fallbackApplied = 'true'; target.src = '/images/tedallal-golden-logo-pure.png'; } }"
                            />
                            <div v-else class="h-12 w-12 rounded-lg border border-stone-200 dark:border-slate-700 bg-stone-50 dark:bg-slate-800 flex items-center justify-center text-xs text-stone-400 dark:text-slate-500">بدون</div>

                            <input
                                :value="item.name"
                                class="min-w-[120px] flex-1 rounded-lg border-stone-200 dark:border-slate-700 bg-stone-50 dark:bg-slate-900 text-stone-900 dark:text-white text-sm px-3 py-1.5 focus:border-amber-500 focus:ring-amber-500"
                                @change="updateItem(item, 'name', ($event.target as HTMLInputElement).value)"
                            />
                            <input
                                v-if="!isMiniCoffee"
                                :value="item.external_sku ?? ''"
                                class="w-24 rounded-lg border-stone-200 dark:border-slate-700 bg-stone-50 dark:bg-slate-900 text-stone-900 dark:text-white text-xs px-2.5 py-1.5 focus:border-amber-500 focus:ring-amber-500 font-mono text-center"
                                dir="ltr"
                                placeholder="رمز SKU"
                                title="رمز المادة في برنامج المحاسبة (الأمين / البيان) لخصم المخزون"
                                @change="updateItem(item, 'external_sku', ($event.target as HTMLInputElement).value)"
                            />
                            <input
                                :value="item.price"
                                class="w-24 rounded-lg border-stone-200 dark:border-slate-700 bg-stone-50 dark:bg-slate-900 text-stone-900 dark:text-white text-sm px-3 py-1.5 focus:border-amber-500 focus:ring-amber-500"
                                dir="ltr"
                                title="السعر الفعلي"
                                @change="updateItem(item, 'price', ($event.target as HTMLInputElement).value)"
                            />
                            <div v-if="!isMiniCoffee" class="flex items-center gap-1.5">
                                <input
                                    :value="item.compare_at_price ?? ''"
                                    class="w-28 rounded-lg border-stone-200 dark:border-slate-700 bg-stone-50 dark:bg-slate-900 text-stone-900 dark:text-white text-xs px-2.5 py-1.5 focus:border-amber-500 focus:ring-amber-500"
                                    dir="ltr"
                                    placeholder="قبل الخصم"
                                    title="السعر قبل الخصم (مشطوب) — اتركه فارغاً لإلغاء العرض"
                                    @change="updateItem(item, 'compare_at_price', ($event.target as HTMLInputElement).value.trim() || null)"
                                />
                                <span
                                    v-if="item.discount_percent"
                                    class="rounded-full bg-rose-100 dark:bg-rose-950/60 text-rose-700 dark:text-rose-300 border border-rose-200 dark:border-rose-800/50 px-2 py-0.5 text-[11px] font-black whitespace-nowrap"
                                >
                                    🔥 -{{ item.discount_percent }}%
                                </span>
                            </div>
                            <input 
                                type="file" 
                                accept="image/*"
                                class="w-48 text-xs file:mr-2 file:py-1 file:px-2 file:rounded-full file:border-0 file:text-xs file:bg-stone-100 dark:file:bg-slate-800 file:text-stone-700 dark:file:text-stone-300 hover:file:bg-stone-200"
                                @change="e => { const f = (e.target as HTMLInputElement).files?.[0]; if(f) updateItem(item, 'image', f); }"
                            />
                            <button
                                class="rounded-lg px-2.5 py-1 text-xs font-semibold transition-colors"
                                :class="item.is_available ? 'bg-green-100 dark:bg-emerald-950/60 text-green-800 dark:text-emerald-300 border border-green-200/50 dark:border-emerald-800/40' : 'bg-red-100 dark:bg-red-950/60 text-red-700 dark:text-red-300 border border-red-200/50 dark:border-red-800/40'"
                                @click="updateItem(item, 'is_available', !item.is_available)"
                            >
                                {{ item.is_available ? 'متاح' : 'غير متاح' }}
                            </button>
                            <button
                                class="rounded-lg px-2.5 py-1 text-xs font-semibold transition-colors"
                                :class="item.is_active ? 'bg-blue-100 dark:bg-blue-950/60 text-blue-800 dark:text-blue-300 border border-blue-200/50 dark:border-blue-800/40' : 'bg-stone-100 dark:bg-slate-800 text-stone-500 dark:text-stone-400'"
                                @click="updateItem(item, 'is_active', !item.is_active)"
                            >
                                {{ item.is_active ? 'ظاهر' : 'مخفي' }}
                            </button>
                            <button class="rounded-lg bg-red-100 dark:bg-red-950/60 px-2.5 py-1 text-xs font-semibold text-red-700 dark:text-red-300 hover:bg-red-200 dark:hover:bg-red-900/50 transition-colors" @click="deleteItem(item)">
                                حذف
                            </button>
                        </div>
                        <div class="pl-[60px] space-y-2">
                            <textarea
                                :value="item.description"
                                class="w-full rounded-lg border-stone-200 dark:border-slate-700 bg-stone-50 dark:bg-slate-900 text-stone-900 dark:text-white text-base sm:text-sm focus:border-amber-500 focus:ring-amber-500"
                                rows="2"
                                placeholder="مواصفات الصنف ومكوناته (اختياري)"
                                @change="updateItem(item, 'description', ($event.target as HTMLTextAreaElement).value)"
                            ></textarea>
                            <div>
                                <input
                                    :value="(item.flavors ?? []).join('، ')"
                                    class="w-full rounded-lg border-stone-200 dark:border-slate-700 bg-stone-50 dark:bg-slate-900 text-stone-900 dark:text-white text-base sm:text-xs px-3 py-1.5 focus:border-amber-500 focus:ring-amber-500"
                                    placeholder="النكهات المتاحة (اختياري، افصل بفاصلة: جزر وبرتقال، برتقال، أناناس، مانجو)"
                                    @change="updateItem(item, 'flavors', parseFlavors(($event.target as HTMLInputElement).value))"
                                />
                                <div v-if="item.flavors && item.flavors.length > 0" class="mt-1.5 flex flex-wrap gap-1">
                                    <span
                                        v-for="flavor in item.flavors"
                                        :key="flavor"
                                        class="inline-flex items-center rounded-full bg-amber-50 dark:bg-amber-950/40 border border-amber-200/70 dark:border-amber-800/50 px-2 py-0.5 text-[11px] font-bold text-amber-800 dark:text-amber-300"
                                    >
                                        {{ flavor }}
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>
                </li>
            </ul>
        </div>

        <!-- Toast Notification -->
        <transition enter-active-class="transition ease-out duration-300" enter-from-class="transform opacity-0 translate-y-2" enter-to-class="transform opacity-100 translate-y-0" leave-active-class="transition ease-in duration-200" leave-from-class="transform opacity-100 translate-y-0" leave-to-class="transform opacity-0 translate-y-2">
            <div v-if="toastMessage" class="fixed bottom-4 right-4 bg-green-600 text-white px-4 py-2 rounded-lg shadow-lg z-50">
                {{ toastMessage }}
            </div>
        </transition>

        <!-- Image Preview Modal -->
        <div v-if="selectedImage" class="fixed inset-0 z-[100] flex items-center justify-center bg-black/80 p-4" @click="selectedImage = null">
            <img :src="selectedImage" class="max-h-full max-w-full rounded-xl object-contain shadow-2xl" @click.stop />
            <button class="absolute top-4 right-4 text-white hover:text-gray-300" @click="selectedImage = null">
                <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
            </button>
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.animate-stagger {
    animation: fadeSlideUp 0.5s cubic-bezier(0.4, 0, 0.2, 1) forwards;
    opacity: 0;
    transform: translateY(20px);
}
@keyframes fadeSlideUp {
    to {
        opacity: 1;
        transform: translateY(0);
    }
}
</style>
