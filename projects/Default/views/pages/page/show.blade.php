{{-- A Content page at its root address (`/lien-he`) or as the home page. Text, image and video blocks sit in a readable
     column; widget blocks are full width (a website template that overrides this view must keep them full width). A page
     that opens with a widget (a hero, for example) brings its own heading, so the title header shows only when the first
     block is not a widget. Older pages hold an HTML string instead of blocks. --}}
@extends(config('ispa-cms.folder') . 'layout.index')

@section('title', ($view->name ?? '') !== '' ? $view->name . ' | ' . iSeo('brand') : iSeo('brand'))

@section('content')
    <article data-page-view="page">
        @if (! is_array($view->content ?? null) || (($view->content[0]['type'] ?? null) !== 'widget'))
            <header class="mx-auto max-w-3xl px-4 pt-12 pb-6 sm:px-6">
                <h1 class="text-3xl font-bold tracking-tight text-balance break-words text-slate-900 sm:text-4xl">{{ $view->name ?? '' }}</h1>
                @if (! empty($view->description))
                    <p class="mt-5 text-lg/8 text-pretty text-slate-600">{{ $view->description }}</p>
                @endif
            </header>
        @endif

        @if (is_array($view->content ?? null))
            @component('components.page-content-view', [
                'content' => $view->content,
                'columnClass' => 'mx-auto max-w-3xl px-4 sm:px-6 prose prose-slate break-words',
            ])@endcomponent
        @else
            <div class="mx-auto max-w-3xl px-4 pb-20 sm:px-6 prose prose-slate break-words">{!! $view->content ?? '' !!}</div>
        @endif
    </article>
@endsection
