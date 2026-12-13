<div
    class="portal-notification-widget"
    data-notification-widget
    data-unread-count="{{ $notificationBell['unreadCount'] }}"
    data-csrf-token="{{ csrf_token() }}"
>
    <button
        class="portal-notification-trigger"
        type="button"
        aria-label="{{ $notificationBell['unreadCount'] > 0 ? 'Notifications, '.$notificationBell['unreadCount'].' unread' : 'Notifications' }}"
        aria-haspopup="true"
        aria-expanded="false"
        aria-controls="portal-notification-dropdown"
        data-notification-trigger
    >
        @include('partials.icon', ['name' => 'bell'])
        <span
            class="portal-notification-indicator"
            data-notification-indicator
            aria-hidden="true"
            @if ($notificationBell['unreadCount'] === 0) hidden @endif
        ></span>
    </button>

    <section
        class="portal-notification-dropdown"
        id="portal-notification-dropdown"
        aria-label="Recent notifications"
        data-notification-dropdown
        hidden
    >
        <header class="portal-notification-dropdown-header">
            <div>
                <h2>Notifications</h2>
                <span data-notification-unread-label>
                    {{ $notificationBell['unreadCount'] }} unread
                </span>
            </div>
            @if ($notificationBell['unreadCount'] > 0)
                <form
                    method="POST"
                    action="{{ route($notificationBell['readAllRoute']) }}"
                    data-notification-mark-all
                >
                    @csrf
                    <button class="portal-notification-mark-all" type="submit" data-notification-mark-all-button>
                        Mark all as read
                    </button>
                </form>
            @endif
        </header>

        <p class="portal-notification-status" role="status" aria-live="polite" data-notification-status hidden></p>

        <ul class="portal-notification-dropdown-list">
            @forelse ($notificationBell['notifications'] as $notification)
                @php
                    $category = mb_strtolower($notification['category']);
                    $categoryIcon = match (true) {
                        str_contains($category, 'reservation') => 'calendar',
                        str_contains($category, 'payment') => 'chart',
                        str_contains($category, 'document') => 'clipboard',
                        str_contains($category, 'vendor'), str_contains($category, 'staff') => 'users',
                        default => 'info',
                    };
                @endphp
                <li
                    class="portal-notification-dropdown-item {{ $notification['is_read'] ? 'is-read' : 'is-unread' }}"
                    data-notification-item
                >
                    <a
                        class="portal-notification-dropdown-link"
                        href="{{ $notification['destination_url'] ?? $notificationBell['inboxUrl'] }}"
                        data-notification-read-url="{{ route($notificationBell['readRoute'], ['notificationId' => $notification['id']]) }}"
                    >
                        <span class="portal-notification-category-icon" aria-hidden="true">
                            @include('partials.icon', ['name' => $categoryIcon])
                        </span>
                        <span class="portal-notification-dropdown-copy">
                            <span class="portal-notification-dropdown-title">{{ $notification['title'] }}</span>
                            <span class="portal-notification-dropdown-message">{{ $notification['message'] }}</span>
                            <time datetime="{{ $notification['created_at']?->toIso8601String() ?? '' }}">
                                {{ $notification['created_at']?->diffForHumans() ?? 'Date unavailable' }}
                            </time>
                        </span>
                        <span class="portal-notification-item-indicator" aria-hidden="true"></span>
                        <span class="portal-notification-read-state" data-notification-read-state>
                            {{ $notification['is_read'] ? 'Read' : 'Unread' }}
                        </span>
                    </a>
                </li>
            @empty
                <li class="portal-notification-dropdown-empty">
                    You're all caught up. New notifications will appear here.
                </li>
            @endforelse
        </ul>

        <footer class="portal-notification-dropdown-footer">
            <a href="{{ $notificationBell['inboxUrl'] }}">View all notifications</a>
        </footer>
    </section>
</div>
