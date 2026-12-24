<?php

namespace Modules\PromotionManagement\Service;

use App\Service\BaseService;
use Illuminate\Database\Eloquent\Model;
use Modules\PromotionManagement\Repository\SendNotificationRepositoryInterface;
use Modules\ZoneManagement\Service\CityBroadcast;


class SendNotificationService extends BaseService implements Interfaces\SendNotificationServiceInterface
{
    protected $sendNotificationRepository;

    public function __construct(SendNotificationRepositoryInterface $sendNotificationRepository)
    {
        parent::__construct($sendNotificationRepository);
        $this->sendNotificationRepository = $sendNotificationRepository;
    }

    public function create(array $data): ?Model
    {
        $storeData = [
            'name'=>$data['name'],
            'description'=>$data['description'],
            'targeted_users'=>$data['targeted_users'],
            'kind' => $data['kind'] ?? 'offer',
            'image' => array_key_exists('image', $data) ? fileUploader('push-notification/', APPLICATION_IMAGE_FORMAT, $data['image'] ) : null,
        ];
        $storeData['cities'] = array_values(array_map('intval', $data['cities'] ?? [])) ?: null;
        $model = $this->sendNotificationRepository->create(data: $storeData);
        CityBroadcast::send($storeData['cities'], $data['targeted_users'], $data['name'], $data['description'], $storeData['image'] ?? null, offer: $storeData['kind'] === 'offer');

        return $model;
    }

    public function update(int|string $id, array $data = []): ?Model
    {
        $model = $this->findOne(id: $id);
        $updateData = [
            'name'=> $data['name'],
            'description'=> $data['description'],
            'targeted_users'=> $data['targeted_users'],
            'kind' => $data['kind'] ?? $model->kind,
            'cities' => array_values(array_map('intval', $data['cities'] ?? [])) ?: null,
        ];
        if (array_key_exists('image', $data)) {
            $updateData = array_merge($updateData,[
                'image'=> fileUploader('push-notification/', APPLICATION_IMAGE_FORMAT, $data['image'], $model->image),
            ]);
        } else if (!array_key_exists('old_image', $data))
        {
            $updateData = array_merge($updateData,[ 'image' => null]);
        }

        $model =$this->sendNotificationRepository->update(id: $id, data: $updateData);
        if (array_key_exists('update_and_resend', $data))
        {
            CityBroadcast::send($model->cities, $data['targeted_users'], $data['name'], $data['description'] ?? null, $model->image ?? null, status: (int)$model->is_active, offer: $model->kind === 'offer');
        }
        return $model;
    }
}
