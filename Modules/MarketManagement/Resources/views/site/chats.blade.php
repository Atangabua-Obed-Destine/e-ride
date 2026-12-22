@extends('marketmanagement::site._layout', ['nav' => 'chats'])

@section('title', $t['chats_title'])

@section('body')
<h1>{{ $t['chats_title'] }}</h1>
@if($chats->isEmpty())
    <div class="box"><p style="margin-top:0">{{ $t['no_chats'] }}</p><a class="btn" href="{{ $link('') }}">{{ $t['keep_shopping'] }}</a></div>
@else
    <div class="box" style="padding:0">
        @foreach($chats as $c)
            @php($cover = $c->item?->cover())
            <a href="{{ $link('messages/' . $c->id) }}" class="row">
                @if($cover)<img src="{{ $cover->url() }}" alt="">@else<span class="ph"></span>@endif
                <span style="flex:1;min-width:0">
                    <b style="display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">{{ $c->item?->title ?? $shop->name }}</b>
                    <span class="muted" style="display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">{{ $c->last_message ?? '' }}</span>
                </span>
                @if($c->buyer_unread)<span class="count-dot">{{ $c->buyer_unread }}</span>@endif
            </a>
        @endforeach
    </div>
@endif
<style>
.row{display:flex;gap:12px;align-items:center;padding:12px 16px;border-bottom:1px solid #E3E7E6;text-decoration:none}
.row:last-child{border-bottom:0}
.row img,.row .ph{width:48px;height:48px;border-radius:6px;object-fit:cover;background:#EEF1F0;flex:none;display:block}
.count-dot{background:#141417;color:#fff;border-radius:10px;padding:0 8px;font-size:12px;font-weight:700}
</style>
@endsection
