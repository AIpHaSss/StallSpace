<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Super Admin Sign In · StallSpace</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    @vite(['resources/css/design-tokens.css'])
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px; color: var(--color-text-primary); background: radial-gradient(circle at 15% 15%, var(--color-secondary), transparent 38%), linear-gradient(145deg, #102720, var(--color-primary)); font: 15px/1.5 "DM Sans", system-ui, sans-serif; }
        .card { width: min(100%, 440px); padding: 40px; border: 1px solid rgba(255,255,255,.55); border-radius: 22px; background: var(--color-surface); box-shadow: 0 24px 70px rgba(0,0,0,.3); }
        .brand { display: flex; align-items: center; gap: 12px; margin-bottom: 30px; }
        .brand strong { display: block; font-size: 17px; }
        .brand span { display: block; color: var(--color-text-secondary); font-size: 12px; }
        .portal-label { display: inline-flex; align-items: center; max-width: 100%; margin-bottom: 16px; padding: 4px 10px; border: 1px solid var(--color-border); border-radius: 999px; color: var(--color-success-text); background: var(--color-success-background); font-size: 11px; font-weight: 700; text-align: center; }
        h1 { margin: 0; color: var(--color-primary); font-size: 27px; letter-spacing: -.03em; }
        .intro { margin: 5px 0 25px; color: var(--color-text-secondary); font-size: 13px; }
        label { display: block; margin-bottom: 6px; font-size: 12px; font-weight: 700; }
        input { width: 100%; padding: 12px 13px; border: 1px solid var(--color-border); border-radius: 9px; color: var(--color-text-primary); background: var(--color-surface); font: inherit; outline: none; }
        input:focus { border-color: var(--color-focus-border); box-shadow: 0 0 0 3px var(--color-focus-ring); }
        .field { margin-bottom: 17px; }
        .error { margin: 6px 0 0; color: var(--color-danger-text); font-size: 12px; font-weight: 600; }
        .alert { margin-bottom: 16px; padding: 11px 13px; border-radius: 8px; color: var(--color-danger-text); background: var(--color-danger-background); font-size: 13px; }
        button { width: 100%; margin-top: 5px; padding: 12px; border: 0; border-radius: 9px; color: var(--color-button-primary-text); background: var(--color-button-primary-background); font: inherit; font-weight: 700; cursor: pointer; }
        button:hover { background: var(--color-button-primary-hover); }
        .foot { margin: 20px 0 0; color: var(--color-text-secondary); font-size: 11px; text-align: center; }
        @media (max-width: 480px) { .card { padding: 30px 24px; } }
    </style>
</head>
<body>
    <main class="card">
        <div class="brand">
            @include('partials.logo', ['size' => 40])
            <div><strong>StallSpace</strong><span>Calapan City Public Market</span></div>
        </div>

        <p class="portal-label">Super Admin Portal</p>
        <h1>Super Admin sign in</h1>
        <p class="intro">Access system-wide administration.</p>

        @if ($errors->any())
            <div class="alert" role="alert">Sign in failed. Check your details or try again later.</div>
        @endif

        <form method="POST" action="{{ route('super-admin.login.submit') }}">
            @csrf
            <div class="field">
                <label for="login_id">Login ID</label>
                <input id="login_id" name="login_id" type="text" value="{{ old('login_id') }}" placeholder="SA-0001" autocomplete="username" maxlength="13" required autofocus>
                @error('login_id')<p class="error">{{ $message }}</p>@enderror
            </div>
            <div class="field">
                <label for="password">Password</label>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
                @error('password')<p class="error">{{ $message }}</p>@enderror
            </div>
            <button type="submit">Sign in securely</button>
        </form>

        <p class="foot">Restricted system access · Authorized Super Administrators only</p>
    </main>
</body>
</html>
