<ul class="nav nav--tabs p-1 rounded bg-white mb-3" role="tablist">
    @foreach (['waiting' => 'Will be erased', 'hidden' => 'Hidden', 'erased' => 'Erased'] as $key => $label)
        <li class="nav-item">
            <a class="nav-link {{ $active === $key ? 'active' : '' }}" href="{{ route('admin.closed-accounts.index', ['tab' => $key]) }}">{{ translate($label) }}@isset($counts) ({{ $counts[$key] }})@endisset</a>
        </li>
    @endforeach
    <li class="nav-item">
        <a class="nav-link {{ $active === 'settings' ? 'active' : '' }}" href="{{ route('admin.closed-accounts.settings') }}">{{ translate('Settings') }}</a>
    </li>
</ul>
