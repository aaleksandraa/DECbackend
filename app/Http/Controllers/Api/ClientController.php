<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendClientCampaignEmail;
use App\Models\Appointment;
use App\Models\Salon;
use App\Models\Service;
use App\Models\Staff;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class ClientController extends Controller
{
    /**
     * Get clients for salon owner or staff member.
     * Supports filtering by staff, service(s), service category and last visit period.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        [$salonId] = $this->resolveSalonContext($user);
        if (!$salonId) {
            return response()->json(['message' => 'Salon not found'], 404);
        }

        $directory = $this->buildClientDirectoryQuery($request, $salonId);
        $perPage = max(1, min((int) $request->input('per_page', 25), 100));
        $page = max(1, (int) $request->input('page', 1));

        if ($directory['empty']) {
            return response()->json([
                'clients' => [],
                'total' => 0,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => 0,
                'filters' => $directory['filters'],
                'applied_filters' => $directory['applied_filters'],
            ]);
        }

        $paginator = $directory['query']->paginate($perPage, ['*'], 'page', $page);
        $clients = $paginator->getCollection()
            ->map(fn($client) => $this->formatClientSummary($client))
            ->values();

        return response()->json([
            'clients' => $clients,
            'total' => $paginator->total(),
            'per_page' => $perPage,
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'filters' => $directory['filters'],
            'applied_filters' => $directory['applied_filters'],
        ]);
    }

    /**
     * Export all clients matching the current filters as CSV.
     */
    public function export(Request $request)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        [$salonId, $salonName] = $this->resolveSalonContext($user);
        if (!$salonId) {
            return response()->json(['message' => 'Salon not found'], 404);
        }

        $directory = $this->buildClientDirectoryQuery($request, $salonId);
        $safeSalonName = preg_replace('/[^A-Za-z0-9_-]+/', '-', trim($salonName)) ?: 'salon';
        $filename = 'klijenti-' . $safeSalonName . '-' . now()->format('Y-m-d-His') . '.csv';

        return response()->streamDownload(function () use ($directory) {
            $output = fopen('php://output', 'w');
            fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

            fputcsv($output, [
                'Ime i prezime',
                'Email',
                'Telefon',
                'Ukupno termina',
                'Zavrseni termini',
                'Zadnja posjeta',
                'Ukupno potroseno',
                'Clan od',
            ]);

            if (!$directory['empty']) {
                $page = 1;
                $perPage = 500;

                do {
                    $clients = (clone $directory['query'])
                        ->forPage($page, $perPage)
                        ->get();

                    foreach ($clients as $client) {
                        $client = $this->formatClientSummary($client);

                        fputcsv($output, [
                            $client['name'],
                            $client['email'],
                            $client['phone'],
                            $client['total_appointments'],
                            $client['completed_appointments'],
                            $client['last_visit'],
                            number_format((float) $client['total_spent'], 2, '.', ''),
                            $client['member_since'],
                        ]);
                    }

                    $page++;
                } while ($clients->count() === $perPage);
            }

            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Get client details with appointment history.
     */
    public function show(Request $request, int $clientId): JsonResponse
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        [$salonId] = $this->resolveSalonContext($user);
        if (!$salonId) {
            return response()->json(['message' => 'Salon not found'], 404);
        }

        $perPage = max(1, min((int) $request->input('per_page', 25), 100));
        $page = max(1, (int) $request->input('page', 1));

        $appointmentsQuery = Appointment::with(['service', 'staff.user'])
            ->where('client_id', $clientId)
            ->where('salon_id', $salonId)
            ->orderBy('date', 'desc')
            ->orderBy('time', 'desc');

        $allForStats = (clone $appointmentsQuery)->get();

        if ($allForStats->isEmpty()) {
            return response()->json(['message' => 'Client not found'], 404);
        }

        $paginator = $appointmentsQuery->paginate($perPage, ['*'], 'page', $page);
        $appointments = $paginator->getCollection();

        $client = User::find($clientId);

        if (!$client) {
            return response()->json(['message' => 'Client not found'], 404);
        }

        $recognizedCompletedAppointments = $allForStats->filter(
            fn (Appointment $appointment) => $appointment->isRecognizedCompleted()
        );

        $totalSpent = $recognizedCompletedAppointments->sum('total_price');
        $totalAppointments = $allForStats->where('status', '!=', 'cancelled')->count();

        return response()->json([
            'client' => [
                'id' => $client->id,
                'name' => $client->name,
                'email' => $client->email,
                'phone' => $client->phone,
                'avatar' => $client->avatar,
                'created_at' => $client->created_at,
            ],
            'stats' => [
                'total_appointments' => $totalAppointments,
                'completed_appointments' => $recognizedCompletedAppointments->count(),
                'cancelled_appointments' => $allForStats->where('status', 'cancelled')->count(),
                'total_spent' => $totalSpent,
            ],
            'appointments' => $appointments->map(function ($appointment) {
                $effectiveStatus = $appointment->isRecognizedCompleted() ? 'completed' : $appointment->status;

                return [
                    'id' => $appointment->id,
                    'date' => $appointment->date->format('Y-m-d'),
                    'time' => $appointment->time,
                    'status' => $effectiveStatus,
                    'total_price' => $appointment->total_price,
                    'services' => [$appointment->service ? $appointment->service->name : 'N/A'],
                    'staff' => $appointment->staff && $appointment->staff->user ? $appointment->staff->user->name : null,
                    'notes' => $appointment->notes,
                ];
            }),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Send email to selected clients.
     * Supports personalization placeholders: {ime}, {korisnicko_ime}, {name}
     */
    public function sendEmail(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        [$salonId, $salonName] = $this->resolveSalonContext($user);
        if (!$salonId) {
            return response()->json(['message' => 'Salon not found'], 404);
        }

        $validated = $request->validate([
            'client_ids' => 'required|array|min:1|max:1000',
            'client_ids.*' => 'integer|exists:users,id',
            'subject' => 'required|string|max:255',
            'message' => 'required|string|max:10000',
        ]);

        $clientIds = array_values(array_unique(array_map('intval', $validated['client_ids'])));
        $subjectTemplate = $validated['subject'];
        $messageTemplate = $validated['message'];

        // Security: only allow emailing clients who have appointments at this salon.
        $allowedClientIds = Appointment::query()
            ->where('salon_id', $salonId)
            ->where('status', '!=', 'cancelled')
            ->whereIn('client_id', $clientIds)
            ->distinct()
            ->pluck('client_id')
            ->map(fn($id) => (int) $id)
            ->all();

        if (empty($allowedClientIds)) {
            return response()->json([
                'message' => 'Nijedan izabrani korisnik nije klijent ovog salona.',
                'sent' => 0,
                'failed' => 0,
                'skipped_not_client' => count($clientIds),
                'skipped_missing_email' => 0,
            ], 422);
        }

        $campaignLockKey = "client-email-campaign:salon:{$salonId}:user:{$user->id}";
        if (!Cache::add($campaignLockKey, true, now()->addMinutes(2))) {
            return response()->json([
                'message' => 'Slanje emailova je vec pokrenuto. Sacekajte nekoliko minuta prije novog slanja.',
            ], 429);
        }

        $clients = User::whereIn('id', $allowedClientIds)->get(['id', 'email']);

        $queuedCount = 0;
        $skippedNoEmail = 0;
        $fromName = trim($salonName) !== '' ? $salonName : (string) config('mail.from.name');
        $delaySeconds = 0;

        foreach ($clients as $client) {
            if (empty($client->email)) {
                $skippedNoEmail++;
                continue;
            }

            SendClientCampaignEmail::dispatch(
                $salonId,
                (int) $client->id,
                $subjectTemplate,
                $messageTemplate,
                $fromName
            )->delay(now()->addSeconds($delaySeconds));

            $queuedCount++;
            $delaySeconds += 3;
        }

        $skippedNotClient = count(array_diff($clientIds, $allowedClientIds));

        if ($queuedCount === 0) {
            Cache::forget($campaignLockKey);

            return response()->json([
                'message' => 'Nijedan izabrani klijent nema email adresu.',
                'queued' => 0,
                'sent' => 0,
                'failed' => 0,
                'skipped_not_client' => $skippedNotClient,
                'skipped_missing_email' => $skippedNoEmail,
            ], 422);
        }

        \Log::info('Client email campaign queued', [
            'salon_id' => $salonId,
            'user_id' => $user->id,
            'queued' => $queuedCount,
            'skipped_missing_email' => $skippedNoEmail,
        ]);

        return response()->json([
            'message' => "Email kampanja je zakazana za {$queuedCount} klijenata.",
            'queued' => $queuedCount,
            'sent' => 0,
            'failed' => 0,
            'skipped_not_client' => $skippedNotClient,
            'skipped_missing_email' => $skippedNoEmail,
            'send_interval_seconds' => 3,
            'placeholders' => ['{ime}', '{korisnicko_ime}', '{name}'],
        ]);
    }

    /**
     * Build the shared filtered client query plus filter metadata.
     */
    private function buildClientDirectoryQuery(Request $request, int $salonId): array
    {
        $search = trim((string) $request->input('search', ''));
        $sortBy = (string) $request->input('sort_by', 'last_visit');
        $sortDirection = strtolower((string) $request->input('sort_direction', 'desc'));
        $lastVisitFilter = (string) $request->input('last_visit_filter', 'all');
        $appointmentFilter = (string) $request->input('appointment_filter', 'all');

        if (!in_array($sortBy, ['name', 'total_appointments', 'total_spent', 'last_visit', 'member_since'], true)) {
            $sortBy = 'last_visit';
        }

        if (!in_array($sortDirection, ['asc', 'desc'], true)) {
            $sortDirection = 'desc';
        }

        if (!in_array($appointmentFilter, ['all', 'upcoming'], true)) {
            $appointmentFilter = 'all';
        }

        $staffIds = $this->normalizeIntArray($request->input('staff_ids', []));
        $serviceIds = $this->normalizeIntArray($request->input('service_ids', []));
        $serviceCategories = $this->normalizeStringArray($request->input('service_categories', []));

        $serviceOptions = Service::query()
            ->where('salon_id', $salonId)
            ->orderBy('name')
            ->get(['id', 'name', 'category']);

        $categoryOptions = $serviceOptions
            ->pluck('category')
            ->filter(fn($category) => is_string($category) && trim($category) !== '')
            ->map(fn($category) => trim((string) $category))
            ->unique()
            ->sort()
            ->values();

        $categoryServiceIds = [];
        if (!empty($serviceCategories)) {
            $categoryServiceIds = $serviceOptions
                ->whereIn('category', $serviceCategories)
                ->pluck('id')
                ->map(fn($id) => (int) $id)
                ->all();
        }

        $resolvedServiceIds = array_values(array_unique(array_merge($serviceIds, $categoryServiceIds)));

        $staffOptions = Staff::query()
            ->with('user:id,name')
            ->where('salon_id', $salonId)
            ->orderBy('name')
            ->get(['id', 'name', 'user_id'])
            ->map(function (Staff $staff) {
                $displayName = trim((string) ($staff->name ?: ($staff->user?->name ?? '')));
                if ($displayName === '') {
                    $displayName = 'Zaposleni #' . $staff->id;
                }

                return [
                    'id' => (int) $staff->id,
                    'name' => $displayName,
                ];
            })
            ->values();

        $filters = [
            'staff' => $staffOptions,
            'services' => $serviceOptions->map(fn($service) => [
                'id' => (int) $service->id,
                'name' => $service->name,
                'category' => $service->category,
            ])->values(),
            'categories' => $categoryOptions,
        ];

        $appliedFilters = [
            'search' => $search,
            'last_visit_filter' => $lastVisitFilter,
            'appointment_filter' => $appointmentFilter,
            'staff_ids' => $staffIds,
            'service_ids' => $serviceIds,
            'service_categories' => $serviceCategories,
        ];

        if ((!empty($serviceIds) || !empty($serviceCategories)) && empty($resolvedServiceIds)) {
            return [
                'query' => null,
                'empty' => true,
                'filters' => $filters,
                'applied_filters' => $appliedFilters,
            ];
        }

        $query = Appointment::query()
            ->join('users', 'users.id', '=', 'appointments.client_id')
            ->where('appointments.salon_id', $salonId)
            ->where('appointments.status', '!=', 'cancelled');

        if (!empty($staffIds)) {
            $query->whereIn('appointments.staff_id', $staffIds);
        }

        if (!empty($resolvedServiceIds)) {
            $this->applyServiceFilter($query, $resolvedServiceIds);
        }

        if ($search !== '') {
            $searchLower = mb_strtolower($search);
            $searchLike = '%' . $searchLower . '%';

            $query->where(function ($q) use ($searchLike) {
                $q->whereRaw('LOWER(users.name) LIKE ?', [$searchLike])
                    ->orWhereRaw('LOWER(users.email) LIKE ?', [$searchLike])
                    ->orWhereRaw('LOWER(COALESCE(users.phone, \'\')) LIKE ?', [$searchLike]);
            });
        }

        $recognizedCountCase = Appointment::recognizedCompletedCountCaseExpression('appointments');
        $recognizedRevenueCase = Appointment::recognizedRevenueCaseExpression('appointments');
        $recognizedBindings = Appointment::recognizedRevenueBindings();

        $query
            ->select([
                'users.id',
                'users.name',
                'users.email',
                'users.phone',
                'users.avatar',
            ])
            ->selectRaw('COUNT(appointments.id) as total_appointments')
            ->selectRaw("SUM({$recognizedCountCase}) as completed_appointments", $recognizedBindings)
            ->selectRaw("SUM({$recognizedRevenueCase}) as total_spent", $recognizedBindings)
            ->selectRaw('MAX(appointments.date) as last_visit')
            ->selectRaw('MIN(appointments.created_at) as member_since')
            ->groupBy('users.id', 'users.name', 'users.email', 'users.phone', 'users.avatar');

        $cutoffDate = $this->resolveLastVisitCutoffDate($lastVisitFilter);
        if ($cutoffDate) {
            $query->havingRaw('MAX(appointments.date) >= ?', [$cutoffDate->format('Y-m-d')]);
        }

        if ($appointmentFilter === 'upcoming') {
            $now = now(config('app.business_timezone', 'Europe/Sarajevo'));
            $today = $now->format('Y-m-d');
            $currentTime = $now->format('H:i');
            $statusPlaceholders = implode(', ', array_fill(0, count(Appointment::BLOCKING_STATUSES), '?'));

            $query->havingRaw(
                "SUM(CASE WHEN ((appointments.date > ? OR (appointments.date = ? AND appointments.time >= ?)) AND appointments.status IN ({$statusPlaceholders})) THEN 1 ELSE 0 END) > 0",
                array_merge([$today, $today, $currentTime], Appointment::BLOCKING_STATUSES)
            );
        }

        $sortColumns = [
            'name' => 'users.name',
            'total_appointments' => 'total_appointments',
            'total_spent' => 'total_spent',
            'last_visit' => 'last_visit',
            'member_since' => 'member_since',
        ];
        $query->orderBy($sortColumns[$sortBy] ?? 'last_visit', $sortDirection);

        return [
            'query' => $query,
            'empty' => false,
            'filters' => $filters,
            'applied_filters' => $appliedFilters,
        ];
    }

    private function formatClientSummary($client): array
    {
        $lastVisit = $client->last_visit ? Carbon::parse($client->last_visit)->format('Y-m-d') : null;
        $memberSince = $client->member_since ? Carbon::parse($client->member_since)->toIso8601String() : null;

        return [
            'id' => (int) $client->id,
            'name' => $client->name,
            'email' => $client->email,
            'phone' => $client->phone,
            'avatar' => $client->avatar,
            'total_appointments' => (int) $client->total_appointments,
            'completed_appointments' => (int) $client->completed_appointments,
            'last_visit' => $lastVisit,
            'total_spent' => round((float) $client->total_spent, 2),
            'member_since' => $memberSince,
        ];
    }

    /**
     * Resolve salon context for salon owner or staff user.
     *
     * @return array{0:?int,1:string}
     */
    private function resolveSalonContext(User $user): array
    {
        if ($user->role === 'salon') {
            $salon = Salon::where('owner_id', $user->id)->first();
            return [$salon?->id, (string) ($salon?->name ?? '')];
        }

        if ($user->role === 'frizer') {
            $staff = Staff::where('user_id', $user->id)->first();
            if (!$staff) {
                return [null, ''];
            }

            $salon = Salon::find($staff->salon_id);
            return [(int) $staff->salon_id, (string) ($salon?->name ?? '')];
        }

        return [null, ''];
    }

    /**
     * Normalize incoming value into unique positive integer array.
     */
    private function normalizeIntArray(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (!is_array($value)) {
            return [];
        }

        $normalized = [];
        foreach ($value as $item) {
            if (is_numeric($item)) {
                $intValue = (int) $item;
                if ($intValue > 0) {
                    $normalized[] = $intValue;
                }
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Normalize incoming value into unique non-empty string array.
     */
    private function normalizeStringArray(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (!is_array($value)) {
            return [];
        }

        $normalized = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                continue;
            }

            $trimmed = trim($item);
            if ($trimmed !== '') {
                $normalized[] = $trimmed;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Apply filtering by single/multiple services (supports service_id + JSON service_ids).
     */
    private function applyServiceFilter($query, array $serviceIds): void
    {
        $query->where(function ($q) use ($serviceIds) {
            $q->whereIn('appointments.service_id', $serviceIds);

            foreach ($serviceIds as $serviceId) {
                $q->orWhereJsonContains('appointments.service_ids', $serviceId)
                    ->orWhereJsonContains('appointments.service_ids', (string) $serviceId);
            }
        });
    }

    /**
     * Convert last visit filter key to cutoff date.
     */
    private function resolveLastVisitCutoffDate(string $filter): ?Carbon
    {
        $filter = trim(strtolower($filter));
        if ($filter === '' || $filter === 'all') {
            return null;
        }

        $daysMap = [
            'week' => 7,
            'month' => 30,
            '3months' => 90,
            '6months' => 180,
            'year' => 365,
        ];

        if (isset($daysMap[$filter])) {
            return now()->subDays($daysMap[$filter])->startOfDay();
        }

        if (preg_match('/^(\d+)\s*d$/', $filter, $matches)) {
            return now()->subDays((int) $matches[1])->startOfDay();
        }

        return null;
    }

}
