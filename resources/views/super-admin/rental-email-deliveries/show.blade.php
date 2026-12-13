@extends('super-admin.layouts.app')

@section('title', 'Rental Email Delivery')
@section('section', 'System oversight')
@section('heading', 'Rental Email Delivery')
@section('subheading', 'Review the delivery history and deliberately resolve an unconfirmed outcome.')

@section('content')
    @include('partials.rental-email-deliveries.show-content')
@endsection
