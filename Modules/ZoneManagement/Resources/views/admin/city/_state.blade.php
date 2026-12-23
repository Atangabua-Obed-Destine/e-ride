{{-- The state of a city, in words. $state --}}
@php($cityStates = ['open' => ['Open', 'bg-success'], 'paused' => ['Paused', 'bg-warning text-dark'], 'soon' => ['Coming soon', 'bg-info text-dark'], 'preparing' => ['Being prepared', 'bg-secondary'], 'listed' => ['Not started', 'bg-light text-dark']])
<span class="badge {{ $cityStates[$state][1] ?? 'bg-light text-dark' }}">{{ translate($cityStates[$state][0] ?? $state) }}</span>
