@props([
    'workspace',
    'name',
    'description',
    'mark',
])

<section class="portal-welcome" aria-label="{{ $workspace }}">
    <div class="portal-welcome__content">
        <p class="portal-welcome__eyebrow">{{ $workspace }}</p>
        <h2 class="portal-welcome__title">Welcome, {{ $name }}</h2>
        <p class="portal-welcome__description">{{ $description }}</p>
        @if (isset($meta) && trim((string) $meta) !== '')
            <p class="portal-welcome__meta">{{ $meta }}</p>
        @endif
    </div>

    <div class="portal-welcome__side">
        @if (isset($aside))
            {{ $aside }}
        @endif
        <span class="portal-welcome__mark" aria-hidden="true">{{ $mark }}</span>
    </div>
</section>
