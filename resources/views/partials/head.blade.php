<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />

<title>
    {{ filled($title ?? null) ? $title.' - '.config('app.name', 'Laravel') : config('app.name', 'Laravel') }}
</title>

@auth
    {{-- resources/js/badge.js: unread count on the tab and the app icon --}}
    <meta name="newsstand-unread" content="{{ route('reader.unread-count') }}">
@endauth
<meta name="theme-color" content="#047857">
<meta name="application-name" content="{{ config('app.name', 'Newsstand') }}">
<link rel="manifest" href="/site.webmanifest">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="{{ config('app.name', 'Newsstand') }}">
<meta name="apple-mobile-web-app-status-bar-style" content="default">

<link rel="icon" href="/favicon.ico" sizes="any">
<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">

@fonts

@vite(['resources/css/app.css', 'resources/js/app.js'])
@fluxAppearance
