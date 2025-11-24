<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmployeeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nik' => $this->nik,
            'name' => $this->name,
            'phone' => $this->phone,
            'gender' => $this->gender,
            'birth_place' => $this->birth_place,
            'birth_date' => $this->birth_date->format('Y-m-d'),
            'join_date' => $this->join_date->format('Y-m-d'),
            'exit_date' => $this->exit_date?->format('Y-m-d'),
            'status' => $this->status,
            'project' => $this->whenLoaded('projects', function () {
                return $this->projects->first() ? [
                    'id' => $this->projects->first()->id,
                    'name' => $this->projects->first()->name,
                ] : null;
            }),
            'created_at' => $this->created_at->toISOString(),
            'updated_at' => $this->updated_at->toISOString(),
        ];
    }
}
