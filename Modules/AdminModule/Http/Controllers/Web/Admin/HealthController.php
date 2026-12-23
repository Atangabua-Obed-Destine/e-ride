<?php

namespace Modules\AdminModule\Http\Controllers\Web\Admin;

use App\Lib\Health;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/** System health: every part E-Ride leans on, for head office; and one word for an outside watcher. */
class HealthController extends Controller
{
    public function index(): View
    {
        return view('adminmodule::health', ['health' => Health::last(), 'details' => ['PHP' => PHP_VERSION, 'Laravel' => app()->version(), 'Server time' => now()->format('d/m/Y H:i')]]);
    }

    /** /health: 200 "ok" or 503 "down". Nothing about what is wrong: anybody can read it. */
    public function outside(): JsonResponse
    {
        $last = Health::last();
        $down = $last['stale'] || collect($last['parts'])->contains(fn($p) => $p['level'] === 'down' && in_array($p['key'], ['database', 'cache', 'disk'], true));
        return response()->json(['status' => $down ? 'down' : 'ok'], $down ? 503 : 200)->header('Cache-Control', 'no-store');
    }
}
