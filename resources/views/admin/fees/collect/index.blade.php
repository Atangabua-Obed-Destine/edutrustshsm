@extends('layouts.admin')

@section('title', __('Collect Fees'))
@section('breadcrumb', __('Fees > Collect Fees'))

@section('content')
<div style="max-width: 1300px;">

    {{-- Header --}}
    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 24px;">
        <div>
            <h2 style="font-size: 1.25rem; font-weight: 700; color: #1e293b;">{{ __('Collect Fees') }}</h2>
            <p style="font-size: 0.825rem; color: #64748b; margin-top: 2px;">{{ __('Find the pupil, see what the family owes, take the payment and print the receipt.') }}</p>
        </div>
    </div>

    @include('partials.books-not-ready')

    {{-- Filters Card --}}
    <div style="background: #ffffff; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); border: 1px solid #e2e8f0; padding: 24px; margin-bottom: 24px;">
        <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 20px;">
            <div style="width: 28px; height: 28px; background: #1e293b; color: #fff; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 0.8rem; font-weight: 700;">
                <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z"/></svg>
            </div>
            <h3 style="font-size: 1rem; font-weight: 600; color: #334155;">{{ __('Find a pupil, or a class') }}</h3>
        </div>

        {{-- One pupil, whichever class: what the family says at the counter. --}}
        <form method="GET" id="pupilForm" style="display: flex; flex-wrap: wrap; gap: 12px; align-items: end; padding-bottom: 20px; margin-bottom: 20px; border-bottom: 1px solid #e2e8f0;">
            <div style="flex: 1 1 260px;">
                <label for="pupilSearch" style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">{{ __('Pupil: name, matricule or phone of the parent') }}</label>
                <input type="search" id="pupilSearch" name="pupil" value="{{ $words }}" required @if(! $loaded) autofocus @endif
                       style="width: 100%; padding: 9px 14px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.85rem; box-sizing: border-box;">
            </div>
            <button type="submit" style="padding: 9px 24px; background: #1e293b; color: #fff; border: none; border-radius: 8px; font-size: 0.85rem; font-weight: 600; cursor: pointer;">{{ __('Find') }}</button>
            <p style="flex-basis: 100%; margin: 0; font-size: 0.75rem; color: #64748b;">{{ __('Shows everything the pupil owes, earlier years included, and their brothers and sisters. Or choose a class below.') }}</p>
        </form>

        <form method="GET" id="filterForm">
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(min(180px, 100%), 1fr)); gap: 16px; margin-bottom: 16px;">
                {{-- Session --}}
                <div>
                    <label style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">{{ __('Academic Session') }}</label>
                    <select name="session_id" id="sessionSelect"
                            style="width: 100%; padding: 9px 14px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.85rem; outline: none; appearance: auto; -webkit-appearance: menulist; background: #fff;">
                        @foreach($sessions as $s)
                            <option value="{{ $s->id }}" {{ $sessionId == $s->id ? 'selected' : '' }}>{{ $s->name }} {{ $s->is_current ? __('(Current)') : '' }}</option>
                        @endforeach
                    </select>
                </div>

                {{-- Form --}}
                <div>
                    <label style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">{{ __('Class') }}</label>
                    <select name="form_id" id="formSelect"
                            style="width: 100%; padding: 9px 14px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.85rem; outline: none; appearance: auto; -webkit-appearance: menulist; background: #fff;">
                        <option value="">-- {{ __('All Classes') }} --</option>
                        @foreach($forms as $form)
                            <option value="{{ $form->id }}" {{ $formId == $form->id ? 'selected' : '' }}>{{ $form->name }}</option>
                        @endforeach
                    </select>
                </div>

                {{-- Stream --}}
                @if(\App\Support\LevelContext::usesStreams())
                <div>
                    <label style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">{{ __('Stream') }}</label>
                    <select name="stream_id" id="streamSelect"
                            style="width: 100%; padding: 9px 14px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.85rem; outline: none; appearance: auto; -webkit-appearance: menulist; background: #fff;">
                        <option value="">-- {{ __('All Streams') }} --</option>
                        @foreach($streams as $stream)
                            <option value="{{ $stream->id }}" {{ $streamId == $stream->id ? 'selected' : '' }}>{{ $stream->name }}</option>
                        @endforeach
                    </select>
                </div>
                @endif
            </div>

            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(min(180px, 100%), 1fr)); gap: 16px; align-items: end;">
                {{-- Class Section --}}
                <div>
                    <label style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">{{ __('Class Section') }}</label>
                    <select name="section_id" id="sectionSelect"
                            style="width: 100%; padding: 9px 14px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.85rem; outline: none; appearance: auto; -webkit-appearance: menulist; background: #fff;">
                        <option value="">-- {{ __('All Sections') }} --</option>
                        @foreach($sections as $sec)
                            <option value="{{ $sec->id }}" {{ $sectionId == $sec->id ? 'selected' : '' }}>{{ $sec->name }}</option>
                        @endforeach
                    </select>
                </div>

                {{-- Fee Category --}}
                <div>
                    <label style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">{{ __('Fee Category') }}</label>
                    <select name="category_id" id="categorySelect"
                            style="width: 100%; padding: 9px 14px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.85rem; outline: none; appearance: auto; -webkit-appearance: menulist; background: #fff;">
                        <option value="">-- {{ __('All Categories') }} --</option>
                        @foreach($categories as $cat)
                            <option value="{{ $cat->id }}" {{ $categoryId == $cat->id ? 'selected' : '' }}>{{ $cat->name }}</option>
                        @endforeach
                    </select>
                </div>

                {{-- Payment Status --}}
                <div>
                    <label style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">{{ __('Payment Status') }}</label>
                    <select name="status" id="statusSelect"
                            style="width: 100%; padding: 9px 14px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.85rem; outline: none; appearance: auto; -webkit-appearance: menulist; background: #fff;">
                        <option value="">-- {{ __('All Statuses') }} --</option>
                        <option value="unpaid" {{ $status === 'unpaid' ? 'selected' : '' }}>{{ __('Unpaid') }}</option>
                        <option value="partial" {{ $status === 'partial' ? 'selected' : '' }}>{{ __('Partial') }}</option>
                        <option value="paid" {{ $status === 'paid' ? 'selected' : '' }}>{{ __('Fully Paid') }}</option>
                        <option value="overpaid" {{ $status === 'overpaid' ? 'selected' : '' }}>{{ __('Overpaid') }}</option>
                        <option value="waived" {{ $status === 'waived' ? 'selected' : '' }}>{{ __('Waived') }}</option>
                    </select>
                </div>

                {{-- Load Button --}}
                <div>
                    <button type="submit"
                            style="display: inline-flex; align-items: center; gap: 8px; padding: 9px 24px; background: #0ea5e9; color: #fff; border: none; border-radius: 8px; font-size: 0.85rem; font-weight: 600; cursor: pointer; white-space: nowrap; transition: all .15s;"
                            onmouseover="this.style.backgroundColor='#0284c7'" onmouseout="this.style.backgroundColor='#0ea5e9'">
                        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                        {{ __('Load') }}
                    </button>
                </div>
            </div>
        </form>
    </div>

    @if($loaded && $words !== '' && $studentFees->isEmpty() && $notBilled->isEmpty())
        <p style="background: #fffbeb; border: 1px solid #fcd34d; color: #92400e; border-radius: 10px; padding: 14px 18px; font-size: 0.85rem; margin-bottom: 20px;">{{ __('No pupil matches ":words".', ['words' => $words]) }}</p>
    @elseif($notBilled->isNotEmpty())
        <div style="background: #fffbeb; border: 1px solid #fcd34d; color: #92400e; border-radius: 10px; padding: 14px 18px; font-size: 0.85rem; margin-bottom: 20px;">
            {{ __('Found, with nothing billed and nothing owed:') }}
            @foreach($notBilled as $pupil)<a href="{{ route('admin.student-fees', $pupil) }}" style="color: #92400e; font-weight: 600; text-decoration: underline;">{{ $pupil->full_name }} ({{ $pupil->student_id }})</a>{{ $loop->last ? '.' : ', ' }}@endforeach
        </div>
    @endif

    @includeWhen($family->isNotEmpty(), 'admin.fees.collect._family')

    @if($loaded)
    {{-- Summary Cards --}}
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 16px; margin-bottom: 24px;">
        {{-- Total Students --}}
        @php
            $uniqueStudents = $studentFees->pluck('enrollment.student.id')->unique()->count();
        @endphp
        <div style="background: #ffffff; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); border: 1px solid #e2e8f0; padding: 18px;">
            <div style="display: flex; align-items: center; justify-content: space-between;">
                <p style="font-size: 0.7rem; color: #64748b; text-transform: uppercase; font-weight: 600; letter-spacing: 0.5px;">{{ __('Students') }}</p>
                <span style="width: 32px; height: 32px; background: #f0f9ff; border-radius: 8px; display: flex; align-items: center; justify-content: center;">
                    <svg width="16" height="16" style="color: #0ea5e9;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                </span>
            </div>
            <p style="font-size: 1.4rem; font-weight: 700; color: #1e293b; margin-top: 8px;">{{ $uniqueStudents }}</p>
            <p style="font-size: 0.7rem; color: #94a3b8;">{{ __('fee records') }}: {{ $studentFees->count() }}</p>
        </div>

        {{-- Expected --}}
        <div style="background: #ffffff; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); border: 1px solid #e2e8f0; padding: 18px;">
            <div style="display: flex; align-items: center; justify-content: space-between;">
                <p style="font-size: 0.7rem; color: #64748b; text-transform: uppercase; font-weight: 600; letter-spacing: 0.5px;">{{ __('Net Expected') }}</p>
                <span style="width: 32px; height: 32px; background: #eff6ff; border-radius: 8px; display: flex; align-items: center; justify-content: center;">
                    <svg width="16" height="16" style="color: #2563eb;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
                </span>
            </div>
            <p style="font-size: 1.2rem; font-weight: 700; color: #1e293b; font-family: monospace; margin-top: 8px;">{{ format_amount($totalExpected) }}</p>
            <p style="font-size: 0.7rem; color: #94a3b8;">FCFA</p>
        </div>

        {{-- Collected --}}
        <div style="background: #ffffff; border-radius: 8px; border: 1px solid #e5e7eb; border-left: 4px solid #10b981; padding: 18px;">
            <div style="display: flex; align-items: center; justify-content: space-between;">
                <p style="font-size: 0.7rem; color: #15803d; text-transform: uppercase; font-weight: 600; letter-spacing: 0.5px;">{{ __('Total Paid') }}</p>
                <span style="width: 32px; height: 32px; background: #dcfce7; border-radius: 8px; display: flex; align-items: center; justify-content: center;">
                    <svg width="16" height="16" style="color: #16a34a;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                </span>
            </div>
            <p style="font-size: 1.2rem; font-weight: 700; color: #15803d; font-family: monospace; margin-top: 8px;" data-total="paid">{{ format_amount($totalPaid) }}</p>
            <p style="font-size: 0.7rem; color: #86efac;">FCFA</p>
        </div>

        {{-- Outstanding --}}
        <div style="background: #ffffff; border-radius: 8px; border: 1px solid #e5e7eb; border-left: 4px solid #ef4444; padding: 18px;">
            <div style="display: flex; align-items: center; justify-content: space-between;">
                <p style="font-size: 0.7rem; color: #dc2626; text-transform: uppercase; font-weight: 600; letter-spacing: 0.5px;">{{ __('Remaining Balance') }}</p>
                <span style="width: 32px; height: 32px; background: #fee2e2; border-radius: 8px; display: flex; align-items: center; justify-content: center;">
                    <svg width="16" height="16" style="color: #dc2626;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                </span>
            </div>
            <p style="font-size: 1.2rem; font-weight: 700; color: #dc2626; font-family: monospace; margin-top: 8px;" data-total="balance">{{ format_amount($totalBalance) }}</p>
            <p style="font-size: 0.7rem; color: #fca5a5;">FCFA</p>
        </div>
    </div>

    {{-- Data Table --}}
    <div style="background: #ffffff; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); border: 1px solid #e2e8f0; overflow: hidden;">

        {{-- Table Header Bar --}}
        <div style="display: flex; align-items: center; justify-content: space-between; padding: 14px 20px; background: #f8fafc; border-bottom: 1px solid #e2e8f0;">
            <div style="display: flex; align-items: center; gap: 10px;">
                <h4 style="font-weight: 600; color: #1e293b; font-size: 0.9rem;">{{ __('Fee Collection Records') }}</h4>
                <span style="font-size: 0.75rem; color: #94a3b8; background: #f1f5f9; padding: 2px 10px; border-radius: 9999px;">{{ $studentFees->count() }} {{ __('records') }}</span>
            </div>
            <div style="display: flex; align-items: center; gap: 8px;">
                {{-- Search --}}
                <div style="position: relative;">
                    <svg style="position: absolute; left: 10px; top: 50%; transform: translateY(-50%); width: 14px; height: 14px; color: #94a3b8;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                    <input type="text" id="tableSearch" placeholder="{{ __('Search...') }}"
                           style="padding: 7px 12px 7px 32px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.8rem; outline: none; width: 200px;"
                           onfocus="this.style.borderColor='#0ea5e9'; this.style.boxShadow='0 0 0 3px rgba(14,165,233,0.1)'"
                           onblur="this.style.borderColor='#d1d5db'; this.style.boxShadow='none'">
                </div>
                {{-- Print Selected --}}
                <button type="button" id="printSelectedBtn" disabled
                        style="display: inline-flex; align-items: center; gap: 4px; padding: 7px 14px; font-size: 0.8rem; font-weight: 600; color: #fff; background: #1e293b; border: none; border-radius: 8px; cursor: pointer; opacity: 0.5; transition: all .15s;"
                        onmouseover="if(!this.disabled)this.style.backgroundColor='#334155'" onmouseout="this.style.backgroundColor='#1e293b'"
                        onclick="printSelected()">
                    <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
                    {{ __('Print Selected') }}
                </button>
            </div>
        </div>

        @if($studentFees->count())
        <div style="overflow-x: auto;">
            <table style="width: 100%; font-size: 0.83rem; border-collapse: collapse; min-width: 1000px;">
                <thead>
                    <tr style="background: #f1f5f9;">
                        <th style="padding: 10px 14px; text-align: center; width: 40px;">
                            <input type="checkbox" id="selectAll" style="width: 16px; height: 16px; cursor: pointer; accent-color: #0ea5e9;">
                        </th>
                        <th style="padding: 10px 14px; text-align: center; font-size: 0.7rem; font-weight: 600; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px; width: 40px;">#</th>
                        <th style="padding: 10px 14px; text-align: left; font-size: 0.7rem; font-weight: 600; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px;">{{ __('Student ID') }}</th>
                        <th style="padding: 10px 14px; text-align: left; font-size: 0.7rem; font-weight: 600; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px;">{{ __('Student Name') }}</th>
                        <th style="padding: 10px 14px; text-align: left; font-size: 0.7rem; font-weight: 600; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px;">{{ __('Fee Category') }}</th>
                        <th style="padding: 10px 14px; text-align: left; font-size: 0.7rem; font-weight: 600; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px;">{{ __('Session') }}</th>
                        <th style="padding: 10px 14px; text-align: right; font-size: 0.7rem; font-weight: 600; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px;">{{ __('Net Amount') }}</th>
                        <th style="padding: 10px 14px; text-align: right; font-size: 0.7rem; font-weight: 600; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px;">{{ __('Paid') }}</th>
                        <th style="padding: 10px 14px; text-align: right; font-size: 0.7rem; font-weight: 600; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px;">{{ __('Remaining Balance') }}</th>
                        <th style="padding: 10px 14px; text-align: center; font-size: 0.7rem; font-weight: 600; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px;">{{ __('Status') }}</th>
                        <th style="padding: 10px 14px; text-align: center; font-size: 0.7rem; font-weight: 600; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px; width: 130px;">{{ __('Action') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($studentFees as $idx => $fee)
                    @php
                        $student = $fee->enrollment->student ?? null;
                        $classSection = $fee->enrollment->classSection ?? null;
                        $balanceVal = (float)$fee->balance;
                        $statusColors = [
                            'paid' => ['bg' => '#dcfce7', 'text' => '#15803d', 'border' => '#bbf7d0'],
                            'partial' => ['bg' => '#fef9c3', 'text' => '#a16207', 'border' => '#fef08a'],
                            'unpaid' => ['bg' => '#fee2e2', 'text' => '#dc2626', 'border' => '#fecaca'],
                            'overpaid' => ['bg' => '#e0f2fe', 'text' => '#0369a1', 'border' => '#bae6fd'],
                            'waived' => ['bg' => '#f3f4f6', 'text' => '#6b7280', 'border' => '#d1d5db'],
                        ];
                        $sc = $statusColors[$fee->status] ?? $statusColors['unpaid'];
                        $statusLabel = match($fee->status) {
                            'paid' => __('Fully Paid'),
                            'partial' => __('Partial'),
                            'unpaid' => __('Unpaid'),
                            'overpaid' => __('Overpaid'),
                            'waived' => __('Waived'),
                            default => ucfirst($fee->status),
                        };
                    @endphp
                    <tr class="fee-row" style="border-top: 1px solid #f1f5f9;" data-ahead="{{ $when[$fee->id] === 'ahead' ? 1 : 0 }}"
                        data-fee="{{ $fee->id }}" data-student="{{ $student?->id }}" data-paid="{{ (float) $fee->paid_amount }}" data-balance="{{ (float) $fee->balance }}" data-waiting="{{ ($sentIn = $waiting->get($student?->id, collect()))->isEmpty() ? '' : format_amount((float) $sentIn->sum('amount')) }}" data-owes="{{ (float) ($outstandingByEnrollment[$fee->student_enrollment_id] ?? $fee->balance) }}"
                        data-search="{{ strtolower(($student->student_id ?? '') . ' ' . ($student->full_name ?? '') . ' ' . ($fee->feeCategory->name ?? '') . ' ' . ($fee->enrollment->academicSession->name ?? '')) }}"
                        onmouseover="this.style.backgroundColor='#fafbfc'" onmouseout="this.style.backgroundColor='transparent'">
                        <td style="padding: 12px 14px; text-align: center;">
                            <input type="checkbox" class="row-check" value="{{ $fee->enrollment->student_id ?? '' }}" style="width: 16px; height: 16px; cursor: pointer; accent-color: #0ea5e9;">
                        </td>
                        <td style="padding: 12px 14px; text-align: center; color: #94a3b8; font-size: 0.78rem;">{{ $idx + 1 }}</td>
                        <td style="padding: 12px 14px;">
                            <span style="font-weight: 600; color: #1e293b; font-size: 0.83rem;">{{ $student->student_id ?? '—' }}</span>
                        </td>
                        <td style="padding: 12px 14px;">
                            <div>
                                <span style="font-weight: 600; color: #1e293b; font-size: 0.83rem;">{{ $student->full_name ?? '—' }}</span>
                                <div style="font-size: 0.72rem; color: #94a3b8; margin-top: 1px;">{{ $classSection->name ?? '' }}</div>
                                @if($student?->hasLeft())
                                    <span data-left-school style="display: inline-block; margin-top: 2px; padding: 1px 8px; border-radius: 9999px; font-size: 0.68rem; font-weight: 600; background: #fef3c7; color: #92400e;">{{ __('Left the school') }}</span>
                                @endif
                                @foreach($waiting->get($fee->enrollment->student_id, []) as $sent)
                                    <a data-proof-waiting @can('parent-payment.view') href="{{ route('admin.parent-payments.show', $sent) }}" @endcan
                                       style="display: block; width: fit-content; margin-top: 3px; padding: 2px 8px; border-radius: 6px; font-size: 0.68rem; font-weight: 600; background: #fef3c7; color: #92400e;">{{ __('Sent in by the parent, waiting: :amount', ['amount' => format_amount((float) $sent->amount)]) }}</a>
                                @endforeach
                            </div>
                        </td>
                        <td style="padding: 12px 14px;">
                            <span style="font-weight: 500; color: #475569; font-size: 0.83rem;">{{ $fee->feeCategory->name ?? '—' }}</span>
                            @if($when[$fee->id] === 'arrears')
                                <span style="display: block; font-size: 0.68rem; color: #dc2626; font-weight: 600;">{{ __('Arrears :year', ['year' => $fee->enrollment?->academicSession?->name]) }}</span>
                            @elseif($when[$fee->id] === 'ahead')
                                <span style="display: block; font-size: 0.68rem; color: #0369a1; font-weight: 600;">{{ __('For :year, not due yet', ['year' => $fee->enrollment?->academicSession?->name]) }}</span>
                            @endif
                            @if($fee->paymentPlan && $fee->paymentPlan->status === 'active')
                                @php
                                    $pp = $fee->paymentPlan;
                                    $ppPaidCount = $pp->installments->where('status', 'paid')->count();
                                @endphp
                                <a href="{{ route('admin.payment-plans.show', $pp) }}" title="{{ __('Payment Plan') }}: {{ $ppPaidCount }}/{{ $pp->number_of_installments }} instalments paid ({{ $pp->progress }}%)"
                                   style="display: inline-flex; align-items: center; gap: 3px; margin-top: 3px; padding: 2px 8px; border-radius: 9999px; font-size: 0.68rem; font-weight: 600; background: #eff6ff; color: #2563eb; border: 1px solid #bfdbfe; text-decoration: none; white-space: nowrap;"
                                   onmouseover="this.style.background='#dbeafe'" onmouseout="this.style.background='#eff6ff'">
                                    <svg width="10" height="10" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
                                    {{ __('Plan') }} {{ $ppPaidCount }}/{{ $pp->number_of_installments }}
                                </a>
                            @endif
                        </td>
                        <td style="padding: 12px 14px;">
                            <span style="font-weight: 500; color: #475569; font-size: 0.8rem;">{{ $fee->enrollment->academicSession->name ?? '—' }}</span>
                        </td>
                        <td style="padding: 12px 14px; text-align: right; font-family: monospace; font-weight: 500; color: #1e293b;">
                            {{ format_amount($fee->net_amount) }} <span style="font-size: 0.7rem; color: #94a3b8;">FCFA</span>
                        </td>
                        <td style="padding: 12px 14px; text-align: right; font-family: monospace; font-weight: 600; color: #16a34a;">
                            {{ format_amount($fee->paid_amount) }} <span style="font-size: 0.7rem; color: #94a3b8;">FCFA</span>
                        </td>
                        <td style="padding: 12px 14px; text-align: right; font-family: monospace; font-weight: 600; color: {{ $balanceVal > 0 ? '#dc2626' : ($balanceVal < 0 ? '#0369a1' : '#16a34a') }};">
                            {{ format_amount($fee->balance) }} <span style="font-size: 0.7rem; color: #94a3b8;">FCFA</span>
                            @include('partials.fee-days', ['fee' => $fee, 'first' => true])
                        </td>
                        <td style="padding: 12px 14px; text-align: center;">
                            <span style="display: inline-block; padding: 3px 12px; font-size: 0.72rem; font-weight: 600; border-radius: 9999px; background: {{ $sc['bg'] }}; color: {{ $sc['text'] }}; border: 1px solid {{ $sc['border'] }};">
                                {{ $statusLabel }}
                            </span>
                        </td>
                        <td style="padding: 12px 14px; text-align: center;">
                            <div style="display: flex; align-items: center; justify-content: center; gap: 6px;">
                                @if($balanceVal > 0 && $student)
                                @php
                                    $activePlan = $fee->paymentPlan && $fee->paymentPlan->status === 'active' ? $fee->paymentPlan : null;
                                    $nextInstallment = $activePlan ? $activePlan->installments->whereIn('status', ['pending', 'partial', 'overdue'])->sortBy('installment_number')->first() : null;
                                    $planJson = $activePlan ? json_encode([
                                        'id' => $activePlan->id,
                                        'total' => (float) $activePlan->total_amount,
                                        'installments' => $activePlan->number_of_installments,
                                        'paidCount' => $activePlan->installments->where('status', 'paid')->count(),
                                        'nextNum' => $nextInstallment ? $nextInstallment->installment_number : null,
                                        'nextAmount' => $nextInstallment ? (float) $nextInstallment->amount - (float) $nextInstallment->paid_amount : 0,
                                        'nextDue' => $nextInstallment ? $nextInstallment->due_date->format('d/m/Y') : null,
                                        'progress' => $activePlan->progress,
                                    ]) : 'null';
                                @endphp
                                <button type="button"
                                   onclick="openPaymentModal({{ $fee->id }}, '{{ addslashes($student->full_name ?? '') }}', '{{ $student->student_id ?? '' }}', '{{ addslashes($classSection->name ?? '') }}', '{{ addslashes($fee->feeCategory->name ?? '') }}', {{ $fee->net_amount }}, {{ $fee->paid_amount }}, {{ $fee->balance }}, {{ $planJson }}, {{ (float) ($outstandingByEnrollment[$fee->student_enrollment_id] ?? $fee->balance) }})"
                                   title="{{ __('Collect Payment') }}"
                                   style="display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 32px; background: #0ea5e9; color: #fff; border-radius: 8px; border: none; cursor: pointer; transition: all .15s;"
                                   onmouseover="this.style.backgroundColor='#0284c7'" onmouseout="this.style.backgroundColor='#0ea5e9'">
                                    <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                                </button>
                                @endif
                                @php
                                    $latestPayment = $fee->allocations->sortByDesc(fn($a) => $a->payment->id ?? 0)->first()?->payment;
                                @endphp
                                @if($latestPayment)
                                <button type="button"
                                   onclick="printReceipt({{ $latestPayment->id }})"
                                   title="{{ __('Print Receipt') }} ({{ $latestPayment->receipt_number }})"
                                   class="receipt-btn"
                                   style="display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 32px; background: #16a34a; color: #fff; border-radius: 8px; border: none; cursor: pointer; transition: all .15s;"
                                   onmouseover="this.style.backgroundColor='#15803d'" onmouseout="this.style.backgroundColor='#16a34a'">
                                    <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                                </button>
                                @endif
                                @if($student)
                                <a href="{{ route('admin.student-fees', $student) }}"
                                   title="{{ __('View Fees') }}"
                                   style="display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 32px; background: #f1f5f9; color: #475569; border-radius: 8px; text-decoration: none; border: 1px solid #e2e8f0; transition: all .15s;"
                                   onmouseover="this.style.backgroundColor='#e2e8f0'" onmouseout="this.style.backgroundColor='#f1f5f9'">
                                    <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                </a>
                                @endif
                            </div>
                        </td>
                    </tr>
                    @endforeach

                    {{-- Totals Footer --}}
                    <tr style="border-top: 2px solid #e2e8f0; background: #f8fafc;">
                        <td colspan="6" style="padding: 14px; font-weight: 700; color: #334155; font-size: 0.85rem; text-align: right;">
                            {{ __('Total') }} ({{ $studentFees->count() }} {{ __('records') }})
                        </td>
                        <td style="padding: 14px; text-align: right; font-family: monospace; font-weight: 700; color: #1e293b; font-size: 0.9rem;">
                            {{ format_amount($totalExpected) }}
                        </td>
                        <td style="padding: 14px; text-align: right; font-family: monospace; font-weight: 700; color: #16a34a; font-size: 0.9rem;" data-total="paid">
                            {{ format_amount($totalPaid) }}
                        </td>
                        <td style="padding: 14px; text-align: right; font-family: monospace; font-weight: 700; color: #dc2626; font-size: 0.9rem;" data-total="balance">
                            {{ format_amount($totalBalance) }}
                        </td>
                        <td colspan="2"></td>
                    </tr>
                </tbody>
            </table>
        </div>
        @else
        <div style="padding: 60px 20px; text-align: center;">
            <svg style="display: inline-block; width: 48px; height: 48px; color: #cbd5e1; margin-bottom: 10px;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <p style="font-weight: 600; color: #94a3b8;">{{ __('No fee records found for the selected filters.') }}</p>
            <p style="font-size: 0.8rem; color: #cbd5e1; margin-top: 4px;">{{ __('Try adjusting your filter criteria.') }}</p>
        </div>
        @endif
    </div>

    @elseif(!$loaded)
    {{-- Initial State --}}
    <div style="background: #ffffff; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); border: 1px solid #e2e8f0; padding: 60px 20px; text-align: center;">
        <svg style="display: inline-block; width: 56px; height: 56px; color: #cbd5e1; margin-bottom: 12px;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z"/></svg>
        <p style="font-weight: 600; color: #94a3b8; font-size: 1rem;">{{ __('Select filters to load fee records') }}</p>
        <p style="font-size: 0.82rem; color: #cbd5e1; margin-top: 6px;">{{ __('Click "Load" to view the fee collection data.') }}</p>
    </div>
    @endif
</div>

{{-- Payment Modal --}}
<div id="paymentModal" style="display: none; position: fixed; inset: 0; z-index: 9999; overflow-y: auto;">
    {{-- Backdrop --}}
    <div onclick="closePaymentModal()" style="position: fixed; inset: 0; background: rgba(0,0,0,0.5); backdrop-filter: blur(2px);"></div>

    {{-- Modal Content --}}
    <div style="position: relative; z-index: 10; max-width: 560px; margin: 40px auto; background: #fff; border-radius: 16px; box-shadow: 0 25px 50px rgba(0,0,0,0.25); overflow: hidden;">

        {{-- Modal Header --}}
        <div style="background: #1e293b; padding: 20px 24px; color: #fff;">
            <div style="display: flex; align-items: center; justify-content: space-between;">
                <div style="display: flex; align-items: center; gap: 10px;">
                    <div style="width: 36px; height: 36px; background: rgba(255,255,255,0.2); border-radius: 10px; display: flex; align-items: center; justify-content: center;">
                        <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
                    </div>
                    <div>
                        <h3 style="font-size: 1.05rem; font-weight: 700; margin: 0;">{{ __('Collect Payment') }}</h3>
                        <p id="modalStudentName" style="font-size: 0.78rem; opacity: 0.85; margin: 2px 0 0 0;"></p>
                    </div>
                </div>
                <button onclick="closePaymentModal()" style="width: 32px; height: 32px; background: rgba(255,255,255,0.15); border: none; border-radius: 8px; cursor: pointer; color: #fff; display: flex; align-items: center; justify-content: center; transition: all .15s;"
                        onmouseover="this.style.backgroundColor='rgba(255,255,255,0.3)'" onmouseout="this.style.backgroundColor='rgba(255,255,255,0.15)'">
                    <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>
        </div>

        {{-- Fee Summary Strip --}}
        <div style="background: #f8fafc; border-bottom: 1px solid #e2e8f0; padding: 14px 24px;">
            <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 12px;">
                <div>
                    <p style="font-size: 0.68rem; color: #94a3b8; text-transform: uppercase; font-weight: 600; letter-spacing: 0.5px; margin: 0;">{{ __('Fee Category') }}</p>
                    <p id="modalFeeCategory" style="font-size: 0.82rem; font-weight: 600; color: #334155; margin: 3px 0 0 0;"></p>
                </div>
                <div style="text-align: center;">
                    <p style="font-size: 0.68rem; color: #94a3b8; text-transform: uppercase; font-weight: 600; letter-spacing: 0.5px; margin: 0;">{{ __('Net Amount') }}</p>
                    <p id="modalNetAmount" style="font-size: 0.82rem; font-weight: 600; color: #1e293b; font-family: monospace; margin: 3px 0 0 0;"></p>
                </div>
                <div style="text-align: right;">
                    <p style="font-size: 0.68rem; color: #dc2626; text-transform: uppercase; font-weight: 600; letter-spacing: 0.5px; margin: 0;">{{ __('Remaining Balance') }}</p>
                    <p id="modalBalance" style="font-size: 0.92rem; font-weight: 700; color: #dc2626; font-family: monospace; margin: 3px 0 0 0;"></p>
                </div>
            </div>
            <div style="margin-top: 8px; display: flex; align-items: center; gap: 8px;">
                <span style="font-size: 0.72rem; color: #64748b;">{{ __('Student ID') }}:</span>
                <span id="modalStudentId" style="font-size: 0.78rem; font-weight: 600; color: #334155; font-family: monospace;"></span>
                <span style="color: #d1d5db; margin: 0 4px;">|</span>
                <span id="modalClassName" style="font-size: 0.78rem; color: #64748b;"></span>
            </div>
        </div>

        {{-- Payment Plan Info Banner (hidden by default) --}}
        <div id="modalPlanBanner" style="display: none; background: #eff6ff; border-bottom: 1px solid #bfdbfe; padding: 12px 24px;">
            <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 6px;">
                <svg width="16" height="16" style="color: #2563eb; flex-shrink: 0;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
                <span style="font-size: 0.82rem; font-weight: 700; color: #1e40af;">{{ __('This fee is on a Payment Plan') }}</span>
            </div>
            <div style="display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; font-size: 0.78rem;">
                <div>
                    <span style="color: #64748b;">{{ __('Progress') }}:</span>
                    <span id="modalPlanProgress" style="font-weight: 600; color: #1e40af; margin-left: 2px;"></span>
                </div>
                <div>
                    <span style="color: #64748b;">{{ __('Instalments') }}:</span>
                    <span id="modalPlanInstalments" style="font-weight: 600; color: #1e40af; margin-left: 2px;"></span>
                </div>
                <div>
                    <span style="color: #64748b;">{{ __('Next (#)') }}:</span>
                    <span id="modalPlanNextNum" style="font-weight: 600; color: #1e40af; margin-left: 2px;"></span>
                </div>
                <div>
                    <span style="color: #64748b;">{{ __('Due') }}:</span>
                    <span id="modalPlanNextDue" style="font-weight: 600; color: #1e40af; margin-left: 2px;"></span>
                </div>
            </div>
            <div style="margin-top: 6px; font-size: 0.75rem; color: #475569;">
                <svg width="12" height="12" style="display: inline; vertical-align: -2px; color: #f59e0b;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                {{ __('The suggested amount below is for the next instalment. Payment will be applied to instalments in order.') }}
            </div>
        </div>

        {{-- Form --}}
        <form id="paymentForm" style="padding: 24px;">
            <input type="hidden" name="_token" value="{{ csrf_token() }}">
            <input type="hidden" id="modalFeeId" name="student_fee_id">
            <input type="hidden" id="modalRequestKey" name="request_key">

            <p id="modalWaiting" style="display: none; margin: 0 0 18px; padding: 10px 14px; background: #fffbeb; border: 1px solid #fcd34d; border-radius: 10px; color: #92400e; font-size: 0.82rem;"></p>

            {{-- Amount --}}
            <div style="margin-bottom: 18px;">
                <label style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">
                    {{ __('Payment Amount') }} <span style="color: #dc2626;">*</span>
                </label>
                <div style="position: relative;">
                    <input type="number" id="modalAmount" name="amount" step="1" min="1" required
                           style="width: 100%; padding: 10px 70px 10px 14px; border: 1.5px solid #d1d5db; border-radius: 10px; font-size: 0.95rem; font-weight: 600; font-family: monospace; outline: none; box-sizing: border-box;"
                           onfocus="this.style.borderColor='#0ea5e9'; this.style.boxShadow='0 0 0 3px rgba(14,165,233,0.1)'"
                           onblur="this.style.borderColor='#d1d5db'; this.style.boxShadow='none'">
                    <span style="position: absolute; right: 14px; top: 50%; transform: translateY(-50%); font-size: 0.8rem; font-weight: 600; color: #94a3b8;">FCFA</span>
                </div>
                <p id="amountHint" style="font-size: 0.72rem; color: #94a3b8; margin-top: 4px;"></p>
                {{-- Where the money goes, fee by fee, worked out by the server
                     exactly as it will be recorded. --}}
                <div id="splitPreview" aria-live="polite" style="margin-top: 6px;"></div>
            </div>

            {{-- Payment Method + Date --}}
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 18px;">
                <div>
                    <label style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">
                        {{ __('Payment Method') }} <span style="color: #dc2626;">*</span>
                    </label>
                    <select id="modalPaymentMethod" name="payment_method" required
                            style="width: 100%; padding: 10px 14px; border: 1.5px solid #d1d5db; border-radius: 10px; font-size: 0.85rem; outline: none; appearance: auto; -webkit-appearance: menulist; background: #fff; box-sizing: border-box;"
                            onfocus="this.style.borderColor='#0ea5e9'; this.style.boxShadow='0 0 0 3px rgba(14,165,233,0.1)'"
                            onblur="this.style.borderColor='#d1d5db'; this.style.boxShadow='none'">
                        <option value="cash">{{ __('Cash') }}</option>
                        <option value="bank_transfer">{{ __('Bank Transfer') }}</option>
                        <option value="mtn_momo">{{ __('MTN Mobile Money') }}</option>
                        <option value="orange_money">{{ __('Orange Money') }}</option>
                        <option value="edutrustpay">{{ __('EduTrustPay') }}</option>
                    </select>
                </div>
                <div>
                    <label style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">
                        {{ __('Payment Date') }} <span style="color: #dc2626;">*</span>
                    </label>
                    <input type="date" id="modalPaymentDate" name="payment_date" required
                           style="width: 100%; padding: 10px 14px; border: 1.5px solid #d1d5db; border-radius: 10px; font-size: 0.85rem; outline: none; box-sizing: border-box;"
                           onfocus="this.style.borderColor='#0ea5e9'; this.style.boxShadow='0 0 0 3px rgba(14,165,233,0.1)'"
                           onblur="this.style.borderColor='#d1d5db'; this.style.boxShadow='none'">
                </div>
            </div>

            {{-- Reference: every payment that is not cash carries it, and one
                 reference is one payment. --}}
            <div id="modalReferenceBox" style="margin-bottom: 16px; display: none;">
                <label for="modalReference" style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">
                    {{ __('Transaction reference') }} <span style="color: #dc2626;">*</span>
                </label>
                <input type="text" id="modalReference" name="transaction_ref" maxlength="100" autocomplete="off"
                       style="width: 100%; padding: 10px 14px; border: 1.5px solid #d1d5db; border-radius: 10px; font-size: 0.85rem; outline: none; box-sizing: border-box;">
                <p style="font-size: 0.72rem; color: #64748b; margin: 4px 0 0;">{{ __('The transaction ID in the mobile-money message, or the number on the bank slip.') }}</p>
                <label id="modalReferenceShared" style="display: none; align-items: flex-start; gap: 8px; margin-top: 8px; font-size: 0.8rem; font-weight: 600; color: #92400e;">
                    <input type="checkbox" id="modalReferenceChecked" name="reference_checked" value="1" style="margin-top: 2px;">
                    <span>{{ __('One transfer for several pupils') }}</span>
                </label>
            </div>

            {{-- Paid into: the cash box or bank account credited, so the cash
                 book matches the till without linking receipts afterwards. --}}
            @if($paymentAccounts->isNotEmpty())
            <div style="margin-bottom: 18px;">
                <label for="modalPaymentAccount" style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">
                    {{ __('Paid into') }} <span style="color: #dc2626;">*</span>
                </label>
                <select id="modalPaymentAccount" name="payment_account_id" required
                        style="width: 100%; padding: 10px 14px; border: 1.5px solid #d1d5db; border-radius: 10px; font-size: 0.85rem; outline: none; appearance: auto; -webkit-appearance: menulist; background: #fff; box-sizing: border-box;"
                        onfocus="this.style.borderColor='#0ea5e9'; this.style.boxShadow='0 0 0 3px rgba(14,165,233,0.1)'"
                        onblur="this.style.borderColor='#d1d5db'; this.style.boxShadow='none'">
                    <option value="">{{ __('Choose the cash box or bank account') }}</option>
                    @foreach($paymentAccounts as $account)
                        <option value="{{ $account->id }}">{{ $account->title }}</option>
                    @endforeach
                </select>
            </div>
            @endif

            {{-- Payer Name + Payer Phone --}}
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 18px;">
                <div>
                    <label style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">{{ __('Payer Name') }}</label>
                    <input type="text" id="modalPayerName" name="payer_name" placeholder="{{ __('Parent/Guardian name') }}"
                           style="width: 100%; padding: 10px 14px; border: 1.5px solid #d1d5db; border-radius: 10px; font-size: 0.85rem; outline: none; box-sizing: border-box;"
                           onfocus="this.style.borderColor='#0ea5e9'; this.style.boxShadow='0 0 0 3px rgba(14,165,233,0.1)'"
                           onblur="this.style.borderColor='#d1d5db'; this.style.boxShadow='none'">
                </div>
                <div>
                    <label style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">{{ __('Payer Phone') }}</label>
                    <input type="text" id="modalPayerPhone" name="payer_phone" placeholder="6XXXXXXXX"
                           style="width: 100%; padding: 10px 14px; border: 1.5px solid #d1d5db; border-radius: 10px; font-size: 0.85rem; outline: none; box-sizing: border-box;"
                           onfocus="this.style.borderColor='#0ea5e9'; this.style.boxShadow='0 0 0 3px rgba(14,165,233,0.1)'"
                           onblur="this.style.borderColor='#d1d5db'; this.style.boxShadow='none'">
                </div>
            </div>

            {{-- Notes --}}
            <div style="margin-bottom: 24px;">
                <label style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">{{ __('Notes') }}</label>
                <textarea id="modalNotes" name="notes" rows="2" placeholder="{{ __('Optional payment notes...') }}"
                          style="width: 100%; padding: 10px 14px; border: 1.5px solid #d1d5db; border-radius: 10px; font-size: 0.85rem; outline: none; resize: vertical; font-family: inherit; box-sizing: border-box;"
                          onfocus="this.style.borderColor='#0ea5e9'; this.style.boxShadow='0 0 0 3px rgba(14,165,233,0.1)'"
                          onblur="this.style.borderColor='#d1d5db'; this.style.boxShadow='none'"></textarea>
            </div>

            {{-- Error Message --}}
            <div id="paymentError" style="display: none; padding: 10px 14px; margin-bottom: 16px; background: #fef2f2; border: 1px solid #fecaca; border-radius: 10px; color: #dc2626; font-size: 0.82rem;"></div>

            {{-- Action Buttons --}}
            <div style="display: flex; align-items: center; justify-content: flex-end; gap: 10px;">
                <button type="button" onclick="closePaymentModal()"
                        style="padding: 10px 22px; font-size: 0.85rem; font-weight: 600; color: #64748b; background: #f1f5f9; border: 1px solid #e2e8f0; border-radius: 10px; cursor: pointer; transition: all .15s;"
                        onmouseover="this.style.backgroundColor='#e2e8f0'" onmouseout="this.style.backgroundColor='#f1f5f9'">
                    {{ __('Cancel') }}
                </button>
                <button type="submit" id="paymentSubmitBtn"
                        style="display: inline-flex; align-items: center; gap: 8px; padding: 10px 28px; font-size: 0.85rem; font-weight: 700; color: #fff; background: #16a34a; border: none; border-radius: 10px; cursor: pointer; transition: all .15s;"
                        onmouseover="this.style.backgroundColor='#15803d'" onmouseout="this.style.backgroundColor='#16a34a'">
                    <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                    {{ __('Record Payment') }}
                </button>
            </div>
        </form>
    </div>
</div>

{{-- Success Toast --}}
<div id="successToast" style="display: none; position: fixed; top: 24px; right: 24px; z-index: 10000; min-width: 340px; background: #fff; border-radius: 12px; box-shadow: 0 10px 40px rgba(0,0,0,0.15); border: 1px solid #bbf7d0; overflow: hidden;">
    <div style="display: flex; align-items: flex-start; gap: 12px; padding: 16px 20px;">
        <div style="width: 36px; height: 36px; background: #dcfce7; border-radius: 50%; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
            <svg width="18" height="18" style="color: #16a34a;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
        </div>
        <div style="flex: 1;">
            <p id="toastTitle" style="font-weight: 700; color: #15803d; font-size: 0.88rem; margin: 0;">{{ __('Payment recorded') }}</p>
            <p id="toastReceipt" style="font-size: 0.8rem; color: #334155; margin: 4px 0 0 0;"></p>
        </div>
        <button onclick="document.getElementById('successToast').style.display='none'"
                style="background: none; border: none; color: #94a3b8; cursor: pointer; padding: 0; margin-top: 2px;">
            <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
        </button>
    </div>
</div>

@push('scripts')
@include('partials.money-place-script')
<style>
@keyframes spin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
</style>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const baseUrl = @json(url('admin/collect-fees'));
    const formSelect = document.getElementById('formSelect');
    const streamSelect = document.getElementById('streamSelect');
    const sectionSelect = document.getElementById('sectionSelect');

    // Cascading: Form → Stream + Sections
    formSelect.addEventListener('change', async function() {
        if (streamSelect) streamSelect.innerHTML = '<option value="">-- {{ __("All Streams") }} --</option>';
        sectionSelect.innerHTML = '<option value="">-- {{ __("All Sections") }} --</option>';
        if (!this.value) return;

        try {
            const [streamRes, sectionRes] = await Promise.all([
                fetch(`${baseUrl}/streams-by-form/${this.value}`),
                fetch(`${baseUrl}/sections-by-form/${this.value}`)
            ]);
            const streams = await streamRes.json();
            const sections = await sectionRes.json();

            if (streamSelect) streams.forEach(s => {
                const opt = document.createElement('option');
                opt.value = s.id;
                opt.textContent = s.name;
                streamSelect.appendChild(opt);
            });

            sections.forEach(s => {
                const opt = document.createElement('option');
                opt.value = s.id;
                opt.textContent = s.name;
                sectionSelect.appendChild(opt);
            });
        } catch(e) { console.error('Error loading streams/sections:', e); }
    });

    // Select All checkbox
    const selectAll = document.getElementById('selectAll');
    if (selectAll) {
        selectAll.addEventListener('change', function() {
            document.querySelectorAll('.row-check').forEach(cb => {
                const row = cb.closest('.fee-row');
                if (row && row.style.display !== 'none') {
                    cb.checked = selectAll.checked;
                }
            });
            updatePrintBtn();
        });
    }

    // Individual checkboxes
    document.querySelectorAll('.row-check').forEach(cb => {
        cb.addEventListener('change', updatePrintBtn);
    });

    function updatePrintBtn() {
        const btn = document.getElementById('printSelectedBtn');
        if (!btn) return;
        const checkedCount = document.querySelectorAll('.row-check:checked').length;
        btn.disabled = checkedCount === 0;
        btn.style.opacity = checkedCount > 0 ? '1' : '0.5';
    }

    // Table search
    const searchInput = document.getElementById('tableSearch');
    if (searchInput) {
        searchInput.addEventListener('input', function() {
            const term = this.value.toLowerCase().trim();
            document.querySelectorAll('.fee-row').forEach(row => {
                const data = row.getAttribute('data-search') || '';
                row.style.display = data.includes(term) ? '' : 'none';
            });
        });
    }
});

function printSelected() {
    const checked = document.querySelectorAll('.row-check:checked');
    const studentIds = [...new Set([...checked].map(cb => cb.value))];
    if (studentIds.length === 0) return;
    // Open print-friendly view for selected students (can be extended)
    studentIds.forEach(sid => {
        window.open(@json(url('admin/students')) + '/' + sid + '/fees', '_blank');
    });
}

// ====== Payment Modal ======
const storePaymentUrl = @json(route('admin.collect-fees.store-payment'));
const receiptBaseUrl = @json(url('admin/collect-fees/receipt'));
let currentFeeRowId = null;

let currentLineBalance = 0, currentPupilOwes = 0, wholePupil = false;
const fmtXaf = (n) => Math.round(n).toLocaleString('fr-FR') + ' FCFA';
// Translations go in as JSON: French is full of apostrophes.
@php
    $payT = [
        'thisFee' => __('This fee'),
        'allFees' => __('All fees'),
        'print' => __('Print Receipt'),
        'receipt' => __('Receipt'),
        'allOwed' => __('All this pupil owes'),
        'instalment' => __('Instalment'),
        'onThisFee' => __('on this fee'),
        'onOthers' => __('on the other fees of this pupil, oldest first.'),
        'credit' => __('is more than the pupil owes and will be kept as credit.'),
        'splitTitle' => __('Where this money goes'),
        'leftAfter' => __('left to pay'),
        'creditLine' => __('Kept as credit for the pupil'),
        'arrears' => __('Arrears :year'),
        'ahead' => __('For :year, not due yet'),
        'waiting' => __('A parent has already sent in proof of :amount for this pupil, and it is waiting to be checked. If this is the same money, approve that proof instead of recording it here.'),
        'recorded' => __('Payment recorded'),
        'already' => __('Already recorded the first time: this is its receipt.'),
        'whatsapp' => \App\Services\WhatsApp\MessageWriter::allowed(auth()->user(), 'receipt') ? __('Send the receipt on WhatsApp') : null,
    ];
@endphp
const CONFIRM_T = {!! json_encode([
    'warning' => __('This records the amount below as received from the family and prints the receipt. Reversing it later leaves a correction on the record, so confirm the figure now.'),
    'amountLabel' => __('Amount to record as received'),
    'student' => __('Student'), 'fee' => __('Fee'), 'method' => __('Method'), 'date' => __('Date'),
    'paidBy' => __('Paid by'), 'after' => __('Still owed after this'),
    'paidInto' => __('Paid into'),
    'noAccount' => __('Choose the cash box or bank account the money was paid into.'),
    'tick' => __('I have counted this and it matches the amount the family paid.'),
    'confirm' => __('Yes, record this payment'),
    'noAmount' => __('The amount must be more than zero.'),
    'future' => __('The payment date is in the future.'),
    'credit' => __('This is :amount more than the student owes in all. The extra is kept as the student\'s credit.'),
    'others' => __(':amount is more than this fee. It goes to the student\'s other fees, oldest first.'),
    'consent' => __('The family agrees that :amount more than the pupil owes is kept as credit for future fees (otherwise give the change back and take the lower amount).'),
    'creditRow' => __('Kept as credit'),
    'noReference' => __('This was not paid in cash: enter its transaction reference.'),
    'reference' => __('Transaction reference'),
], JSON_HEX_TAG | JSON_HEX_APOS | JSON_UNESCAPED_UNICODE) !!};
const PAY_ERR = {!! json_encode([
    'unreachable' => __('No answer came back from the server, so this payment may or may not be recorded. When the connection is back, press Record Payment again in this window: it is never counted twice.'),
    'notJson' => __('The server answered with an error page (HTTP :status), so this payment may or may not be recorded. Wait a moment, then press Record Payment again in this window: it is never counted twice.'),
    'expired' => __('Your session has expired. Reload the page, sign in again if asked, and record the payment again.'),
], JSON_HEX_TAG | JSON_HEX_APOS | JSON_UNESCAPED_UNICODE) !!};
const PAY_T = {!! json_encode($payT, JSON_HEX_TAG | JSON_HEX_APOS | JSON_UNESCAPED_UNICODE) !!};

const splitUrl = @json(route('admin.collect-fees.split-preview'));
let splitTimer = null, splitSeq = 0, lastSplit = null;

/** The server's plan for this amount: the same one recording applies. */
async function fetchSplit(amount) {
    const url = new URL(splitUrl, location.href);
    url.searchParams.set('student_fee_id', currentFeeRowId);
    url.searchParams.set('amount', amount);
    const res = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (!res.ok) throw new Error('split preview ' + res.status);
    return { amount, ...(await res.json()) };
}

const splitLabel = (line) => line.fee + (line.year ? ' (' + PAY_T[line.when].replace(':year', line.year) + ')' : '');

function drawSplit(split) {
    const box = document.getElementById('splitPreview');
    box.replaceChildren();
    if (!split || (!split.lines.length && !(split.credit > 0))) return;
    const title = document.createElement('p');
    title.style.cssText = 'font-size: 0.7rem; font-weight: 700; color: #475569; text-transform: uppercase; letter-spacing: .03em; margin: 0 0 2px;';
    title.textContent = PAY_T.splitTitle;
    const table = document.createElement('table');
    table.style.cssText = 'width: 100%; font-size: 0.75rem; border-collapse: collapse;';
    const row = (label, amount, note, color) => {
        const tr = table.insertRow();
        tr.style.borderTop = '1px solid #f1f5f9';
        const a = tr.insertCell(); a.textContent = label; a.style.padding = '2px 0';
        const b = tr.insertCell(); b.textContent = fmtXaf(amount); b.style.cssText = 'text-align: right; font-family: monospace; font-weight: 600; color: ' + (color || '#15803d');
        const c = tr.insertCell(); c.textContent = note || ''; c.style.cssText = 'text-align: right; color: #94a3b8; padding-left: 8px;';
    };
    split.lines.forEach((line) => row(splitLabel(line), line.amount, fmtXaf(line.after) + ' ' + PAY_T.leftAfter));
    if (split.credit > 0) row(PAY_T.creditLine, split.credit, '', '#b45309');
    box.append(title, table);
}

function scheduleSplit() {
    clearTimeout(splitTimer);
    const amount = Number(document.getElementById('modalAmount').value || 0);
    const seq = ++splitSeq;
    if (!(amount > 0)) { lastSplit = null; drawSplit(null); return; }
    splitTimer = setTimeout(async () => {
        try {
            const split = await fetchSplit(amount);
            if (seq === splitSeq) { lastSplit = split; drawSplit(split); }
        } catch (e) {
            if (seq === splitSeq) { lastSplit = null; drawSplit(null); }
        }
    }, 250);
}

/** Say, as the bursar types, where the money will go. */
function explainAmount(planData) {
    scheduleSplit();
    const amount = Number(document.getElementById('modalAmount').value || 0);
    const hint = document.getElementById('amountHint');
    const parts = [(wholePupil ? '' : PAY_T.thisFee + ': ' + fmtXaf(currentLineBalance) + ' · ') + PAY_T.allOwed + ': ' + fmtXaf(currentPupilOwes)];
    if (planData && planData.nextNum) {
        parts.push(PAY_T.instalment + ' #' + planData.nextNum + ': ' + fmtXaf(planData.nextAmount));
    }
    let where = '';
    if (amount > currentLineBalance && amount <= currentPupilOwes) {
        where = fmtXaf(currentLineBalance) + ' ' + PAY_T.onThisFee + ', ' + fmtXaf(amount - currentLineBalance) + ' ' + PAY_T.onOthers;
    } else if (amount > currentPupilOwes) {
        where = fmtXaf(amount - currentPupilOwes) + ' ' + PAY_T.credit;
    }
    hint.textContent = parts.join(' · ') + (where ? ' — ' + where : '');
    hint.style.color = amount > currentPupilOwes ? '#b45309' : '#94a3b8';
}

/**
 * One amount for everything a pupil owes: it settles the oldest fee first,
 * then the others in order (PaymentRecorder), and the split is shown as it is
 * typed. Next year's fees are payable, but not suggested.
 */
function openPupilPayment(button) {
    const child = button.closest('[data-family-child]');
    const owing = [...document.querySelectorAll('.fee-row[data-student="' + child.dataset.familyChild + '"]')]
        .filter((row) => Number(row.dataset.balance) > 0);
    if (!owing.length) return;
    const { name, matricule, class: className } = button.dataset;
    const add = (rows, key) => rows.reduce((sum, row) => sum + Number(row.dataset[key]), 0);
    openPaymentModal(Number(owing[0].dataset.fee), name, matricule, className, PAY_T.allFees, add(owing, 'balance') + add(owing, 'paid'), 0, 0, null, 0);
    wholePupil = true;
    currentLineBalance = currentPupilOwes;
    document.getElementById('modalBalance').textContent = fmtXaf(currentPupilOwes);
    const now = owing.filter((row) => row.dataset.ahead !== '1');
    document.getElementById('modalAmount').value = Math.ceil(add(now.length ? now : owing, 'balance'));
    explainAmount(null);
}
document.querySelectorAll('[data-family-pay]').forEach((button) => button.addEventListener('click', () => openPupilPayment(button)));

function openPaymentModal(feeId, studentName, studentId, className, feeCategory, netAmount, paidAmount, balance, planData, pupilOwes) {
    currentFeeRowId = feeId;
    wholePupil = false;
    // What an earlier payment on this page left, not what it opened with.
    const shown = document.querySelector('.fee-row[data-fee="' + feeId + '"]');
    if (shown) {
        paidAmount = Number(shown.dataset.paid);
        balance = Number(shown.dataset.balance);
        pupilOwes = Number(shown.dataset.owes);
    }
    currentLineBalance = Number(balance);
    currentPupilOwes = Number(pupilOwes ?? balance);

    document.getElementById('modalFeeId').value = feeId;
    document.getElementById('modalStudentName').textContent = studentName + ' (' + studentId + ')';
    document.getElementById('modalStudentId').textContent = studentId;
    document.getElementById('modalClassName').textContent = className;
    document.getElementById('modalFeeCategory').textContent = feeCategory;
    document.getElementById('modalNetAmount').textContent = fmtXaf(netAmount);
    document.getElementById('modalBalance').textContent = fmtXaf(balance);

    // Payment Plan info
    const planBanner = document.getElementById('modalPlanBanner');
    let suggestedAmount = Math.ceil(balance);

    if (planData && planData.nextNum) {
        planBanner.style.display = 'block';
        document.getElementById('modalPlanProgress').textContent = planData.progress + '%';
        document.getElementById('modalPlanInstalments').textContent = planData.paidCount + '/' + planData.installments;
        document.getElementById('modalPlanNextNum').textContent = '#' + planData.nextNum;
        document.getElementById('modalPlanNextDue').textContent = planData.nextDue || '—';
        suggestedAmount = Math.ceil(planData.nextAmount);
    } else {
        planBanner.style.display = 'none';
    }

    const amountInput = document.getElementById('modalAmount');
    amountInput.value = suggestedAmount;
    // No cap at this fee's balance: a parent often pays one lump sum for
    // several fees. The server settles this fee first, then the pupil's
    // other fees oldest first, and keeps anything beyond as credit.
    amountInput.removeAttribute('max');
    amountInput.oninput = () => explainAmount(planData);
    explainAmount(planData);

    // Set today's date
    const today = window.localToday();
    document.getElementById('modalPaymentDate').value = today;

    // Reset form state
    document.getElementById('modalPaymentMethod').value = 'cash';
    // One key per window opened: pressing again after a lost answer gives
    // the first receipt back. randomUUID is missing on plain http.
    document.getElementById('modalRequestKey').value = window.crypto?.randomUUID?.()
        ?? [Date.now(), Math.random(), Math.random()].map((n) => n.toString(36).replace('.', '')).join('-');
    const waiting = shown?.dataset.waiting || '';
    document.getElementById('modalWaiting').textContent = PAY_T.waiting.replace(':amount', waiting + ' FCFA');
    document.getElementById('modalWaiting').style.display = waiting ? 'block' : 'none';
    document.getElementById('modalReference').value = '';
    document.getElementById('modalReferenceChecked').checked = false;
    document.getElementById('modalReferenceShared').style.display = 'none';
    askReference();
    // A cashier usually takes every payment into the same till, so the
    // account chosen last time on this computer comes back pre-selected.
    const accountSelect = document.getElementById('modalPaymentAccount');
    if (accountSelect) {
        const remembered = localStorage.getItem('edutrust.feeAccount');
        const choices = [...accountSelect.options].filter(o => o.value);
        accountSelect.value = choices.some(o => o.value === remembered) ? remembered
            : (choices.length === 1 ? choices[0].value : '');
    }
    document.getElementById('modalPayerName').value = '';
    document.getElementById('modalPayerPhone').value = '';
    document.getElementById('modalNotes').value = '';
    document.getElementById('paymentError').style.display = 'none';
    document.getElementById('paymentSubmitBtn').disabled = false;
    document.getElementById('paymentSubmitBtn').style.opacity = '1';

    document.getElementById('paymentModal').style.display = 'block';
    document.body.style.overflow = 'hidden';

    setTimeout(() => amountInput.select(), 100);
}

/** Asked for as soon as the money is not cash. */
function askReference() {
    const needed = document.getElementById('modalPaymentMethod').value !== 'cash';
    document.getElementById('modalReferenceBox').style.display = needed ? 'block' : 'none';
    document.getElementById('modalReference').required = needed;
    if (!needed) document.getElementById('modalReference').value = '';
}
document.getElementById('modalPaymentMethod').addEventListener('change', askReference);

function closePaymentModal() {
    document.getElementById('paymentModal').style.display = 'none';
    document.body.style.overflow = '';
    currentFeeRowId = null;
}

// Close modal on Escape
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape' && document.getElementById('paymentModal').style.display === 'block') {
        closePaymentModal();
    }
});

// Form submission
document.getElementById('paymentForm').addEventListener('submit', async function(e) {
    e.preventDefault();

    // Read the payment back, with anything odd about it, before it is recorded.
    const amount = Number(document.getElementById('modalAmount').value || 0);
    const payDate = document.getElementById('modalPaymentDate').value;
    const today = window.localToday();
    const method = document.getElementById('modalPaymentMethod');
    const issues = [];
    if (!(amount > 0)) issues.push({ level: 'stop', text: CONFIRM_T.noAmount });
    if (payDate > today) issues.push({ level: 'stop', text: CONFIRM_T.future });
    if (amount > currentPupilOwes) issues.push({ level: 'warn', text: CONFIRM_T.credit.replace(':amount', fmtXaf(amount - currentPupilOwes)) });
    else if (amount > currentLineBalance) issues.push({ level: 'warn', text: CONFIRM_T.others.replace(':amount', fmtXaf(amount - currentLineBalance)) });
    const reference = document.getElementById('modalReference').value.trim();
    if (method.value !== 'cash' && !reference) issues.push({ level: 'stop', text: CONFIRM_T.noReference });
    const account = document.getElementById('modalPaymentAccount');
    if (account && !account.value) issues.push({ level: 'stop', text: CONFIRM_T.noAccount });
    // Cash into the bank, a transfer into the till: asked here, and confirming answers it.
    const doubt = account ? window.moneyPlaceDoubt(method.value, account.value) : '';
    if (doubt) issues.push({ level: 'warn', text: doubt });

    // The split as it will be recorded, fee by fee, read back in the dialog.
    const split = amount > 0
        ? (lastSplit && lastSplit.amount === amount ? lastSplit : await fetchSplit(amount).catch(() => null))
        : null;
    const credit = split ? Number(split.credit) : Math.max(0, amount - currentPupilOwes);
    const splitRows = split
        ? [...split.lines.map((line) => ['→ ' + splitLabel(line), fmtXaf(line.amount)]),
           ...(credit > 0 ? [['→ ' + CONFIRM_T.creditRow, fmtXaf(credit)]] : [])]
        : [];

    const ok = await confirmAction({
        warning: CONFIRM_T.warning,
        amountLabel: CONFIRM_T.amountLabel,
        amount, currency: 'FCFA',
        rows: [
            [CONFIRM_T.student, document.getElementById('modalStudentName').textContent],
            [CONFIRM_T.fee, document.getElementById('modalFeeCategory').textContent],
            [CONFIRM_T.method, method.options[method.selectedIndex].text],
            ...(reference ? [[CONFIRM_T.reference, reference]] : []),
            ...(account ? [[CONFIRM_T.paidInto, account.value ? account.options[account.selectedIndex].text : '']] : []),
            [CONFIRM_T.date, payDate.split('-').reverse().join('/')],
            [CONFIRM_T.paidBy, document.getElementById('modalPayerName').value.trim()],
            [CONFIRM_T.after, fmtXaf(Math.max(0, currentPupilOwes - amount))],
            ...splitRows,
        ],
        issues,
        consent: credit > 0 ? CONFIRM_T.consent.replace(':amount', fmtXaf(credit)) : null,
        tick: CONFIRM_T.tick,
        confirm: CONFIRM_T.confirm,
    });
    if (!ok) return;

    const submitBtn = document.getElementById('paymentSubmitBtn');
    const errorDiv = document.getElementById('paymentError');
    errorDiv.style.display = 'none';

    // Disable button while processing
    submitBtn.disabled = true;
    submitBtn.style.opacity = '0.6';
    submitBtn.innerHTML = '<svg style="animation: spin 1s linear infinite;" width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg> {{ __("Processing...") }}';

    const formData = new FormData(this);
    if (credit > 0) formData.append('accept_credit', '1');
    if (doubt) formData.set('place_checked', '1');

    const resetButton = () => {
        submitBtn.disabled = false;
        submitBtn.style.opacity = '1';
        submitBtn.innerHTML = '<svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg> {{ __("Record Payment") }}';
    };
    const fail = (text) => {
        errorDiv.style.whiteSpace = 'pre-line';
        errorDiv.textContent = text;
        errorDiv.style.display = 'block';
        resetButton();
    };

    // Three different failures, told apart, because the cashier's next step
    // differs: a request that never left can be retried; one whose answer was
    // lost may already be recorded, so check before paying it in twice.
    let response;
    try {
        response = await fetch(storePaymentUrl, {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': formData.get('_token'),
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: formData,
        });
    } catch (err) {
        fail(PAY_ERR.unreachable);
        return;
    }

    // A proxy or tunnel in front of the school's server (Cloudflare, say) can
    // answer with its own HTML page instead of the app's JSON.
    const raw = await response.text().catch(() => '');
    let data = null;
    try { data = JSON.parse(raw); } catch (err) { data = null; }

    if (!data) {
        fail(PAY_ERR.notJson.replace(':status', response.status + (response.statusText ? ' ' + response.statusText : '')));
        console.error('store-payment answered HTTP ' + response.status, raw.slice(0, 2000));
        return;
    }

    if (!response.ok) {
        let msg = data.message || '{{ __("An error occurred.") }}';
        if (response.status === 419) {
            msg = PAY_ERR.expired;
        } else if (data.errors) {
            msg = Object.values(data.errors).flat().join('\n');
            if (data.errors.reference_checked) document.getElementById('modalReferenceShared').style.display = 'flex';
        }
        fail(msg);
        return;
    }

    // Recorded. Whatever goes wrong drawing the page now, the payment stands,
    // and the cashier must not be told to try again.
    const feeRowId = currentFeeRowId;
    if (formData.get('payment_account_id')) localStorage.setItem('edutrust.feeAccount', formData.get('payment_account_id'));
    closePaymentModal();
    resetButton();
    const toast = document.getElementById('successToast');
    document.getElementById('toastTitle').textContent = data.already ? PAY_T.already : PAY_T.recorded;
    const again = document.createElement('a');
    again.href = '#';
    again.textContent = PAY_T.print;
    again.style.cssText = 'color: #0ea5e9; text-decoration: underline; font-weight: 600;';
    again.onclick = (e) => { e.preventDefault(); printReceipt(data.payment_id); };
    document.getElementById('toastReceipt').replaceChildren(PAY_T.receipt + ': ' + data.receipt_number + ' ', again);
    // The window that opens is partials/whatsapp-send.
    if (PAY_T.whatsapp) {
        const wa = document.createElement('button');
        wa.type = 'button';
        wa.dataset.wa = 'receipt';
        wa.dataset.waId = data.payment_id;
        wa.textContent = PAY_T.whatsapp;
        wa.style.cssText = 'display: block; margin-top: 8px; padding: 8px 14px; border: 0; border-radius: 8px; background: #0f7a41; color: #fff; font-weight: 600; cursor: pointer;';
        document.getElementById('toastReceipt').append(wa);
    }
    toast.style.display = 'block';
    setTimeout(() => { toast.style.display = 'none'; }, PAY_T.whatsapp ? 20000 : 8000);
    try {
        updateFeeRow(feeRowId, data);
        // A lump sum also paid the pupil's other fees: redraw those rows too,
        // so nobody collects again on a balance that is already settled.
        (data.fees || []).forEach((fee) => {
            if (String(fee.id) !== String(feeRowId)) updateFeeRow(fee.id, { ...fee, plan: null, payment_id: data.payment_id, receipt_number: data.receipt_number });
        });
        document.querySelectorAll('.fee-row[data-student="' + data.student_id + '"]').forEach((row) => { row.dataset.owes = data.pupil_owes; });
        const child = document.querySelector('[data-family-child="' + data.student_id + '"]');
        if (child) {
            child.querySelector('[data-family-owes]').textContent = Math.round(data.pupil_owes).toLocaleString('fr-FR');
            if (!(data.pupil_owes > 0)) child.querySelector('[data-family-pay]')?.remove();
        }
        updateTotals();
    } catch (err) {
        console.error(err);
        window.location.reload();
        return;
    }
    printReceipt(data.payment_id);
});

/** The cards and the last line add up the rows as they now stand. */
function updateTotals() {
    const rows = [...document.querySelectorAll('.fee-row')];
    for (const kind of ['paid', 'balance']) {
        const sum = rows.reduce((total, row) => total + Number(row.dataset[kind] || 0), 0);
        const text = String(Math.round(sum)).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0');
        document.querySelectorAll('[data-total="' + kind + '"]').forEach((el) => { el.textContent = text; });
    }
}

function updateFeeRow(feeId, data) {
    // Find the row that contains this fee's button
    const rows = document.querySelectorAll('.fee-row');
    for (const row of rows) {
        const btn = row.querySelector('button[onclick*="openPaymentModal(' + feeId + ',"]');
        if (!btn) continue;

        row.dataset.paid = data.paid_amount;
        row.dataset.balance = data.balance;

        const cells = row.querySelectorAll('td');
        // cells[7] = Paid, cells[8] = Balance, cells[9] = Status badge, cells[10] = Action

        // Update Paid column
        cells[7].innerHTML = '<span style="font-size: 0.7rem; color: #94a3b8;">FCFA</span>';
        cells[7].insertBefore(document.createTextNode(Math.round(data.paid_amount).toLocaleString('fr-FR') + ' '), cells[7].firstChild);

        // Update Balance column
        const balanceVal = parseFloat(data.balance);
        const balanceColor = balanceVal > 0 ? '#dc2626' : (balanceVal < 0 ? '#0369a1' : '#16a34a');
        cells[8].style.color = balanceColor;
        cells[8].innerHTML = '<span style="font-size: 0.7rem; color: #94a3b8;">FCFA</span>';
        cells[8].insertBefore(document.createTextNode(Math.round(data.balance).toLocaleString('fr-FR') + ' '), cells[8].firstChild);

        // Update Status badge
        const statusMap = {
            'paid': { bg: '#dcfce7', text: '#15803d', border: '#bbf7d0', label: '{{ __("Fully Paid") }}' },
            'partial': { bg: '#fef9c3', text: '#a16207', border: '#fef08a', label: '{{ __("Partial") }}' },
            'unpaid': { bg: '#fee2e2', text: '#dc2626', border: '#fecaca', label: '{{ __("Unpaid") }}' },
            'overpaid': { bg: '#e0f2fe', text: '#0369a1', border: '#bae6fd', label: '{{ __("Overpaid") }}' },
        };
        const st = statusMap[data.status] || statusMap['unpaid'];
        cells[9].innerHTML = '<span style="display: inline-block; padding: 3px 12px; font-size: 0.72rem; font-weight: 600; border-radius: 9999px; background: ' + st.bg + '; color: ' + st.text + '; border: 1px solid ' + st.border + ';">' + st.label + '</span>';

        // Update the payment plan badge in fee category column (cells[5])
        if (data.plan) {
            const catCell = cells[5];
            let badge = catCell.querySelector('a[href*="payment-plans"]');
            if (data.plan.status === 'completed') {
                // Plan completed — change badge to green "Plan Complete"
                if (badge) {
                    badge.style.background = '#dcfce7';
                    badge.style.color = '#15803d';
                    badge.style.borderColor = '#bbf7d0';
                    badge.onmouseover = function() { this.style.background='#bbf7d0'; };
                    badge.onmouseout = function() { this.style.background='#dcfce7'; };
                    badge.innerHTML = '<svg width="10" height="10" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg> {{ __("Plan Complete") }}';
                    badge.title = '{{ __("Payment Plan") }}: {{ __("Completed") }}';
                }
            } else if (badge) {
                // Update paid count on existing badge
                const svgHtml = badge.querySelector('svg')?.outerHTML || '';
                badge.innerHTML = svgHtml + ' {{ __("Plan") }} ' + data.plan.paidCount + '/' + data.plan.totalInstallments;
                badge.title = '{{ __("Payment Plan") }}: ' + data.plan.paidCount + '/' + data.plan.totalInstallments + ' {{ __("instalments paid") }} (' + data.plan.progress + '%)';
            }
        }

        // If fully paid, remove the + button
        if (data.balance <= 0) {
            btn.remove();
        }

        // Add or update receipt button
        const actionDiv = cells[10].querySelector('div');
        let existingReceiptBtn = actionDiv.querySelector('.receipt-btn');
        if (existingReceiptBtn) {
            existingReceiptBtn.setAttribute('data-payment-id', data.payment_id);
            existingReceiptBtn.onclick = function() { printReceipt(data.payment_id); };
            existingReceiptBtn.title = '{{ __("Print Receipt") }} (' + data.receipt_number + ')';
        } else {
            const receiptBtn = document.createElement('button');
            receiptBtn.type = 'button';
            receiptBtn.className = 'receipt-btn';
            receiptBtn.setAttribute('data-payment-id', data.payment_id);
            receiptBtn.title = '{{ __("Print Receipt") }} (' + data.receipt_number + ')';
            receiptBtn.style.cssText = 'display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 32px; background: #16a34a; color: #fff; border-radius: 8px; border: none; cursor: pointer; transition: all .15s;';
            receiptBtn.onmouseover = function() { this.style.backgroundColor = '#15803d'; };
            receiptBtn.onmouseout = function() { this.style.backgroundColor = '#16a34a'; };
            receiptBtn.onclick = function() { printReceipt(data.payment_id); };
            receiptBtn.innerHTML = '<svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>';
            // Insert before the view-fees link
            const viewLink = actionDiv.querySelector('a');
            if (viewLink) {
                actionDiv.insertBefore(receiptBtn, viewLink);
            } else {
                actionDiv.appendChild(receiptBtn);
            }
        }

        break;
    }
}

// ====== Silent Print via Hidden Iframe ======
function printReceipt(paymentId) {
    let iframe = document.getElementById('receiptPrintFrame');
    if (!iframe) {
        iframe = document.createElement('iframe');
        iframe.id = 'receiptPrintFrame';
        iframe.name = 'receiptPrintFrame';
        iframe.style.cssText = 'position: fixed; top: -9999px; left: -9999px; width: 0; height: 0; border: none;';
        document.body.appendChild(iframe);
    }
    iframe.src = receiptBaseUrl + '/' + paymentId;
    iframe.onload = function() {
        try {
            iframe.contentWindow.focus();
            iframe.contentWindow.print();
        } catch(e) {
            // Fallback: open in new tab if cross-origin or print blocked
            window.open(receiptBaseUrl + '/' + paymentId, '_blank');
        }
    };
}
</script>
@endpush
@endsection
