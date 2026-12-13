@extends('layouts.admin')

@section('title', 'Rental Email Deliveries')
@section('section', 'Rental & Financial Management')
@section('heading', 'Rental Email Deliveries')
@section('subheading', 'Inspect delivery status and review ambiguous Vendor or Admin recipient emails.')

@section('content')
    @include('partials.rental-email-deliveries.index-content')
@endsection
