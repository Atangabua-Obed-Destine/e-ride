@extends('marketmanagement::site._layout')

@section('title', $mode === 'register' ? $t['register_title'] : $t['signin_title'])

@section('body')
<div class="box" style="max-width:440px;margin:10px auto">
    @if($mode === 'register')
        <h1>{{ $t['register_title'] }}</h1>
        <p class="muted" style="margin-top:0">{{ $t['register_note'] }}</p>
        @if($errors->any())<div class="flash err" role="alert">{{ $errors->first() }}</div>@endif
        <form method="post" action="{{ $link('register') }}">@csrf
            <input type="hidden" name="next" value="{{ $next }}">
            <label class="f" for="name">{{ $t['name'] }}</label>
            <input id="name" type="text" name="name" value="{{ old('name') }}" required minlength="3" maxlength="120" autocomplete="name">
            <label class="f" for="phone">{{ $t['phone'] }}</label>
            <input id="phone" type="tel" name="phone" value="{{ old('phone') }}" required maxlength="30" autocomplete="tel" placeholder="6 77 12 34 56">
            <label class="f" for="password">{{ $t['password'] }}</label>
            <input id="password" type="password" name="password" required minlength="8" maxlength="100" autocomplete="new-password">
            <p class="muted" style="margin:4px 0 0">{{ $t['password_hint'] }}</p>
            @include('partials.consent-boxes', ['lang' => $t['lang']])
            <button class="btn wide" type="submit" style="margin-top:16px">{{ $t['create'] }}</button>
        </form>
        <p style="text-align:center;margin-bottom:0">{{ $t['have_account'] }} <a href="{{ $link('signin', ['next' => $next]) }}"><b>{{ $t['sign_in'] }}</b></a></p>
    @else
        <h1>{{ $t['signin_title'] }}</h1>
        <p class="muted" style="margin-top:0">{{ $t['signin_note'] }}</p>
        @if($errors->any())<div class="flash err" role="alert">{{ $errors->first() }}</div>@endif
        <form method="post" action="{{ $link('signin') }}">@csrf
            <input type="hidden" name="next" value="{{ $next }}">
            <label class="f" for="phone">{{ $t['phone'] }}</label>
            <input id="phone" type="tel" name="phone" value="{{ old('phone') }}" required maxlength="30" autocomplete="tel" placeholder="6 77 12 34 56">
            <label class="f" for="password">{{ $t['password'] }}</label>
            <input id="password" type="password" name="password" required maxlength="100" autocomplete="current-password">
            <button class="btn wide" type="submit" style="margin-top:16px">{{ $t['sign_in'] }}</button>
        </form>
        <p style="text-align:center;margin-bottom:0">{{ $t['no_account'] }} <a href="{{ $link('register', ['next' => $next]) }}"><b>{{ $t['create'] }}</b></a></p>
    @endif
</div>
@endsection
