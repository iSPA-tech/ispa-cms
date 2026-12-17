{{-- Default theme layout, shared by the home and every module page (Content posts, categories, news): header with the
     main_menu group, the page content, footer with the footer_menu group. Pages fill @section('content'). The four
     standard site areas (StandardWidgetSiteAreas) sit around the header and the footer, so blocks placed in the admin
     "Khu vực chung" show on this theme too; an empty area renders nothing. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="scroll-smooth">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>@yield('title', iSeo('brand'))</title>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        <x-theme-styles />
        @component('components.seo')@endcomponent
        @stack('head')
    </head>
    <body class="flex min-h-dvh flex-col bg-white text-slate-900 antialiased">
        <x-widget-slot slot-key="site.header.before"></x-widget-slot>
        @include(config('ispa-cms.folder') . 'components.header')
        <x-widget-slot slot-key="site.header.after"></x-widget-slot>
        <main class="flex-1">
            @yield('content')
        </main>
        <x-widget-slot slot-key="site.footer.before"></x-widget-slot>
        @include(config('ispa-cms.folder') . 'components.footer')
        <x-widget-slot slot-key="site.footer.after"></x-widget-slot>
        @stack('end-script')
        @include('components.site-html-footer', ['consentAsked' => false])
    </body>
</html>
