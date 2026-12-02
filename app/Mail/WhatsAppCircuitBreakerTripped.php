<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Restaurant;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class WhatsAppCircuitBreakerTripped extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Restaurant $restaurant,
        public readonly string $reason,
        public readonly int $pauseMinutes = 15,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "تنبيه حماية الواتساب — إيقاف مؤقت للإرسال في {$this->restaurant->name}",
        );
    }

    public function content(): Content
    {
        $dashboardUrl = rtrim((string) config('app.url', 'https://tedallal.tech'), '/') . '/admin/customers';

        return new Content(
            htmlString: <<<HTML
            <div dir="rtl" style="font-family: Tahoma, Arial, sans-serif; background:#f8fafc; padding:24px; color:#0f172a;">
                <div style="max-width:560px; margin:0 auto; background:#ffffff; border-radius:16px; padding:24px; border:1px solid #e2e8f0;">
                    <h2 style="margin:0 0 12px; color:#b91c1c;">تم تفعيل قاطع الحماية الآلي لبوابة الواتساب</h2>
                    <p style="line-height:1.7;">مرحباً،</p>
                    <p style="line-height:1.7;">
                        رصد النظام <strong>3 إخفاقات متتالية</strong> أثناء محاولة الإرسال من جلسة واتساب مطعم <strong>{$this->restaurant->name}</strong>.
                        لحماية رقمكم من الحظر أو التقييد، أوقف قاطع الحماية الإرسال تلقائياً لمدة <strong>{$this->pauseMinutes} دقيقة</strong>.
                    </p>
                    <div style="background:#fef2f2; border:1px solid #fecaca; border-radius:10px; padding:12px 14px; margin:16px 0; font-size:13px; color:#991b1b;">
                        <strong>سبب التعثر الأخير:</strong> {$this->reason}
                    </div>
                    <p style="line-height:1.7;">يرجى التحقق من اتصال الهاتف أو إعادة مسح رمز الربط (QR) من لوحة التحكم:</p>
                    <p style="margin-top:18px;">
                        <a href="{$dashboardUrl}" style="display:inline-block; background:#0f172a; color:#ffffff; text-decoration:none; padding:10px 18px; border-radius:10px; font-weight:bold;">فتح لوحة التحكم</a>
                    </p>
                </div>
            </div>
            HTML
        );
    }
}
