@if (session('success'))
    <div class="flash success" role="status">{{ session('success') }}</div>
@endif

@if (session('error'))
    <div class="flash error" role="alert">{{ session('error') }}</div>
@endif

@if ($errors->any())
    <div class="flash error" role="alert">
        <strong>Please correct the following:</strong>
        <ul>
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif
