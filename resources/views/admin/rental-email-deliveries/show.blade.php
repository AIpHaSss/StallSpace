@extends('layouts.admin')

@section('title', 'Rental Email Delivery')
@section('section', 'Rental & Financial Management')
@section('heading', 'Rental Email Delivery')
@section('subheading', 'Inspect a typed delivery record without exposing its internal payload.')

@section('content')
    @include('partials.rental-email-deliveries.show-content')
@endsection
