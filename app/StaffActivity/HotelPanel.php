<?php

namespace App\StaffActivity;

use Illuminate\Support\Carbon;
use Modules\HotelManagement\Entities\Hotel;
use Modules\HotelManagement\Entities\HotelInquiry;
use Modules\HotelManagement\Entities\HotelMessage;
use Modules\HotelManagement\Entities\HotelRoom;
use Modules\HotelManagement\Entities\HotelStaff;
use Modules\HotelManagement\Entities\HotelStay;
use Modules\HotelManagement\Lib\HotelSettings;
use Modules\HotelManagement\Service\InquiryService;
use Modules\HotelManagement\Service\PartnerService;
use Modules\HotelManagement\Transformers\HotelPresenter;

/**
 * The activity button of a hotel: guests waiting for an answer, rooms kept until a time and who is on
 * the way, arrivals and departures of the day, rooms to clean. The reception answers a guest and marks
 * who came or left from any page, through the same addresses as the rooms board and the inbox. A hotel
 * on POS Innova works its rooms there, so its rooms are not listed here.
 */
class HotelPanel
{
    private const EACH = 8;
    /** A kept room this close to its time needs a word with the guest. */
    private const KEPT_SOON_MINUTES = 30;
    /** A guest who asks about today or tomorrow is choosing now. */
    private const SOON_DAYS = 1;

    public static function answer(object $who, Hotel $hotel, HotelStaff $staff, ?string $seen, bool $fresh): array
    {
        $manager = $staff->role === HotelStaff::MANAGER;
        $fresh && cache()->forget('staff_activity:hotel-marks:' . $hotel->id);
        $marks = cache()->remember('staff_activity:hotel-marks:' . $hotel->id, 4, fn() => self::marks($hotel));
        return Board::answer('hotel:' . $hotel->id, 'all', $who, fn() => Board::gather([
            'questions' => fn() => self::questions($hotel),
            'rooms' => fn() => $hotel->usesPos() ? self::pos($hotel) : self::rooms($hotel),
            'hotel' => fn() => self::hotel($hotel),
        ]), fn(array $l) => ($l['gate'] ?? null) !== 'manager' || $manager, fn() => self::tips($hotel), $seen, $fresh, 4, ['marks' => $marks]);
    }

    /** What the pages of the portal show by themselves: the inbox badge, and whether the rooms board is old. */
    private static function marks(Hotel $hotel): array
    {
        $waiting = HotelInquiry::where('hotel_id', $hotel->id)->whereIn('status', HotelInquiry::ACTIVE)->where('unread_hotel', '>', 0);
        return [
            'inbox' => (clone $waiting)->count(),
            'latest' => (string)(clone $waiting)->max('last_message_at'),
            'rooms' => self::roomsChangedAt($hotel),
        ];
    }

    /** When the rooms board last changed, as text that grows: an open board older than this reads itself again. */
    public static function roomsChangedAt(Hotel $hotel): string
    {
        return (string)max(today()->toDateTimeString(), (string)HotelStay::where('hotel_id', $hotel->id)->max('updated_at'), (string)HotelRoom::where('hotel_id', $hotel->id)->max('updated_at'));
    }

    // ------------------------------------------------------------ guests

    private static function questions(Hotel $hotel): array
    {
        $query = HotelInquiry::with(['customer', 'roomType'])->where('hotel_id', $hotel->id)->whereIn('status', HotelInquiry::ACTIVE)->where('unread_hotel', '>', 0);
        $rows = (clone $query)->orderBy('last_message_at')->limit(self::EACH + 1)->get();
        [$asked, $last] = self::unread($rows->take(self::EACH)->all());
        $out = $rows->take(self::EACH)->map(function (HotelInquiry $q) use ($hotel, $asked, $last) {
            $first = $asked[$q->id] ?? null;
            $new = $q->first_answer_at === null;
            $soon = $q->check_in->lte(today()->addDays(self::SOON_DAYS));
            $open = HotelPresenter::answersNow($hotel);
            $said = $first && in_array($first->kind, ['text', 'request'], true) ? $first->body : null;
            $stay = self::day($q->check_in) . ' - ' . self::day($q->check_out) . ', ' . Line::low(translate(key: '{n} guest(s)', replace: ['n' => $q->guests]));
            return Line::make($new ? 'guest_asks' : 'guest_writes', $q->id, Line::NOW, [
                'title' => translate(key: $new ? '{name} asks about a room' : '{name} wrote to you', replace: ['name' => self::guest($q)]),
                'text' => implode(' · ', array_filter([$q->roomType?->name, $stay, $said ? '“' . mb_strimwidth(trim($said), 0, 110, '…') . '”' : null])),
                'icon' => 'bi-chat-dots', 'since' => $first?->created_at ?? $q->last_message_at,
                // Outside the hours the hotel answers, one sound is enough.
                'ring' => $new && $soon && $open ? Line::RING : Line::CHIME, 'weight' => $new ? ($soon ? 12 : 9) : 8,
                'url' => route('hotel-partner.inbox', ['q' => $q->id]),
                'actions' => [Line::write(translate('Send'), route('hotel-partner.inbox.send', $q->id), 'body', translate('Write to the guest'), [
                    translate('Yes, it is available for your dates.'), translate('Please call us at the reception.'), translate('Breakfast is included.'),
                ], ['seen' => $last[$q->id] ?? null]), Line::call(translate('Call the guest'), $q->customer?->phone), Line::link($hotel->usesPos() ? translate('See the question') : translate('Price or keep a room'), route('hotel-partner.inbox', ['q' => $q->id]))],
            ]);
        })->values()->all();
        if ($rows->count() > self::EACH) {
            $n = $query->count() - self::EACH;
            $out[] = Line::make('guests_more', 'all', Line::NOW, ['title' => translate(key: '{n} more guests wait for an answer', replace: ['n' => $n]), 'count' => $n, 'icon' => 'bi-chat-dots', 'weight' => 7, 'url' => route('hotel-partner.inbox')]);
        }
        return $out;
    }

    /** Per question, the first message nobody read (how long the guest has waited, what they said) and the number of the last. */
    private static function unread(array $questions): array
    {
        $out = $last = [];
        $messages = HotelMessage::whereIn('inquiry_id', array_column($questions, 'id'))->where('sender', HotelMessage::GUEST)->where('created_at', '>=', now()->subDays(14))->orderByDesc('id')->limit(200)->get()->groupBy('inquiry_id');
        foreach ($questions as $q) {
            if ($m = $messages->get($q->id)?->take(max(1, $q->unread_hotel))->last()) {
                $out[$q->id] = $m;
                $last[$q->id] = $messages->get($q->id)->first()->id;
            }
        }
        return [$out, $last];
    }

    // ------------------------------------------------------------ rooms

    private static function rooms(Hotel $hotel): array
    {
        $today = today()->toDateString();
        $stays = HotelStay::with(['room', 'inquiry.customer', 'inquiry.hotel.place'])->where('hotel_id', $hotel->id)
            ->where(fn($q) => $q->where(fn($w) => $w->where('status', HotelStay::KEPT)->where('check_in', '<=', $today))
                ->orWhere(fn($w) => $w->where('status', HotelStay::BOOKED)->where('source', '!=', HotelStay::BLOCKED)->where('check_in', '<=', $today))
                ->orWhere(fn($w) => $w->where('status', HotelStay::IN_HOUSE)->where('check_out', '<=', $today)))
            ->orderBy('kept_until')->limit(60)->get();
        $cleaning = HotelRoom::where('hotel_id', $hotel->id)->where('active', true)->where('state', HotelRoom::TO_CLEAN)->orderByRaw('LENGTH(number)')->orderBy('number')->get();
        // Their guest left: a room still held tonight is needed first.
        $needed = $stays->whereIn('status', [HotelStay::KEPT, HotelStay::BOOKED])->pluck('room_id')->flip();

        $out = [];
        foreach ($stays->groupBy('status') as $status => $list) {
            foreach ($list->take(self::EACH) as $s) {
                $out[] = match ($status) {
                    HotelStay::KEPT => self::kept($s),
                    HotelStay::BOOKED => self::arriving($s),
                    default => self::leaving($hotel, $s),
                };
            }
            if ($list->count() > self::EACH) {
                $n = $list->count() - self::EACH;
                $out[] = Line::make('stays_more', $status, $status === HotelStay::IN_HOUSE ? Line::NOW : Line::PROGRESS, ['title' => translate(key: match ($status) {
                    HotelStay::KEPT => '{n} more kept rooms', HotelStay::BOOKED => '{n} more guests arrive today', default => '{n} more guests leave today',
                }, replace: ['n' => $n]), 'count' => $n, 'icon' => 'bi-door-open', 'weight' => 3, 'url' => route('hotel-partner.rooms')]);
            }
        }
        foreach ($cleaning->filter(fn($r) => isset($needed[$r->id]))->take(self::EACH) as $room) {
            $out[] = Line::make('clean_first', $room->id, Line::NOW, ['title' => translate(key: 'Clean room {room} first: its guest comes today', replace: ['room' => $room->number]), 'icon' => 'bi-stars', 'since' => $room->state_at, 'weight' => 8,
                'url' => route('hotel-partner.rooms'), 'actions' => [Line::button(translate('It is clean'), route('hotel-partner.rooms.state', $room->id), ['state' => HotelRoom::READY])]]);
        }
        $rest = $cleaning->reject(fn($r) => isset($needed[$r->id]));
        if ($rest->count() === 1) {
            $room = $rest->first();
            $out[] = Line::make('clean', $room->id, Line::PROGRESS, ['title' => translate(key: 'Room {room} waits for cleaning', replace: ['room' => $room->number]), 'icon' => 'bi-stars', 'since' => $room->state_at, 'weight' => 3,
                'url' => route('hotel-partner.rooms'), 'actions' => [Line::button(translate('It is clean'), route('hotel-partner.rooms.state', $room->id), ['state' => HotelRoom::READY])]]);
        } elseif ($rest->count() > 1) {
            $out[] = Line::make('clean', 'all', Line::PROGRESS, ['title' => translate(key: '{n} rooms wait for cleaning', replace: ['n' => $rest->count()]), 'text' => $rest->take(12)->pluck('number')->implode(', '), 'count' => $rest->count(), 'icon' => 'bi-stars', 'weight' => 3, 'url' => route('hotel-partner.rooms')]);
        }
        return $out;
    }

    private static function kept(HotelStay $s): array
    {
        $soon = $s->kept_until && $s->kept_until->lte(now()->addMinutes(self::KEPT_SOON_MINUTES));
        $coming = $s->inquiry && app(InquiryService::class)->onTheWay($s->inquiry);
        return Line::make('kept', $s->id, $soon && !$coming ? Line::NOW : Line::PROGRESS, [
            'title' => translate(key: $coming ? '{name} is on the way: room {room}' : 'Room {room} is kept for {name}', replace: ['room' => $s->room?->number, 'name' => self::stayGuest($s)]),
            'text' => implode(' · ', array_filter([$coming ? translate('On the way in an E-Ride') : null, $soon && !$coming ? translate('After that time the room is free again.') : null])),
            'icon' => $coming ? 'bi-car-front' : 'bi-key', 'by' => $s->kept_until, 'by_text' => translate('time left'), 'ring' => $soon && !$coming ? Line::CHIME : 0, 'weight' => $soon ? 9 : 5,
            'url' => $s->inquiry_id ? route('hotel-partner.inbox', ['q' => $s->inquiry_id]) : route('hotel-partner.rooms'),
            'actions' => [self::here($s), Line::call(translate('Call the guest'), $s->inquiry?->customer?->phone), $s->inquiry_id && $soon ? Line::link(translate('Keep it longer'), route('hotel-partner.inbox', ['q' => $s->inquiry_id])) : null],
        ]);
    }

    private static function arriving(HotelStay $s): array
    {
        return Line::make('arrives', $s->id, Line::PROGRESS, [
            'title' => translate(key: '{name} arrives today: room {room}', replace: ['name' => self::stayGuest($s), 'room' => $s->room?->number]),
            'text' => Line::low(translate(key: '{n} guest(s)', replace: ['n' => max(1, (int)$s->guests)])) . ' · ' . translate(key: 'until {time}', replace: ['time' => self::day($s->check_out)]),
            'icon' => 'bi-box-arrow-in-right', 'weight' => 4, 'url' => route('hotel-partner.rooms'), 'actions' => [self::here($s)],
        ]);
    }

    private static function leaving(Hotel $hotel, HotelStay $s): array
    {
        $by = Carbon::parse($s->check_out->toDateString() . ' ' . ($hotel->check_out_by ?: '12:00'));
        $late = $by->isPast();
        return Line::make('leaves', $s->id, $late ? Line::NOW : Line::PROGRESS, [
            'title' => translate(key: $late ? 'Room {room}: {name} should have left' : 'Room {room}: {name} leaves today', replace: ['room' => $s->room?->number, 'name' => self::stayGuest($s)]),
            'text' => $late ? translate('Mark it left when the room is empty, so it can be cleaned and given again.') : null,
            'icon' => 'bi-box-arrow-right', 'by' => $by, 'by_text' => translate('to leave'), 'weight' => $late ? 6 : 3, 'url' => route('hotel-partner.rooms'),
            'actions' => [Line::button(translate('The guest left'), route('hotel-partner.stays.leave', $s->id))],
        ]);
    }

    private static function here(HotelStay $s): array
    {
        return Line::button(translate('The guest is here'), route('hotel-partner.stays.arrive', $s->id));
    }

    /** Rooms live in POS Innova: only whether it still talks to E-Ride. */
    private static function pos(Hotel $hotel): array
    {
        $link = $hotel->posLink();
        return !$link || $link->isConnected() ? [] : [Line::make('pos_silent', $hotel->id, Line::NOW, [
            'title' => translate('POS Innova has stopped sending your rooms'), 'text' => translate('Guests see "Ask the reception" until it is back. Check that POS is open and online.'),
            'icon' => 'bi-plug', 'weight' => 8, 'ring' => Line::CHIME, 'url' => route('hotel-partner.rooms'),
        ])];
    }

    // ------------------------------------------------------------ the hotel itself

    private static function hotel(Hotel $hotel): array
    {
        $out = [];
        if ($hotel->status === Hotel::SETUP) {
            $names = ['types' => translate('A room type'), 'photos' => translate('A photo of each room type'), 'rooms' => translate('Room numbers'), 'phone' => translate('The reception phone')];
            $left = array_intersect_key($names, array_filter(PartnerService::checklist($hotel), fn($done) => !$done));
            $left && $out[] = Line::make('setup', $hotel->id, Line::NOW, ['title' => translate('Guests cannot see you yet: finish the setup'), 'text' => implode(', ', $left), 'icon' => 'bi-door-open', 'weight' => 7, 'gate' => 'manager', 'url' => route('hotel-partner.setup')]);
        }
        if ($hotel->isLive() && !$hotel->usesPos() && !$hotel->isFresh()) {
            $out[] = Line::make('board_old', $hotel->id, Line::NOW, ['title' => translate('Guests no longer see your free rooms'),
                'text' => translate(key: 'Nobody touched the rooms board for {n} hours, so the app says "Ask the reception". Is the board right?', replace: ['n' => HotelSettings::get('stale_hours')]),
                'icon' => 'bi-eye-slash', 'since' => $hotel->board_touched_at, 'weight' => 6, 'url' => route('hotel-partner.rooms'),
                'actions' => [Line::button(translate('Yes, it is right'), route('hotel-partner.rooms.right'))]]);
        }
        return $out;
    }

    // ------------------------------------------------------------ what E-Ride noticed

    private static function tips(Hotel $hotel): array
    {
        if (!$hotel->isLive()) {
            return [];
        }
        $out = [];
        $week = HotelInquiry::with('roomType')->where('hotel_id', $hotel->id)->where('created_at', '>=', now()->subDays(7))->get();
        $lost = $week->filter(fn($q) => $q->first_answer_at === null && ($q->status === HotelInquiry::CLOSED || $q->created_at->lt(now()->subHours(HotelSettings::get('slow_hours')))));
        if ($lost->count() >= 2) {
            $out[] = ['id' => 'unanswered:' . $hotel->id . ':' . now()->format('oW') . ':' . $lost->count(), 'icon' => 'bi-telephone-x', 'url' => route('hotel-partner.inbox'), 'actions' => [],
                'text' => translate(key: '{n} guests asked this week and never got an answer. Keep this page open with the sound on.', replace: ['n' => $lost->count()])];
        }
        $minutes = InquiryService::answerMinutes($hotel);
        if ($minutes !== null && $minutes > 45 && $week->count() >= 3) {
            $out[] = ['id' => 'slow:' . $hotel->id . ':' . now()->format('oW'), 'icon' => 'bi-stopwatch', 'url' => null, 'actions' => [],
                'text' => translate(key: 'Your first answer takes about {n} minutes, and guests see it before they ask. Under 15 minutes brings more of them.', replace: ['n' => $minutes])];
        }
        $full = $week->where('close_reason', 'full')->groupBy('room_type_id')->map->count()->sortDesc();
        if (($n = $full->first()) >= 3) {
            $type = $week->firstWhere('room_type_id', $full->keys()->first())?->roomType;
            $out[] = ['id' => 'full:' . $hotel->id . ':' . now()->format('oW') . ':' . $n, 'icon' => 'bi-graph-up-arrow', 'gate' => 'manager', 'url' => route('hotel-partner.nights'), 'actions' => [],
                'text' => translate(key: '{n} guests found "{type}" full this week. Offer them another room type in the chat before you close the question.', replace: ['n' => $n, 'type' => $type?->name ?? translate('the room')])];
        }
        return $out;
    }

    // ------------------------------------------------------------ words

    /** As the inbox shows them: "Ngwe M." */
    private static function guest(HotelInquiry $q): string
    {
        $c = $q->customer;
        return trim(($c?->first_name ?? '') . ' ' . mb_substr((string)$c?->last_name, 0, 1)) . ($c?->last_name ? '.' : '') ?: translate('A guest');
    }

    private static function stayGuest(HotelStay $s): string
    {
        return trim((string)$s->guest_name) ?: ($s->inquiry ? self::guest($s->inquiry) : translate('A guest'));
    }

    private static function day(Carbon $d): string
    {
        return $d->isSameDay(today()) ? Line::low(translate('Today')) : ($d->isSameDay(today()->addDay()) ? Line::low(translate('Tomorrow')) : $d->translatedFormat('D j M'));
    }
}
