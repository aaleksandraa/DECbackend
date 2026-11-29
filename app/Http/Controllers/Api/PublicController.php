<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\SalonResource;
use App\Exceptions\BookingConflictException;
use App\Exceptions\BookingUnavailableException;
use App\Models\Location;
use App\Models\Salon;
use App\Models\Service;
use App\Models\Staff;
use App\Services\AppointmentService;
use App\Services\CacheService;
use App\Services\BookingService;
use App\Services\NotificationService;
use App\Services\SalonService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class PublicController extends Controller
{
    protected AppointmentService $appointmentService;
    protected NotificationService $notificationService;
    protected BookingService $bookingService;
    protected SalonService $salonService;

    public function __construct(
        AppointmentService $appointmentService,
        BookingService $bookingService,
        NotificationService $notificationService,
        SalonService $salonService,
    ) {
        $this->appointmentService = $appointmentService;
        $this->bookingService = $bookingService;
        $this->notificationService = $notificationService;
        $this->salonService = $salonService;
    }

    /**
     * Find or create a guest user by email.
     * If user with email exists, return that user.
     * Otherwise, create a new guest user that can later claim their appointments when they register.
     */
    private function findOrCreateGuestUser(array $data): ?\App\Models\User
    {
        // If no email provided, return null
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
     * Get list of all cities with salon counts for SEO pages
     */
    public function cities(): JsonResponse
    {
        $cities = \Illuminate\Support\Facades\Cache::remember('cities.list', 1800, function () {
            return Salon::publiclyListed()
                ->whereNotNull('city_slug')
                ->select('city', 'city_slug', DB::raw('count(*) as salon_count'))
                ->groupBy('city', 'city_slug')
                ->orderBy('salon_count', 'desc')
                ->get()
                ->map(function ($city) {
                    return [
                        'name' => $city->city,
                        'slug' => $city->city_slug,
                        'salon_count' => $city->salon_count,
                        'url' => '/frizer-' . $city->city_slug,
                        'meta' => [
                            'title' => 'Frizeri i Kozmetičari u ' . $city->city . ' | Frizersko-Kozmetički Saloni',
                            'description' => 'Pronađite najbolje frizere i kozmetičare u gradu ' . $city->city . '. Pregledajte cijene, recenzije i zakažite termin online.',
                        ],
                    ];
                });
        });

        return response()->json([
            'cities' => $cities,
            'total' => $cities->count(),
        ])->header('Cache-Control', 'public, max-age=300');
    }

    /**
     * Get popular services across all salons for search suggestions
     */
    public function popularServices(): JsonResponse
    {
        $data = \Illuminate\Support\Facades\Cache::remember('services.popular', 1800, function () {
            // Get all unique service names with their counts across approved salons
            $services = Service::query()
                ->join('salons', 'services.salon_id', '=', 'salons.id')
                ->where('salons.status', 'approved')
                ->whereRaw('salons.is_hidden = false')
                ->select(
                    'services.name',
                    'services.category',
                    DB::raw('COUNT(*) as salon_count'),
                    DB::raw('MIN(services.price) as min_price'),
                    DB::raw('MAX(services.price) as max_price')
                )
                ->groupBy('services.name', 'services.category')
                ->orderBy('salon_count', 'desc')
                ->limit(50)
                ->get()
                ->map(function ($service) {
                    return [
                        'name' => $service->name,
                        'category' => $service->category,
                        'salon_count' => $service->salon_count,
                        'min_price' => $service->min_price,
                        'max_price' => $service->max_price,
                        // Normalized name for search (remove diacritics)
                        'search_name' => $this->normalizeText($service->name),
                    ];
                });

            // Get popular categories
            $categories = Service::query()
                ->join('salons', 'services.salon_id', '=', 'salons.id')
                ->where('salons.status', 'approved')
                ->whereRaw('salons.is_hidden = false')
                ->select('services.category', DB::raw('COUNT(*) as service_count'))
                ->groupBy('services.category')
                ->orderBy('service_count', 'desc')
                ->get()
                ->map(function ($category) {
                    return [
                        'name' => $category->category,
                        'count' => $category->service_count,
                        'search_name' => $this->normalizeText($category->category),
                    ];
                });

            return [
                'services' => $services,
                'categories' => $categories,
                'total' => $services->count(),
            ];
        });

        return response()->json($data);
    }

    /**
     * Normalize text for search (remove Croatian diacritics)
     */
    private function isValidSearchDate(string $date): bool
    {
        return preg_match('/^\d{2}\.\d{2}\.\d{4}$/', $date) === 1
            || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1;
    }

    private function normalizeText(string $text): string
    {
        $replacements = [
            'š' => 's', 'Š' => 'S',
            'č' => 'c', 'Č' => 'C',
            'ć' => 'c', 'Ć' => 'C',
            'ž' => 'z', 'Ž' => 'Z',
            'đ' => 'd', 'Đ' => 'D',
        ];

        return strtolower(strtr($text, $replacements));
    }

    /**
     * Get salons for a specific city (SEO page)
     */
    public function salonsByCity(string $citySlug): JsonResponse
    {
        // First, try to find the city in locations table
        $location = Location::where('city_slug', $citySlug)->first();

        // If no location found, try to find salons with this city_slug
        $salons = Salon::publiclyListed()
            ->where('city_slug', $citySlug)
            ->with(['images', 'services', 'staff'])
            ->withCount(['reviews', 'staff'])
            ->orderByDesc('rating')
            ->paginate(20);

        // Determine city name
        $cityName = $location?->name ?? ($salons->first()?->city ?? $this->slugToName($citySlug));

        // Always return success with city info, even if no salons
        return response()->json([
            'city' => [
                'name' => $cityName,
                'slug' => $citySlug,
            ],
            'salons' => SalonResource::collection($salons),
            'total' => $salons->total(),
            'meta' => [
                'title' => 'Frizeri i Kozmetičari u ' . $cityName . ' - Pronađite Najboljeg | Frizerino',
                'description' => $salons->total() > 0
                    ? 'Lista svih frizersko-kozmetičkih salona u gradu ' . $cityName . '. Pogledajte cijene usluga, recenzije klijenata i zakažite svoj termin online. ' . $salons->total() . ' salona dostupno.'
                    : 'Trenutno nema registrovanih salona u gradu ' . $cityName . '. Budite prvi koji će registrovati svoj salon na Frizerino platformi.',
                'keywords' => ['frizer ' . $cityName, 'kozmetičar ' . $cityName, 'frizerski salon ' . $cityName, 'frizeri ' . $cityName, 'šišanje ' . $cityName, 'salon ljepote ' . $cityName],
                'canonical' => '/saloni/' . $citySlug,
            ],
            'schema' => $salons->total() > 0 ? $this->generateCitySchema($cityName, $salons->items()) : null,
        ]);
    }

    /**
     * Convert slug to readable city name
     */
    private function slugToName(string $slug): string
    {
        // Common city name mappings
        $cityNames = [
            'sarajevo' => 'Sarajevo',
            'banja-luka' => 'Banja Luka',
            'tuzla' => 'Tuzla',
            'zenica' => 'Zenica',
            'mostar' => 'Mostar',
            'bihac' => 'Bihać',
            'bijeljina' => 'Bijeljina',
            'brcko' => 'Brčko',
            'prijedor' => 'Prijedor',
            'doboj' => 'Doboj',
            'trebinje' => 'Trebinje',
            'cazin' => 'Cazin',
            'bugojno' => 'Bugojno',
            'livno' => 'Livno',
            'gradiska' => 'Gradiška',
            'gracanica' => 'Gračanica',
            'gorazde' => 'Goražde',
            'visoko' => 'Visoko',
            'konjic' => 'Konjic',
            'srebrenik' => 'Srebrenik',
            'kakanj' => 'Kakanj',
            'modrica' => 'Modriča',
            'sanski-most' => 'Sanski Most',
            'velika-kladusa' => 'Velika Kladuša',
            'zivinice' => 'Živinice',
            'lukavac' => 'Lukavac',
            'tesanj' => 'Tešanj',
            'travnik' => 'Travnik',
            'capljina' => 'Čapljina',
            'siroki-brijeg' => 'Široki Brijeg',
            'orasje' => 'Orašje',
            'derventa' => 'Derventa',
            'laktasi' => 'Laktaši',
            'vogosca' => 'Vogošća',
            'ilidza' => 'Ilidža',
            'hadzici' => 'Hadžići',
            'novi-grad' => 'Novi Grad',
            'stari-grad' => 'Stari Grad',
            'centar' => 'Centar',
            'novo-sarajevo' => 'Novo Sarajevo',
        ];

        return $cityNames[$slug] ?? ucwords(str_replace('-', ' ', $slug));
    }

    /**
     * Get salon by slug for SEO-friendly URL
     */
    public function salonBySlug(string $slug): JsonResponse
    {
        $cacheKey = 'salon.profile.' . $slug;

        $data = \Illuminate\Support\Facades\Cache::remember($cacheKey, 600, function () use ($slug) {
            $salon = Salon::publiclyListed()
                ->where('slug', $slug)
                ->with([
                    'images',
                    'services.staff',
                    'services.images',
                    'staff',
                    'salonBreaks',
                    'salonVacations',
                    'reviews' => function ($query) {
                        $query->latest()->limit(10);
                    },
                    'reviews.client',
                ])
                ->withCount('reviews')
                ->first();

            if (!$salon) {
                return null;
            }

            return [
                'salon' => new SalonResource($salon),
                'meta' => [
                    'title' => $salon->meta_title ?: $salon->name . ' - Frizersko-Kozmetički Salon u ' . $salon->city,
                    'description' => $salon->meta_description ?: 'Posjetite ' . $salon->name . ' u gradu ' . $salon->city . '. ' . Str::limit($salon->description, 150),
                    'keywords' => $salon->meta_keywords ?: [$salon->name, 'frizer ' . $salon->city, 'kozmetičar ' . $salon->city, 'frizersko-kozmetički salon'],
                    'canonical' => '/salon/' . $salon->slug,
                    'image' => $salon->images->where('is_primary', true)->first()?->url,
                ],
                'schema' => $this->generateSalonSchema($salon),
            ];
        });

        if (!$data) {
            return response()->json([
                'message' => 'Salon nije pronađen',
            ], 404);
        }

        return response()->json($data);
    }

    /**
     * Public search with filtering
     */
    public function search(Request $request): JsonResponse
    {
        // Create cache key from request parameters and global search version
        $cacheKey = 'search:v' . CacheService::searchCacheVersion() . ':' . md5(json_encode($request->all()));

        // Cache for 10 minutes for category searches (no date/time), 2 minutes for others
        // Skip cache if date/time filters are present (real-time availability)
        $useCache = !$request->filled('date') && !$request->filled('time');
        $cacheDuration = $request->filled('service') && !$request->filled('date') ? 600 : 120; // 10min for categories, 2min for others

        if ($useCache && \Illuminate\Support\Facades\Cache::has($cacheKey)) {
            return response()->json(\Illuminate\Support\Facades\Cache::get($cacheKey));
        }

        $query = Salon::publiclyListed()
            ->with([
                'images' => function ($q) {
                    $q->orderBy('is_primary', 'desc')->limit(3); // Only load first 3 images
                },
                'services' => function ($q) {
                    $q->select('id', 'salon_id', 'name', 'category', 'price', 'duration'); // Only needed fields
                },
                'owner:id,name'
            ])
            ->withCount(['reviews', 'staff']);

        // Filter by date and time availability
        if ($request->filled('date') || $request->filled('time')) {
            $date = $request->filled('date') ? $request->date : now()->format('d.m.Y');
            $time = $request->filled('time') ? $request->time : null;
            $duration = $request->filled('duration') ? (int) $request->duration : 60;

            $dateIsValid = $this->isValidSearchDate($date);

            if ($dateIsValid) {
                $availableSalonIds = $this->appointmentService->getAvailableSalonIds($date, $time, $duration);

                if (empty($availableSalonIds)) {
                    return response()->json([
                        'salons' => [],
                        'filters' => [
                            'applied' => $request->only(['q', 'city', 'service', 'min_rating', 'audience', 'date', 'time']),
                            'available_cities' => $this->getAvailableCities(),
                        ],
                        'meta' => [
                            'current_page' => 1,
                            'last_page' => 1,
                            'per_page' => $request->per_page ?? 12,
                            'total' => 0,
                        ],
                    ]);
                }

                $query->whereIn('id', $availableSalonIds);
            }
        }

        // Search by name with fuzzy matching for Croatian diacritics
        if ($request->filled('q')) {
            $searchTerm = $request->q;
            $normalizedSearch = $this->normalizeText($searchTerm);

            $query->where(function ($q) use ($searchTerm, $normalizedSearch) {
                // Direct match
                $q->where('name', 'ilike', "%{$searchTerm}%")
                    ->orWhere('description', 'ilike', "%{$searchTerm}%")
                    ->orWhere('city', 'ilike', "%{$searchTerm}%")
                    // Also search with normalized text for fuzzy matching
                    ->orWhereRaw("TRANSLATE(LOWER(name), 'šŠčČćĆžŽđĐ', 'sScCcCzZdD') ILIKE ?", ["%{$normalizedSearch}%"])
                    ->orWhereRaw("TRANSLATE(LOWER(description), 'šŠčČćĆžŽđĐ', 'sScCcCzZdD') ILIKE ?", ["%{$normalizedSearch}%"])
                    // Search in services
                    ->orWhereHas('services', function ($sq) use ($searchTerm, $normalizedSearch) {
                        $sq->where('name', 'ilike', "%{$searchTerm}%")
                           ->orWhere('category', 'ilike', "%{$searchTerm}%")
                           ->orWhereRaw("TRANSLATE(LOWER(name), 'šŠčČćĆžŽđĐ', 'sScCcCzZdD') ILIKE ?", ["%{$normalizedSearch}%"])
                           ->orWhereRaw("TRANSLATE(LOWER(category), 'šŠčČćĆžŽđĐ', 'sScCcCzZdD') ILIKE ?", ["%{$normalizedSearch}%"]);
                    });
            });
        }

        // Filter by city (with fuzzy matching for Croatian diacritics)
        if ($request->filled('city')) {
            $citySearch = $request->city;
            $normalizedCity = $this->normalizeText($citySearch);

            $query->where(function ($q) use ($citySearch, $normalizedCity) {
                $q->where('city', 'ilike', $citySearch)
                  ->orWhere('city_slug', 'ilike', $normalizedCity)
                  ->orWhereRaw("TRANSLATE(LOWER(city), 'šŠčČćĆžŽđĐ', 'sScCcCzZdD') ILIKE ?", [strtolower($normalizedCity)]);
            });
        }

        // Filter by service type
        if ($request->filled('service')) {
            $serviceSearch = $request->service;

            // Map frontend category names to service keywords
            $categoryKeywords = [
                'Frizeri' => ['šišanje', 'farbanje', 'pramenovi', 'feniranje', 'styling', 'kosa', 'frizer'],
                'Kozmetičari' => ['tretman lica', 'čišćenje lica', 'anti-age', 'kozmetika', 'njega lica', 'piling'],
                'Manikir' => ['manikir', 'gel lak', 'nadogradnja noktiju', 'nail art', 'nokti', 'gel'],
                'Pedikir' => ['pedikir', 'medicinski pedikir', 'njega stopala', 'stopala'],
                'Berber' => ['muško šišanje', 'brada', 'brijanje', 'fade', 'berber', 'muški'],
                'Depilacija' => ['depilacija', 'vosak', 'laser', 'šećerna pasta', 'epilacija'],
                'Masaža' => ['masaža', 'relax', 'sportska masaža', 'anticelulitna', 'terapeutska'],
                'Trepavice' => ['trepavice', 'nadogradnja trepavica', 'lash lift', 'laminacija trepavica', 'lashes'],
                'Obrve' => ['obrve', 'microblading', 'laminacija obrva', 'oblikovanje obrva', 'brows'],
            ];

            // Get keywords for the category if it matches
            $keywords = $categoryKeywords[$serviceSearch] ?? [$serviceSearch];

            $query->whereHas('services', function ($q) use ($keywords) {
                $q->where(function ($sq) use ($keywords) {
                    foreach ($keywords as $keyword) {
                        $sq->orWhere('name', 'ilike', "%{$keyword}%")
                           ->orWhere('category', 'ilike', "%{$keyword}%")
                           ->orWhere('description', 'ilike', "%{$keyword}%");
                    }
                });
            });
        }

        // Filter by rating
        if ($request->filled('min_rating')) {
            $query->where('rating', '>=', $request->min_rating);
        }

        // Filter by target audience (whitelist keys to prevent JSON path probing)
        if ($request->filled('audience')) {
            $allowedAudience = ['women', 'men', 'children'];
            $audience = is_array($request->audience) ? $request->audience : [$request->audience];
            foreach ($audience as $type) {
                if (in_array($type, $allowedAudience, true)) {
                    $query->whereJsonContains('target_audience->' . $type, true);
                }
            }
        }

        // Sort options - map frontend values to database columns.
        // Only whitelisted columns/directions are allowed (no arbitrary orderBy).
        $sortMapping = [
            'newest' => ['created_at', 'desc'],
            'oldest' => ['created_at', 'asc'],
            'rating' => ['rating', 'desc'],
            'name' => ['name', 'asc'],
            'review_count' => ['review_count', 'desc'],
        ];

        $requestedSort = $request->sort ?? 'rating';
        [$sortField, $defaultDirection] = $sortMapping[$requestedSort] ?? $sortMapping['rating'];

        $sortDirection = strtolower((string) ($request->direction ?? $defaultDirection));
        if (!in_array($sortDirection, ['asc', 'desc'], true)) {
            $sortDirection = $defaultDirection;
        }

        $query->orderBy($sortField, $sortDirection);

        // Cap per_page to avoid resource exhaustion from huge page sizes.
        $perPage = (int) ($request->per_page ?? 12);
        $perPage = max(1, min($perPage, 50));

        $salons = $query->paginate($perPage);

        $responseData = [
            'salons' => SalonResource::collection($salons),
            'filters' => [
                'applied' => $request->only(['q', 'city', 'service', 'min_rating', 'audience', 'date', 'time']),
                'available_cities' => $this->getAvailableCities(),
            ],
            'meta' => [
                'current_page' => $salons->currentPage(),
                'last_page' => $salons->lastPage(),
                'per_page' => $salons->perPage(),
                'total' => $salons->total(),
                'from' => $salons->firstItem(),
                'to' => $salons->lastItem(),
            ],
        ];

        // Cache the response if applicable
        if ($useCache) {
            \Illuminate\Support\Facades\Cache::put($cacheKey, $responseData, $cacheDuration);
        }

        return response()->json($responseData);
    }

    /**
     * Store a guest appointment (no authentication required)
     */
    public function storeGuestAppointment(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'salon_id' => 'required|exists:salons,id',
            'staff_id' => 'required|exists:staff,id',
            'service_id' => 'required_without:services|exists:services,id',
            'services' => 'required_without:service_id|array|min:1',
            'services.*.id' => 'required_with:services|exists:services,id',
            'date' => ['required', 'regex:/^\d{2}\.\d{2}\.\d{4}$/'],
            'time' => 'required|date_format:H:i',
            'notes' => 'nullable|string|max:500',
            // Guest information
            'guest_name' => 'required|string|max:255',
            'guest_email' => 'nullable|email|max:255',
            'guest_phone' => ['required', 'string', 'max:20', 'regex:/^[0-9+\-\(\)\s]{8,20}$/'],
            'guest_address' => 'nullable|string|max:500',
            // Optional: create account
            'create_account' => 'boolean',
            'password' => 'required_if:create_account,true|min:8|nullable',
        ], [
            'date.regex' => 'Datum mora biti u formatu DD.MM.YYYY',
            'guest_name.required' => 'Ime i prezime su obavezni',
            'guest_phone.required' => 'Broj telefona je obavezan',
            'guest_phone.regex' => 'Broj telefona nije u ispravnom formatu',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validacija nije uspjela',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $appointment = $this->bookingService->createAppointment($request->all(), [
                'booking_source' => 'public',
                'is_guest' => true,
                'create_guest_user' => true,
                'idempotency_key' => $request->header('Idempotency-Key') ?: $request->input('idempotency_key'),
            ]);

            $appointment->load(['salon', 'staff', 'service']);
            $services = $appointment->services();
            $service = $services->first() ?: $appointment->service;

            return response()->json([
                'message' => 'Termin uspjesno zakazan!',
                'appointment' => [
                    'id' => $appointment->id,
                    'date' => Carbon::parse($appointment->date)->format('d.m.Y'),
                    'time' => $appointment->time,
                    'end_time' => $appointment->end_time,
                    'status' => $appointment->status,
                    'total_price' => $appointment->total_price,
                    'client_email' => $appointment->client_email,
                    'salon' => [
                        'id' => $appointment->salon->id,
                        'name' => $appointment->salon->name,
                        'address' => $appointment->salon->address,
                        'city' => $appointment->salon->city,
                    ],
                    'staff' => [
                        'id' => $appointment->staff->id,
                        'name' => $appointment->staff->name,
                        'role' => $appointment->staff->role,
                    ],
                    'service' => $service ? [
                        'id' => $service->id,
                        'name' => $service->name,
                        'duration' => $service->duration,
                        'price' => $service->price,
                    ] : null,
                    'services' => $services->map(fn ($item) => [
                        'id' => $item->id,
                        'name' => $item->name,
                        'duration' => $item->duration,
                        'price' => $item->price,
                    ])->values()->all(),
                    'service_name' => $services->pluck('name')->join(', ') ?: ($service?->name),
                    'staff_name' => $appointment->staff->name,
                ],
                'confirmation_message' => $appointment->status === 'confirmed'
                    ? 'Vas termin je potvrdjen. Vidimo se!'
                    : 'Vas termin ceka potvrdu salona. Obavijestit cemo vas putem SMS-a ili email-a.',
            ], 201);
        } catch (BookingConflictException $e) {
            Log::warning('Double booking attempt prevented (guest)', [
                'guest_name' => $request->guest_name,
                'staff_id' => $request->staff_id,
                'date' => $request->date,
                'time' => $request->time,
            ]);

            return response()->json([
                'message' => 'Ovaj termin je upravo zauzet. Molimo izaberite drugo vrijeme.',
                'code' => $e->reasonCode(),
                'reason_code' => $e->reasonCode(),
            ], 409);
        } catch (BookingUnavailableException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'code' => $e->reasonCode(),
                'reason_code' => $e->reasonCode(),
                'redirect_to_time' => true,
            ], 422);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            Log::warning('Public booking request rejected', [
                'error' => $e->getMessage(),
                'type' => get_class($e),
            ]);

            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

    }

    /**
     * Get available time slots for a staff member (public)
     */
    public function availableSlots(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'staff_id' => 'required|exists:staff,id',
            'service_id' => 'required|exists:services,id',
            'date' => ['required', 'regex:/^\d{2}\.\d{2}\.\d{4}$/'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validacija nije uspjela',
                'errors' => $validator->errors(),
            ], 422);
        }

        $staff = Staff::with(['breaks', 'vacations', 'salon.salonBreaks', 'salon.salonVacations', 'services'])
            ->findOrFail($request->staff_id);
        $service = Service::findOrFail($request->service_id);

        $slots = $this->appointmentService->getAvailableSlots($staff, $request->date, $service->duration);

        return response()->json([
            'date' => $request->date,
            'staff' => $staff->name,
            'service' => $service->name,
            'duration' => $service->duration,
            'slots' => $slots,
        ]);
    }

    /**
     * Get available time slots for multiple services (public)
     * Uses the same staff member for all services
     */
    public function availableSlotsMulti(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'salon_id' => 'required|exists:salons,id',
            'date' => ['required', 'regex:/^\d{2}\.\d{2}\.\d{4}$/'],
            'services' => 'required|array|min:1',
            'services.*.serviceId' => 'required|exists:services,id',
            'services.*.staffId' => 'required|exists:staff,id',
            'services.*.duration' => 'sometimes|integer|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validacija nije uspjela',
                'errors' => $validator->errors(),
            ], 422);
        }

        $salon = Salon::findOrFail($request->salon_id);

        try {
            $servicesData = $this->salonService->resolveSlotServicesFromDatabase(
                $salon->id,
                $request->services
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        $slots = $this->salonService->getAvailableTimeSlotsForMultipleServices(
            $salon,
            $request->date,
            $servicesData
        );

        return response()->json([
            'slots' => $slots,
        ]);
    }

    /**
     * Get available dates for a month (optimized - single API call)
     * Returns all dates that have at least one available slot
     */
    public function availableDatesMonth(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'salon_id' => 'required|exists:salons,id',
            'staff_id' => 'required|exists:staff,id',
            'month' => ['required', 'regex:/^\d{4}-\d{2}$/'], // YYYY-MM format
            'services' => 'required|array|min:1',
            'services.*.serviceId' => 'required|exists:services,id',
            'services.*.staffId' => 'required|exists:staff,id',
            'services.*.duration' => 'sometimes|integer|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validacija nije uspjela',
                'errors' => $validator->errors(),
            ], 422);
        }

        $salon = Salon::findOrFail($request->salon_id);
        $staff = Staff::with(['vacations', 'breaks', 'salon.salonVacations', 'salon.salonBreaks'])
            ->findOrFail($request->staff_id);

        try {
            $servicesData = $this->salonService->resolveSlotServicesFromDatabase(
                $salon->id,
                $request->services
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }

        // Parse month
        $monthStr = $request->month;
        $year = (int) substr($monthStr, 0, 4);
        $month = (int) substr($monthStr, 5, 2);

        // Get first and last day of month
        $firstDay = \Carbon\Carbon::createFromDate($year, $month, 1);
        $lastDay = $firstDay->copy()->endOfMonth();
        $today = \Carbon\Carbon::today(config('app.business_timezone', 'Europe/Sarajevo'));

        $dates = [];

        // Check each day in the month
        for ($day = $firstDay->copy(); $day <= $lastDay; $day->addDay()) {
            $dateStr = $day->format('d.m.Y');
            $isoDate = $day->format('Y-m-d');

            // Skip past dates
            if ($day < $today) {
                continue;
            }

            // Check if staff is on vacation
            $isOnVacation = $staff->vacations()->where(function ($query) use ($isoDate) {
                $query->where('start_date', '<=', $isoDate)
                    ->where('end_date', '>=', $isoDate);
            })->exists();

            // Check if salon is on vacation
            $salonOnVacation = $staff->salon->salonVacations()->where(function ($query) use ($isoDate) {
                $query->where('start_date', '<=', $isoDate)
                    ->where('end_date', '>=', $isoDate);
            })->exists();

            if ($isOnVacation || $salonOnVacation) {
                $dates[] = [
                    'date' => $isoDate,
                    'available' => false,
                    'status' => 'closed',
                    'reason' => 'vacation'
                ];
                continue;
            }

            // Check if salon is open on this day
            $dayOfWeek = strtolower($day->format('l'));
            $salonHours = $salon->working_hours[$dayOfWeek] ?? null;
            if (!$salonHours || !($salonHours['is_open'] ?? false)) {
                $dates[] = [
                    'date' => $isoDate,
                    'available' => false,
                    'status' => 'closed',
                    'reason' => 'salon_closed'
                ];
                continue;
            }

            // Check if staff is working on this day
            $staffHours = $staff->working_hours[$dayOfWeek] ?? null;
            if (!$staffHours || !($staffHours['is_working'] ?? false)) {
                $dates[] = [
                    'date' => $isoDate,
                    'available' => false,
                    'status' => 'closed',
                    'reason' => 'staff_not_working'
                ];
                continue;
            }

            // Get available slots for this day
            $slots = $this->salonService->getAvailableTimeSlotsForMultipleServices(
                $salon,
                $dateStr,
                $servicesData
            );

            $totalSlots = count($slots);

            if ($totalSlots === 0) {
                $dates[] = [
                    'date' => $isoDate,
                    'available' => false,
                    'status' => 'full',
                    'available_slots' => 0,
                    'total_slots' => 0
                ];
            } else {
                // Determine status based on available slots
                // We don't know total possible slots, so we use slot count as indicator
                $status = $totalSlots < 5 ? 'busy' : 'available';

                $dates[] = [
                    'date' => $isoDate,
                    'available' => true,
                    'status' => $status,
                    'available_slots' => $totalSlots,
                    'total_slots' => $totalSlots
                ];
            }
        }

        return response()->json([
            'dates' => $dates,
            'month' => $monthStr,
        ]);
    }

    /**
     * Generate sitemap data
     */
    public function sitemap(): JsonResponse
    {
        $salons = Salon::publiclyListed()
            ->select('slug', 'city_slug', 'updated_at')
            ->get()
            ->map(fn($s) => [
                'url' => '/salon/' . $s->slug,
                'lastmod' => $s->updated_at->toIso8601String(),
                'priority' => '0.8',
                'changefreq' => 'weekly',
            ]);

        $cities = Salon::publiclyListed()
            ->select('city_slug')
            ->distinct()
            ->get()
            ->map(fn($c) => [
                'url' => '/frizer-' . $c->city_slug,
                'priority' => '0.9',
                'changefreq' => 'daily',
            ]);

        $staticPages = [
            ['url' => '/', 'priority' => '1.0', 'changefreq' => 'daily'],
            ['url' => '/pretraga', 'priority' => '0.9', 'changefreq' => 'daily'],
        ];

        return response()->json([
            'urls' => array_merge($staticPages, $cities->toArray(), $salons->toArray()),
        ]);
    }

    /**
     * Generate XML sitemap
     */
    public function sitemapXml(): \Illuminate\Http\Response
    {
        $baseUrl = config('app.frontend_url', 'https://frizerski-saloni.ba');

        $salons = Salon::publiclyListed()
            ->select('slug', 'updated_at')
            ->get();

        $cities = Salon::publiclyListed()
            ->select('city_slug')
            ->distinct()
            ->get();

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . PHP_EOL;
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . PHP_EOL;

        // Static pages
        $xml .= $this->sitemapUrl($baseUrl . '/', '1.0', 'daily');
        $xml .= $this->sitemapUrl($baseUrl . '/pretraga', '0.9', 'daily');

        // City pages
        foreach ($cities as $city) {
            $xml .= $this->sitemapUrl($baseUrl . '/frizer-' . $city->city_slug, '0.9', 'daily');
        }

        // Salon pages
        foreach ($salons as $salon) {
            $xml .= $this->sitemapUrl(
                $baseUrl . '/salon/' . $salon->slug,
                '0.8',
                'weekly',
                $salon->updated_at->toIso8601String()
            );
        }

        $xml .= '</urlset>';

        return response($xml, 200, ['Content-Type' => 'application/xml']);
    }

    /**
     * Helper: Generate single sitemap URL entry
     */
    private function sitemapUrl(string $url, string $priority, string $changefreq, ?string $lastmod = null): string
    {
        $entry = '  <url>' . PHP_EOL;
        $entry .= '    <loc>' . htmlspecialchars($url) . '</loc>' . PHP_EOL;
        if ($lastmod) {
            $entry .= '    <lastmod>' . $lastmod . '</lastmod>' . PHP_EOL;
        }
        $entry .= '    <changefreq>' . $changefreq . '</changefreq>' . PHP_EOL;
        $entry .= '    <priority>' . $priority . '</priority>' . PHP_EOL;
        $entry .= '  </url>' . PHP_EOL;
        return $entry;
    }

    /**
     * Helper: Get available cities for filters
     */
    private function getAvailableCities(): array
    {
        return Salon::publiclyListed()
            ->whereNotNull('city_slug')
            ->select('city', 'city_slug')
            ->distinct()
            ->orderBy('city')
            ->get()
            ->toArray();
    }

    /**
     * Helper: Generate JSON-LD schema for salon
     */
    private function generateSalonSchema(Salon $salon): array
    {
        $primaryImage = $salon->images->where('is_primary', true)->first();

        return [
            '@context' => 'https://schema.org',
            '@type' => 'HairSalon',
            'name' => $salon->name,
            'description' => $salon->description,
            'image' => $primaryImage?->url,
            'address' => [
                '@type' => 'PostalAddress',
                'streetAddress' => $salon->address,
                'addressLocality' => $salon->city,
                'postalCode' => $salon->postal_code,
                'addressCountry' => $salon->country ?? 'BA',
            ],
            'telephone' => $salon->phone,
            'email' => $salon->email,
            'url' => config('app.frontend_url') . '/salon/' . $salon->slug,
            'aggregateRating' => $salon->review_count > 0 ? [
                '@type' => 'AggregateRating',
                'ratingValue' => round($salon->rating, 1),
                'reviewCount' => $salon->review_count,
                'bestRating' => 5,
                'worstRating' => 1,
            ] : null,
            'priceRange' => $this->getPriceRange($salon),
            'openingHoursSpecification' => $this->getOpeningHours($salon),
        ];
    }

    /**
     * Helper: Generate JSON-LD schema for city page
     */
    private function generateCitySchema(string $cityName, array $salons): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'ItemList',
            'name' => 'Frizerski saloni u ' . $cityName,
            'description' => 'Lista frizerskih salona u gradu ' . $cityName,
            'numberOfItems' => count($salons),
            'itemListElement' => collect($salons)->map(function ($salon, $index) {
                return [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'item' => [
                        '@type' => 'HairSalon',
                        'name' => $salon->name,
                        'url' => config('app.frontend_url') . '/salon/' . $salon->slug,
                    ],
                ];
            })->toArray(),
        ];
    }

    /**
     * Helper: Get price range for schema
     */
    private function getPriceRange(Salon $salon): string
    {
        $prices = $salon->services->pluck('price')->filter();
        if ($prices->isEmpty()) {
            return '$$';
        }

        $avg = $prices->avg();
        if ($avg < 15) return '$';
        if ($avg < 30) return '$$';
        if ($avg < 50) return '$$$';
        return '$$$$';
    }

    /**
     * Helper: Get opening hours for schema
     */
    private function getOpeningHours(Salon $salon): array
    {
        if (!$salon->working_hours) {
            return [];
        }

        $dayMap = [
            'monday' => 'Monday',
            'tuesday' => 'Tuesday',
            'wednesday' => 'Wednesday',
            'thursday' => 'Thursday',
            'friday' => 'Friday',
            'saturday' => 'Saturday',
            'sunday' => 'Sunday',
        ];

        $hours = [];
        foreach ($salon->working_hours as $day => $schedule) {
            if (!empty($schedule['is_open']) && !empty($schedule['open']) && !empty($schedule['close'])) {
                $hours[] = [
                    '@type' => 'OpeningHoursSpecification',
                    'dayOfWeek' => $dayMap[$day] ?? ucfirst($day),
                    'opens' => $schedule['open'],
                    'closes' => $schedule['close'],
                ];
            }
        }

        return $hours;
    }

    /**
     * Get SEO meta tags for a specific page
     */
    public function getSeoMeta(Request $request): JsonResponse
    {
        $type = $request->input('type'); // 'salon', 'city', 'homepage', 'category'
        $slug = $request->input('slug');
        $city = $request->input('city');
        $category = $request->input('category');

        $seoService = new \App\Services\SeoService();

        try {
            switch ($type) {
                case 'salon':
                    $salon = Salon::publiclyListed()->where('slug', $slug)
                        ->with(['services', 'reviews'])
                        ->firstOrFail();
                    $meta = $seoService->generateSalonMeta($salon);
                    break;

                case 'city':
                    $meta = $seoService->generateCityMeta($city, $category);
                    break;

                case 'homepage':
                    $meta = $seoService->generateHomepageMeta();
                    break;

                default:
                    return response()->json([
                        'error' => 'Invalid type'
                    ], 400);
            }

            return response()->json($meta);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to generate SEO meta',
                'message' => $e->getMessage()
            ], 500);
        }
    }
}
