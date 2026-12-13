@extends('market-staff.layouts.app')

@section('title', 'Notifications')
@section('section', 'Notifications')
@section('heading', 'Notifications')
@section('subheading', 'Updates and important information for your Market Staff account.')

@section('content')
    <section class="staff-panel">
        <div class="staff-section-heading">
            <div>
                <h2>Your inbox</h2>
                <p>{{ $notifications->total() }} notification(s) &middot; {{ $unreadNotificationCount }} unread</p>
            </div>
            @if ($unreadNotificationCount > 0)
                <form method="POST" action="{{ route('market-staff.notifications.read-all') }}">
                    @csrf
                    <button class="staff-button staff-button-secondary" type="submit">Mark all as read</button>
                </form>
            @endif
        </div>

        <div class="staff-table-wrap">
            <table class="staff-table">
                <thead>
                    <tr>
                        <th scope="col">Date</th>
                        <th scope="col">Notification</th>
                        <th scope="col">Related record</th>
                        <th scope="col">Status</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($notifications as $notification)
                        <tr>
                            <td>{{ $notification['created_at']?->format('M d, Y g:i A') ?? 'Date unavailable' }}</td>
                            <td>
                                @if (! $notification['is_read'])
                                    <span class="staff-table-strong">{{ $notification['title'] }}</span>
                                @else
                                    {{ $notification['title'] }}
                                @endif
                                <small>{{ $notification['message'] }}</small>
                            </td>
                            <td>
                                @if ($notification['destination_url'])
                                    <a href="{{ $notification['destination_url'] }}">
                                        {{ $notification['reference'] ?? 'View related record' }}
                                    </a>
                                @else
                                    {{ $notification['reference'] ?? 'Not available' }}
                                @endif
                            </td>
                            <td>
                                @if ($notification['is_read'])
                                    <span class="staff-status staff-status-completed">Read</span>
                                @else
                                    <span class="staff-status staff-status-pending">Unread</span>
                                @endif
                            </td>
                            <td>
                                @if (! $notification['is_read'])
                                    <form
                                        method="POST"
                                        action="{{ route('market-staff.notifications.read', $notification['id']) }}"
                                    >
                                        @csrf
                                        <button class="staff-button staff-button-secondary" type="submit">
                                            Mark as read
                                        </button>
                                    </form>
                                @else
                                    <span aria-hidden="true">-</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="staff-empty-cell">
                                Your notifications will appear here when available.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $notifications->links('vendor.pagination.stallspace', ['recordLabel' => 'notifications']) }}
    </section>
@endsection
