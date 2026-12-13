@extends('layouts.guest')
@section('title', 'Market Administrator Sign In')
@section('content')
<section class="card">
    <h1>Market Administrator Sign In</h1>
    <p class="sub">Sign In to continue <strong>StallSpace</strong></p>

    <form method="POST" action="{{ route('admin.login.submit') }}">
        @csrf
        <div class="field">
            <label for="login_id">Login ID</label>
            <input id="login_id" name="login_id" type="text" placeholder="ADM-0001" value="{{ old('login_id') }}" autocomplete="username" maxlength="14" required autofocus>
            @error('login_id')<p class="field-error">{{ $message }}</p>@enderror
        </div>
        <div class="field" style="margin-bottom:6px">
            <label for="password">Password</label>
            <div class="input-wrap">
                <input id="password" name="password" type="password" placeholder="Enter your Password" autocomplete="current-password" required>
                <button type="button" class="eye" data-toggle-password="password" aria-label="Show password">@include('partials.icon', ['name' => 'eye'])</button>
            </div>
            @error('password')<p class="field-error">{{ $message }}</p>@enderror
        </div>
        <div class="forgot">Forgot Password? Ask the system owner to reset it.</div>
        <button type="submit" class="btn btn-primary btn-block" style="margin-top:22px">Sign In</button>
    </form>
</section>
@endsection
