@extends('layouts.vendor')

@section('title', 'My Account')
@section('heading', 'My Account')

@section('content')
    <section class="panel">
        <div class="panel-head">
            <h3>Vendor profile</h3>
            <span class="pill {{ ['Active' => 'pill-green', 'Pending' => 'pill-yellow', 'Inactive' => 'pill-gray'][$vendor->status] ?? 'pill-gray' }}">
                {{ $vendor->status }}
            </span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <tbody>
                    <tr><th>Vendor</th><td>{{ $vendor->full_name }}</td></tr>
                    <tr><th>Business name</th><td>{{ $vendor->business_name }}</td></tr>
                    <tr><th>Business type</th><td>{{ $vendor->business_type ?: 'Not provided' }}</td></tr>
                    <tr><th>Account email</th><td>{{ $vendor->account?->email ?? $vendor->email ?? 'Not provided' }}</td></tr>
                    <tr><th>Mobile number</th><td>{{ $vendor->contact_number ?: 'Not provided' }}</td></tr>
                    <tr><th>Address</th><td>{{ $vendor->address ?: 'Not provided' }}</td></tr>
                </tbody>
            </table>
        </div>
        <p class="hint">Profile changes are managed by the market administration. Contact the market office if any information needs correction.</p>
    </section>
@endsection
