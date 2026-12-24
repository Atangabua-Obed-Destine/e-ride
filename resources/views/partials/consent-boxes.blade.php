{{-- Signing up on a website: yes to the terms, and offers as a separate choice. Never ticked beforehand. $lang --}}
@if(\Modules\UserManagement\Lib\Consents::asked())
    @php
        $fr = ($lang ?? 'en') === 'fr';
        $page = fn(string $p) => rtrim((string)config('app.url'), '/') . '/' . $p . '?lang=' . ($fr ? 'fr' : 'en');
        $row = 'display:flex;gap:10px;align-items:flex-start;font-size:14px;line-height:1.45;cursor:pointer;margin-top:12px';
        $box = 'width:20px;height:20px;min-width:20px;margin:1px 0 0;accent-color:#E02020';
    @endphp
    <input type="hidden" name="terms_ok" value="0">
    <label style="{{ $row }}"><input type="checkbox" name="terms_ok" value="1" required style="{{ $box }}" @checked(old('terms_ok'))>
        <span>@if($fr)J'accepte les <a href="{{ $page('terms') }}" target="_blank" rel="noopener"><b>conditions d'utilisation</b></a> et j'ai lu la <a href="{{ $page('privacy') }}" target="_blank" rel="noopener"><b>politique de confidentialité</b></a>.@else I agree to the <a href="{{ $page('terms') }}" target="_blank" rel="noopener"><b>terms</b></a> and I have read the <a href="{{ $page('privacy') }}" target="_blank" rel="noopener"><b>privacy policy</b></a>.@endif</span></label>
    <input type="hidden" name="offers_ok" value="0">
    <label style="{{ $row }}"><input type="checkbox" name="offers_ok" value="1" style="{{ $box }}" @checked(old('offers_ok'))>
        <span>{{ $fr ? "Envoyez-moi aussi les offres et les nouvelles d'E-Ride. Je peux dire non à tout moment." : "Send me E-Ride's offers and news too. I can say no again at any time." }}</span></label>
@endif
