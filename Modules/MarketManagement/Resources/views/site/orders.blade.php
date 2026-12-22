@extends('marketmanagement::site._layout', ['nav' => 'orders'])

@section('title', $t['orders_title'])

@section('body')
<h1>{{ $t['orders_title'] }}</h1>
@if($orders->isEmpty())
    <div class="box"><p style="margin-top:0">{{ $t['no_orders'] }}</p><a class="btn" href="{{ $link('') }}">{{ $t['keep_shopping'] }}</a></div>
@else
    <div class="box" style="padding:0">
        @foreach($orders as $o)
            <a href="{{ $link('orders/' . $o->code) }}" class="row">
                <span style="min-width:0">
                    <b>{{ str_replace(':code', $o->code, $t['order']) }}</b>
                    <span class="muted" style="display:block">{{ $o->created_at->timezone(date_default_timezone_get())->format('d/m/Y H:i') }} · {{ $o->lines->first()?->title }}{{ $o->lines->count() > 1 ? ' +' . ($o->lines->count() - 1) : '' }}</span>
                </span>
                <span style="text-align:right">
                    <span class="st st-{{ $o->status }}">{{ str_replace(':shop', $shop->name, $t['st_' . $o->status] ?? $o->status) }}</span>
                    <span class="price" style="display:block">{{ getCurrencyFormat($o->confirmed_total ?? $o->requested_total) }}</span>
                </span>
            </a>
        @endforeach
    </div>
@endif
<style>
.row{display:flex;justify-content:space-between;gap:12px;padding:14px 16px;border-bottom:1px solid #E3E7E6;text-decoration:none}
.row:last-child{border-bottom:0}
.row:hover{background:#FAFBFB}
.st{display:inline-block;font-size:12px;font-weight:700;border-radius:6px;padding:2px 8px;background:#EEF1F0}
.st-requested,.st-changes{background:#FFF6E8;color:#8A4B0B}
.st-confirmed,.st-ready,.st-on_the_way{background:#E8EEFE;color:#1D4ED8}
.st-completed{background:#E7F6EC;color:#14532D}
.st-declined,.st-expired,.st-cancelled{background:#F1F1F1;color:#5F6B69}
</style>
@endsection
