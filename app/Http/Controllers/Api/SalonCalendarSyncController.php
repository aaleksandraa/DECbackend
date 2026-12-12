<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Salon;
use App\Models\Staff;
use App\Models\StaffCalendarConnection;
use App\Services\CalendarFeedService;
use App\Services\GoogleCalendarSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SalonCalendarSyncController extends Controller
{
    public function __construct(
        private readonly CalendarFeedService $calendarFeedService,
        private readonly GoogleCalendarSyncService $googleCalendarSyncService,
    ) {}

    /**
     * Overview of staff calendar sync options for salon owner.
     * GET /api/v1/salon/calendar-sync
     */
    public function index(Request $request): JsonResponse
    {
        $salon = $this->resolveOwnedSalonOrFail($request);

        $staffMembers = Staff::query()
            ->where('salon_id', $salon->id)
            ->where('is_active', true)
            ->orderBy('display_order')
            ->orderBy('name')
            ->get();

        $connections = StaffCalendarConnection::query()
            ->whereIn('staff_id', $staffMembers->pluck('id'))
            ->where('provider', StaffCalendarConnection::PROVIDER_GOOGLE)
            ->get()
            ->keyBy('staff_id');

        $items = $staffMembers->map(function (Staff $staff) use ($connections) {
            $connection = $connections->get($staff->id);
            $links = $this->calendarFeedService->getImportLinks($staff);

            return [
                'staff_id' => $staff->id,
                'staff_name' => $staff->name,
                'has_user_account' => (bool) $staff->user_id,
                'calendar' => $links,
                'google' => [
                    'connected' => (bool) ($connection && $connection->status === StaffCalendarConnection::STATUS_ACTIVE),
                    'status' => $connection?->status,
                    'google_account_email' => $connection?->google_account_email,
                    'last_synced_at' => optional($connection?->last_synced_at)?->toIso8601String(),
                    'last_error' => $connection?->last_error,
                ],
            ];
        })->values();

        return response()->json([
            'salon_id' => $salon->id,
            'salon_name' => $salon->name,
            'google_configured' => $this->googleCalendarSyncService->isConfigured(),
            'staff' => $items,
            'notes' => [
                'Apple/iOS koristi webcal pretplatu po frizeru (link ispod).',
                'Brzi Google sync: svaki frizer poveže svoj Google nalog u svojim Podešavanjima.',
                'Google pretplata preko ICS linka može kasniti; OAuth push je brži.',
            ],
        ]);
    }

    /**
     * Regenerate ICS feed token for one staff member (salon owner).
     * POST /api/v1/salon/calendar-sync/staff/{staff}/regenerate
     */
    public function regenerate(Request $request, Staff $staff): JsonResponse
    {
        $salon = $this->resolveOwnedSalonOrFail($request);

        if ((int) $staff->salon_id !== (int) $salon->id) {
            return response()->json(['message' => 'Zaposleni ne pripada vašem salonu.'], 403);
        }

        $this->calendarFeedService->regenerateFeedToken($staff);
        $staff->refresh();

        return response()->json([
            'message' => 'Kalendar link je regenerisan.',
            'staff_id' => $staff->id,
            'calendar' => $this->calendarFeedService->getImportLinks($staff),
        ]);
    }

    private function resolveOwnedSalonOrFail(Request $request): Salon
    {
        $user = $request->user();

        if (!$user || !$user->isSalonOwner()) {
            abort(response()->json([
                'message' => 'Samo vlasnik salona može pregledati calendar sync salona.',
            ], 403));
        }

        $user->loadMissing('ownedSalon');
        $salon = $user->ownedSalon;

        if (!$salon) {
            abort(response()->json([
                'message' => 'Salon nije pronađen.',
            ], 404));
        }

        return $salon;
    }
}
