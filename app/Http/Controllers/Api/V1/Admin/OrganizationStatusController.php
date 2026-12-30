<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrganizationResource;
use App\Models\Organization;
use App\Services\OrganizationService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OrganizationStatusController extends Controller
{
    /**
     * Handle the incoming request.
     */


    public function __invoke(
        Request $request,
        Organization $organization,
        OrganizationService $service
    ) {
        $this->authorize('updateStatus', $organization);

        $data = $request->validate([
            'status' => [
                'required',
                Rule::in(['active', 'suspended', 'archived']),
            ],
            'reason' => [
                'required',
                'string',
                'max:1000',
            ],
        ]);

        $updated = $service->changeStatus(
            $request->user(),
            $organization,
            $data['status'],
            $data['reason']
        );

        return new OrganizationResource($updated);
    }
}
