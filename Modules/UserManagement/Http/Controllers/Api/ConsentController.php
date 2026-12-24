<?php

namespace Modules\UserManagement\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Modules\UserManagement\Entities\User;
use Modules\UserManagement\Lib\Consents;

/** What the signed-in person said yes to, and changing their mind about offers and news. */
class ConsentController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(responseFormatter(DEFAULT_200, $this->answers()));
    }

    /** terms: 1 (they agree); offers: 0 or 1. Either or both. */
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['terms' => 'sometimes|accepted', 'offers' => 'sometimes|boolean']);
        if ($validator->fails()) {
            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $user = auth()->user();
        Consents::save($user->id, $request->filled('terms') ? true : null, $request->filled('offers') ? $request->boolean('offers') : null, $user->user_type === DRIVER ? 'driver_app' : 'app');
        return response()->json(responseFormatter(DEFAULT_UPDATE_200, $this->answers()));
    }

    private function answers(): array
    {
        $id = auth()->id();
        $offers = User::where('id', $id)->value('offers_ok');
        return ['ask_terms' => Consents::stillToAsk($id), 'offers_ok' => $offers === null ? null : (bool)$offers];
    }
}
