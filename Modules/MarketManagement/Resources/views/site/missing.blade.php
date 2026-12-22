@extends('marketmanagement::site._layout')

@section('title', $t['not_found'])

@section('body')
<div class="box" style="max-width:520px;margin:20px auto;text-align:center">
    <h1>{{ $t['not_found'] }}</h1>
    <p class="muted">{{ $t['item_gone'] }}</p>
    <a class="btn" href="{{ $link('') }}">{{ $t['back_home'] }}</a>
</div>
@endsection
