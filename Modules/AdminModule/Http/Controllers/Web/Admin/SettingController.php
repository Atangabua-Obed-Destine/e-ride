<?php

namespace Modules\AdminModule\Http\Controllers\Web\Admin;

use App\Http\Controllers\BaseController;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;
use Modules\AdminModule\Http\Requests\EmployeeUpdateApiRequest;
use Modules\AdminModule\Http\Requests\EmployeeUpdateSettingRequest;
use Modules\UserManagement\Service\Interfaces\EmployeeServiceInterface;

class SettingController extends BaseController
{
    protected $employeeService;

    public function __construct(EmployeeServiceInterface $employeeService)
    {
        parent::__construct($employeeService);
        $this->employeeService = $employeeService;
    }

    public function index(?Request $request, string $type = null): View|Collection|LengthAwarePaginator|null|callable|RedirectResponse
    {
        return view('adminmodule::profile-settings');
    }

    public function update(EmployeeUpdateSettingRequest $request, $id)
    {
        // One's own profile, and only these fields: never the account type, the role or the permissions.
        abort_unless((string)$id === (string)auth()->id(), 403);
        $this->employeeService->update(id: $id, data: $request->only(['first_name', 'last_name', 'email', 'phone', 'password', 'profile_image'])
            + ['existing_identity_images' => (array)(auth()->user()->identification_image ?? [])]);
        Toastr::success(translate(DEFAULT_200['message']));
        return back();

    }
}
