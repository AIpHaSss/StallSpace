@php
    $categories = [
        'overview' => [
            'title' => 'Overview',
            'description' => 'Period-based reservations and collections, with separately labeled current snapshots.',
            'route' => ['admin.reports.index', []],
        ],
        'markets-stalls' => [
            'title' => 'Markets & Stalls',
            'description' => 'Inventory, occupancy, availability, archives, and staff assignments.',
            'route' => ['admin.reports.index', ['category' => 'markets-stalls']],
        ],
        'vendors-documents' => [
            'title' => 'Vendors & Documents',
            'description' => 'Registration and review activity, vendor status, and document verification.',
            'route' => ['admin.reports.index', ['category' => 'vendors-documents']],
        ],
        'reservations-contracts' => [
            'title' => 'Reservations & Contracts',
            'description' => 'Request submission, review outcomes, reservation dates, and contract status.',
            'route' => ['admin.reports.index', ['category' => 'reservations-contracts']],
        ],
        'payments-delinquency' => [
            'title' => 'Payments & Delinquency',
            'description' => 'Payment dates, partial payments, installment schedules, and grace-period cases.',
            'route' => ['admin.reports.index', ['category' => 'payments-delinquency']],
        ],
        'operations-oversight' => [
            'title' => 'Operations & Oversight',
            'description' => 'Staff verification and processing, notification results, and administrative activity.',
            'route' => ['admin.reports.index', ['category' => 'operations-oversight']],
        ],
    ];
    $currentCategory = $currentCategory ?? 'overview';
@endphp

<nav class="report-category-grid" aria-label="Report categories">
    @foreach ($categories as $categoryKey => $category)
        @php
            $isCurrent = $categoryKey === $currentCategory;
            [$routeName, $routeParameters] = $category['route'];
        @endphp
        <a
            class="report-category {{ $isCurrent ? 'report-category-current' : '' }}"
            href="{{ route($routeName, $routeParameters) }}"
            @if ($isCurrent) aria-current="page" @endif
        >
            <span class="report-category-title">
                {{ $category['title'] }}
                <span class="report-category-state">{{ $isCurrent ? 'Current' : 'Available' }}</span>
            </span>
            <p>{{ $category['description'] }}</p>
        </a>
    @endforeach
</nav>
