@extends('marketmanagement::site._layout', ['nav' => 'chats'])

@section('title', $conversation->item?->title ?? $t['chats_title'])

@section('body')
@php($item = $conversation->item)
<p style="margin:0 0 12px"><a href="{{ $link('messages') }}" class="muted">&lsaquo; {{ $t['nav_chats'] }}</a></p>
<div class="chatbox">
    @if($item)
        @php($cover = $item->cover())
        <a class="about-item" href="{{ $link('i/' . $item->code) }}">
            @if($cover)<img src="{{ $cover->url() }}" alt="">@endif
            <span><span class="muted">{{ str_replace(':item', '', $t['about_item']) }}</span><b style="display:block">{{ $item->title }}</b></span>
        </a>
    @endif
    <div id="msgs" class="msgs" aria-live="polite"></div>
    <div id="end"></div>
    @if($errors->any())<div class="flash err" role="alert" style="margin:8px 12px">{{ $errors->first() }}</div>@endif
    @if($conversation->buyer_blocked)
        <p class="muted" style="padding:12px">{{ translate('The seller is no longer taking messages from you about this item.') }}</p>
    @else
        <form id="send" method="post" action="{{ $link('messages/' . $conversation->id) }}" class="send">@csrf
            <textarea name="body" rows="1" maxlength="2000" required placeholder="{{ $t['write'] }}" aria-label="{{ $t['write'] }}"></textarea>
            <button class="btn" type="submit">{{ $t['send'] }}</button>
        </form>
    @endif
</div>
<script>
(function () {
    var box = document.getElementById('msgs'), form = document.getElementById('send'), last = null,
        words = {order: @json($t['see_order']), photo: @json($t['photo'])},
        orderUrl = @json($link('orders/')), pollUrl = @json($link('messages/' . $conversation->id . '/new')),
        token = document.querySelector('meta[name=csrf-token]').content, seen = {};
    function add(list) {
        list.forEach(function (m) {
            if (seen[m.id]) return;
            seen[m.id] = 1;
            last = m.id;
            var row = document.createElement('div');
            row.className = 'm ' + (m.note ? 'note' : (m.mine ? 'mine' : 'theirs'));
            var b = document.createElement('div');
            b.className = 'b';
            if (m.photo) { var img = document.createElement('img'); img.src = m.photo; img.alt = words.photo; b.appendChild(img); }
            if (m.text) { var p = document.createElement('div'); p.textContent = m.text; b.appendChild(p); }
            if (m.order) { var a = document.createElement('a'); a.href = orderUrl + encodeURIComponent(m.order); a.textContent = words.order; b.appendChild(a); }
            var time = document.createElement('div'); time.className = 'tm'; time.textContent = m.time || ''; b.appendChild(time);
            row.appendChild(b);
            box.appendChild(row);
        });
        if (list.length) box.scrollTop = box.scrollHeight;
    }
    add(@json($messages));
    function poll() {
        if (document.hidden || !last) return;
        fetch(pollUrl + '?after=' + encodeURIComponent(last), {headers: {'Accept': 'application/json'}, credentials: 'same-origin'})
            .then(function (r) { return r.ok ? r.json() : null; }).then(function (d) { if (d) add(d.messages || []); }).catch(function () {});
    }
    setInterval(poll, 5000);
    if (!form) return;
    var area = form.querySelector('textarea'), button = form.querySelector('button');
    area.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit ? form.requestSubmit() : form.submit(); } });
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var text = area.value.trim();
        if (!text) return;
        button.disabled = true;
        fetch(form.action, {method: 'POST', credentials: 'same-origin',
            headers: {'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-TOKEN': token},
            body: 'body=' + encodeURIComponent(text)})
            .then(function (r) { return r.json().then(function (d) { return {ok: r.ok, d: d}; }); })
            .then(function (res) {
                if (res.ok) { area.value = ''; add(res.d.messages || []); }
                else { alert(res.d.error || @json($t['try_again'])); }
            })
            .catch(function () { alert(@json($t['try_again'])); })
            .finally(function () { button.disabled = false; area.focus(); });
    });
})();
</script>
<style>
.chatbox{background:#fff;border:1px solid #E3E7E6;border-radius:6px;max-width:760px;margin:0 auto;display:flex;flex-direction:column}
.about-item{display:flex;gap:10px;align-items:center;padding:10px 12px;border-bottom:1px solid #E3E7E6;text-decoration:none}
.about-item img{width:44px;height:44px;border-radius:6px;object-fit:cover}
.msgs{height:56vh;min-height:300px;overflow-y:auto;padding:12px;display:flex;flex-direction:column;gap:8px;background:#FAFBFB}
.m{display:flex}
.m.mine{justify-content:flex-end}
.m.note{justify-content:center}
.m .b{max-width:78%;border-radius:6px;padding:8px 10px;background:#fff;border:1px solid #E3E7E6;white-space:pre-wrap;word-wrap:break-word}
.m.mine .b{background:#141417;color:#fff;border-color:#141417}
.m.note .b{background:#EEF1F0;border:0;font-size:13px;text-align:center}
.m .b img{max-width:240px;border-radius:6px;display:block;margin-bottom:4px}
.m .b a{display:block;font-weight:700;font-size:13px;margin-top:2px}
.m .tm{font-size:11px;opacity:.65;margin-top:2px}
.send{display:flex;gap:8px;padding:10px;border-top:1px solid #E3E7E6}
.send textarea{resize:none;min-height:46px}
</style>
@endsection
