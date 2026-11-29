<?php

namespace App\Http\Controllers\Api\Admin\Concerns;

use App\Models\Salon;
use App\Models\User;
use Illuminate\Http\JsonResponse;

trait ResolvesSalonOwner
{
    protected function resolveSalonOwner(?User $user): ?Salon
    {
        if (!$user || !method_exists($user, 'isSalonOwner') || !$user->isSalonOwner()) {
            return null;
        }

        $user->loadMissing('ownedSalon');

        return $user->ownedSalon;
    }

    protected function salonOwnerForbiddenResponse(): JsonResponse
    {
        return response()->json([
            'error' => 'Samo vlasnik salona moze upravljati drustvenim mrezama integracijom.',
            'code' => 'salon_owner_required',
        ], 403);
    }
}
