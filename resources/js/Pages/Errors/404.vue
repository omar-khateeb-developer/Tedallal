<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ref, onMounted } from 'vue';
import { usePlatformWhatsapp } from '@/utils/platformWhatsapp';

const { whatsappUrl } = usePlatformWhatsapp();

const currentLang = ref<'ar' | 'en'>('ar');

const i18n = {
    ar: {
        title: '404 · الطاولة غير موجودة | تدلّل Tedallal',
        brand: 'تدلّل · Tedallal',
        badge: '✦ رمز الخطأ 404 · الطاولة غير موجودة ✦',
        headline: 'يبدو أنك وصلت إلى طاولة خارج الصالة!',
        desc: 'الصفحة أو الرابط الذي تبحث عنه قد تم نقله أو تغييره، أو ربما لم يُضف بعد إلى قائمة طعامنا الفاخرة. لا تقلق، ضيافة تدلّل بانتظارك في كل ركن.',
        btnHome: 'العودة للرئيسية',
        btnDemo: 'محاكي المنصة 60 ثانية',
        badgeNew: 'جديد',
        btnPartner: 'تدشين مطعمك مع تدلّل',
        btnBack: 'الرجوع خطوة للخلف',
        conciergeHead: 'كونسيرج تدلّل المباشر',
        conciergeSub: 'هل تبحث عن صالة معينة أو تواجه مشكلة؟ تواصل فوراً مع إدارة المنصة.',
        whatsappBtn: 'محادثة واتساب',
        footer: 'منظومة تدلّل السحابية © 2026 · الفخامة في كل تفصيل',
        langLabel: 'English',
    },
    en: {
        title: '404 · Table Not Found | Tedallal',
        brand: 'Tedallal · تدلّل',
        badge: '✦ ERROR 404 · UNRESERVED SPOT ✦',
        headline: 'Looks like you discovered an unreserved table!',
        desc: 'The page or link you are seeking has been moved, modified, or is yet to be added to our premier dining menu. Rest assured, Tedallal hospitality is always at your service.',
        btnHome: 'Return to Homepage',
        btnDemo: '60s Interactive Sandbox',
        badgeNew: 'NEW',
        btnPartner: 'Launch Your Restaurant',
        btnBack: 'Go Back One Step',
        conciergeHead: 'Tedallal Direct Concierge',
        conciergeSub: 'Looking for a specific hall or facing an issue? Reach out to management directly.',
        whatsappBtn: 'Chat on WhatsApp',
        footer: 'Tedallal Cloud Platform © 2026 · Luxury in Every Detail',
        langLabel: 'العربية',
    },
};

function toggleLanguage() {
    currentLang.value = currentLang.value === 'ar' ? 'en' : 'ar';
}

function goBack() {
    if (typeof window !== 'undefined' && window.history && window.history.length > 1) {
        window.history.back();
    } else {
        window.location.href = '/';
    }
}

const currentUrl = ref('');
onMounted(() => {
    if (typeof window !== 'undefined') {
        currentUrl.value = window.location.href;
    }
});
</script>

<template>
    <div
        :dir="currentLang === 'ar' ? 'rtl' : 'ltr'"
        class="min-h-screen bg-[#05040a] flex items-center justify-center p-4 sm:p-6 relative overflow-hidden font-['Tajawal','Inter',sans-serif] text-slate-100 select-none"
    >
        <Head :title="i18n[currentLang].title" />

        <!-- Ambient Atmospheric Orbs -->
        <div class="fixed inset-0 pointer-events-none z-0 overflow-hidden">
            <div
                class="absolute -top-32 -right-24 w-[520px] h-[520px] rounded-full blur-[100px] opacity-35 animate-pulse"
                style="background: radial-gradient(circle, #7c3aed 0%, transparent 70%); animation-duration: 8s;"
            ></div>
            <div
                class="absolute -bottom-36 -left-28 w-[480px] h-[480px] rounded-full blur-[100px] opacity-30 animate-pulse"
                style="background: radial-gradient(circle, #2563eb 0%, transparent 70%); animation-duration: 10s;"
            ></div>
            <div
                class="absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 w-[420px] h-[420px] rounded-full blur-[90px] opacity-15"
                style="background: radial-gradient(circle, #d4af37 0%, transparent 70%);"
            ></div>
            <div
                class="absolute inset-0 opacity-20"
                style="background-image: linear-gradient(rgba(255,255,255,0.03) 1px, transparent 1px), linear-gradient(90deg, rgba(255,255,255,0.03) 1px, transparent 1px); background-size: 44px 44px;"
            ></div>
        </div>

        <!-- Top Header Bar -->
        <header class="fixed top-5 left-6 right-6 z-50 flex items-center justify-between max-w-6xl mx-auto pointer-events-none">
            <Link
                href="/"
                class="pointer-events-auto inline-flex items-center gap-2 px-4 py-2 rounded-full bg-white/[0.04] border border-amber-500/25 backdrop-blur-md text-amber-300 font-bold text-sm hover:bg-white/[0.08] hover:border-amber-500/50 transition-all shadow-lg shadow-black/40"
            >
                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="m2 4 3 12h14l3-12-6 7-4-7-4 7-6-7zm3 16h14"/>
                </svg>
                <span>{{ i18n[currentLang].brand }}</span>
            </Link>

            <button
                @click="toggleLanguage"
                class="pointer-events-auto inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-full bg-white/[0.04] border border-white/15 backdrop-blur-md text-slate-200 text-xs font-semibold hover:bg-white/[0.1] hover:border-white/30 transition-all"
            >
                <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"/>
                    <path d="M12 2a14.5 14.5 0 0 0 0 20 14.5 14.5 0 0 0 0-20"/>
                    <path d="M2 12h20"/>
                </svg>
                <span>{{ i18n[currentLang].langLabel }}</span>
            </button>
        </header>

        <!-- Main Card -->
        <main
            class="relative z-10 max-w-[650px] w-full mx-auto rounded-[32px] p-6 sm:p-10 text-center backdrop-blur-2xl bg-gradient-to-br from-white/[0.06] to-white/[0.015] border border-white/10 shadow-[0_30px_80px_-20px_rgba(0,0,0,0.8),0_0_50px_-10px_rgba(124,58,237,0.2)]"
        >
            <!-- Royal Crown -->
            <div class="w-20 h-20 mx-auto mb-4 drop-shadow-[0_8px_18px_rgba(212,175,55,0.4)] transition-transform duration-500 hover:scale-105">
                <svg viewBox="0 0 1022 997" fill="none" xmlns="http://www.w3.org/2000/svg" class="w-full h-full">
                    <defs>
                        <linearGradient id="crown-gold-vue" x1="0%" y1="0%" x2="100%" y2="100%">
                            <stop offset="0%" stop-color="#FFF8DC" />
                            <stop offset="30%" stop-color="#E5C37A" />
                            <stop offset="70%" stop-color="#C59B50" />
                            <stop offset="100%" stop-color="#8F6920" />
                        </linearGradient>
                    </defs>
                    <path fill="url(#crown-gold-vue)" d="M 334.00,298.50 C 340.83,296.02 357.64,289.31 371.25,285.00 C 384.86,280.69 393.40,278.16 408.25,275.00 C 423.10,271.84 436.99,269.58 452.25,267.75 C 467.51,265.92 480.41,265.50 491.50,265.00 C 501.05,264.57 503.86,264.68 512.75,265.00 C 521.64,265.32 527.79,265.39 540.00,266.75 C 552.79,268.17 566.64,269.63 582.50,272.75 C 598.36,275.87 610.96,279.03 626.50,283.75 C 642.04,288.47 659.78,295.80 667.25,298.50 C 676.37,273.48 707.56,187.30 717.00,162.00 C 717.36,161.03 717.75,160.76 718.75,160.50 C 720.35,160.09 723.14,160.62 725.75,159.75 C 728.36,158.88 730.66,157.72 733.00,155.75 C 735.34,153.78 737.03,151.66 738.50,149.00 C 739.97,146.34 740.54,143.77 741.00,141.25 C 741.46,138.73 741.23,137.27 741.00,135.25 C 740.77,133.23 740.53,132.18 739.75,130.25 C 738.97,128.32 738.12,126.58 736.75,124.75 C 735.38,122.92 734.22,121.67 732.25,120.25 C 730.28,118.83 728.02,117.78 726.00,117.00 C 723.98,116.22 723.43,116.04 721.25,116.00 C 719.00,115.95 716.13,116.20 713.75,116.75 C 711.37,117.30 710.48,117.53 708.25,119.00 C 705.96,120.51 703.13,122.85 701.25,125.00 C 699.37,127.15 698.75,127.87 698.00,130.75 C 697.22,133.73 696.59,137.63 697.00,141.25 C 697.41,144.87 699.65,148.80 700.25,150.50 L 587.25,243.50 L 564.00,191.50 L 599.50,154.50 L 612.00,203.75 C 612.23,203.75 612.78,204.06 613.25,203.75 C 616.32,201.69 625.91,194.56 628.75,192.50 C 628.57,191.12 628.51,188.32 627.75,185.00 C 625.28,174.14 617.54,142.74 615.25,133.25 C 617.08,132.29 622.45,130.29 625.25,128.00 C 628.05,125.71 629.17,123.41 630.50,120.75 C 631.83,118.09 632.45,116.75 632.50,113.50 C 632.55,110.25 631.99,106.21 630.75,103.00 C 629.51,99.79 628.22,98.20 625.75,96.00 C 623.28,93.80 619.54,92.05 617.25,91.00 C 615.59,90.23 615.08,90.25 613.25,90.25 C 610.96,90.25 607.64,90.13 604.75,91.00 C 601.86,91.87 599.61,93.40 597.50,95.00 C 595.39,96.60 594.44,98.10 593.25,99.75 C 592.06,101.40 591.62,101.93 591.00,104.00 C 590.36,106.15 589.75,108.75 589.75,111.50 C 589.75,114.25 589.81,116.07 591.00,119.00 C 592.19,121.93 595.29,125.94 596.25,127.50 L 555.00,171.00 L 513.00,76.75 C 513.18,76.38 513.28,75.45 514.00,74.75 C 515.38,73.42 518.53,71.79 520.50,69.50 C 522.47,67.21 523.65,65.41 524.75,62.25 C 525.85,59.09 526.55,55.83 526.50,52.25 C 526.45,48.67 525.74,45.87 524.50,42.75 C 523.26,39.63 522.13,37.72 519.75,35.25 C 517.37,32.78 514.43,30.76 511.50,29.25 C 508.57,27.74 507.28,27.23 503.75,27.00 C 500.22,26.77 495.64,27.17 492.25,28.00 C 488.86,28.83 487.40,30.03 485.25,31.50 C 483.10,32.97 482.15,33.85 480.50,36.00 C 478.85,38.15 477.35,40.41 476.25,43.25 C 475.15,46.09 474.73,48.80 474.50,51.50 C 474.27,54.20 474.31,55.25 475.00,58.00 C 475.69,60.75 476.88,63.98 478.25,66.50 C 479.62,69.02 480.76,70.10 482.50,71.75 C 484.24,73.40 486.79,74.81 487.75,75.50 C 487.75,75.73 487.98,76.24 487.75,76.75 C 480.00,94.26 453.25,153.72 445.50,171.00 L 404.75,128.00 C 405.85,125.94 409.60,120.42 410.75,116.75 C 411.90,113.08 411.37,110.84 411.00,108.00 C 410.63,105.16 410.12,103.63 408.75,101.25 C 407.38,98.87 406.07,96.93 403.50,95.00 C 400.93,93.07 397.77,91.62 394.75,90.75 C 391.73,89.88 389.06,90.20 387.00,90.25 C 385.39,90.29 384.97,90.35 383.50,91.00 C 381.44,91.92 377.86,93.69 375.75,95.25 C 373.70,96.77 373.19,97.76 372.00,99.50 C 370.81,101.24 369.92,102.17 369.25,104.75 C 368.56,107.41 367.93,110.75 368.25,114.00 C 368.57,117.25 369.26,119.61 371.00,122.50 C 372.74,125.39 375.05,127.78 377.75,129.75 C 380.45,131.72 384.28,132.61 385.75,133.25 C 383.23,143.33 374.57,177.39 372.00,188.25 C 371.56,190.11 371.80,191.72 371.75,192.50 C 374.50,194.52 383.68,201.53 386.75,203.50 C 387.42,203.93 388.18,203.30 388.50,203.25 C 390.61,195.23 397.52,168.39 400.00,159.50 C 400.62,157.27 401.63,155.62 402.00,154.75 L 436.50,191.50 C 432.88,199.89 421.01,227.81 416.75,237.25 C 415.50,240.01 413.89,241.95 413.25,243.00 L 301.00,150.75 C 301.55,149.33 303.40,145.89 304.00,143.00 C 304.60,140.11 304.66,137.84 304.25,135.00 C 303.84,132.16 303.26,130.11 301.75,127.50 C 300.24,124.89 298.57,122.72 296.00,120.75 C 293.43,118.78 290.00,117.62 287.75,116.75 C 286.04,116.09 285.58,116.00 283.75,116.00 C 281.73,116.00 279.68,115.79 276.75,116.75 C 273.82,117.71 270.45,119.05 267.75,121.25 C 265.05,123.45 263.42,126.05 262.00,128.75 C 260.58,131.45 260.37,133.80 260.00,136.00 C 259.65,138.11 259.68,138.69 260.00,140.75 C 260.32,142.81 260.70,144.91 261.75,147.25 C 262.80,149.59 264.05,151.53 265.75,153.50 C 267.45,155.47 269.17,156.81 271.00,158.00 C 272.83,159.19 273.60,159.50 275.75,160.00 C 277.90,160.50 281.24,160.38 282.75,160.75 C 283.52,160.94 283.72,161.25 284.00,162.00 C 293.40,187.25 324.83,273.48 334.00,298.50 Z" />
                </svg>
            </div>

            <!-- 404 Large Number -->
            <div class="relative inline-flex items-center justify-center leading-none mb-2">
                <span
                    class="text-7xl sm:text-9xl font-black tracking-wider bg-gradient-to-br from-[#FFF8DC] via-[#E5C37A] to-[#8F6920] bg-clip-text text-transparent drop-shadow-[0_10px_30px_rgba(0,0,0,0.6)] font-serif"
                >
                    404
                </span>
            </div>

            <!-- Badge -->
            <div class="mb-4">
                <span
                    class="inline-flex items-center gap-2 px-4 py-1 rounded-full bg-amber-400/10 border border-amber-400/30 text-amber-300 text-xs sm:text-sm font-bold shadow-[0_0_20px_rgba(212,175,55,0.15)]"
                >
                    <span class="w-2 h-2 rounded-full bg-amber-400 animate-ping"></span>
                    {{ i18n[currentLang].badge }}
                </span>
            </div>

            <!-- Headline & Description -->
            <h1 class="text-2xl sm:text-3xl font-extrabold text-white mb-3">
                {{ i18n[currentLang].headline }}
            </h1>
            <p class="text-sm sm:text-base text-slate-400 max-w-lg mx-auto mb-8 leading-relaxed">
                {{ i18n[currentLang].desc }}
            </p>

            <!-- Actions Grid -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5 mb-6">
                <!-- Home -->
                <Link
                    href="/"
                    class="inline-flex items-center justify-center gap-2 px-5 py-3.5 rounded-2xl font-bold text-sm bg-gradient-to-r from-amber-400 to-amber-600 text-slate-950 shadow-[0_6px_20px_rgba(212,175,55,0.4)] hover:brightness-110 hover:-translate-y-0.5 transition-all"
                >
                    <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>
                        <polyline points="9 22 9 12 15 12 15 22"/>
                    </svg>
                    <span>{{ i18n[currentLang].btnHome }}</span>
                </Link>

                <!-- Demo -->
                <Link
                    href="/demo"
                    class="inline-flex items-center justify-center gap-2 px-5 py-3.5 rounded-2xl font-bold text-sm bg-indigo-500/15 border border-indigo-400/30 text-indigo-200 hover:bg-indigo-500/25 hover:border-indigo-400/60 hover:-translate-y-0.5 transition-all shadow-md shadow-indigo-900/20"
                >
                    <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                        <polygon points="5 3 19 12 5 21 5 3"/>
                    </svg>
                    <span>{{ i18n[currentLang].btnDemo }}</span>
                    <span class="text-[10px] px-1.5 py-0.5 rounded-full bg-red-500 text-white font-extrabold shadow-[0_0_8px_rgba(239,68,68,0.7)]">
                        {{ i18n[currentLang].badgeNew }}
                    </span>
                </Link>

                <!-- Partner -->
                <Link
                    href="/consultation"
                    class="inline-flex items-center justify-center gap-2 px-5 py-3.5 rounded-2xl font-bold text-sm bg-white/[0.04] border border-white/10 text-slate-300 hover:bg-white/[0.08] hover:border-white/20 hover:text-white hover:-translate-y-0.5 transition-all"
                >
                    <svg class="w-4 h-4 text-amber-300" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>
                    </svg>
                    <span>{{ i18n[currentLang].btnPartner }}</span>
                </Link>

                <!-- Back -->
                <button
                    @click="goBack"
                    class="inline-flex items-center justify-center gap-2 px-5 py-3.5 rounded-2xl font-bold text-sm bg-white/[0.04] border border-white/10 text-slate-300 hover:bg-white/[0.08] hover:border-white/20 hover:text-white hover:-translate-y-0.5 transition-all"
                >
                    <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="m15 18-6-6 6-6"/>
                    </svg>
                    <span>{{ i18n[currentLang].btnBack }}</span>
                </button>
            </div>

            <!-- WhatsApp Concierge Box -->
            <div class="flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3 p-3.5 sm:p-4 rounded-2xl bg-emerald-500/[0.08] border border-emerald-500/25 text-center sm:text-start hover:bg-emerald-500/[0.12] transition-colors">
                <div>
                    <h4 class="text-sm font-bold text-emerald-400 flex items-center justify-center sm:justify-start gap-1.5 mb-0.5">
                        <svg class="w-4 h-4" viewBox="0 0 24 24" fill="currentColor">
                            <path d="M12.04 2c-5.46 0-9.91 4.45-9.91 9.91 0 1.75.46 3.45 1.32 4.95L2.05 22l5.25-1.38c1.45.79 3.08 1.21 4.74 1.21 5.46 0 9.91-4.45 9.91-9.91 0-2.65-1.03-5.14-2.9-7.01A9.816 9.816 0 0 0 12.04 2z"/>
                        </svg>
                        <span>{{ i18n[currentLang].conciergeHead }}</span>
                    </h4>
                    <p class="text-xs text-slate-400 leading-snug">
                        {{ i18n[currentLang].conciergeSub }}
                    </p>
                </div>
                <a
                    :href="whatsappUrl('مرحباً إدارة تدلّل، كنت أتصفح الرابط التالي وظهرت لي صفحة 404:\n' + currentUrl)"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex items-center justify-center gap-1.5 px-4 py-2.5 sm:py-2 rounded-xl bg-emerald-500 text-emerald-950 font-extrabold text-xs whitespace-nowrap hover:bg-emerald-400 transition-transform hover:scale-105 shadow-md shadow-emerald-500/30"
                >
                    <span>{{ i18n[currentLang].whatsappBtn }}</span>
                    <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M5 12h14M12 5l7 7-7 7"/>
                    </svg>
                </a>
            </div>

            <!-- Footer Note -->
            <div class="mt-6 flex flex-col items-center gap-2">
                <p class="text-xs text-slate-500">
                    {{ i18n[currentLang].footer }}
                </p>
                <a
                    href="https://tedallal.tech"
                    target="_blank"
                    rel="noopener noreferrer"
                    dir="ltr"
                    class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-white/5 hover:bg-white/10 text-[10.5px] font-semibold text-slate-400 hover:text-amber-400 border border-white/10 transition-colors"
                >
                    <span class="text-amber-500">⚡</span>
                    <span>Powered by:</span>
                    <span class="font-bold underline decoration-amber-500/50">www.tedallal.tech</span>
                </a>
            </div>
        </main>
    </div>
</template>
