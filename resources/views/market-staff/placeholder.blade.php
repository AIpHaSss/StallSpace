@extends('market-staff.layouts.app')

@section('title', $sectionTitle)
@section('section', $sectionTitle)
@section('heading', $sectionTitle)
@section('subheading', 'This area is part of the Market Staff portal.')

@section('content')
    <section class="staff-placeholder">
        <div class="staff-placeholder-icon" aria-hidden="true">
            @include('partials.icon', ['name' => 'info'])
        </div>
        <h2>{{ $sectionTitle }} will be available in a later phase</h2>
        <p>
            This module is not active yet. No records or actions are available here at this time.
            Your access remains limited to the dashboard and profile features currently implemented.
        </p>
        <a class="staff-button staff-button-secondary" href="{{ route('market-staff.dashboard') }}">
            Return to dashboard
        </a>
    </section>
@endsection
