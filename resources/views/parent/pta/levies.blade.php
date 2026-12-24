@extends('parent.layouts.app')
@section('title', __('PTA Levies'))
@section('heading', __('PTA Levy Status'))

@section('content')
@php $currency = (\App\Models\SchoolSetting::current()->money_name ?? 'FCFA'); @endphp

<div style="max-width:760px;">
    <div class="pp-card" style="padding:14px 18px; margin-bottom:18px; background:#f0fdfa; border:1px solid #ccfbf1;">
        <p style="font-size:0.82rem; color:#115e59; line-height:1.5;">
            {{ __('The PTA levy supports school development projects. Pay it at the school or to the PTA treasurer: it is recorded here and you are given a receipt. It is separate from the school fees, so do not send it as a fee payment.') }}
        </p>
    </div>

    @if(empty($levyStatus))
        <div class="pp-card" style="padding:44px; text-align:center;">
            <p style="font-size:0.88rem; color:#64748b;">{{ __('No PTA levy has been set for your children’s classes yet.') }}</p>
        </div>
    @else
        <div style="display:flex; flex-direction:column; gap:14px;">
            @foreach($levyStatus as $row)
                @php $pct = $row['levy']->amount > 0 ? round(($row['paid'] / $row['levy']->amount) * 100) : 0; @endphp
                <div class="pp-card" style="padding:20px;">
                    <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:12px;">
                        <div>
                            <div style="font-size:0.95rem; font-weight:700; color:#0f172a;">{{ $row['student']->first_name }} {{ $row['student']->last_name }}</div>
                            <div style="font-size:0.76rem; color:#64748b;">{{ $row['levy']->description ?: __('PTA Levy') }}@if($row['levy']->due_date) · {{ __('Due') }} {{ $row['levy']->due_date->format('d/m/Y') }}@endif</div>
                        </div>
                        <span style="font-size:0.7rem; font-weight:600; padding:3px 10px; border-radius:99px; background:{{ $row['balance'] <= 0 ? '#dcfce7' : '#fee2e2' }}; color:{{ $row['balance'] <= 0 ? '#16a34a' : '#dc2626' }};">
                            {{ $row['balance'] <= 0 ? __('Fully Paid') : __('Outstanding') }}
                        </span>
                    </div>
                    <div style="display:flex; justify-content:space-between; font-size:0.8rem; margin-bottom:6px;">
                        <span style="color:#64748b;">{{ __('Paid') }} {{ format_amount($row['paid']) }} / {{ format_amount($row['levy']->amount) }} {{ $currency }}</span>
                        <span style="color:{{ $row['balance'] > 0 ? '#dc2626' : '#16a34a' }}; font-weight:600;">{{ format_amount($row['balance']) }} {{ $currency }} {{ __('left') }}</span>
                    </div>
                    <div style="height:7px; background:#f1f5f9; border-radius:99px; overflow:hidden;">
                        <div style="height:100%; width:{{ min(100,$pct) }}%; background:{{ $pct >= 100 ? '#16a34a' : '#14b8a6' }}; border-radius:99px;"></div>
                    </div>
                    @foreach($row['payments'] as $payment)
                        <div style="display:flex; justify-content:space-between; font-size:0.76rem; color:#475569; margin-top:8px;">
                            <span>{{ format_date($payment->payment_date) }} · {{ __('Receipt') }} {{ $payment->receipt_ref }}</span>
                            <span>{{ format_amount($payment->amount_paid) }} {{ $currency }}</span>
                        </div>
                    @endforeach
                </div>
            @endforeach
        </div>
    @endif
</div>
@endsection
