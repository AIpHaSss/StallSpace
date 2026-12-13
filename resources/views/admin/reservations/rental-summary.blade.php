@extends('layouts.admin')

@section('title', 'Rental Summary · '.$reservation->code)
@section('section', 'Reservation Management')
@section('heading', 'Rental Summary')
@section('subheading', $reservation->code.' · '.$reservation->vendor?->full_name)
@section('back')
    <a class="back-link" href="{{ route('admin.reservations.show', $reservation) }}">← Back to reservation</a>
@endsection

@section('content')
    @include('partials.rental-summary', [
        'reservation' => $reservation,
        'baseStalls' => $baseStalls,
        'stallResponsibilities' => $stallResponsibilities,
        'additionalCharges' => $additionalCharges,
        'staffPortal' => false,
    ])

    @include('partials.rental-summary-review', [
        'reservation' => $reservation,
        'review' => $rentalSummaryReview,
        'staffPortal' => false,
    ])
@endsection
