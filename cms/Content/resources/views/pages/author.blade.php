{{-- Public author page (Content authors): photo, bio, then the posts the person wrote and translated, each list paginated
     on its own. Extends the active project layout; a project restyles it with
     projects/<Folder>/views/modules/content/pages/author.blade.php. Tailwind utilities only. --}}
@extends(config('ispa-cms.folder') . 'layout.index')

@section('seo-title', $author->name)
@section('seo-description', str(strip_tags((string) ($author->bio ?: __('content::text.authors.public.archive_title', ['name' => $author->name]))))->squish()->limit(160))
@section('seo-url', $canonical)
@section('seo-type', 'profile')
@if ($avatarUrl)
    @section('seo-image', $avatarUrl)
@endif
@if ($isEmpty)
    @push('seo')
        <meta name="robots" content="noindex, follow" />
    @endpush
@endif

@section('content')
    <div id="content" class="mx-auto max-w-5xl px-4 py-10 sm:px-6" data-content-author-page>
        <header class="flex flex-col gap-6 sm:flex-row sm:items-start">
            @if ($avatarUrl)
                <img src="{{ $avatarUrl }}" alt="{{ $author->name }}" class="h-28 w-28 shrink-0 rounded-full object-cover">
            @endif
            <div class="min-w-0">
                <h1 class="text-3xl font-bold break-words text-gray-900">{{ $author->name }}</h1>
                @if (filled($author->bio))
                    <div class="mt-3 text-base text-gray-700 whitespace-pre-line">{{ $author->bio }}</div>
                @endif
            </div>
        </header>

        @if ($isEmpty)
            <p class="mt-10 text-gray-600">{{ __('content::text.authors.public.empty') }}</p>
        @endif

        @foreach (['written' => 'content::text.authors.public.tab_author', 'translated' => 'content::text.authors.public.tab_translator'] as $list => $heading)
            @if ($$list->total() > 0)
                <section class="mt-10" aria-labelledby="author-{{ $list }}">
                    <h2 id="author-{{ $list }}" class="text-xl font-semibold text-gray-900">{{ __($heading) }} ({{ $$list->total() }})</h2>
                    <ul class="mt-4 divide-y divide-gray-200">
                        @foreach ($$list as $post)
                            @php($url = \Cms\Content\Http\Controllers\Website\AuthorArchiveController::postUrl($post))
                            <li class="py-4">
                                <h3 class="text-lg font-semibold break-words text-gray-900">
                                    @if ($url)
                                        <a href="{{ $url }}" class="hover:underline">{{ $post->name }}</a>
                                    @else
                                        {{ $post->name }}
                                    @endif
                                </h3>
                                <p class="mt-1 text-sm text-gray-500">
                                    @if ($post->category?->name){{ $post->category->name }} · @endif{{ $post->published_at?->format('d/m/Y') }}
                                </p>
                                @if (filled($post->description))
                                    <p class="mt-2 text-sm text-gray-600">{{ str(strip_tags((string) $post->description))->squish()->limit(200) }}</p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @if ($$list->hasPages())
                        <div class="mt-6">{{ $$list->onEachSide(1)->links() }}</div>
                    @endif
                </section>
            @endif
        @endforeach
    </div>
@endsection
