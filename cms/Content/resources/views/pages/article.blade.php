{{-- Module default article page, framed like the Default theme: the header's
     max-w-6xl column with a readable max-w-3xl text column on its left edge, a light hero for the title. The layout
     already wraps the page in <main>. Only classes the Default theme's own views use (its CSS build does not scan modules). --}}
@extends(config('ispa-cms.folder') . 'layout.index')

@section('content')
    <article data-blog-default="article">
        <header class="bg-gradient-to-b from-cyan-50 to-white">
            <div class="mx-auto max-w-6xl px-4 py-12 sm:px-6">
                <div class="max-w-3xl">
                    @php($category = $cate ?? null)
                    @php($date = $view->published_date ?? null)
                    @if ($category?->name || $date)
                        <p class="mb-2 text-sm text-slate-500">
                            @if ($category?->name)
                                <a href="{{ filled($category->slug ?? null) ? route('category.' . lang()->path, $category->slug) : '#' }}" class="font-semibold text-cyan-700 hover:text-cyan-800">{{ $category->name }}</a>@if ($date) · @endif
                            @endif
                            {{ $date?->format('d/m/Y') }}
                        </p>
                    @endif
                    <h1 class="text-3xl font-bold tracking-tight text-balance break-words text-slate-900 sm:text-4xl">{{ $view->name ?? '' }}</h1>
                    @if (!empty($view->description))
                        <p class="mt-5 text-lg/8 text-pretty text-slate-600">{{ $view->description }}</p>
                    @endif
                </div>
            </div>
        </header>

        <div class="mx-auto max-w-6xl px-4 pb-20 sm:px-6">
            <div class="max-w-3xl">
                @if (($view->image ?? null)?->url)
                    <img src="{{ $view->image->url }}" alt="{{ $view->name ?? '' }}" class="aspect-[16/9] w-full rounded-2xl object-cover">
                @endif
                {{-- The admin editor saves content as blocks (text, image, video, widget); older posts hold an HTML string. --}}
                <div class="prose prose-slate break-words mt-10 max-w-none">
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
