<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>فاتورة جلسة - {{ $restaurant->name }}</title>
    <style>
        *{box-sizing:border-box}body{margin:0;background:#f1f5f9;color:#111827;font:13px Arial,sans-serif}.receipt{width:80mm;max-width:100%;margin:18px auto;padding:6mm;background:#fff;box-shadow:0 2px 12px #0002}.center{text-align:center}.muted{color:#64748b}.line{border-top:1px dashed #94a3b8;margin:12px 0}.row{display:flex;justify-content:space-between;gap:12px;margin:7px 0}.item{padding:5px 0;border-bottom:1px dotted #cbd5e1}.item-name{font-weight:700}.item-meta{display:flex;justify-content:space-between;margin-top:3px}.total{font-size:16px;font-weight:800}.paid{color:#047857}.due{color:#b91c1c}.actions{width:80mm;max-width:100%;margin:0 auto 18px;display:flex;gap:8px}.actions button{flex:1;padding:10px;border:0;border-radius:8px;background:#111827;color:#fff;font-weight:700;cursor:pointer}.actions a{flex:1;text-align:center;padding:10px;border:1px solid #cbd5e1;border-radius:8px;color:#111827;text-decoration:none;font-weight:700}@media print{body{background:#fff}.receipt{margin:0 auto;box-shadow:none;padding:0}.actions{display:none}}
    </style>
</head>
<body>
    @php($money = fn ($value) => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.') ?: '0')
    @php($currency = \App\Support\MoneyCalculator::displayCurrency($restaurant->currency))
    <main class="receipt">
        <header class="center">
            <h2 style="margin:0 0 5px">{{ $restaurant->name }}</h2>
            <div class="muted">فاتورة الجلسة النهائية</div>
            <div style="margin-top:8px;font-weight:700">{{ $session->table->name }} · {{ $session->closed_at?->format('Y-m-d H:i') }}</div>
        </header>
        <div class="line"></div>
        @foreach($orders as $order)
            <div class="row" style="font-weight:700"><span>طلب #{{ $order->order_number }}</span><span>{{ $order->paid_at ? 'مدفوع' : 'مستحق' }}</span></div>
            @foreach($order->items as $item)
                <div class="item">
                    <div class="item-name">{{ $item->item_name_snapshot }}@if($item->selected_flavor) ({{ $item->selected_flavor }})@endif</div>
                    <div class="item-meta"><span>{{ $item->quantity }} × {{ $money($item->unit_price) }}</span><span>{{ $money($item->subtotal) }} {{ $currency }}</span></div>
                </div>
            @endforeach
        @endforeach
        @if((float) $session->session_fee_total > 0 || $session->billing_started_at)
            <div class="line"></div>
            @if((float) $session->seat_fee_amount > 0)
                <div class="row"><span>رسم الكراسي ({{ $session->occupied_seats }} × {{ $money($session->seat_fee_rate) }})</span><strong>{{ $money($session->seat_fee_amount) }} {{ $currency }}</strong></div>
            @endif
            @if((float) $session->hourly_fee_amount > 0 || (float) $session->hourly_fee_rate > 0)
                <div class="row"><span>تدفئة ومدة الجلوس ({{ (int) ($session->session_duration_minutes ?? 0) }} د)</span><strong>{{ $money($session->hourly_fee_amount) }} {{ $currency }}</strong></div>
            @endif
            @if((float) $session->session_fee_total > 0)
                <div class="row"><span>إجمالي رسوم الجلسة</span><strong>{{ $money($session->session_fee_total) }} {{ $currency }}</strong></div>
            @endif
        @endif
        <div class="line"></div>
        <div class="row"><span>الإجمالي</span><strong>{{ $money($grandTotal) }} {{ $currency }}</strong></div>
        <div class="row paid"><span>المدفوع</span><strong>{{ $money($amountPaid) }} {{ $currency }}</strong></div>
        <div class="row total {{ (float) $amountDue > 0 ? 'due' : 'paid' }}"><span>المتبقي</span><span>{{ $money($amountDue) }} {{ $currency }}</span></div>
        <div class="line"></div>
        <div class="center muted">شكراً لزيارتكم</div>
    </main>
    <div class="actions"><button type="button" onclick="window.print()">طباعة الفاتورة</button><a href="{{ route('admin.orders') }}">العودة للطلبات</a></div>
</body>
</html>
