<x-layout theme="theme-ride">
    <x-slot:title>Book a Ride — RideMyCars</x-slot>
    <x-slot:head>
        @php
            $activeGateways = \App\Services\SettingService::getActivePaymentGateways();
            $stripeActive = isset($activeGateways['stripe']);
            $anetActive = isset($activeGateways['authorizenet']);
            $momoActive = isset($activeGateways['momo']);
            $cashActive = isset($activeGateways['cash']);
            $defaultGateway = $cashActive ? 'cash' : (array_key_first($activeGateways) ?? 'authorizenet');
            $gmapsKey = trim((string) config('services.google_maps.api_key'));
            if (empty($gmapsKey)) {
                $gmapsKey = trim((string) env('GOOGLE_MAPS_API_KEY'));
            }
            if (empty($gmapsKey)) {
                $gmapsKey = 'AIzaSyACN52o17kFjtg_K45rKU_ETTJ6WaXvkC0';
            }
        @endphp
        <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
        <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
        <script async src="https://maps.googleapis.com/maps/api/js?key={{ $gmapsKey }}&libraries=places,geometry&loading=async"></script>
        <style>
            .pac-container {
                border-radius: 16px;
                box-shadow: 0 12px 40px rgba(0,0,0,0.18);
                border: 1px solid rgba(0,0,0,0.08);
                margin-top: 6px;
                z-index: 9999999 !important;
            }
            .pac-item {
                white-space: normal !important;
                word-wrap: break-word !important;
                padding: 12px 16px !important;
                font-size: 14px !important;
            }
            @keyframes pulse-radar {
                0% { transform: scale(0.95); opacity: 0.8; }
                50% { transform: scale(1.15); opacity: 0.3; }
                100% { transform: scale(0.95); opacity: 0.8; }
            }
            .animate-pulse-radar {
                animation: pulse-radar 2s infinite ease-in-out;
            }
        </style>
    </x-slot>

    <main class="w-full mx-auto px-4 py-6 sm:px-6 lg:px-8 max-w-[1500px]" x-data="rideBooking()">
        <!-- Category Banner Component & Official Ride Promo Spotlight -->
        <x-category-banner category="Ride" />

        <!-- Official 50% Off Promo Flyer Banner (Dual Hatchback & Sedan Editions) -->
        <div class="mb-6 rounded-3xl bg-gradient-to-r from-amber-500/15 via-orange-500/10 to-amber-500/5 border-2 border-amber-300 dark:border-amber-500/30 p-4 sm:p-5 shadow-lg relative overflow-hidden"
             x-data="{ showRideFlyerModal: false, activeRideFlyer: 'hatchback' }">
            <div class="relative z-10 flex flex-col lg:flex-row items-center justify-between gap-5">
                <div class="flex items-center gap-4 w-full lg:w-auto">
                    <!-- Flyer Thumbnails with Active Indicator -->
                    <div class="flex items-center gap-2 shrink-0">
                        <div class="w-14 h-18 sm:w-16 sm:h-22 rounded-2xl overflow-hidden shadow-md border-2 shrink-0 cursor-pointer group bg-gradient-to-br from-amber-50 to-white dark:bg-[#1a1a1a] relative transition-all"
                             :class="activeRideFlyer === 'hatchback' ? 'border-amber-500 ring-2 ring-amber-400/50 scale-105' : 'border-gray-300 dark:border-white/20 opacity-70 hover:opacity-100'"
                             @click="activeRideFlyer = 'hatchback'; showRideFlyerModal = true">
                            <img src="{{ asset('images/promo-ride-payless.jpg') }}" alt="Ride More, Pay Less - Hatchback" class="w-full h-full object-cover">
                            <span class="absolute bottom-0 inset-x-0 bg-amber-500 text-[8px] font-black text-center text-gray-950 uppercase py-0.5">Hatchback</span>
                        </div>
                        <div class="w-14 h-18 sm:w-16 sm:h-22 rounded-2xl overflow-hidden shadow-md border-2 shrink-0 cursor-pointer group bg-gradient-to-br from-amber-50 to-white dark:bg-[#1a1a1a] relative transition-all"
                             :class="activeRideFlyer === 'sedan' ? 'border-amber-500 ring-2 ring-amber-400/50 scale-105' : 'border-gray-300 dark:border-white/20 opacity-70 hover:opacity-100'"
                             @click="activeRideFlyer = 'sedan'; showRideFlyerModal = true">
                            <img src="{{ asset('images/promo-ride-payless-sedan.jpg') }}" alt="Ride More, Pay Less - Sedan" class="w-full h-full object-cover">
                            <span class="absolute bottom-0 inset-x-0 bg-amber-500 text-[8px] font-black text-center text-gray-950 uppercase py-0.5">Sedan</span>
                        </div>
                    </div>
                    
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="px-2.5 py-0.5 rounded-full bg-amber-500 text-gray-950 font-black text-[10px] uppercase tracking-wider shadow-xs">
                                50% OFF
                            </span>
                            <span class="text-xs font-bold text-amber-700 dark:text-amber-400">First 3 Rides Welcome Deal (iOS & Android)</span>
                        </div>
                        <h3 class="text-lg sm:text-xl font-black text-gray-950 dark:text-white leading-tight">
                            Ride More, Pay Less with RideMyCars
                        </h3>
                        <p class="text-xs text-gray-600 dark:text-gray-300 font-medium">
                            ⚡ Fast rides (minutes pickup) • 🕒 24/7 available • 🏷️ Low fares. Apply voucher <code class="font-mono bg-amber-200 dark:bg-amber-950 px-1.5 py-0.5 rounded font-black text-amber-900 dark:text-amber-300">RIDE50</code> or scan the QR code to install.
                        </p>
                    </div>
                </div>

                <div class="flex items-center gap-2.5 w-full lg:w-auto justify-end shrink-0">
                    <div class="inline-flex rounded-xl p-1 bg-amber-100/70 dark:bg-white/5 border border-amber-300/60 dark:border-white/10 text-xs font-bold">
                        <button type="button" 
                                @click="activeRideFlyer = 'hatchback'; showRideFlyerModal = true"
                                :class="activeRideFlyer === 'hatchback' ? 'bg-amber-500 text-gray-950 font-black shadow-xs' : 'text-gray-600 dark:text-gray-300'"
                                class="px-3 py-1.5 rounded-lg transition-all">
                            Hatchback Flyer
                        </button>
                        <button type="button" 
                                @click="activeRideFlyer = 'sedan'; showRideFlyerModal = true"
                                :class="activeRideFlyer === 'sedan' ? 'bg-amber-500 text-gray-950 font-black shadow-xs' : 'text-gray-600 dark:text-gray-300'"
                                class="px-3 py-1.5 rounded-lg transition-all">
                            Sedan Flyer
                        </button>
                    </div>
                    <button type="button" 
                            @click="showRideFlyerModal = true"
                            class="px-4 py-2.5 bg-white dark:bg-white/10 hover:bg-gray-100 dark:hover:bg-white/20 text-gray-900 dark:text-white font-bold text-xs rounded-xl border border-gray-200 dark:border-white/10 transition-all cursor-pointer">
                        <span>🔍 Zoom</span>
                    </button>
                    <a href="/apps#rider-app" class="px-4 py-2.5 bg-amber-500 hover:bg-amber-600 text-gray-950 font-black text-xs rounded-xl shadow-md transition-all">
                        <span>Get App →</span>
                    </a>
                </div>
            </div>

            <!-- Modal Lightbox with Flyer Toggle -->
            <template x-teleport="body">
                <div x-show="showRideFlyerModal" 
                     style="display: none;"
                     class="fixed inset-0 z-[999999] flex items-center justify-center p-4 bg-black/85 backdrop-blur-md"
                     @click.self="showRideFlyerModal = false"
                     @keydown.escape.window="showRideFlyerModal = false">
                    <div class="relative max-w-lg w-full bg-white dark:bg-[#181818] rounded-3xl p-4 shadow-2xl border border-amber-300 flex flex-col items-center">
                        <button type="button" 
                                @click="showRideFlyerModal = false"
                                class="absolute -top-3 -right-3 w-9 h-9 rounded-full bg-black text-white flex items-center justify-center text-sm font-bold shadow-lg">
                            ✕
                        </button>

                        <!-- Switcher Tabs inside Modal -->
                        <div class="inline-flex rounded-xl p-1 bg-gray-100 dark:bg-white/10 border border-gray-200 dark:border-white/10 text-xs font-bold mb-3">
                            <button type="button" 
                                    @click="activeRideFlyer = 'hatchback'"
                                    :class="activeRideFlyer === 'hatchback' ? 'bg-amber-500 text-gray-950 font-black' : 'text-gray-600 dark:text-gray-300'"
                                    class="px-4 py-1.5 rounded-lg transition-all">
                                Hatchback Edition
                            </button>
                            <button type="button" 
                                    @click="activeRideFlyer = 'sedan'"
                                    :class="activeRideFlyer === 'sedan' ? 'bg-amber-500 text-gray-950 font-black' : 'text-gray-600 dark:text-gray-300'"
                                    class="px-4 py-1.5 rounded-lg transition-all">
                                Executive Sedan Edition
                            </button>
                        </div>

                        <div class="w-full flex justify-center overflow-hidden rounded-2xl bg-gradient-to-br from-amber-500/10 via-amber-50 to-white dark:from-[#222] dark:to-[#181818] p-2 mb-3">
                            <img x-show="activeRideFlyer === 'hatchback'"
                                 src="{{ asset('images/promo-ride-payless.jpg') }}" 
                                 alt="Ride More, Pay Less - Hatchback Flyer" 
                                 class="w-full max-h-[75vh] object-contain">
                            <img x-show="activeRideFlyer === 'sedan'"
                                 src="{{ asset('images/promo-ride-payless-sedan.jpg') }}" 
                                 alt="Ride More, Pay Less - Sedan Flyer" 
                                 class="w-full max-h-[75vh] object-contain">
                        </div>

                        <div class="w-full flex items-center justify-between pt-2 border-t border-gray-100 dark:border-white/10">
                            <div>
                                <h4 class="text-xs font-black text-gray-900 dark:text-white">Ride More, Pay Less</h4>
                                <span class="text-[11px] text-amber-600 dark:text-amber-400 font-bold">50% off your first 3 rides • Code RIDE50</span>
                            </div>
                            <a href="/apps#rider-app" class="px-4 py-2 bg-amber-500 hover:bg-amber-600 text-gray-950 font-black text-xs rounded-xl">
                                Download App Now
                            </a>
                        </div>
                    </div>
                </div>
            </template>
        </div>
        
        @if(session('success'))
            <div class="mb-6 p-4 rounded-2xl bg-emerald-50 dark:bg-emerald-900/30 border border-emerald-200 dark:border-emerald-800/30 text-emerald-800 dark:text-emerald-200 font-semibold flex items-center gap-3 shadow-sm">
                <span class="text-2xl">🚘</span>
                <div>
                    <h4 class="font-extrabold text-base text-gray-900 dark:text-white">Ride Booked Successfully!</h4>
                    <p class="text-xs text-emerald-700 dark:text-emerald-300 font-medium">{{ session('success') }}</p>
                </div>
            </div>
        @endif

        @if(session('error'))
            <div class="mb-6 p-4 rounded-2xl bg-rose-50 dark:bg-rose-900/30 border border-rose-200 dark:border-rose-800/30 text-rose-800 dark:text-rose-200 font-semibold flex items-center gap-3 shadow-sm">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6 shrink-0 text-rose-500" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                <span>{{ session('error') }}</span>
            </div>
        @endif

        <form @submit.prevent="submitBooking" action="/ride/book" method="POST" class="w-full">
            @csrf
            
            <!-- DESKTOP SPLIT LAYOUT: LEFT DYNAMIC PANEL (~40%) / RIGHT LIVE MAP (~60%) -->
            <div class="flex flex-col md:flex-row items-start gap-6 w-full relative">
                
                <!-- LEFT SIDE: DYNAMIC BOOKING PANEL (40% width) -->
                <div class="w-full md:w-[420px] lg:w-[450px] shrink-0 space-y-6 z-10">
                    
                    <!-- STEP 1: FIND A TRIP (bookingStep === 'find_trip') -->
                    <div x-show="bookingStep === 'find_trip'" class="w-full bg-white dark:bg-[#111] p-6 shadow-[0_8px_30px_rgb(0,0,0,0.08)] dark:shadow-[0_8px_30px_rgb(0,0,0,0.3)] rounded-[24px] border border-gray-100 dark:border-white/10 space-y-5">
                        <!-- Active Ongoing Ride Alert Banner -->
                        <div x-show="currentRideId && !['cancelled', 'completed'].includes(rideLifecycleStatus)" style="display: none;" class="p-4 rounded-2xl bg-emerald-500/10 border border-emerald-500/30 flex items-center justify-between gap-3 text-xs">
                            <div class="flex items-center gap-2.5 min-w-0">
                                <span class="relative flex h-2.5 w-2.5 shrink-0">
                                    <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                                    <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-emerald-500"></span>
                                </span>
                                <div class="min-w-0">
                                    <p class="font-black text-gray-900 dark:text-white truncate">Ongoing Ride in Progress (<span x-text="'#' + currentRideId"></span>)</p>
                                    <p class="text-[11px] text-gray-500 dark:text-gray-400 truncate">Driver is dispatched or searching nearby</p>
                                </div>
                            </div>
                            <a :href="'/ride/track/' + currentRideId" 
                               class="px-3.5 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold rounded-xl shrink-0 transition-colors shadow-sm flex items-center gap-1">
                                <span>📍 Track Live</span>
                                <span>→</span>
                            </a>
                        </div>

                        <div class="flex items-center justify-between">
                            <h1 class="text-3xl font-black text-gray-900 dark:text-white tracking-tight">Find a trip</h1>
                            <span class="text-xs font-bold text-gray-400">Step 1 of 3</span>
                        </div>
                        
                        @if($isUnsupportedRegion ?? false)
                        <div class="p-3 bg-amber-500/10 border border-amber-500/25 rounded-2xl flex items-center gap-2.5 text-xs text-amber-800 dark:text-amber-300">
                            <svg class="w-4 h-4 text-amber-600 dark:text-amber-400 shrink-0" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="12" r="10"/>
                                <path d="M12 2a14.5 14.5 0 0 0 0 20 14.5 14.5 0 0 0 0-20"/>
                                <path d="M2 12h20"/>
                            </svg>
                            <span>Detected Region: <strong>{{ $detectedLocationName ?? 'Your Region' }}</strong>. We do not support your local currency right now, so you need to pay in <strong>USD ($)</strong>.</span>
                        </div>
                        @endif
                        
                        <!-- Promo Offer Badge -->
                        <div class="p-3.5 bg-emerald-50 dark:bg-emerald-950/40 border border-emerald-200/60 dark:border-emerald-800/40 rounded-2xl flex items-center justify-between text-xs font-extrabold text-emerald-800 dark:text-emerald-300 shadow-sm">
                            <div class="flex items-center gap-2">
                                <span>🏷️</span>
                                <span>100% off your next ride. Up to {{ $currentCurrencySymbol ?? '$' }}10.00</span>
                            </div>
                            <span class="text-emerald-500 font-extrabold cursor-pointer" title="Offer details">ⓘ</span>
                        </div>

                        <!-- Control Pills: Pickup Now & Rider Selection -->
                        <div class="flex items-center gap-2 relative">
                            <!-- Schedule Dropdown -->
                            <div class="relative flex-1" @click.away="showScheduleDropdown = false">
                                <button type="button" 
                                        @click="toggleScheduleDropdown()" 
                                        class="w-full py-2.5 px-3.5 bg-gray-100 dark:bg-[#222] hover:bg-gray-200 dark:hover:bg-[#333] rounded-full text-xs font-extrabold text-gray-900 dark:text-white flex items-center justify-between transition-all select-none cursor-pointer"
                                        :class="showScheduleDropdown ? 'ring-2 ring-black/10 dark:ring-white/20' : ''">
                                    <div class="flex items-center gap-2 min-w-0 pr-1">
                                        <span class="shrink-0">🕒</span>
                                        <span class="truncate" x-text="schedule_type === 'now' ? 'Pickup now' : getFormattedScheduledDate()">Pickup now</span>
                                    </div>
                                    <span class="text-gray-400 text-[10px] shrink-0 transition-transform duration-200" :class="showScheduleDropdown ? 'rotate-180' : ''">▼</span>
                                </button>

                                <!-- Schedule Dropdown Popover Card -->
                                <div x-show="showScheduleDropdown" 
                                     x-transition:enter="transition ease-out duration-200"
                                     x-transition:enter-start="opacity-0 translate-y-2 scale-95"
                                     x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                                     x-transition:leave="transition ease-in duration-150"
                                     x-transition:leave-start="opacity-100 translate-y-0 scale-100"
                                     x-transition:leave-end="opacity-0 translate-y-2 scale-95"
                                     class="absolute left-0 top-full mt-2 w-[310px] sm:w-[340px] max-w-[calc(100vw-2.5rem)] bg-white dark:bg-[#181818] border border-gray-200 dark:border-white/10 rounded-2xl shadow-2xl p-3.5 z-[99999] space-y-3"
                                     x-cloak
                                     style="display: none;">
                                    
                                    <div class="flex items-center justify-between pb-2 border-b border-gray-100 dark:border-white/5">
                                        <span class="text-xs font-bold text-gray-900 dark:text-white uppercase tracking-wider">When do you need a ride?</span>
                                        <button type="button" @click="showScheduleDropdown = false" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 text-xs p-1">✕</button>
                                    </div>

                                    <!-- Option 1: Pickup Now -->
                                    <button type="button" 
                                            @click="selectPickupNow()"
                                            class="w-full p-2.5 rounded-xl border text-left flex items-center justify-between transition-all cursor-pointer"
                                            :class="schedule_type === 'now' ? 'bg-emerald-50/70 dark:bg-emerald-950/30 border-emerald-500/50 text-emerald-950 dark:text-emerald-300' : 'bg-gray-50 dark:bg-white/5 border-transparent hover:border-gray-200 dark:hover:border-white/10 text-gray-700 dark:text-gray-300'">
                                        <div class="flex items-center gap-2.5">
                                            <span class="w-8 h-8 rounded-lg bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 flex items-center justify-center text-sm font-bold shrink-0">⚡</span>
                                            <div>
                                                <div class="text-xs font-bold text-gray-900 dark:text-white">Pickup now</div>
                                                <div class="text-[11px] text-gray-500 dark:text-gray-400">Driver arrives in ~3–5 mins</div>
                                            </div>
                                        </div>
                                        <span x-show="schedule_type === 'now'" class="text-emerald-600 dark:text-emerald-400 text-sm font-black">✓</span>
                                    </button>

                                    <!-- Option 2: Schedule for Later -->
                                    <div class="p-2.5 rounded-xl border transition-all"
                                         :class="schedule_type === 'later' ? 'bg-brand-500/5 border-brand-500/40' : 'bg-gray-50 dark:bg-white/5 border-transparent'">
                                        <button type="button" 
                                                @click="schedule_type = 'later'"
                                                class="w-full text-left flex items-center justify-between cursor-pointer">
                                            <div class="flex items-center gap-2.5">
                                                <span class="w-8 h-8 rounded-lg bg-brand-500/15 text-brand-600 dark:text-brand-400 flex items-center justify-center text-sm font-bold shrink-0">📅</span>
                                                <div>
                                                    <div class="text-xs font-bold text-gray-900 dark:text-white">Schedule for later</div>
                                                    <div class="text-[11px] text-gray-500 dark:text-gray-400">Plan up to 30 days ahead</div>
                                                </div>
                                            </div>
                                            <span x-show="schedule_type === 'later'" class="text-brand-500 text-sm font-black">✓</span>
                                        </button>

                                        <!-- Date & Time Picker Controls (Visible when later is selected) -->
                                        <div x-show="schedule_type === 'later'" class="mt-3 pt-3 border-t border-gray-200/60 dark:border-white/10 space-y-2.5">
                                            <div class="grid grid-cols-2 gap-2">
                                                <div>
                                                    <label class="block text-[10px] font-bold uppercase tracking-wider text-gray-500 mb-1">Date</label>
                                                    <input type="date" 
                                                           x-model="scheduledDate" 
                                                           :min="minScheduleDate" 
                                                           :max="maxScheduleDate"
                                                           class="w-full px-2.5 py-2 text-xs font-bold bg-white dark:bg-[#222] border border-gray-200 dark:border-white/10 rounded-xl text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-brand-500/20 focus:border-brand-500">
                                                </div>
                                                <div>
                                                    <label class="block text-[10px] font-bold uppercase tracking-wider text-gray-500 mb-1">Time</label>
                                                    <input type="time" 
                                                           x-model="scheduledTime" 
                                                           class="w-full px-2.5 py-2 text-xs font-bold bg-white dark:bg-[#222] border border-gray-200 dark:border-white/10 rounded-xl text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-brand-500/20 focus:border-brand-500">
                                                </div>
                                            </div>

                                            <button type="button" 
                                                    @click="confirmSchedule()" 
                                                    class="w-full py-2 px-3 bg-black hover:bg-gray-900 dark:bg-brand-500 dark:hover:bg-brand-400 text-white dark:text-black text-xs font-extrabold rounded-xl transition-all shadow-sm flex items-center justify-center gap-1.5 cursor-pointer">
                                                <span>Set Pickup Time</span>
                                                <span>→</span>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Passenger Dropdown -->
                            <div class="relative flex-1" @click.away="showRiderDropdown = false">
                                <button type="button" 
                                        @click="toggleRiderDropdown()" 
                                        class="w-full py-2.5 px-3.5 bg-gray-100 dark:bg-[#222] hover:bg-gray-200 dark:hover:bg-[#333] rounded-full text-xs font-extrabold text-gray-900 dark:text-white flex items-center justify-between transition-all select-none cursor-pointer"
                                        :class="showRiderDropdown ? 'ring-2 ring-black/10 dark:ring-white/20' : ''">
                                    <div class="flex items-center gap-2 min-w-0 pr-1">
                                        <span class="shrink-0">👤</span>
                                        <span class="truncate" x-text="riderType === 'me' ? 'For me' : (riderName ? 'For ' + riderName.split(' ')[0] : 'Someone else')">For me</span>
                                    </div>
                                    <span class="text-gray-400 text-[10px] shrink-0 transition-transform duration-200" :class="showRiderDropdown ? 'rotate-180' : ''">▼</span>
                                </button>

                                <!-- Rider Dropdown Popover Card -->
                                <div x-show="showRiderDropdown" 
                                     x-transition:enter="transition ease-out duration-200"
                                     x-transition:enter-start="opacity-0 translate-y-2 scale-95"
                                     x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                                     x-transition:leave="transition ease-in duration-150"
                                     x-transition:leave-start="opacity-100 translate-y-0 scale-100"
                                     x-transition:leave-end="opacity-0 translate-y-2 scale-95"
                                     class="absolute right-0 top-full mt-2 w-[310px] sm:w-[340px] max-w-[calc(100vw-2.5rem)] bg-white dark:bg-[#181818] border border-gray-200 dark:border-white/10 rounded-2xl shadow-2xl p-3.5 z-[99999] space-y-3"
                                     x-cloak
                                     style="display: none;">
                                    
                                    <div class="flex items-center justify-between pb-2 border-b border-gray-100 dark:border-white/5">
                                        <span class="text-xs font-bold text-gray-900 dark:text-white uppercase tracking-wider">Who is riding?</span>
                                        <button type="button" @click="showRiderDropdown = false" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 text-xs p-1">✕</button>
                                    </div>

                                    <!-- Option 1: For Me -->
                                    <button type="button" 
                                            @click="selectRiderMe()"
                                            class="w-full p-2.5 rounded-xl border text-left flex items-center justify-between transition-all cursor-pointer"
                                            :class="riderType === 'me' ? 'bg-emerald-50/70 dark:bg-emerald-950/30 border-emerald-500/50 text-emerald-950 dark:text-emerald-300' : 'bg-gray-50 dark:bg-white/5 border-transparent hover:border-gray-200 dark:border-white/10 text-gray-700 dark:text-gray-300'">
                                        <div class="flex items-center gap-2.5">
                                            <span class="w-8 h-8 rounded-lg bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 flex items-center justify-center text-sm font-bold shrink-0">👤</span>
                                            <div>
                                                <div class="text-xs font-bold text-gray-900 dark:text-white">For me</div>
                                                <div class="text-[11px] text-gray-500 dark:text-gray-400">{{ auth()->user()->name ?? 'Account owner' }} (You)</div>
                                            </div>
                                        </div>
                                        <span x-show="riderType === 'me'" class="text-emerald-600 dark:text-emerald-400 text-sm font-black">✓</span>
                                    </button>

                                    <!-- Option 2: Someone Else -->
                                    <div class="p-2.5 rounded-xl border transition-all"
                                         :class="riderType === 'someone_else' ? 'bg-brand-500/5 border-brand-500/40' : 'bg-gray-50 dark:bg-white/5 border-transparent'">
                                        <button type="button" 
                                                @click="riderType = 'someone_else'"
                                                class="w-full text-left flex items-center justify-between cursor-pointer">
                                            <div class="flex items-center gap-2.5">
                                                <span class="w-8 h-8 rounded-lg bg-brand-500/15 text-brand-600 dark:text-brand-400 flex items-center justify-center text-sm font-bold shrink-0">👥</span>
                                                <div>
                                                    <div class="text-xs font-bold text-gray-900 dark:text-white">Someone else</div>
                                                    <div class="text-[11px] text-gray-500 dark:text-gray-400">Driver contacts the passenger directly</div>
                                                </div>
                                            </div>
                                            <span x-show="riderType === 'someone_else'" class="text-brand-500 text-sm font-black">✓</span>
                                        </button>

                                        <!-- Someone Else Inputs (Visible when selected) -->
                                        <div x-show="riderType === 'someone_else'" class="mt-3 pt-3 border-t border-gray-200/60 dark:border-white/10 space-y-2.5">
                                            <div>
                                                <label class="block text-[10px] font-bold uppercase tracking-wider text-gray-500 mb-1">Rider Full Name <span class="text-red-500">*</span></label>
                                                <input type="text" 
                                                       x-model="riderName" 
                                                       placeholder="e.g. Sarah Jenkins" 
                                                       class="w-full px-3 py-2 text-xs font-semibold bg-white dark:bg-[#222] border border-gray-200 dark:border-white/10 rounded-xl text-gray-900 dark:text-white placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-brand-500/20 focus:border-brand-500">
                                            </div>

                                            <div>
                                                <label class="block text-[10px] font-bold uppercase tracking-wider text-gray-500 mb-1">Rider Phone Number <span class="text-red-500">*</span></label>
                                                <input type="tel" 
                                                       inputmode="tel"
                                                       maxlength="15"
                                                       x-model="riderPhone" 
                                                       @input="riderPhone = riderPhone.replace(/\D/g, '')"
                                                       @keypress="if (!/[0-9]/.test($event.key) && $event.key.length === 1 && !$event.ctrlKey && !$event.metaKey) $event.preventDefault();"
                                                       @paste="setTimeout(() => { riderPhone = riderPhone.replace(/\D/g, ''); }, 0)"
                                                       placeholder="e.g. 024XXXXXXX (7 to 15 digits only)" 
                                                       class="w-full px-3 py-2 text-xs font-semibold bg-white dark:bg-[#222] border border-gray-200 dark:border-white/10 rounded-xl text-gray-900 dark:text-white placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-brand-500/20 focus:border-brand-500">
                                                <p class="text-[10px] text-gray-400 mt-1">Digits only (7-15 digits). We'll send driver arrival alerts via SMS.</p>
                                            </div>

                                            <button type="button" 
                                                    @click="confirmRiderSomeoneElse()" 
                                                    class="w-full py-2 px-3 bg-black hover:bg-gray-900 dark:bg-brand-500 dark:hover:bg-brand-400 text-white dark:text-black text-xs font-extrabold rounded-xl transition-all shadow-sm flex items-center justify-center gap-1.5 cursor-pointer">
                                                <span>Save Passenger Details</span>
                                                <span>✓</span>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Unified Route Search Card (Uber / Lyft Gold Standard) -->
                        <div class="space-y-3">
                            <div class="relative bg-gray-50/90 dark:bg-[#181818] border border-gray-200 dark:border-white/10 rounded-2xl p-2.5 transition-all focus-within:border-gray-400 dark:focus-within:border-white/30 focus-within:bg-white dark:focus-within:bg-[#161616] focus-within:shadow-sm">
                                
                                <!-- Continuous Vertical Route Connector Spine -->
                                <div class="absolute left-[25px] top-6 bottom-6 w-0.5 border-l-2 border-dashed border-gray-300 dark:border-neutral-700 pointer-events-none z-0"></div>

                                <!-- 1. PICKUP LOCATION ROW -->
                                <div class="relative flex items-center min-h-[46px] z-10">
                                    <!-- Left Pin: Emerald Waypoint -->
                                    <div class="w-8 h-8 flex items-center justify-center shrink-0 mr-2 bg-gray-50/90 dark:bg-[#181818] rounded-full z-10 select-none">
                                        <span class="w-3.5 h-3.5 rounded-full bg-emerald-500 ring-4 ring-emerald-500/20 shadow-xs flex items-center justify-center">
                                            <span class="w-1 h-1 rounded-full bg-white"></span>
                                        </span>
                                    </div>

                                    <!-- Pickup Input Field -->
                                    <div class="flex-1 min-w-0 pr-1">
                                        <input type="text" id="pickup_location" name="pickup_location" x-model="pickup" required
                                               @input.debounce.250ms="onPickupInput()"
                                               @focus="mapPinMode = 'pickup'; if(pickupSuggestions.length > 0) showPickupSuggestions = true"
                                               @keydown.enter.prevent="autoSelectOrGeocodePickup()"
                                               @blur="setTimeout(() => { showPickupSuggestions = false; }, 250)"
                                               placeholder="Pickup location" 
                                               aria-label="Pickup location"
                                               class="w-full bg-transparent text-sm font-semibold text-gray-900 dark:text-white placeholder-gray-400 focus:outline-none truncate">
                                    </div>

                                    <!-- Action Buttons: Clear, Pin on Map & GPS Locate -->
                                    <div class="flex items-center gap-1 shrink-0">
                                        <!-- Quick Clear Button -->
                                        <button type="button" 
                                                x-show="pickup && pickup.length > 0" 
                                                @click="pickup = ''; pickupLat = null; pickupLng = null; pickupSuggestions = []; showPickupSuggestions = false; locationAccuracyText = ''; updateMapRoute();" 
                                                class="w-7 h-7 rounded-full text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 hover:bg-gray-200/70 dark:hover:bg-white/10 flex items-center justify-center text-xs transition-colors cursor-pointer"
                                                title="Clear pickup"
                                                aria-label="Clear pickup">
                                            ✕
                                        </button>

                                        <!-- Drop Pickup Pin on Map Button -->
                                        <button type="button"
                                                id="pin_pickup_on_map_btn"
                                                @click="activatePinMode('pickup')"
                                                title="Drop pickup pin on map"
                                                aria-label="Drop pickup pin on map"
                                                class="w-8 h-8 rounded-full flex items-center justify-center transition-colors cursor-pointer"
                                                :class="mapPinMode === 'pickup' ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 ring-1 ring-emerald-500/40' : 'text-gray-400 hover:text-emerald-500 hover:bg-emerald-50 dark:hover:bg-emerald-950/40'">
                                            <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path>
                                                <circle cx="12" cy="10" r="3"></circle>
                                            </svg>
                                        </button>

                                        <!-- Sleek GPS Crosshair Button -->
                                        <button type="button" 
                                                id="use_my_location_btn" 
                                                @click="useCurrentLocation()" 
                                                :disabled="isDetectingLocation"
                                                :title="isDetectingLocation ? 'Detecting high-accuracy GPS...' : 'Use current location'" 
                                                class="w-8 h-8 rounded-full text-gray-400 hover:text-emerald-500 hover:bg-emerald-50 dark:hover:bg-emerald-950/40 flex items-center justify-center transition-colors cursor-pointer disabled:opacity-50"
                                                :class="isDetectingLocation ? 'text-emerald-500' : ''">
                                            <template x-if="!isDetectingLocation">
                                                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                                    <circle cx="12" cy="12" r="7"></circle>
                                                    <line x1="12" y1="2" x2="12" y2="5"></line>
                                                    <line x1="12" y1="19" x2="12" y2="22"></line>
                                                    <line x1="2" y1="12" x2="5" y2="12"></line>
                                                    <line x1="19" y1="12" x2="22" y2="12"></line>
                                                </svg>
                                            </template>
                                            <svg x-show="isDetectingLocation" class="animate-spin h-4 w-4 text-emerald-500" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path>
                                            </svg>
                                        </button>
                                    </div>
                                </div>

                                <!-- Pickup Suggestions Dropdown Overlay -->
                                <div x-show="showPickupSuggestions && pickupSuggestions.length > 0" 
                                     @click.away="showPickupSuggestions = false"
                                     style="display: none;"
                                     class="absolute left-0 right-0 top-14 bg-white dark:bg-[#1a1a1a] border border-gray-200 dark:border-white/10 rounded-2xl shadow-2xl z-[99999] max-h-56 overflow-y-auto divide-y divide-gray-100 dark:divide-white/5">
                                    <template x-for="item in pickupSuggestions" :key="item.place_id || item.description">
                                        <button type="button" @mousedown.prevent="selectPickupSuggestion(item)" class="w-full text-left px-3.5 py-2.5 hover:bg-gray-50 dark:hover:bg-[#222] transition-colors flex items-center gap-2.5 cursor-pointer">
                                            <span class="w-2.5 h-2.5 rounded-full bg-emerald-500 shrink-0 ring-2 ring-emerald-500/20"></span>
                                            <div class="min-w-0 flex-1">
                                                <span class="font-bold block text-xs text-gray-900 dark:text-white truncate" x-text="item.main_text || item.description"></span>
                                                <span class="block text-[10px] text-gray-500 dark:text-gray-400 truncate" x-text="item.secondary_text || item.description"></span>
                                            </div>
                                        </button>
                                    </template>
                                </div>

                                <!-- Dynamic Intermediate Stops -->
                                <template x-for="(stop, index) in stops" :key="stop.id">
                                    <div class="relative" :style="stop.showSuggestions ? 'z-index: 99999;' : 'z-index: 10;'">
                                        <!-- Hairline Divider -->
                                        <div class="border-t border-gray-200/70 dark:border-white/5 ml-10 mr-2 my-0.5"></div>

                                        <div class="relative flex items-center min-h-[46px]">
                                            <!-- Stop Pin: Amber Circle -->
                                            <div class="w-8 h-8 flex items-center justify-center shrink-0 mr-2 bg-gray-50/90 dark:bg-[#181818] rounded-full z-10 select-none">
                                                <span class="w-2.5 h-2.5 rounded-full bg-amber-500 ring-4 ring-amber-500/20 shadow-xs flex items-center justify-center">
                                                    <span class="w-0.5 h-0.5 rounded-full bg-white"></span>
                                                </span>
                                            </div>

                                            <!-- Stop Input -->
                                            <div class="flex-1 min-w-0 pr-1">
                                                <input type="text" x-model="stop.location" 
                                                       @input.debounce.250ms="searchStopLocation(stop)"
                                                       @focus="if(stop.suggestions && stop.suggestions.length > 0) stop.showSuggestions = true"
                                                       @blur="setTimeout(() => { stop.showSuggestions = false; }, 250)"
                                                       :placeholder="'Stop ' + (index + 1) + ' location'"
                                                       class="w-full bg-transparent text-sm font-semibold text-gray-900 dark:text-white placeholder-gray-400 focus:outline-none truncate">
                                            </div>

                                            <!-- Remove Stop Button -->
                                            <button type="button" @click="removeStop(index)" class="w-7 h-7 rounded-full text-rose-500 hover:text-rose-700 hover:bg-rose-50 dark:hover:bg-rose-950/40 flex items-center justify-center text-xs transition-colors shrink-0 cursor-pointer" title="Remove stop">✕</button>
                                        </div>

                                        <!-- Stop Suggestions Dropdown -->
                                        <div x-show="stop.showSuggestions && stop.suggestions && stop.suggestions.length > 0" 
                                             @click.away="stop.showSuggestions = false"
                                             style="display: none;"
                                             class="absolute left-0 right-0 top-full mt-1 bg-white dark:bg-[#1a1a1a] border border-gray-200 dark:border-white/10 rounded-2xl shadow-2xl z-[99999] max-h-56 overflow-y-auto divide-y divide-gray-100 dark:divide-white/5">
                                            <template x-for="item in stop.suggestions" :key="item.place_id || item.description">
                                                <button type="button" @mousedown.prevent="selectStopSuggestion(stop, item)" class="w-full text-left px-3.5 py-2.5 hover:bg-gray-50 dark:hover:bg-[#222] transition-colors flex items-center gap-2.5 cursor-pointer">
                                                    <span class="w-2.5 h-2.5 rounded-full bg-amber-500 shrink-0 ring-2 ring-amber-500/20"></span>
                                                    <div class="min-w-0 flex-1">
                                                        <span class="font-bold block text-xs text-gray-900 dark:text-white truncate" x-text="item.main_text || item.description"></span>
                                                        <span class="block text-[10px] text-gray-500 dark:text-gray-400 truncate" x-text="item.secondary_text || item.description"></span>
                                                    </div>
                                                </button>
                                            </template>
                                        </div>
                                    </div>
                                </template>

                                <!-- Hairline Divider between Pickup/Stops and Destination -->
                                <div class="border-t border-gray-200/80 dark:border-white/10 ml-10 mr-2 my-0.5"></div>

                                <!-- 2. DROPOFF LOCATION (WHERE TO?) ROW -->
                                <div class="relative flex items-center min-h-[46px] z-10">
                                    <!-- Left Pin: Solid Destination Square -->
                                    <div class="w-8 h-8 flex items-center justify-center shrink-0 mr-2 bg-gray-50/90 dark:bg-[#181818] rounded-full z-10 select-none">
                                        <span class="w-3.5 h-3.5 rounded-[3px] bg-gray-900 dark:bg-white ring-4 ring-gray-900/15 dark:ring-white/20 shadow-xs flex items-center justify-center">
                                            <span class="w-1 h-1 rounded-xs bg-white dark:bg-black"></span>
                                        </span>
                                    </div>

                                    <!-- Dropoff Input Field -->
                                    <div class="flex-1 min-w-0 pr-1">
                                        <input type="text" id="dropoff_location" name="dropoff_location" x-model="dropoff" required
                                               @input.debounce.250ms="onDropoffInput()"
                                               @focus="mapPinMode = 'dropoff'; if(dropoffSuggestions.length > 0) showDropoffSuggestions = true"
                                               @keydown.enter.prevent="autoSelectOrGeocodeDropoff()"
                                               @blur="setTimeout(() => { showDropoffSuggestions = false; }, 250)"
                                               placeholder="Where to? (Enter destination)" 
                                               aria-label="Destination location"
                                               class="w-full bg-transparent text-sm font-semibold text-gray-900 dark:text-white placeholder-gray-400 focus:outline-none truncate">
                                    </div>

                                    <!-- Action Buttons: Clear & Drop Destination Pin on Map -->
                                    <div class="flex items-center gap-1 shrink-0">
                                        <!-- Clear Dropoff Button -->
                                        <button type="button" 
                                                x-show="dropoff && dropoff.length > 0" 
                                                @click="dropoff = ''; dropoffLat = null; dropoffLng = null; dropoffSuggestions = []; showDropoffSuggestions = false; dropoffAccuracyText = ''; updateMapRoute();" 
                                                class="w-7 h-7 rounded-full text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 hover:bg-gray-200/70 dark:hover:bg-white/10 flex items-center justify-center text-xs transition-colors cursor-pointer"
                                                title="Clear destination"
                                                aria-label="Clear destination">
                                            ✕
                                        </button>

                                        <!-- Drop Destination Pin on Map Button -->
                                        <button type="button"
                                                id="pin_dropoff_on_map_btn"
                                                @click="activatePinMode('dropoff')"
                                                title="Drop destination pin on map"
                                                aria-label="Drop destination pin on map"
                                                class="w-8 h-8 rounded-full flex items-center justify-center transition-colors cursor-pointer"
                                                :class="mapPinMode === 'dropoff' ? 'bg-rose-500/15 text-rose-600 dark:text-rose-400 ring-1 ring-rose-500/40' : 'text-gray-400 hover:text-rose-500 hover:bg-rose-50 dark:hover:bg-rose-950/40'">
                                            <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path>
                                                <circle cx="12" cy="10" r="3"></circle>
                                            </svg>
                                        </button>
                                    </div>
                                </div>

                                <!-- Dropoff Suggestions Dropdown Overlay -->
                                <div x-show="showDropoffSuggestions && dropoffSuggestions.length > 0" 
                                     @click.away="showDropoffSuggestions = false"
                                     style="display: none;"
                                     class="absolute left-0 right-0 top-full mt-1 bg-white dark:bg-[#1a1a1a] border border-gray-200 dark:border-white/10 rounded-2xl shadow-2xl z-[99999] max-h-56 overflow-y-auto divide-y divide-gray-100 dark:divide-white/5">
                                    <template x-for="item in dropoffSuggestions" :key="item.place_id || item.description">
                                        <button type="button" @mousedown.prevent="selectDropoffSuggestion(item)" class="w-full text-left px-3.5 py-2.5 hover:bg-gray-50 dark:hover:bg-[#222] transition-colors flex items-center gap-2.5 cursor-pointer">
                                            <span class="w-2.5 h-2.5 rounded-[2px] bg-gray-900 dark:bg-white shrink-0 ring-2 ring-gray-900/10 dark:ring-white/20"></span>
                                            <div class="min-w-0 flex-1">
                                                <span class="font-bold block text-xs text-gray-900 dark:text-white truncate" x-text="item.main_text || item.description"></span>
                                                <span class="block text-[10px] text-gray-500 dark:text-gray-400 truncate" x-text="item.secondary_text || item.description"></span>
                                            </div>
                                        </button>
                                    </template>
                                </div>
                            </div>

                            <!-- Real-Time Accuracy / Map Drag Hint Badge -->
                            <div x-show="locationAccuracyText || dropoffAccuracyText" x-cloak class="flex items-center justify-between text-[11px] font-bold px-1.5 pt-0.5 gap-2">
                                <div class="flex items-center gap-1.5 min-w-0"
                                     :class="mapPinMode === 'dropoff' && dropoffAccuracyText ? 'text-rose-600 dark:text-rose-400' : 'text-emerald-600 dark:text-emerald-400'">
                                    <span class="w-2 h-2 rounded-full animate-pulse shrink-0"
                                          :class="mapPinMode === 'dropoff' && dropoffAccuracyText ? 'bg-rose-500' : 'bg-emerald-500'"></span>
                                    <span class="truncate" x-text="(mapPinMode === 'dropoff' && dropoffAccuracyText) ? dropoffAccuracyText : (locationAccuracyText || dropoffAccuracyText)"></span>
                                </div>
                                <span class="text-gray-400 dark:text-gray-500 font-medium text-[10px] shrink-0">Click map or drag pins</span>
                            </div>
                        </div>

                        <!-- Quick Destination & Route Actions -->
                        <div class="flex items-center justify-between gap-2 pt-0.5">
                            <!-- Add Stop Pill Button -->
                            <button type="button" @click="addStop()" class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-gray-100 hover:bg-gray-200 dark:bg-white/5 dark:hover:bg-white/10 rounded-full text-xs font-bold text-gray-800 dark:text-gray-200 transition-all select-none cursor-pointer">
                                <span class="text-sm font-bold leading-none">+</span>
                                <span>Add stop</span>
                            </button>

                            <!-- Saved Location Chips: Home & Office -->
                            <div class="flex items-center gap-1.5">
                                <!-- Home Chip -->
                                <div class="inline-flex items-center bg-gray-100 dark:bg-white/5 rounded-full p-0.5 border transition-all"
                                     :class="savedLocations.home ? 'border-emerald-500/40 bg-emerald-50/50 dark:bg-emerald-950/30' : 'border-transparent'">
                                    <button type="button" 
                                            @click="useSavedLocation('home')" 
                                            class="inline-flex items-center gap-1.5 px-2.5 py-1 text-[11px] font-bold transition-colors cursor-pointer"
                                            :class="savedLocations.home ? 'text-emerald-700 dark:text-emerald-300' : 'text-gray-700 dark:text-gray-300 hover:text-black dark:hover:text-white'">
                                        <span>🏠</span>
                                        <span x-text="savedLocations.home ? 'Home' : '+ Home'">+ Home</span>
                                    </button>
                                    <button type="button" 
                                            @click="openSavedLocationModal('home')" 
                                            class="w-5 h-5 rounded-full text-gray-400 hover:text-amber-500 hover:bg-white dark:hover:bg-white/10 flex items-center justify-center text-[10px] transition-colors cursor-pointer mr-0.5" 
                                            title="Edit Home Address">
                                        ✏️
                                    </button>
                                </div>

                                <!-- Office Chip -->
                                <div class="inline-flex items-center bg-gray-100 dark:bg-white/5 rounded-full p-0.5 border transition-all"
                                     :class="savedLocations.office ? 'border-emerald-500/40 bg-emerald-50/50 dark:bg-emerald-950/30' : 'border-transparent'">
                                    <button type="button" 
                                            @click="useSavedLocation('office')" 
                                            class="inline-flex items-center gap-1.5 px-2.5 py-1 text-[11px] font-bold transition-colors cursor-pointer"
                                            :class="savedLocations.office ? 'text-emerald-700 dark:text-emerald-300' : 'text-gray-700 dark:text-gray-300 hover:text-black dark:hover:text-white'">
                                        <span>🏢</span>
                                        <span x-text="savedLocations.office ? 'Office' : '+ Office'">Office</span>
                                    </button>
                                    <button type="button" 
                                            @click="openSavedLocationModal('office')" 
                                            class="w-5 h-5 rounded-full text-gray-400 hover:text-amber-500 hover:bg-white dark:hover:bg-white/10 flex items-center justify-center text-[10px] transition-colors cursor-pointer mr-0.5" 
                                            title="Edit Office Address">
                                        ✏️
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Mandatory Phone Number for Driver Coordination -->
                        <div class="relative bg-gray-50/90 dark:bg-[#181818] border border-gray-200 dark:border-white/10 rounded-2xl px-3.5 py-2.5 flex items-center gap-3 transition-all focus-within:border-gray-400 dark:focus-within:border-white/30 focus-within:bg-white dark:focus-within:bg-[#161616]"
                             :class="{ 'border-rose-500/60 ring-2 ring-rose-500/20': phoneError }">
                            <div class="w-8 h-8 rounded-full bg-gray-100 dark:bg-white/10 flex items-center justify-center text-sm shrink-0 select-none">
                                📞
                            </div>
                            <div class="flex-1 min-w-0">
                                <div class="text-[10px] font-black uppercase tracking-wider text-gray-400 dark:text-gray-500">Contact Number (Required) *</div>
                                <input type="tel" 
                                       inputmode="tel"
                                       maxlength="15"
                                       name="phone_number" 
                                       x-model="phone" 
                                       @input="phone = phone.replace(/\D/g, ''); phoneError = '';"
                                       @keypress="if (!/[0-9]/.test($event.key) && $event.key.length === 1 && !$event.ctrlKey && !$event.metaKey) $event.preventDefault();"
                                       @paste="setTimeout(() => { phone = phone.replace(/\D/g, ''); phoneError = ''; }, 0)"
                                       required 
                                       placeholder="Enter mobile phone number (7 to 15 digits only)..." 
                                       class="w-full bg-transparent text-xs sm:text-sm font-bold text-gray-900 dark:text-white placeholder-gray-400 focus:outline-none">
                            </div>
                        </div>
                        <p x-show="phoneError" x-cloak class="text-xs text-rose-500 font-bold px-1.5 mt-1" x-text="phoneError"></p>

                        <!-- Primary CTA: Search Rides -->
                        <button type="button" 
                                @click="goToChooseRide()" 
                                :disabled="!pickup.trim() || !dropoff.trim()" 
                                class="w-full py-4 rounded-2xl font-black text-sm tracking-wide shadow-xl transition-all flex items-center justify-center gap-2 select-none active:scale-[0.99]"
                                :class="pickup.trim() && dropoff.trim() 
                                        ? 'bg-black hover:bg-gray-900 dark:bg-white dark:hover:bg-gray-100 text-white dark:text-black cursor-pointer shadow-black/10 dark:shadow-white/10' 
                                        : 'bg-gray-100 dark:bg-[#1c1c1c] text-gray-400 dark:text-gray-600 border border-gray-200/60 dark:border-white/5 cursor-not-allowed'">
                            <span>Search Rides</span>
                            <span class="text-base leading-none">→</span>
                        </button>
                    </div>

                    <!-- STEP 2: CHOOSE A RIDE (bookingStep === 'choose_ride') -->
                    <div x-show="bookingStep === 'choose_ride'" style="display: none;" class="w-full bg-white dark:bg-[#111] p-6 shadow-[0_8px_30px_rgb(0,0,0,0.08)] dark:shadow-[0_8px_30px_rgb(0,0,0,0.3)] rounded-[24px] border border-gray-100 dark:border-white/10 space-y-5">
                        
                        <!-- Header with Back Button -->
                        <div class="flex items-center justify-between">
                            <button type="button" @click="bookingStep = 'find_trip'; updateMapRoute({ locked: false, preserveZoom: true });" class="px-3 py-1.5 bg-gray-100 dark:bg-white/10 hover:bg-gray-200 rounded-full text-xs font-extrabold text-gray-800 dark:text-gray-200 flex items-center gap-1 transition-all cursor-pointer">
                                ← Back
                            </button>
                            <h2 class="text-base font-black text-gray-900 dark:text-white">Choose a ride</h2>
                            <div class="flex items-center gap-2">
                                <span class="text-xs font-bold text-gray-400">Step 2 of 3</span>
                                <span class="text-xs font-bold text-emerald-600 dark:text-emerald-400 bg-emerald-50 dark:bg-emerald-950/40 px-2.5 py-1 rounded-full">✓ Route Ready</span>
                            </div>
                        </div>

                        <!-- Route & Itemized Fare Breakdown -->
                        <div class="bg-gray-50 dark:bg-[#1a1a1a] p-4 rounded-2xl border border-gray-200 dark:border-white/10 space-y-2 text-xs">
                            <div class="flex justify-between text-gray-500 dark:text-gray-400">
                                <span>Estimated Distance</span>
                                <span class="font-bold text-gray-900 dark:text-white" x-text="estimatedDistanceKm.toFixed(1) + ' km (' + estimatedDurationMin + ' mins)'"></span>
                            </div>
                            <div class="flex justify-between text-gray-500 dark:text-gray-400">
                                <span>Base & Distance Fare</span>
                                <span class="font-bold text-gray-900 dark:text-white" x-text="currencySymbol + Math.round(fareBreakdown.base_fare + fareBreakdown.distance_fare)"></span>
                            </div>
                            <div class="flex justify-between font-extrabold text-sm text-gray-900 dark:text-white pt-1 border-t border-gray-200 dark:border-white/10">
                                <span>Total Estimated Fare</span>
                                <span x-text="currencySymbol + Math.round(fareBreakdown.grand_total)"></span>
                            </div>
                        </div>

                        <!-- Vehicle Categories -->
                        <div class="space-y-3 max-h-[380px] overflow-y-auto pr-1">
                            <template x-for="cat in categories" :key="cat.id">
                                <div @click="selectCategory(cat)" 
                                     :class="vehicle_type === cat.name ? 'border-black dark:border-white ring-2 ring-black dark:ring-white bg-gray-50 dark:bg-[#222]' : 'border-gray-200 dark:border-white/10 hover:bg-gray-50 dark:hover:bg-[#222]'"
                                     class="flex items-center justify-between p-4 rounded-2xl border-[1.5px] cursor-pointer transition-all bg-white dark:bg-[#1a1a1a] shadow-sm">
                                    <div class="flex items-center gap-3.5">
                                        <div class="text-3xl shrink-0" x-text="cat.icon"></div>
                                        <div>
                                            <div class="flex items-center gap-2 mb-0.5">
                                                <h4 class="font-black text-gray-900 dark:text-white text-sm" x-text="cat.name"></h4>
                                                <span class="text-[10px] font-extrabold px-2 py-0.5 rounded-full bg-gray-100 dark:bg-white/10 text-gray-700 dark:text-gray-300" x-text="cat.capacity"></span>
                                            </div>
                                            <p class="text-xs text-gray-500 dark:text-gray-400 font-medium">
                                                Arrives in <span class="text-emerald-600 dark:text-emerald-400 font-extrabold" x-text="cat.eta_minutes + ' mins'"></span>
                                            </p>
                                        </div>
                                    </div>
                                    <div class="text-right shrink-0 ml-2">
                                        <div class="font-black text-lg text-gray-900 dark:text-white" x-text="cat.fare_formatted"></div>
                                    </div>
                                </div>
                            </template>
                        </div>

                        <!-- Payment Method Selector Pill -->
                        <div class="pt-2 border-t border-gray-100 dark:border-white/10 flex items-center justify-between">
                            <button type="button" @click="paymentModal = true; paymentStep = 'select';" class="w-full flex items-center justify-between p-3.5 bg-gray-50 dark:bg-[#1a1a1a] hover:bg-gray-100 dark:hover:bg-[#222] rounded-2xl border border-gray-200 dark:border-white/10 transition-all cursor-pointer">
                                <div class="flex items-center gap-3">
                                    <template x-if="paymentMethod === 'cash'">
                                        <div class="w-8 h-8 rounded-xl bg-emerald-100 dark:bg-emerald-950/60 border border-emerald-300/40 flex items-center justify-center text-lg shrink-0">
                                            💵
                                        </div>
                                    </template>
                                    <template x-if="paymentMethod === 'momo'">
                                        <img src="/images/momo-icon.svg" alt="MoMo Pay" class="w-8 h-8 rounded-xl object-contain shrink-0">
                                    </template>
                                    <template x-if="paymentMethod === 'authorizenet'">
                                        <div class="w-8 h-8 rounded-xl bg-[#002D62] p-1 border border-[#002D62]/40 flex items-center justify-center shrink-0 shadow-2xs">
                                            <img src="/images/payment-icons/authorizenet.svg" alt="Authorize.Net" class="w-full h-full object-contain">
                                        </div>
                                    </template>
                                    <template x-if="paymentMethod !== 'momo' && paymentMethod !== 'cash' && paymentMethod !== 'authorizenet'">
                                        <img src="/images/stripe-icon.svg" alt="Stripe" class="w-8 h-8 rounded-xl object-contain shrink-0">
                                    </template>
                                    <div class="text-left">
                                        <div class="text-xs font-black text-gray-900 dark:text-white" 
                                             x-text="paymentMethod === 'cash' ? 'Cash Direct Pay' : (paymentMethod === 'momo' ? ('MoMo Pay (' + momoNetwork + ')') : (paymentMethod === 'authorizenet' ? 'Authorize.Net Card Pay' : (selectedCard ? (selectedCard.brand_name + ' •••• ' + selectedCard.card_last4) : 'Stripe (Cards & Apple Pay)')))"></div>
                                        <div class="text-[10px] font-bold text-gray-500 dark:text-gray-400" 
                                             x-text="paymentMethod === 'cash' ? 'Pay driver directly on drop-off (No hold)' : (paymentMethod === 'momo' ? ('Prompt to ' + (momoPhone || phone || 'mobile')) : (paymentMethod === 'authorizenet' ? 'Pre-authorization hold secured by Authorize.Net' : 'Pre-authorization hold secured by Stripe'))"></div>
                                    </div>
                                </div>
                                <span class="text-gray-400 font-bold text-xs">></span>
                            </button>
                        </div>

                        <!-- Primary CTA: Continue to Confirm -->
                        <button type="button" @click="bookingStep = 'confirm_ride'" class="w-full py-4 bg-black dark:bg-white text-white dark:text-black font-black text-base rounded-2xl shadow-xl hover:opacity-90 transition-all active:scale-[0.99]">
                            Continue to Confirm →
                        </button>
                    </div>

                    <!-- STEP 3: CONFIRM RIDE (bookingStep === 'confirm_ride') -->
                    <div x-show="bookingStep === 'confirm_ride'" style="display: none;" class="w-full bg-white dark:bg-[#111] p-6 shadow-[0_8px_30px_rgb(0,0,0,0.08)] dark:shadow-[0_8px_30px_rgb(0,0,0,0.3)] rounded-[24px] border border-gray-100 dark:border-white/10 space-y-5">
                        
                        <div class="flex items-center justify-between">
                            <button type="button" @click="bookingStep = 'choose_ride'" class="px-3 py-1.5 bg-gray-100 dark:bg-white/10 hover:bg-gray-200 rounded-full text-xs font-extrabold text-gray-800 dark:text-gray-200 flex items-center gap-1 transition-all">
                                ← Back
                            </button>
                            <h2 class="text-base font-black text-gray-900 dark:text-white">Confirm your ride</h2>
                            <span class="text-xs font-bold text-gray-400">Step 3 of 3</span>
                        </div>

                        <!-- Summary Details -->
                        <div class="bg-gray-50 dark:bg-[#1a1a1a] p-5 rounded-2xl border border-gray-200 dark:border-white/10 space-y-4 relative">
                            <!-- Vertical connector line between pickup and dropoff in summary -->
                            <div class="absolute left-[29px] top-8 bottom-16 w-0.5 border-l-2 border-dashed border-gray-300 dark:border-white/20 pointer-events-none"></div>

                            <!-- Pickup -->
                            <div class="relative flex items-start gap-3 z-10">
                                <div class="w-5 h-5 flex items-center justify-center shrink-0 mt-0.5 bg-gray-50 dark:bg-[#1a1a1a]">
                                    <span class="w-3 h-3 rounded-full bg-emerald-500 ring-4 ring-emerald-500/20 shadow-xs flex items-center justify-center">
                                        <span class="w-1 h-1 rounded-full bg-white"></span>
                                    </span>
                                </div>
                                <div class="min-w-0 flex-1">
                                    <span class="text-[10px] font-black uppercase text-gray-400 tracking-wider">Pickup</span>
                                    <p class="text-xs font-black text-gray-900 dark:text-white" x-text="pickup"></p>
                                </div>
                            </div>
                            
                            <!-- Destination -->
                            <div class="relative flex items-start gap-3 z-10">
                                <div class="w-5 h-5 flex items-center justify-center shrink-0 mt-0.5 bg-gray-50 dark:bg-[#1a1a1a]">
                                    <span class="w-3 h-3 rounded-xs bg-gray-900 dark:bg-white ring-4 ring-gray-900/15 dark:ring-white/20 shadow-xs flex items-center justify-center">
                                        <span class="w-1 h-1 rounded-xs bg-white dark:bg-black"></span>
                                    </span>
                                </div>
                                <div class="min-w-0 flex-1">
                                    <span class="text-[10px] font-black uppercase text-gray-400 tracking-wider">Destination</span>
                                    <p class="text-xs font-black text-gray-900 dark:text-white" x-text="dropoff"></p>
                                </div>
                            </div>

                            <!-- Selected Vehicle & Fare -->
                            <div class="flex items-center justify-between pt-3 border-t border-gray-200 dark:border-white/10">
                                <div>
                                    <span class="text-[10px] font-black uppercase text-gray-400 tracking-wider">Vehicle</span>
                                    <p class="text-xs font-black text-gray-900 dark:text-white" x-text="vehicle_type"></p>
                                </div>
                                <div class="text-right">
                                    <span class="text-[10px] font-black uppercase text-gray-400 tracking-wider">Total Fare</span>
                                    <p class="text-base font-black text-emerald-600 dark:text-emerald-400" x-text="getFormattedFare()"></p>
                                </div>
                            </div>
                        </div>

                        <!-- Backup Chauffeur (Proximity Chauffeur Backup) Option -->
                        <div class="p-3.5 rounded-2xl bg-gray-50 dark:bg-[#1a1a1a] border border-gray-200 dark:border-white/10 flex items-center justify-between gap-3">
                            <div class="flex items-start gap-3">
                                <div class="w-8 h-8 rounded-xl bg-amber-500/15 text-amber-600 dark:text-amber-400 flex items-center justify-center text-sm font-bold shrink-0 mt-0.5">
                                    🛡️
                                </div>
                                <div>
                                    <div class="text-xs font-black text-gray-900 dark:text-white flex items-center gap-1.5">
                                        <span>Backup Chauffeur</span>
                                        <span class="text-[9px] font-extrabold uppercase px-1.5 py-0.5 rounded bg-amber-100 dark:bg-amber-950/60 text-amber-800 dark:text-amber-300">Recommended</span>
                                    </div>
                                    <p class="text-[11px] text-gray-500 dark:text-gray-400 font-medium leading-tight mt-0.5">
                                        If your assigned chauffeur is unavailable, we'll automatically find another nearby chauffeur.
                                    </p>
                                </div>
                            </div>
                            <label class="relative inline-flex items-center cursor-pointer shrink-0">
                                <input type="checkbox" x-model="backup_chauffeur_enabled" class="sr-only peer">
                                <div class="w-11 h-6 bg-gray-200 dark:bg-neutral-700 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-amber-500"></div>
                            </label>
                        </div>

                        <!-- Guest Ongoing Ride Live Tracking Reassurance -->
                        <div class="p-3.5 rounded-2xl bg-amber-500/10 dark:bg-amber-500/5 border border-amber-500/20 text-left space-y-1">
                            <div class="flex items-center gap-1.5">
                                <span class="text-sm">🛰️</span>
                                <span class="text-xs font-black text-amber-800 dark:text-amber-300">Guest Ongoing Ride Tracking</span>
                            </div>
                            <p class="text-[11px] text-gray-600 dark:text-gray-300 leading-relaxed font-medium">
                                No account or login required. As soon as you confirm, you will be provided a direct ongoing ride tracking link to follow your driver live on GPS and share with friends.
                            </p>
                        </div>

                        <!-- Final CTA Button: Confirm Ride -->
                        <button type="submit" :disabled="isAuthorizingPayment" class="w-full py-4 bg-emerald-600 hover:bg-emerald-700 disabled:opacity-60 text-white font-black text-lg rounded-2xl shadow-xl transition-all active:scale-[0.99] flex items-center justify-center gap-2 cursor-pointer">
                            <span x-show="!isAuthorizingPayment">Confirm & Authorize Ride →</span>
                            <span x-show="isAuthorizingPayment" class="flex items-center gap-2">
                                <svg class="animate-spin h-5 w-5 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path>
                                </svg>
                                <span>Authorizing Payment Hold...</span>
                            </span>
                        </button>
                    </div>

                    <!-- STEP 4: FINDING DRIVER (bookingStep === 'finding_driver') -->
                    <div x-show="bookingStep === 'finding_driver'" style="display: none;" class="w-full bg-white dark:bg-[#111] p-6 shadow-[0_8px_30px_rgb(0,0,0,0.08)] dark:shadow-[0_8px_30px_rgb(0,0,0,0.3)] rounded-[24px] border border-gray-100 dark:border-white/10 space-y-6 text-center">
                        
                        <div class="relative w-24 h-24 mx-auto flex items-center justify-center">
                            <div class="absolute inset-0 rounded-full bg-indigo-500/20 animate-pulse-radar"></div>
                            <div class="w-16 h-16 rounded-full bg-black dark:bg-white text-white dark:text-black font-black text-2xl flex items-center justify-center shadow-xl">
                                🚗
                            </div>
                        </div>

                        <div>
                            <h2 class="text-xl font-black text-gray-900 dark:text-white">Finding your driver...</h2>
                            <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">Connecting with top-rated nearby drivers</p>
                        </div>

                        <!-- LIVE DRIVER REQUEST COUNTDOWN TIMER -->
                        <div class="max-w-md mx-auto bg-gradient-to-br from-amber-500/10 via-orange-500/5 to-transparent rounded-2xl p-5 border-2 border-amber-400/80 dark:border-amber-500/40 shadow-sm space-y-3 text-center">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-black uppercase tracking-wider text-amber-700 dark:text-amber-400 flex items-center gap-1.5">
                                    <span class="relative flex h-2.5 w-2.5">
                                        <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-amber-400 opacity-75"></span>
                                        <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-amber-500"></span>
                                    </span>
                                    Driver Waiting Time
                                </span>
                                <span class="text-[10px] font-extrabold px-2 py-0.5 rounded-full bg-amber-100 dark:bg-amber-950/60 text-amber-800 dark:text-amber-300"
                                      x-text="waitingMinutes + ' Min Timeout'">
                                    5 Min Timeout
                                </span>
                            </div>

                            <div class="flex items-baseline justify-center gap-2 py-1">
                                <span class="text-4xl md:text-5xl font-black font-mono tracking-wider text-gray-900 dark:text-white"
                                      x-text="countdownFormatted">05:00</span>
                                <span class="text-xs font-bold text-gray-400 uppercase">remaining</span>
                            </div>

                            <!-- Progress Bar -->
                            <div class="w-full bg-gray-200 dark:bg-white/10 h-2.5 rounded-full overflow-hidden">
                                <div class="bg-gradient-to-r from-amber-500 to-orange-500 h-full rounded-full transition-all duration-1000 ease-linear"
                                     :style="'width: ' + Math.min(100, Math.max(0, (remainingSeconds / (waitingMinutes * 60)) * 100)) + '%'"></div>
                            </div>

                            <p class="text-[11px] text-gray-500 dark:text-gray-400 leading-snug">
                                Broadcasting to nearby chauffeurs. If no driver accepts within <strong class="text-amber-600 dark:text-amber-400" x-text="waitingMinutes + ' minutes'">5 minutes</strong>, this request will automatically cancel.
                            </p>
                        </div>

                        <!-- Guest Ongoing Ride Tracking Card with Message & Direct Link -->
                        <template x-if="currentRideId">
                            <div class="p-4 sm:p-5 rounded-2xl bg-gradient-to-br from-emerald-500/10 via-amber-500/5 to-slate-900/5 dark:to-slate-950/40 border border-emerald-500/30 dark:border-emerald-500/20 text-left space-y-3.5 shadow-sm">
                                <div class="flex items-center justify-between gap-2">
                                    <div class="flex items-center gap-2">
                                        <span class="relative flex h-3 w-3">
                                            <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                                            <span class="relative inline-flex rounded-full h-3 w-3 bg-emerald-500"></span>
                                        </span>
                                        <span class="text-xs font-black uppercase tracking-wider text-emerald-800 dark:text-emerald-300">
                                            Guest Ongoing Ride Tracking
                                        </span>
                                    </div>
                                    <span class="text-[10px] font-extrabold px-2 py-0.5 rounded-full bg-emerald-100 dark:bg-emerald-950/60 text-emerald-800 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-800/40" x-text="'Ride #' + currentRideId"></span>
                                </div>

                                <div class="p-3 bg-white/75 dark:bg-black/40 rounded-xl border border-emerald-500/20">
                                    <p class="text-xs text-gray-700 dark:text-gray-200 leading-relaxed font-medium">
                                        📢 <strong>Live Guest Tracking:</strong> Your ride request has been dispatched! You can track your driver's real-time GPS location, route, and ETA live without logging in. Keep this page open or copy your personal tracking link below:
                                    </p>
                                </div>

                                <!-- Live Link Box + 1-Click Copy -->
                                <div class="space-y-1.5">
                                    <label class="block text-[10px] font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">Your Personal Live Tracking Link</label>
                                    <div class="flex items-center gap-2">
                                        <div class="flex-1 min-w-0">
                                            <input type="text" readonly :value="trackingUrl" 
                                                   @click="$event.target.select()"
                                                   class="w-full px-3 py-2.5 text-xs font-mono font-bold bg-white dark:bg-[#1a1a1a] border border-gray-200 dark:border-white/10 rounded-xl text-gray-900 dark:text-white select-all truncate shadow-inner focus:outline-none focus:ring-1 focus:ring-emerald-500">
                                        </div>
                                        <button type="button" @click="copyTrackingLink()" 
                                                class="px-3.5 py-2.5 rounded-xl text-xs font-black shrink-0 transition-all flex items-center gap-1.5 shadow-sm cursor-pointer"
                                                :class="copiedTrackingLink ? 'bg-emerald-600 text-white ring-2 ring-emerald-400' : 'bg-gray-900 dark:bg-white hover:bg-gray-800 dark:hover:bg-gray-100 text-white dark:text-gray-900'">
                                            <span x-text="copiedTrackingLink ? '✓ Copied!' : '📋 Copy Link'"></span>
                                        </button>
                                    </div>
                                </div>

                                <!-- Direct Action Buttons -->
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 pt-1">
                                    <a :href="'/ride/track/' + currentRideId" target="_blank"
                                       class="w-full py-2.5 px-3 bg-amber-400 hover:bg-amber-500 text-slate-950 font-black text-xs rounded-xl shadow-md transition-all text-center flex items-center justify-center gap-1.5 hover:scale-[1.01] active:scale-[0.99]">
                                        <span>📍</span>
                                        <span>Open Dedicated GPS Tracker ↗</span>
                                    </a>
                                    <button type="button" @click="shareTripWhatsapp()"
                                            class="w-full py-2.5 px-3 bg-emerald-500/15 hover:bg-emerald-500/25 border border-emerald-500/30 text-emerald-800 dark:text-emerald-300 font-black text-xs rounded-xl transition-all flex items-center justify-center gap-1.5 cursor-pointer">
                                        <span>💬</span>
                                        <span>Share on WhatsApp</span>
                                    </button>
                                </div>
                            </div>
                        </template>

                        <button type="button" @click="cancelRide()" class="w-full py-3.5 bg-gray-100 dark:bg-[#222] hover:bg-gray-200 text-rose-600 font-extrabold text-sm rounded-2xl transition-all">
                            Cancel Request
                        </button>
                    </div>

                    <!-- STEP 4B: REQUEST EXPIRED / CANCELLED (bookingStep === 'cancelled') -->
                    <div x-show="['cancelled', 'expired'].includes(bookingStep)" style="display: none;" class="w-full bg-white dark:bg-[#111] p-6 shadow-[0_8px_30px_rgb(0,0,0,0.08)] dark:shadow-[0_8px_30px_rgb(0,0,0,0.3)] rounded-[24px] border border-rose-200 dark:border-rose-900/40 space-y-6 text-center">
                        <div class="w-16 h-16 rounded-full bg-rose-100 dark:bg-rose-950/60 text-rose-600 dark:text-rose-400 font-black text-2xl flex items-center justify-center mx-auto shadow-inner">
                            ⏱️
                        </div>

                        <div class="space-y-1">
                            <span class="px-3 py-1 rounded-full bg-rose-100 dark:bg-rose-950/60 text-rose-700 dark:text-rose-300 font-extrabold text-[11px] uppercase tracking-wider">
                                Request Waiting Time Expired
                            </span>
                            <h2 class="text-xl font-black text-gray-900 dark:text-white pt-2">No Driver Available in Time</h2>
                            <p class="text-xs text-rose-700 dark:text-rose-300 font-medium max-w-sm mx-auto"
                               x-text="cancelReason || 'No nearby driver accepted your ride within the 5-minute waiting window. Request has been cancelled.'"></p>
                        </div>

                        <div class="p-4 bg-gray-50 dark:bg-white/5 rounded-2xl border border-gray-100 dark:border-white/5 text-xs text-left space-y-1.5 max-w-sm mx-auto">
                            <div class="flex justify-between font-bold">
                                <span class="text-gray-400">Payment Status:</span>
                                <span class="text-emerald-600 dark:text-emerald-400">✓ Voided / Not Charged</span>
                            </div>
                            <div class="flex justify-between font-bold">
                                <span class="text-gray-400">Waiting Time:</span>
                                <span class="text-gray-700 dark:text-gray-300" x-text="waitingMinutes + ' minutes'">5 minutes</span>
                            </div>
                        </div>

                        <button type="button" @click="resetBookingForm()"
                                class="w-full py-3.5 bg-brand-500 hover:bg-brand-600 text-slate-950 font-black text-sm rounded-2xl transition-all shadow-md">
                            🔄 Book Again (Start New Request)
                        </button>
                    </div>

                    <!-- STEP 5-8: DRIVER MATCHED & TRIP PROGRESS -->
                    <div x-show="['driver_assigned', 'en_route', 'arrived', 'in_progress'].includes(bookingStep)" style="display: none;" class="w-full bg-white dark:bg-[#111] p-6 shadow-[0_8px_30px_rgb(0,0,0,0.08)] dark:shadow-[0_8px_30px_rgb(0,0,0,0.3)] rounded-[24px] border border-gray-100 dark:border-white/10 space-y-5">
                        
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-black text-emerald-600 dark:text-emerald-400 bg-emerald-50 dark:bg-emerald-950/40 px-3 py-1 rounded-full flex items-center gap-1.5">
                                <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                                <span>Driver Matched & Connected</span>
                            </span>
                            <span class="text-xs font-bold text-gray-400" x-text="driverPlate || 'ABC-1234'"></span>
                        </div>

                        <!-- Real-time Live Driver Moving ETA Card (Stage 1: Driving to Pickup | Stage 2: Driving to Destination) -->
                        <div class="rounded-2xl p-4.5 border transition-all duration-300 shadow-sm"
                             :class="{
                                 'bg-gradient-to-br from-emerald-500/15 via-emerald-500/5 to-transparent border-emerald-500/40 text-emerald-950 dark:text-emerald-100': isMovingToPickup,
                                 'bg-gradient-to-br from-amber-500/20 via-amber-500/5 to-transparent border-amber-500/40 text-amber-950 dark:text-amber-100': isTripInProgress,
                                 'bg-gradient-to-br from-blue-500/15 via-blue-500/5 to-transparent border-blue-500/40 text-blue-950 dark:text-blue-100': rideLifecycleStatus === 'arrived',
                                 'bg-gray-50 dark:bg-[#1a1a1a] border-gray-200 dark:border-white/10': !isMovingToPickup && !isTripInProgress && rideLifecycleStatus !== 'arrived'
                             }">
                            <div class="flex items-center justify-between gap-2 mb-2">
                                <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-black uppercase tracking-wider"
                                      :class="{
                                          'bg-emerald-500/20 text-emerald-800 dark:text-emerald-300 border border-emerald-500/30': isMovingToPickup,
                                          'bg-amber-500/20 text-amber-800 dark:text-amber-300 border border-amber-500/30': isTripInProgress,
                                          'bg-blue-500/20 text-blue-800 dark:text-blue-300 border border-blue-500/30': rideLifecycleStatus === 'arrived',
                                          'bg-gray-200 dark:bg-white/10 text-gray-700 dark:text-gray-300': !isMovingToPickup && !isTripInProgress && rideLifecycleStatus !== 'arrived'
                                      }">
                                    <span class="w-2 h-2 rounded-full animate-ping"
                                          :class="isTripInProgress ? 'bg-amber-500' : (rideLifecycleStatus === 'arrived' ? 'bg-blue-500' : 'bg-emerald-500')"></span>
                                    <span x-text="isTripInProgress ? '⚡ Trip in Progress' : (rideLifecycleStatus === 'arrived' ? '📍 Driver Arrived' : '🚗 Driving to Pickup')"></span>
                                </span>
                                <span class="text-xs font-mono font-black"
                                      :class="isTripInProgress ? 'text-amber-600 dark:text-amber-400' : (rideLifecycleStatus === 'arrived' ? 'text-blue-600 dark:text-blue-400' : 'text-emerald-600 dark:text-emerald-400')"
                                      x-text="etaArrivalTime ? ('Est. ' + etaArrivalTime) : ''"></span>
                            </div>

                            <div class="flex items-center gap-3">
                                <div class="w-12 h-12 rounded-xl flex items-center justify-center text-2xl shrink-0 shadow-sm transition-transform"
                                     :class="isTripInProgress ? 'bg-amber-500/20 text-amber-600 dark:text-amber-300 animate-pulse' : (rideLifecycleStatus === 'arrived' ? 'bg-blue-500/20 text-blue-600 dark:text-blue-300' : 'bg-emerald-500/20 text-emerald-600 dark:text-emerald-300 animate-pulse')">
                                    <span x-text="isTripInProgress ? '⚡' : (rideLifecycleStatus === 'arrived' ? '📍' : '🚗')"></span>
                                </div>
                                <div class="flex-1 min-w-0">
                                    <h4 class="text-base font-black text-gray-900 dark:text-white leading-tight truncate"
                                        x-text="badgeTitle || (isTripInProgress ? 'Heading to Destination' : 'Driver is on the way')"></h4>
                                    <p class="text-xs text-gray-600 dark:text-gray-300 font-medium mt-0.5"
                                       x-text="badgeSubtitle || etaText || (isTripInProgress ? 'Calculating arrival at dropoff...' : 'Calculating arrival at pickup...')"></p>
                                </div>
                            </div>
                        </div>

                        <!-- 4-Digit Secure Ride Start PIN Card -->
                        <div x-show="startPin && !['in_progress', 'completed'].includes(rideLifecycleStatus)"
                             style="display: none;"
                             class="p-3.5 rounded-2xl bg-gradient-to-r from-amber-500/15 via-amber-400/10 to-transparent border border-amber-400/50 dark:border-amber-500/30 flex items-center justify-between gap-3 shadow-xs">
                            <div class="min-w-0">
                                <div class="flex items-center gap-1.5">
                                    <span class="text-xs">🛡️</span>
                                    <span class="text-[10px] font-black uppercase tracking-wider text-amber-800 dark:text-amber-300">4-Digit Ride Start PIN</span>
                                </div>
                                <p class="text-[11px] text-gray-600 dark:text-gray-300 font-medium mt-0.5 leading-snug">
                                    Share this PIN with your driver upon arrival to start the trip.
                                </p>
                            </div>
                            <div class="flex items-center gap-1.5 shrink-0">
                                <span class="px-3 py-1.5 rounded-xl bg-slate-950 text-amber-400 font-mono font-black text-lg tracking-[0.25em] border border-amber-400/40 select-all" x-text="startPin"></span>
                                <button type="button" @click="copyStartPin()"
                                        class="w-9 h-9 rounded-xl bg-white dark:bg-white/10 hover:bg-gray-100 dark:hover:bg-white/20 border border-gray-200 dark:border-white/10 text-xs font-bold flex items-center justify-center cursor-pointer transition-colors"
                                        title="Copy Start PIN"
                                        aria-label="Copy Start PIN">
                                    <span x-text="pinCopied ? '✓' : '📋'"></span>
                                </button>
                            </div>
                        </div>

                        <!-- Driver Info Card -->
                        <div class="flex items-center gap-4 bg-gray-50 dark:bg-[#1a1a1a] p-4 rounded-2xl border border-gray-200 dark:border-white/10">
                            <div class="w-14 h-14 rounded-full bg-black text-white dark:bg-white dark:text-black font-black text-xl flex items-center justify-center shrink-0 shadow-md">
                                👨‍✈️
                            </div>
                            <div class="flex-1">
                                <h3 class="font-black text-base text-gray-900 dark:text-white" x-text="driverName || 'Michael Vance'"></h3>
                                <p class="text-xs text-gray-500 dark:text-gray-400 font-bold" x-text="(driverModel || 'Toyota Camry') + ' • ⭐ 4.9'"></p>
                            </div>
                        </div>

                        <!-- Dedicated Guest Tracking Card -->
                        <template x-if="currentRideId">
                            <div class="p-4 rounded-2xl bg-gradient-to-br from-emerald-500/10 via-amber-500/5 to-transparent border border-emerald-500/30 dark:border-emerald-500/20 text-left space-y-3 shadow-sm">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-xs font-black uppercase tracking-wider text-emerald-800 dark:text-emerald-300 flex items-center gap-1.5">
                                        <span>🛰️</span>
                                        <span>Live Guest Tracking Active</span>
                                    </span>
                                    <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-emerald-100 dark:bg-emerald-950/60 text-emerald-800 dark:text-emerald-300" x-text="'Ride #' + currentRideId"></span>
                                </div>
                                <p class="text-xs text-gray-600 dark:text-gray-300 leading-relaxed font-medium">
                                    You can share this live tracking link with friends & family or open the dedicated full-screen GPS tracker:
                                </p>
                                <div class="flex items-center gap-2">
                                    <input type="text" readonly :value="trackingUrl" 
                                           @click="$event.target.select()"
                                           class="w-full px-3 py-2 text-xs font-mono font-bold bg-white dark:bg-[#1a1a1a] border border-gray-200 dark:border-white/10 rounded-xl text-gray-900 dark:text-white select-all truncate">
                                    <button type="button" @click="copyTrackingLink()" 
                                            class="px-3 py-2 rounded-xl text-xs font-black shrink-0 transition-all flex items-center gap-1 cursor-pointer"
                                            :class="copiedTrackingLink ? 'bg-emerald-600 text-white' : 'bg-gray-900 dark:bg-white text-white dark:text-gray-900'">
                                        <span x-text="copiedTrackingLink ? '✓ Copied' : '📋 Copy'"></span>
                                    </button>
                                </div>
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                    <a :href="'/ride/track/' + currentRideId" target="_blank"
                                       class="w-full py-2.5 px-3 bg-amber-400 hover:bg-amber-500 text-slate-950 font-black text-xs rounded-xl shadow-sm transition-all text-center flex items-center justify-center gap-1.5">
                                        <span>📍 Open Dedicated GPS Tracker ↗</span>
                                    </a>
                                    <button type="button" @click="shareTripWhatsapp()"
                                            class="w-full py-2.5 px-3 bg-emerald-500/15 hover:bg-emerald-500/25 border border-emerald-500/30 text-emerald-800 dark:text-emerald-300 font-black text-xs rounded-xl transition-all flex items-center justify-center gap-1.5 cursor-pointer">
                                        <span>💬 WhatsApp</span>
                                    </button>
                                </div>
                            </div>
                        </template>

                        <!-- Action Buttons: In-App Chat, Direct Call, WhatsApp & Email (Unlocked upon driver acceptance) -->
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
                            <button type="button"
                                    @click="window.openTripChat('ride', currentRideId, driverName || 'Assigned Driver', 'rider')"
                                    class="py-3 bg-amber-500 hover:bg-amber-600 text-slate-950 font-black text-xs rounded-xl shadow-md transition-all text-center flex items-center justify-center gap-1 cursor-pointer">
                                <span>💬 In-App Chat</span>
                            </button>
                            <a :href="'tel:' + (driverPhone || '+233598547966')" 
                               @click="callDriverDirect($event)"
                               class="py-3 bg-emerald-600 hover:bg-emerald-700 text-white font-black text-xs rounded-xl shadow-md transition-all text-center flex items-center justify-center gap-1 cursor-pointer">
                                <span>📞 Call</span>
                            </a>
                            <a :href="driverWhatsapp || ('https://wa.me/' + (driverPhone ? driverPhone.replace(/[^0-9]/g, '') : '233598547966'))" 
                               target="_blank" rel="noopener noreferrer" 
                               class="py-3 bg-[#25D366] hover:bg-[#20ba5a] text-white font-black text-xs rounded-xl shadow-md transition-all text-center flex items-center justify-center gap-1 cursor-pointer">
                                <span>💬 WhatsApp</span>
                            </a>
                            <a :href="'mailto:' + (driverEmail || 'dispatch@ridemycars.com') + '?subject=' + encodeURIComponent('RideMyCars Booking #' + (currentRideId || ''))" 
                               @click="emailDriverDirect($event)"
                               class="py-3 bg-gray-900 dark:bg-white text-white dark:text-black font-black text-xs rounded-xl shadow-md transition-all text-center flex items-center justify-center gap-1 cursor-pointer">
                                <span>✉️ Email</span>
                            </a>
                        </div>

                        <!-- Chauffeur Direct Line Bar with One-Click Copy -->
                        <div class="p-3 bg-gray-50 dark:bg-[#1a1a1a] rounded-xl border border-gray-200 dark:border-white/10 text-xs flex items-center justify-between text-gray-600 dark:text-gray-300">
                            <div class="flex items-center gap-2 truncate">
                                <span>📞</span>
                                <span class="font-mono font-bold text-gray-900 dark:text-white" x-text="driverPhone || '+233 59 854 7966'"></span>
                                <span class="text-[10px] text-gray-400">• Chauffeur Direct Line</span>
                            </div>
                            <button type="button" @click="copyDriverPhone()" class="text-[11px] font-extrabold text-emerald-600 dark:text-emerald-400 hover:underline shrink-0 cursor-pointer">
                                <span x-text="copiedDriverPhone ? '✓ Copied' : 'Copy'"></span>
                            </button>
                        </div>

                        <div x-show="showContactToast" x-transition class="p-2.5 rounded-xl bg-emerald-50 dark:bg-emerald-950/60 border border-emerald-500/30 text-emerald-800 dark:text-emerald-300 text-xs font-bold text-center">
                            <span x-text="contactToastMessage"></span>
                        </div>

                        <button type="button" @click="cancelRide()" class="w-full py-3 text-rose-600 font-extrabold text-xs hover:underline">Cancel Ride</button>
                    </div>

                    <!-- STEP 9: RIDE COMPLETED -->
                    <div x-show="bookingStep === 'completed'" style="display: none;" class="w-full bg-white dark:bg-[#111] p-6 shadow-[0_8px_30px_rgb(0,0,0,0.08)] dark:shadow-[0_8px_30px_rgb(0,0,0,0.3)] rounded-[24px] border border-gray-100 dark:border-white/10 space-y-5 text-center">
                        <div class="text-4xl">🎉</div>
                        <h2 class="text-2xl font-black text-gray-900 dark:text-white">Ride Completed!</h2>
                        <p class="text-xs text-gray-500 dark:text-gray-400">Thank you for riding with RideMyCars</p>

                        <div class="flex gap-3 pt-2">
                            <button type="button" @click="showReviewModal = true" class="flex-1 py-3.5 bg-black dark:bg-white text-white dark:text-black font-black text-sm rounded-2xl shadow-xl">⭐ Rate Driver</button>
                            <button type="button" @click="bookingStep = 'find_trip'; isConfirming = false;" class="px-5 py-3.5 bg-gray-100 dark:bg-[#222] font-black text-sm rounded-2xl">Done</button>
                        </div>
                    </div>

                </div>

                <!-- RIGHT SIDE: LARGE LIVE INTERACTIVE MAP (~60% width) -->
                <div class="w-full md:flex-1 h-[550px] md:h-[680px] lg:h-[720px] bg-gray-100 dark:bg-[#181818] rounded-[24px] border border-gray-200 dark:border-white/10 overflow-hidden relative shadow-md md:sticky md:top-24">
                    <div id="map" style="width: 100%; height: 100%; min-height: 450px; display: block;" class="relative z-0"></div>

                    <!-- Floating Map Controls: Fit Route & Locate Me (positioned cleanly above Google Maps zoom buttons) -->
                    <div class="absolute bottom-28 right-3 z-[1000] flex flex-col gap-2">
                        <button type="button"
                                x-show="(pickupLat && dropoffLat) || driverLat"
                                style="display: none;"
                                @click="fitMapToRoute()"
                                title="Fit route and all pins"
                                aria-label="Fit route and all pins"
                                class="w-11 h-11 bg-white dark:bg-[#1f1f1f] hover:bg-gray-50 dark:hover:bg-[#2a2a2a] text-gray-800 dark:text-white rounded-2xl shadow-xl border border-gray-200 dark:border-white/10 flex items-center justify-center transition-all hover:scale-105 active:scale-95 cursor-pointer">
                            <span class="text-lg">🗺️</span>
                        </button>
                        <button type="button" 
                                x-show="bookingStep === 'find_trip'"
                                @click="useCurrentLocation()" 
                                :disabled="isDetectingLocation"
                                :title="isDetectingLocation ? 'Locating exact GPS...' : 'Locate my position accurately'"
                                aria-label="Locate my position accurately"
                                class="w-11 h-11 bg-white dark:bg-[#1f1f1f] hover:bg-gray-50 dark:hover:bg-[#2a2a2a] text-gray-800 dark:text-white rounded-2xl shadow-xl border border-gray-200 dark:border-white/10 flex items-center justify-center transition-all hover:scale-105 active:scale-95 cursor-pointer disabled:opacity-50">
                            <span x-show="!isDetectingLocation" class="text-lg">🎯</span>
                            <svg x-show="isDetectingLocation" class="animate-spin h-5 w-5 text-emerald-500" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path>
                            </svg>
                        </button>
                    </div>

                    <!-- Floating Map Live Tracking ETA Badge (Visible when driver assigned / trip active) -->
                    <div x-show="['driver_assigned', 'en_route', 'arrived', 'in_progress'].includes(bookingStep)" 
                         style="display: none;"
                         class="absolute top-4 left-4 z-[1000] pointer-events-none transition-all duration-300">
                        <div class="px-4 py-2.5 rounded-2xl shadow-2xl backdrop-blur-md border flex items-center gap-3 text-xs font-black"
                             :class="{
                                 'bg-slate-950/90 text-white border-emerald-500/50 shadow-emerald-500/20': isMovingToPickup,
                                 'bg-slate-950/90 text-white border-amber-500/50 shadow-amber-500/20': isTripInProgress,
                                 'bg-slate-950/90 text-white border-blue-500/50 shadow-blue-500/20': rideLifecycleStatus === 'arrived',
                                 'bg-slate-900/90 text-white border-white/20': !isMovingToPickup && !isTripInProgress && rideLifecycleStatus !== 'arrived'
                             }">
                            <div class="w-8 h-8 rounded-xl flex items-center justify-center text-lg shrink-0"
                                 :class="isTripInProgress ? 'bg-amber-500 text-slate-950' : (rideLifecycleStatus === 'arrived' ? 'bg-blue-500 text-white' : 'bg-emerald-500 text-slate-950')">
                                <span x-text="isTripInProgress ? '⚡' : (rideLifecycleStatus === 'arrived' ? '📍' : '🚗')"></span>
                            </div>
                            <div class="min-w-0">
                                <div class="flex items-center gap-2">
                                    <span class="uppercase tracking-wider text-[10px] text-gray-300"
                                          x-text="isTripInProgress ? 'Trip Destination ETA' : (rideLifecycleStatus === 'arrived' ? 'Driver Arrived' : 'Driver Arrival ETA')"></span>
                                    <span class="w-1.5 h-1.5 rounded-full animate-ping"
                                          :class="isTripInProgress ? 'bg-amber-400' : (rideLifecycleStatus === 'arrived' ? 'bg-blue-400' : 'bg-emerald-400')"></span>
                                </div>
                                <div class="flex items-center gap-1.5 text-sm font-black text-white">
                                    <span x-text="etaMinutes !== null ? ('~' + etaMinutes + ' min' + (etaMinutes === 1 ? '' : 's')) : 'En route'"></span>
                                    <span class="text-amber-400 text-xs font-mono font-bold" x-text="etaArrivalTime ? ('(' + etaArrivalTime + ')') : ''"></span>
                                </div>
                                <div class="text-[10px] text-gray-300 font-medium truncate"
                                     x-text="etaDistanceText ? (etaDistanceText + (isTripInProgress ? ' remaining' : ' away')) : (isTripInProgress ? 'Driving to dropoff' : 'Driving to pickup')"></div>
                            </div>
                        </div>
                    </div>

                    <!-- Floating Interactive Map Pin-Drop Mode Selector (Booking Stage) -->
                    <div x-show="bookingStep === 'find_trip'" class="absolute top-4 left-4 right-4 z-[1000] pointer-events-none flex flex-wrap items-center gap-2">
                        <div class="pointer-events-auto inline-flex items-center p-1 rounded-full bg-white/95 dark:bg-black/90 backdrop-blur-md border border-gray-200/80 dark:border-white/15 shadow-lg">
                            <button type="button"
                                    @click="activatePinMode('pickup')"
                                    class="px-3 py-1.5 rounded-full text-[11px] font-extrabold transition-all flex items-center gap-1.5 cursor-pointer"
                                    :class="mapPinMode === 'pickup' ? 'bg-emerald-600 text-white shadow-sm' : 'text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-white/10'">
                                <span class="w-2 h-2 rounded-full" :class="mapPinMode === 'pickup' ? 'bg-white animate-pulse' : 'bg-emerald-500'"></span>
                                <span>Drop Pickup Pin</span>
                            </button>
                            <button type="button"
                                    @click="activatePinMode('dropoff')"
                                    class="px-3 py-1.5 rounded-full text-[11px] font-extrabold transition-all flex items-center gap-1.5 cursor-pointer"
                                    :class="mapPinMode === 'dropoff' ? 'bg-rose-600 text-white shadow-sm' : 'text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-white/10'">
                                <span class="w-2 h-2 rounded-[2px]" :class="mapPinMode === 'dropoff' ? 'bg-white animate-pulse' : 'bg-rose-500'"></span>
                                <span>Drop Destination Pin</span>
                            </button>
                        </div>
                        <div class="bg-white/90 dark:bg-black/80 backdrop-blur-md px-3 py-1.5 rounded-full border border-gray-200/60 dark:border-white/10 shadow-md text-[11px] font-bold text-gray-700 dark:text-gray-200">
                            <span x-text="mapPinMode === 'dropoff' ? 'Click map to set destination · Drag either pin' : 'Click map to set pickup · Drag either pin'"></span>
                        </div>
                    </div>
                </div>

            </div>
        </form>

        <!-- Payment Method Modal -->
        <div x-show="paymentModal" style="display: none;" class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 backdrop-blur-sm p-4 overflow-y-auto">
            <div @click.away="paymentModal = false" class="bg-white dark:bg-[#1a1a1a] rounded-3xl w-full max-w-md max-h-[90vh] flex flex-col shadow-2xl border border-gray-200 dark:border-white/10 overflow-hidden my-auto">
                <div class="p-4 flex items-center justify-between border-b border-gray-100 dark:border-white/10 shrink-0">
                    <template x-if="paymentStep === 'select'">
                        <button type="button" @click="paymentModal = false" class="p-2 hover:bg-gray-100 dark:hover:bg-[#333] rounded-full text-gray-500">✕</button>
                    </template>
                    <template x-if="paymentStep !== 'select'">
                        <button type="button" @click="paymentStep = 'select'" class="px-2.5 py-1 bg-gray-100 dark:bg-white/10 rounded-full text-xs font-bold">← Back</button>
                    </template>
                    <h2 class="text-base font-extrabold text-gray-900 dark:text-white" x-text="paymentStep === 'select' ? 'Payment method' : (paymentStep === 'anet_form' ? 'Authorize.Net Card' : (paymentStep === 'momo_form' ? 'Mobile Money Details' : 'Add Card'))"></h2>
                    <span class="text-[11px] font-bold text-gray-400">🔒 SSL Encrypted</span>
                </div>
                <div class="p-5 overflow-y-auto flex-1 space-y-4">
                    <div x-show="paymentStep === 'select'" class="space-y-4">
                        @if($anetActive)
                        <!-- Option: Authorize.Net (A Visa Solution - Global Credit / Debit Cards) -->
                        <div @click="paymentMethod = 'authorizenet'; if (!anetCard.number) { paymentStep = 'anet_form'; } else { paymentModal = false; }" 
                             :class="paymentMethod === 'authorizenet' ? 'border-[#002C6C] dark:border-[#0080FF] ring-2 ring-[#002C6C] dark:ring-[#0080FF] bg-[#002C6C]/5 dark:bg-[#0080FF]/10' : 'border-gray-200 dark:border-white/10 bg-white dark:bg-[#1a1a1a] hover:bg-gray-50 dark:hover:bg-[#222]'"
                             class="p-4 rounded-2xl border flex items-center justify-between cursor-pointer transition-all shadow-sm">
                            <div class="flex items-center gap-3">
                                <div class="w-11 h-11 rounded-xl bg-white dark:bg-white/10 border border-gray-200 dark:border-white/10 flex items-center justify-center p-1.5 shadow-xs shrink-0">
                                    <img src="/images/authorizenet-icon.svg" alt="Authorize.Net" class="w-full h-full object-contain">
                                </div>
                                <div>
                                    <div class="flex items-center gap-1.5">
                                        <h4 class="font-black text-sm text-gray-900 dark:text-white">Authorize.Net</h4>
                                        <span class="inline-flex items-center gap-1 text-[9px] font-extrabold uppercase px-1.5 py-0.5 rounded bg-[#002C6C]/10 text-[#002C6C] dark:bg-[#0080FF]/20 dark:text-[#60a5fa]">
                                            Visa Solution
                                        </span>
                                    </div>
                                    <div class="text-xs text-gray-500 dark:text-gray-400 font-medium" x-text="anetCard.number ? ('•••• ' + anetCard.number.slice(-4) + ' (Ready)') : 'Credit & Debit Cards (Global)'"></div>
                                    <div class="flex items-center gap-1 mt-1.5 flex-wrap">
                                        <img src="/images/payment-icons/visa.svg" alt="Visa" class="h-4.5 w-auto rounded shadow-2xs">
                                        <img src="/images/payment-icons/mastercard.svg" alt="Mastercard" class="h-4.5 w-auto rounded shadow-2xs">
                                        <img src="/images/payment-icons/discover.svg" alt="Discover" class="h-4.5 w-auto rounded shadow-2xs">
                                        <img src="/images/payment-icons/amex.svg" alt="Amex" class="h-4.5 w-auto rounded shadow-2xs">
                                    </div>
                                </div>
                            </div>
                            <div class="flex items-center gap-2">
                                <span x-show="paymentMethod === 'authorizenet' && anetCard.number" class="text-emerald-500 font-extrabold text-sm">✓</span>
                                <button type="button" @click.stop="paymentMethod = 'authorizenet'; paymentStep = 'anet_form';" class="text-xs font-black text-[#002C6C] dark:text-[#60a5fa] hover:underline" x-text="anetCard.number ? 'Edit' : 'Enter Card >'"></button>
                            </div>
                        </div>
                        @endif

                        @if($stripeActive)
                        <!-- Option: Stripe (Cards & Apple Pay via Stripe) -->
                        <div @click="paymentMethod = 'stripe'; paymentModal = false;" 
                             :class="paymentMethod === 'stripe' ? 'border-[#635BFF] dark:border-[#635BFF] ring-2 ring-[#635BFF] bg-[#635BFF]/5 dark:bg-[#635BFF]/10' : 'border-gray-200 dark:border-white/10 bg-white dark:bg-[#1a1a1a] hover:bg-gray-50 dark:hover:bg-[#222]'"
                             class="p-4 rounded-2xl border flex items-center justify-between cursor-pointer transition-all shadow-sm">
                            <div class="flex items-center gap-3">
                                <img src="/images/stripe-icon.svg" alt="Stripe" class="w-11 h-11 rounded-xl shadow-xs shrink-0 object-contain">
                                <div>
                                    <div class="flex items-center gap-1.5">
                                        <h4 class="font-black text-sm text-gray-900 dark:text-white">Stripe</h4>
                                        <span class="inline-flex items-center gap-1 text-[9px] font-extrabold uppercase px-1.5 py-0.5 rounded bg-[#635BFF]/10 text-[#635BFF] dark:bg-[#635BFF]/30 dark:text-[#a29bfe]">
                                            <svg class="w-2.5 h-2.5 shrink-0" fill="currentColor" viewBox="0 0 24 24"><path d="M20 4H4C2.89 4 2.01 4.89 2.01 6L2 18C2 19.11 2.89 20 4 20H20C21.11 20 22 19.11 22 18V6C22 4.89 21.11 4 20 4ZM20 18H4V12H20V18ZM20 8H4V6H20V8Z"/></svg>
                                            Cards &amp; Apple Pay
                                        </span>
                                    </div>
                                    <div class="flex items-center gap-1 mt-1.5 flex-wrap">
                                        <img src="/images/payment-icons/visa.svg" alt="Visa" class="h-4.5 w-auto rounded shadow-2xs">
                                        <img src="/images/payment-icons/mastercard.svg" alt="Mastercard" class="h-4.5 w-auto rounded shadow-2xs">
                                        <img src="/images/payment-icons/discover.svg" alt="Discover" class="h-4.5 w-auto rounded shadow-2xs">
                                        <img src="/images/payment-icons/amex.svg" alt="Amex" class="h-4.5 w-auto rounded shadow-2xs">
                                        <img src="/images/payment-icons/apple-pay.svg" alt="Apple Pay" class="h-4.5 w-auto rounded shadow-2xs">
                                    </div>
                                </div>
                            </div>
                            <span x-show="paymentMethod === 'stripe'" class="text-emerald-500 font-extrabold text-sm">✓</span>
                        </div>
                        @endif

                        @if($momoActive)
                        <!-- Option: MoMo Pay (Mobile Money) -->
                        <div @click="paymentMethod = 'momo'; paymentStep = 'momo_form';" 
                             :class="paymentMethod === 'momo' ? 'border-amber-500 dark:border-amber-500 ring-2 ring-amber-500 bg-amber-500/5 dark:bg-amber-500/10' : 'border-gray-200 dark:border-white/10 bg-white dark:bg-[#1a1a1a] hover:bg-gray-50 dark:hover:bg-[#222]'"
                             class="p-4 rounded-2xl border flex items-center justify-between cursor-pointer transition-all shadow-sm">
                            <div class="flex items-center gap-3">
                                <img src="/images/momo-icon.svg" alt="MoMo Pay" class="w-11 h-11 rounded-xl shadow-xs shrink-0 object-contain">
                                <div>
                                    <div class="flex items-center gap-1.5">
                                        <h4 class="font-black text-sm text-gray-900 dark:text-white">MoMo Pay</h4>
                                        <span class="inline-flex items-center gap-1 text-[9px] font-extrabold uppercase px-1.5 py-0.5 rounded bg-amber-200 text-amber-900 dark:bg-amber-900/60 dark:text-amber-300">
                                            <svg class="w-2.5 h-2.5 shrink-0" viewBox="0 0 24 24" fill="currentColor"><path d="M17 1.01L7 1c-1.1 0-2 .9-2 2v18c0 1.1.9 2 2 2h10c1.1 0 2-.9 2-2V3c0-1.1-.9-1.99-2-1.99zM17 19H7V5h10v14z"/></svg>
                                            Mobile Money
                                        </span>
                                    </div>
                                    <div class="flex items-center gap-1 mt-1.5 flex-wrap">
                                        <img src="/images/payment-icons/mtn-momo.svg" alt="MTN MoMo" class="h-4.5 w-auto rounded shadow-2xs">
                                        <img src="/images/payment-icons/telecel.svg" alt="Telecel" class="h-4.5 w-auto rounded shadow-2xs">
                                        <img src="/images/payment-icons/airteltigo.svg" alt="AirtelTigo" class="h-4.5 w-auto rounded shadow-2xs">
                                    </div>
                                </div>
                            </div>
                            <span class="text-gray-400 font-bold text-xs">></span>
                        </div>
                        @endif

                        @if($cashActive)
                        <!-- Option: Cash (Direct Pay on Drop-off) -->
                        <div @click="paymentMethod = 'cash'; paymentModal = false;" 
                             :class="paymentMethod === 'cash' ? 'border-emerald-500 dark:border-emerald-500 ring-2 ring-emerald-500 bg-emerald-500/5 dark:bg-emerald-500/10' : 'border-gray-200 dark:border-white/10 bg-white dark:bg-[#1a1a1a] hover:bg-gray-50 dark:hover:bg-[#222]'"
                             class="p-4 rounded-2xl border flex items-center justify-between cursor-pointer transition-all shadow-sm">
                            <div class="flex items-center gap-3">
                                <div class="w-11 h-11 rounded-xl bg-emerald-100 dark:bg-emerald-950/60 border border-emerald-300/40 flex items-center justify-center text-2xl shrink-0 shadow-xs">
                                    💵
                                </div>
                                <div>
                                    <div class="flex items-center gap-1.5">
                                        <h4 class="font-black text-sm text-gray-900 dark:text-white">Cash Direct Pay</h4>
                                        <span class="text-[9px] font-extrabold uppercase px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-800 dark:bg-emerald-900/60 dark:text-emerald-300">Pay on Drop-off</span>
                                    </div>
                                    <p class="text-xs text-gray-500 dark:text-gray-400 font-medium">Pay driver physical cash upon reaching destination (No upfront hold)</p>
                                </div>
                            </div>
                            <span x-show="paymentMethod === 'cash'" class="text-emerald-500 font-extrabold text-sm">✓</span>
                        </div>
                        @endif

                        @if($stripeActive)
                        <!-- Option: Credit / Debit Cards Header & List (Stripe) -->
                        <div class="pt-2 border-t border-gray-100 dark:border-white/10 space-y-2.5">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-black uppercase text-gray-400 tracking-wider">Credit / Debit Cards</span>
                                <span class="text-[11px] font-bold text-gray-400">Stripe Secured</span>
                            </div>

                            <template x-for="card in savedCards" :key="card.id">
                                <div @click="selectSavedCard(card)" 
                                     :class="paymentMethod === 'stripe' && selectedCard && selectedCard.id === card.id ? 'border-black dark:border-white ring-2 ring-black dark:ring-white bg-gray-50 dark:bg-[#222]' : 'border-gray-200 dark:border-white/10 bg-white dark:bg-[#1a1a1a] hover:bg-gray-50 dark:hover:bg-[#222]'"
                                     class="p-3.5 rounded-2xl border flex items-center justify-between cursor-pointer transition-all shadow-sm">
                                    <div class="flex items-center gap-3">
                                        <img src="/images/stripe-icon.svg" alt="Card" class="w-8 h-8 rounded-lg object-contain shrink-0">
                                        <div>
                                            <div class="font-black text-sm text-gray-900 dark:text-white flex items-center gap-2">
                                                <span x-text="card.brand_name + ' •••• ' + card.card_last4"></span>
                                                <template x-if="card.is_default">
                                                    <span class="text-[10px] font-extrabold px-2 py-0.5 rounded-full bg-emerald-100 dark:bg-emerald-950/60 text-emerald-700 dark:text-emerald-300">Default</span>
                                                </template>
                                            </div>
                                            <div class="text-xs text-gray-500 dark:text-gray-400 font-medium" x-text="'Expires ' + card.expiry_formatted"></div>
                                        </div>
                                    </div>

                                    <div class="flex items-center gap-2" @click.stop>
                                        <span x-show="paymentMethod === 'stripe' && selectedCard && selectedCard.id === card.id" class="text-emerald-500 font-extrabold text-sm mr-1">✓</span>
                                        <button type="button" 
                                                @click.stop="removeSavedCard(card.id)" 
                                                class="p-1.5 text-rose-500 hover:text-rose-700 hover:bg-rose-50 dark:hover:bg-rose-950/40 rounded-xl transition-all font-bold text-xs flex items-center gap-1 cursor-pointer"
                                                title="Remove Card">
                                            <span>🗑️</span>
                                            <span class="text-[11px] font-extrabold">Remove</span>
                                        </button>
                                    </div>
                                </div>
                            </template>

                            <template x-if="savedCards.length === 0">
                                <div @click="paymentMethod = 'stripe'; selectedCard = { brand_name: 'Visa', card_last4: '4242', expiry_formatted: '08/29' };" 
                                     :class="paymentMethod === 'stripe' ? 'border-black dark:border-white ring-2 ring-black dark:ring-white bg-gray-50 dark:bg-[#222]' : 'border-gray-200 dark:border-white/10 bg-white dark:bg-[#1a1a1a] hover:bg-gray-50 dark:hover:bg-[#222]'"
                                     class="p-3.5 rounded-2xl border flex items-center justify-between cursor-pointer transition-all">
                                    <div class="flex items-center gap-3">
                                        <img src="/images/stripe-icon.svg" alt="Visa Card" class="w-8 h-8 rounded-lg object-contain shrink-0">
                                        <div>
                                            <div class="font-black text-sm text-gray-900 dark:text-white">Visa •••• 4242</div>
                                            <div class="text-xs text-gray-500">Expires 08/29</div>
                                        </div>
                                    </div>
                                    <span x-show="paymentMethod === 'stripe'" class="text-emerald-500 font-bold">✓</span>
                                </div>
                            </template>

                            <!-- + Add Payment Method Button -->
                            <button type="button" @click="paymentMethod = 'stripe'; paymentStep = 'card_form'" class="w-full py-3 px-4 bg-gray-100 hover:bg-gray-200 dark:bg-[#222] dark:hover:bg-[#333] font-extrabold text-xs text-gray-900 dark:text-white rounded-2xl flex items-center justify-between transition-all cursor-pointer">
                                <span class="flex items-center gap-2">
                                    <span>+</span>
                                    <span>Add new card</span>
                                </span>
                                <span class="text-gray-400 font-bold">></span>
                            </button>
                        </div>
                        @endif
                    </div>

                    @if($anetActive)
                    <!-- Authorize.Net Card Entry Form -->
                    <div x-show="paymentStep === 'anet_form'" class="space-y-4">
                        <div class="p-4 bg-[#002C6C]/5 dark:bg-[#0080FF]/10 border border-[#002C6C]/20 dark:border-[#0080FF]/30 rounded-2xl space-y-3">
                            <div class="flex items-center justify-between">
                                <div class="flex items-center gap-2">
                                    <img src="/images/authorizenet-logo.svg" alt="Authorize.Net" class="h-6 w-auto">
                                    <span class="text-xs font-black text-gray-900 dark:text-white uppercase tracking-wider">Card Details</span>
                                </div>
                                <span class="text-[10px] font-extrabold text-[#002C6C] dark:text-[#60a5fa] bg-[#002C6C]/10 dark:bg-[#0080FF]/20 px-2.5 py-1 rounded-full flex items-center gap-1">
                                    <span>🔒</span> 256-Bit SSL
                                </span>
                            </div>
                            <div>
                                <label class="block text-xs font-black uppercase text-gray-500 dark:text-gray-400 mb-1.5">Cardholder Full Name <span class="text-rose-500">*</span></label>
                                <input type="text" x-model="anetCard.name" placeholder="Name on card" id="anet_cardholder_name"
                                       class="w-full px-4 py-3 bg-white dark:bg-[#222] border border-gray-200 dark:border-white/10 rounded-xl text-xs font-bold text-gray-900 dark:text-white focus:ring-2 focus:ring-[#002C6C]">
                            </div>
                            <div>
                                <label class="block text-xs font-black uppercase text-gray-500 dark:text-gray-400 mb-1.5">Card Number <span class="text-rose-500">*</span></label>
                                <input type="text" inputmode="numeric" maxlength="19" x-model="anetCard.number" id="anet_card_number"
                                       @input="anetCard.number = anetCard.number.replace(/\D/g, '').replace(/(.{4})/g, '$1 ').trim()"
                                       placeholder="4000 0012 3456 7890"
                                       class="w-full px-4 py-3 bg-white dark:bg-[#222] border border-gray-200 dark:border-white/10 rounded-xl text-xs font-mono font-bold text-gray-900 dark:text-white focus:ring-2 focus:ring-[#002C6C]">
                            </div>
                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <label class="block text-xs font-black uppercase text-gray-500 dark:text-gray-400 mb-1.5">Expires (MM/YY) <span class="text-rose-500">*</span></label>
                                    <input type="text" maxlength="5" x-model="anetCard.expiry" id="anet_card_expiry"
                                           @input="if (anetCard.expiry.length === 2 && !anetCard.expiry.includes('/')) anetCard.expiry = anetCard.expiry + '/'"
                                           placeholder="MM/YY"
                                           class="w-full px-4 py-3 bg-white dark:bg-[#222] border border-gray-200 dark:border-white/10 rounded-xl text-xs font-bold text-gray-900 dark:text-white focus:ring-2 focus:ring-[#002C6C]">
                                </div>
                                <div>
                                    <label class="block text-xs font-black uppercase text-gray-500 dark:text-gray-400 mb-1.5">CVV Code <span class="text-rose-500">*</span></label>
                                    <input type="password" maxlength="4" inputmode="numeric" x-model="anetCard.cvv" id="anet_card_cvc"
                                           placeholder="•••"
                                           class="w-full px-4 py-3 bg-white dark:bg-[#222] border border-gray-200 dark:border-white/10 rounded-xl text-xs font-mono font-bold text-gray-900 dark:text-white focus:ring-2 focus:ring-[#002C6C]">
                                </div>
                            </div>
                            <p class="text-[11px] text-gray-500 dark:text-gray-400">
                                Pre-authorization hold secured via Authorize.Net (A Visa Solution).
                            </p>
                        </div>
                    </div>
                    @endif

                    @if($stripeActive)
                    <div x-show="paymentStep === 'card_form'" class="space-y-4">
                        <x-stripe-card-input modelName="paymentMethod" value="stripe" />
                    </div>
                    @endif

                    @if($momoActive)
                    <div x-show="paymentStep === 'momo_form'" class="space-y-4">
                        <div>
                            <label class="block text-xs font-black uppercase text-gray-500 dark:text-gray-400 mb-1.5">Select Mobile Network</label>
                            <div class="grid grid-cols-3 gap-2">
                                <button type="button" @click="momoNetwork = 'MTN'" 
                                        :class="momoNetwork === 'MTN' ? 'border-amber-500 bg-amber-50 dark:bg-amber-950/40 text-amber-800 dark:text-amber-300 ring-2 ring-amber-500' : 'border-gray-200 dark:border-white/10 text-gray-700 dark:text-gray-300'"
                                        class="py-2.5 px-2 rounded-xl border text-xs font-black flex flex-col sm:flex-row items-center justify-center gap-1.5 transition-all cursor-pointer">
                                    <img src="/images/payment-icons/mtn-momo.svg" alt="MTN" class="h-4 w-auto rounded shrink-0">
                                    <span>MTN</span>
                                </button>
                                <button type="button" @click="momoNetwork = 'Telecel'" 
                                        :class="momoNetwork === 'Telecel' ? 'border-rose-500 bg-rose-50 dark:bg-rose-950/40 text-rose-800 dark:text-rose-300 ring-2 ring-rose-500' : 'border-gray-200 dark:border-white/10 text-gray-700 dark:text-gray-300'"
                                        class="py-2.5 px-2 rounded-xl border text-xs font-black flex flex-col sm:flex-row items-center justify-center gap-1.5 transition-all cursor-pointer">
                                    <img src="/images/payment-icons/telecel.svg" alt="Telecel" class="h-4 w-auto rounded shrink-0">
                                    <span>Telecel</span>
                                </button>
                                <button type="button" @click="momoNetwork = 'AT'" 
                                        :class="momoNetwork === 'AT' ? 'border-blue-500 bg-blue-50 dark:bg-blue-950/40 text-blue-800 dark:text-blue-300 ring-2 ring-blue-500' : 'border-gray-200 dark:border-white/10 text-gray-700 dark:text-gray-300'"
                                        class="py-2.5 px-2 rounded-xl border text-xs font-black flex flex-col sm:flex-row items-center justify-center gap-1.5 transition-all cursor-pointer">
                                    <img src="/images/payment-icons/airteltigo.svg" alt="AirtelTigo" class="h-4 w-auto rounded shrink-0">
                                    <span>AirtelTigo</span>
                                </button>
                            </div>
                        </div>

                        <div>
                            <label class="block text-xs font-black uppercase text-gray-500 dark:text-gray-400 mb-1.5">Mobile Money Phone Number</label>
                            <input type="tel" 
                                   inputmode="numeric"
                                   maxlength="15"
                                   x-model="momoPhone" 
                                   @input="momoPhone = momoPhone.replace(/\D/g, '')"
                                   @keypress="if (!/[0-9]/.test($event.key) && $event.key.length === 1 && !$event.ctrlKey && !$event.metaKey) $event.preventDefault();"
                                   @paste="setTimeout(() => { momoPhone = momoPhone.replace(/\D/g, ''); }, 0)"
                                   placeholder="024XXXXXXX (7 to 15 digits only)"
                                   class="w-full px-4 py-3 bg-gray-50 dark:bg-[#222] border border-gray-200 dark:border-white/10 rounded-xl text-xs font-bold text-gray-900 dark:text-white focus:ring-2 focus:ring-emerald-500">
                            <p class="text-[11px] text-gray-400 mt-1">A payment authorization prompt will be sent to this phone upon booking (7–15 digits).</p>
                        </div>
                    </div>
                    @endif
                </div>
                <div class="p-4 bg-gray-50 dark:bg-[#111] border-t border-gray-100 dark:border-white/10 shrink-0">
                    @if($anetActive)
                    <template x-if="paymentStep === 'anet_form'">
                        <button type="button" 
                                @click="saveAnetCardFromForm();" 
                                class="w-full py-4 bg-[#002C6C] hover:bg-[#001f4d] text-white font-black text-base rounded-2xl shadow-xl transition-all flex items-center justify-center gap-2 active:scale-[0.99] cursor-pointer">
                            <span>Save &amp; Use Authorize.Net Card</span>
                        </button>
                    </template>
                    @endif

                    @if($stripeActive)
                    <template x-if="paymentStep === 'card_form'">
                        <button type="button" 
                                @click="saveCardFromForm();" 
                                class="w-full py-4 bg-black dark:bg-white text-white dark:text-black font-black text-base rounded-2xl shadow-xl hover:opacity-90 transition-all flex items-center justify-center gap-2 active:scale-[0.99] cursor-pointer">
                            <span>Save &amp; Use Card</span>
                        </button>
                    </template>
                    @endif

                    @if($momoActive)
                    <template x-if="paymentStep === 'momo_form'">
                        <button type="button" 
                                @click="confirmMomoInModal();" 
                                class="w-full py-4 bg-emerald-600 hover:bg-emerald-700 text-white font-black text-base rounded-2xl shadow-xl transition-all flex items-center justify-center gap-2 active:scale-[0.99] cursor-pointer">
                            <span>Use Mobile Money</span>
                        </button>
                    </template>
                    @endif

                    <template x-if="paymentStep === 'select'">
                        <button type="button" 
                                @click="paymentModal = false; paymentStep = 'select';" 
                                class="w-full py-4 bg-black dark:bg-white text-white dark:text-black font-black text-base rounded-2xl shadow-xl hover:opacity-90 transition-all active:scale-[0.99] cursor-pointer">
                            Done
                        </button>
                    </template>
                </div>
            </div>
        </div>

        <!-- Saved Location Setup / Edit Modal (Teleported to Body) -->
        <template x-teleport="body">
            <div x-show="showSavedLocationModal" 
                 x-transition.opacity
                 style="display: none;"
                 class="fixed inset-0 z-[9999999] flex items-center justify-center p-4 bg-black/70 backdrop-blur-md">
                <div @click.outside="showSavedLocationModal = false" class="bg-white dark:bg-[#181818] rounded-3xl border border-gray-200 dark:border-white/10 shadow-2xl max-w-md w-full p-6 space-y-4 relative z-[99999999]">
                    <div class="flex items-center justify-between border-b border-gray-100 dark:border-white/10 pb-3">
                        <h3 class="font-extrabold text-base text-gray-900 dark:text-white flex items-center gap-2">
                            <span x-text="editingLabel === 'home' ? '🏠' : '🏢'"></span>
                            <span x-text="(savedLocations[editingLabel] ? 'Edit ' : 'Set ') + (editingLabel === 'home' ? 'Home' : 'Office') + ' Address'"></span>
                        </h3>
                        <button type="button" @click="showSavedLocationModal = false" class="p-1 text-gray-400 hover:text-gray-600 font-bold text-sm">✕</button>
                    </div>

                    <p class="text-xs text-gray-500 dark:text-gray-400">Search and select your <span x-text="editingLabel"></span> address. It will be saved to your profile for 1-tap booking.</p>

                    <div class="relative space-y-2">
                        <label class="block text-xs font-bold text-gray-700 dark:text-gray-300">Address Search</label>
                        <div class="relative">
                            <input type="text" 
                                   x-model="modalTempLocation.location"
                                   @input.debounce.300ms="searchModalLocation()"
                                   @focus="if(modalSuggestions.length > 0) showModalSuggestions = true"
                                   placeholder="Search address, city, landmark..." 
                                   class="w-full pl-9 pr-8 py-3 bg-gray-50 dark:bg-[#222] border rounded-xl text-xs font-bold text-gray-900 dark:text-white transition-colors"
                                   :class="modalTempLocation.isSelected ? 'border-emerald-500 ring-1 ring-emerald-500/30' : 'border-gray-200 dark:border-white/10'">
                            <span class="absolute left-3 top-3.5 text-amber-500">📍</span>
                            <span x-show="modalTempLocation.isSelected" class="absolute right-3 top-3.5 text-emerald-500 font-bold text-xs" title="Verified Location">✓</span>
                        </div>

                        <!-- Suggestions Dropdown -->
                        <div x-show="showModalSuggestions && modalSuggestions.length > 0" 
                             @click.away="showModalSuggestions = false"
                             class="bg-white dark:bg-[#1a1a1a] border border-gray-200 dark:border-white/10 rounded-xl shadow-xl max-h-48 overflow-y-auto divide-y divide-gray-100 dark:divide-white/5">
                            <template x-for="item in modalSuggestions" :key="item.place_id || item.description">
                                <button type="button" @click="selectModalSuggestion(item)" class="w-full text-left px-3.5 py-2.5 hover:bg-gray-50 dark:hover:bg-[#222] transition-colors flex items-start gap-2.5">
                                    <span class="text-amber-500 text-xs shrink-0 mt-0.5">📍</span>
                                    <div class="min-w-0 flex-1">
                                        <span class="font-extrabold block text-xs truncate" x-text="item.main_text || item.description"></span>
                                        <span class="block text-[10px] text-gray-500 truncate" x-text="item.secondary_text || item.description"></span>
                                    </div>
                                </button>
                            </template>
                        </div>

                        <!-- Verified Badge -->
                        <div x-show="modalTempLocation.isSelected" class="flex items-center gap-1.5 p-2.5 bg-emerald-50 dark:bg-emerald-950/40 border border-emerald-200 dark:border-emerald-800/40 rounded-xl text-xs font-extrabold text-emerald-700 dark:text-emerald-300">
                            <span class="text-emerald-500 shrink-0">✓ Verified:</span>
                            <span class="truncate" x-text="modalTempLocation.location"></span>
                        </div>
                    </div>

                    <div class="flex justify-end gap-2 pt-3 border-t border-gray-100 dark:border-white/10">
                        <button type="button" @click="showSavedLocationModal = false" class="px-4 py-2.5 rounded-xl bg-gray-100 dark:bg-[#222] text-gray-700 dark:text-gray-300 font-bold text-xs">Cancel</button>
                        <button type="button" @click="saveLocationFromModal()" :disabled="!modalTempLocation.isSelected" class="px-5 py-2.5 rounded-xl bg-black dark:bg-white text-white dark:text-black hover:opacity-90 disabled:opacity-40 font-extrabold text-xs shadow-md transition-all cursor-pointer">Save & Apply</button>
                    </div>
                </div>
            </div>
        </template>
        
        <!-- In-App Error Notification Modal (Teleported to Body) -->
        <template x-teleport="body">
            <div x-show="errorMessageModal.show" 
                 x-transition.opacity
                 style="display: none;" 
                 class="fixed inset-0 z-[99999999] flex items-center justify-center p-4 bg-black/70 backdrop-blur-md">
                <div @click.outside="closeAppErrorModal()" 
                     class="bg-white dark:bg-[#1a1a1a] rounded-3xl border border-gray-200 dark:border-white/10 shadow-2xl max-w-sm w-full p-6 text-center space-y-4">
                    <div class="w-14 h-14 mx-auto rounded-2xl bg-amber-500/10 border border-amber-500/30 flex items-center justify-center text-amber-500 text-2xl shadow-inner">
                        ⚠️
                    </div>
                    <div>
                        <h3 class="text-base font-black text-gray-900 dark:text-white" x-text="errorMessageModal.title || 'Notice'"></h3>
                        <p class="text-xs text-gray-600 dark:text-gray-300 font-medium mt-2 leading-relaxed" x-text="errorMessageModal.message"></p>
                    </div>
                    <button type="button" 
                            @click="closeAppErrorModal()" 
                            class="w-full py-3 bg-amber-500 hover:bg-amber-600 text-gray-950 font-black text-xs uppercase tracking-wider rounded-xl transition-all shadow-md active:scale-[0.99] cursor-pointer">
                        Understood
                    </button>
                </div>
            </div>
        </template>
    </main>

    <script>
        document.addEventListener('alpine:init', () => {
            Alpine.data('rideBooking', () => ({
                bookingStep: 'find_trip', // 'find_trip', 'choose_ride', 'confirm_ride', 'finding_driver', 'driver_assigned', 'completed'
                vehicle_type: 'Economy',
                backup_chauffeur_enabled: true,
                schedule_type: 'now',
                pickup: '',
                pickupLat: null,
                pickupLng: null,
                pickupSuggestions: [],
                showPickupSuggestions: false,

                dropoff: '',
                dropoffLat: null,
                dropoffLng: null,
                dropoffSuggestions: [],
                showDropoffSuggestions: false,

                phone: '{{ auth()->user()->phone ?? "" }}',
                phoneError: '',
                stops: [],
                estimatedDistanceKm: 10.0,
                estimatedDurationMin: 15,
                currencySymbol: '{{ $currentCurrencySymbol ?? "$" }}',
                currencyCode: '{{ $currentCurrencyCode ?? "USD" }}',
                @php
                    $sym = $currentCurrencySymbol ?? '$';
                    $countryCode = $currentPricing?->country_code ?? 'USA';
                    $isGhana = strtoupper(trim($countryCode)) === 'GHA'
                        || strtoupper(trim($currentCurrencyCode ?? '')) === 'GHS'
                        || ($currentCurrencySymbol ?? '') === 'GH₵'
                        || request('country') === 'GHA'
                        || request('country') === 'Ghana';

                    $ghanaSurge = (float) ($isGhana ? (\App\Services\PricingService::getGhanaSurgeInfo()['multiplier'] ?? 1.0) : 1.0);

                    // Unified country pricing matrix directly from DB (Ghana PDF matrix, custom country tiers, or native country_pricings base and km rates)
                    $pricingMatrix = \App\Models\CountryPricing::getPricingMatrixForCountry($countryCode);

                    $formattedCats = collect($pricingMatrix)->values()->map(function ($tier, $idx) use ($sym, $ghanaSurge, $isGhana) {
                        $base = (float) $tier['base_fare'];
                        $perKm = (float) $tier['per_km_rate'];
                        $perMin = (float) ($tier['per_minute_rate'] ?? 0.25);
                        $min = (float) $tier['minimum_fare'];
                        $mult = (float) ($tier['multiplier'] ?? 1.0);
                        $subtotal = ($base + (10 * $perKm) + (15 * $perMin)) * $mult;
                        $totalEst = round(max($min, $subtotal * ($isGhana ? $ghanaSurge : 1.0)), 0);
                        return [
                            'id' => $tier['slug'] ?? $tier['category_key'] ?? ('tier_' . $idx),
                            'name' => $tier['name'],
                            'icon' => $tier['icon'] ?? '🚗',
                            'capacity' => $tier['capacity'] ?? '1–4 seats',
                            'eta_minutes' => 3 + ($idx * 2),
                            'multiplier' => $mult,
                            'base_fare' => round($base, 0),
                            'per_km_rate' => round($perKm, 0),
                            'minimum_fare' => round($min, 0),
                            'per_minute_rate' => round($perMin, 0),
                            'fare' => $totalEst,
                            'fare_formatted' => $sym . number_format($totalEst, 0),
                            'description' => $tier['description'] ?? '',
                            'target' => $tier['target'] ?? '',
                        ];
                    })->toArray();

                    $firstCat = !empty($formattedCats) ? $formattedCats[0] : null;
                    $initialBase = round((float) ($firstCat['base_fare'] ?? ($currentPricing?->ride_base_fare ?? 5.00)), 0);
                    $initialPerKm = round((float) ($firstCat['per_km_rate'] ?? ($currentPricing?->ride_per_km_rate ?? 1.50)), 0);
                    $initialPerMin = round((float) ($firstCat['per_minute_rate'] ?? ($currentPricing?->ride_per_minute_rate ?? 0.25)), 0);
                    $initialMinFare = round((float) ($firstCat['minimum_fare'] ?? ($currentPricing?->ride_minimum_fare ?? 10.00)), 0);
                    $initialDistFare = round(10.0 * $initialPerKm, 0);
                    $initialDurFare = round(15.0 * $initialPerMin, 0);
                    $initialSub = $initialBase + $initialDistFare + $initialDurFare;
                    $initialSurged = round(max($initialMinFare, $initialSub * ($isGhana ? ($ghanaSurge ?? 1.0) : 1.0)), 0);
                    $initialTax = round($initialSurged * 0.05, 0);
                    $initialGrand = round($initialSurged + $initialTax, 0);
                    $initialVehicleName = $firstCat['name'] ?? 'Economy';
                    $initialFareFormatted = $firstCat['fare_formatted'] ?? ($sym . number_format($initialGrand, 0));
                @endphp
                surgeMultiplier: {{ (float) ($isGhana ? (\App\Services\PricingService::getGhanaSurgeInfo()['multiplier'] ?? 1.0) : 1.0) }},
                countryPricing: {
                    base_fare: {{ $initialBase }},
                    per_km: {{ $initialPerKm }},
                    per_minute: {{ $initialPerMin }},
                    minimum_fare: {{ $initialMinFare }}
                },
                categories: {!! json_encode($formattedCats) !!},
                fareBreakdown: { 
                    base_fare: {{ $initialBase }}, 
                    distance_fare: {{ $initialDistFare }}, 
                    stops_fee: 0.00, 
                    tax: {{ $initialTax }}, 
                    grand_total: {{ $initialGrand }} 
                },

                paymentModal: false,
                paymentStep: 'select',
                paymentMethod: '{{ $defaultGateway }}',
                anetCard: { number: '', expiry: '', cvv: '', name: '', zip: '', brand: 'visa', last4: '' },
                riderType: 'me',
                showScheduleDropdown: false,
                showRiderDropdown: false,
                scheduledDate: '',
                minScheduleDate: '',
                maxScheduleDate: '',
                scheduledTime: '',
                errorMessageModal: {
                    show: false,
                    title: '',
                    message: ''
                },
                showAppErrorModal(title, message) {
                    this.errorMessageModal = {
                        show: true,
                        title: title || 'Notice',
                        message: message || ''
                    };
                },
                closeAppErrorModal() {
                    this.errorMessageModal.show = false;
                },
                riderName: '',
                riderPhone: '',
                savedCards: [],
                selectedCard: null,
                selectedFare: '$28.50',
                isSavingCard: false,
                isLoggedIn: {{ auth()->check() ? 'true' : 'false' }},
                savedLocations: { home: null, office: null },
                showSavedLocationModal: false,
                editingLabel: 'home',
                modalTempLocation: { location: '', lat: null, lng: null, place_id: null, isSelected: false },
                modalSuggestions: [],
                showModalSuggestions: false,
                currentRideId: null,
                pollTimer: null,
                countdownInterval: null,
                remainingSeconds: 300,
                waitingMinutes: 5,
                cancelReason: '',
                driverName: '',
                driverPlate: '',
                driverModel: '',
                driverPhone: '',
                driverEmail: '',
                driverWhatsapp: '',
                contactToastMessage: '',
                showContactToast: false,
                copiedDriverPhone: false,
                driverLat: null,
                driverLng: null,
                rideLifecycleStatus: '',
                liveEta: null,
                etaMinutes: null,
                etaArrivalTime: '',
                etaText: '',
                etaDistanceKm: null,
                etaDistanceText: '',
                badgeTitle: '',
                badgeSubtitle: '',
                isMovingToPickup: false,
                isTripInProgress: false,
                momoPhone: '{{ auth()->user()->phone ?? "" }}',
                momoNetwork: 'MTN',
                isAuthorizingPayment: false,
                userLat: null,
                userLng: null,
                userAccuracy: null,
                isDetectingLocation: false,
                locationAccuracyText: '',
                dropoffAccuracyText: '',
                mapPinMode: 'pickup', // 'pickup' | 'dropoff'
                pickupManuallySet: false,
                pickupReverseSeq: 0,
                dropoffReverseSeq: 0,
                startPin: '',
                pinCopied: false,
                copiedTrackingLink: false,

                activatePinMode(mode) {
                    if (this.bookingStep !== 'find_trip') return;
                    this.mapPinMode = mode === 'dropoff' ? 'dropoff' : 'pickup';
                    this.showPickupSuggestions = false;
                    this.showDropoffSuggestions = false;
                    window.dispatchEvent(new CustomEvent('map-pin-mode-changed', {
                        detail: { mode: this.mapPinMode }
                    }));
                    if (window.innerWidth < 768) {
                        const mapEl = document.getElementById('map');
                        if (mapEl) mapEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                },

                fitMapToRoute() {
                    window.dispatchEvent(new CustomEvent('fit-ride-map'));
                },

                copyStartPin() {
                    if (!this.startPin) return;
                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        navigator.clipboard.writeText(this.startPin).then(() => {
                            this.pinCopied = true;
                            setTimeout(() => { this.pinCopied = false; }, 2500);
                        }).catch(() => {
                            this.fallbackCopyTrackingLink(this.startPin);
                        });
                    } else {
                        this.fallbackCopyTrackingLink(this.startPin);
                    }
                },

                get trackingUrl() {
                    return this.currentRideId ? `${window.location.origin}/ride/track/${this.currentRideId}` : '';
                },

                copyTrackingLink() {
                    if (!this.trackingUrl) return;
                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        navigator.clipboard.writeText(this.trackingUrl).then(() => {
                            this.copiedTrackingLink = true;
                            setTimeout(() => { this.copiedTrackingLink = false; }, 3500);
                        }).catch(() => {
                            this.fallbackCopyTrackingLink(this.trackingUrl);
                        });
                    } else {
                        this.fallbackCopyTrackingLink(this.trackingUrl);
                    }
                },

                fallbackCopyTrackingLink(text) {
                    const el = document.createElement('textarea');
                    el.value = text;
                    el.setAttribute('readonly', '');
                    el.style.position = 'absolute';
                    el.style.left = '-9999px';
                    document.body.appendChild(el);
                    el.select();
                    try {
                        document.execCommand('copy');
                        this.copiedTrackingLink = true;
                        setTimeout(() => { this.copiedTrackingLink = false; }, 3500);
                    } catch(e) {}
                    document.body.removeChild(el);
                },

                shareTripWhatsapp() {
                    if (!this.trackingUrl) return;
                    const msg = encodeURIComponent(`Track my RideMyCars ride in real time: ${this.trackingUrl}`);
                    window.open(`https://api.whatsapp.com/send?text=${msg}`, '_blank');
                },

                startCountdown() {
                    if (this.countdownInterval) clearInterval(this.countdownInterval);
                    this.countdownInterval = setInterval(() => {
                        if (['driver_assigned', 'en_route', 'arrived', 'in_progress', 'completed'].includes(this.bookingStep)) {
                            clearInterval(this.countdownInterval);
                            return;
                        }
                        if (this.remainingSeconds > 0) {
                            this.remainingSeconds--;
                        } else {
                            clearInterval(this.countdownInterval);
                            if (this.pollTimer) clearInterval(this.pollTimer);
                            this.cancelReason = 'No nearby driver accepted your ride within the waiting period.';
                            this.bookingStep = 'cancelled';
                        }
                    }, 1000);
                },

                get countdownFormatted() {
                    const total = Math.max(0, this.remainingSeconds);
                    const mins = Math.floor(total / 60);
                    const secs = total % 60;
                    return `${String(mins).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;
                },

                resetBookingForm() {
                    if (this.pollTimer) clearInterval(this.pollTimer);
                    if (this.countdownInterval) clearInterval(this.countdownInterval);
                    this.currentRideId = null;
                    this.startPin = '';
                    this.driverLat = null;
                    this.driverLng = null;
                    localStorage.removeItem('rmc_active_ride_id');
                    this.cancelReason = '';
                    this.bookingStep = 'find_trip';
                    window.dispatchEvent(new CustomEvent('clear-live-tracking'));
                    this.updateMapRoute();
                },

                async init() {
                    if (this.categories && this.categories.length > 0) {
                        this.vehicle_type = this.categories[0].name;
                        this.selectedFare = this.categories[0].fare_formatted;
                    }
                    this.fetchSavedLocations();
                    this.fetchSavedCards();
                    this.initScheduleDefaults();
                    this.bindMapPinListeners();

                    const resumed = await this.checkForActiveRide();
                    if (!resumed) {
                        this.initUserLocation();
                    }

                    window.addEventListener('resume-ride-map', (evt) => {
                        const rId = evt?.detail?.rideId;
                        if (rId) {
                            this.checkForActiveRide(rId);
                        }
                    });
                },

                selectCategory(cat) {
                    this.vehicle_type = cat.name;
                    this.selectedFare = cat.fare_formatted;
                    const base = (typeof cat.base_fare !== 'undefined' && cat.base_fare !== null) ? parseFloat(cat.base_fare) : (this.countryPricing.base_fare || 4.50);
                    const perKm = (typeof cat.per_km_rate !== 'undefined' && cat.per_km_rate !== null) ? parseFloat(cat.per_km_rate) : (this.countryPricing.per_km || 1.10);
                    const distFare = this.estimatedDistanceKm * perKm;
                    const stopsFee = this.stops.length * (base * 0.5);
                    const grandTotal = (typeof cat.fare !== 'undefined' && cat.fare !== null) ? parseFloat(cat.fare) : (parseFloat(cat.fare_formatted.replace(/[^0-9.]/g, '')) || (base + distFare));
                    this.fareBreakdown = {
                        base_fare: base,
                        distance_fare: distFare,
                        stops_fee: stopsFee,
                        tax: grandTotal * 0.05,
                        grand_total: grandTotal
                    };
                },

                async checkForActiveRide(specificRideId = null) {
                    const urlParams = new URLSearchParams(window.location.search);
                    const resumeId = specificRideId || urlParams.get('resume') || localStorage.getItem('rmc_active_ride_id');
                    if (!resumeId) return false;

                    try {
                        const res = await fetch(`/api/ride/${resumeId}/status`);
                        if (res.ok) {
                            const data = await res.json();
                            if (['pending', 'accepted', 'en_route', 'arrived', 'in_progress'].includes(data.status)) {
                                this.currentRideId = resumeId;
                                localStorage.setItem('rmc_active_ride_id', resumeId);
                                this.startPin = data.start_pin || data.otp || data.pin || '';
                                if (data.pickup) this.pickup = data.pickup;
                                if (data.dropoff) this.dropoff = data.dropoff;
                                if (data.pickup_lat && data.pickup_lng) {
                                    this.pickupLat = parseFloat(data.pickup_lat);
                                    this.pickupLng = parseFloat(data.pickup_lng);
                                }
                                if (data.dropoff_lat && data.dropoff_lng) {
                                    this.dropoffLat = parseFloat(data.dropoff_lat);
                                    this.dropoffLng = parseFloat(data.dropoff_lng);
                                }
                                if (data.driver || data.driver_name || data.driver_phone) {
                                    this.driverName = (data.driver && data.driver.name) || data.driver_name || 'Driver';
                                    this.driverPlate = (data.driver && data.driver.vehicle_plate) || data.driver_plate || 'REG-8899';
                                    this.driverModel = (data.driver && data.driver.vehicle_model) || data.driver_model || 'Executive Sedan';
                                    this.driverPhone = (data.driver && data.driver.phone) || data.driver_phone || '+233598547966';
                                    this.driverEmail = (data.driver && data.driver.email) || data.driver_email || 'dispatch@ridemycars.com';
                                    this.driverWhatsapp = (data.driver && data.driver.whatsapp) || data.driver_whatsapp || ('https://wa.me/' + this.driverPhone.replace(/[^0-9]/g, ''));
                                    this.bookingStep = 'driver_assigned';
                                } else {
                                    this.remainingSeconds = typeof data.remaining_seconds === 'number' ? data.remaining_seconds : 300;
                                    this.waitingMinutes = data.waiting_time_minutes || 5;
                                    this.bookingStep = (data.status === 'pending') ? 'finding_driver' : 'driver_assigned';
                                    if (data.status === 'pending') {
                                        this.startCountdown();
                                    }
                                }
                                if (this.pickupLat && this.pickupLng) {
                                    this.updateMapRoute({ locked: true });
                                }
                                this.updateLiveTrackingState(data);
                                this.startRideStatusPolling(resumeId);
                                return true;
                            } else if (data.status === 'cancelled') {
                                this.currentRideId = null;
                                this.startPin = '';
                                this.rideLifecycleStatus = 'cancelled';
                                try {
                                    localStorage.removeItem('rmc_active_ride_id');
                                    sessionStorage.removeItem('rmc_active_ride_id');
                                } catch(e) {}
                                this.cancelReason = data.cancellation_reason || 'This ride request was cancelled.';
                                this.bookingStep = 'find_trip';
                                window.dispatchEvent(new CustomEvent('clear-live-tracking'));
                                return false;
                            } else if (data.status === 'completed') {
                                this.currentRideId = null;
                                this.startPin = '';
                                this.rideLifecycleStatus = 'completed';
                                try {
                                    localStorage.removeItem('rmc_active_ride_id');
                                    sessionStorage.removeItem('rmc_active_ride_id');
                                } catch(e) {}
                                this.bookingStep = 'find_trip';
                                window.dispatchEvent(new CustomEvent('clear-live-tracking'));
                                return false;
                            }
                        }
                    } catch(e) {}
                    return false;
                },

                updateLiveTrackingState(data) {
                    if (!data) return;
                    this.rideLifecycleStatus = data.status || '';
                    if (data.start_pin || data.otp || data.pin) {
                        this.startPin = data.start_pin || data.otp || data.pin;
                    }
                    if (data.pickup_lat && data.pickup_lng && (!this.pickupLat || !this.pickupLng)) {
                        this.pickupLat = parseFloat(data.pickup_lat);
                        this.pickupLng = parseFloat(data.pickup_lng);
                    }
                    if (data.dropoff_lat && data.dropoff_lng && (!this.dropoffLat || !this.dropoffLng)) {
                        this.dropoffLat = parseFloat(data.dropoff_lat);
                        this.dropoffLng = parseFloat(data.dropoff_lng);
                    }
                    if (data.live_eta) {
                        this.liveEta = data.live_eta;
                        this.etaMinutes = data.live_eta.eta_minutes;
                        this.etaArrivalTime = data.live_eta.eta_arrival_time;
                        this.etaText = data.live_eta.eta_text;
                        this.etaDistanceKm = data.live_eta.distance_km;
                        this.etaDistanceText = data.live_eta.distance_text;
                        this.badgeTitle = data.live_eta.badge_title;
                        this.badgeSubtitle = data.live_eta.badge_subtitle;
                        this.isMovingToPickup = !!data.live_eta.is_moving_to_pickup;
                        this.isTripInProgress = !!data.live_eta.is_trip_in_progress;
                    } else if (typeof data.eta_minutes !== 'undefined') {
                        this.etaMinutes = data.eta_minutes;
                        this.etaArrivalTime = data.eta_arrival_time || '';
                        this.etaText = data.eta_text || '';
                        this.etaDistanceKm = data.eta_distance_km || null;
                        this.etaDistanceText = data.eta_distance_text || '';
                        this.badgeTitle = data.badge_title || '';
                        this.badgeSubtitle = data.badge_subtitle || '';
                        this.isMovingToPickup = !!data.is_moving_to_pickup;
                        this.isTripInProgress = !!data.is_trip_in_progress;
                    }

                    if (data.driver_lat && data.driver_lng) {
                        this.driverLat = parseFloat(data.driver_lat);
                        this.driverLng = parseFloat(data.driver_lng);
                    } else if (data.driver && data.driver.current_lat && data.driver.current_lng) {
                        this.driverLat = parseFloat(data.driver.current_lat);
                        this.driverLng = parseFloat(data.driver.current_lng);
                    }

                    if (this.driverLat && this.driverLng) {
                        window.dispatchEvent(new CustomEvent('update-driver-live-location', {
                            detail: {
                                lat: this.driverLat,
                                lng: this.driverLng,
                                status: data.status,
                                driverName: this.driverName || 'Driver',
                                liveEta: this.liveEta,
                                pickupLat: this.pickupLat,
                                pickupLng: this.pickupLng,
                                dropoffLat: this.dropoffLat,
                                dropoffLng: this.dropoffLng,
                            }
                        }));
                    }
                },

                startRideStatusPolling(rideId) {
                    if (this.pollTimer) clearInterval(this.pollTimer);
                    this.pollTimer = setInterval(async () => {
                        try {
                            const sRes = await fetch(`/api/ride/${rideId}/status`);
                            if (sRes.ok) {
                                const sData = await sRes.json();
                                if (typeof sData.remaining_seconds === 'number' && this.bookingStep === 'finding_driver') {
                                    this.remainingSeconds = sData.remaining_seconds;
                                }
                                if (sData.status === 'completed') {
                                    clearInterval(this.pollTimer);
                                    if (this.countdownInterval) clearInterval(this.countdownInterval);
                                    this.currentRideId = null;
                                    this.startPin = '';
                                    this.rideLifecycleStatus = 'completed';
                                    try {
                                        localStorage.removeItem('rmc_active_ride_id');
                                        sessionStorage.removeItem('rmc_active_ride_id');
                                    } catch(e) {}
                                    window.dispatchEvent(new CustomEvent('clear-live-tracking'));
                                    this.bookingStep = 'completed';
                                } else if (sData.status === 'cancelled' || sData.is_expired) {
                                    clearInterval(this.pollTimer);
                                    if (this.countdownInterval) clearInterval(this.countdownInterval);
                                    this.currentRideId = null;
                                    this.startPin = '';
                                    this.rideLifecycleStatus = 'cancelled';
                                    try {
                                        localStorage.removeItem('rmc_active_ride_id');
                                        sessionStorage.removeItem('rmc_active_ride_id');
                                    } catch(e) {}
                                    this.cancelReason = sData.cancellation_reason || 'No nearby driver accepted the ride within the waiting period.';
                                    window.dispatchEvent(new CustomEvent('clear-live-tracking'));
                                    this.bookingStep = 'cancelled';
                                } else if (['accepted', 'en_route', 'arrived', 'in_progress'].includes(sData.status) || sData.driver || sData.driver_name) {
                                    if (this.countdownInterval) clearInterval(this.countdownInterval);
                                    this.driverName = (sData.driver && sData.driver.name) || sData.driver_name || this.driverName || 'Driver';
                                    this.driverPlate = (sData.driver && sData.driver.vehicle_plate) || sData.driver_plate || this.driverPlate || 'REG-8899';
                                    this.driverModel = (sData.driver && sData.driver.vehicle_model) || sData.driver_model || this.driverModel || 'Executive Sedan';
                                    this.driverPhone = (sData.driver && sData.driver.phone) || sData.driver_phone || this.driverPhone || '+233598547966';
                                    this.driverEmail = (sData.driver && sData.driver.email) || sData.driver_email || this.driverEmail || 'dispatch@ridemycars.com';
                                    this.driverWhatsapp = (sData.driver && sData.driver.whatsapp) || sData.driver_whatsapp || this.driverWhatsapp || ('https://wa.me/' + this.driverPhone.replace(/[^0-9]/g, ''));
                                    this.bookingStep = 'driver_assigned';
                                    this.updateLiveTrackingState(sData);
                                }
                            }
                        } catch(err) {}
                    }, 3000);
                },

                initScheduleDefaults() {
                    const now = new Date();
                    const yyyy = now.getFullYear();
                    const mm = String(now.getMonth() + 1).padStart(2, '0');
                    const dd = String(now.getDate()).padStart(2, '0');
                    this.scheduledDate = `${yyyy}-${mm}-${dd}`;
                    this.minScheduleDate = `${yyyy}-${mm}-${dd}`;

                    const maxDate = new Date();
                    maxDate.setDate(maxDate.getDate() + 30);
                    const maxY = maxDate.getFullYear();
                    const maxM = String(maxDate.getMonth() + 1).padStart(2, '0');
                    const maxD = String(maxDate.getDate()).padStart(2, '0');
                    this.maxScheduleDate = `${maxY}-${maxM}-${maxD}`;

                    now.setMinutes(now.getMinutes() + 30);
                    const hh = String(now.getHours()).padStart(2, '0');
                    const min = String(now.getMinutes()).padStart(2, '0');
                    this.scheduledTime = `${hh}:${min}`;
                },

                getFormattedScheduledDate() {
                    if (!this.scheduledDate || !this.scheduledTime) return 'Scheduled';
                    try {
                        const parts = this.scheduledDate.split('-');
                        if (parts.length < 3) return 'Scheduled';
                        const y = parseInt(parts[0], 10);
                        const m = parseInt(parts[1], 10);
                        const d = parseInt(parts[2], 10);
                        const tParts = this.scheduledTime.split(':');
                        const h = parseInt(tParts[0], 10) || 0;
                        const min = parseInt(tParts[1], 10) || 0;
                        const dt = new Date(y, m - 1, d, h, min);
                        const now = new Date();
                        const isToday = dt.toDateString() === now.toDateString();
                        const timeStr = dt.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
                        if (isToday) return `Today, ${timeStr}`;
                        return `${dt.toLocaleDateString([], { month: 'short', day: 'numeric' })}, ${timeStr}`;
                    } catch (e) {
                        return 'Scheduled';
                    }
                },

                toggleScheduleDropdown() {
                    this.showScheduleDropdown = !this.showScheduleDropdown;
                    if (this.showScheduleDropdown) this.showRiderDropdown = false;
                },

                toggleRiderDropdown() {
                    this.showRiderDropdown = !this.showRiderDropdown;
                    if (this.showRiderDropdown) this.showScheduleDropdown = false;
                },

                selectPickupNow() {
                    this.schedule_type = 'now';
                    this.showScheduleDropdown = false;
                },

                confirmSchedule() {
                    if (!this.scheduledDate || !this.scheduledTime) {
                        this.showAppErrorModal('Incomplete Schedule', 'Please select both a date and time.');
                        return;
                    }
                    if (this.minScheduleDate && this.scheduledDate < this.minScheduleDate) {
                        this.showAppErrorModal('Invalid Schedule Date', 'The scheduled date cannot be in the past.');
                        return;
                    }
                    if (this.maxScheduleDate && this.scheduledDate > this.maxScheduleDate) {
                        this.showAppErrorModal('Invalid Schedule Date', 'Rides can only be scheduled up to 30 days in advance.');
                        return;
                    }
                    this.schedule_type = 'later';
                    this.showScheduleDropdown = false;
                },

                selectRiderMe() {
                    this.riderType = 'me';
                    this.showRiderDropdown = false;
                },

                confirmRiderSomeoneElse() {
                    if (!this.riderName || !this.riderName.trim()) {
                        this.showAppErrorModal('Missing Passenger Name', "Please enter the passenger's name.");
                        return;
                    }
                    const cleanPhone = (this.riderPhone || '').replace(/\D/g, '');
                    if (!cleanPhone || cleanPhone.length < 7 || cleanPhone.length > 15) {
                        this.showAppErrorModal('Invalid Passenger Phone', "Please enter a valid passenger phone number (7 to 15 digits).");
                        return;
                    }
                    this.riderType = 'someone_else';
                    this.showRiderDropdown = false;
                },

                bindMapPinListeners() {
                    window.addEventListener('map-clicked', async (e) => {
                        if (this.bookingStep !== 'find_trip') return;
                        if (this.mapPinMode === 'dropoff') {
                            await this.setDropoffFromCoordinates(e.detail.lat, e.detail.lng, 'Destination pinned on map', { preserveZoom: true });
                        } else {
                            await this.setPickupFromCoordinates(e.detail.lat, e.detail.lng, 'Pickup pinned on map', { manual: true, preserveZoom: true });
                        }
                    });

                    window.addEventListener('map-pickup-dragged', async (e) => {
                        if (this.bookingStep !== 'find_trip') return;
                        await this.setPickupFromCoordinates(e.detail.lat, e.detail.lng, 'Pickup pin adjusted', { manual: true, preserveZoom: true });
                    });

                    window.addEventListener('map-dropoff-dragged', async (e) => {
                        if (this.bookingStep !== 'find_trip') return;
                        await this.setDropoffFromCoordinates(e.detail.lat, e.detail.lng, 'Destination pin adjusted', { preserveZoom: true });
                    });
                },

                initUserLocation() {
                    // Detect location automatically on load (GPS with fast IP fallback)
                    let locatedOnLoad = false;
                    const fallbackIpOnLoad = async () => {
                        if (locatedOnLoad || this.currentRideId || this.bookingStep !== 'find_trip') return;
                        try {
                            let lat = null, lng = null, cityName = 'Network';
                            try {
                                const ipRes = await fetch('https://get.geojs.io/v1/ip/geo.json', { cache: 'no-store' });
                                if (ipRes.ok) {
                                    const ipData = await ipRes.json();
                                    lat = parseFloat(ipData.latitude);
                                    lng = parseFloat(ipData.longitude);
                                    cityName = ipData.city || 'Network';
                                }
                            } catch (e1) {}

                            if (isNaN(lat) || isNaN(lng) || !lat) {
                                try {
                                    const ipRes2 = await fetch('https://ipapi.co/json/');
                                    if (ipRes2.ok) {
                                        const ipData2 = await ipRes2.json();
                                        lat = parseFloat(ipData2.latitude);
                                        lng = parseFloat(ipData2.longitude);
                                        cityName = ipData2.city || 'Network';
                                    }
                                } catch (e2) {}
                            }

                            if (!isNaN(lat) && !isNaN(lng) && lat && !locatedOnLoad && !this.currentRideId && this.bookingStep === 'find_trip') {
                                locatedOnLoad = true;
                                this.userLat = lat;
                                this.userLng = lng;
                                this.userAccuracy = 5000;
                                window.dispatchEvent(new CustomEvent('map-user-located', {
                                    detail: { lat, lng, accuracy: 5000, flyTo: false }
                                }));
                                if (!this.pickupManuallySet && (!this.pickup || this.pickup.trim() === '')) {
                                    await this.setPickupFromCoordinates(lat, lng, `Approximate location (${cityName})`, { manual: false });
                                }
                            }
                        } catch (e) {
                            console.warn('IP fallback failed on load:', e);
                        }
                    };

                    if (navigator.geolocation) {
                        // Fetch fast IP in parallel so map centers right away
                        fallbackIpOnLoad();

                        navigator.geolocation.getCurrentPosition(
                            async (pos) => {
                                if (this.currentRideId || this.bookingStep !== 'find_trip') return;
                                locatedOnLoad = true;
                                const lat = pos.coords.latitude;
                                const lng = pos.coords.longitude;
                                const accuracy = Math.round(pos.coords.accuracy || 15);
                                this.userLat = lat;
                                this.userLng = lng;
                                this.userAccuracy = accuracy;

                                if (this.pickupManuallySet) return;

                                window.dispatchEvent(new CustomEvent('map-user-located', {
                                    detail: { lat, lng, accuracy, flyTo: true }
                                }));

                                await this.setPickupFromCoordinates(lat, lng, `GPS Accurate (±${accuracy}m)`, { manual: false });
                            },
                            async (err) => {
                                console.warn('Browser GPS not available on load, using IP fallback:', err);
                                fallbackIpOnLoad();
                            },
                            { enableHighAccuracy: true, timeout: 8000, maximumAge: 60000 }
                        );
                    } else {
                        fallbackIpOnLoad();
                    }
                },

                async useCurrentLocation() {
                    if (!navigator.geolocation) {
                        this.showAppErrorModal('Geolocation Not Supported', 'Geolocation is not supported by your browser.');
                        return;
                    }
                    this.isDetectingLocation = true;
                    this.locationAccuracyText = 'Locating exact GPS...';

                    const getPos = () => new Promise((resolve, reject) => {
                        navigator.geolocation.getCurrentPosition(resolve, reject, {
                            enableHighAccuracy: true,
                            timeout: 12000,
                            maximumAge: 0
                        });
                    });

                    try {
                        let lat, lng, accuracy;
                        try {
                            const pos = await getPos();
                            lat = pos.coords.latitude;
                            lng = pos.coords.longitude;
                            accuracy = Math.round(pos.coords.accuracy || 10);
                            this.userLat = lat;
                            this.userLng = lng;
                            this.userAccuracy = accuracy;
                            this.locationAccuracyText = `GPS Accurate (±${accuracy}m)`;
                        } catch (gpsErr) {
                            console.warn('High accuracy GPS error, trying network IP:', gpsErr);
                            const ipRes = await fetch('https://get.geojs.io/v1/ip/geo.json');
                            if (ipRes.ok) {
                                const ipData = await ipRes.json();
                                lat = parseFloat(ipData.latitude);
                                lng = parseFloat(ipData.longitude);
                                accuracy = 3000;
                                this.userLat = lat;
                                this.userLng = lng;
                                this.userAccuracy = accuracy;
                                this.locationAccuracyText = `Approximate location (${ipData.city || 'Network'})`;
                            } else {
                                throw gpsErr;
                            }
                        }

                        window.dispatchEvent(new CustomEvent('map-user-located', {
                            detail: { lat, lng, accuracy, flyTo: true }
                        }));

                        await this.setPickupFromCoordinates(lat, lng, this.locationAccuracyText);
                    } catch (err) {
                        console.error('Locate error:', err);
                        this.showAppErrorModal('Location Failed', 'Could not determine your exact location. Please allow browser location permissions or click on the map to place your pin.');
                        this.locationAccuracyText = '';
                    } finally {
                        this.isDetectingLocation = false;
                    }
                },

                async setPickupFromCoordinates(lat, lng, accuracyText = 'Selected on map', options = {}) {
                    const numLat = parseFloat(lat);
                    const numLng = parseFloat(lng);
                    if (isNaN(numLat) || isNaN(numLng)) return;

                    this.pickupLat = numLat;
                    this.pickupLng = numLng;
                    if (options.manual !== false) {
                        this.pickupManuallySet = true;
                    }
                    this.locationAccuracyText = accuracyText;
                    this.showPickupSuggestions = false;
                    if (!this.pickup || this.pickup.trim() === '') {
                        this.pickup = 'Locating pickup address...';
                    }

                    // Render pin immediately (0ms latency) before reverse geocoding completes
                    this.updateMapRoute({ preserveZoom: !!options.preserveZoom });

                    const seq = ++this.pickupReverseSeq;
                    try {
                        const res = await fetch(`/api/places/reverse?lat=${numLat}&lng=${numLng}`);
                        if (seq !== this.pickupReverseSeq) return;
                        if (res.ok) {
                            const data = await res.json();
                            if (seq !== this.pickupReverseSeq) return;
                            if (data.success && data.place) {
                                this.pickup = data.place.formatted_address || data.place.name || `${numLat.toFixed(5)}, ${numLng.toFixed(5)}`;
                            } else {
                                this.pickup = `${numLat.toFixed(5)}, ${numLng.toFixed(5)}`;
                            }
                        } else {
                            this.pickup = `${numLat.toFixed(5)}, ${numLng.toFixed(5)}`;
                        }
                    } catch (e) {
                        if (seq !== this.pickupReverseSeq) return;
                        this.pickup = `${numLat.toFixed(5)}, ${numLng.toFixed(5)}`;
                    }
                },

                async setDropoffFromCoordinates(lat, lng, accuracyText = 'Destination pinned on map', options = {}) {
                    const numLat = parseFloat(lat);
                    const numLng = parseFloat(lng);
                    if (isNaN(numLat) || isNaN(numLng)) return;

                    this.dropoffLat = numLat;
                    this.dropoffLng = numLng;
                    this.dropoffAccuracyText = accuracyText;
                    this.showDropoffSuggestions = false;
                    if (!this.dropoff || this.dropoff.trim() === '') {
                        this.dropoff = 'Locating destination address...';
                    }

                    // Render pin immediately (0ms latency) before reverse geocoding completes
                    this.updateMapRoute({ preserveZoom: !!options.preserveZoom });

                    const seq = ++this.dropoffReverseSeq;
                    try {
                        const res = await fetch(`/api/places/reverse?lat=${numLat}&lng=${numLng}`);
                        if (seq !== this.dropoffReverseSeq) return;
                        if (res.ok) {
                            const data = await res.json();
                            if (seq !== this.dropoffReverseSeq) return;
                            if (data.success && data.place) {
                                this.dropoff = data.place.formatted_address || data.place.name || `${numLat.toFixed(5)}, ${numLng.toFixed(5)}`;
                            } else {
                                this.dropoff = `${numLat.toFixed(5)}, ${numLng.toFixed(5)}`;
                            }
                        } else {
                            this.dropoff = `${numLat.toFixed(5)}, ${numLng.toFixed(5)}`;
                        }
                    } catch (e) {
                        if (seq !== this.dropoffReverseSeq) return;
                        this.dropoff = `${numLat.toFixed(5)}, ${numLng.toFixed(5)}`;
                    }
                },

                onPickupInput() {
                    this.pickupManuallySet = true;
                    if (this.pickupLat !== null || this.pickupLng !== null) {
                        this.pickupLat = null;
                        this.pickupLng = null;
                        this.locationAccuracyText = '';
                        this.updateMapRoute();
                    }
                    this.searchPickupLocation();
                },

                async searchPickupLocation() {
                    this.pickupLat = null;
                    this.pickupLng = null;
                    this.locationAccuracyText = '';
                    if (!this.pickup || this.pickup.trim().length < 2) {
                        this.pickupSuggestions = [];
                        this.showPickupSuggestions = false;
                        return;
                    }
                    try {
                        const biasLat = this.userLat || '';
                        const biasLng = this.userLng || '';
                        const res = await fetch(`/api/places/autocomplete?input=${encodeURIComponent(this.pickup.trim())}&lat=${biasLat}&lng=${biasLng}`);
                        if (res.ok) {
                            const data = await res.json();
                            this.pickupSuggestions = data.predictions || [];
                            this.showPickupSuggestions = this.pickupSuggestions.length > 0;
                        }
                    } catch (e) {
                        console.warn('Pickup search error:', e);
                    }
                },

                async autoSelectOrGeocodePickup() {
                    if (this.pickupLat && this.pickupLng) return;
                    if (this.pickupSuggestions && this.pickupSuggestions.length > 0) {
                        await this.selectPickupSuggestion(this.pickupSuggestions[0]);
                        return;
                    }
                    if (this.pickup && this.pickup.trim().length >= 2) {
                        try {
                            const res = await fetch(`/api/places/geocode?query=${encodeURIComponent(this.pickup.trim())}`);
                            if (res.ok) {
                                const data = await res.json();
                                if (data.success && data.place) {
                                    this.pickupManuallySet = true;
                                    this.pickupLat = parseFloat(data.place.lat);
                                    this.pickupLng = parseFloat(data.place.lng);
                                    this.locationAccuracyText = 'Matched address';
                                    this.showPickupSuggestions = false;
                                    this.updateMapRoute();
                                }
                            }
                        } catch (e) {}
                    }
                },

                async selectPickupSuggestion(item) {
                    this.pickup = item.main_text || item.description;
                    this.pickupManuallySet = true;
                    this.showPickupSuggestions = false;
                    this.locationAccuracyText = 'Selected from search';

                    if (item.lat && item.lng) {
                        this.pickupLat = parseFloat(item.lat);
                        this.pickupLng = parseFloat(item.lng);
                        this.updateMapRoute();
                        return;
                    }

                    if (item.place_id) {
                        try {
                            const res = await fetch(`/api/places/details?place_id=${encodeURIComponent(item.place_id)}`);
                            if (res.ok) {
                                const data = await res.json();
                                if (data.success && data.place) {
                                    this.pickupLat = parseFloat(data.place.lat);
                                    this.pickupLng = parseFloat(data.place.lng);
                                    this.pickup = data.place.formatted_address || data.place.name || this.pickup;
                                    this.updateMapRoute();
                                }
                            }
                        } catch (e) {
                            console.warn('Place details error:', e);
                        }
                    }
                },

                onDropoffInput() {
                    // Stale coordinates cleared immediately so previous destination is erased from map
                    if (this.dropoffLat !== null || this.dropoffLng !== null) {
                        this.dropoffLat = null;
                        this.dropoffLng = null;
                        this.dropoffAccuracyText = '';
                        this.updateMapRoute();
                    }
                    this.searchDropoffLocation();
                },

                async searchDropoffLocation() {
                    this.dropoffLat = null;
                    this.dropoffLng = null;
                    if (!this.dropoff || this.dropoff.trim().length < 2) {
                        this.dropoffSuggestions = [];
                        this.showDropoffSuggestions = false;
                        return;
                    }
                    try {
                        const biasLat = this.pickupLat || this.userLat || '';
                        const biasLng = this.pickupLng || this.userLng || '';
                        const res = await fetch(`/api/places/autocomplete?input=${encodeURIComponent(this.dropoff.trim())}&lat=${biasLat}&lng=${biasLng}`);
                        if (res.ok) {
                            const data = await res.json();
                            this.dropoffSuggestions = data.predictions || [];
                            this.showDropoffSuggestions = this.dropoffSuggestions.length > 0;
                        }
                    } catch (e) {
                        console.warn('Dropoff search error:', e);
                    }
                },

                async autoSelectOrGeocodeDropoff() {
                    if (this.dropoffLat && this.dropoffLng) return;
                    if (this.dropoffSuggestions && this.dropoffSuggestions.length > 0) {
                        await this.selectDropoffSuggestion(this.dropoffSuggestions[0]);
                        return;
                    }
                    if (this.dropoff && this.dropoff.trim().length >= 2) {
                        try {
                            const res = await fetch(`/api/places/geocode?query=${encodeURIComponent(this.dropoff.trim())}`);
                            if (res.ok) {
                                const data = await res.json();
                                if (data.success && data.place) {
                                    this.dropoffLat = parseFloat(data.place.lat);
                                    this.dropoffLng = parseFloat(data.place.lng);
                                    this.showDropoffSuggestions = false;
                                    this.updateMapRoute();
                                }
                            }
                        } catch (e) {}
                    }
                },

                async selectDropoffSuggestion(item) {
                    this.dropoff = item.main_text || item.description;
                    this.showDropoffSuggestions = false;

                    if (item.lat && item.lng) {
                        this.dropoffLat = parseFloat(item.lat);
                        this.dropoffLng = parseFloat(item.lng);
                        this.updateMapRoute();
                        return;
                    }

                    if (item.place_id) {
                        try {
                            const res = await fetch(`/api/places/details?place_id=${encodeURIComponent(item.place_id)}`);
                            if (res.ok) {
                                const data = await res.json();
                                if (data.success && data.place) {
                                    this.dropoffLat = parseFloat(data.place.lat);
                                    this.dropoffLng = parseFloat(data.place.lng);
                                    this.dropoff = data.place.formatted_address || data.place.name || this.dropoff;
                                    this.updateMapRoute();
                                }
                            }
                        } catch (e) {
                            console.warn('Place details error:', e);
                        }
                    }
                },

                async searchStopLocation(stop) {
                    stop.isSelected = false;
                    if (stop.lat !== null || stop.lng !== null) {
                        stop.lat = null;
                        stop.lng = null;
                        this.updateMapRoute();
                    }
                    if (!stop.location || stop.location.trim().length < 2) {
                        stop.suggestions = [];
                        stop.showSuggestions = false;
                        return;
                    }
                    try {
                        const biasLat = this.pickupLat || this.userLat || '';
                        const biasLng = this.pickupLng || this.userLng || '';
                        const res = await fetch(`/api/places/autocomplete?input=${encodeURIComponent(stop.location.trim())}&lat=${biasLat}&lng=${biasLng}`);
                        if (res.ok) {
                            const data = await res.json();
                            stop.suggestions = data.predictions || [];
                            stop.showSuggestions = stop.suggestions.length > 0;
                        }
                    } catch (e) {
                        console.warn('Stop search error:', e);
                    }
                },

                async selectStopSuggestion(stop, item) {
                    stop.location = item.main_text || item.description;
                    stop.showSuggestions = false;

                    if (item.lat && item.lng) {
                        stop.lat = parseFloat(item.lat);
                        stop.lng = parseFloat(item.lng);
                        stop.isSelected = true;
                        this.updateMapRoute();
                        return;
                    }

                    if (item.place_id) {
                        try {
                            const res = await fetch(`/api/places/details?place_id=${encodeURIComponent(item.place_id)}`);
                            if (res.ok) {
                                const data = await res.json();
                                if (data.success && data.place) {
                                    stop.lat = parseFloat(data.place.lat);
                                    stop.lng = parseFloat(data.place.lng);
                                    stop.location = data.place.formatted_address || data.place.name || stop.location;
                                    stop.isSelected = true;
                                    this.updateMapRoute();
                                }
                            }
                        } catch (e) {}
                    }
                },

                addStop() {
                    if (this.stops.length < 5) {
                        this.stops.push({
                            id: Date.now() + Math.random(),
                            location: '',
                            lat: null,
                            lng: null,
                            isSelected: false,
                            suggestions: [],
                            showSuggestions: false
                        });
                    }
                },

                removeStop(idx) {
                    this.stops.splice(idx, 1);
                    this.updateMapRoute();
                },

                updateMapRoute(options = {}) {
                    const waypoints = [];
                    if (this.pickupLat && this.pickupLng) {
                        waypoints.push({ label: 'Pickup', lat: parseFloat(this.pickupLat), lng: parseFloat(this.pickupLng), type: 'pickup' });
                    }
                    this.stops.forEach((s, i) => {
                        if (s.lat && s.lng) {
                            waypoints.push({ label: `Stop ${i + 1}`, lat: parseFloat(s.lat), lng: parseFloat(s.lng), type: 'stop' });
                        }
                    });
                    if (this.dropoffLat && this.dropoffLng) {
                        waypoints.push({ label: 'Destination', lat: parseFloat(this.dropoffLat), lng: parseFloat(this.dropoffLng), type: 'dropoff' });
                    }

                    const locked = typeof options.locked === 'boolean' ? options.locked : (this.bookingStep !== 'find_trip');
                    window.dispatchEvent(new CustomEvent('update-ride-route', {
                        detail: {
                            waypoints,
                            locked,
                            preserveZoom: !!options.preserveZoom
                        }
                    }));

                    let totalDist = 0;
                    for (let i = 0; i < waypoints.length - 1; i++) {
                        totalDist += this.calculateDistanceKm(waypoints[i].lat, waypoints[i].lng, waypoints[i+1].lat, waypoints[i+1].lng);
                    }

                    if (totalDist > 0) {
                        this.estimatedDistanceKm = totalDist;
                        this.estimatedDurationMin = Math.round((totalDist / 30) * 60) + (this.stops.length * 5);
                        
                        const surgeMult = (this.surgeMultiplier && this.surgeMultiplier > 0) ? parseFloat(this.surgeMultiplier) : 1.0;

                        this.categories.forEach(cat => {
                            const baseFare = (typeof cat.base_fare !== 'undefined' && cat.base_fare !== null) 
                                ? parseFloat(cat.base_fare) 
                                : (this.countryPricing.base_fare || 5.00);
                            const perKm = (typeof cat.per_km_rate !== 'undefined' && cat.per_km_rate !== null) 
                                ? parseFloat(cat.per_km_rate) 
                                : (this.countryPricing.per_km || 1.50);
                            const perMin = (typeof cat.per_minute_rate !== 'undefined' && cat.per_minute_rate !== null) 
                                ? parseFloat(cat.per_minute_rate) 
                                : (this.countryPricing.per_minute || 0.25);
                            const minFare = (typeof cat.minimum_fare !== 'undefined' && cat.minimum_fare !== null) 
                                ? parseFloat(cat.minimum_fare) 
                                : (this.countryPricing.minimum_fare || 7.00);
                            const mult = (typeof cat.multiplier !== 'undefined' && cat.multiplier !== null) 
                                ? parseFloat(cat.multiplier) 
                                : 1.0;

                            const distFare = totalDist * perKm;
                            const durFare = this.estimatedDurationMin * perMin;
                            const stopsFee = this.stops.length * (baseFare * 0.5);
                            const standardSub = (baseFare + distFare + durFare + stopsFee) * mult;
                            const surgedSub = standardSub * surgeMult;
                            const finalFare = Math.round(Math.max(minFare, surgedSub));

                            cat.fare_formatted = this.currencySymbol + finalFare.toFixed(0);
                            cat.fare = finalFare;
                        });

                        const selectedCat = this.categories.find(c => c.name === this.vehicle_type) || this.categories[0];
                        const defaultBase = Math.round(selectedCat ? (parseFloat(selectedCat.base_fare) || 5.0) : (this.countryPricing.base_fare || 5.0));
                        const defaultDistFare = Math.round(totalDist * (selectedCat ? (parseFloat(selectedCat.per_km_rate) || 1.5) : (this.countryPricing.per_km || 1.5)));
                        const defaultStopsFee = Math.round(this.stops.length * (defaultBase * 0.5));
                        const currentFinalFare = Math.round(selectedCat ? (selectedCat.fare || parseFloat(selectedCat.fare_formatted.replace(/[^0-9.]/g, ''))) : 20.0);

                        this.fareBreakdown = {
                            base_fare: defaultBase,
                            distance_fare: defaultDistFare,
                            stops_fee: defaultStopsFee,
                            tax: Math.round(currentFinalFare * 0.05),
                            grand_total: currentFinalFare
                        };

                        this.selectedFare = selectedCat ? selectedCat.fare_formatted : (this.currencySymbol + currentFinalFare.toFixed(0));
                    }
                },

                calculateDistanceKm(lat1, lon1, lat2, lon2) {
                    const R = 6371;
                    const dLat = (lat2 - lat1) * Math.PI / 180;
                    const dLon = (lon2 - lon1) * Math.PI / 180;
                    const a = Math.sin(dLat/2) * Math.sin(dLat/2) +
                              Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) *
                              Math.sin(dLon/2) * Math.sin(dLon/2);
                    const c = 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1-a));
                    return R * c;
                },

                async fetchSavedCards() {
                    if (!this.isLoggedIn) {
                        this.savedCards = [];
                        return;
                    }
                    try {
                        const res = await fetch('/api/payment-methods');
                        if (res.ok) {
                            const data = await res.json();
                            if (data.success && Array.isArray(data.payment_methods)) {
                                this.savedCards = data.payment_methods;
                                if (this.savedCards.length > 0 && !this.selectedCard) {
                                    this.selectedCard = this.savedCards.find(c => c.is_default) || this.savedCards[0];
                                }
                            }
                        }
                    } catch (e) {
                        console.warn('Error fetching saved cards:', e);
                    }
                },

                selectSavedCard(card) {
                    this.selectedCard = card;
                    this.paymentMethod = 'stripe';
                },

                removeSavedCard(cardId) {
                    // Instant optimistic UI removal (0ms delay)
                    this.savedCards = (this.savedCards || []).filter(c => c && c.id !== cardId);
                    if (this.selectedCard && this.selectedCard.id === cardId) {
                        this.selectedCard = this.savedCards.length > 0 ? this.savedCards[0] : null;
                    }

                    // Background API deletion
                    fetch(`/api/payment-methods/${cardId}`, {
                        method: 'DELETE',
                        headers: {
                            'X-CSRF-TOKEN': '{{ csrf_token() }}',
                            'Accept': 'application/json'
                        }
                    }).catch(e => console.warn('Background card removal notice:', e));
                },

                async fetchSavedLocations() {
                    try {
                        const res = await fetch('/api/user/saved-locations');
                        if (res.ok) {
                            const data = await res.json();
                            if (data.success && data.locations) {
                                this.savedLocations.home = data.locations.home || null;
                                this.savedLocations.office = data.locations.office || null;
                            }
                        }
                    } catch (e) {
                        console.warn('Error fetching saved locations:', e);
                    }
                },

                useSavedLocation(label) {
                    const saved = this.savedLocations[label];
                    if (saved && saved.address) {
                        if (!this.pickup) {
                            this.pickup = saved.address;
                            if (saved.latitude && saved.longitude) {
                                this.pickupLat = parseFloat(saved.latitude);
                                this.pickupLng = parseFloat(saved.longitude);
                                this.updateMapRoute();
                            }
                        } else {
                            this.dropoff = saved.address;
                            if (saved.latitude && saved.longitude) {
                                this.dropoffLat = parseFloat(saved.latitude);
                                this.dropoffLng = parseFloat(saved.longitude);
                                this.updateMapRoute();
                            }
                        }
                    } else {
                        this.openSavedLocationModal(label);
                    }
                },

                openSavedLocationModal(label) {
                    this.editingLabel = label;
                    const existing = this.savedLocations[label];
                    if (existing) {
                        this.modalTempLocation = {
                            location: existing.address || '',
                            lat: existing.latitude ? parseFloat(existing.latitude) : null,
                            lng: existing.longitude ? parseFloat(existing.longitude) : null,
                            place_id: existing.place_id || null,
                            isSelected: true
                        };
                    } else {
                        this.modalTempLocation = { location: '', lat: null, lng: null, place_id: null, isSelected: false };
                    }
                    this.modalSuggestions = [];
                    this.showModalSuggestions = false;
                    this.showSavedLocationModal = true;
                },

                async searchModalLocation() {
                    this.modalTempLocation.isSelected = false;
                    if (!this.modalTempLocation.location || this.modalTempLocation.location.trim().length < 2) {
                        this.modalSuggestions = [];
                        this.showModalSuggestions = false;
                        return;
                    }
                    try {
                        const biasLat = this.userLat || '';
                        const biasLng = this.userLng || '';
                        const res = await fetch(`/api/places/autocomplete?input=${encodeURIComponent(this.modalTempLocation.location.trim())}&lat=${biasLat}&lng=${biasLng}`);
                        if (res.ok) {
                            const data = await res.json();
                            this.modalSuggestions = data.predictions || [];
                            this.showModalSuggestions = this.modalSuggestions.length > 0;
                        }
                    } catch (e) {
                        console.warn('Modal map search error:', e);
                    }
                },

                async selectModalSuggestion(item) {
                    this.modalTempLocation.location = item.description || item.main_text;
                    this.modalTempLocation.place_id = item.place_id ? String(item.place_id) : null;
                    this.showModalSuggestions = false;

                    if (item.lat && item.lng) {
                        this.modalTempLocation.lat = parseFloat(item.lat);
                        this.modalTempLocation.lng = parseFloat(item.lng);
                        this.modalTempLocation.isSelected = true;
                        return;
                    }

                    if (item.place_id) {
                        try {
                            const res = await fetch(`/api/places/details?place_id=${encodeURIComponent(item.place_id)}`);
                            if (res.ok) {
                                const data = await res.json();
                                if (data.success && data.place) {
                                    this.modalTempLocation.lat = parseFloat(data.place.lat);
                                    this.modalTempLocation.lng = parseFloat(data.place.lng);
                                    this.modalTempLocation.location = data.place.formatted_address || data.place.name || this.modalTempLocation.location;
                                    this.modalTempLocation.isSelected = true;
                                }
                            }
                        } catch (e) {
                            console.warn('Modal details error:', e);
                        }
                    }
                },

                async saveLocationFromModal() {
                    if (!this.modalTempLocation.location || !this.modalTempLocation.isSelected) {
                        this.showAppErrorModal('Location Required', 'Please select a valid location suggestion from the dropdown.');
                        return;
                    }
                    try {
                        const csrfToken = '{{ csrf_token() }}';
                        const res = await fetch('/api/user/saved-locations', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': csrfToken,
                                'Accept': 'application/json'
                            },
                            body: JSON.stringify({
                                label: this.editingLabel,
                                address: this.modalTempLocation.location,
                                latitude: this.modalTempLocation.lat,
                                longitude: this.modalTempLocation.lng,
                                place_id: this.modalTempLocation.place_id
                            })
                        });
                        if (res.ok) {
                            const data = await res.json();
                            if (data.success && data.location) {
                                this.savedLocations[this.editingLabel] = data.location;
                                this.showSavedLocationModal = false;
                                if (!this.pickup) {
                                    this.pickup = data.location.address;
                                    this.pickupLat = data.location.latitude ? parseFloat(data.location.latitude) : null;
                                    this.pickupLng = data.location.longitude ? parseFloat(data.location.longitude) : null;
                                    this.updateMapRoute();
                                } else {
                                    this.dropoff = data.location.address;
                                    this.dropoffLat = data.location.latitude ? parseFloat(data.location.latitude) : null;
                                    this.dropoffLng = data.location.longitude ? parseFloat(data.location.longitude) : null;
                                    this.updateMapRoute();
                                }
                            }
                        }
                    } catch (e) {
                        console.error('Error saving location:', e);
                    }
                },

                confirmMomoInModal() {
                    const cleanPhone = (this.momoPhone || '').replace(/\D/g, '');
                    if (!cleanPhone || cleanPhone.length < 7 || cleanPhone.length > 15) {
                        this.showAppErrorModal('Invalid Mobile Money Number', 'Please enter a valid mobile money number (7 to 15 digits).');
                        return;
                    }
                    this.paymentMethod = 'momo';
                    this.paymentStep = 'select';
                    this.paymentModal = false;
                },

                saveCardFromForm() {
                    const cardHolder = (document.getElementById('stripe_cardholder_name_input')?.value || '').trim();
                    const cardNum = (document.getElementById('stripe_card_number_input')?.value || '').replace(/\s+/g, '');
                    const cardExpiry = (document.getElementById('stripe_card_expiry_input')?.value || '').trim();
                    const cardCvc = (document.getElementById('stripe_card_cvc_input')?.value || '').trim();
                    const cardZip = (document.getElementById('stripe_card_zip_input')?.value || '').trim();
                    const cardPhone = (document.getElementById('stripe_card_phone_input')?.value || '').replace(/\D/g, '');

                    if (!cardHolder || cardHolder.length < 2) {
                        this.showAppErrorModal('Cardholder Name Required', 'Please enter the full cardholder name as printed on the card.');
                        return;
                    }
                    if (!cardNum || !/^\d{15,19}$/.test(cardNum)) {
                        this.showAppErrorModal('Invalid Card Number', 'Please enter a valid credit or debit card number (15–19 digits).');
                        return;
                    }
                    if (!cardExpiry || !/^(0[1-9]|1[0-2])\/\d{2}$/.test(cardExpiry)) {
                        this.showAppErrorModal('Invalid Expiration Date', 'Please enter a valid card expiration date in MM/YY format.');
                        return;
                    }
                    const parts = cardExpiry.split('/');
                    const month = parseInt(parts[0], 10);
                    const year = 2000 + parseInt(parts[1], 10);
                    const now = new Date();
                    const currentYear = now.getFullYear();
                    const currentMonth = now.getMonth() + 1;
                    if (year < currentYear || (year === currentYear && month < currentMonth)) {
                        this.showAppErrorModal('Card Expired', 'The expiration date must be in the future.');
                        return;
                    }
                    if (!cardCvc || !/^\d{3,4}$/.test(cardCvc)) {
                        this.showAppErrorModal('Invalid CVC / CVV', 'Please enter a valid 3 or 4 digit security code.');
                        return;
                    }
                    if (!cardZip || cardZip.length < 3) {
                        this.showAppErrorModal('Invalid ZIP / Postal Code', 'Please enter a valid postal code.');
                        return;
                    }
                    if (!cardPhone || cardPhone.length < 7 || cardPhone.length > 15) {
                        this.showAppErrorModal('Invalid Contact Phone', 'Please enter a valid billing contact phone number (7 to 15 digits).');
                        return;
                    }

                    const last4 = cardNum.slice(-4);
                    let brand = 'visa';
                    if (/^4/.test(cardNum)) brand = 'visa';
                    else if (/^(5[1-5]|2[2-7])/.test(cardNum)) brand = 'mastercard';
                    else if (/^3[47]/.test(cardNum)) brand = 'amex';
                    else if (/^(6011|65|64[4-9])/.test(cardNum)) brand = 'discover';

                    // Instant UI update & modal close (0ms delay)
                    this.paymentMethod = 'stripe';
                    this.paymentStep = 'select';
                    this.paymentModal = false;
                    this.isSavingCard = false;

                    // Save tokenized card preference in background
                    fetch('/api/payment-methods/save-stripe', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': '{{ csrf_token() }}',
                            'Accept': 'application/json'
                        },
                        body: JSON.stringify({
                            card_brand: brand,
                            card_last4: last4,
                            expiry_month: month,
                            expiry_year: year,
                            cardholder_name: cardHolder,
                            billing_phone: cardPhone,
                            postal_code: cardZip,
                            set_default: true
                        })
                    }).then(r => r.json()).then(data => {
                        if (data && data.success && data.payment_method) {
                            if (Array.isArray(this.savedCards)) {
                                this.savedCards.unshift(data.payment_method);
                            }
                            this.selectedCard = data.payment_method;
                        }
                    }).catch(e => console.warn('Background card save notice:', e));
                },

                saveAnetCardFromForm() {
                    const cardHolder = (this.anetCard?.name || document.getElementById('anet_cardholder_name')?.value || '').trim();
                    const cardNum = (this.anetCard?.number || document.getElementById('anet_card_number')?.value || '').replace(/\s+/g, '');
                    const cardExpiry = (this.anetCard?.expiry || document.getElementById('anet_card_expiry')?.value || '').trim();
                    const cardCvc = (this.anetCard?.cvv || document.getElementById('anet_card_cvc')?.value || '').trim();

                    if (!cardHolder || cardHolder.length < 2) {
                        this.showAppErrorModal('Cardholder Name Required', 'Please enter the cardholder name as printed on the card.');
                        return;
                    }
                    if (!cardNum || !/^\d{13,19}$/.test(cardNum)) {
                        this.showAppErrorModal('Invalid Card Number', 'Please enter a valid credit or debit card number (13–19 digits).');
                        return;
                    }
                    if (!cardExpiry || !/^(0[1-9]|1[0-2])\/\d{2}$/.test(cardExpiry)) {
                        this.showAppErrorModal('Invalid Expiration Date', 'Please enter expiration date in MM/YY format.');
                        return;
                    }
                    if (!cardCvc || !/^\d{3,4}$/.test(cardCvc)) {
                        this.showAppErrorModal('Invalid Security Code', 'Please enter a valid 3 or 4 digit CVV code.');
                        return;
                    }

                    let brand = 'visa';
                    if (/^4/.test(cardNum)) brand = 'visa';
                    else if (/^(5[1-5]|2[2-7])/.test(cardNum)) brand = 'mastercard';
                    else if (/^3[47]/.test(cardNum)) brand = 'amex';
                    else if (/^(6011|65|64[4-9])/.test(cardNum)) brand = 'discover';

                    this.anetCard = {
                        name: cardHolder,
                        number: cardNum,
                        expiry: cardExpiry,
                        cvv: cardCvc,
                        brand: brand,
                        last4: cardNum.slice(-4)
                    };

                    this.paymentMethod = 'authorizenet';
                    this.paymentStep = 'select';
                    this.paymentModal = false;
                },

                getFormattedFare() {
                    if (this.selectedFare && this.selectedFare !== '') return this.selectedFare;
                    if (this.fareBreakdown && this.fareBreakdown.grand_total) {
                        return this.currencySymbol + Math.round(parseFloat(this.fareBreakdown.grand_total));
                    }
                    return this.currencySymbol + '29';
                },

                goToChooseRide() {
                    this.phoneError = '';
                    if (!this.pickup || !this.pickup.trim()) {
                        this.showAppErrorModal('Pickup Location Required', 'Please enter or pick a pickup address.');
                        return;
                    }
                    if (!this.dropoff || !this.dropoff.trim()) {
                        this.showAppErrorModal('Destination Required', 'Please enter or pick a destination address.');
                        return;
                    }
                    const cleanDigits = (this.phone || '').replace(/\D/g, '');
                    if (!this.phone || cleanDigits.length < 7 || cleanDigits.length > 15) {
                        this.phoneError = 'Please enter a valid contact phone number with 7 to 15 digits.';
                        this.showAppErrorModal('Invalid Phone Number', 'Please enter a valid contact phone number with 7 to 15 digits.');
                        const phoneInput = document.querySelector('input[name="phone_number"]');
                        if (phoneInput) phoneInput.focus();
                        return;
                    }
                    this.bookingStep = 'choose_ride';
                    this.updateMapRoute({ locked: true, preserveZoom: true });
                },
                async submitBooking() {
                    this.isAuthorizingPayment = true;
                    try {
                        const csrfToken = document.querySelector('input[name="_token"]')?.value || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
                        const res = await fetch('/ride/book', {
                            method: 'POST',
                            headers: { 
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': csrfToken 
                            },
                            body: JSON.stringify({ 
                                pickup_location: this.pickup, 
                                pickup_lat: this.pickupLat,
                                pickup_lng: this.pickupLng,
                                dropoff_location: this.dropoff, 
                                dropoff_lat: this.dropoffLat,
                                dropoff_lng: this.dropoffLng,
                                stops: this.stops.map(s => ({ location: s.location, lat: s.lat, lng: s.lng })),
                                vehicle_type: this.vehicle_type, 
                                payment_method: this.paymentMethod,
                                anet_card_number: this.anetCard?.number || null,
                                anet_card_expiry: this.anetCard?.expiry || null,
                                anet_card_cvv: this.anetCard?.cvv || null,
                                anet_card_holder: this.anetCard?.name || null,
                                phone_number: this.phone || 'N/A',
                                is_for_someone_else: this.riderType === 'someone_else',
                                passenger_phone: this.riderType === 'me' ? (this.phone || 'N/A') : (this.riderPhone || this.phone || 'N/A'),
                                passenger_name: this.riderType === 'me' ? '{{ auth()->user()->name ?? "Rider" }}' : (this.riderName || 'Someone else'),
                                schedule_type: this.schedule_type,
                                scheduled_time: this.schedule_type === 'later' ? (this.scheduledDate + ' ' + this.scheduledTime) : null,
                                pickup_date: this.schedule_type === 'later' ? this.scheduledDate : null,
                                pickup_time: this.schedule_type === 'later' ? this.scheduledTime : null,
                                country: '{{ $currentCountryCode ?? "USA" }}',
                                amount: parseFloat(String(this.selectedFare).replace(/[^0-9.]/g, '')) || (this.fareBreakdown ? this.fareBreakdown.grand_total : 28.50),
                                momo_phone: this.momoPhone,
                                momo_network: this.momoNetwork,
                                backup_chauffeur_enabled: this.backup_chauffeur_enabled ? 1 : 0
                            })
                        });

                        const data = await res.json();

                        if (!res.ok) {
                            let errorMsg = data.error || 'Could not place ride request. Please check your details.';
                            if (errorMsg.toLowerCase().includes('api key') || errorMsg.toLowerCase().includes('sk_live') || errorMsg.toLowerCase().includes('sk_test')) {
                                errorMsg = 'Card payment gateway is temporarily updating. Please select Authorize.Net (Credit/Debit Card), MoMo Pay, or Cash on drop-off.';
                            }
                            this.showAppErrorModal('Booking Error', errorMsg);
                            this.bookingStep = 'confirm_ride';
                            this.isAuthorizingPayment = false;
                            return;
                        }

                        if (data.checkout_url) {
                            window.location.href = data.checkout_url;
                            return;
                        }

                        if (data.requires_payment_hold) {
                            this.currentRideId = data.ride_id;
                            localStorage.setItem('rmc_active_ride_id', data.ride_id);

                            // If customer selected Stripe without saved card or Authorize.Net without card, redirect immediately to verify page
                            const savedCardId = this.selectedCard?.provider_payment_method_id || this.selectedCard?.id;
                            if (this.paymentMethod === 'stripe' && !savedCardId) {
                                window.location.href = data.redirect_url || ('/payment/verify-details/ride/' + data.ride_id);
                                return;
                            }
                            if (this.paymentMethod === 'authorizenet' && !this.anetCard?.number) {
                                window.location.href = data.redirect_url || ('/payment/verify-details/ride/' + data.ride_id);
                                return;
                            }

                            // Confirm payment hold to unlock driver matching
                            try {
                                const confirmRes = await fetch('/ride/confirm-hold', {
                                    method: 'POST',
                                    headers: {
                                        'Content-Type': 'application/json',
                                        'Accept': 'application/json',
                                        'X-CSRF-TOKEN': csrfToken
                                    },
                                    body: JSON.stringify({
                                        ride_id: data.ride_id,
                                        payment_method: this.paymentMethod,
                                        payment_intent_id: data.payment_intent_id,
                                        transaction_ref: data.transaction_ref,
                                        payment_method_id: savedCardId || null,
                                        card_number: this.anetCard?.number || null,
                                        expiration_date: this.anetCard?.expiry || null,
                                        card_code: this.anetCard?.cvv || null,
                                        card_holder: this.anetCard?.name || null
                                    })
                                });

                                const confirmData = await confirmRes.json();

                                // Payment hold authorized! Transition immediately to finding driver
                                if (confirmRes.ok && confirmData.success) {
                                    this.bookingStep = 'finding_driver';
                                    if (data.start_pin || confirmData.start_pin) this.startPin = data.start_pin || confirmData.start_pin;
                                    this.remainingSeconds = data.remaining_seconds || (this.waitingMinutes * 60);
                                    this.waitingMinutes = data.waiting_time_minutes || 5;
                                    this.startCountdown();
                                    this.isAuthorizingPayment = false;
                                    this.updateMapRoute({ locked: true });
                                    this.startRideStatusPolling(data.ride_id);
                                    return;
                                }

                                // If customer card entry, 3D secure, or verification is needed:
                                if (confirmData.requires_checkout || confirmData.redirect_url || data.redirect_url) {
                                    window.location.href = confirmData.redirect_url || data.redirect_url || ('/payment/verify-details/ride/' + data.ride_id);
                                    return;
                                }
                            } catch (err) {
                                console.warn('Payment hold verification notice:', err);
                            }

                            // Seamless fallback: direct to escrow checkout page
                            if (data.ride_id) {
                                window.location.href = data.redirect_url || ('/payment/verify-details/ride/' + data.ride_id);
                                return;
                            }

                            this.bookingStep = 'finding_driver';
                            if (data.start_pin) this.startPin = data.start_pin;
                            this.remainingSeconds = data.remaining_seconds || (this.waitingMinutes * 60);
                            this.waitingMinutes = data.waiting_time_minutes || 5;
                            this.startCountdown();
                            this.isAuthorizingPayment = false;
                            this.updateMapRoute({ locked: true });
                            this.startRideStatusPolling(data.ride_id);
                        } else if (data.ride_id) {
                            this.currentRideId = data.ride_id;
                            localStorage.setItem('rmc_active_ride_id', data.ride_id);
                            if (data.redirect_url) {
                                window.location.href = data.redirect_url;
                                return;
                            }
                            this.bookingStep = 'finding_driver';
                            if (data.start_pin) this.startPin = data.start_pin;
                            this.remainingSeconds = data.remaining_seconds || (this.waitingMinutes * 60);
                            this.waitingMinutes = data.waiting_time_minutes || 5;
                            this.startCountdown();
                            this.isAuthorizingPayment = false;
                            this.updateMapRoute({ locked: true });
                            this.startRideStatusPolling(data.ride_id);
                        }
                    } catch (e) {
                        this.showAppErrorModal('Network Error', 'Network error while booking ride. Please try again.');
                        this.bookingStep = 'confirm_ride';
                        this.isAuthorizingPayment = false;
                    }
                },

                cancelRide() {
                    if (this.pollTimer) clearInterval(this.pollTimer);
                    if (this.countdownInterval) clearInterval(this.countdownInterval);
                    const rideIdToCancel = this.currentRideId;
                    this.currentRideId = null;
                    this.rideLifecycleStatus = 'cancelled';
                    try {
                        localStorage.removeItem('rmc_active_ride_id');
                        sessionStorage.removeItem('rmc_active_ride_id');
                    } catch(e) {}
                    if (rideIdToCancel) {
                        const csrfToken = document.querySelector('input[name="_token"]')?.value || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
                        fetch(`/api/ride/${rideIdToCancel}/cancel`, {
                            method: 'POST',
                            headers: { 
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': csrfToken || '' 
                            },
                            body: JSON.stringify({ 
                                reason: 'Cancelled by user',
                                guest_ride_id: rideIdToCancel
                            })
                        }).catch(() => {});
                    }
                    window.dispatchEvent(new CustomEvent('active-ride-cancelled'));
                    window.dispatchEvent(new CustomEvent('clear-live-tracking'));
                    this.startPin = '';
                    this.driverLat = null;
                    this.driverLng = null;
                    this.bookingStep = 'find_trip';
                    this.updateMapRoute();
                },

                callDriverDirect(e) {
                    const phone = (this.driverPhone || '+233598547966').trim();
                    const clean = phone.replace(/[^0-9+]/g, '');
                    try {
                        if (navigator.clipboard) {
                            navigator.clipboard.writeText(clean);
                            this.copiedDriverPhone = true;
                            setTimeout(() => { this.copiedDriverPhone = false; }, 3000);
                        }
                    } catch (_) {}

                    this.contactToastMessage = `📞 Dialing ${clean} • Phone copied to clipboard!`;
                    this.showContactToast = true;
                    setTimeout(() => { this.showContactToast = false; }, 4000);

                    window.location.href = 'tel:' + clean;
                },

                emailDriverDirect(e) {
                    const email = (this.driverEmail || 'dispatch@ridemycars.com').trim();
                    try {
                        if (navigator.clipboard) {
                            navigator.clipboard.writeText(email);
                        }
                    } catch (_) {}

                    this.contactToastMessage = `✉️ Opening email to ${email} • Copied to clipboard!`;
                    this.showContactToast = true;
                    setTimeout(() => { this.showContactToast = false; }, 4000);

                    const subj = encodeURIComponent('RideMyCars Booking #' + (this.currentRideId || ''));
                    window.location.href = `mailto:${email}?subject=${subj}`;
                },

                copyDriverPhone() {
                    const phone = (this.driverPhone || '+233598547966').trim();
                    const clean = phone.replace(/[^0-9+]/g, '');
                    try {
                        if (navigator.clipboard) {
                            navigator.clipboard.writeText(clean);
                            this.copiedDriverPhone = true;
                            setTimeout(() => { this.copiedDriverPhone = false; }, 3000);
                        }
                    } catch (_) {}
                    this.contactToastMessage = `✓ Phone ${clean} copied to clipboard!`;
                    this.showContactToast = true;
                    setTimeout(() => { this.showContactToast = false; }, 3000);
                }
            }));
        });

        // Map state & dual-engine fallback management
        let currentMapEngine = 'google'; // 'google' | 'leaflet'
        let gMapInstance = null;
        let lMapInstance = null;
        let fallbackActive = false;

        let lastCenterCoords = [28.6139, 77.2090];
        let lastUserLocationData = null;
        let lastRouteWaypoints = null;
        let lastRouteOptions = { locked: false, preserveZoom: false };
        let lastLiveDriverData = null;
        let lastLiveStage = null;
        let lastDirectionsOrigin = null;
        let lastDirectionsTargetKey = null;
        let gDirectionsService = null;
        let gRouteDirectionsSeq = 0;
        let gLiveDirectionsSeq = 0;

        // Leaflet layers
        let lDriverMarkers = [];
        let lLiveDriverMarker = null;
        let lLiveTrackingPolyline = null;
        let lAccuracyCircle = null;
        let lBeaconMarker = null;
        let lRoutePolyline = null;
        let lWaypointsMarkers = [];

        // Google layers
        let gDriverMarkers = [];
        let gLiveDriverMarker = null;
        let gLiveTrackingPolyline = null;
        let gAccuracyCircle = null;
        let gBeaconMarker = null;
        let gRoutePolyline = null;
        let gWaypointsMarkers = [];

        const nearbyCarSvg = 'data:image/svg+xml;charset=UTF-8,' + encodeURIComponent(`
            <svg xmlns="http://www.w3.org/2000/svg" width="34" height="34" viewBox="0 0 34 34">
                <circle cx="17" cy="17" r="16" fill="#111827" stroke="#ffffff" stroke-width="2"/>
                <text x="17" y="21" font-size="15" text-anchor="middle" dominant-baseline="central">🚗</text>
            </svg>
        `);

        function createGooglePinSvg(emoji, color) {
            return 'data:image/svg+xml;charset=UTF-8,' + encodeURIComponent(`
                <svg xmlns="http://www.w3.org/2000/svg" width="38" height="44" viewBox="0 0 38 44">
                    <path d="M19 0C8.51 0 0 8.51 0 19c0 13.3 19 25 19 25s19-11.7 19-25C38 8.51 29.49 0 19 0z" fill="${color}" stroke="#ffffff" stroke-width="1.5"/>
                    <circle cx="19" cy="19" r="13.5" fill="#ffffff"/>
                    <text x="19" y="23" font-size="14" text-anchor="middle" dominant-baseline="central">${emoji}</text>
                </svg>
            `);
        }

        function haversineMeters(lat1, lng1, lat2, lng2) {
            const R = 6371000;
            const dLat = (lat2 - lat1) * Math.PI / 180;
            const dLng = (lng2 - lng1) * Math.PI / 180;
            const a = Math.sin(dLat / 2) * Math.sin(dLat / 2) +
                      Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) *
                      Math.sin(dLng / 2) * Math.sin(dLng / 2);
            return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
        }

        function fitGoogleBoundsCapped(bounds, padding = { top: 75, right: 65, bottom: 75, left: 65 }, maxZoom = 16) {
            if (!gMapInstance || !bounds || bounds.isEmpty()) return;
            gMapInstance.fitBounds(bounds, padding);
            google.maps.event.addListenerOnce(gMapInstance, 'bounds_changed', function() {
                if (gMapInstance && gMapInstance.getZoom() > maxZoom) {
                    gMapInstance.setZoom(maxZoom);
                }
            });
        }

        function updateNearbyDriversGoogle(centerLat, centerLng) {
            if (!gMapInstance || typeof google === 'undefined' || !google.maps) return;
            if (lastLiveDriverData || lastRouteOptions.locked) return;
            gDriverMarkers.forEach(m => m.setMap(null));
            gDriverMarkers = [];
            for (let i = 0; i < 5; i++) {
                const offsetLat = (Math.random() - 0.5) * 0.025;
                const offsetLng = (Math.random() - 0.5) * 0.025;
                const m = new google.maps.Marker({
                    position: { lat: Number(centerLat) + offsetLat, lng: Number(centerLng) + offsetLng },
                    map: gMapInstance,
                    clickable: false,
                    icon: {
                        url: nearbyCarSvg,
                        scaledSize: new google.maps.Size(34, 34),
                        anchor: new google.maps.Point(17, 17)
                    },
                    title: "Available Driver"
                });
                gDriverMarkers.push(m);
            }
        }

        function clearNearbyAndBeaconGoogle() {
            gDriverMarkers.forEach(m => m.setMap(null));
            gDriverMarkers = [];
            if (gBeaconMarker) { gBeaconMarker.setMap(null); gBeaconMarker = null; }
            if (gAccuracyCircle) { gAccuracyCircle.setMap(null); gAccuracyCircle = null; }
        }

        function clearNearbyAndBeaconLeaflet() {
            if (!lMapInstance) return;
            lDriverMarkers.forEach(m => lMapInstance.removeLayer(m));
            lDriverMarkers = [];
            if (lBeaconMarker) { lMapInstance.removeLayer(lBeaconMarker); lBeaconMarker = null; }
            if (lAccuracyCircle) { lMapInstance.removeLayer(lAccuracyCircle); lAccuracyCircle = null; }
        }

        // Function to strip out Google error dialogs from DOM
        function dismissGoogleErrorDialogs() {
            document.querySelectorAll('div').forEach(el => {
                if (el.innerText && (
                    el.innerText.includes("This page can't load Google Maps correctly") ||
                    el.innerText.includes("Do you own this website?")
                )) {
                    el.remove();
                }
            });
        }

        function triggerLeafletFallback() {
            if (fallbackActive) return;
            fallbackActive = true;
            currentMapEngine = 'leaflet';
            console.warn("Google Maps authentication or billing notice detected. Automatically switching to OpenStreetMap fallback.");

            dismissGoogleErrorDialogs();
            setTimeout(dismissGoogleErrorDialogs, 100);
            setTimeout(dismissGoogleErrorDialogs, 500);

            const mapEl = document.getElementById('map');
            if (!mapEl) return;
            mapEl.innerHTML = '';

            initRideLeafletMap();
        }

        // Standard Google Maps auth failure hook
        window.gm_authFailure = function() {
            console.error("Google Maps API auth notice received.");
        };

        const countryCoords = {
            'IND': [28.6139, 77.2090], // New Delhi / India
            'USA': [40.7128, -74.0060], // New York / USA
            'GHA': [5.6037, -0.1870],   // Accra / Ghana
            'NGA': [6.5244, 3.3792],    // Lagos / Nigeria
            'ZAF': [-26.2041, 28.0473], // Johannesburg / South Africa
            'GBR': [51.5074, -0.1278],  // London / UK
            'CAN': [43.6532, -79.3832], // Toronto / Canada
            'ARE': [25.2048, 55.2708],  // Dubai / UAE
            'KEN': [-1.2921, 36.8219],  // Nairobi / Kenya
            'MWI': [-13.9626, 33.7741], // Lilongwe / Malawi
            'AUS': [-33.8688, 151.2093] // Sydney / Australia
        };
        const activeCountry = @json($currentCountryCode ?? 'USA');
        lastCenterCoords = countryCoords[activeCountry] || countryCoords['USA'];

        // --- Google Maps Implementation ---
        function initRideGoogleMap() {
            if (fallbackActive) return;
            const mapEl = document.getElementById('map');
            if (!mapEl) return;

            if (typeof google === 'undefined' || !google.maps || typeof google.maps.Map !== 'function') {
                setTimeout(initRideGoogleMap, 150);
                return;
            }

            try {
                gMapInstance = new google.maps.Map(mapEl, {
                    center: { lat: lastCenterCoords[0], lng: lastCenterCoords[1] },
                    zoom: 14,
                    mapTypeControl: false,
                    streetViewControl: false,
                    fullscreenControl: false,
                    zoomControl: true,
                    clickableIcons: false,
                    draggableCursor: lastRouteOptions.locked ? 'grab' : 'crosshair',
                    styles: [
                        { "featureType": "poi", "elementType": "labels", "stylers": [{ "visibility": "off" }] }
                    ]
                });
                window.rideGoogleMap = gMapInstance;
                gDirectionsService = typeof google.maps.DirectionsService === 'function' ? new google.maps.DirectionsService() : null;

                gMapInstance.addListener('click', function(e) {
                    if (!e || !e.latLng) return;
                    window.dispatchEvent(new CustomEvent('map-clicked', {
                        detail: { lat: e.latLng.lat(), lng: e.latLng.lng() }
                    }));
                });

                // Replay any state that arrived while Google Maps script was loading
                if (lastRouteWaypoints && lastRouteWaypoints.length > 0) {
                    renderRouteGoogle(lastRouteWaypoints, lastRouteOptions);
                }
                if (lastLiveDriverData) {
                    renderDriverLocationGoogle(lastLiveDriverData);
                } else if (lastUserLocationData && !lastRouteOptions.locked) {
                    renderUserLocationGoogle(lastUserLocationData);
                } else if (!lastRouteOptions.locked) {
                    updateNearbyDriversGoogle(lastCenterCoords[0], lastCenterCoords[1]);
                }
            } catch (err) {
                console.warn("Google Maps init threw error, switching to OpenStreetMap:", err);
                triggerLeafletFallback();
            }
        }

        // --- Leaflet Implementation ---
        function initRideLeafletMap() {
            const mapEl = document.getElementById('map');
            if (!mapEl) return;
            if (typeof L === 'undefined') {
                setTimeout(initRideLeafletMap, 100);
                return;
            }

            try {
                lMapInstance = L.map('map', {
                    center: lastCenterCoords,
                    zoom: 14,
                    zoomControl: true
                });

                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    maxZoom: 19,
                    attribution: '© OpenStreetMap'
                }).addTo(lMapInstance);

                lMapInstance.on('click', function(e) {
                    window.dispatchEvent(new CustomEvent('map-clicked', {
                        detail: { lat: e.latlng.lat, lng: e.latlng.lng }
                    }));
                });

                if (lastRouteWaypoints && lastRouteWaypoints.length > 0) {
                    renderRouteLeaflet(lastRouteWaypoints, lastRouteOptions);
                }
                if (lastLiveDriverData) {
                    renderDriverLocationLeaflet(lastLiveDriverData);
                } else if (lastUserLocationData && !lastRouteOptions.locked) {
                    renderUserLocationLeaflet(lastUserLocationData);
                } else if (!lastRouteOptions.locked) {
                    updateNearbyDriversLeaflet(lastCenterCoords[0], lastCenterCoords[1]);
                }

                setTimeout(() => { if (lMapInstance) lMapInstance.invalidateSize(); }, 250);
            } catch (e) {
                console.error("Leaflet initialization failed:", e);
            }
        }

        function updateNearbyDriversLeaflet(centerLat, centerLng) {
            if (!lMapInstance || lastLiveDriverData || lastRouteOptions.locked) return;
            lDriverMarkers.forEach(m => lMapInstance.removeLayer(m));
            lDriverMarkers = [];
            const carIcon = L.divIcon({
                html: '<div class="w-8 h-8 rounded-full bg-black text-white dark:bg-white dark:text-black font-black text-sm flex items-center justify-center shadow-lg border-2 border-white dark:border-black hover:scale-110 transition-transform select-none">🚗</div>',
                className: 'car-marker-icon',
                iconSize: [32, 32],
                iconAnchor: [16, 16]
            });
            for (let i = 0; i < 5; i++) {
                const offsetLat = (Math.random() - 0.5) * 0.025;
                const offsetLng = (Math.random() - 0.5) * 0.025;
                const m = L.marker([centerLat + offsetLat, centerLng + offsetLng], { icon: carIcon, interactive: false }).addTo(lMapInstance);
                lDriverMarkers.push(m);
            }
        }

        function renderUserLocationLeaflet({ lat, lng, accuracy, flyTo }) {
            if (!lMapInstance || lastLiveDriverData || lastRouteOptions.locked) return;
            if (flyTo) {
                lMapInstance.flyTo([lat, lng], 16, { duration: 1.2 });
            } else {
                lMapInstance.setView([lat, lng], 15);
            }

            if (lAccuracyCircle) lMapInstance.removeLayer(lAccuracyCircle);
            if (accuracy && accuracy < 10000) {
                lAccuracyCircle = L.circle([lat, lng], {
                    radius: Math.max(accuracy, 25),
                    color: '#10b981',
                    fillColor: '#10b981',
                    fillOpacity: 0.12,
                    weight: 1.5,
                    dashArray: '4, 4',
                    interactive: false
                }).addTo(lMapInstance);
            }

            if (lBeaconMarker) lMapInstance.removeLayer(lBeaconMarker);
            const beaconIcon = L.divIcon({
                html: `
                    <div class="relative flex items-center justify-center w-8 h-8">
                        <span class="absolute w-7 h-7 rounded-full bg-emerald-500/35 animate-ping"></span>
                        <span class="relative w-4 h-4 rounded-full bg-emerald-600 border-2 border-white shadow-lg ring-2 ring-emerald-300"></span>
                    </div>
                `,
                className: 'user-beacon-icon',
                iconSize: [32, 32],
                iconAnchor: [16, 16]
            });
            lBeaconMarker = L.marker([lat, lng], { icon: beaconIcon, zIndexOffset: 600, interactive: false })
                .addTo(lMapInstance);

            updateNearbyDriversLeaflet(lat, lng);
        }

        function renderRouteLeaflet(waypoints, options = {}) {
            if (!lMapInstance) return;
            const locked = !!options.locked;
            const preserveZoom = !!options.preserveZoom;

            if (lRoutePolyline) {
                lMapInstance.removeLayer(lRoutePolyline);
                lRoutePolyline = null;
            }
            if (lWaypointsMarkers) {
                lWaypointsMarkers.forEach(m => lMapInstance.removeLayer(m));
            }
            lWaypointsMarkers = [];

            if (!waypoints || waypoints.length === 0) return;
            const latLngs = [];

            waypoints.forEach((wp, idx) => {
                latLngs.push([wp.lat, wp.lng]);
                const isPickup = wp.type === 'pickup';
                const isDropoff = wp.type === 'dropoff';
                const isDraggable = !locked && (isPickup || isDropoff);

                let bgClass = 'bg-emerald-600 text-white';
                if (wp.type === 'stop') {
                    bgClass = 'bg-amber-500 text-white font-black';
                } else if (isDropoff) {
                    bgClass = 'bg-rose-600 text-white';
                }

                const icon = L.divIcon({
                    html: `<div class="px-3 py-1.5 rounded-full ${bgClass} text-xs font-extrabold shadow-2xl border-2 border-white flex items-center justify-center gap-1.5 select-none ${isDraggable ? 'cursor-grab active:cursor-grabbing hover:scale-105 transition-transform' : ''}">
                        <span>${isPickup ? '📍' : (isDropoff ? '🏁' : '🛑')}</span>
                        <span>${wp.label}</span>
                        ${isDraggable ? '<span class="text-[10px] opacity-85">(Drag)</span>' : ''}
                    </div>`,
                    className: 'waypoint-marker-icon',
                    iconSize: [130, 32],
                    iconAnchor: [65, 16]
                });

                const marker = L.marker([wp.lat, wp.lng], {
                    icon,
                    draggable: isDraggable,
                    zIndexOffset: isPickup ? 950 : (isDropoff ? 900 : 700)
                }).addTo(lMapInstance);

                if (isPickup && isDraggable) {
                    marker.bindPopup(`<b>Pickup Location</b><br><span style="font-size:11px;color:#666;">Drag pin to fine-tune exact pickup spot</span>`);
                    marker.on('dragend', function(evt) {
                        const pos = evt.target.getLatLng();
                        window.dispatchEvent(new CustomEvent('map-pickup-dragged', {
                            detail: { lat: pos.lat, lng: pos.lng }
                        }));
                    });
                } else if (isDropoff && isDraggable) {
                    marker.bindPopup(`<b>Destination</b><br><span style="font-size:11px;color:#666;">Drag pin to fine-tune exact drop-off spot</span>`);
                    marker.on('dragend', function(evt) {
                        const pos = evt.target.getLatLng();
                        window.dispatchEvent(new CustomEvent('map-dropoff-dragged', {
                            detail: { lat: pos.lat, lng: pos.lng }
                        }));
                    });
                } else {
                    marker.bindPopup(`<b>${wp.label}</b>`);
                }

                lWaypointsMarkers.push(marker);
            });

            if (latLngs.length >= 2) {
                lRoutePolyline = L.polyline(latLngs, {
                    color: locked ? '#64748b' : '#10b981',
                    weight: locked ? 3 : 5,
                    opacity: locked ? 0.55 : 0.85,
                    dashArray: '8, 8'
                }).addTo(lMapInstance);

                if (!preserveZoom && !lastLiveDriverData) {
                    lMapInstance.fitBounds(lRoutePolyline.getBounds(), { padding: [60, 60], maxZoom: 16 });
                }
            } else if (latLngs.length === 1 && !preserveZoom && !lastLiveDriverData) {
                lMapInstance.setView(latLngs[0], 16);
            }
        }

        function renderUserLocationGoogle({ lat, lng, accuracy, flyTo }) {
            if (!gMapInstance || lastLiveDriverData || lastRouteOptions.locked) return;
            const pos = { lat: Number(lat), lng: Number(lng) };
            if (flyTo) {
                gMapInstance.panTo(pos);
            } else {
                gMapInstance.setCenter(pos);
            }
            if (gMapInstance.getZoom() < 14 || gMapInstance.getZoom() > 17) {
                gMapInstance.setZoom(16);
            }

            if (gAccuracyCircle) gAccuracyCircle.setMap(null);
            if (accuracy && accuracy < 10000) {
                gAccuracyCircle = new google.maps.Circle({
                    map: gMapInstance,
                    center: pos,
                    radius: Math.max(accuracy, 25),
                    clickable: false,
                    fillColor: '#10b981',
                    fillOpacity: 0.12,
                    strokeColor: '#10b981',
                    strokeOpacity: 0.75,
                    strokeWeight: 1.5
                });
            }

            if (gBeaconMarker) gBeaconMarker.setMap(null);
            const beaconSvg = 'data:image/svg+xml;charset=UTF-8,' + encodeURIComponent(`
                <svg xmlns="http://www.w3.org/2000/svg" width="30" height="30" viewBox="0 0 30 30">
                    <circle cx="15" cy="15" r="13" fill="#10b981" fill-opacity="0.3"/>
                    <circle cx="15" cy="15" r="7" fill="#059669" stroke="#ffffff" stroke-width="2"/>
                </svg>
            `);
            gBeaconMarker = new google.maps.Marker({
                position: pos,
                map: gMapInstance,
                clickable: false,
                icon: {
                    url: beaconSvg,
                    scaledSize: new google.maps.Size(30, 30),
                    anchor: new google.maps.Point(15, 15)
                },
                zIndex: 600,
                title: "Your GPS Location"
            });
            updateNearbyDriversGoogle(lat, lng);
        }

        function drawGoogleRouteLine(pathCoords, isLocked) {
            if (!gMapInstance) return;
            if (gRoutePolyline) {
                gRoutePolyline.setMap(null);
                gRoutePolyline = null;
            }
            if (!pathCoords || pathCoords.length < 2) return;

            const lineSymbol = {
                path: 'M 0,-1 0,1',
                strokeOpacity: 0.7,
                scale: 2.5
            };

            if (isLocked) {
                // Subtle dashed trip-preview line while live tracking so Driver->Target stays visually prominent
                gRoutePolyline = new google.maps.Polyline({
                    path: pathCoords,
                    geodesic: true,
                    clickable: false,
                    strokeOpacity: 0,
                    strokeColor: '#475569',
                    icons: [{ icon: lineSymbol, offset: '0', repeat: '12px' }],
                    zIndex: 100,
                    map: gMapInstance
                });
            } else {
                gRoutePolyline = new google.maps.Polyline({
                    path: pathCoords,
                    geodesic: true,
                    clickable: false,
                    strokeColor: '#10b981',
                    strokeOpacity: 0.9,
                    strokeWeight: 5,
                    zIndex: 200,
                    map: gMapInstance
                });
            }
        }

        function renderRouteGoogle(waypoints, options = {}) {
            if (!gMapInstance || typeof google === 'undefined' || !google.maps) return;
            const locked = !!options.locked;
            const preserveZoom = !!options.preserveZoom;

            gMapInstance.setOptions({ draggableCursor: locked ? 'grab' : 'crosshair' });

            if (gRoutePolyline) {
                gRoutePolyline.setMap(null);
                gRoutePolyline = null;
            }
            if (gWaypointsMarkers) {
                gWaypointsMarkers.forEach(m => m.setMap(null));
            }
            gWaypointsMarkers = [];

            if (!waypoints || waypoints.length === 0) return;

            const bounds = new google.maps.LatLngBounds();
            const pathCoordinates = [];

            waypoints.forEach((wp) => {
                const pos = { lat: Number(wp.lat), lng: Number(wp.lng) };
                if (isNaN(pos.lat) || isNaN(pos.lng)) return;
                pathCoordinates.push(pos);
                bounds.extend(pos);

                const isPickup = wp.type === 'pickup';
                const isDropoff = wp.type === 'dropoff';
                const isDraggable = !locked && (isPickup || isDropoff);

                let emoji = '📍';
                let pinColor = '#10b981';
                if (wp.type === 'stop') {
                    emoji = '🛑';
                    pinColor = '#f59e0b';
                } else if (isDropoff) {
                    emoji = '🏁';
                    pinColor = '#e11d48';
                }

                const marker = new google.maps.Marker({
                    position: pos,
                    map: gMapInstance,
                    draggable: isDraggable,
                    zIndex: isPickup ? 1100 : (isDropoff ? 1050 : 900),
                    title: isDraggable
                        ? `${wp.label || (isPickup ? 'Pickup' : 'Destination')} (Drag to adjust)`
                        : (wp.label || (isPickup ? 'Pickup' : 'Destination')),
                    icon: {
                        url: createGooglePinSvg(emoji, pinColor),
                        scaledSize: new google.maps.Size(36, 42),
                        anchor: new google.maps.Point(18, 42)
                    }
                });

                if (isPickup && isDraggable) {
                    marker.addListener('dragend', function() {
                        const newPos = marker.getPosition();
                        window.dispatchEvent(new CustomEvent('map-pickup-dragged', {
                            detail: { lat: newPos.lat(), lng: newPos.lng() }
                        }));
                    });
                } else if (isDropoff && isDraggable) {
                    marker.addListener('dragend', function() {
                        const newPos = marker.getPosition();
                        window.dispatchEvent(new CustomEvent('map-dropoff-dragged', {
                            detail: { lat: newPos.lat(), lng: newPos.lng() }
                        }));
                    });
                }

                gWaypointsMarkers.push(marker);
            });

            if (pathCoordinates.length >= 2) {
                // Draw immediate fallback path, then upgrade to road-snapped route via DirectionsService
                drawGoogleRouteLine(pathCoordinates, locked);
                if (!preserveZoom && !lastLiveDriverData) {
                    fitGoogleBoundsCapped(bounds, { top: 85, right: 65, bottom: 75, left: 65 }, 16);
                }

                if (gDirectionsService) {
                    const seq = ++gRouteDirectionsSeq;
                    const origin = pathCoordinates[0];
                    const destination = pathCoordinates[pathCoordinates.length - 1];
                    const viaStops = pathCoordinates.slice(1, -1).map(pt => ({ location: pt, stopover: true }));
                    gDirectionsService.route({
                        origin,
                        destination,
                        waypoints: viaStops,
                        travelMode: google.maps.TravelMode.DRIVING
                    }, function(result, status) {
                        if (seq !== gRouteDirectionsSeq) return;
                        if (status === 'OK' && result && result.routes && result.routes[0] && result.routes[0].overview_path) {
                            drawGoogleRouteLine(result.routes[0].overview_path, locked);
                        }
                    });
                }
            } else if (pathCoordinates.length === 1 && !preserveZoom && !lastLiveDriverData) {
                gMapInstance.panTo(pathCoordinates[0]);
                if (gMapInstance.getZoom() < 15 || gMapInstance.getZoom() > 17) {
                    gMapInstance.setZoom(16);
                }
            }
        }

        function fitAllActivePins() {
            if (currentMapEngine === 'leaflet') {
                if (!lMapInstance) return;
                const pts = [];
                if (lastRouteWaypoints) {
                    lastRouteWaypoints.forEach(wp => pts.push([Number(wp.lat), Number(wp.lng)]));
                }
                if (lastLiveDriverData && lastLiveDriverData.lat && lastLiveDriverData.lng) {
                    pts.push([Number(lastLiveDriverData.lat), Number(lastLiveDriverData.lng)]);
                }
                if (pts.length >= 2) {
                    lMapInstance.fitBounds(L.latLngBounds(pts), { padding: [65, 65], maxZoom: 16 });
                } else if (pts.length === 1) {
                    lMapInstance.setView(pts[0], 16);
                }
                return;
            }
            if (!gMapInstance || typeof google === 'undefined' || !google.maps) return;
            const bounds = new google.maps.LatLngBounds();
            let count = 0;
            if (lastRouteWaypoints) {
                lastRouteWaypoints.forEach(wp => {
                    if (wp.lat && wp.lng) {
                        bounds.extend({ lat: Number(wp.lat), lng: Number(wp.lng) });
                        count++;
                    }
                });
            }
            if (lastLiveDriverData && lastLiveDriverData.lat && lastLiveDriverData.lng) {
                bounds.extend({ lat: Number(lastLiveDriverData.lat), lng: Number(lastLiveDriverData.lng) });
                count++;
            }
            if (count >= 2) {
                fitGoogleBoundsCapped(bounds, { top: 85, right: 65, bottom: 75, left: 65 }, 16);
            } else if (count === 1) {
                gMapInstance.panTo(bounds.getCenter());
                gMapInstance.setZoom(16);
            }
        }

        // --- Common Event Handlers for both Google and Leaflet ---
        window.addEventListener('map-user-located', function(e) {
            lastUserLocationData = e.detail;

            if (currentMapEngine === 'leaflet') {
                renderUserLocationLeaflet(e.detail);
                return;
            }

            if (gMapInstance) {
                renderUserLocationGoogle(e.detail);
            }
        });

        window.addEventListener('update-ride-route', function(e) {
            lastRouteWaypoints = (e.detail && e.detail.waypoints) ? e.detail.waypoints : [];
            lastRouteOptions = {
                locked: !!(e.detail && e.detail.locked),
                preserveZoom: !!(e.detail && e.detail.preserveZoom)
            };

            if (currentMapEngine === 'leaflet') {
                renderRouteLeaflet(lastRouteWaypoints, lastRouteOptions);
                return;
            }

            if (gMapInstance) {
                renderRouteGoogle(lastRouteWaypoints, lastRouteOptions);
            }
        });

        window.addEventListener('fit-ride-map', function() {
            fitAllActivePins();
        });

        window.addEventListener('clear-live-tracking', function() {
            lastLiveDriverData = null;
            lastLiveStage = null;
            lastDirectionsOrigin = null;
            lastDirectionsTargetKey = null;
            lastRouteOptions.locked = false;

            if (gLiveDriverMarker) { gLiveDriverMarker.setMap(null); gLiveDriverMarker = null; }
            if (gLiveTrackingPolyline) { gLiveTrackingPolyline.setMap(null); gLiveTrackingPolyline = null; }
            if (gMapInstance) { gMapInstance.setOptions({ draggableCursor: 'crosshair' }); }

            if (lMapInstance) {
                if (lLiveDriverMarker) { lMapInstance.removeLayer(lLiveDriverMarker); lLiveDriverMarker = null; }
                if (lLiveTrackingPolyline) { lMapInstance.removeLayer(lLiveTrackingPolyline); lLiveTrackingPolyline = null; }
            }
        });

        function renderDriverLocationGoogle(detail) {
            if (!gMapInstance || typeof google === 'undefined' || !google.maps) return;
            const { lat, lng, status, driverName, pickupLat, pickupLng, dropoffLat, dropoffLng } = detail;
            const driverPos = { lat: Number(lat), lng: Number(lng) };
            if (isNaN(driverPos.lat) || isNaN(driverPos.lng)) return;

            // Clear fake nearby cars & GPS dot so live tracking map stays crisp and accurate
            clearNearbyAndBeaconGoogle();

            // Ensure both Pickup & Dropoff pins exist on the tracking map
            if (gWaypointsMarkers.length === 0 && (pickupLat || dropoffLat)) {
                const wps = [];
                if (pickupLat && pickupLng) wps.push({ label: 'Pickup', lat: Number(pickupLat), lng: Number(pickupLng), type: 'pickup' });
                if (dropoffLat && dropoffLng) wps.push({ label: 'Destination', lat: Number(dropoffLat), lng: Number(dropoffLng), type: 'dropoff' });
                if (wps.length > 0) {
                    lastRouteWaypoints = wps;
                    lastRouteOptions = { locked: true, preserveZoom: true };
                    renderRouteGoogle(wps, lastRouteOptions);
                }
            }

            const carSvg = 'data:image/svg+xml;charset=UTF-8,' + encodeURIComponent(`
                <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 48 48">
                    <circle cx="24" cy="24" r="22" fill="#0f172a" stroke="#f59e0b" stroke-width="2.5"/>
                    <circle cx="24" cy="24" r="18" fill="#1e293b"/>
                    <path d="M15 28 L17 21 C17.5 19.5 19 18.5 20.5 18.5 L27.5 18.5 C29 18.5 30.5 19.5 31 21 L33 28" fill="none" stroke="#f59e0b" stroke-width="2.2" stroke-linecap="round"/>
                    <rect x="14" y="27" width="20" height="7" rx="3.5" fill="#f59e0b"/>
                    <circle cx="17.5" cy="33.5" r="2" fill="#0f172a"/>
                    <circle cx="30.5" cy="33.5" r="2" fill="#0f172a"/>
                    <circle cx="17" cy="29" r="1.2" fill="#ffffff"/>
                    <circle cx="31" cy="29" r="1.2" fill="#ffffff"/>
                    <rect x="19" y="21" width="10" height="4.5" rx="1.5" fill="#38bdf8" fill-opacity="0.9"/>
                </svg>
            `);

            if (!gLiveDriverMarker) {
                gLiveDriverMarker = new google.maps.Marker({
                    position: driverPos,
                    map: gMapInstance,
                    zIndex: 2500,
                    title: (driverName || 'Driver') + ' (Live GPS)',
                    icon: {
                        url: carSvg,
                        scaledSize: new google.maps.Size(46, 46),
                        anchor: new google.maps.Point(23, 23)
                    }
                });
            } else {
                gLiveDriverMarker.setPosition(driverPos);
            }

            let targetPos = null;
            let activeColor = '#10b981';
            let targetKey = 'none';

            if (['accepted', 'en_route'].includes(status) && pickupLat && pickupLng) {
                targetPos = { lat: Number(pickupLat), lng: Number(pickupLng) };
                activeColor = '#10b981';
                targetKey = `pickup_${targetPos.lat.toFixed(5)}_${targetPos.lng.toFixed(5)}`;
            } else if (status === 'in_progress' && dropoffLat && dropoffLng) {
                targetPos = { lat: Number(dropoffLat), lng: Number(dropoffLng) };
                activeColor = '#f59e0b';
                targetKey = `dropoff_${targetPos.lat.toFixed(5)}_${targetPos.lng.toFixed(5)}`;
            }

            if (targetPos) {
                const movedEnough = !lastDirectionsOrigin
                    || lastDirectionsTargetKey !== targetKey
                    || haversineMeters(lastDirectionsOrigin.lat, lastDirectionsOrigin.lng, driverPos.lat, driverPos.lng) > 50;

                if (movedEnough) {
                    lastDirectionsOrigin = driverPos;
                    lastDirectionsTargetKey = targetKey;

                    const drawLiveLine = (path) => {
                        if (gLiveTrackingPolyline) {
                            gLiveTrackingPolyline.setMap(null);
                            gLiveTrackingPolyline = null;
                        }
                        gLiveTrackingPolyline = new google.maps.Polyline({
                            path,
                            geodesic: true,
                            clickable: false,
                            strokeColor: activeColor,
                            strokeOpacity: 0.92,
                            strokeWeight: 5,
                            zIndex: 400,
                            map: gMapInstance
                        });
                    };

                    // Immediate path, upgraded to road-snapped driving route via DirectionsService
                    drawLiveLine([driverPos, targetPos]);

                    if (gDirectionsService) {
                        const seq = ++gLiveDirectionsSeq;
                        gDirectionsService.route({
                            origin: driverPos,
                            destination: targetPos,
                            travelMode: google.maps.TravelMode.DRIVING
                        }, function(result, dirStatus) {
                            if (seq !== gLiveDirectionsSeq) return;
                            if (dirStatus === 'OK' && result && result.routes && result.routes[0] && result.routes[0].overview_path) {
                                drawLiveLine(result.routes[0].overview_path);
                            }
                        });
                    }
                }
            } else if (gLiveTrackingPolyline) {
                gLiveTrackingPolyline.setMap(null);
                gLiveTrackingPolyline = null;
            }

            // Reframe camera cleanly on first lock or lifecycle transition (never fighting manual user pan/zoom every 3s)
            if (lastLiveStage !== status) {
                lastLiveStage = status;
                const bounds = new google.maps.LatLngBounds();
                bounds.extend(driverPos);
                if (pickupLat && pickupLng) bounds.extend({ lat: Number(pickupLat), lng: Number(pickupLng) });
                if (dropoffLat && dropoffLng) bounds.extend({ lat: Number(dropoffLat), lng: Number(dropoffLng) });
                fitGoogleBoundsCapped(bounds, { top: 85, right: 65, bottom: 75, left: 65 }, 16);
            }
        }

        function renderDriverLocationLeaflet(detail) {
            if (!lMapInstance) return;
            const { lat, lng, status, driverName, pickupLat, pickupLng, dropoffLat, dropoffLng } = detail;
            const driverLatLng = [Number(lat), Number(lng)];
            if (isNaN(driverLatLng[0]) || isNaN(driverLatLng[1])) return;

            clearNearbyAndBeaconLeaflet();

            if (lWaypointsMarkers.length === 0 && (pickupLat || dropoffLat)) {
                const wps = [];
                if (pickupLat && pickupLng) wps.push({ label: 'Pickup', lat: Number(pickupLat), lng: Number(pickupLng), type: 'pickup' });
                if (dropoffLat && dropoffLng) wps.push({ label: 'Destination', lat: Number(dropoffLat), lng: Number(dropoffLng), type: 'dropoff' });
                if (wps.length > 0) {
                    lastRouteWaypoints = wps;
                    lastRouteOptions = { locked: true, preserveZoom: true };
                    renderRouteLeaflet(wps, lastRouteOptions);
                }
            }

            if (!lLiveDriverMarker) {
                const driverIcon = L.divIcon({
                    html: `
                        <div class="relative flex items-center justify-center w-11 h-11">
                            <span class="absolute w-11 h-11 rounded-full bg-amber-500/35 animate-ping"></span>
                            <div class="relative w-10 h-10 rounded-full bg-slate-900 border-2 border-amber-400 shadow-xl flex items-center justify-center text-lg select-none">
                                🚗
                            </div>
                        </div>
                    `,
                    className: 'live-driver-icon',
                    iconSize: [44, 44],
                    iconAnchor: [22, 22]
                });
                lLiveDriverMarker = L.marker(driverLatLng, { icon: driverIcon, zIndexOffset: 2500 })
                    .addTo(lMapInstance)
                    .bindPopup(`<b>${driverName || 'Driver'}</b><br><span style="font-size:11px;color:#f59e0b;">Live GPS Moving</span>`);
            } else {
                lLiveDriverMarker.setLatLng(driverLatLng);
            }

            if (lLiveTrackingPolyline) {
                lMapInstance.removeLayer(lLiveTrackingPolyline);
                lLiveTrackingPolyline = null;
            }

            if (['accepted', 'en_route'].includes(status) && pickupLat && pickupLng) {
                const targetLatLng = [Number(pickupLat), Number(pickupLng)];
                lLiveTrackingPolyline = L.polyline([driverLatLng, targetLatLng], {
                    color: '#10b981',
                    weight: 5,
                    opacity: 0.9,
                    dashArray: '10, 6'
                }).addTo(lMapInstance);
            } else if (status === 'in_progress' && dropoffLat && dropoffLng) {
                const targetLatLng = [Number(dropoffLat), Number(dropoffLng)];
                lLiveTrackingPolyline = L.polyline([driverLatLng, targetLatLng], {
                    color: '#f59e0b',
                    weight: 5,
                    opacity: 0.9,
                    dashArray: '10, 6'
                }).addTo(lMapInstance);
            }

            if (lastLiveStage !== status) {
                lastLiveStage = status;
                const pts = [driverLatLng];
                if (pickupLat && pickupLng) pts.push([Number(pickupLat), Number(pickupLng)]);
                if (dropoffLat && dropoffLng) pts.push([Number(dropoffLat), Number(dropoffLng)]);
                lMapInstance.fitBounds(L.latLngBounds(pts), { padding: [65, 65], maxZoom: 16 });
            }
        }

        window.addEventListener('update-driver-live-location', function(e) {
            lastLiveDriverData = e.detail;
            if (currentMapEngine === 'leaflet') {
                renderDriverLocationLeaflet(e.detail);
                return;
            }
            if (gMapInstance) {
                renderDriverLocationGoogle(e.detail);
            }
        });

        // Initialize on DOM ready
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initRideGoogleMap);
        } else {
            initRideGoogleMap();
        }
    </script>
</x-layout>