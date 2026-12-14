@extends('layouts.admin')

@section('title', 'Archived Stall Details')
@section('section', 'Stall Management')
@section('heading', 'Archived stall details')
@section('subheading', 'This view preserves the existing stall record and its relationships.')

@section('content')

@if (session('success'))
    <div class="alert alert-success" style="margin-bottom: 15px;">
        {{ session('success') }}
    </div>
@endif

@error('stall')
    <div class="alert alert-danger" style="margin-bottom: 15px;">
        {{ $message }}
    </div>
@enderror

<div class="actions" style="margin-bottom: 15px;">
    <a class="btn btn-outline" href="{{ route('admin.stalls.archived') }}">Back to archived stalls</a>
</div>

<section class="panel">
    <div class="actions" style="justify-content:space-between; align-items:flex-start;">
        <div>
            <span class="pill pill-gray">Archived</span>
            <h2>{{ $stall->stall_number }}</h2>
        </div>
        <form
            method="POST"
            action="{{ route('admin.stalls.restore', $stall) }}"
            onsubmit="return confirm('Restore stall {{ $stall->stall_number }}? Its existing record and status will be preserved.');"
        >
            @csrf
            @method('PATCH')
            <button class="btn btn-primary" type="submit">Restore stall</button>
        </form>
    </div>

    <dl style="display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:12px;">
        <div><dt>Section</dt><dd>{{ $stall->stall_type ?? 'Not recorded' }}</dd></div>
        <div><dt>Location</dt><dd>{{ $stall->stall_location ?? 'Not recorded' }}</dd></div>
        <div><dt>Map ID</dt><dd>{{ $stall->map_id ?? 'Not recorded' }}</dd></div>
        <div><dt>Monthly rental</dt><dd>₱{{ number_format((float) ($stall->rental_price ?? 0), 2) }}</dd></div>
        <div><dt>Assigned Market Staff</dt><dd>{{ $stall->staff?->full_name ?? 'Not assigned' }}</dd></div>
        <div><dt>Stored stall status</dt><dd>{{ $stall->stall_status ?? 'Not recorded' }}</dd></div>
        <div>
            <dt>Archived at</dt>
            <dd>{{ $archiveEvent?->created_at?->format('M j, Y g:i A') ?? 'Time not recorded' }}</dd>
        </div>
        <div>
            <dt>Archived by</dt>
            <dd>{{ $archiveEvent?->actor_name ?? 'Not recorded' }}</dd>
        </div>
        <div><dt>Stall record ID</dt><dd>{{ $stall->stall_id }}</dd></div>
    </dl>

    @if (filled($stall->description))
        <div class="field">
            <label>Description</label>
            <p>{{ $stall->description }}</p>
        </div>
    @endif
</section>

@endsection
