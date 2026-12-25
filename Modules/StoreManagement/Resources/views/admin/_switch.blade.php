{{-- One on/off line of a settings form: $key, $on, $label, $hint. --}}
<div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mt-3">
    <div class="flex-grow-1" style="min-width: 240px; flex-basis: 0">
        <div class="fw-semibold">{{ $label }}</div>
        <div class="fs-12 text-muted">{{ $hint }}</div>
    </div>
    <label class="switcher">
        <input type="hidden" name="{{ $key }}" value="0">
        <input class="switcher_input" type="checkbox" name="{{ $key }}" value="1" aria-label="{{ $label }}" {{ $on ? 'checked' : '' }}>
        <span class="switcher_control"></span>
    </label>
</div>
