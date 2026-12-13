<section class="portal-notification-inbox">
    <header class="portal-notification-inbox-header">
        <div>
            <h2>Inbox</h2>
            <p>{{ $notifications->total() }} notification(s) &middot; {{ $unreadNotificationCount }} unread</p>
        </div>

        @if ($unreadNotificationCount > 0)
            <form method="POST" action="{{ route($readAllRoute) }}">
                @csrf
                <button class="portal-notification-button" type="submit">Mark all as read</button>
            </form>
        @endif
    </header>

    <div class="portal-notification-list">
        @forelse ($notifications as $notification)
            <article class="portal-notification-item {{ $notification['is_read'] ? '' : 'is-unread' }}">
                <div class="portal-notification-item-heading">
                    <strong>{{ $notification['title'] }}</strong>
                    <span class="portal-notification-category">{{ $notification['category'] }}</span>
                </div>

                <p class="portal-notification-message">{{ $notification['message'] }}</p>

                <div class="portal-notification-item-footer">
                    <div class="portal-notification-reference">
                        @if ($notification['destination_url'])
                            <a href="{{ $notification['destination_url'] }}">
                                {{ $notification['reference'] ?? 'View related record' }}
                            </a>
                        @elseif ($notification['reference'])
                            <span>{{ $notification['reference'] }}</span>
                        @endif

                        <time datetime="{{ $notification['created_at']?->toIso8601String() }}">
                            {{ $notification['created_at']?->format('M d, Y g:i A') ?? 'Date unavailable' }}
                        </time>
                    </div>

                    @if (! $notification['is_read'])
                        <form method="POST" action="{{ route($readRoute, $notification['id']) }}">
                            @csrf
                            <button class="portal-notification-button portal-notification-button-secondary" type="submit">
                                Mark as read
                            </button>
                        </form>
                    @else
                        <span class="portal-notification-read-status">Read</span>
                    @endif
                </div>
            </article>
        @empty
            <p class="portal-notification-empty">
                Your notifications will appear here when available.
            </p>
        @endforelse
    </div>

    <div class="portal-notification-pagination">
        {{ $notifications->links('vendor.pagination.stallspace', ['recordLabel' => 'notifications']) }}
    </div>
</section>
