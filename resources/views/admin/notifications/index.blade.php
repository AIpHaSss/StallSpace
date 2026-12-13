@extends('layouts.admin')

@section('title', 'Notifications')
@section('section', 'Notifications')
@section('heading', 'Notifications')
@section('subheading', 'Updates and important information for your Market Administrator account.')

@section('content')
    @include('notifications.inbox-content')
@endsection
