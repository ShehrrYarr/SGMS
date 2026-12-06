{{-- Sign-in card in a shop's own colours: its logo, name and brand colour (Settings › Appearance). --}}
@props(['tenant', 'heading', 'subtitle' => null])

@php
    $store = $tenant->store();
    $accent = $store->accent();
    $ink = $store->accentInk();
    $logo = $store->logoUrl();
    $initials = collect(preg_split('/\s+/', trim($tenant->name)))->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->implode('');
@endphp

<div class="card auth-card shop-auth" style="--shop-accent: {{ $accent }}; --shop-ink: {{ $ink }}">
    <div class="row g-0">
        <div class="col-lg-5 d-none d-lg-flex shop-auth__side p-5 flex-column justify-content-between">
            <div>
                <div class="shop-auth__logo">
                    @if ($logo)<img src="{{ $logo }}" alt="{{ $tenant->name }}">@else<span>{{ $initials }}</span>@endif
                </div>
                <h3 class="fw-semibold mt-4 mb-1">{{ $tenant->name }}</h3>
                <p class="shop-auth__muted mb-0">Staff sign in</p>
            </div>
            <div class="small shop-auth__muted position-relative" style="z-index:1">&copy; {{ date('Y') }} {{ $tenant->name }}</div>
        </div>
        <div class="col-lg-7">
            <div class="card-body p-4 p-sm-5">
                <div class="d-lg-none d-flex align-items-center gap-2 mb-4">
                    <span class="shop-auth__logo shop-auth__logo--sm">
                        @if ($logo)<img src="{{ $logo }}" alt="">@else<span>{{ $initials }}</span>@endif
                    </span>
                    <span class="fw-semibold">{{ $tenant->name }}</span>
                </div>
                <h4 class="fw-semibold mb-1">{{ $heading }}</h4>
                @if ($subtitle)<p class="text-muted mb-4">{{ $subtitle }}</p>@endif
                {{ $slot }}
            </div>
        </div>
    </div>
</div>
