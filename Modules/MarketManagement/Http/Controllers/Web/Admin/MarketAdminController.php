<?php

namespace Modules\MarketManagement\Http\Controllers\Web\Admin;

use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Modules\MarketManagement\Entities\MarketItem;
use Modules\MarketManagement\Entities\MarketOrder;
use Modules\MarketManagement\Entities\MarketReview;
use Modules\MarketManagement\Service\MarketOrderService;
use Modules\MarketManagement\Entities\MarketReport;
use Modules\MarketManagement\Entities\MarketShop;
use Modules\MarketManagement\Lib\MarketSettings;
use Modules\MarketManagement\Service\ModerationService;
use Modules\MarketManagement\Service\ShopService;

/** Admin, E-Ride Market: the moderation queue, shops and verification, settings. */
class MarketAdminController extends Controller
{
    public const TABS = ['open' => 'Needs a decision', 'digital' => 'Digital only', 'blocked' => 'Blocked words', 'decided' => 'Decided'];

    public function __construct(protected ModerationService $moderation, protected ShopService $shops)
    {
    }

    /** Items that need a look: hidden or reported (scams first), or stopped by a banned word. */
    public function moderation(Request $request): View
    {
        $tab = array_key_exists($request->query('tab'), self::TABS) ? $request->query('tab') : 'open';
        $query = MarketItem::withTrashed()->with(['shop.owner', 'photos']);
        $openReports = fn($q) => $q->where('status', MarketReport::OPEN);
        match ($tab) {
            'blocked' => $query->where('status', MarketItem::BLOCKED),
            'digital' => $query->where('condition', 'digital')->where(fn($q) => $q->where('status', MarketItem::HIDDEN)
                ->orWhereIn('id', MarketReport::where('status', MarketReport::OPEN)->select('item_id'))),
            'decided' => $query->whereIn('id', MarketReport::where('status', '!=', MarketReport::OPEN)->select('item_id')),
            default => $query->where(fn($q) => $q->where('status', MarketItem::HIDDEN)
                ->orWhereIn('id', MarketReport::where('status', MarketReport::OPEN)->select('item_id'))),
        };
        $items = $query->orderByDesc('report_count')->latest('updated_at')->paginate(paginationLimit())->withQueryString();
        $reports = MarketReport::whereIn('item_id', $items->pluck('id'))->latest()->get()->groupBy('item_id');
        $shopReports = MarketReport::with('shop')->whereNull('item_id')->where('status', MarketReport::OPEN)->latest()->limit(20)->get();
        $stats = [
            'open' => MarketReport::where('status', MarketReport::OPEN)->count(),
            'blocked' => MarketItem::where('status', MarketItem::BLOCKED)->count(),
            'hidden' => MarketItem::where('status', MarketItem::HIDDEN)->count(),
            'live' => MarketItem::whereIn('status', MarketItem::PUBLIC)->count(),
            'shops' => MarketShop::where('status', MarketShop::LIVE)->count(),
        ];
        return view('marketmanagement::admin.moderation', compact('items', 'reports', 'shopReports', 'stats', 'tab') + ['settings' => MarketSettings::all()]);
    }

    public function decide(Request $request, MarketItem $item): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(MarketReport::DECISIONS)], 'reason' => 'nullable|string|max:191']);
        $this->moderation->decide($item, $data['decision'], $request->user(), $data['reason'] ?? null);
        Toastr::success(translate('Decision saved'));
        return back();
    }

    public function decideShop(Request $request, MarketShop $shop): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['kept', 'closed'])], 'reason' => 'nullable|string|max:191']);
        $this->moderation->decideShop($shop, $data['decision'], $request->user(), $data['reason'] ?? null);
        Toastr::success(translate('Decision saved'));
        return back();
    }

    public function shops(Request $request): View
    {
        $search = trim((string)$request->query('search', ''));
        $filter = in_array($request->query('filter'), ['requests', 'verified', 'closed', 'sends'], true) ? $request->query('filter') : null;
        $venueId = (string)$request->query('venue', '');
        $shops = MarketShop::with(['owner', 'venue', 'sends'])->withCount(['items' => fn($q) => $q->whereIn('status', MarketItem::PUBLIC)])
            ->when($search !== '', fn($q) => $q->where('name', 'like', '%' . $search . '%'))
            ->when($filter === 'requests', fn($q) => $q->whereNotNull('verification_requested_at')->whereNull('verified_at'))
            ->when($filter === 'verified', fn($q) => $q->whereNotNull('verified_at'))
            ->when($filter === 'sends', fn($q) => $q->where('sends_far', true)->has('sends'))
            ->when($filter === 'closed', fn($q) => $q->where('status', MarketShop::CLOSED))
            ->when($venueId !== '', fn($q) => $q->where('venue_id', $venueId))
            ->orderByRaw('verification_requested_at IS NULL')->latest()
            ->paginate(paginationLimit())->withQueryString();
        $requests = MarketShop::whereNotNull('verification_requested_at')->whereNull('verified_at')->count();
        return view('marketmanagement::admin.shops', compact('shops', 'search', 'filter', 'requests'));
    }

    public function verify(Request $request, MarketShop $shop): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['verify', 'decline', 'unverify'])], 'id_seen' => 'nullable|boolean',
            'shop_checked' => 'nullable|boolean', 'shed_checked' => 'nullable|boolean']);
        if ($data['decision'] === 'verify') {
            if (!$request->boolean('id_seen') || !$request->boolean('shop_checked')) {
                Toastr::error(translate('Tick both checks before verifying.'));
                return back();
            }
            // In a market: the shed, its place on the map and what it sells were checked on the spot.
            if ($shop->inVenue() && !$request->boolean('shed_checked')) {
                Toastr::error(translate('Tick that the shed number, its place and what it sells were checked.'));
                return back();
            }
            $this->shops->verify($shop, $request->user());
        } elseif ($data['decision'] === 'decline') {
            $this->shops->declineVerification($shop);
        } else {
            $shop->update(['verified_at' => null, 'verified_by' => null]);
        }
        Toastr::success(translate('Saved'));
        return back();
    }

    public function reopen(MarketShop $shop): RedirectResponse
    {
        $this->shops->reopen($shop);
        Toastr::success(translate('Shop reopened'));
        return back();
    }

    /** Orders across all shops: numbers for the period, the list, and the order rules. */
    public function orders(Request $request): View
    {
        $days = in_array((int)$request->query('days'), [7, 30, 90], true) ? (int)$request->query('days') : 30;
        $status = in_array($request->query('status'), ['open', 'completed', 'declined', 'expired', 'cancelled', 'far', 'missing'], true) ? $request->query('status') : '';
        $since = now()->subDays($days);
        $period = MarketOrder::where('created_at', '>=', $since);
        $requests = (clone $period)->count();
        $confirmed = (clone $period)->whereNotNull('confirmed_at')->count();
        $expired = (clone $period)->where('status', MarketOrder::EXPIRED)->count();
        $stats = [
            'requests' => $requests,
            'confirmed_rate' => $requests ? (int)round($confirmed * 100 / $requests) : 0,
            'expired_rate' => $requests ? (int)round($expired * 100 / $requests) : 0,
            'completed' => (clone $period)->where('status', MarketOrder::COMPLETED)->count(),
            'reply' => ($r = MarketShop::whereNotNull('reply_minutes')->avg('reply_minutes')) !== null ? (int)round($r) : null,
            'rating' => MarketReview::where('hidden', false)->where('created_at', '>=', $since)->avg('stars'),
        ];
        $query = MarketOrder::with(['shop', 'buyer', 'seller', 'lines', 'review'])->where('created_at', '>=', $since);
        if ($status === 'open') {
            $query->whereIn('status', MarketOrder::OPEN);
        } elseif ($status === 'far') {
            $query->where('fulfilment', MarketOrder::SEND);
        } elseif ($status === 'missing') {
            $query->whereNotNull('missing_at')->whereIn('status', MarketOrder::OPEN);
        } elseif ($status !== '') {
            $query->where('status', $status);
        }
        $orders = $query->latest()->paginate(paginationLimit())->withQueryString();
        return view('marketmanagement::admin.orders', compact('orders', 'stats', 'days', 'status') + ['settings' => MarketSettings::all()]);
    }

    public function saveOrderRules(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'answer_minutes' => 'required|integer|min:10|max:1440',
            'agree_minutes' => 'required|integer|min:10|max:1440',
            'open_orders_per_buyer' => 'required|integer|min:1|max:50',
            'demote_after_expired' => 'required|integer|min:1|max:50',
            'before_pay_verified_only' => 'nullable|boolean',
        ]);
        $data['before_pay_verified_only'] = $request->boolean('before_pay_verified_only') ? 1 : 0;
        foreach ($data as $key => $value) {
            updateBusinessSetting(keyName: 'market_' . $key, settingType: MarketSettings::TYPE, value: (string)$value);
        }
        Cache::forget(CACHE_BUSINESS_SETTINGS);
        Toastr::success(translate('Order rules saved'));
        return back();
    }

    /** Auctions and private sellers: numbers, the list, and their rules. */
    public function auctions(Request $request): View
    {
        $status = in_array($request->query('status'), ['live', 'sold', 'unsold'], true) ? $request->query('status') : 'live';
        $since = now()->subDays(30);
        $settings = MarketSettings::all();
        $strikeSince = now()->subDays($settings['auction_strike_days']);
        $stats = [
            'live' => \Modules\MarketManagement\Entities\MarketAuction::where('status', 'live')->count(),
            'sold' => \Modules\MarketManagement\Entities\MarketAuction::where('status', 'sold')->where('ended_at', '>=', $since)->count(),
            'unsold' => \Modules\MarketManagement\Entities\MarketAuction::where('status', 'unsold')->where('ended_at', '>=', $since)->count(),
            'strikes' => \Modules\MarketManagement\Entities\MarketStrike::where('reason', 'no_payment')->where('created_at', '>=', $since)->count(),
            'blocked' => \Modules\MarketManagement\Entities\MarketStrike::where('reason', 'no_payment')->where('created_at', '>=', $strikeSince)
                ->select('user_id')->groupBy('user_id')->havingRaw('count(*) >= ?', [$settings['auction_strikes']])->get()->count(),
            'private' => MarketShop::where('kind', 'private')->where('status', MarketShop::LIVE)->count(),
        ];
        $auctions = \Modules\MarketManagement\Entities\MarketAuction::with('item.shop')->where('status', $status)
            ->orderBy($status === 'live' ? 'ends_at' : 'ended_at', $status === 'live' ? 'asc' : 'desc')->paginate(paginationLimit())->withQueryString();
        return view('marketmanagement::admin.auctions', compact('auctions', 'stats', 'status', 'settings'));
    }

    public function saveAuctionRules(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'private_max_items' => 'required|integer|min:1|max:100',
            'auction_who' => ['required', Rule::in(['everyone', 'verified'])],
            'auction_bidders' => ['required', Rule::in(['everyone', 'phone_verified'])],
            'auction_max_days' => 'required|integer|min:1|max:30',
            'auction_extend_minutes' => 'required|integer|min:0|max:30',
            'auction_pay_hours' => 'required|integer|min:1|max:168',
            'auction_offer_hours' => 'required|integer|min:1|max:72',
            'auction_strikes' => 'required|integer|min:1|max:10',
            'auction_strike_days' => 'required|integer|min:7|max:365',
        ]);
        foreach ($data as $key => $value) {
            updateBusinessSetting(keyName: 'market_' . $key, settingType: MarketSettings::TYPE, value: (string)$value);
        }
        Cache::forget(CACHE_BUSINESS_SETTINGS);
        Toastr::success(translate('Rules saved'));
        return back();
    }

    /** Services: bookings by tab, the numbers, and the booking rules. */
    public function services(Request $request): View
    {
        $B = \Modules\MarketManagement\Entities\MarketBooking::class;
        $tab = in_array($request->query('tab'), ['open', 'today', 'done', 'closed'], true) ? $request->query('tab') : 'open';
        $since = now()->subDays(30);
        $stats = [
            'services' => MarketItem::where('condition', 'service')->where('status', MarketItem::LIVE)->count(),
            'today' => $B::whereDate('starts_at', now()->toDateString())->whereIn('status', ['confirmed', 'completed', 'no_show'])->count(),
            'waiting' => $B::whereIn('status', ['requested', 'quote_requested'])->count(),
            'done' => $B::where('status', 'completed')->where('completed_at', '>=', $since)->count(),
            'quotes' => $B::where('kind', 'quote')->whereNotNull('quote_price')->where('updated_at', '>=', $since)->count(),
            'missed' => $B::where('updated_at', '>=', $since)->where(fn($q) => $q->where('status', 'no_show')->orWhere('late_cancel', true))->count(),
        ];
        $query = $B::with(['item', 'shop', 'client']);
        match ($tab) {
            'today' => $query->whereDate('starts_at', now()->toDateString())->orderBy('starts_at'),
            'done' => $query->where('status', 'completed')->orderByDesc('completed_at'),
            'closed' => $query->whereIn('status', ['declined', 'expired', 'cancelled', 'no_show'])->orderByDesc('updated_at'),
            default => $query->whereIn('status', $B::OPEN)->orderByRaw('COALESCE(starts_at, created_at)'),
        };
        $bookings = $query->paginate(paginationLimit())->withQueryString();
        $settings = MarketSettings::all();
        return view('marketmanagement::admin.services', compact('bookings', 'stats', 'tab', 'settings'));
    }

    public function saveServiceRules(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'service_answer_minutes' => 'required|integer|min:10|max:1440',
            'service_quote_hours' => 'required|integer|min:1|max:168',
            'service_cancel_hours' => 'required|integer|min:0|max:72',
            'service_reminder_hour' => 'required|integer|min:0|max:23',
            'service_noshow_limit' => 'required|integer|min:1|max:20',
            'service_noshow_days' => 'required|integer|min:7|max:365',
        ]);
        foreach ($data as $key => $value) {
            updateBusinessSetting(keyName: 'market_' . $key, settingType: MarketSettings::TYPE, value: (string)$value);
        }
        Cache::forget(CACHE_BUSINESS_SETTINGS);
        Toastr::success(translate('Rules saved'));
        return back();
    }

    /** An abusive or fake rating can be hidden; the shop's rating is recomputed. */
    public function hideReview(Request $request, MarketReview $review): RedirectResponse
    {
        $review->update(['hidden' => $request->boolean('hidden')]);
        app(MarketOrderService::class)->refreshRating($review->shop_id);
        Toastr::success(translate($review->hidden ? 'Rating hidden' : 'Rating shown again'));
        return back();
    }

    public function settings(): View
    {
        return view('marketmanagement::admin.settings', ['settings' => MarketSettings::all()]);
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => 'nullable|boolean',
            'digital_allowed' => 'nullable|boolean',
            'digital_warning' => 'nullable|boolean',
            'hide_after_reports' => 'required|integer|min:1|max:20',
            'items_per_shop' => 'required|integer|min:1|max:500',
            'delivery_payer' => ['required', Rule::in(MarketSettings::DELIVERY_PAYERS)],
            'banned_words' => 'nullable|string|max:20000',
            'zama_enabled' => 'nullable|boolean',
            'zama_answer_hours' => 'required|integer|min:1|max:48',
            'zama_keep_hours' => 'required|integer|min:1|max:72',
            'zama_quote_hours' => 'required|integer|min:1|max:168',
            'far_enabled' => 'nullable|boolean',
            'far_who' => ['required', Rule::in(['verified', 'everyone'])],
            'far_max_total' => 'required|numeric|min:0|max:100000000',
            'far_max_days' => 'required|integer|min:1|max:30',
            'far_close_days' => 'required|integer|min:0|max:60',
        ]);
        foreach (['enabled', 'digital_allowed', 'digital_warning', 'zama_enabled', 'far_enabled'] as $switch) {
            $data[$switch] = $request->boolean($switch) ? 1 : 0;
        }
        foreach ($data as $key => $value) {
            updateBusinessSetting(keyName: 'market_' . $key, settingType: MarketSettings::TYPE, value: (string)($value ?? ''));
        }
        Cache::forget(CACHE_BUSINESS_SETTINGS);
        Toastr::success(translate('E-Ride Market settings saved'));
        return back();
    }
}
