@extends('super-admin.layouts.app')

@section('title', 'Administrator Details')
@section('section', 'Administrator Management')
@section('heading', 'Administrator Details')
@section('subheading', 'Account profile and related management activity.')

@section('content')
    @include('super-admin.administrators._feedback')

    <section class="panel">
        <div class="section-heading">
            <div>
                <h2>{{ $administrator->first_name }} {{ $administrator->last_name }}</h2>
                <p>Administrator ID {{ $administrator->admin_id }}</p>
            </div>
            <div class="row-actions">
                <a class="button secondary" href="{{ route('super-admin.administrators.edit', $administrator->admin_id) }}">Edit profile</a>
                <a class="button secondary" href="{{ route('super-admin.administrators.password.edit', $administrator->admin_id) }}">Reset password</a>
                <a class="button secondary" href="{{ route('super-admin.administrators.index') }}">Back to accounts</a>
            </div>
        </div>

        <dl class="account-details">
            <div class="detail-item">
                <dt>First name</dt>
                <dd>{{ $administrator->first_name }}</dd>
            </div>
            <div class="detail-item">
                <dt>Last name</dt>
                <dd>{{ $administrator->last_name }}</dd>
            </div>
            <div class="detail-item">
                <dt>Login ID</dt>
                <dd>{{ $administrator->loginId() }}</dd>
            </div>
            <div class="detail-item">
                <dt>Username</dt>
                <dd>{{ $administrator->username }}</dd>
            </div>
            <div class="detail-item">
                <dt>Account status</dt>
                <dd>
                    @if ($statusColumnAvailable)
                        <span class="account-status {{ $administrator->is_active ? 'active' : 'inactive' }}">
                            {{ $administrator->is_active ? 'Active' : 'Inactive' }}
                        </span>
                    @else
                        <span class="account-status pending">Migration required</span>
                    @endif
                </dd>
            </div>
            <div class="detail-item">
                <dt>Account created</dt>
                <dd>{{ $administrator->created_at?->format('M j, Y g:i A') ?? 'Not recorded' }}</dd>
            </div>
        </dl>

        @if ($statusColumnAvailable)
            <form method="POST"
                  action="{{ route('super-admin.administrators.status', $administrator->admin_id) }}"
                  data-loading
                  onsubmit="return confirm('{{ $administrator->is_active ? 'Deactivate' : 'Activate' }} this administrator account?')"
                  style="margin-top: 18px;">
                @csrf
                @method('PATCH')
                <input type="hidden" name="is_active" value="{{ $administrator->is_active ? 0 : 1 }}">
                <button class="button {{ $administrator->is_active ? 'danger' : '' }}" type="submit" data-loading-label="Updating...">
                    {{ $administrator->is_active ? 'Deactivate account' : 'Activate account' }}
                </button>
            </form>
        @else
            <p class="form-help" style="margin-top: 15px;">Run <code>php artisan migrate</code> to enable account status controls.</p>
        @endif
    </section>

    <section class="section-block">
        <div class="section-heading">
            <div>
                <h2>Account activity</h2>
                <p>Recent Super Admin actions recorded for this account.</p>
            </div>
        </div>
        <div class="panel">
            @if ($activities->isNotEmpty())
                <div class="activity-list">
                    @foreach ($activities as $activity)
                        <article class="activity-item">
                            <div>
                                <strong>{{ $activity['action'] }}</strong>
                                <small>{{ $activity['actorName'] }} · {{ $activity['actorType'] }}</small>
                            </div>
                            <p>{{ $activity['description'] }}</p>
                            <time>{{ $activity['createdAt']?->format('M j, Y g:i A') ?? 'Unknown date' }}</time>
                        </article>
                    @endforeach
                </div>
            @else
                <div class="empty-panel">
                    {{ $auditActivitiesAvailable ? 'No management activity is recorded for this account yet.' : 'Audit activity is not available.' }}
                </div>
            @endif
        </div>
    </section>
@endsection
