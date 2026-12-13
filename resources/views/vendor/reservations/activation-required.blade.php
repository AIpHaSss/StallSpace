@extends('layouts.vendor')

@section('title', 'Reservation Requests Not Yet Available')
@section('heading', 'Reservation Requests')

@section('content')
    <div class="vendor-page-intro">
        <p>Your account needs to become Active before you can access reservation requests.</p>
    </div>

    <section class="panel" aria-labelledby="reservation-activation-heading">
        <div class="alert alert-info" role="status">
            Reservation requests will be available once the Market Administrator has reviewed your required documents and your account status is Active.
        </div>

        <h2 id="reservation-activation-heading">What to do next</h2>
        <ol>
            <li>Submit all required documents from your Documents page.</li>
            <li>Wait for the Market Administrator to verify your submissions.</li>
            <li>Once your account is Active, Reservation Requests will become available in your portal.</li>
        </ol>

        <a class="btn btn-primary" href="{{ route('vendor.documents.index') }}">
            Go to Documents
        </a>
    </section>
@endsection
