<?php

namespace Modules\AdminModule\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class FirebaseSubscribeController extends Controller
{
    protected $messaging;

    public function __construct()
    {
        $this->messaging = app('firebase.messaging');
    }

    public function subscribeToTopic(Request $request)
    {
        $request->validate([
            'token' => 'required|string',
            'topic' => 'nullable|string',
        ]);

        $token = $request->input('token');
        // Which alerts ring here is decided by who is signed in, not by the page.
        [$listen, $stop] = \App\Lib\StaffAlert::topics($request->user());

        try {
            if($this->messaging){
                foreach ($listen as $topic) {
                    $this->messaging->subscribeToTopic($topic, $token);
                }
                foreach ($stop as $topic) {
                    $this->messaging->unsubscribeFromTopic($topic, $token);
                }
                return response()->json(['message' => 'Successfully subscribed to topic'], 200);
            }
            return response()->json(['message' => 'Unauthorized'], 401);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }
}
