@php($c = $it->cover())
<a class="card" href="{{ $link('i/' . $it->code) }}">
    @if($c)<img src="{{ $c->url() }}" alt="{{ $it->title }}" loading="lazy">@else<div class="ph"></div>@endif
    <div class="in">
        <div class="t">{{ $it->title }}</div>
        <div class="price">{{ $it->isService() && ($it->isQuoteOnly() || $it->price === null) ? $t['ask_quote'] : ($it->price !== null ? getCurrencyFormat($it->price) : $t['ask_price']) }}</div>
        @if($it->status === 'sold_out')<div class="muted">{{ $t['sold_out'] }}</div>@endif
    </div>
</a>
