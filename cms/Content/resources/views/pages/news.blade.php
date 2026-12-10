{{-- Module default news page, framed like the Default theme home: the same
     max-w-6xl column as the header and footer, a light hero with the title, then the home's post cards. The layout already
     wraps the page in <main>. Only classes the Default theme's own views use, since its CSS build does not scan modules. --}}
@extends(config('ispa-cms.folder') . 'layout.index')

@section('content')
    <div data-blog-default="news">
        <section class="bg-gradient-to-b from-cyan-50 to-white">
            <div class="mx-auto max-w-6xl px-4 py-12 sm:px-6">
                <h1 class="text-3xl font-bold tracking-tight text-balance break-words text-slate-900 sm:text-4xl">@lang('nav.a.posts')</h1>
            </div>
        </section>

        <section class="mx-auto max-w-6xl px-4 pb-20 sm:px-6">
            <div class="grid grid-cols-1 gap-x-8 gap-y-10 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($posts ?? [] as $p)
                    @php($url = route('article.' . lang()->path, ['slug' => $p->slug ?? ($p->slugs->first()->slug ?? ''), 'cate' => $p->category->slug ?? '']))
                    <article class="min-w-0">
                        <a href="{{ $url }}" class="block" tabindex="-1" aria-hidden="true">
                            @if ($p->image?->url)
                                <img src="{{ $p->image->url }}" alt="" loading="lazy" class="aspect-[16/9] w-full rounded-xl object-cover">
                            @else
                                <div class="aspect-[16/9] rounded-xl bg-gradient-to-br from-slate-100 to-slate-200"></div>
                            @endif
                        </a>
                        <p class="mt-4 text-sm text-slate-500">@if ($p->category?->name)<span class="font-semibold text-cyan-700">{{ $p->category->name }}</span> · @endif{{ $p->published_date?->format('d/m/Y') }}</p>
                        <h2 class="mt-1 text-lg font-semibold break-words text-slate-900"><a href="{{ $url }}" class="hover:text-cyan-700">{{ $p->name }}</a></h2>
                        @if (filled($p->description))
                            <p class="mt-2 line-clamp-3 text-sm/6 text-slate-600">{{ str(strip_tags((string) $p->description))->squish()->limit(180) }}</p>
                        @endif
                    </article>
                @endforeach
            </div>

            @if (!empty($links))
                <div class="mt-12">{!! $links !!}</div>
            @endif
        </section>
    </div>
@endsection
