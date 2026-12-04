{{-- A customer's or driver's test account switch (training, the closed test). Needs $user (id, is_test_account). --}}
@php($isTest = (bool)($user->is_test_account ?? false))
<form method="POST" action="{{ route('admin.test-account.update', $user->id) }}" class="d-inline-flex align-items-center gap-2 flex-wrap">
    @csrf
    <input type="hidden" name="test" value="{{ $isTest ? 0 : 1 }}">
    @if($isTest)
        <span class="badge bg-warning-subtle text-warning-emphasis">{{ translate('Test account') }}</span>
    @endif
    @can('user_edit')
        <button class="btn btn-sm {{ $isTest ? 'btn-outline-secondary' : 'btn-outline-warning' }}"
                title="{{ translate('Test accounts are for training and the closed test. Their trips and fees stay out of the earning reports and the revenue share.') }}"
                onclick="return confirm({{ json_encode($isTest ? translate('Make this a normal account again? Its trips and fees will count.') : translate('Mark as a test account? Its trips and fees will stay out of the earning reports and the revenue share.')) }})">
            {{ $isTest ? translate('Not a test account') : translate('Mark as test account') }}
        </button>
    @endcan
</form>
