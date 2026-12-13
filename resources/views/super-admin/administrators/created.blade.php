@extends('super-admin.layouts.app')

@section('title', 'Administrator Credentials')
@section('section', 'Administrator Management')
@section('heading', 'Administrator account created')
@section('subheading', 'Save these one-time credentials and share them securely with the administrator.')

@section('content')
    <section class="panel form-card">
        <p>The temporary password is shown only in this response. The administrator must change it at first sign-in.</p>

        <dl class="account-details">
            <div class="detail-item">
                <dt>Full name</dt>
                <dd>{{ $credentials['full_name'] }}</dd>
            </div>
            <div class="detail-item">
                <dt>Login ID</dt>
                <dd>{{ $credentials['login_id'] }}</dd>
            </div>
            <div class="detail-item">
                <dt>Username</dt>
                <dd>{{ $credentials['username'] }}</dd>
            </div>
            <div class="detail-item">
                <dt>Temporary password</dt>
                <dd><code>{{ $credentials['temporary_password'] }}</code></dd>
            </div>
        </dl>

        <div class="form-actions">
            <a class="button" href="{{ route('super-admin.administrators.show', $credentials['administrator_id']) }}">View administrator account</a>
            <a class="button secondary" href="{{ route('super-admin.administrators.index') }}">Back to accounts</a>
        </div>
    </section>
@endsection
