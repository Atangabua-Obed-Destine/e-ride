<?php

namespace Modules\UserManagement\Service;

use App\Service\BaseService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Modules\UserManagement\Repository\UserAddressRepositoryInterface;
use Modules\UserManagement\Repository\UserRepositoryInterface;
use Modules\ZoneManagement\Lib\Cities;

class EmployeeService extends BaseService implements Interfaces\EmployeeServiceInterface
{
    protected $userRepository;
    protected $userAddressRepository;

    public function __construct(UserRepositoryInterface $userRepository, UserAddressRepositoryInterface $userAddressRepository)
    {
        parent::__construct($userRepository);
        $this->userRepository = $userRepository;
        $this->userAddressRepository = $userAddressRepository;
    }

    public function create(array $data): ?Model
    {
        return DB::transaction(function () use ($data) {
            $employeeData = $data;
            $identityImages = [];
            if (array_key_exists('identity_images', $data)) {
                foreach ($data['identity_images'] as $image) {
                    $identityImages[] = fileUploader('employee/identity/', APPLICATION_IMAGE_FORMAT, $image);
                }
            }
            $employeeData = array_merge($employeeData, [
                'identification_image' => $identityImages,
                'is_active' => 1,
                'user_type' => 'admin-employee',
                'password' => bcrypt($data['password']),
            ]);
            if (array_key_exists('profile_image', $data)) {
                $profileImage = fileUploader('employee/profile/', APPLICATION_IMAGE_FORMAT, $data['profile_image']);
                $employeeData = array_merge($employeeData, [
                    'profile_image' => $profileImage
                ]);
            }

            $employee = $this->userRepository->create(data: $employeeData);
            $address = [
                'user_id' => $employee?->id,
                'address' => $data['address']
            ];
            $this->userAddressRepository->create(data: $address);

            $this->storeModulePermission($data['permission'], $employee, $data['role_id']);
            $this->giveCities((string)$employee->id, $data);

            return $employee;
        });
    }

    public function update(int|string $id, array $data = []): ?Model
    {
        return DB::transaction(function () use ($id, $data) {
            $employee = $this->userRepository->findOneBy(criteria: ['id' => $id, 'user_type' => 'admin-employee']);
            $employeeData = $data;
            if (array_key_exists('existing_identity_images', $data)) {
                $oldIdentityImages = $data['existing_identity_images'];
                foreach ((array)($employee?->identification_image ?? []) as $id_image) {
                    if (!in_array($id_image, $oldIdentityImages)) {
                        fileRemover('employee/identity/', $id_image);
                    }
                }
            }

            if (array_key_exists('identity_images', $data)) {
                foreach ($data['identity_images'] as $image) {
                    $newIdentityImages[] = fileUploader('employee/identity/', APPLICATION_IMAGE_FORMAT, $image);
                }
            }
            $identityImages = array_merge($oldIdentityImages ?? [], $newIdentityImages ?? []);


            if (array_key_exists('other_documents', $data)) {
                $otherDocuments = [];
                $extension = '';
                foreach ($data['other_documents'] as $doc) {
                    $extension = $doc->getClientOriginalExtension();
                    $otherDocuments[] = fileUploader('employee/document/', $extension, $doc, $employee?->other_documents);
                }
                if (!is_null($employee?->other_documents)) {
                    foreach ($employee?->other_documents as $doc) {
                        fileRemover('employee/document/', $doc);
                    }
                }
            } else {
                $otherDocuments = $employee?->other_documents;
            }
            if (array_key_exists('profile_image', $data)) {
                $profileImage = fileUploader('employee/profile/', APPLICATION_IMAGE_FORMAT, $data['profile_image'], $employee?->profile_image);
                $employeeData = array_merge($employeeData, [
                    'profile_image' => $profileImage
                ]);
            }
            if (array_key_exists('password', $data) && $data['password'] != null) {
                $password = bcrypt($data['password']);
                $employeeData = array_merge($employeeData, [
                    'password' => $password
                ]);
            } else {
                unset($employeeData['password']);
            }
            $employeeData = array_merge($employeeData, [
                'identification_image' => $identityImages,
                'other_documents' => $otherDocuments,
                'role_id' => $data['role_id'] ?? $employee?->role_id,
                'is_active' => $employee?->is_active ?? 1,
            ]);
            if ($data['permission'] ?? null) {
                $employee?->moduleAccess()->delete();
                $this->storeModulePermission($data['permission'], $employee, $data['role_id']);
            }
            $employee = $this->userRepository->update(id: $id, data: $employeeData);
            if (array_key_exists('address', $data)) {
                $address = $this->userAddressRepository->findOneBy(criteria: ['user_id' => $id]);
                $addressData = [
                    'user_id' => $id,
                    'address' => $data['address']
                ];
                $this->userAddressRepository->update(id: $address?->id, data: $addressData);
            }
            $this->giveCities((string)$id, $data);

            return $employee;
        });
    }

    /** The cities a manager is limited to; none: every city. */
    private function giveCities(string $employeeId, array $data): void
    {
        if (!array_key_exists('cities_shown', $data)) {
            return;
        }
        // The main city of each: a town served with another comes with it.
        $ids = collect($data['cities'] ?? [])->map(fn($id) => Cities::get($id)['area_id'] ?? null)->filter()->unique();
        DB::table('employee_cities')->where('user_id', $employeeId)->whereNotIn('city_id', $ids->all() ?: [0])->delete();
        foreach ($ids as $city) {
            DB::table('employee_cities')->insertOrIgnore(['user_id' => $employeeId, 'city_id' => $city, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function storeModulePermission($permissions, $employee, $role_id)
    {
        foreach ($permissions as $key => $permission) {
            $employee->moduleAccess()->create([
                'role_id' => $role_id,
                'module_name' => $key,
                'view' => in_array('view', $permission),
                'add' => in_array('add', $permission),
                'update' => in_array('update', $permission),
                'delete' => in_array('delete', $permission),
                'log' => in_array('log', $permission),
                'export' => in_array('export', $permission) ? 1 : 0,
            ]);
        }
        return true;
    }

    public function index(array $criteria = [], array $relations = [], array $whereHasRelations = [], array $orderBy = [], ?int $limit = null, ?int $offset = null, array $withCountQuery = [], array $appends = [], array $groupBy = []): Collection|LengthAwarePaginator
    {
        $data = [];
        $data['user_type'] = 'admin-employee';
        if (array_key_exists('status', $criteria) && $criteria['status'] !== 'all') {
            $data['is_active'] = $criteria['status'] == 'active' ? 1 : 0;
        }
        $searchData = [];
        if (array_key_exists('search', $criteria) && $criteria['search'] != '') {
            $searchData['fields'] = ['full_name', 'first_name', 'last_name', 'phone', 'email'];
            $searchData['value'] = $criteria['search'];
        }
        return $this->baseRepository->getBy(criteria: $data, searchCriteria: $searchData, relations: $relations, orderBy: $orderBy, limit: $limit, offset: $offset, withCountQuery: $withCountQuery);
    }

    public function export(array $criteria = [], array $relations = [], array $orderBy = [], ?int $limit = null, ?int $offset = null, array $withCountQuery = []): Collection|LengthAwarePaginator|\Illuminate\Support\Collection
    {
        return $this->index(criteria: $criteria, relations: $relations, orderBy: $orderBy)->map(function ($item) {
            return [
                'Name' => $item['first_name'] . ' ' . $item['last_name'],
                'Email' => $item['email'],
                'Phone' => $item['phone'],
                'Identification Number' => $item['identification_number'],
                'Identification Type' => $item['identification_type'],
                'User Type' => $item['user_type'],
                'Role' => $item?->role?->name,
                'Modules' => json_encode($item?->role?->modules),
                'Status' => $item['is_active'] ? 'Active' : 'Inactive'
            ];
        });
    }

}
