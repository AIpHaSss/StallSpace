@extends('super-admin.layouts.app')

@section('title', 'Notifications')
@section('section', 'Notifications')
@section('heading', 'Notifications')
@section('subheading', 'Updates and important information for your Super Admin account.')

@section('content')
    @include('notifications.inbox-content')
@endsection
