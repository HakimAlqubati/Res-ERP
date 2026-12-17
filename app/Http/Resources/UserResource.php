<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array|Arrayable|JsonSerializable
     */
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'avatar' => $this->avatar_image,
            'email' => $this->email,
            'owner_id' => $this->owner_id,
            'role_id' => $this->roles[0]->id,
            'fcm_token' => $this->fcm_token,
            'branch_is_central_kitchen' => (int) $this->hasCentralKitchen(),
            'branch' => $this->branch,
            'roles' => $this->roles->pluck('name', 'id'),
            'login_auth_type' => setting('login_auth_type'),
            'login_method' => setting('login_method'),
            'branches' => $this
                ->manageBranches()
                ->activePopups()
                ->select('id', 'name', 'type', 'start_date', 'end_date')
                ->get(),
            'managed_stores_ids' => $this->managed_stores_ids,
            'employee' => $this->employee ? tap($this->employee, function ($employee) {
                $employee->salary = 0;
                $employee->avatar = $employee->avatar_image   ;
            }) : null,
            'can_create_advance' => (bool)$this->can_create_advance,
            'can_create_missed_check_requests' => (bool)$this->can_create_missed_check_requests,
            'can_add_branch_order' => (bool)$this->can_add_branch_order,
            'can_send_order_directly_to_store' => $this->canSendOrderDirectlyToStore(),
        ];
    }
}
