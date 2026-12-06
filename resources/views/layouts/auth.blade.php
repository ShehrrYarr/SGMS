{{-- Guest layout for the three login screens. Expects $title; optional $heading, $tagline. --}}
<!DOCTYPE html>
<html @include('layouts.partials.html-attributes') data-layout-locked>
<head>
    {{-- Shop sign-in pages (staff, customers) carry the shop's name; the platform admin page says SGMS. --}}
    @include('layouts.partials.head', ['brand' => tenant()?->name])
</head>
<body>
    <div class="auth-shell">
        {{ $slot }}
    </div>
    @include('layouts.partials.flash')
</body>
</html>
