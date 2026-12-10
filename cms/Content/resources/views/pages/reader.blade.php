{{-- Module default reader page, framed like the Default theme: the header's
     max-w-6xl column with a readable max-w-3xl text column on its left edge, a light hero for the title. The layout
     already wraps the page in <main>. Only classes the Default theme's own views use (its CSS build does not scan modules). --}}
@extends(config('ispa-cms.folder') . 'layout.index')

@section('content')
    <article data-blog-default="reader">
        <header class="bg-gradient-to-b from-cyan-50 to-white">
            <div class="mx-auto max-w-6xl px-4 py-12 sm:px-6">
                <div class="max-w-3xl">
                    <h1 class="text-3xl font-bold tracking-tight text-balance break-words text-slate-900 sm:text-4xl">{{ $view->name ?? '' }}</h1>
                    @if (!empty($view->description))
                        <p class="mt-5 text-lg/8 text-pretty text-slate-600">{{ $view->description }}</p>
                    @endif
                </div>
            </div>
        </header>

        <div class="mx-auto max-w-6xl px-4 pb-20 sm:px-6">
            <div class="max-w-3xl">
                {{-- The admin editor saves content as blocks (text, image, video, widget); older posts hold an HTML string. --}}
                <div class="prose prose-slate break-words max-w-none">
                    @if (is_array($view->content ?? null))
                        @include('components.contents-view', ['content' => $view->content])
                    @else
                        {!! $view->content ?? '' !!}
                    @endif
                </div>
            </div>
        </div>
    </article>
@endsection
