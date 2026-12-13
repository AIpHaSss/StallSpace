@extends('market-staff.layouts.app')

@section('title', 'Rental Summary · '.$reservation->code)
@section('section', 'Reservations')
@section('heading', 'Rental Summary')
@section('subheading', $reservation->code.' · '.$reservation->vendor?->full_name)

@section('content')
    <div class="staff-vendor-actions" style="margin-bottom:16px;">
        <a class="staff-button staff-button-secondary" href="{{ route('market-staff.stall-verifications.index') }}">
            Back to stall verifications
        </a>
    </div>

    @include('partials.rental-summary', [
        'reservation' => $reservation,
        'baseStalls' => $baseStalls,
        'stallResponsibilities' => $stallResponsibilities,
        'additionalCharges' => $additionalCharges,
        'staffPortal' => true,
    ])

    @include('partials.rental-summary-review', [
        'reservation' => $reservation,
        'review' => $rentalSummaryReview,
        'staffPortal' => true,
    ])
@endsection
