<?php

namespace Modules\UserManagement\Http\Controllers\Web\Admin;

use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\UserManagement\Lib\TestAccounts;

/** Marks a customer or driver as a test account (training, the closed test), or back. */
class TestAccountController extends Controller
{
    use AuthorizesRequests;

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->authorize('user_edit');
        $user = DB::table('users')->where('id', $id)->whereIn('user_type', [CUSTOMER, DRIVER])->first();
        abort_if(!$user, 404);
        $test = $request->boolean('test');
        TestAccounts::set($id, $test);
        Toastr::success($test
            ? translate('Marked as a test account. Its trips and fees stay out of the earning reports and the revenue share.')
            : translate('No longer a test account. Its trips and fees count again.'));
        return back();
    }
}
