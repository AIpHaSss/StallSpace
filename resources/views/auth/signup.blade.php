@extends('layouts.guest')
@section('title', 'Sign Up')
@section('content')
<section class="card">
    <h1>Sign Up</h1>
    <p class="sub">Secure your own stall and join StallSpace.</p>

    <form method="POST" action="{{ route('signup.store') }}">
        @csrf
        <div class="field">
            <label for="email">Work Email Address</label>
            <input id="email" name="email" type="email" placeholder="Enter your work email" value="{{ old('email') }}" required>
            @error('email')<p class="field-error">{{ $message }}</p>@enderror
        </div>
        <div class="field">
            <label for="password">Password</label>
            <div class="input-wrap">
                <input id="password" name="password" type="password" placeholder="Create a password" required>
                <button type="button" class="eye" data-toggle-password="password" aria-label="Show password">@include('partials.icon', ['name' => 'eye'])</button>
            </div>
            <p class="hint">Use at least 8 characters, a number and a symbol.</p>
            @error('password')<p class="field-error">{{ $message }}</p>@enderror
        </div>
        <div class="field">
            <label for="password_confirmation">Confirm Password</label>
            <div class="input-wrap">
                <input id="password_confirmation" name="password_confirmation" type="password" placeholder="Re-enter your password" required>
                <button type="button" class="eye" data-toggle-password="password_confirmation" aria-label="Show password">@include('partials.icon', ['name' => 'eye'])</button>
            </div>
        </div>
        <label style="display:flex;gap:8px;align-items:flex-start;font-weight:400;font-size:12px">
            <input type="checkbox" name="terms" value="1" style="margin-top:2px" @checked(old('terms'))>
            <span>I agree to the <strong>Terms of Service</strong> and <strong>Privacy Policy</strong>.</span>
        </label>
        @error('terms')<p class="field-error">{{ $message }}</p>@enderror
        <button type="submit" class="btn btn-primary btn-block" style="margin-top:16px">Sign Up</button>
    </form>

    <div class="card-links"><a href="{{ route('welcome') }}">Back</a></div>
</section>
@endsection
