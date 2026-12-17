@extends(config('ispa-cms.folder') . 'layout.index')
@section('content')
    @foreach ($blocks as $block)
        <div class="w-full">{!! $block['html'] !!}</div>
    @endforeach
    @if (request()->routeIs('home'))
        <p>{{ __('theme::x') }}</p>
    @endif
@endsection
