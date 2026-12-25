@extends('parent.layouts.app')
@section('title', __('Report Cards'))
@section('heading', __('Report Cards'))

@section('content')
<div style="margin-bottom:18px; font-size:0.88rem; color:#64748b;">
    {{ __('Published results for') }} <span style="color:#0f172a; font-weight:700;">{{ $studentModel->first_name }} {{ $studentModel->last_name }}</span>
</div>

@if($results->isEmpty())
    <div class="pp-card" style="padding:44px; text-align:center;">
        <div style="width:54px; height:54px; border-radius:50%; background:#f1f5f9; display:inline-flex; align-items:center; justify-content:center; margin-bottom:14px;">
            <svg width="26" height="26" style="color:#94a3b8;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
        </div>
        <h3 style="font-size:1rem; font-weight:600; color:#334155;">{{ __('No report cards yet') }}</h3>
        <p style="font-size:0.84rem; color:#64748b; margin-top:6px;">{{ __('Report cards appear here once the school publishes them.') }}</p>
    </div>
@else
    @if($toPay > 0)
    <div class="pp-card" style="padding:18px 20px; margin-bottom:18px; border:1px solid #fde68a; background:#fffbeb;" data-until-paid>
        <p style="font-size:0.9rem; font-weight:700; color:#92400e;">{{ __('The results are ready') }}</p>
        <p style="font-size:0.84rem; color:#78350f; margin-top:4px;">{{ __('They open here once the fees that are due are paid: :amount.', ['amount' => format_currency($toPay)]) }}</p>
        <a href="{{ route('parent.fees.index', $studentModel->id) }}" style="display:inline-block; margin-top:8px; font-size:0.82rem; font-weight:600; color:#0f766e;">{{ __('See the fees') }} →</a>
    </div>
    @endif
    <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(280px,1fr)); gap:16px;">
        @foreach($results as $r)
            @php
                // No marks at all is not an average of 0.
                $avg = $r->term_average === null ? null : (float) $r->term_average;
                $avgColor = $avg === null ? '#64748b' : ($avg >= $r->passMark() ? '#16a34a' : '#dc2626');
                $nursery = \App\Services\NurseryAssessmentService::isNursery($r->enrollment->classSection?->form) && ! $r->isRecorded();
            @endphp
            @if($r->withheld)
            <div class="pp-card" style="padding:20px; border:1px solid #fde68a; background:#fffbeb;" data-withheld>
                <div style="font-size:0.95rem; font-weight:700; color:#0f172a;">{{ $r->term->name ?? '—' }}</div>
                <div style="font-size:0.76rem; color:#64748b; margin-top:2px;">{{ $r->enrollment->academicSession->name ?? '' }}</div>
                <p style="font-size:0.84rem; color:#92400e; font-weight:600; margin-top:12px;">{{ __('Withheld by the school') }}</p>
                <p style="font-size:0.78rem; color:#78350f; margin-top:4px;">{{ __('Please contact the school to see this report card.') }}</p>
            </div>
            @continue
            @endif
            @if($toPay > 0)
            <div class="pp-card" style="padding:20px;">
                <div style="font-size:0.95rem; font-weight:700; color:#0f172a;">{{ $r->term->name ?? '—' }}</div>
                <div style="font-size:0.76rem; color:#64748b; margin-top:2px;">{{ $r->enrollment->academicSession->name ?? '' }}</div>
                <p style="font-size:0.84rem; color:#92400e; font-weight:600; margin-top:12px;">{{ __('Ready, opens once the fees due are paid') }}</p>
            </div>
            @continue
            @endif
            <a href="{{ route('parent.report-cards.show', [$studentModel->id, $r->id]) }}" class="pp-card" style="display:block; padding:20px; transition:transform 0.15s, box-shadow 0.15s;"
               onmouseover="this.style.transform='translateY(-3px)'; this.style.boxShadow='0 8px 24px rgba(0,0,0,0.1)'"
               onmouseout="this.style.transform='none'; this.style.boxShadow='0 1px 3px rgba(0,0,0,0.07)'">
                <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:14px;">
                    <div>
                        <div style="font-size:0.95rem; font-weight:700; color:#0f172a;">{{ $r->term->name ?? '—' }}</div>
                        <div style="font-size:0.76rem; color:#64748b; margin-top:2px;">{{ $r->enrollment->academicSession->name ?? '' }}@if($r->isRecorded()) <span style="font-size:0.66rem; padding:1px 6px; border-radius:9999px; background:#e0e7ff; color:#4338ca; font-weight:600;">{{ __('Recorded') }}</span>@endif</div>
                        <div style="font-size:0.74rem; color:#94a3b8; margin-top:2px;">{{ $r->enrollment->classSection->name ?? $r->enrollment->classSection->form->name ?? '' }}</div>
                    </div>
                    @unless($nursery)
                    <div style="text-align:center;">
                        <div style="font-size:1.4rem; font-weight:800; color:{{ $avgColor }}; line-height:1;">{{ $avg === null ? '—' : number_format($avg, 2) }}</div>
                        <div style="font-size:0.62rem; color:#94a3b8; text-transform:uppercase; margin-top:2px;">{{ __('Average') }}</div>
                    </div>
                    @endunless
                </div>
                <div style="display:flex; gap:14px; padding-top:12px; border-top:1px solid #f1f5f9;">
                    @if($nursery)
                    <div>
                        <div style="font-size:0.68rem; color:#94a3b8; text-transform:uppercase;">{{ __('Report') }}</div>
                        <div style="font-size:0.86rem; font-weight:700; color:#1e293b;">{{ __('Competences') }}</div>
                    </div>
                    @else
                    <div>
                        <div style="font-size:0.68rem; color:#94a3b8; text-transform:uppercase;">{{ __('Rank') }}</div>
                        <div style="font-size:0.86rem; font-weight:700; color:#1e293b;">{{ $r->class_rank ?? '—' }}<span style="font-size:0.7rem; color:#94a3b8;">/{{ $r->total_students ?? '—' }}</span></div>
                    </div>
                    <div>
                        <div style="font-size:0.68rem; color:#94a3b8; text-transform:uppercase;">{{ __('Grade') }}</div>
                        <div style="font-size:0.86rem; font-weight:700; color:#1e293b;">{{ $r->overall_grade ?? '—' }}</div>
                    </div>
                    @endif
                    <div style="margin-left:auto; align-self:flex-end;">
                        <span style="font-size:0.74rem; color:#14b8a6; font-weight:600;">{{ __('Open') }} →</span>
                    </div>
                </div>
            </a>
        @endforeach
    </div>
@endif
@endsection
