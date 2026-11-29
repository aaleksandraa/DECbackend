<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Appointment\StoreAppointmentRequest;
use App\Http\Requests\Appointment\UpdateAppointmentRequest;
use App\Http\Resources\AppointmentResource;
use App\Exceptions\BookingConflictException;
use App\Exceptions\BookingUnavailableException;
use App\Models\Appointment;
use App\Models\Salon;
use App\Models\Staff;
use App\Models\SystemSetting;
use App\Services\AppointmentService;
use App\Services\BookingService;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AppointmentController extends Controller
{
    protected $appointmentService;
    protected $notificationService;
    protected BookingService $bookingService;

    public function __construct(
        AppointmentService $appointmentService,
        BookingService $bookingService,
        NotificationService $notificationService
    ) {
        $this->appointmentService = $appointmentService;
        $this->bookingService = $bookingService;
        $this->notificationService = $notificationService;
    }

    /**
     * Find or create a guest user by email.
     * If user with email exists, return that user.
     * Otherwise, create a new guest user that can later claim their appointments when they register.
     */
    private function findOrCreateGuestUser(array $data): ?\App\Models\User
    {
        // If no email provided, return null (appointment will be created without client_id)
        if (empty($data['email'])) {
            return null;
        }

        // Try to find existing user by email
        $user = \App\Models\User::where('email', $data['email'])->first();

        if ($user) {
            // User exists - update info if provided data is more complete
            $updates = [];

            if (!empty($data['name']) && strlen($data['name']) > strlen($user->name)) {
                $updates['name'] = $data['name'];
            }

            if (!empty($data['phone']) && $user->phone !== $data['phone']) {
                $updates['phone'] = $data['phone'];
            }

            if (!empty($updates)) {
                $user->update($updates);
            }

            return $user;
        }

        // Create new guest user. role is set explicitly (not mass assignable).
        $guest = new \App\Models\User([
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'password' => bcrypt(\Illuminate\Support\Str::random(32)), // Random password
            'is_guest' => true,
            'created_via' => 'booking',
        ]);
        $guest->role = 'klijent';
        $guest->save();

        return $guest;
    }

    /**
     * Display a listing of the appointments for the authenticated user.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        if (!$user) {
        abort(401, 'Unauthorized');
    }

        $query = Appointment::query();

        if ($user->isClient()) {
            $query->where('client_id', $user->id);
        } elseif ($user->isStaff()) {
            $staffId = $user->staffProfile->id;
            $query->where('staff_id', $staffId);
        } elseif ($user->isSalonOwner()) {
            $salonId = $user->ownedSalon->id;
            $query->where('salon_id', $salonId);
        }

        // Filter by status
        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        // Filter by date - convert European format (DD.MM.YYYY) to ISO format for database query
        if ($request->has('date')) {
            $dateInput = $request->date;
            // Check if date is in European format (DD.MM.YYYY)
            if (preg_match('/^\d{2}\.\d{2}\.\d{4}$/', $dateInput)) {
                $dateInput = Carbon::createFromFormat('d.m.Y', $dateInput)->format('Y-m-d');
            }
            $query->whereDate('date', $dateInput);
        }

        // Filter by date range (for calendar views - much more efficient than loading all appointments)
        if ($request->has('start_date') && $request->has('end_date')) {
            $startDate = $request->start_date;
            $endDate = $request->end_date;

            // Convert European format to ISO if needed
            if (preg_match('/^\d{2}\.\d{2}\.\d{4}$/', $startDate)) {
                $startDate = Carbon::createFromFormat('d.m.Y', $startDate)->format('Y-m-d');
            }
            if (preg_match('/^\d{2}\.\d{2}\.\d{4}$/', $endDate)) {
                $endDate = Carbon::createFromFormat('d.m.Y', $endDate)->format('Y-m-d');
            }

            $query->whereBetween('date', [$startDate, $endDate]);
        }

        // Filter by upcoming/past
        if ($request->has('type')) {
            if ($request->type === 'upcoming') {
                $query->upcoming();
            } elseif ($request->type === 'past') {
                $query->past();
            }
        }

        $appointments = $query->with(['salon', 'staff', 'service'])
            ->orderBy('date', 'desc')
            ->orderBy('time', 'desc')
            ->paginate($request->per_page ?? 15);

        return AppointmentResource::collection($appointments);
    }

    /**
     * Store a newly created appointment in storage.
     *
     * Uses database transaction and row locking to prevent race conditions
     * where two users might try to book the same time slot simultaneously.
     */
    public function store(StoreAppointmentRequest $request): JsonResponse
    {
        $user = $request->user();
        $isManualBooking = $user->role === 'salon' || $user->role === 'frizer';

        try {
            $appointment = $this->bookingService->createAppointment($request->validated(), [
                'booking_source' => $isManualBooking ? 'manual' : 'web',
                'is_manual' => $isManualBooking,
                'is_guest' => $isManualBooking,
                'client' => $isManualBooking ? null : $user,
                'create_guest_user' => $isManualBooking,
                'idempotency_key' => $request->header('Idempotency-Key') ?: $request->input('idempotency_key'),
            ]);

            return response()->json([
                'message' => 'Appointment created successfully',
                'appointment' => new AppointmentResource($appointment),
            ], 201);
        } catch (BookingConflictException $e) {
            Log::warning('Double booking attempt prevented', [
                'user_id' => $user->id,
                'staff_id' => $request->staff_id,
                'date' => $request->date,
                'time' => $request->time,
            ]);

            return response()->json([
                'message' => 'This time slot has just been booked by another user. Please select a different time.',
                'code' => $e->reasonCode(),
                'reason_code' => $e->reasonCode(),
            ], 409);
        } catch (BookingUnavailableException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->reasonCode(),
                'reason_code' => $e->reasonCode(),
            ], 422);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            Log::warning('Booking request rejected', [
                'error' => $e->getMessage(),
                'type' => get_class($e),
            ]);

            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

    }

    /**
     * Display the specified appointment.
     */
    public function show(Appointment $appointment): AppointmentResource
    {
        $this->authorize('view', $appointment);

        $appointment->load(['salon', 'staff', 'service', 'review']);

        return new AppointmentResource($appointment);
    }

    /**
     * Return a lightweight version token for appointments in the current calendar range.
     */
    public function calendarVersion(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            abort(401, 'Unauthorized');
        }

        if (!SystemSetting::get('calendar_realtime_refresh_enabled', true)) {
            return response()->json([
                'enabled' => false,
                'version' => null,
                'latest_updated_at' => null,
                'count' => null,
            ]);
        }

        $startDate = $this->normalizeCalendarDate($request->query('start_date'));
        $endDate = $this->normalizeCalendarDate($request->query('end_date'));

        if (!$startDate || !$endDate) {
            return response()->json([
                'message' => 'start_date and end_date are required in DD.MM.YYYY or YYYY-MM-DD format.',
            ], 422);
        }

        if ($startDate > $endDate) {
            return response()->json([
                'message' => 'start_date must be before or equal to end_date.',
            ], 422);
        }

        $query = Appointment::query()
            ->whereBetween('date', [$startDate, $endDate]);

        if ($user->isClient()) {
            $query->where('client_id', $user->id);
        } elseif ($user->isStaff()) {
            $staffProfile = $user->staffProfile;
            if (!$staffProfile) {
                return response()->json([
                    'message' => 'Staff profile not found.',
                ], 404);
            }

            $query->where('staff_id', $staffProfile->id);
        } elseif ($user->isSalonOwner()) {
            $ownedSalon = $user->ownedSalon;
            if (!$ownedSalon) {
                return response()->json([
                    'message' => 'Salon not found.',
                ], 404);
            }

            $query->where('salon_id', $ownedSalon->id);

            if ($request->filled('staff_id') && $request->query('staff_id') !== 'all') {
                $staffId = (int) $request->query('staff_id');
                $belongsToSalon = Staff::where('id', $staffId)
                    ->where('salon_id', $ownedSalon->id)
                    ->exists();

                if (!$belongsToSalon) {
                    return response()->json([
                        'message' => 'Invalid staff filter for this salon.',
                    ], 422);
                }

                $query->where('staff_id', $staffId);
            }
        } else {
            return response()->json([
                'message' => 'Unauthorized.',
            ], 403);
        }

        $summary = $query
            ->selectRaw('COUNT(*) as appointments_count, MAX(updated_at) as latest_updated_at')
            ->first();

        $count = (int) ($summary?->appointments_count ?? 0);
        $latestUpdatedAt = $summary?->latest_updated_at
            ? Carbon::parse($summary->latest_updated_at)
            : null;

        return response()->json([
            'enabled' => true,
            'version' => $count . ':' . ($latestUpdatedAt?->getTimestamp() ?? 'none'),
            'latest_updated_at' => $latestUpdatedAt?->toIso8601String(),
            'count' => $count,
        ]);
    }

    private function normalizeCalendarDate(?string $date): ?string
    {
        if (!$date) {
            return null;
        }

        try {
            if (preg_match('/^\d{2}\.\d{2}\.\d{4}$/', $date)) {
                return Carbon::createFromFormat('d.m.Y', $date)->format('Y-m-d');
            }

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                return Carbon::createFromFormat('Y-m-d', $date)->format('Y-m-d');
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Update the specified appointment in storage.
     *
     * Uses database transaction and row locking when changing date/time/staff
     * to prevent race conditions.
     */
    public function update(UpdateAppointmentRequest $request, Appointment $appointment): JsonResponse
    {
        $this->authorize('update', $appointment);

        $oldStatus = $appointment->status;

        try {
            $appointment = $this->bookingService->updateAppointment($appointment, $request->validated());

            if ($request->has('status') && $oldStatus !== $appointment->status) {
                $this->notificationService->sendAppointmentStatusChangeNotifications($appointment, $oldStatus);
            }

            return response()->json([
                'message' => 'Appointment updated successfully',
                'appointment' => new AppointmentResource($appointment),
            ]);
        } catch (BookingConflictException $e) {
            Log::warning('Double booking attempt prevented on update', [
                'appointment_id' => $appointment->id,
                'staff_id' => $request->staff_id ?? $appointment->staff_id,
                'date' => $request->date ?? $appointment->date,
                'time' => $request->time ?? $appointment->time,
            ]);

            return response()->json([
                'message' => 'This time slot has just been booked by another user. Please select a different time.',
                'code' => $e->reasonCode(),
                'reason_code' => $e->reasonCode(),
            ], 409);
        } catch (BookingUnavailableException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->reasonCode(),
                'reason_code' => $e->reasonCode(),
            ], 422);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            Log::warning('Appointment update rejected', [
                'appointment_id' => $appointment->id,
                'error' => $e->getMessage(),
                'type' => get_class($e),
            ]);

            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

    }

    /**
     * Remove the specified appointment from storage.
     */
    public function destroy(Appointment $appointment): JsonResponse
    {
        $this->authorize('delete', $appointment);

        $appointment->delete();

        return response()->json([
            'message' => 'Appointment deleted successfully',
        ]);
    }

    /**
     * Cancel the specified appointment.
     */
    public function cancel(Appointment $appointment): JsonResponse
    {
        $this->authorize('cancel', $appointment);

        if (!$appointment->canBeCancelled()) {
            return response()->json([
                'message' => 'This appointment cannot be cancelled',
            ], 422);
        }

        $oldStatus = $appointment->status;
        $appointment->update(['status' => 'cancelled']);

        // Send notifications
        $this->notificationService->sendAppointmentStatusChangeNotifications($appointment, $oldStatus);

        return response()->json([
            'message' => 'Appointment cancelled successfully',
            'appointment' => new AppointmentResource($appointment->load(['salon', 'staff', 'service'])),
        ]);
    }

    /**
     * Mark the specified appointment as no-show (client didn't show up).
     * Only staff or salon owner can mark an appointment as no-show.
     */
    public function markNoShow(Appointment $appointment): JsonResponse
    {
        $this->authorize('update', $appointment);

        if (!$appointment->canBeMarkedAsNoShow()) {
            return response()->json([
                'message' => 'This appointment cannot be marked as no-show. It must be a confirmed appointment that has passed its start time.',
            ], 422);
        }

        $oldStatus = $appointment->status;
        $appointment->update(['status' => 'no_show']);

        // Send notifications
        $this->notificationService->sendAppointmentStatusChangeNotifications($appointment, $oldStatus);

        Log::info('Appointment marked as no-show', [
            'appointment_id' => $appointment->id,
            'marked_by' => request()->user()->id,
        ]);

        return response()->json([
            'message' => 'Appointment marked as no-show',
            'appointment' => new AppointmentResource($appointment->load(['salon', 'staff', 'service'])),
        ]);
    }

    /**
     * Mark the specified appointment as completed manually.
     * Only staff or salon owner can mark an appointment as completed.
     */
    public function markCompleted(Appointment $appointment): JsonResponse
    {
        $this->authorize('update', $appointment);

        if (!in_array($appointment->status, ['confirmed', 'in_progress'])) {
            return response()->json([
                'message' => 'Only confirmed or in-progress appointments can be marked as completed.',
            ], 422);
        }

        $oldStatus = $appointment->status;
        $appointment->update(['status' => 'completed']);

        // Send notifications
        $this->notificationService->sendAppointmentStatusChangeNotifications($appointment, $oldStatus);

        return response()->json([
            'message' => 'Appointment marked as completed',
            'appointment' => new AppointmentResource($appointment->load(['salon', 'staff', 'service'])),
        ]);
    }

    /**
     * Get calendar capacity for a month.
     * Returns capacity data for each day in the specified month.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function getMonthCapacity(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            abort(401, 'Unauthorized');
        }

        // Validate month parameter (YYYY-MM format)
        $month = $request->query('month');
        if (!$month || !preg_match('/^\d{4}-\d{2}$/', $month)) {
            return response()->json([
                'message' => 'Invalid month format. Use YYYY-MM format.',
            ], 422);
        }

        // Parse month
        [$year, $monthNum] = explode('-', $month);
        $startDate = Carbon::create($year, $monthNum, 1)->startOfMonth();
        $endDate = $startDate->copy()->endOfMonth();

        // Determine salon and staff based on user role
        $salonId = null;
        $staffId = null;

        if ($user->isSalonOwner()) {
            $salonId = $user->ownedSalon->id;
        } elseif ($user->isStaff()) {
            $salonId = $user->staffProfile->salon_id;
            $staffId = $user->staffProfile->id;
        } else {
            return response()->json([
                'message' => 'Unauthorized. Only salon owners and staff can access capacity data.',
            ], 403);
        }

        if ($user->isSalonOwner() && $request->filled('staff_id') && $request->query('staff_id') !== 'all') {
            $requestedStaffId = (int) $request->query('staff_id');
            $staffBelongsToSalon = Staff::where('salon_id', $salonId)->where('id', $requestedStaffId)->exists();
            if (!$staffBelongsToSalon) {
                return response()->json([
                    'message' => 'Frizer ne pripada ovom salonu.',
                ], 422);
            }
            $staffId = $requestedStaffId;
        }

        $salon = Salon::find($salonId);
        $staffMembers = Staff::where('salon_id', $salonId)
            ->when($staffId, fn ($query) => $query->where('id', $staffId))
            ->get();

        $appointments = Appointment::query()
            ->whereBetween('date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->where('salon_id', $salonId)
            ->whereIn('status', ['confirmed', 'in_progress', 'completed'])
            ->when($staffId, fn ($query) => $query->where('staff_id', $staffId))
            ->get(['date', 'staff_id', 'time', 'end_time']);

        $appointmentsByStaffDate = [];
        foreach ($appointments as $appointment) {
            $appointmentDate = $appointment->date instanceof Carbon
                ? $appointment->date->format('Y-m-d')
                : substr((string) $appointment->date, 0, 10);
            $appointmentsByStaffDate[$appointment->staff_id][$appointmentDate][] = $appointment;
        }

        // Calculate capacity for each day from that day's working hours.
        $capacityData = [];
        $currentDate = $startDate->copy();

        while ($currentDate <= $endDate) {
            $dateStr = $currentDate->format('Y-m-d');
            $totalSlots = 0;
            $occupiedSlots = 0;

            if ($staffMembers->isEmpty()) {
                $window = $this->salonDayWindow($salon, $currentDate);
                if ($window) {
                    $dayAppointments = [];
                    foreach ($appointmentsByStaffDate as $appointmentsByDate) {
                        foreach ($appointmentsByDate[$dateStr] ?? [] as $appointment) {
                            $dayAppointments[] = $appointment;
                        }
                    }
                    $covered = $this->coveredSlotCount($window, $dayAppointments);
                    $totalSlots = $covered['total'];
                    $occupiedSlots = $covered['occupied'];
                }
            } else {
                foreach ($staffMembers as $staffMember) {
                    $window = $this->staffDayWindow($staffMember, $salon, $currentDate);
                    if (!$window) {
                        continue;
                    }
                    $covered = $this->coveredSlotCount(
                        $window,
                        $appointmentsByStaffDate[$staffMember->id][$dateStr] ?? []
                    );
                    $totalSlots += $covered['total'];
                    $occupiedSlots += $covered['occupied'];
                }
            }

            $freeSlots = max(0, $totalSlots - $occupiedSlots);
            $percentage = $totalSlots > 0 ? (int) round(($occupiedSlots / $totalSlots) * 100) : 0;

            // Determine status and color
            if ($percentage >= 100) {
                $status = 'full';
                $color = 'red';
            } elseif ($percentage >= 70) {
                $status = 'busy';
                $color = 'yellow';
            } elseif ($percentage > 0) {
                $status = 'available';
                $color = 'green';
            } else {
                $status = 'empty';
                $color = 'gray';
            }

            $capacityData[] = [
                'date' => $dateStr,
                'total_slots' => $totalSlots,
                'occupied_slots' => $occupiedSlots,
                'free_slots' => $freeSlots,
                'percentage' => $percentage,
                'status' => $status,
                'color' => $color,
            ];

            $currentDate->addDay();
        }

        return response()->json([
            'month' => $month,
            'capacity' => $capacityData,
        ]);
    }

    /**
     * Working window for one salon day, in minutes from midnight.
     *
     * @return array{0: int, 1: int}|null
     */
    private function salonDayWindow(?Salon $salon, Carbon $date): ?array
    {
        $dayKey = strtolower($date->format('l'));
        $dayHours = $salon?->working_hours[$dayKey] ?? null;

        return $this->openWindowMinutes($dayHours, false);
    }

    /**
     * Staff window for one day, clipped to the hours the salon is open.
     *
     * @return array{0: int, 1: int}|null
     */
    private function staffDayWindow(Staff $staff, ?Salon $salon, Carbon $date): ?array
    {
        $salonWindow = $this->salonDayWindow($salon, $date);
        if (!$salonWindow) {
            return null;
        }

        $dayKey = strtolower($date->format('l'));
        $staffDay = $staff->working_hours[$dayKey] ?? null;
        if (!$staffDay) {
            return $salonWindow;
        }

        $staffWindow = $this->openWindowMinutes($staffDay, true);
        if (!$staffWindow) {
            return null;
        }

        $start = max($salonWindow[0], $staffWindow[0]);
        $end = min($salonWindow[1], $staffWindow[1]);

        return $start < $end ? [$start, $end] : null;
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private function openWindowMinutes(?array $dayHours, bool $staffSchedule): ?array
    {
        if (!$dayHours) {
            return null;
        }

        $isOpen = $staffSchedule
            ? ($dayHours['is_working'] ?? false)
            : ($dayHours['is_open'] ?? false);
        if ($isOpen === false || $isOpen === 0 || $isOpen === '0' || $isOpen === 'false') {
            return null;
        }

        $start = $this->minutesFromTime($staffSchedule ? ($dayHours['start'] ?? null) : ($dayHours['open'] ?? null));
        $end = $this->minutesFromTime($staffSchedule ? ($dayHours['end'] ?? null) : ($dayHours['close'] ?? null));
        if ($start === null || $end === null || $start >= $end) {
            return null;
        }

        return [$start, $end];
    }

    private function minutesFromTime(?string $time): ?int
    {
        if (!$time || !preg_match('/^(\d{1,2}):(\d{2})/', $time, $matches)) {
            return null;
        }

        return ((int) $matches[1]) * 60 + (int) $matches[2];
    }

    /**
     * Count 30-minute slots in the window, and how many overlap this person's appointments.
     *
     * @param  array{0: int, 1: int}  $window
     * @param  iterable<Appointment>  $appointments
     * @return array{total: int, occupied: int}
     */
    private function coveredSlotCount(array $window, iterable $appointments): array
    {
        [$windowStart, $windowEnd] = $window;
        $total = intdiv($windowEnd - $windowStart, 30);
        if ($total <= 0) {
            return ['total' => 0, 'occupied' => 0];
        }

        $occupiedFlags = array_fill(0, $total, false);
        foreach ($appointments as $appointment) {
            $start = $this->minutesFromTime($appointment->time);
            $end = $this->minutesFromTime($appointment->end_time);
            if ($start === null || $end === null || $end <= $start) {
                continue;
            }

            for ($index = 0; $index < $total; $index++) {
                $slotStart = $windowStart + ($index * 30);
                $slotEnd = $slotStart + 30;
                if ($start < $slotEnd && $end > $slotStart) {
                    $occupiedFlags[$index] = true;
                }
            }
        }

        return [
            'total' => $total,
            'occupied' => count(array_filter($occupiedFlags)),
        ];
    }

    /**
     * Get working hours for salon or staff
     */
    private function getWorkingHours($user, $staffId = null): array
    {
        if ($staffId) {
            $staff = Staff::find($staffId);
            if ($staff && $staff->working_hours) {
                $hours = $staff->working_hours;
                $earliestStart = 24;
                $latestEnd = 0;

                foreach ($hours as $day) {
                    if (isset($day['is_working']) && $day['is_working'] && isset($day['start']) && isset($day['end'])) {
                        $startHour = (int) explode(':', $day['start'])[0];
                        $endHour = (int) explode(':', $day['end'])[0];
                        if ($startHour < $earliestStart) $earliestStart = $startHour;
                        if ($endHour > $latestEnd) $latestEnd = $endHour;
                    }
                }

                if ($earliestStart < 24 && $latestEnd > 0) {
                    return ['start' => $earliestStart, 'end' => $latestEnd];
                }
            }
        }

        // Use salon working hours
        if ($user->isSalonOwner() && $user->ownedSalon->working_hours) {
            $hours = $user->ownedSalon->working_hours;
            $earliestStart = 24;
            $latestEnd = 0;

            foreach ($hours as $day) {
                if (isset($day['is_open']) && $day['is_open'] && isset($day['open']) && isset($day['close'])) {
                    $startHour = (int) explode(':', $day['open'])[0];
                    $endHour = (int) explode(':', $day['close'])[0];
                    if ($startHour < $earliestStart) $earliestStart = $startHour;
                    if ($endHour > $latestEnd) $latestEnd = $endHour;
                }
            }

            if ($earliestStart < 24 && $latestEnd > 0) {
                return ['start' => $earliestStart, 'end' => $latestEnd];
            }
        }

        // Default working hours
        return ['start' => 8, 'end' => 20];
    }

    /**
     * Calculate total available slots based on working hours
     */
    private function calculateTotalSlots(int $startHour, int $endHour): int
    {
        $startMinutes = $startHour * 60;
        $endMinutes = $endHour * 60;
        $totalMinutes = $endMinutes - $startMinutes;

        // Each slot is 30 minutes
        return (int) floor($totalMinutes / 30);
    }

    /**
     * Get calendar capacity for a month (PUBLIC - for guest booking)
     *
     * @param Request $request
     * @param int $salonId
     * @return JsonResponse
     */
    public function getPublicMonthCapacity(Request $request, $salonId): JsonResponse
    {
        // Validate month parameter (YYYY-MM format)
        $month = $request->query('month');
        if (!$month || !preg_match('/^\d{4}-\d{2}$/', $month)) {
            return response()->json([
                'message' => 'Invalid month format. Use YYYY-MM format.',
            ], 422);
        }

        // Parse month
        [$year, $monthNum] = explode('-', $month);
        $startDate = Carbon::create($year, $monthNum, 1)->startOfMonth();
        $endDate = $startDate->copy()->endOfMonth();

        // Get appointment counts for the month for this salon
        $occupiedByDate = Appointment::query()
            ->whereBetween('date', [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')])
            ->where('salon_id', $salonId)
            ->whereIn('status', ['confirmed', 'in_progress', 'completed'])
            ->selectRaw('date, COUNT(*) as occupied_count')
            ->groupBy('date')
            ->pluck('occupied_count', 'date');

        // Get salon working hours
        $salon = Salon::find($salonId);
        if (!$salon) {
            return response()->json([
                'message' => 'Salon not found.',
            ], 404);
        }

        $workingHours = ['start' => 8, 'end' => 20]; // Default
        if ($salon->working_hours) {
            $hours = $salon->working_hours;
            $earliestStart = 24;
            $latestEnd = 0;

            foreach ($hours as $day) {
                if (isset($day['is_open']) && $day['is_open'] && isset($day['open']) && isset($day['close'])) {
                    $startHour = (int) explode(':', $day['open'])[0];
                    $endHour = (int) explode(':', $day['close'])[0];
                    if ($startHour < $earliestStart) $earliestStart = $startHour;
                    if ($endHour > $latestEnd) $latestEnd = $endHour;
                }
            }

            if ($earliestStart < 24 && $latestEnd > 0) {
                $workingHours = ['start' => $earliestStart, 'end' => $latestEnd];
            }
        }

        // Calculate capacity for each day
        $capacityData = [];
        $currentDate = $startDate->copy();

        while ($currentDate <= $endDate) {
            $dateStr = $currentDate->format('Y-m-d');

            $totalSlots = $this->calculateTotalSlots($workingHours['start'], $workingHours['end']);
            $occupiedSlots = (int) ($occupiedByDate->get($dateStr) ?? $occupiedByDate->get($currentDate->toDateString()) ?? 0);
            $freeSlots = max(0, $totalSlots - $occupiedSlots);
            $percentage = $totalSlots > 0 ? round(($occupiedSlots / $totalSlots) * 100) : 0;

            // Determine status and color
            if ($percentage >= 100) {
                $status = 'full';
                $color = 'red';
            } elseif ($percentage >= 70) {
                $status = 'busy';
                $color = 'yellow';
            } elseif ($percentage > 0) {
                $status = 'available';
                $color = 'green';
            } else {
                $status = 'empty';
                $color = 'gray';
            }

            $capacityData[] = [
                'date' => $dateStr,
                'total_slots' => $totalSlots,
                'occupied_slots' => $occupiedSlots,
                'free_slots' => $freeSlots,
                'percentage' => $percentage,
                'status' => $status,
                'color' => $color,
            ];

            $currentDate->addDay();
        }

        return response()->json([
            'month' => $month,
            'capacity' => $capacityData,
        ]);
    }

    /**
     * Generate and download ICS calendar file for an appointment.
     * Public endpoint - no authentication required.
     *
     * @param int $appointmentId
     * @return \Illuminate\Http\Response
     */
    public function downloadIcs(Request $request, $appointmentId)
    {
        try {
            // Find appointment by ID
            $appointment = Appointment::with(['salon', 'staff', 'service'])->findOrFail($appointmentId);

            // The public route is protected by a signed URL (the signature is the
            // authorization). When an authenticated user hits the protected route,
            // verify they are actually related to this appointment.
            $user = $request->user();
            if ($user && !$user->isAdmin()) {
                $authorized = $appointment->client_id === $user->id
                    || (optional($user->ownedSalon)->id === $appointment->salon_id)
                    || (optional($user->staffProfile)->id === $appointment->staff_id);

                if (!$authorized) {
                    abort(403);
                }
            }

            // Generate ICS content
            $icsContent = $this->generateIcsContent($appointment);

            // Return as downloadable file
            return response($icsContent, 200)
                ->header('Content-Type', 'text/calendar; charset=utf-8')
                ->header('Content-Disposition', 'attachment; filename="termin-' . $appointment->id . '.ics"');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'message' => 'Termin nije pronađen',
            ], 404);
        } catch (\Exception $e) {
            Log::error('ICS download error', [
                'appointment_id' => $appointmentId ?? null,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'Greška pri generisanju ICS fajla',
            ], 500);
        }
    }

    /**
     * Generate ICS file content for an appointment.
     *
     * @param Appointment $appointment
     * @return string
     */
    private function generateIcsContent(Appointment $appointment): string
    {
        // Parse date and time - handle both string and Carbon object
        if ($appointment->date instanceof \Carbon\Carbon) {
            $dateStr = $appointment->date->format('Y-m-d');
        } else {
            $dateStr = $appointment->date;
        }

        // Create Carbon instances for start and end times
        $startTime = Carbon::createFromFormat('Y-m-d H:i', $dateStr . ' ' . $appointment->time);

        // Handle end_time which might have seconds (HH:MM:SS)
        $endTimeStr = substr($appointment->end_time, 0, 5); // Get HH:MM only
        $endTime = Carbon::createFromFormat('Y-m-d H:i', $dateStr . ' ' . $endTimeStr);

        // Format dates for ICS (local time format)
        $dtStamp = Carbon::now()->format('Ymd\THis\Z');
        $dtStart = $startTime->format('Ymd\THis');
        $dtEnd = $endTime->format('Ymd\THis');

        // Build description with legacy single-service fallback.
        $serviceNames = $appointment->services()->pluck('name')->filter()->values();
        $serviceName = $serviceNames->isNotEmpty()
            ? $serviceNames->join(', ')
            : ($appointment->service?->name ?? 'Termin');
        $description = $serviceName;
        if ($appointment->notes) {
            $description .= '\\n\\nNapomene: ' . $this->escapeIcsText($appointment->notes);
        }
        $description .= '\\n\\nFrizer: ' . $appointment->staff->name;
        $description .= '\\nCijena: ' . number_format($appointment->total_price, 2) . ' KM';

        // Build location
        $location = $appointment->salon->name;
        if ($appointment->salon->address) {
            $location .= ', ' . $appointment->salon->address;
        }
        if ($appointment->salon->city) {
            $location .= ', ' . $appointment->salon->city;
        }

        // Build summary
        $summary = $serviceName . ' - ' . $appointment->salon->name;

        // Generate UID
        $uid = 'appointment-' . $appointment->id . '@frizerino.com';

        // Build ICS content
        $ics = "BEGIN:VCALENDAR\r\n";
        $ics .= "VERSION:2.0\r\n";
        $ics .= "PRODID:-//Frizerino//Appointment//EN\r\n";
        $ics .= "CALSCALE:GREGORIAN\r\n";
        $ics .= "METHOD:PUBLISH\r\n";
        $ics .= "BEGIN:VEVENT\r\n";
        $ics .= "UID:" . $uid . "\r\n";
        $ics .= "DTSTAMP:" . $dtStamp . "\r\n";
        $ics .= "DTSTART:" . $dtStart . "\r\n";
        $ics .= "DTEND:" . $dtEnd . "\r\n";
        $ics .= "SUMMARY:" . $this->escapeIcsText($summary) . "\r\n";
        $ics .= "DESCRIPTION:" . $description . "\r\n";
        $ics .= "LOCATION:" . $this->escapeIcsText($location) . "\r\n";
        $ics .= "STATUS:CONFIRMED\r\n";

        // Add reminder (1 hour before)
        $ics .= "BEGIN:VALARM\r\n";
        $ics .= "TRIGGER:-PT1H\r\n";
        $ics .= "ACTION:DISPLAY\r\n";
        $ics .= "DESCRIPTION:Podsjetnik: " . $this->escapeIcsText($summary) . " za 1 sat\r\n";
        $ics .= "END:VALARM\r\n";

        $ics .= "END:VEVENT\r\n";
        $ics .= "END:VCALENDAR\r\n";

        return $ics;
    }

    /**
     * Escape text for ICS format.
     *
     * @param string $text
     * @return string
     */
    private function escapeIcsText(string $text): string
    {
        // Escape special characters for ICS format
        $text = str_replace('\\', '\\\\', $text);
        $text = str_replace(',', '\\,', $text);
        $text = str_replace(';', '\\;', $text);
        $text = str_replace("\n", '\\n', $text);
        $text = str_replace("\r", '', $text);

        return $text;
    }
}
