@extends('super-admin.layouts.app')

@section('title', 'Rental Email Deliveries')
@section('section', 'System oversight')
@section('heading', 'Rental Email Deliveries')
@section('subheading', 'Inspect Vendor and Admin recipient deliveries and their current status.')

@section('content')
    @include('partials.rental-email-deliveries.index-content')
@endsection
