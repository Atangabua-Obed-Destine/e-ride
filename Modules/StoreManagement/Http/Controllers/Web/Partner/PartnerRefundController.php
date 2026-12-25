<?php

namespace Modules\StoreManagement\Http\Controllers\Web\Partner;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\StoreManagement\Entities\StoreRefund;
use Modules\StoreManagement\Lib\StoreSettings;
use Modules\StoreManagement\Service\StoreRefundService;

/** Customers who ask for their money back, for the partner: answer, send, follow. The rules are in StoreRefundService. */
class PartnerRefundController extends Controller
{
    public function __construct(protected StoreRefundService $refunds)
    {
    }

    /** The refunds of this login's kitchens: a branch its own, the owner every branch. */
    protected function mine(Request $request)
    {
        $store = $request->attributes->get('partnerStore');
        return StoreRefund::where('brand_id', $store->brand()->id)->when($store->isBranch(), fn($q) => $q->where('store_id', $store->id));
    }

    public function index(Request $request): View
    {
        $with = ['order.items', 'store', 'customer', 'events'];
        $rows = fn() => $this->mine($request)->with($with);
        return view('storemanagement::partner.refunds', [
            'store' => $request->attributes->get('partnerStore'),
            'settings' => StoreSettings::all(),
            'ask' => $rows()->where('status', StoreRefund::ASKED)->orderBy('answer_by')->get(),
            'send' => $rows()->where('status', StoreRefund::TO_SEND)->where('sender', StoreRefund::BY_STORE)->orderBy('send_by')->get(),
            'waiting' => $rows()->where(fn($q) => $q->whereIn('status', [StoreRefund::TO_DECIDE, StoreRefund::DISPUTED, StoreRefund::SENT])
                ->orWhere(fn($w) => $w->where('status', StoreRefund::TO_SEND)->where('sender', StoreRefund::BY_ERIDE)))->latest()->limit(50)->get(),
            'past' => $rows()->whereNotIn('status', StoreRefund::OPEN)->latest('updated_at')->paginate(15),
        ]);
    }

    public function answer(Request $request, string $refund): RedirectResponse
    {
        $data = $request->validate(['agree' => 'required|boolean', 'words' => 'nullable|string|max:590', 'offer' => 'nullable|numeric|min:0|max:100000000']);
        $agree = (bool)$data['agree'];
        return $this->run(function () use ($request, $refund, $data, $agree) {
            $r = $this->refunds->storeAnswers($this->mine($request)->findOrFail($refund), $request->user(), $agree, $data['words'] ?? null, isset($data['offer']) ? (float)$data['offer'] : null);
            return !$agree ? translate('Your answer is with E-Ride. They look at what happened and decide.')
                : ($r->sender === StoreRefund::BY_STORE ? translate('Thank you. Now send the money by Mobile Money and write the reference here.') : translate('Thank you. E-Ride holds this money and sends it to the customer.'));
        });
    }

    public function sent(Request $request, string $refund): RedirectResponse
    {
        $data = $request->validate(['reference' => 'required|string|max:78']);
        return $this->run(function () use ($request, $refund, $data) {
            $this->refunds->markSent($this->mine($request)->findOrFail($refund), $request->user(), StoreRefund::BY_STORE, $data['reference']);
            return translate('Marked as sent. The customer was told, and says when they have it.');
        });
    }

    private function run(callable $do): RedirectResponse
    {
        try {
            return back()->with('success', $do());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }
    }
}
