@extends('layouts.admin')

@section('title', __('Payment Plan Details'))
@section('breadcrumb', __('Fees > Payment Plans > Details'))

@section('content')
@php
    $fee     = $paymentPlan->studentFee;
    $student = $fee->enrollment->student ?? null;
    $enrollment = $fee->enrollment;
    $paid    = $paymentPlan->paid_amount;
    $remaining = $paymentPlan->remaining_amount;
    $progress = $paymentPlan->progress;

    $statusColors = [
        'active'    => ['bg' => '#ecfdf5', 'text' => '#065f46', 'dot' => '#10b981'],
        'completed' => ['bg' => '#eff6ff', 'text' => '#1e40af', 'dot' => '#3b82f6'],
        'cancelled' => ['bg' => '#fef2f2', 'text' => '#991b1b', 'dot' => '#ef4444'],
        ];
    $sc = $statusColors[$paymentPlan->status] ?? $statusColors['active'];
    // What the fee owes beyond the agreement: a price that went up since.
    $outside = $paymentPlan->status === 'active' ? round((float) $fee->balance - $remaining, 2) : 0;
    $progressColor = $progress >= 75 ? '#10b981' : ($progress >= 40 ? '#f59e0b' : '#ef4444');
@endphp

<div style="max-width: 1000px;">

    {{-- Header --}}
    <div style="display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between; margin-bottom: 24px;">
        <div>
            <h2 style="font-size: 1.25rem; font-weight: 700; color: #1e293b;">{{ __('Payment Plan Details') }}</h2>
            <p style="font-size: 0.825rem; color: #64748b; margin-top: 2px;">{{ $student->full_name ?? '—' }} — {{ $fee->feeCategory->name ?? '' }}</p>
        </div>
        <div style="display: flex; flex-wrap: wrap; gap: 8px;">
            @if($paymentPlan->status === 'active' && $student && auth()->user()->can('fee-collection.collect'))
                <a href="{{ route('admin.collect-fees.index', ['pupil' => $student->student_id]) }}"
                   style="padding: 9px 18px; background: #047857; color: #fff; border-radius: 8px; font-size: 0.85rem; font-weight: 600; text-decoration: none;">{{ __('Take a payment') }}</a>
            @endif
            <a href="{{ route('admin.payment-plans.index') }}"
               style="padding: 9px 18px; background: #f1f5f9; color: #475569; border-radius: 8px; font-size: 0.85rem; font-weight: 500; text-decoration: none;"
               onmouseover="this.style.background='#e2e8f0'" onmouseout="this.style.background='#f1f5f9'">
                {{ __('← Back to Plans') }}
            </a>
        </div>
    </div>

    @if(session('success'))
        <div style="background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; font-size: 0.875rem;">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div style="background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; font-size: 0.875rem;">{{ session('error') }}</div>
    @endif

    @if($outside > 0)
        <div style="background: #fffbeb; border: 1px solid #fde68a; color: #92400e; padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; font-size: 0.875rem;">
            {{ __('This fee also owes :amount that is not in this plan: it went up after the plan was made. It is owed now. To put it in the instalments, cancel this plan and make another.', ['amount' => format_amount($outside).' FCFA']) }}
        </div>
    @endif

    {{-- Summary Cards --}}
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 16px; margin-bottom: 24px;">
        <div style="background: #fff; border-radius: 12px; border: 1px solid #e2e8f0; padding: 16px; box-shadow: 0 1px 3px rgba(0,0,0,0.06);">
            <div style="font-size: 0.75rem; color: #64748b; text-transform: uppercase; letter-spacing: 0.05em;">{{ __('Total Amount') }}</div>
            <div style="font-size: 1.25rem; font-weight: 700; color: #1e293b; margin-top: 4px;">{{ format_amount($paymentPlan->total_amount) }} <span style="font-size: 0.7rem; font-weight: 400; color: #94a3b8;">XAF</span></div>
        </div>
        <div style="background: #fff; border-radius: 12px; border: 1px solid #e2e8f0; padding: 16px; box-shadow: 0 1px 3px rgba(0,0,0,0.06);">
            <div style="font-size: 0.75rem; color: #64748b; text-transform: uppercase; letter-spacing: 0.05em;">{{ __('Paid') }}</div>
            <div style="font-size: 1.25rem; font-weight: 700; color: #059669; margin-top: 4px;">{{ format_amount($paid) }} <span style="font-size: 0.7rem; font-weight: 400; color: #94a3b8;">XAF</span></div>
        </div>
        <div style="background: #fff; border-radius: 12px; border: 1px solid #e2e8f0; padding: 16px; box-shadow: 0 1px 3px rgba(0,0,0,0.06);">
            <div style="font-size: 0.75rem; color: #64748b; text-transform: uppercase; letter-spacing: 0.05em;">{{ __('Remaining') }}</div>
            <div style="font-size: 1.25rem; font-weight: 700; color: {{ $remaining > 0 ? '#dc2626' : '#059669' }}; margin-top: 4px;">{{ format_amount($remaining) }} <span style="font-size: 0.7rem; font-weight: 400; color: #94a3b8;">XAF</span></div>
        </div>
        <div style="background: #fff; border-radius: 12px; border: 1px solid #e2e8f0; padding: 16px; box-shadow: 0 1px 3px rgba(0,0,0,0.06);">
            <div style="font-size: 0.75rem; color: #64748b; text-transform: uppercase; letter-spacing: 0.05em;">{{ __('Status') }}</div>
            <div style="margin-top: 4px;">
                <span style="display: inline-flex; align-items: center; gap: 4px; padding: 3px 10px; border-radius: 9999px; font-size: 0.75rem; font-weight: 600; background: {{ $sc['bg'] }}; color: {{ $sc['text'] }};">
                    <span style="width: 6px; height: 6px; border-radius: 50%; background: {{ $sc['dot'] }};"></span>
                    {{ __(ucfirst($paymentPlan->status)) }}
                </span>
                @if($paymentPlan->overdue_amount > 0)
                    <div style="margin-top: 6px; font-size: 0.8rem; font-weight: 600; color: #b91c1c;">{{ __('Overdue') }}: {{ format_amount($paymentPlan->overdue_amount) }}</div>
                @endif
            </div>
        </div>
    </div>

    {{-- Progress Bar --}}
    <div style="background: #fff; border-radius: 12px; border: 1px solid #e2e8f0; padding: 16px 20px; margin-bottom: 24px; box-shadow: 0 1px 3px rgba(0,0,0,0.06);">
        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px;">
            <span style="font-size: 0.8rem; font-weight: 600; color: #475569;">{{ __('Progress') }}</span>
            <span style="font-size: 0.85rem; font-weight: 700; color: {{ $progressColor }};">{{ $progress }}%</span>
        </div>
        <div style="width: 100%; height: 10px; background: #e5e7eb; border-radius: 5px; overflow: hidden;">
            <div style="width: {{ $progress }}%; height: 100%; background: {{ $progressColor }}; border-radius: 5px; transition: width 0.3s;"></div>
        </div>
    </div>

    {{-- Plan Info --}}
    <div style="background: #fff; border-radius: 12px; border: 1px solid #e2e8f0; padding: 24px; margin-bottom: 24px; box-shadow: 0 1px 3px rgba(0,0,0,0.06);">
        <h3 style="font-size: 0.95rem; font-weight: 600; color: #334155; margin-bottom: 16px;">{{ __('Plan Information') }}</h3>
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 16px; font-size: 0.85rem;">
            <div>
                <span style="color: #64748b;">{{ __('Student') }}:</span>
                <span style="font-weight: 600; color: #1e293b; margin-left: 4px;">{{ $student->full_name ?? '—' }} ({{ $student->student_id ?? '' }})</span>
            </div>
            <div>
                <span style="color: #64748b;">{{ __('Fee Category') }}:</span>
                <span style="font-weight: 600; color: #1e293b; margin-left: 4px;">{{ $fee->feeCategory->name ?? '—' }}</span>
            </div>
            <div>
                <span style="color: #64748b;">{{ __('Session') }}:</span>
                <span style="font-weight: 600; color: #1e293b; margin-left: 4px;">{{ $enrollment->academicSession->name ?? '—' }}</span>
            </div>
            <div>
                <span style="color: #64748b;">{{ __('Class') }}:</span>
                <span style="font-weight: 600; color: #1e293b; margin-left: 4px;">{{ $enrollment->classSection->name ?? '—' }}</span>
            </div>
            <div>
                <span style="color: #64748b;">{{ __('Instalments') }}:</span>
                <span style="font-weight: 600; color: #1e293b; margin-left: 4px;">{{ $paymentPlan->number_of_installments }}</span>
            </div>
            <div>
                <span style="color: #64748b;">{{ __('Created By') }}:</span>
                <span style="font-weight: 600; color: #1e293b; margin-left: 4px;">{{ $paymentPlan->creator->full_name ?? '—' }}</span>
            </div>
            <div>
                <span style="color: #64748b;">{{ __('Created') }}:</span>
                <span style="font-weight: 600; color: #1e293b; margin-left: 4px;">{{ $paymentPlan->created_at->format('d M Y') }}</span>
            </div>
        </div>
        @if($paymentPlan->notes)
            <div style="margin-top: 12px; padding: 10px 14px; background: #f8fafc; border-radius: 8px; font-size: 0.85rem; color: #475569;">
                <strong>{{ __('Notes') }}:</strong> {{ $paymentPlan->notes }}
            </div>
        @endif
    </div>

    {{-- Installments Table --}}
    <div style="background: #fff; border-radius: 12px; border: 1px solid #e2e8f0; overflow: hidden; box-shadow: 0 1px 3px rgba(0,0,0,0.06);">
        <div style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0;">
            <h3 style="font-size: 0.95rem; font-weight: 600; color: #334155;">{{ __('Instalment Schedule') }}</h3>
        </div>
        <div style="overflow-x: auto;">
        <table style="width: 100%; border-collapse: collapse; font-size: 0.85rem;">
            <thead>
                <tr style="background: #f8fafc; border-bottom: 2px solid #e2e8f0;">
                    <th style="padding: 10px 14px; text-align: center; font-weight: 600; color: #475569;">#</th>
                    <th style="padding: 10px 14px; text-align: right; font-weight: 600; color: #475569;">{{ __('Amount') }}</th>
                    <th style="padding: 10px 14px; text-align: center; font-weight: 600; color: #475569;">{{ __('Due Date') }}</th>
                    <th style="padding: 10px 14px; text-align: right; font-weight: 600; color: #475569;">{{ __('Paid') }}</th>
                    <th style="padding: 10px 14px; text-align: center; font-weight: 600; color: #475569;">{{ __('Paid Date') }}</th>
                    <th style="padding: 10px 14px; text-align: center; font-weight: 600; color: #475569;">{{ __('Status') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($paymentPlan->installments as $inst)
                    @php
                        $instStatusColors = [
                            'pending' => ['bg' => '#fefce8', 'text' => '#854d0e'],
                            'paid'    => ['bg' => '#ecfdf5', 'text' => '#065f46'],
                            'partial' => ['bg' => '#fff7ed', 'text' => '#9a3412'],
                            'overdue' => ['bg' => '#fef2f2', 'text' => '#991b1b'],
                            'cancelled' => ['bg' => '#f1f5f9', 'text' => '#64748b'],
                        ];
                        $isc = $instStatusColors[$inst->state] ?? $instStatusColors['pending'];
                        $isOverdue = $paymentPlan->status === 'active' && $inst->state === 'overdue';
                    @endphp
                    <tr style="border-bottom: 1px solid #f1f5f9; {{ $isOverdue ? 'background: #fff5f5;' : '' }}"
                        onmouseover="this.style.background='{{ $isOverdue ? '#fef2f2' : '#fafbfc' }}'" onmouseout="this.style.background='{{ $isOverdue ? '#fff5f5' : 'transparent' }}'">
                        <td style="padding: 10px 14px; text-align: center; font-weight: 600; color: #475569;">{{ $inst->installment_number }}</td>
                        <td style="padding: 10px 14px; text-align: right; font-weight: 600; color: #1e293b;">{{ format_amount($inst->amount) }}</td>
                        <td style="padding: 10px 14px; text-align: center; color: {{ $isOverdue ? '#dc2626' : '#334155' }}; font-weight: {{ $isOverdue ? '600' : '400' }};">{{ $inst->due_date->format('d M Y') }}</td>
                        <td style="padding: 10px 14px; text-align: right; font-weight: 600; color: #059669;">{{ $inst->paid_amount > 0 ? format_amount($inst->paid_amount) : '—' }}</td>
                        <td style="padding: 10px 14px; text-align: center; color: #475569;">{{ $inst->paid_date ? $inst->paid_date->format('d M Y') : '—' }}</td>
                        <td style="padding: 10px 14px; text-align: center;">
                            <span style="display: inline-block; padding: 2px 10px; border-radius: 9999px; font-size: 0.75rem; font-weight: 600; background: {{ $isc['bg'] }}; color: {{ $isc['text'] }};">
                                {{ __(ucfirst($inst->state)) }}
                            </span>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        </div>
    </div>

    {{-- Cancel button --}}
    @if($paymentPlan->status === 'active' && auth()->user()->can('payment-plan.cancel'))
        <div style="margin-top: 20px;">
            <form method="POST" action="{{ route('admin.payment-plans.cancel', $paymentPlan) }}" data-ask="{{ __('Are you sure you want to cancel this payment plan?') }}">
                @csrf
                @method('PATCH')
                <button type="submit"
                        style="padding: 9px 20px; background: #fef2f2; color: #dc2626; border: 1px solid #fecaca; border-radius: 8px; font-size: 0.85rem; font-weight: 600; cursor: pointer;"
                        onmouseover="this.style.background='#fee2e2'" onmouseout="this.style.background='#fef2f2'">
                    {{ __('Cancel Payment Plan') }}
                </button>
            </form>
        </div>
    @endif
</div>
@endsection
