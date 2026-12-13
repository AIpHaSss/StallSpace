@extends('layouts.guest')
@section('title', 'Welcome')
@section('content')
<section class="card center vendor-auth-card vendor-auth-card-narrow vendor-auth-welcome">
    <h1>Welcome to StallSpace</h1>
    <p class="sub">Calapan City Public Market Vendor Portal</p>
    <div class="badge-circle">@include('partials.icon', ['name' => 'check'])</div>
    <h2>Vendor account access</h2>
    <p class="lead">Register for Administrator approval or sign in with a six-digit code sent to your registered email.</p>
    <a class="btn btn-primary btn-block" href="{{ route('vendor.login') }}">Sign in with email code</a>
    <a class="btn btn-outline btn-block" href="{{ route('vendor.register') }}">Register as a vendor</a>
</section>
@endsection
