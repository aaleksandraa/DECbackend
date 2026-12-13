<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Salon;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    /**
     * Get dashboard statistics for salon owner.
     *
     * This endpoint is optimized for performance:
     * - Uses database aggregation instead of loading all records
     * - Caches results for 5 minutes
     * - Returns all stats in single response
     */
    public function salonStats(Request $request)
    {
        $user = $request->user();

        if (!$user->isSalonOwner()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $salonId = $user->ownedSalon->id;

        // Cache key unique to this salon
        $cacheKey = "salon_dashboard_stats_{$salonId}";

        // Cache for 5 minutes (300 seconds)
        $stats = Cache::remember($cacheKey, 300, function () use ($salonId) {
            $today = Carbon::today();
            $todayFormatted = $today->format('Y-m-d');

            // Today's appointments count
            $todayCount = Appointment::where('salon_id', $salonId)
                ->whereDate('date', $todayFormatted)
                ->count();

            $todayPendingCount = Appointment::where('salon_id', $salonId)
                ->whereDate('date', $todayFormatted)
                ->where('status', 'pending')
                ->count();

            // This month's appointments count
            $monthStart = $today->copy()->startOfMonth()->format('Y-m-d');
            $monthEnd = $today->copy()->endOfMonth()->format('Y-m-d');

            $monthlyCount = Appointment::where('salon_id', $salonId)
                ->whereBetween('date', [$monthStart, $monthEnd])
                ->count();

            // This week's revenue (completed + expired confirmed/in_progress fallback)
            $weekAgo = $today->copy()->subDays(7)->format('Y-m-d');

            $weeklyRevenueQuery = Appointment::where('salon_id', $salonId)
                ->whereBetween('date', [$weekAgo, $todayFormatted])
            ;

            $weeklyRevenue = Appointment::applyRecognizedCompletedFilter($weeklyRevenueQuery)
                ->sum('total_price');

            return [
                'today_count' => $todayCount,
                'today_pending_count' => $todayPendingCount,
                'monthly_count' => $monthlyCount,
                'weekly_revenue' => (float) $weeklyRevenue,
            ];
        });

        // Get salon rating (not cached as it changes less frequently)
        $salon = Salon::find($salonId);
        $stats['average_rating'] = $salon->rating ?? 0;
        $stats['review_count'] = $salon->review_count ?? 0;

        return response()->json($stats);
    }

    /**
     * Get today's appointments for salon dashboard.
     * Separate endpoint to avoid loading all appointment data in stats call.
     */
    public function todayAppointments(Request $request)
    {
        $user = $request->user();

        if (!$user->isSalonOwner()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $salonId = $user->ownedSalon->id;
        $today = Carbon::today()->format('Y-m-d');

        $appointments = Appointment::where('salon_id', $salonId)
            ->whereDate('date', $today)
            ->with(['staff:id,name', 'service:id,name'])
            ->orderBy('time', 'asc')
            ->get()
            ->map(function ($appointment) {
                return [
                    'id' => $appointment->id,
                    'time' => $appointment->time,
                    'end_time' => $appointment->end_time,
                    'date' => $appointment->date,
                    'client_id' => $appointment->client_id,
                    'client_name' => $appointment->client_name,
                    'client_phone' => $appointment->client_phone,
                    'client_email' => $appointment->client_email,
                    'status' => $appointment->status,
                    'total_price' => $appointment->total_price,
                    'is_guest' => $appointment->is_guest,
                    'staff' => $appointment->staff ? [
                        'id' => $appointment->staff->id,
                        'name' => $appointment->staff->name,
                    ] : null,
                    'service' => $appointment->service ? [
                        'id' => $appointment->service->id,
                        'name' => $appointment->service->name,
                    ] : null,
                ];
            });

        return response()->json($appointments);
    }

    /**
     * Get dashboard statistics for staff member.
     */
    public function staffStats(Request $request)
    {
        $user = $request->user();

        if (!$user->isStaff()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $staffId = $user->staffProfile->id;

        // Cache key unique to this staff member
        $cacheKey = "staff_dashboard_stats_{$staffId}";

        // Cache for 5 minutes
        $stats = Cache::remember($cacheKey, 300, function () use ($staffId) {
            $today = Carbon::today();
            $todayFormatted = $today->format('Y-m-d');

            // Today's appointments count
            $todayCount = Appointment::where('staff_id', $staffId)
                ->whereDate('date', $todayFormatted)
                ->count();

            $todayPendingCount = Appointment::where('staff_id', $staffId)
                ->whereDate('date', $todayFormatted)
                ->where('status', 'pending')
                ->count();

            // This month's appointments count
            $monthStart = $today->copy()->startOfMonth()->format('Y-m-d');
            $monthEnd = $today->copy()->endOfMonth()->format('Y-m-d');

            $monthlyCount = Appointment::where('staff_id', $staffId)
                ->whereBetween('date', [$monthStart, $monthEnd])
                ->count();

            // This week's revenue (completed + expired confirmed/in_progress fallback)
            $weekAgo = $today->copy()->subDays(7)->format('Y-m-d');

            $weeklyRevenueQuery = Appointment::where('staff_id', $staffId)
                ->whereBetween('date', [$weekAgo, $todayFormatted])
            ;

            $weeklyRevenue = Appointment::applyRecognizedCompletedFilter($weeklyRevenueQuery)
                ->sum('total_price');

            return [
                'today_count' => $todayCount,
                'today_pending_count' => $todayPendingCount,
                'monthly_count' => $monthlyCount,
                'weekly_revenue' => (float) $weeklyRevenue,
            ];
        });

        return response()->json($stats);
    }

    /**
     * Get analytics data for salon with caching.
     *
     * This endpoint pre-calculates and caches all analytics data:
     * - Overall salon stats
     * - Per-staff stats
     * - Service performance
     * - Time slot analysis
     *
     * Cache is invalidated when appointments are created/updated/deleted.
     */
    public function salonAnalytics(Request $request)
    {
        $user = $request->user();

        // Allow both salon owners and staff to access analytics
        if (!$user->isSalonOwner() && !$user->isStaff()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        // Determine salon ID and staff filter
        if ($user->isSalonOwner()) {
            $salonId = $user->ownedSalon->id;
            $staffId = $request->input('staff_id'); // Optional: filter by staff
        } else {
            // Staff can only see their own analytics
            $salonId = $user->staffProfile->salon_id;
            $staffId = $user->staffProfile->id; // Force filter to their own ID
        }

        $period = $request->input('period', 'this_month'); // this_month, last_month, this_year, last_year, custom
        $startDate = $request->input('start_date'); // For custom period
        $endDate = $request->input('end_date'); // For custom period

        // Ensure staff filter belongs to this salon (owner view)
        if ($user->isSalonOwner() && $staffId) {
            $isStaffInSalon = DB::table('staff')
                ->where('id', $staffId)
                ->where('salon_id', $salonId)
                ->exists();

            if (!$isStaffInSalon) {
                return response()->json(['message' => 'Invalid staff filter for this salon'], 422);
            }
        }

        // Build cache key
        $analyticsVersion = (int) Cache::get("salon_analytics_version_{$salonId}", 1);
        $analyticsLogicVersion = 3; // bump when analytics calculation logic changes
        $cacheKey = "salon_analytics_l{$analyticsLogicVersion}_{$salonId}_v{$analyticsVersion}_{$period}";
        if ($staffId) {
            $cacheKey .= "_staff_{$staffId}";
        }
        if ($startDate && $endDate) {
            $cacheKey .= "_{$startDate}_{$endDate}";
        }

        // Cache for 10 minutes (600 seconds)
        $analytics = Cache::remember($cacheKey, 600, function () use ($salonId, $period, $staffId, $startDate, $endDate) {
            // Calculate date ranges
            $ranges = $this->getDateRanges($period, $startDate, $endDate);
            $currentRange = $ranges['current'];
            $previousRange = $ranges['previous'];
            $referenceNow = Carbon::now(config('app.business_timezone', 'Europe/Sarajevo'));

            // Base query
            $currentQuery = Appointment::where('salon_id', $salonId)
                ->whereBetween('date', [$currentRange['start'], $currentRange['end']]);

            $previousQuery = Appointment::where('salon_id', $salonId)
                ->whereBetween('date', [$previousRange['start'], $previousRange['end']]);

            // Apply staff filter if provided
            if ($staffId) {
                $currentQuery->where('staff_id', $staffId);
                $previousQuery->where('staff_id', $staffId);
            }

            // Current period stats
            $currentTotal = $currentQuery->count();
            $currentCompleted = Appointment::applyRecognizedCompletedFilter(
                clone $currentQuery,
                $referenceNow
            )->count();
            $currentRevenue = Appointment::applyRecognizedCompletedFilter(
                clone $currentQuery,
                $referenceNow
            )->sum('total_price');
            $currentClients = (clone $currentQuery)->distinct('client_id')->count('client_id');
            $currentCancelled = (clone $currentQuery)->where('status', 'cancelled')->count();
            $currentNoShow = (clone $currentQuery)->where('status', 'no_show')->count();
            $avgTicket = $currentCompleted > 0 ? round(((float) $currentRevenue) / $currentCompleted, 2) : 0;

            // Previous period stats for comparison
            $previousTotal = $previousQuery->count();
            $previousRevenue = Appointment::applyRecognizedCompletedFilter(
                clone $previousQuery,
                $referenceNow
            )->sum('total_price');
            $previousClients = (clone $previousQuery)->distinct('client_id')->count('client_id');

            $recognizedRevenueCase = Appointment::recognizedRevenueCaseExpression('appointments');
            $recognizedRevenueBindings = Appointment::recognizedRevenueBindings($referenceNow);

            $serviceRows = DB::table('appointments')
                ->join('services', 'appointments.service_id', '=', 'services.id')
                ->where('appointments.salon_id', $salonId)
                ->whereBetween('appointments.date', [$currentRange['start'], $currentRange['end']])
                ->when($staffId, function ($query) use ($staffId) {
                    return $query->where('appointments.staff_id', $staffId);
                })
                ->select(
                    'services.id',
                    'services.name',
                    DB::raw('COUNT(*) as bookings'),
                )
                ->selectRaw("SUM({$recognizedRevenueCase}) as revenue", $recognizedRevenueBindings)
                ->groupBy('services.id', 'services.name')
                ->orderByDesc('revenue')
                ->get();

            $maxServiceBookings = max(1, (int) $serviceRows->max('bookings'));
            $services = $serviceRows->map(function ($row) use ($currentRevenue, $maxServiceBookings) {
                $revenue = (float) $row->revenue;
                $bookings = (int) $row->bookings;

                return [
                    'id' => $row->id,
                    'name' => $row->name,
                    'bookings' => $bookings,
                    'revenue' => round($revenue, 2),
                    'avg_ticket' => $bookings > 0 ? round($revenue / $bookings, 2) : 0,
                    'percentage' => $maxServiceBookings > 0 ? round(($bookings / $maxServiceBookings) * 100) : 0,
                    'revenue_share' => $currentRevenue > 0 ? round(($revenue / (float) $currentRevenue) * 100) : 0,
                ];
            })->values();

            $topServices = $services->take(5)->values();

            $staffRows = [];
            $topStaff = [];
            if (!$staffId) {
                $staffRows = DB::table('appointments')
                    ->join('staff', 'appointments.staff_id', '=', 'staff.id')
                    ->where('appointments.salon_id', $salonId)
                    ->whereBetween('appointments.date', [$currentRange['start'], $currentRange['end']])
                    ->select(
                        'staff.id',
                        'staff.name',
                        'staff.rating',
                        DB::raw('COUNT(*) as bookings'),
                    )
                    ->selectRaw("SUM({$recognizedRevenueCase}) as revenue", $recognizedRevenueBindings)
                    ->groupBy('staff.id', 'staff.name', 'staff.rating')
                    ->orderByDesc('revenue')
                    ->get();

                $maxStaffBookings = max(1, (int) collect($staffRows)->max('bookings'));
                $staffRows = collect($staffRows)->map(function ($row) use ($currentRevenue, $maxStaffBookings) {
                    $revenue = (float) $row->revenue;
                    $bookings = (int) $row->bookings;

                    return [
                        'id' => $row->id,
                        'name' => $row->name,
                        'rating' => $row->rating,
                        'bookings' => $bookings,
                        'revenue' => round($revenue, 2),
                        'avg_ticket' => $bookings > 0 ? round($revenue / $bookings, 2) : 0,
                        'percentage' => $maxStaffBookings > 0 ? round(($bookings / $maxStaffBookings) * 100) : 0,
                        'revenue_share' => $currentRevenue > 0 ? round(($revenue / (float) $currentRevenue) * 100) : 0,
                    ];
                })->values();

                $topStaff = $staffRows->take(5)->values();
            }

            $serviceStaffRows = DB::table('appointments')
                ->join('services', 'appointments.service_id', '=', 'services.id')
                ->join('staff', 'appointments.staff_id', '=', 'staff.id')
                ->where('appointments.salon_id', $salonId)
                ->whereBetween('appointments.date', [$currentRange['start'], $currentRange['end']])
                ->when($staffId, function ($query) use ($staffId) {
                    return $query->where('appointments.staff_id', $staffId);
                })
                ->select(
                    'services.id as service_id',
                    'services.name as service_name',
                    'staff.id as staff_id',
                    'staff.name as staff_name',
                    DB::raw('COUNT(*) as bookings'),
                )
                ->selectRaw("SUM({$recognizedRevenueCase}) as revenue", $recognizedRevenueBindings)
                ->groupBy('services.id', 'services.name', 'staff.id', 'staff.name')
                ->orderBy('services.name')
                ->orderByDesc('revenue')
                ->get()
                ->map(function ($row) {
                    $bookings = (int) $row->bookings;
                    $revenue = (float) $row->revenue;

                    return [
                        'service_id' => $row->service_id,
                        'service_name' => $row->service_name,
                        'staff_id' => $row->staff_id,
                        'staff_name' => $row->staff_name,
                        'bookings' => $bookings,
                        'revenue' => round($revenue, 2),
                        'avg_ticket' => $bookings > 0 ? round($revenue / $bookings, 2) : 0,
                    ];
                })
                ->values();

            $weekdayLabels = [
                1 => 'Ponedjeljak',
                2 => 'Utorak',
                3 => 'Srijeda',
                4 => 'Četvrtak',
                5 => 'Petak',
                6 => 'Subota',
                0 => 'Nedjelja',
            ];
            $weekdayRaw = DB::table('appointments')
                ->where('salon_id', $salonId)
                ->whereBetween('date', [$currentRange['start'], $currentRange['end']])
                ->when($staffId, function ($query) use ($staffId) {
                    return $query->where('staff_id', $staffId);
                })
                ->selectRaw('EXTRACT(DOW FROM appointments.date)::int as dow, COUNT(*) as bookings')
                ->selectRaw("SUM({$recognizedRevenueCase}) as revenue", $recognizedRevenueBindings)
                ->groupByRaw('EXTRACT(DOW FROM appointments.date)::int')
                ->get()
                ->keyBy(fn ($row) => (int) $row->dow);

            $weekdays = [];
            foreach ([1, 2, 3, 4, 5, 6, 0] as $dow) {
                $row = $weekdayRaw->get($dow);
                $bookings = (int) ($row->bookings ?? 0);
                $revenue = (float) ($row->revenue ?? 0);
                $weekdays[] = [
                    'dow' => $dow,
                    'label' => $weekdayLabels[$dow],
                    'bookings' => $bookings,
                    'revenue' => round($revenue, 2),
                    'percentage' => $currentTotal > 0 ? round(($bookings / $currentTotal) * 100) : 0,
                ];
            }

            // Time slot analysis (9 AM to 7 PM)
            $timeSlots = [];
            for ($hour = 9; $hour <= 19; $hour++) {
                $count = DB::table('appointments')
                    ->where('salon_id', $salonId)
                    ->whereBetween('date', [$currentRange['start'], $currentRange['end']])
                    ->when($staffId, function ($query) use ($staffId) {
                        return $query->where('staff_id', $staffId);
                    })
                    ->whereRaw("CAST(SUBSTRING(time, 1, 2) AS INTEGER) = ?", [$hour])
                    ->count();

                $timeSlots[] = [
                    'hour' => $hour,
                    'time' => sprintf('%02d:00-%02d:00', $hour, $hour + 1),
                    'bookings' => $count,
                    'percentage' => $currentTotal > 0 ? round(($count / $currentTotal) * 100) : 0
                ];
            }

            return [
                'period' => [
                    'type' => $period,
                    'start' => $currentRange['start'],
                    'end' => $currentRange['end'],
                    'label' => $currentRange['label']
                ],
                'stats' => [
                    'total_appointments' => $currentTotal,
                    'completed_appointments' => $currentCompleted,
                    'cancelled_appointments' => $currentCancelled,
                    'no_show_appointments' => $currentNoShow,
                    'total_revenue' => (float) $currentRevenue,
                    'unique_clients' => $currentClients,
                    'avg_ticket' => $avgTicket,
                    'completion_rate' => $currentTotal > 0 ? round(($currentCompleted / $currentTotal) * 100) : 0
                ],
                'comparison' => [
                    'appointments_change' => $this->calculatePercentageChange($currentTotal, $previousTotal),
                    'revenue_change' => $this->calculatePercentageChange($currentRevenue, $previousRevenue),
                    'clients_change' => $this->calculatePercentageChange($currentClients, $previousClients)
                ],
                'top_services' => $topServices,
                'services' => $services,
                'top_staff' => $topStaff,
                'staff' => $staffRows,
                'service_staff' => $serviceStaffRows,
                'weekdays' => $weekdays,
                'time_slots' => $timeSlots
            ];
        });

        return response()->json($analytics);
    }

    /**
     * Get date ranges for analytics periods.
     */
    private function getDateRanges(string $period, ?string $customStart = null, ?string $customEnd = null): array
    {
        $now = Carbon::now(config('app.business_timezone', 'Europe/Sarajevo'));

        switch ($period) {
            case 'today':
                $start = $now->copy()->startOfDay();
                $end = $now->copy()->endOfDay();
                $previousStart = $start->copy()->subDay()->startOfDay();
                $previousEnd = $start->copy()->subDay()->endOfDay();
                $label = 'Danas';
                break;

            case 'yesterday':
                $start = $now->copy()->subDay()->startOfDay();
                $end = $now->copy()->subDay()->endOfDay();
                $previousStart = $start->copy()->subDay()->startOfDay();
                $previousEnd = $start->copy()->subDay()->endOfDay();
                $label = 'Jučer';
                break;

            case 'this_week':
                $start = $now->copy()->startOfWeek(Carbon::MONDAY);
                $end = $now->copy()->endOfWeek(Carbon::SUNDAY);
                $previousStart = $start->copy()->subWeek()->startOfWeek(Carbon::MONDAY);
                $previousEnd = $start->copy()->subWeek()->endOfWeek(Carbon::SUNDAY);
                $label = 'Ova sedmica';
                break;

            case 'last_week':
                $start = $now->copy()->subWeek()->startOfWeek(Carbon::MONDAY);
                $end = $now->copy()->subWeek()->endOfWeek(Carbon::SUNDAY);
                $previousStart = $start->copy()->subWeek()->startOfWeek(Carbon::MONDAY);
                $previousEnd = $start->copy()->subWeek()->endOfWeek(Carbon::SUNDAY);
                $label = 'Prošla sedmica';
                break;

            case 'last_7_days':
                $start = $now->copy()->subDays(6)->startOfDay();
                $end = $now->copy()->endOfDay();
                $previousEnd = $start->copy()->subDay()->endOfDay();
                $previousStart = $previousEnd->copy()->subDays(6)->startOfDay();
                $label = 'Zadnjih 7 dana';
                break;

            case 'last_30_days':
                $start = $now->copy()->subDays(29)->startOfDay();
                $end = $now->copy()->endOfDay();
                $previousEnd = $start->copy()->subDay()->endOfDay();
                $previousStart = $previousEnd->copy()->subDays(29)->startOfDay();
                $label = 'Zadnjih 30 dana';
                break;

            case 'this_month':
                $start = $now->copy()->startOfMonth();
                $end = $now->copy()->endOfMonth();
                $previousStart = $start->copy()->subMonth()->startOfMonth();
                $previousEnd = $start->copy()->subMonth()->endOfMonth();
                $label = 'Ovaj mjesec';
                break;

            case 'last_month':
                $start = $now->copy()->subMonth()->startOfMonth();
                $end = $now->copy()->subMonth()->endOfMonth();
                $previousStart = $start->copy()->subMonth()->startOfMonth();
                $previousEnd = $start->copy()->subMonth()->endOfMonth();
                $label = 'Prošli mjesec';
                break;

            case 'this_year':
                $start = $now->copy()->startOfYear();
                $end = $now->copy()->endOfYear();
                $previousStart = $start->copy()->subYear()->startOfYear();
                $previousEnd = $start->copy()->subYear()->endOfYear();
                $label = 'Ova godina';
                break;

            case 'last_year':
                $start = $now->copy()->subYear()->startOfYear();
                $end = $now->copy()->subYear()->endOfYear();
                $previousStart = $start->copy()->subYear()->startOfYear();
                $previousEnd = $start->copy()->subYear()->endOfYear();
                $label = 'Prošla godina';
                break;

            case 'custom':
                if ($customStart && $customEnd) {
                    $start = Carbon::parse($customStart);
                    $end = Carbon::parse($customEnd);

                    if ($end->lessThan($start)) {
                        [$start, $end] = [$end, $start];
                    }

                    $label = 'Prilagođeni period';
                } else {
                    // Fallback to this month
                    $start = $now->copy()->startOfMonth();
                    $end = $now->copy()->endOfMonth();
                    $label = 'Ovaj mjesec';
                }

                // For custom period compare against immediately preceding period of same length
                $durationDays = $start->diffInDays($end, true);
                $previousEnd = $start->copy()->subDay();
                $previousStart = $previousEnd->copy()->subDays($durationDays);
                break;

            default:
                $start = $now->copy()->startOfMonth();
                $end = $now->copy()->endOfMonth();
                $previousStart = $start->copy()->subMonth()->startOfMonth();
                $previousEnd = $start->copy()->subMonth()->endOfMonth();
                $label = 'Ovaj mjesec';
        }

        return [
            'current' => [
                'start' => $start->format('Y-m-d'),
                'end' => $end->format('Y-m-d'),
                'label' => $label,
            ],
            'previous' => [
                'start' => $previousStart->format('Y-m-d'),
                'end' => $previousEnd->format('Y-m-d'),
            ],
        ];
    }
    /**
     * Calculate percentage change between two values.
     */
    private function calculatePercentageChange($current, $previous): array
    {
        if ($previous == 0) {
            if ($current > 0) {
                return ['value' => 100, 'direction' => 'up'];
            }
            return ['value' => 0, 'direction' => 'neutral'];
        }

        $change = (($current - $previous) / $previous) * 100;

        return [
            'value' => round(abs($change)),
            'direction' => $change > 0 ? 'up' : ($change < 0 ? 'down' : 'neutral')
        ];
    }

    /**
     * Clear dashboard cache (call this when appointments are created/updated/deleted).
     */
    public function clearCache(Request $request)
    {
        $user = $request->user();

        if ($user->isSalonOwner()) {
            $salonId = $user->ownedSalon->id;
            Cache::forget("salon_dashboard_stats_{$salonId}");
            $this->bumpSalonAnalyticsVersion($salonId);
        } elseif ($user->isStaff()) {
            $staffId = $user->staffProfile->id;
            Cache::forget("staff_dashboard_stats_{$staffId}");

            // Also clear salon cache if staff belongs to salon
            if ($user->staffProfile->salon_id) {
                Cache::forget("salon_dashboard_stats_{$user->staffProfile->salon_id}");
                $this->bumpSalonAnalyticsVersion($user->staffProfile->salon_id);
            }
        }

        return response()->json(['message' => 'Cache cleared']);
    }

    /**
     * Increment analytics cache version for a salon.
     */
    private function bumpSalonAnalyticsVersion(int $salonId): void
    {
        $versionKey = "salon_analytics_version_{$salonId}";
        $currentVersion = (int) Cache::get($versionKey, 1);
        Cache::forever($versionKey, $currentVersion + 1);
    }
}

