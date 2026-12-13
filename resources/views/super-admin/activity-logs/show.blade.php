@extends('super-admin.layouts.app')

@section('title', 'Activity Details')
@section('section', 'System oversight')
@section('heading', 'Activity Details')
@section('subheading', 'Read-only details for the selected audit record.')

@section('content')
    <div class="admin-toolbar">
        <a class="button secondary" href="{{ route('super-admin.activity-logs.index', request()->query()) }}">Back to Activity Logs</a>
    </div>

    <section class="panel form-card" aria-labelledby="activity-details-heading">
        <div class="section-heading">
            <div>
                <h2 id="activity-details-heading">Audit record #{{ $activity->audit_id }}</h2>
                <p>These details are read-only and come from the existing audit log.</p>
            </div>
            <span class="account-status active">Read only</span>
        </div>

        <dl class="account-details">
            <div class="detail-item">
                <dt>Audit ID</dt>
                <dd>{{ $activity->audit_id }}</dd>
            </div>
            <div class="detail-item">
                <dt>Actor name</dt>
                <dd>{{ $actorName ?: 'Not recorded' }}</dd>
            </div>
            <div class="detail-item">
                <dt>Actor type</dt>
                <dd>{{ $actorType }}</dd>
            </div>
            <div class="detail-item">
                <dt>Actor ID</dt>
                <dd>{{ $activity->actor_id ?? 'Not available' }}</dd>
            </div>
            <div class="detail-item">
                <dt>Username</dt>
                <dd>{{ $username ?: 'Not recorded' }}</dd>
            </div>
            <div class="detail-item">
                <dt>Module</dt>
                <dd>{{ $activity->module }}</dd>
            </div>
            <div class="detail-item">
                <dt>Action</dt>
                <dd>{{ \Illuminate\Support\Str::headline($activity->action) }}</dd>
            </div>
            <div class="detail-item">
                <dt>Affected record ID</dt>
                <dd>{{ $affectedRecordId ?: 'Not available' }}</dd>
            </div>
            <div class="detail-item">
                <dt>IP address</dt>
                <dd>{{ $activity->ip_address ?: 'Not recorded' }}</dd>
            </div>
            <div class="detail-item">
                <dt>Exact timestamp</dt>
                <dd>{{ $activity->created_at?->format('Y-m-d H:i:s T') ?? 'Not recorded' }}</dd>
            </div>
            <div class="detail-item form-field full">
                <dt>Description</dt>
                <dd>{{ $description ?: 'No description was recorded.' }}</dd>
            </div>
            <div class="detail-item form-field full">
                <dt>User agent</dt>
                <dd>{{ $userAgent ?: 'Not recorded' }}</dd>
            </div>
        </dl>
    </section>
@endsection
