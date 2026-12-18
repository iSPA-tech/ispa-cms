{{-- Post byline (Content authors): names link to the author page; a student without public consent shows as plain text. --}}
<p class="text-sm text-gray-600" data-content-author-byline>
    @foreach (['authors' => 'content::text.authors.public.byline_author', 'translators' => 'content::text.authors.public.byline_translator'] as $group => $label)
        @if ($byline[$group] !== [])
            @if ($group === 'translators' && $byline['authors'] !== [])
                <span aria-hidden="true"> · </span>
            @endif
            <span class="font-semibold">{{ __($label) }}:</span>
            @foreach ($byline[$group] as $person)
                @if ($person['url'])
                    <a href="{{ $person['url'] }}" class="underline hover:no-underline">{{ $person['name'] }}</a>@else<span>{{ $person['name'] }}</span>@endif{{ $loop->last ? '' : ',' }}
            @endforeach
        @endif
    @endforeach
</p>
