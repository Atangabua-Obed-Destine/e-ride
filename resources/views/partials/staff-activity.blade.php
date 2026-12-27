{{--
    The activity button (App\StaffActivity): what waits for this team, on every page.
    $panel (Settings::PANELS), $feed, $claim (addresses). Always pass $board and $rings: a page may have a $board of its own. $board: this page reads its own feed and hands the
    lines over (window.StaffActivity.feed), so nothing is asked twice. $rings: the board has no loud sound of its own.
--}}
@if(\App\StaffActivity\Settings::on($panel))
    @php
        $saCfg = [
            'panel' => $panel, 'feed' => $feed, 'claim' => $claim, 'ask' => $feed . '/ask', 'board' => !empty($board), 'rings' => !empty($rings), 'who' => substr(sha1((string)auth()->id()), 0, 12),
            't' => [
                'ask' => translate('Ask E-Ride'), 'askHint' => translate('Ask about your work'), 'asking' => translate('E-Ride is looking'), 'askFailed' => translate('No answer. Check your connection and ask again.'), 'askOut' => translate('You were signed out. Load the page again and sign in.'), 'askMany' => translate('Many questions at once. Wait a minute and ask again.'), 'back' => translate('Close the answer'),
                'title' => translate('What needs you'), 'now' => translate('Now'), 'progress' => translate('In progress'), 'later' => translate('Later'),
                'clear' => translate('All clear'), 'clearText' => translate('Nothing is waiting for you right now.'),
                'take' => translate('I am on it'), 'mine' => translate('You are on it'), 'drop' => translate('Let it go'), 'theirs' => translate(key: '{name} is on it', replace: ['name' => '{name}']), 'over' => translate('Take over'),
                'open' => translate('Open'), 'close' => translate('Close'), 'min' => 'min', 'ago' => \App\StaffActivity\Line::low(translate('waiting')), 'overdue' => \App\StaffActivity\Line::low(translate('time is over')),
                'done' => translate('Done'), 'failed' => translate('Could not save. Check your connection.'), 'offline' => translate('No connection. This list may be old.'), 'gap' => translate('Part of this list could not be read. It tries again by itself.'),
                'soundOn' => translate('Sound on'), 'soundOff' => translate('Sound off'), 'soundAsk' => translate('Turn the sound on to hear what is urgent.'), 'turnOn' => translate('Turn on'),
                'noticed' => translate('E-Ride noticed'), 'hide' => translate('Hide'), 'lookAt' => translate(key: '{count} to look at', replace: ['count' => '{count}']), 'nothing' => translate('Nothing waiting'), 'need' => translate(key: '{n} need you now', replace: ['n' => '{n}']),
            ],
        ];
    @endphp
    <link rel="stylesheet" href="{{ dynamicAsset('public/assets/admin-module/css/staff-activity.css') }}?v={{ @filemtime(public_path('assets/admin-module/css/staff-activity.css')) }}">
    <div class="sa sa--{{ $panel }}" data-sa></div>
    <script>window.SA_CFG = {!! json_encode($saCfg, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) !!};</script>
    <script src="{{ dynamicAsset('public/assets/admin-module/js/staff-activity.js') }}?v={{ @filemtime(public_path('assets/admin-module/js/staff-activity.js')) }}"></script>
@endif
