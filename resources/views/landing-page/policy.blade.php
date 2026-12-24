@extends('landing-page.plain')

@section('title', $t($key))
@if($draft || !$now || $old)
    @section('noindex', '1')
@endif

@section('body')
    <h1>{{ $t($key) }}</h1>
    @if($draft)
        <div class="flash" role="status">{{ $t('draft') }}</div>
    @elseif(!$now)
        <p>{{ $t('soon') }}</p>
        @if($whatsapp())<p><a class="btn" href="{{ $whatsapp() }}" rel="noopener">{{ $t('write') }}</a></p>@endif
    @elseif($old)
        <div class="flash">{{ $t('old', ['date' => $t->day($now['applies_on'])]) }} <a href="{{ url($page) }}">{{ $t('new') }}</a></div>
    @elseif($before)
        <div class="flash">{{ $t('applies', ['date' => $t->day($now['applies_on'])]) }} <a href="{{ url($page) }}?before=1">{{ $t('before') }}</a></div>
    @elseif(!empty($now['published_at']))
        <p class="note">{{ $t('published', ['date' => $t->day($now['published_at'])]) }}</p>
    @endif
    @if($now)
        <div @class(['cols' => $contents])>
            @if($contents)
                <nav class="toc" aria-label="{{ $t('on_page') }}"><b>{{ $t('on_page') }}</b>@foreach($contents as $id => $name)<a href="#{{ $id }}">{{ $name }}</a>@endforeach</nav>
            @endif
            <article class="text">{!! $text !!}</article>
        </div>
    @endif
@endsection
