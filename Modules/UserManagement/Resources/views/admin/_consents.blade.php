{{-- When this person agreed to the terms, and what they answered about offers and news. $person --}}
@php($agreed = \Modules\UserManagement\Lib\Consents::agreedOn($person->id))
<div class="fs-12 text-muted">
    {{ $agreed ? translate(key: 'Agreed to the terms on {date}', replace: ['date' => \Carbon\Carbon::parse($agreed->created_at)->format('d M Y H:i')]) : translate('Has not agreed to the terms yet') }}
    <br>{{ translate('Offers and news') }}: {{ $person->offers_ok === null ? translate('not asked yet') : ($person->offers_ok ? translate('yes') : translate('no')) }}
</div>
