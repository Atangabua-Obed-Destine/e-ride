<?php

namespace Modules\MarketManagement\Http\Controllers\Web\Site;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Modules\MarketManagement\Entities\MarketConversation;
use Modules\MarketManagement\Entities\MarketItem;
use Modules\MarketManagement\Entities\MarketMessage;
use Modules\MarketManagement\Entities\MarketOrder;
use Modules\MarketManagement\Service\MarketChatService;

/**
 * Chatting with the shop from its website: the same Market chat as in the app (the shop answers
 * in the app, the buyer sees it here or in the app). Text only on the website.
 */
class SiteChatController extends SiteBase
{
    public function __construct(protected MarketChatService $chats)
    {
    }

    /** "Chat with the shop" on an item: opens (or reopens) its chat. */
    public function start(Request $request, string $code): RedirectResponse
    {
        $shop = $this->shop($request);
        $item = MarketItem::where('shop_id', $shop->id)->where('code', $code)->first();
        if (!$item) {
            return $this->to('');
        }
        try {
            $conversation = $this->chats->start($this->user(), $item);
        } catch (ValidationException $e) {
            return $this->to('i/' . $item->code)->withErrors(['chat' => $this->reason($e) ?: $this->words($request)['try_again']]);
        }
        return $this->to('messages/' . $conversation->id);
    }

    public function index(Request $request): Response
    {
        $shop = $this->shop($request);
        $chats = MarketConversation::with(['item.photos'])->where('buyer_id', $this->user()->id)->where('shop_id', $shop->id)
            ->orderByDesc('last_message_at')->orderByDesc('created_at')->limit(50)->get();
        return $this->page($request, 'chats', ['chats' => $chats, 'noindex' => true]);
    }

    public function show(Request $request, string $id): Response
    {
        $conversation = $this->find($request, $id);
        if (!$conversation) {
            return $this->missing($request);
        }
        $messages = $this->chats->messages($this->user(), $conversation);
        return $this->page($request, 'chat', [
            'conversation' => $conversation,
            'messages' => $this->present($request, $messages),
            'noindex' => true,
        ]);
    }

    public function send(Request $request, string $id): RedirectResponse|JsonResponse
    {
        $conversation = $this->find($request, $id);
        if (!$conversation) {
            return $request->expectsJson() ? response()->json(['message' => null], 404) : $this->to('messages');
        }
        try {
            $message = $this->chats->send($this->user(), $conversation, 'text', mb_substr((string)$request->input('body', ''), 0, 2000));
        } catch (ValidationException $e) {
            $reason = $this->reason($e) ?: $this->words($request)['try_again'];
            return $request->expectsJson() ? response()->json(['error' => $reason], 422)
                : $this->to('messages/' . $conversation->id)->withErrors(['body' => $reason]);
        }
        if ($request->expectsJson()) {
            return response()->json(['messages' => $this->present($request, collect([$message]))]);
        }
        return redirect()->to(\Modules\MarketManagement\Lib\MarketSite::link('messages/' . $conversation->id) . '#end');
    }

    /** New messages after ?after= (the page asks every few seconds). */
    public function poll(Request $request, string $id): JsonResponse
    {
        $conversation = $this->find($request, $id);
        if (!$conversation) {
            return response()->json(['messages' => []], 404);
        }
        $after = (string)$request->query('after', '');
        $messages = $after !== '' ? $this->chats->messages($this->user(), $conversation, $after) : collect();
        return response()->json(['messages' => $this->present($request, $messages)])->header('Cache-Control', 'no-store');
    }

    protected function find(Request $request, string $id): ?MarketConversation
    {
        return MarketConversation::with(['item.photos'])->whereKey($id)->where('shop_id', $this->shop($request)->id)
            ->where('buyer_id', $this->user()?->id)->first();
    }

    /** Messages as the page shows them: whose, what, when, and the order a note is about. */
    protected function present(Request $request, $messages): array
    {
        $t = $this->words($request);
        $userId = $this->user()?->id;
        $orderIds = $messages->where('type', 'order')->map(fn(MarketMessage $m) => $m->meta['order_id'] ?? null)->filter()->unique()->values();
        $codes = $orderIds->isEmpty() ? collect() : MarketOrder::whereIn('id', $orderIds)->where('buyer_id', $userId)->pluck('code', 'id');
        return $messages->map(function (MarketMessage $m) use ($t, $userId, $codes) {
            $text = match ($m->type) {
                'delivery_point' => trim($t['delivery_asked'] . ($m->meta['address'] ?? '' ? ': ' . $m->meta['address'] : '')),
                'delivery_booked' => $t['delivery_booked'],
                default => (string)$m->body,
            };
            return [
                'id' => $m->id,
                'mine' => $m->sender_id === $userId,
                'note' => $m->type === 'order',
                'text' => $text,
                'photo' => $m->type === 'photo' ? $m->photoUrl() : null,
                'order' => $m->type === 'order' ? ($codes[$m->meta['order_id'] ?? ''] ?? null) : null,
                'time' => $m->created_at?->timezone(date_default_timezone_get())->format('d/m H:i'),
            ];
        })->values()->all();
    }
}
