{{-- Top bar: which city this panel shows. A manager of one city sees its name; others choose. --}}
@php($cityChoices = \Modules\ZoneManagement\Lib\AdminCity::choices(auth()->user()))
@php($cityOnly = \Modules\ZoneManagement\Lib\AdminCity::isManager())
@php($cityPicked = (int)session(\Modules\ZoneManagement\Lib\AdminCity::PICKED))
@if(count($cityChoices) === 1 && $cityOnly)
    <li><span class="badge bg-light text-dark fs-12"><i class="bi bi-buildings me-1"></i>{{ $cityChoices[0]['name'] }}</span></li>
@elseif(count($cityChoices) > 1)
    <li>
        <form method="POST" action="{{ route('admin.city.pick') }}">@csrf
            <select name="city" class="form-select form-select-sm {{ $cityPicked ? 'border-primary fw-semibold' : '' }}" style="width:auto;max-width:170px" onchange="this.form.submit()" aria-label="{{ translate('City') }}">
                <option value="">{{ $cityOnly ? translate('All my cities') : translate('All cities') }}</option>
                @foreach($cityChoices as $c)
                    <option value="{{ $c['id'] }}" {{ $cityPicked === $c['id'] ? 'selected' : '' }}>{{ $c['name'] }}</option>
                @endforeach
            </select>
        </form>
    </li>
@endif
