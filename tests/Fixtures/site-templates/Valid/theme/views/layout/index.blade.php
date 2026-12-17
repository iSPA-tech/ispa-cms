<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <title>@yield('title', iSeo('brand'))</title>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        <x-theme-styles />
    </head>
    <body class="{{ theme_option('container') === 'full' ? 'w-full' : 'mx-auto max-w-7xl' }}">
        <x-widget-slot slot-key="site.header.before"></x-widget-slot>
        @include(config('ispa-cms.folder') . 'components.header')
        <main>@yield('content')</main>
    </body>
</html>
