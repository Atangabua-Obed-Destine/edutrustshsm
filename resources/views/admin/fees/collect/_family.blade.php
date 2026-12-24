{{-- The pupils found and their brothers and sisters, each with one button that
     takes one amount for everything they owe (App\Support\FamilyAtDesk). --}}
<div data-family style="display: grid; grid-template-columns: repeat(auto-fit, minmax(min(280px, 100%), 1fr)); gap: 16px; margin-bottom: 24px;">
    @foreach($family as $child)
        <div data-family-child="{{ $child['id'] }}" style="background: #ffffff; border-radius: 12px; border: 1px solid {{ $child['kin'] ? '#e2e8f0' : '#94a3b8' }}; padding: 16px 18px;">
            <div style="display: flex; align-items: flex-start; justify-content: space-between; gap: 12px;">
                <div style="min-width: 0;">
                    <p style="font-weight: 700; color: #1e293b; font-size: 0.95rem;">{{ $child['name'] }}</p>
                    <p style="font-size: 0.78rem; color: #64748b;">{{ implode(' · ', array_filter([$child['matricule'], $child['class']])) }}</p>
                    @if($child['kin'])
                        <span style="display: inline-block; margin-top: 4px; padding: 1px 8px; border-radius: 9999px; font-size: 0.7rem; font-weight: 600; background: #f1f5f9; color: #475569;">{{ __('Same parent') }}</span>
                    @endif
                </div>
                <div style="text-align: right; white-space: nowrap;">
                    <p style="font-size: 0.72rem; color: #64748b;">{{ __('Owes') }}</p>
                    <p style="font-weight: 700; font-size: 1.05rem; color: {{ $child['owes'] > 0 ? '#dc2626' : '#15803d' }};"><span data-family-owes>{{ format_amount($child['owes']) }}</span> <span style="font-size: 0.7rem;">FCFA</span></p>
                </div>
            </div>
            <div style="display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px;">
                @if($child['owes'] > 0)
                    @can('fee-collection.collect')
                    <button type="button" data-family-pay data-name="{{ $child['name'] }}" data-matricule="{{ $child['matricule'] }}" data-class="{{ $child['class'] }}" @if($loop->first) autofocus @endif
                            style="flex: 1 1 auto; padding: 9px 16px; background: #15803d; color: #fff; border: none; border-radius: 8px; font-size: 0.85rem; font-weight: 600; cursor: pointer;">{{ __('Take a payment') }}</button>
                    @endcan
                @endif
                <a href="{{ route('admin.student-fees', $child['id']) }}" style="padding: 9px 16px; background: #f1f5f9; color: #334155; border: 1px solid #e2e8f0; border-radius: 8px; font-size: 0.85rem; font-weight: 600; text-decoration: none;">{{ __('View Fees') }}</a>
            </div>
        </div>
    @endforeach
</div>
