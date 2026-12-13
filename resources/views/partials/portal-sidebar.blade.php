<aside
    class="portal-sidebar {{ $portalSidebar['class'] ?? '' }}"
    id="{{ $portalSidebar['id'] }}"
    aria-label="{{ $portalSidebar['aria_label'] }}"
    @if (isset($portalSidebar['aria_hidden'])) aria-hidden="{{ $portalSidebar['aria_hidden'] }}" @endif
>
    @if (! empty($portalSidebar['width_toggle']))
        <button
            class="portal-sidebar-width-toggle"
            type="button"
            aria-label="Collapse sidebar"
            aria-controls="{{ $portalSidebar['id'] }}"
            title="Collapse sidebar"
            data-portal-sidebar-width-toggle
            data-preference-key="{{ $portalSidebar['width_preference_key'] }}"
            data-desktop-min-width="{{ $portalSidebar['width_toggle_min_width'] ?? 821 }}"
        >
            <svg class="portal-sidebar-width-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect x="3" y="4" width="18" height="16" rx="2"/>
                <path d="M9 4v16"/>
            </svg>
        </button>
    @endif

    <a
        class="portal-sidebar-brand"
        href="{{ route($portalSidebar['brand_route']) }}"
        aria-label="{{ $portalSidebar['brand_name'] }} {{ $portalSidebar['portal_title'] }} home"
    >
        @include('partials.logo', ['size' => 40])
        <span>
            <small>{{ $portalSidebar['brand_subtitle'] }}</small>
            <strong>{{ $portalSidebar['brand_name'] }}</strong>
            <em>{{ $portalSidebar['portal_title'] }}</em>
        </span>
    </a>

    <nav class="portal-sidebar-nav" aria-label="Main navigation">
        @foreach ($portalSidebar['navigation'] as $item)
            @php
                $isActive = isset($item['active']) && request()->routeIs($item['active']);
            @endphp
            <a
                class="portal-nav-link {{ $isActive ? 'is-active' : '' }}"
                href="{{ route($item['route']) }}"
                aria-label="{{ $item['label'] }}"
                @if (! empty($portalSidebar['width_toggle'])) title="{{ $item['label'] }}" @endif
                @if ($isActive) aria-current="page" @endif
            >
                @include('partials.icon', ['name' => $item['icon']])
                <span>{{ $item['label'] }}</span>
            </a>
        @endforeach

        @foreach ($portalSidebar['groups'] ?? [] as $group)
            @php
                $isGroupActive = collect($group['items'])->contains(
                    fn (array $item): bool => isset($item['active'])
                        && request()->routeIs($item['active'])
                );
            @endphp
            <details class="portal-nav-group" @if ($isGroupActive) open @endif>
                <summary
                    class="portal-nav-group-toggle"
                    aria-label="{{ $group['label'] }}"
                    aria-controls="portal-nav-group-{{ $group['id'] }}"
                    @if (! empty($portalSidebar['width_toggle'])) title="{{ $group['label'] }}" @endif
                >
                    <span class="portal-nav-group-label">{{ $group['label'] }}</span>
                    @if (! empty($group['icon']))
                        <span class="portal-nav-group-icon" aria-hidden="true">
                            @include('partials.icon', ['name' => $group['icon']])
                        </span>
                    @endif
                </summary>
                <div class="portal-nav-group-items" id="portal-nav-group-{{ $group['id'] }}">
                    @foreach ($group['items'] as $item)
                        @php
                            $isActive = isset($item['active']) && request()->routeIs($item['active']);
                        @endphp
                        <a
                            class="portal-nav-link {{ $isActive ? 'is-active' : '' }}"
                            href="{{ route($item['route']) }}"
                            aria-label="{{ $item['label'] }}"
                            @if (! empty($portalSidebar['width_toggle'])) title="{{ $item['label'] }}" @endif
                            @if ($isActive) aria-current="page" @endif
                        >
                            @include('partials.icon', ['name' => $item['icon']])
                            <span>{{ $item['label'] }}</span>
                        </a>
                    @endforeach
                </div>
            </details>
        @endforeach
    </nav>

    <div class="portal-sidebar-bottom">
        @if (! empty($portalSidebar['profile']['route']))
            <a
                class="portal-profile {{ request()->routeIs($portalSidebar['profile']['active'] ?? $portalSidebar['profile']['route']) ? 'is-active' : '' }}"
                href="{{ route($portalSidebar['profile']['route']) }}"
                aria-label="{{ $portalSidebar['profile']['name'] }}, {{ $portalSidebar['profile']['role'] }}"
                @if (! empty($portalSidebar['width_toggle'])) title="{{ $portalSidebar['profile']['name'] }}, {{ $portalSidebar['profile']['role'] }}" @endif
                @if (request()->routeIs($portalSidebar['profile']['active'] ?? $portalSidebar['profile']['route'])) aria-current="page" @endif
            >
        @else
            <div
                class="portal-profile"
                role="group"
                aria-label="{{ $portalSidebar['profile']['name'] }}, {{ $portalSidebar['profile']['role'] }}"
                @if (! empty($portalSidebar['width_toggle'])) title="{{ $portalSidebar['profile']['name'] }}, {{ $portalSidebar['profile']['role'] }}" @endif
            >
        @endif
            <span class="portal-avatar" aria-hidden="true">{{ $portalSidebar['profile']['initials'] }}</span>
            <span class="portal-profile-text">
                <strong>{{ $portalSidebar['profile']['name'] }}</strong>
                <small>{{ $portalSidebar['profile']['role'] }}</small>
                @if (! empty($portalSidebar['profile']['detail']))
                    <small class="portal-profile-detail">{{ $portalSidebar['profile']['detail'] }}</small>
                @endif
            </span>
        @if (! empty($portalSidebar['profile']['route']))
            </a>
        @else
            </div>
        @endif

        <form class="portal-logout-form" method="POST" action="{{ route($portalSidebar['logout_route']) }}">
            @csrf
            <button class="portal-logout" type="submit" aria-label="Sign out of {{ $portalSidebar['portal_title'] }}" @if (! empty($portalSidebar['width_toggle'])) title="Sign out" @endif>
                @include('partials.icon', ['name' => 'logout'])
                <span>Sign out</span>
            </button>
        </form>
    </div>
</aside>
