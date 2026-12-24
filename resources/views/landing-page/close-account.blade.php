@extends('landing-page.plain')

@section('title', $t('c_title'))

@section('body')
@php
    $erase = $closing['mode'] === \Modules\UserManagement\Service\AccountClosing::ERASE;
    $what = $erase ? [$t('c_now'), $closing['days'] > 0 ? $t('c_days', ['n' => $closing['days']]) : $t('c_day0'), $t('c_gone'), $t('c_kept')] : [$t('c_now'), $t('c_hide')];
@endphp
<div class="text">
@if($step === 'done')
    <h1>{{ $t('c_done') }}</h1>
    <p>{{ $closure->erase_on ? $t('c_done_erase', ['date' => $t->day($closure->erase_on)]) : $t('c_done_hide') }}</p>
    <div class="row">
        @if($whatsapp())<a class="btn line" href="{{ $whatsapp() }}" rel="noopener">{{ $t('write') }}</a>@endif
        <a class="btn line" href="{{ url('/') }}">{{ $t('home') }}</a>
    </div>
@elseif($step === 'sure')
    <h1>{{ $t('c_sure') }}</h1>
    <p><b>{{ $user->first_name }}</b>, {{ $user->phone }}, {{ $user->user_type === DRIVER ? $t('c_driver') : $t('c_customer') }}</p>
    @if($info['stops'])
        <div class="flash bad" role="alert"><b>{{ $t('c_stops') }}</b><ul style="margin:6px 0 0">@foreach($info['stops'] as $x)<li>{{ $x }}</li>@endforeach</ul></div>
    @else
        @if($info['notes'])<div class="flash"><b>{{ $t('c_notes') }}</b><ul style="margin:6px 0 0">@foreach($info['notes'] as $x)<li>{{ $x }}</li>@endforeach</ul></div>@endif
        <ul>@foreach($what as $x)<li>{{ $x }}</li>@endforeach</ul>
    @endif
    <form method="post" action="{{ route('close-account.close') }}" class="row">@csrf
        @if(!$info['stops'])<button class="btn" name="sure" value="1">{{ $t('c_yes') }}</button>@endif
        <button class="btn line" name="sure" value="0">{{ $t('c_no') }}</button>
    </form>
@else
    <h1>{{ $t('c_title') }}</h1>
    <p class="note">{{ $t('c_lead') }}</p>
    @if($errors->any())<div class="flash bad" role="alert">{{ $errors->first() }}</div>@endif
    <div class="card">
        <form method="post" action="{{ route('close-account.check') }}">@csrf
            <b>{{ $t('c_which') }}</b>
            <label class="pick"><input type="radio" name="type" value="customer" @checked(old('type', 'customer') === 'customer')> {{ $t('c_customer') }}</label>
            <label class="pick"><input type="radio" name="type" value="driver" @checked(old('type') === 'driver')> {{ $t('c_driver') }}</label>
            <label class="f" for="phone">{{ $t('c_phone') }}</label>
            <input id="phone" type="tel" name="phone" value="{{ old('phone') }}" required maxlength="30" autocomplete="tel" placeholder="6 77 12 34 56">
            <label class="f" for="password">{{ $t('c_password') }}</label>
            <input id="password" type="password" name="password" required maxlength="100" autocomplete="current-password">
            <div class="row"><button class="btn">{{ $t('c_go') }}</button></div>
        </form>
        @if($whatsapp())<p style="margin:16px 0 0">{{ $t('c_lost') }} <a href="{{ $whatsapp($t('c_wa')) }}" rel="noopener">{{ $t('write') }}</a></p>@endif
    </div>
    <h2>{{ $t('c_first') }}</h2>
    <ul><li>{{ $t('c_finish') }}</li><li>{{ $t('c_earn') }}</li></ul>
    <h2>{{ $t('c_what') }}</h2>
    <ul>@foreach($what as $x)<li>{{ $x }}</li>@endforeach</ul>
@endif
</div>
@endsection
