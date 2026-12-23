{{-- Which cities a banner or an announcement is for. None chosen: everywhere. $chosen: ids. --}}
@php($cityOptions = collect(\Modules\ZoneManagement\Lib\Cities::all())->filter(fn($c) => $c['area_id'] === $c['id'] && in_array($c['status'], ['open', 'soon', 'preparing', 'paused'], true)))
@if($cityOptions->isNotEmpty())
    <label class="mb-2 form-label">{{ translate('Cities') }}</label>
    <select name="cities[]" class="{{ $class ?? 'js-select' }} cmn_focus" multiple="multiple" data-placeholder="{{ translate('Everywhere') }}">
        @foreach($cityOptions as $c)
            <option value="{{ $c['id'] }}" {{ in_array($c['id'], array_map('intval', (array)($chosen ?? [])), true) ? 'selected' : '' }}>{{ $c['name'] }}</option>
        @endforeach
    </select>
@endif
