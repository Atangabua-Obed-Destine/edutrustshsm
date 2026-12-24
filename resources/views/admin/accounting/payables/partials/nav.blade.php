{{-- The tabs across the payables screens. --}}
<nav class="flex flex-wrap gap-1 border-b border-gray-200 text-sm" aria-label="{{ __('Supplier payables') }}">
    @foreach([
        ['admin.supplier-bills.index', 'admin.supplier-bills.index', __('Bills'), 'supplier-bill.view|supplier-bill.create|supplier-bill.approve|supplier-bill.pay|supplier-bill.void'],
        ['admin.supplier-payments.*', 'admin.supplier-payments.index', __('Payments'), 'supplier-bill.view|supplier-bill.pay|supplier-bill.void'],
        ['admin.supplier-bills.aging', 'admin.supplier-bills.aging', __('Aging'), 'supplier-bill.view|supplier-bill.create|supplier-bill.approve|supplier-bill.pay|supplier-bill.void'],
        ['admin.suppliers.*', 'admin.suppliers.index', __('Suppliers'), 'supplier.view|supplier.create|supplier.edit|supplier-bill.view'],
    ] as [$pattern, $route, $label, $perms])
        @if(collect(explode('|', $perms))->contains(fn ($p) => auth()->user()?->can($p)))
            <a href="{{ route($route) }}"
               class="px-3 py-2 -mb-px border-b-2 {{ request()->routeIs($pattern) ? 'border-slate-800 text-gray-900 font-medium' : 'border-transparent text-gray-500 hover:text-gray-800' }}">{{ $label }}</a>
        @endif
    @endforeach
</nav>
