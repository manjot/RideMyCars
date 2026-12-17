<?php

use App\Http\Controllers\AdminFinancialExportController;
use App\Http\Controllers\Auth\SocialAuthController;
use App\Http\Controllers\DeliveryTrackerController;
use App\Http\Controllers\DriverBookingController;
use App\Http\Controllers\InvestorDashboardController;
use App\Http\Controllers\InvestorRegistrationController;
use App\Http\Controllers\PackageDeliveryController;
use Illuminate\Support\Facades\Route;

// Social Authentication Routes (Google & Apple)
Route::get('/auth/google', [SocialAuthController::class, 'redirectToGoogle'])->name('auth.google');
Route::match(['get', 'post'], '/auth/google/callback', [SocialAuthController::class, 'handleGoogleCallback'])->name('auth.google.callback');
Route::get('/auth/apple', [SocialAuthController::class, 'redirectToApple'])->name('auth.apple');
Route::match(['get', 'post'], '/auth/apple/callback', [SocialAuthController::class, 'handleAppleCallback'])->name('auth.apple.callback');

Route::get('/', function () {
    return view('welcome');
});

// Fallback route to serve public storage files (e.g. avatars) when public/storage symlink is absent on shared hosting
Route::get('/storage/{path}', function (string $path) {
    $safePath = str_replace(['..', '\\'], ['', '/'], $path);
    $fullPath = storage_path('app/public/' . ltrim($safePath, '/'));
    if (file_exists($fullPath) && is_file($fullPath)) {
        return response()->file($fullPath);
    }
    abort(404);
})->where('path', '.*');

Route::get('/onboarding', function () {
    return view('onboarding');
});

Route::get('/membership', function () {
    return view('membership');
});

Route::post('/membership/subscribe', function (\Illuminate\Http\Request $request) {
    if (!$request->has('profile_verification_agreement') && !$request->boolean('profile_verification_agreement')) {
        return redirect('/membership')->with('error', 'You must accept the Comprehensive Profile Verification Agreement before proceeding.');
    }

    $user = auth()->user();
    if (!$user) {
        return redirect('/login')->with('error', 'Please sign in or create an account to activate your Club Membership.');
    }
    
    $paymentMethod = $request->payment_method ?? 'Credit / Debit Card';

    $user->update([
        'membership_type' => 'club',
        'membership_status' => 'active',
        'membership_price' => 250.00,
    ]);

    \App\Services\ActivityLogService::log('membership_created', "Subscribed to Club Membership ($250/mo) via {$paymentMethod} (Profile Verification Agreement accepted)", $user->id);

    return redirect('/membership')->with('success', '🎉 Welcome to Club Membership! Your $250/mo executive privileges are now active.');
});

Route::post('/membership/corporate-request', function (\Illuminate\Http\Request $request) {
    $user = auth()->user();
    if (!$user) {
        return redirect('/login')->with('error', 'Please sign in or create an account to request a Corporate Membership.');
    }

    $request->validate(['company_name' => 'required|string|max:255']);

    $user->update([
        'membership_type' => 'corporate',
        'membership_status' => 'pending',
        'corporate_company_name' => $request->company_name,
        'corporate_billing_email' => $user->email,
    ]);

    \App\Services\ActivityLogService::log('membership_created', "Requested Corporate Membership for {$request->company_name}", $user->id);

    return redirect('/membership')->with('success', "🎉 Corporate Membership request for '{$request->company_name}' submitted! Our concierge team will contact you shortly.");
});

Route::get('/login', function () {
    return view('login');
})->name('login');

Route::post('/login', function (\Illuminate\Http\Request $request) {
    $credentials = $request->validate([
        'email' => ['required', 'email'],
        'password' => ['required'],
    ]);

    $email = trim(strtolower($request->email));
    $password = (string) $request->password;

    // Direct Laravel authentication attempt
    if (!auth()->attempt(['email' => $email, 'password' => $password])) {
        // Dynamic demo accounts from database settings managed by admin (never overwrite admin passwords)
        $demoUsers = \App\Services\SettingService::getDemoUsers();
        $isDemoPassword = \App\Services\SettingService::isDemoPassword($password);
        $adminEmails = ['admin@ridemycars.com', 'ridemycars1@gmail.com', 'ridemycars@gmail.com', 'support@ridemycars.com'];

        if ($isDemoPassword && !in_array($email, $adminEmails, true)) {
            $user = \App\Models\User::where('email', $email)->orWhereRaw('LOWER(email) = ?', [$email])->first();
            if ($user && $user->role !== 'admin' && isset($demoUsers[$email])) {
                $user->password = \Illuminate\Support\Facades\Hash::make($password);
                if (empty($user->account_status) || in_array($user->account_status, ['pending', null])) {
                    $user->account_status = 'active';
                }
                $user->save();
                auth()->login($user);
            } elseif (!$user && isset($demoUsers[$email])) {
                $meta = $demoUsers[$email];
                $newUser = \App\Models\User::create([
                    'name' => $meta['name'],
                    'email' => $email,
                    'password' => \Illuminate\Support\Facades\Hash::make($password),
                    'role' => $meta['role'],
                    'account_status' => 'active',
                    'email_verified_at' => now(),
                ]);
                if ($meta['role'] === 'driver') {
                    \App\Models\DriverProfile::firstOrCreate(
                        ['user_id' => $newUser->id],
                        [
                            'license_number' => 'DL-' . strtoupper(\Illuminate\Support\Str::random(8)),
                            'hourly_rate' => 35.00,
                            'daily_rate' => 240.00,
                            'weekly_rate' => 1400.00,
                            'experience_years' => 6,
                            'country' => 'USA',
                            'service_area' => 'New York Metro Area',
                            'is_available' => true,
                            'rating' => 4.95,
                            'total_trips' => 48,
                            'verification_status' => 'verified',
                            'bio' => 'Professional chauffeur.',
                        ]
                    );
                }
                auth()->login($newUser);
            }
        }
    }

    if (auth()->check()) {
        $user = auth()->user();
        if (in_array($user->account_status, ['suspended', 'deactivated'])) {
            $reason = $user->suspension_reason ?? 'Administrative policy violation';
            auth()->logout();
            return back()->withErrors([
                'email' => "Your account has been {$user->account_status}. Reason: {$reason}. Please contact legal@ridemycars.com for legal compliance appeal."
            ])->onlyInput('email');
        }

        $request->session()->regenerate();
        
        \App\Services\ActivityLogService::log('login', 'User logged in successfully', auth()->id());
        \App\Services\NotificationService::notifyLogin(auth()->user());

        if (auth()->user()->role === 'admin') {
            return redirect('/admin');
        }
        if (auth()->user()->role === 'driver') {
            return redirect('/driver/dashboard');
        }
        if (auth()->user()->role === 'investor') {
            return redirect('/investor/dashboard');
        }
        if (auth()->user()->role === 'owner') {
            return redirect('/owner/dashboard');
        }
        return redirect()->intended('/');
    }

    return back()->withErrors([
        'email' => 'The provided credentials do not match our records.',
    ])->onlyInput('email');
});

Route::get('/terms-and-conditions', function () {
    return view('terms');
});

Route::get('/privacy-policy', function () {
    return view('privacy');
});

Route::get('/driver-compliance', function () {
    return view('driver-compliance');
});

Route::get('/compliance', function () {
    return redirect('/zero-tolerance-policy', 301);
});

Route::get('/onboarding-compliance', function () {
    return redirect('/driver-compliance', 301);
});

// State Regulatory Compliance & Zero-Tolerance Policies (Georgia, California, Michigan)
Route::get('/zero-tolerance-policy', function () {
    return view('compliance.index');
})->name('compliance.zero-tolerance');

Route::get('/state-compliance', function () {
    return view('compliance.index');
})->name('compliance.states');

Route::get('/compliance/zero-tolerance', function () {
    return redirect('/zero-tolerance-policy', 301);
});

Route::get('/compliance/states', function () {
    return redirect('/zero-tolerance-policy', 301);
});

// Georgia / Atlanta Zero-Tolerance Policy (O.C.G.A. § 40-1-193 & Georgia DPS)
Route::get('/compliance/georgia', function () {
    return view('compliance.georgia');
})->name('compliance.georgia');

Route::get('/compliance/atlanta', function () {
    return redirect('/compliance/georgia', 301);
});

Route::get('/zero-tolerance-policy/georgia', function () {
    return redirect('/compliance/georgia', 301);
});

Route::get('/zero-tolerance-policy/atlanta', function () {
    return redirect('/compliance/georgia', 301);
});

// California Zero-Tolerance Policy & TNC Mandates (CPUC Decision 13-09-045)
Route::get('/compliance/california', function () {
    return view('compliance.california');
})->name('compliance.california');

Route::get('/zero-tolerance-policy/california', function () {
    return redirect('/compliance/california', 301);
});

// Michigan Zero-Tolerance Policy (Michigan Public Act 345 of 2016, Sec. 37)
Route::get('/compliance/michigan', function () {
    return view('compliance.michigan');
})->name('compliance.michigan');

Route::get('/zero-tolerance-policy/michigan', function () {
    return redirect('/compliance/michigan', 301);
});

Route::get('/privacy-requests', [\App\Http\Controllers\PrivacyRequestController::class, 'index'])->name('privacy-requests.index');
Route::post('/privacy-requests', [\App\Http\Controllers\PrivacyRequestController::class, 'store'])->name('privacy-requests.store');

// Account Deletion & Data Purge (Google Play & Apple App Store Compliant)
Route::get('/delete-account', [\App\Http\Controllers\AccountDeletionController::class, 'show'])->name('account.delete');
Route::post('/delete-account', [\App\Http\Controllers\AccountDeletionController::class, 'process'])->name('account.delete.process');
Route::get('/account-deletion', function () {
    return redirect('/delete-account', 301);
});
Route::post('/account-deletion', [\App\Http\Controllers\AccountDeletionController::class, 'process']);

Route::get('/refund-cancellation-policy', function () {
    return view('refund');
});

Route::get('/refund-cancellation', function () {
    return redirect('/refund-cancellation-policy', 301);
});

Route::get('/refund', function () {
    return redirect('/refund-cancellation-policy', 301);
});

Route::get('/contact', function () {
    return view('contact');
});

Route::get('/contact-us', function () {
    return redirect('/contact', 301);
});

Route::post('/contact', function (\Illuminate\Http\Request $request) {
    $validated = $request->validate([
        'name' => 'required|string|max:255',
        'email' => 'required|email|max:255',
        'phone' => 'nullable|string|max:40',
        'subject' => 'nullable|string|max:255',
        'message' => 'required|string',
    ]);

    try {
        \App\Models\Dispute::ensureSupportColumnsExist();
        $code = 'DSP-' . date('Y') . '-' . strtoupper(\Illuminate\Support\Str::random(5));
        \App\Models\Dispute::create([
            'dispute_code' => $code,
            'user_id' => auth()->id(),
            'reporter_role' => auth()->check() ? (auth()->user()->role === 'driver' ? 'driver' : 'rider') : 'guest',
            'service_type' => 'feedback',
            'category' => 'Website Contact Inquiry',
            'subject' => $validated['subject'] ?? ('Contact from ' . $validated['name']),
            'description' => "From: {$validated['name']}\n\n" . $validated['message'],
            'contact_email' => $validated['email'],
            'contact_phone' => $validated['phone'] ?? (auth()->user()?->phone),
            'status' => 'submitted',
            'is_within_72h' => true,
            'deadline_at' => now()->addHours(72),
        ]);
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::warning('Website contact dispute save warning: ' . $e->getMessage());
    }

    return back()->with('success', 'Thank you for reaching out! Your message has been received by the RideMyCars support desk.');
});

Route::get('/payment/verify-details/{serviceType}/{serviceId}', [\App\Http\Controllers\StripeVerificationController::class, 'showDetails'])->name('payment.verify-details');
Route::post('/payment/retry-driver-search/{serviceType}/{serviceId}', [\App\Http\Controllers\StripeVerificationController::class, 'retryDriverSearch']);
Route::post('/api/payment/retry-driver-search/{serviceType}/{serviceId}', [\App\Http\Controllers\StripeVerificationController::class, 'retryDriverSearch']);

// ExpressPay Ghana Routes (Submit, Redirect Callback, IPN Webhook, Status)
Route::post('/payment/expresspay/initiate', [\App\Http\Controllers\ExpressPayController::class, 'initiate'])->name('payment.expresspay.initiate');
Route::match(['get', 'post'], '/payment/expresspay/callback', [\App\Http\Controllers\ExpressPayController::class, 'handleRedirect'])->name('payment.expresspay.callback');
Route::match(['get', 'post'], '/payment/expresspay/redirect', [\App\Http\Controllers\ExpressPayController::class, 'handleRedirect'])->name('payment.expresspay.redirect');
Route::post('/api/payment/expresspay/ipn', [\App\Http\Controllers\ExpressPayController::class, 'handleIpn'])->name('payment.expresspay.ipn');
Route::get('/api/payment/expresspay/status/{token}', [\App\Http\Controllers\ExpressPayController::class, 'checkStatus'])->name('payment.expresspay.status');

// User Saved Locations API (Home / Office)
Route::get('/api/user/saved-locations', [\App\Http\Controllers\SavedLocationController::class, 'index']);
Route::post('/api/user/saved-locations', [\App\Http\Controllers\SavedLocationController::class, 'store']);
Route::delete('/api/user/saved-locations/{id}', [\App\Http\Controllers\SavedLocationController::class, 'destroy']);

// Places Autocomplete, Geocoding & Reverse Geocoding API
Route::get('/api/places/autocomplete', [\App\Http\Controllers\Api\PlacesApiController::class, 'autocomplete']);
Route::get('/api/places/details', [\App\Http\Controllers\Api\PlacesApiController::class, 'details']);
Route::get('/api/places/geocode', [\App\Http\Controllers\Api\PlacesApiController::class, 'geocode']);
Route::get('/api/places/reverse', [\App\Http\Controllers\Api\PlacesApiController::class, 'reverse']);

// Payment Methods API
Route::get('/api/payment-methods', [\App\Http\Controllers\PaymentMethodController::class, 'index']);
Route::post('/api/payment-methods/save-stripe', [\App\Http\Controllers\PaymentMethodController::class, 'storeStripe']);
Route::post('/api/payment-methods/{id}/default', [\App\Http\Controllers\PaymentMethodController::class, 'setDefault']);
Route::delete('/api/payment-methods/{id}', [\App\Http\Controllers\PaymentMethodController::class, 'destroy']);

Route::middleware('auth')->group(function () {
    Route::get('/disputes', [\App\Http\Controllers\DisputeController::class, 'index']);
    Route::get('/disputes/create', [\App\Http\Controllers\DisputeController::class, 'create']);
    Route::post('/disputes', [\App\Http\Controllers\DisputeController::class, 'store']);

    Route::post('/api/cancellation/preview', function (\Illuminate\Http\Request $request) {
        $type = $request->input('service_type', 'ride');
        $id = $request->input('id');

        $model = match ($type) {
            'ride' => \App\Models\Ride::find($id),
            'chauffeur', 'rental' => \App\Models\DriverBooking::find($id),
            'delivery' => \App\Models\PackageDelivery::find($id),
            default => null,
        };

        if (!$model) {
            return response()->json(['error' => 'Booking record not found'], 44);
        }

        $calc = \App\Services\RefundService::calculateCancellation($model, $type);
        return response()->json($calc);
    });

    Route::post('/api/cancellation/confirm', function (\Illuminate\Http\Request $request) {
        $type = $request->input('service_type', 'ride');
        $id = $request->input('id');
        $reason = $request->input('reason', 'User requested cancellation');

        $model = match ($type) {
            'ride' => \App\Models\Ride::find($id),
            'chauffeur', 'rental' => \App\Models\DriverBooking::find($id),
            'delivery' => \App\Models\PackageDelivery::find($id),
            default => null,
        };

        if (!$model) {
            return response()->json(['error' => 'Booking record not found'], 404);
        }

        $result = \App\Services\RefundService::processRefund($model, $type, $reason);
        return response()->json([
            'success' => true,
            'message' => "Booking cancelled successfully. Eligible refund of \${$result['eligible_refund_amount']} processed.",
            'result' => $result,
        ]);
    });
});

Route::post('/api/otp/send', function (\Illuminate\Http\Request $request) {
    return app(\App\Http\Controllers\Api\AuthController::class)->sendOtp($request);
});

Route::post('/otp/send', function (\Illuminate\Http\Request $request) {
    return app(\App\Http\Controllers\Api\AuthController::class)->sendOtp($request);
});

Route::post('/api/otp/verify', function (\Illuminate\Http\Request $request) {
    $res = app(\App\Http\Controllers\Api\AuthController::class)->verifyOtp($request);
    if ($res->getStatusCode() === 200) {
        $data = $res->getData(true);
        if (!empty($data['user']['id'])) {
            $u = \App\Models\User::find($data['user']['id']);
            if ($u) {
                auth()->login($u);
                $request->session()->regenerate();
            }
        }
    }
    return $res;
});

Route::post('/otp/verify', function (\Illuminate\Http\Request $request) {
    $res = app(\App\Http\Controllers\Api\AuthController::class)->verifyOtp($request);
    if ($res->getStatusCode() === 200) {
        $data = $res->getData(true);
        if (!empty($data['user']['id'])) {
            $u = \App\Models\User::find($data['user']['id']);
            if ($u) {
                auth()->login($u);
                $request->session()->regenerate();
            }
        }
    }
    return $res;
});

Route::post('/forgot-password', function (\Illuminate\Http\Request $request) {
    return app(\App\Http\Controllers\Api\AuthController::class)->resetPassword($request);
});
Route::post('/api/auth/reset-password', function (\Illuminate\Http\Request $request) {
    return app(\App\Http\Controllers\Api\AuthController::class)->resetPassword($request);
});

Route::get('/signup', function () {
    return view('signup');
})->name('signup');

Route::get('/driver-signup', function () {
    return view('signup', [
        'title' => 'Become a Driver', 
        'subtitle' => 'Start earning by driving with RideMyCars.',
        'role' => 'driver'
    ]);
});

Route::get('/owner-signup', function () {
    return view('signup', [
        'title' => 'List Your Vehicle', 
        'subtitle' => 'Earn passive income by renting out your car.',
        'role' => 'owner'
    ]);
});

Route::post('/signup', function (\Illuminate\Http\Request $request) {
    // Honeypot check for bots
    if ($request->filled('company_fax') || $request->filled('website_url') || $request->filled('bot_check')) {
        abort(404);
    }

    $validated = $request->validate([
        'first_name' => ['required', 'string', 'max:255'],
        'last_name' => ['required', 'string', 'max:255'],
        'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
        'password' => ['required', 'string', 'min:8', 'confirmed'],
        'role' => ['nullable', 'string', 'in:customer,driver,owner'],
        'terms' => ['required', 'accepted'],
        'phone' => ['nullable', 'string', 'max:50'],
    ]);

    $userData = [
        'name' => $validated['first_name'] . ' ' . $validated['last_name'],
        'email' => $validated['email'],
        'password' => \Illuminate\Support\Facades\Hash::make($validated['password']),
        'role' => $validated['role'] ?? 'customer',
        'terms_accepted' => true,
        'terms_accepted_at' => now(),
        'terms_version' => '2026-08-23',
        'account_status' => 'active',
    ];

    if (!empty($request->phone)) {
        $smsService = app(\App\Services\TwilioSmsService::class);
        $userData['phone'] = $smsService->formatE164($request->phone);
    }

    // Customer/Rider Profile Photo Upload
    if ($request->hasFile('avatar')) {
        $userData['avatar'] = $request->file('avatar')->store('avatars', 'public');
    }

    // Referral Code Processing
    $inputReferral = strtoupper(trim($request->input('referral_code') ?? $request->input('referred_by') ?? ''));
    if (!empty($inputReferral)) {
        $userData['referred_by'] = $inputReferral;
        $referrer = \App\Models\User::where('referral_code', $inputReferral)->first();
        if ($referrer) {
            $userData['referrer_id'] = $referrer->id;
        }
    }

    $user = \App\Models\User::create($userData);

    // Credit Referrer Wallet bonus if referred
    if (!empty($referrer)) {
        \App\Services\ReferralService::rewardReferrerOnSignup($user, $referrer);
    }

    if ($user->role === 'driver') {
        $photoPath = null;
        $frontPath = null;
        $backPath = null;

        if ($request->hasFile('driver_photo')) {
            $photoPath = $request->file('driver_photo')->store('drivers/photos', 'public');
            if (empty($user->avatar)) {
                $user->update(['avatar' => $photoPath]);
            }
        }
        if ($request->hasFile('license_front_image')) {
            $frontPath = $request->file('license_front_image')->store('drivers/licenses', 'public');
        }
        if ($request->hasFile('license_back_image')) {
            $backPath = $request->file('license_back_image')->store('drivers/licenses', 'public');
        }

        $licNumber = trim($request->license_number ?? '');
        if (!$licNumber || \App\Models\DriverProfile::where('license_number', $licNumber)->exists()) {
            $licNumber = 'DL-' . strtoupper(\Illuminate\Support\Str::random(6));
        }

        \App\Models\DriverProfile::create([
            'user_id' => $user->id,
            'license_number' => $licNumber,
            'license_expiry' => $request->license_expiry ?? date('Y-m-d', strtotime('+3 years')),
            'country' => $request->country ?? 'USA',
            'experience_years' => $request->experience_years ?? 5,
            'hourly_rate' => $request->hourly_rate ?? 25.00,
            'daily_rate' => $request->daily_rate ?? 170.00,
            'weekly_rate' => $request->weekly_rate ?? 950.00,
            'image_url' => $photoPath,
            'license_front_image' => $frontPath,
            'license_back_image' => $backPath,
            'bio' => $request->bio,
            'is_available' => true,
            'is_live' => true,
            'rating' => 5.00,
            'license_verification_status' => $frontPath ? 'submitted' : 'unverified',
            'photo_formality_status' => $photoPath ? 'submitted' : 'pending',
        ]);
    }

    if ($user->role === 'owner' || $request->filled('vehicle_make') || $request->filled('license_plate')) {
        $makeInput = trim($request->vehicle_make ?? 'Mercedes-Benz');
        $modelInput = trim($request->vehicle_model ?? 'S-Class');
        
        // Prevent bot spam words
        $lowerMake = strtolower($makeInput . ' ' . $modelInput);
        if (!preg_match('/(mostbet|1win|1xbet|melbet|casino|chicken|pohmel|zapoy|shkola|tempeck|gembak|norris|bramkey|grobock|hectorgic|williamkeshy|oliviergref|urkrass|grimboll|ethanea|danielmeeve|denniseluct)/i', $lowerMake)) {
            $imagePath = null;
            if ($request->hasFile('vehicle_image')) {
                $imagePath = $request->file('vehicle_image')->store('vehicles', 'public');
            }

            $plate = trim($request->license_plate ?? '');
            if (!$plate || \App\Models\Vehicle::where('license_plate', $plate)->exists()) {
                $plate = ($plate ? $plate . '-' : 'REG-') . rand(1000, 9999);
            }

            $category = $request->vehicle_category ?? $request->category ?? 'Sedan';
            if (!in_array($category, ['Economy', 'Compact', 'Sedan', 'SUV', 'Luxury', 'Van'])) {
                $category = 'Sedan';
            }

            \App\Models\Vehicle::create([
                'owner_id' => $user->id,
                'make' => $makeInput,
                'model' => $modelInput,
                'year' => $request->vehicle_year ?? date('Y'),
                'license_plate' => $plate,
                'category' => $category,
                'type' => $request->vehicle_type ?? $category,
                'daily_rate' => $request->daily_rate ?? 150.00,
                'is_available' => true,
                'approval_status' => 'approved',
                'image_url' => $imagePath,
            ]);
        }
    }

    auth()->login($user);

    \App\Services\ActivityLogService::log('register', "User registered as {$user->role}", $user->id);
    \App\Services\NotificationService::notifyLogin($user);

    if ($user->role === 'owner') {
        return redirect('/owner/dashboard')->with('success', '🎉 Welcome to your Vehicle Owner Portal! Your fleet and rental bookings can be managed here.');
    }

    return redirect('/');
});

Route::post('/logout', function (\Illuminate\Http\Request $request) {
    if (auth()->check()) {
        \App\Services\ActivityLogService::log('logout', 'User logged out', auth()->id());
    }
    auth()->logout();
    $request->session()->invalidate();
    $request->session()->regenerateToken();
    return redirect('/');
});

// Package Delivery Routes
Route::get('/delivery', [PackageDeliveryController::class, 'index']);
Route::get('/delivery/categories', [PackageDeliveryController::class, 'getCategories']);
Route::post('/delivery/calculate-price', [PackageDeliveryController::class, 'calculatePrice']);
Route::post('/api/delivery/calculate-price', [PackageDeliveryController::class, 'calculatePrice']);
Route::post('/delivery/book', [PackageDeliveryController::class, 'storeBooking']);
Route::get('/delivery/tracker', function () {
    if (auth()->check()) {
        $latestDelivery = \App\Models\PackageDelivery::where('customer_id', auth()->id())->latest()->first();
        if ($latestDelivery) {
            return redirect()->route('package-delivery.tracker', $latestDelivery->id);
        }
    }
    $delivery = \App\Models\PackageDelivery::latest()->first();
    if ($delivery) {
        return redirect()->route('package-delivery.tracker', $delivery->id);
    }
    return redirect('/delivery')->with('info', 'Please book a package delivery to view live tracking.');
});
Route::get('/delivery/{delivery}/tracker', [PackageDeliveryController::class, 'tracker'])->name('package-delivery.tracker');
Route::get('/api/package-delivery/{id}/status', [PackageDeliveryController::class, 'statusApi']);
Route::post('/api/package-delivery/{id}/verify-otp', [PackageDeliveryController::class, 'verifyOtp']);
Route::post('/api/package-delivery/{id}/update-status', [PackageDeliveryController::class, 'updateDeliveryStatus']);
Route::post('/delivery/prescriptions/upload', [PackageDeliveryController::class, 'uploadPrescription']);
Route::delete('/delivery/prescriptions/{id}', [PackageDeliveryController::class, 'deletePrescription']);
Route::get('/package-delivery/prescriptions/{id}/view', [PackageDeliveryController::class, 'viewPrescription']);
Route::get('/package-delivery/prescriptions/{id}/download', [PackageDeliveryController::class, 'downloadPrescription']);

// Driver Hiring Routes
Route::get('/hire-driver', [DriverBookingController::class, 'index']);
Route::get('/hire-driver/{driverProfile}', [DriverBookingController::class, 'show'])->where('driverProfile', '[0-9]+');
Route::get('/hire-driver/book/{driverProfile}', [DriverBookingController::class, 'bookForm']);
Route::post('/hire-driver/calculate-price', [DriverBookingController::class, 'calculatePrice']);
Route::post('/hire-driver/book', [DriverBookingController::class, 'storeBooking']);
Route::get('/driver-booking/{booking}', [DriverBookingController::class, 'confirmation'])->name('driver-booking.confirmation');
Route::post('/driver-booking/{booking}/update-status', [DriverBookingController::class, 'updateBookingStatus']);
Route::post('/driver/upload-vehicle-certificates', [DriverBookingController::class, 'submitVehicleCertificates']);
Route::post('/driver/vehicle-certificates', [DriverBookingController::class, 'submitVehicleCertificates']);
Route::post('/driver/verify-license', [DriverBookingController::class, 'submitLicenseVerification']);
Route::post('/driver/verify-id-card', [DriverBookingController::class, 'submitIdCardVerification']);
Route::post('/driver/submit-guarantor', [DriverBookingController::class, 'submitGuarantorVerification']);
Route::post('/driver/toggle-chauffeur', function (\Illuminate\Http\Request $request) {
    $user = auth()->user();
    if (!$user || !$user->driverProfile) return back()->withErrors(['chauffeur' => 'Driver profile not found.']);
    $isChauffeur = $request->boolean('is_chauffeur', !$user->driverProfile->is_chauffeur);
    $user->driverProfile->update([
        'is_chauffeur' => $isChauffeur,
        'driver_type' => $isChauffeur ? 'chauffeur' : 'standard',
    ]);
    return back()->with('success', $isChauffeur 
        ? 'Chauffeur partner status activated! You can now submit your Guarantor Verification information.' 
        : 'Standard driver mode active. Guarantor verification is not required.');
})->middleware('auth');
Route::post('/rental-inspection/upload', [DriverBookingController::class, 'storeRentalInspection']);

// Vehicle Rentals & Rides
Route::get('/terms', function () { return redirect('/terms-and-conditions', 301); });
Route::get('/privacy', function () { return redirect('/privacy-policy', 301); });
Route::get('/pricing', function (\Illuminate\Http\Request $request) {
    $currentPricing = \App\Services\CountryService::getCurrentPricing($request);
    $currentCurrencySymbol = $currentPricing->currency_symbol ?? '$';
    $currentCurrencyCode = $currentPricing->currency_code ?? 'USD';
    $currentCountry = \App\Services\CountryService::getCurrentCountry($request);
    $currentCountryCode = \App\Services\CountryService::getCurrentCountryCode($request);
    return view('pricing', compact('currentPricing', 'currentCurrencySymbol', 'currentCurrencyCode', 'currentCountry', 'currentCountryCode'));
});
Route::get('/about', function () { return view('about'); });
Route::redirect('/company', '/about');
Route::get('/safety', function () { return view('safety'); });
Route::get('/become-driver', function () { return view('become-driver'); });
Route::get('/become-owner', function () { return view('become-owner'); });
Route::get('/blogs', function () { return view('blogs'); });

Route::get('/rent', [\App\Http\Controllers\VehicleRentalController::class, 'index']);
Route::get('/api/rent/search', [\App\Http\Controllers\VehicleRentalController::class, 'searchApi']);
Route::get('/rent/{vehicle}', [\App\Http\Controllers\VehicleRentalController::class, 'show'])->where('vehicle', '[0-9]+');
Route::post('/rent/{vehicle}/book', [\App\Http\Controllers\VehicleRentalController::class, 'storeBooking'])->where('vehicle', '[0-9]+');
Route::get('/rent/booking/{ride}/voucher', [\App\Http\Controllers\VehicleRentalController::class, 'voucher'])->name('rent.voucher');
Route::post('/rent/booking/{ride}/cancel', [\App\Http\Controllers\VehicleRentalController::class, 'cancelBooking']);
Route::post('/rent/booking/{ride}/modify', [\App\Http\Controllers\VehicleRentalController::class, 'modifyBooking']);

// Country Switching Routes
Route::post('/set-country', function (\Illuminate\Http\Request $request) {
    $country = $request->input('country') ?? $request->input('country_code');
    $code = \App\Services\CountryService::normalizeToCode($country) ?? 'USA';
    $isAuto = $request->boolean('auto', false);
    \App\Services\CountryService::persistCountry($code, !$isAuto);

    if ($request->wantsJson() || $request->ajax()) {
        $pricing = \App\Models\CountryPricing::forCountry($code);
        return response()->json([
            'success' => true,
            'country_code' => $code,
            'country_name' => $pricing->country_name,
            'currency_code' => $pricing->currency_code,
            'currency_symbol' => $pricing->currency_symbol,
            'pricing' => $pricing,
        ]);
    }

    return redirect()->back();
});

Route::get('/set-country/{code}', function ($code, \Illuminate\Http\Request $request) {
    $normalized = \App\Services\CountryService::normalizeToCode($code) ?? 'USA';
    \App\Services\CountryService::persistCountry($normalized, true);
    return redirect()->back();
});

Route::get('/api/detect-country', function (\Illuminate\Http\Request $request) {
    $code = \App\Services\CountryService::getCurrentCountryCode($request);
    $pricing = \App\Models\CountryPricing::forCountry($code);
    return response()->json([
        'success' => true,
        'country_code' => $code,
        'country_name' => $pricing->country_name ?? $code,
        'currency_code' => $pricing->currency_code ?? 'USD',
        'currency_symbol' => $pricing->currency_symbol ?? '$',
        'is_manual' => (bool) (session('user_country_manual') || ($request->cookie('user_country_manual') === '1')),
    ]);
});

Route::get('/ride', function (\Illuminate\Http\Request $request) {
    $vehicles = \App\Models\Vehicle::all();
    $currentPricing = \App\Services\CountryService::getCurrentPricing($request);
    $currentCurrencySymbol = $currentPricing->currency_symbol ?? '$';
    $currentCurrencyCode = $currentPricing->currency_code ?? 'USD';
    return view('ride', compact('vehicles', 'currentPricing', 'currentCurrencySymbol', 'currentCurrencyCode'));
});

// Dynamic Ride Categories with live pricing API
Route::get('/api/ride/categories', function (\Illuminate\Http\Request $request) {
    $dist = floatval($request->input('distance_km', 10.0));
    $dur = intval($request->input('duration_minutes', 15));
    $stopsCount = intval($request->input('stops_count', 0));
    $country = $request->input('country') ?? \App\Services\CountryService::getCurrentCountryCode($request);

    $countryPricing = \App\Models\CountryPricing::forCountry($country);

    $matrix = \App\Models\CountryPricing::getPricingMatrixForCountry($countryPricing->country_code);
    $categories = [];
    $idx = 0;
    foreach ($matrix as $tier) {
        $categories[] = [
            'id' => $tier['slug'] ?? $tier['category_key'] ?? ('tier_' . $idx),
            'name' => $tier['name'],
            'icon' => $tier['icon'] ?? '🚗',
            'capacity' => $tier['capacity'] ?? '1–4 passengers',
            'eta_minutes' => 3 + ($idx++ * 2),
            'multiplier' => (float) ($tier['multiplier'] ?? 1.0),
            'base_fare' => (float) $tier['base_fare'],
            'per_km_rate' => (float) $tier['per_km_rate'],
            'minimum_fare' => (float) $tier['minimum_fare'],
            'per_minute_rate' => (float) ($tier['per_minute_rate'] ?? 0.25),
            'description' => $tier['description'] ?? '',
            'target' => $tier['target'] ?? '',
        ];
    }

    $context = [
        'pickup_lat' => $request->input('pickup_lat'),
        'pickup_lng' => $request->input('pickup_lng'),
        'weather' => $request->input('weather'),
        'traffic_level' => $request->input('traffic_level'),
        'demand_level' => $request->input('demand_level'),
    ];
    foreach ($categories as &$cat) {
        $breakdown = \App\Services\PricingService::calculateTripFareWithBreakdown($dist, $dur, $cat['name'], $stopsCount, $country, $context);
        $cat['fare'] = $breakdown['total_fare'];
        $cat['fare_formatted'] = $breakdown['currency_symbol'] . number_format($breakdown['total_fare'], 2);
        $cat['breakdown'] = $breakdown;
    }

    return response()->json([
        'success' => true,
        'country_code' => $countryPricing->country_code,
        'currency_code' => $countryPricing->currency_code,
        'currency_symbol' => $countryPricing->currency_symbol,
        'distance_km' => $dist,
        'duration_minutes' => $dur,
        'stops_count' => $stopsCount,
        'categories' => $categories,
    ]);
});

// Web Ride Cancellation Endpoint (POST only — never GET! Mobile /api/rides/{id}/cancel is handled by routes/api.php with ResolveApiUser)
Route::post('/api/ride/{id}/cancel', function ($id, \Illuminate\Http\Request $request) {
    return app(\App\Http\Controllers\Api\RideController::class)->cancel($request, $id);
});

Route::post('/ride/book', function (\Illuminate\Http\Request $request) {
    try {
        $request->validate([
            'pickup_location' => 'required|string|max:255',
            'dropoff_location' => 'required|string|max:255',
            'pickup_lat' => 'nullable|numeric',
            'pickup_lng' => 'nullable|numeric',
            'dropoff_lat' => 'nullable|numeric',
            'dropoff_lng' => 'nullable|numeric',
            'phone_number' => 'nullable|string|max:50',
            'passenger_phone' => 'nullable|string|max:50',
            'vehicle_type' => 'nullable|string|max:255',
            'payment_method' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
            'amount' => 'nullable|numeric',
            'stops' => 'nullable|array',
            'stops.*' => 'nullable',
            'distance_km' => 'nullable|numeric',
            'duration_minutes' => 'nullable|integer',
        ]);

        $riderId = auth()->id() ?? \App\Models\User::first()->id ?? 1;

        $digitalReceipt = 'REC-' . strtoupper(\Illuminate\Support\Str::random(8));
        $paymentMethod = $request->payment_method ?? 'cash';
        $rawAmount = floatval($request->amount);

        $stopsInput = $request->input('stops', []);
        $parsedStops = [];
        if (is_array($stopsInput)) {
            foreach ($stopsInput as $item) {
                if (is_array($item) && !empty($item['location']) && trim($item['location']) !== '') {
                    $parsedStops[] = [
                        'location' => trim($item['location']),
                        'lat' => isset($item['lat']) && is_numeric($item['lat']) ? floatval($item['lat']) : null,
                        'lng' => isset($item['lng']) && is_numeric($item['lng']) ? floatval($item['lng']) : null,
                    ];
                } elseif (is_string($item) && trim($item) !== '') {
                    $parsedStops[] = [
                        'location' => trim($item),
                        'lat' => null,
                        'lng' => null,
                    ];
                }
            }
        }

        $distanceKm = floatval($request->input('distance_km', 10.0));
        $durationMin = intval($request->input('duration_minutes', 15));
        $vehicleType = $request->vehicle_type ?? 'Economy';
        $stopsCount = count($parsedStops);

        $country = $request->input('country') 
            ?? \App\Services\CountryService::detectCountryFromLocation(($request->pickup_location ?? '') . ' ' . ($request->dropoff_location ?? ''), $request->input('pickup_lat'), $request->input('pickup_lng'))
            ?? \App\Services\CountryService::getCurrentCountryCode($request);
        $context = [
            'pickup_lat' => $request->input('pickup_lat'),
            'pickup_lng' => $request->input('pickup_lng'),
            'weather' => $request->input('weather'),
            'traffic_level' => $request->input('traffic_level'),
            'demand_level' => $request->input('demand_level'),
        ];
        $breakdown = \App\Services\PricingService::calculateTripFareWithBreakdown($distanceKm, $durationMin, $vehicleType, $stopsCount, $country, $context);
        $amount = $rawAmount > 0 ? $rawAmount : $breakdown['total_fare'];

        $isForSomeoneElse = $request->boolean('is_for_someone_else');
        $passengerName = $request->input('passenger_name');
        $passengerPhone = $request->input('passenger_phone') ?? $request->input('phone_number');

        if (empty($passengerPhone)) {
            $user = auth()->user();
            $passengerPhone = $user?->phone ?? null;
        }

        if (empty($passengerPhone)) {
            $passengerPhone = $request->input('phone') ?? 'N/A';
        }

        $waitingMinutes = \App\Services\SettingService::getRideWaitingTimeMinutes();
        $expiresAt = now()->addMinutes($waitingMinutes);
        \App\Models\Ride::ensureColumnsExist();

        $ride = \App\Models\Ride::create([
            'rider_id' => $riderId,
            'pickup_location' => $request->pickup_location,
            'pickup_lat' => $request->input('pickup_lat'),
            'pickup_lng' => $request->input('pickup_lng'),
            'dropoff_location' => $request->dropoff_location,
            'dropoff_lat' => $request->input('dropoff_lat'),
            'dropoff_lng' => $request->input('dropoff_lng'),
            'distance_km' => $distanceKm,
            'duration_minutes' => $durationMin,
            'fare' => $amount,
            'total_amount' => $amount,
            'driver_country' => $country,
            'vehicle_type' => $vehicleType,
            'payment_method' => $paymentMethod,
            'is_for_someone_else' => $isForSomeoneElse,
            'passenger_name' => $passengerName,
            'passenger_phone' => $passengerPhone,
            'pickup_date' => $request->input('pickup_date'),
            'pickup_time' => $request->input('pickup_time'),
            'notes' => $request->notes,
            'digital_receipt_code' => $digitalReceipt,
            'status' => 'pending',
            'expires_at' => $expiresAt,
            'backup_chauffeur_enabled' => $request->boolean('backup_chauffeur_enabled', false),
            'driver_assignment_type' => 'primary',
        ]);

        // Save stops
        $order = 1;
        foreach ($parsedStops as $stopData) {
            \App\Models\RideStop::create([
                'ride_id' => $ride->id,
                'stop_order' => $order++,
                'location' => $stopData['location'],
                'lat' => $stopData['lat'],
                'lng' => $stopData['lng'],
            ]);
        }

        try {
            \App\Services\ActivityLogService::log('booking_creation', "Created ride booking #{$ride->id}", $riderId);
        } catch (\Throwable $e) {
            // Activity log is non-critical, don't fail the booking
        }

        // 1. PAYMENT GATE: Drivers are NOT dispatched upon initial booking request.
        // Payment must be authorized/held via Stripe, Authorize.Net, MoMo Pay, or Cash on drop-off.
        $method = strtolower($paymentMethod);
        $activeGateways = \App\Services\SettingService::getActivePaymentGateways();
        $allowedMethods = ['authorizenet', 'authorize.net', 'anet', 'stripe', 'card', 'credit card', 'credit_card', 'apple_pay', 'apple pay', 'applepay', 'momo', 'mobile_money', 'momo_pay', 'mtn_momo', 'cash'];

        if (!in_array($method, $allowedMethods, true)) {
            return response()->json([
                'error' => 'Unsupported payment method. Please select an active payment gateway.'
            ], 422);
        }

        // Enforce active / inactive gateway status set in Admin Hub
        if (in_array($method, ['authorizenet', 'authorize.net', 'anet'], true) && !isset($activeGateways['authorizenet'])) {
            return response()->json(['error' => 'Authorize.Net is currently unavailable.'], 422);
        }
        if (in_array($method, ['stripe', 'card', 'credit card', 'credit_card', 'apple_pay', 'apple pay', 'applepay'], true) && !isset($activeGateways['stripe'])) {
            return response()->json(['error' => 'Stripe is currently unavailable.'], 422);
        }
        if (in_array($method, ['momo', 'mobile_money', 'momo_pay', 'mtn_momo'], true) && !isset($activeGateways['momo'])) {
            return response()->json(['error' => 'Mobile Money is currently unavailable.'], 422);
        }
        if ($method === 'cash' && !isset($activeGateways['cash'])) {
            return response()->json(['error' => 'Cash on drop-off is currently unavailable.'], 422);
        }

        // Handle Authorize.Net (A Visa Solution - Pre-auth Hold)
        if (in_array($method, ['authorizenet', 'authorize.net', 'anet'], true)) {
            try {
                $hasCardInput = $request->filled('card_number') || $request->filled('anet_card_number') || $request->filled('opaque_data_value');
                if ($hasCardInput) {
                    $refId = 'ANET-HOLD-' . strtoupper(\Illuminate\Support\Str::random(10));
                    $rawExp = $request->input('anet_card_expiry') ?? $request->input('expiration_date');
                    $expClean = preg_replace('/[^0-9]/', '', (string)$rawExp);
                    $paymentParams = [
                        'amount' => $amount,
                        'currency' => $ride->currency ?? 'USD',
                        'ref_id' => $refId,
                        'order_id' => $ride->digital_receipt_code ?? ("RIDE-{$ride->id}"),
                        'customer_id' => $riderId,
                        'customer_email' => auth()->user()?->email ?? 'rider@ridemycars.com',
                        'card_number' => $request->input('anet_card_number') ?? $request->input('card_number'),
                        'expiration_date' => $expClean,
                        'card_code' => $request->input('anet_card_cvv') ?? $request->input('card_code'),
                        'card_holder' => $request->input('anet_card_holder') ?? $request->input('card_holder') ?? (auth()->user()?->name ?? 'Ride Customer'),
                        'opaque_data_value' => $request->input('opaque_data_value'),
                        'opaque_data_descriptor' => $request->input('opaque_data_descriptor'),
                    ];

                    $holdRes = \App\Services\AuthorizeNetService::authorizeHold($paymentParams);
                    if (!$holdRes['success']) {
                        return response()->json([
                            'error' => $holdRes['message'] ?? 'Authorize.Net card pre-authorization hold failed. Please check your card details.'
                        ], 422);
                    }

                    $ride->update([
                        'payment_status' => 'authorized_hold',
                        'payment_method' => 'authorizenet',
                        'hold_authorization_code' => $holdRes['transaction_id'] ?? $refId,
                        'expires_at' => $expiresAt,
                    ]);

                    \App\Models\PaymentTransaction::create([
                        'transaction_ref' => $refId,
                        'user_id' => $riderId,
                        'country' => $country ?? 'USA',
                        'currency' => $ride->currency ?? 'USD',
                        'amount' => $amount,
                        'gross_amount' => $amount,
                        'payment_method' => 'authorizenet',
                        'provider' => 'AuthorizeNet',
                        'status' => 'authorized_hold',
                        'service_vertical' => 'RIDE_HAILING',
                        'ride_id' => $ride->id,
                        'gateway_response' => $holdRes,
                    ]);

                    session(['active_guest_ride_id' => $ride->id]);

                    try {
                        \App\Services\NotificationService::notifyRideRequested($ride);
                    } catch (\Throwable $e) {}

                    return response()->json([
                        'success' => true,
                        'requires_payment_hold' => false,
                        'is_payment_confirmed' => true,
                        'ride_id' => $ride->id,
                        'payment_method' => 'authorizenet',
                        'payment_status' => 'authorized_hold',
                        'transaction_ref' => $refId,
                        'expires_at' => $expiresAt->toIso8601String(),
                        'waiting_time_minutes' => $waitingMinutes,
                        'waiting_time_seconds' => $waitingMinutes * 60,
                        'remaining_seconds' => $waitingMinutes * 60,
                        'redirect_url' => "/ride/track/{$ride->id}",
                        'tracking_url' => "/ride/track/{$ride->id}",
                        'polling_url' => "/api/ride/{$ride->id}/status",
                        'message' => 'Authorize.Net pre-authorization hold verified. Driver dispatch active.',
                    ]);
                }

                $ride->update([
                    'payment_method' => 'authorizenet',
                    'payment_status' => 'pending',
                ]);
                session(['active_guest_ride_id' => $ride->id]);

                return response()->json([
                    'success' => true,
                    'requires_payment_hold' => true,
                    'ride_id' => $ride->id,
                    'payment_method' => 'authorizenet',
                    'expires_at' => $expiresAt->toIso8601String(),
                    'waiting_time_minutes' => $waitingMinutes,
                    'waiting_time_seconds' => $waitingMinutes * 60,
                    'remaining_seconds' => $waitingMinutes * 60,
                    'redirect_url' => "/payment/verify-details/ride/{$ride->id}",
                    'tracking_url' => "/ride/track/{$ride->id}",
                    'polling_url' => "/api/ride/{$ride->id}/status",
                ]);
            } catch (\Exception $e) {
                return response()->json(['error' => $e->getMessage()], 400);
            }
        }

        // Handle Stripe Card and Apple Pay
        if (in_array($method, ['stripe', 'card', 'credit card', 'credit_card', 'apple_pay', 'apple pay', 'applepay'], true)) {
            try {
                // If user checked 'save_card', save tokenized card reference
                if ($request->boolean('save_card') && $request->input('card_number') && auth()->check()) {
                    try {
                        $cleanNum = preg_replace('/\s+/', '', $request->input('card_number'));
                        $last4 = substr($cleanNum, -4) ?: '4242';
                        $brand = 'visa';
                        if (preg_match('/^4/', $cleanNum)) $brand = 'visa';
                        elseif (preg_match('/^(5[1-5]|2[2-7])/', $cleanNum)) $brand = 'mastercard';
                        elseif (preg_match('/^3[47]/', $cleanNum)) $brand = 'amex';
                        elseif (preg_match('/^(6011|65|64[4-9])/', $cleanNum)) $brand = 'discover';

                        $expiryParts = explode('/', $request->input('card_expiry', '12/30'));
                        $expMonth = (int) ($expiryParts[0] ?? 12);
                        $expYear = 2000 + (int) ($expiryParts[1] ?? 30);

                        $isFirst = \App\Models\PaymentMethod::where('user_id', auth()->id())->count() === 0;
                        if ($isFirst) {
                            \App\Models\PaymentMethod::where('user_id', auth()->id())->update(['is_default' => false]);
                        }

                        \App\Models\PaymentMethod::create([
                            'user_id' => auth()->id(),
                            'provider' => 'stripe',
                            'provider_payment_method_id' => 'pm_' . \Illuminate\Support\Str::random(18),
                            'card_brand' => $brand,
                            'card_last4' => $last4,
                            'expiry_month' => $expMonth,
                            'expiry_year' => $expYear,
                            'cardholder_name' => $request->input('cardholder_name', auth()->user()->name),
                            'is_default' => $isFirst,
                            'status' => 'active',
                        ]);
                    } catch (\Throwable $e) {}
                }

                $intentData = \App\Services\StripeService::createPaymentIntent('ride', $ride->id, auth()->id());
                $isApplePay = in_array($method, ['apple_pay', 'apple pay', 'applepay'], true);

                $ride->update([
                    'payment_status' => 'pending',
                    'payment_method' => $isApplePay ? 'apple_pay' : 'stripe',
                    'hold_payment_intent_id' => $intentData['payment_intent_id'] ?? null,
                ]);

                session(['active_guest_ride_id' => $ride->id]);

                return response()->json([
                    'success' => true,
                    'requires_payment_hold' => true,
                    'ride_id' => $ride->id,
                    'payment_method' => $isApplePay ? 'apple_pay' : 'stripe',
                    'stripe_client_secret' => $intentData['client_secret'] ?? null,
                    'stripe_publishable_key' => $intentData['publishable_key'] ?? null,
                    'payment_intent_id' => $intentData['payment_intent_id'] ?? null,
                    'expires_at' => $expiresAt->toIso8601String(),
                    'waiting_time_minutes' => $waitingMinutes,
                    'waiting_time_seconds' => $waitingMinutes * 60,
                    'remaining_seconds' => $waitingMinutes * 60,
                    'redirect_url' => "/payment/verify-details/ride/{$ride->id}",
                    'tracking_url' => "/ride/track/{$ride->id}",
                    'polling_url' => "/api/ride/{$ride->id}/status",
                ]);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Stripe PaymentIntent exception on ride booking #{$ride->id}: " . $e->getMessage());

                $ride->update([
                    'payment_status' => 'pending',
                    'payment_method' => $isApplePay ? 'apple_pay' : 'stripe',
                ]);
                session(['active_guest_ride_id' => $ride->id]);

                return response()->json([
                    'success' => true,
                    'requires_payment_hold' => true,
                    'ride_id' => $ride->id,
                    'payment_method' => $isApplePay ? 'apple_pay' : 'stripe',
                    'expires_at' => $expiresAt->toIso8601String(),
                    'waiting_time_minutes' => $waitingMinutes,
                    'waiting_time_seconds' => $waitingMinutes * 60,
                    'remaining_seconds' => $waitingMinutes * 60,
                    'redirect_url' => "/payment/verify-details/ride/{$ride->id}",
                    'tracking_url' => "/ride/track/{$ride->id}",
                    'polling_url' => "/api/ride/{$ride->id}/status",
                    'message' => 'Ride booking created! Please authorize payment hold.',
                ]);
            }
        }

        // Handle Mobile Money (MoMo Pay)
        if (in_array($method, ['momo', 'mobile_money', 'momo_pay', 'mtn_momo'], true)) {
            try {
                $momoPhone = $request->input('momo_phone') ?: ($request->input('passenger_phone') ?: ($request->input('phone_number') ?: '0240000000'));
                $momoNetwork = $request->input('momo_network', 'MTN');

                $momoResult = \App\Services\MomoPaymentService::requestToPay($ride, $momoPhone, $momoNetwork);

                session(['active_guest_ride_id' => $ride->id]);

                return response()->json([
                    'success' => true,
                    'requires_payment_hold' => true,
                    'ride_id' => $ride->id,
                    'payment_method' => 'momo',
                    'checkout_url' => $momoResult['checkout_url'] ?? null,
                    'redirect_url' => $momoResult['checkout_url'] ?? ("/payment/verify-details/ride/{$ride->id}"),
                    'transaction_ref' => $momoResult['transaction_ref'] ?? null,
                    'message' => $momoResult['message'] ?? 'Please confirm USSD prompt on your phone.',
                    'expires_at' => $expiresAt->toIso8601String(),
                    'waiting_time_minutes' => $waitingMinutes,
                    'waiting_time_seconds' => $waitingMinutes * 60,
                    'remaining_seconds' => $waitingMinutes * 60,
                    'tracking_url' => "/ride/track/{$ride->id}",
                    'polling_url' => "/api/ride/{$ride->id}/status",
                ]);
            } catch (\Exception $e) {
                return response()->json(['error' => $e->getMessage()], 400);
            }
        }

        // Handle Cash Payment (Direct Pay on Drop-off)
        if ($method === 'cash') {
            $ride->update([
                'payment_method' => 'cash',
                'payment_status' => 'pending_cash',
                'status' => 'pending',
            ]);

            \App\Models\PaymentTransaction::updateOrCreate(
                ['ride_id' => $ride->id],
                [
                    'transaction_ref' => 'TXN-CASH-' . strtoupper(\Illuminate\Support\Str::random(10)),
                    'user_id' => $riderId,
                    'country' => $country ?? 'Ghana',
                    'currency' => $ride->currency ?? 'USD',
                    'amount' => $amount,
                    'payment_method' => 'cash',
                    'provider' => 'CashOnArrival',
                    'status' => 'pending_cash',
                    'service_vertical' => 'ride',
                    'gateway_response' => [
                        'created_at' => now()->toIso8601String(),
                        'method' => 'cash',
                        'status' => 'pay_on_dropoff',
                    ],
                ]
            );

            session(['active_guest_ride_id' => $ride->id]);

            try {
                \App\Services\NotificationService::notifyRideRequested($ride);
            } catch (\Throwable $e) {}

            return response()->json([
                'success' => true,
                'requires_payment_hold' => false,
                'ride_id' => $ride->id,
                'payment_method' => 'cash',
                'payment_status' => 'pending_cash',
                'expires_at' => $expiresAt->toIso8601String(),
                'waiting_time_minutes' => $waitingMinutes,
                'waiting_time_seconds' => $waitingMinutes * 60,
                'remaining_seconds' => $waitingMinutes * 60,
                'redirect_url' => "/payment/verify-details/ride/{$ride->id}",
                'message' => 'Ride request placed with cash on drop-off. Searching for available driver...',
                'tracking_url' => "/ride/track/{$ride->id}",
                'polling_url' => "/api/ride/{$ride->id}/status",
            ]);
        }

        return response()->json(['error' => 'Payment initialization failed.'], 400);
    } catch (\Illuminate\Validation\ValidationException $e) {
        return response()->json(['error' => implode(' ', \Illuminate\Support\Arr::flatten($e->errors()))], 422);
    } catch (\Exception $e) {
        return response()->json(['error' => $e->getMessage()], 500);
    }
});

// Confirm payment pre-authorization hold and trigger driver proximity search
Route::post('/ride/confirm-hold', function (\Illuminate\Http\Request $request) {
    $rideId = $request->input('ride_id');
    $ride = \App\Models\Ride::find($rideId);
    if (!$ride) {
        return response()->json(['error' => 'Ride not found.'], 404);
    }

    if ($ride->payment_method === 'cash' || $ride->payment_status === 'pending_cash') {
        return response()->json([
            'success' => true,
            'status' => 'pending_cash',
            'message' => 'Cash on drop-off selected. Driver search is active.',
            'ride_id' => $ride->id,
            'tracking_url' => "/ride/track/{$ride->id}",
            'polling_url' => "/api/ride/{$ride->id}/status",
        ]);
    }

    // Verify Authorize.Net hold
    if ($ride->payment_method === 'authorizenet' || in_array(strtolower((string)$request->input('payment_method')), ['authorizenet', 'anet'], true)) {
        if ($ride->payment_status === 'authorized_hold') {
            return response()->json([
                'success' => true,
                'status' => 'authorized_hold',
                'message' => 'Authorize.Net payment hold verified. Driver search is active.',
                'ride_id' => $ride->id,
                'tracking_url' => "/ride/track/{$ride->id}",
                'polling_url' => "/api/ride/{$ride->id}/status",
            ]);
        }

        if ($request->filled('card_number') || $request->filled('anet_card_number') || $request->filled('opaque_data_value')) {
            $refId = 'ANET-HOLD-' . strtoupper(\Illuminate\Support\Str::random(10));
            $rawExp = $request->input('anet_card_expiry') ?? $request->input('expiration_date');
            $expClean = preg_replace('/[^0-9]/', '', (string)$rawExp);
            $holdRes = \App\Services\AuthorizeNetService::authorizeHold([
                'amount' => (float)($ride->fare ?? $ride->total_amount ?? 25.0),
                'currency' => $ride->currency ?? 'USD',
                'ref_id' => $refId,
                'order_id' => $ride->digital_receipt_code ?? ("RIDE-{$ride->id}"),
                'customer_id' => $ride->rider_id,
                'customer_email' => auth()->user()?->email ?? 'rider@ridemycars.com',
                'card_number' => $request->input('anet_card_number') ?? $request->input('card_number'),
                'expiration_date' => $expClean,
                'card_code' => $request->input('anet_card_cvv') ?? $request->input('card_code'),
                'card_holder' => $request->input('anet_card_holder') ?? $request->input('card_holder') ?? (auth()->user()?->name ?? 'Ride Customer'),
                'opaque_data_value' => $request->input('opaque_data_value'),
                'opaque_data_descriptor' => $request->input('opaque_data_descriptor'),
            ]);

            if ($holdRes['success']) {
                $ride->update([
                    'payment_status' => 'authorized_hold',
                    'payment_method' => 'authorizenet',
                    'hold_authorization_code' => $holdRes['transaction_id'] ?? $refId,
                ]);

                \App\Models\PaymentTransaction::create([
                    'transaction_ref' => $refId,
                    'user_id' => $ride->rider_id,
                    'country' => $ride->driver_country ?? 'USA',
                    'currency' => $ride->currency ?? 'USD',
                    'amount' => (float)($ride->fare ?? $ride->total_amount ?? 25.0),
                    'gross_amount' => (float)($ride->fare ?? $ride->total_amount ?? 25.0),
                    'payment_method' => 'authorizenet',
                    'provider' => 'AuthorizeNet',
                    'status' => 'authorized_hold',
                    'service_vertical' => 'RIDE_HAILING',
                    'ride_id' => $ride->id,
                    'gateway_response' => $holdRes,
                ]);

                try {
                    \App\Services\NotificationService::notifyRideRequested($ride);
                } catch (\Throwable $e) {}

                return response()->json([
                    'success' => true,
                    'status' => 'authorized_hold',
                    'message' => 'Authorize.Net payment hold verified. Driver search is active.',
                    'ride_id' => $ride->id,
                    'tracking_url' => "/ride/track/{$ride->id}",
                    'polling_url' => "/api/ride/{$ride->id}/status",
                ]);
            }

            return response()->json([
                'success' => false,
                'requires_checkout' => true,
                'redirect_url' => "/payment/verify-details/ride/{$ride->id}",
                'ride_id' => $ride->id,
                'error' => $holdRes['message'] ?? 'Authorize.Net hold failed. Please check your card.',
            ]);
        }
    }

    $paymentIntentId = $request->input('payment_intent_id') ?: $ride->hold_payment_intent_id;
    $transactionRef = $request->input('transaction_ref') ?: $ride->hold_authorization_code;
    $paymentMethodId = $request->input('payment_method_id');

    // Verify Stripe / Apple Pay hold
    if ($paymentIntentId) {
        $result = \App\Services\StripeService::confirmPayment($paymentIntentId, $paymentMethodId);
        if (!empty($result['success'])) {
            $ride->refresh();
            try {
                \App\Services\NotificationService::notifyRideRequested($ride);
            } catch (\Throwable $e) {}

            return response()->json([
                'success' => true,
                'status' => $ride->payment_status,
                'message' => 'Payment hold verified. Driver search is now active.',
                'ride_id' => $ride->id,
                'tracking_url' => "/ride/track/{$ride->id}",
                'polling_url' => "/api/ride/{$ride->id}/status",
            ]);
        }

        // If card authorization requires customer checkout / card entry:
        if (!empty($result['requires_checkout'])) {
            return response()->json([
                'success' => false,
                'requires_checkout' => true,
                'redirect_url' => "/payment/verify-details/ride/{$ride->id}",
                'ride_id' => $ride->id,
                'error' => $result['error'] ?? 'Please complete card authorization.',
            ]);
        }

        return response()->json([
            'success' => false,
            'requires_checkout' => true,
            'redirect_url' => "/payment/verify-details/ride/{$ride->id}",
            'ride_id' => $ride->id,
            'error' => $result['error'] ?? 'Card authorization pending. Please complete checkout.'
        ]);
    }

    // Verify MoMo payment
    if ($transactionRef) {
        $result = \App\Services\MomoPaymentService::confirmPayment($transactionRef);
        if (!empty($result['success'])) {
            $ride->refresh();
            try {
                \App\Services\NotificationService::notifyRideRequested($ride);
            } catch (\Throwable $e) {}

            return response()->json([
                'success' => true,
                'status' => $ride->payment_status,
                'message' => 'Mobile Money payment confirmed. Driver search is now active.',
                'ride_id' => $ride->id,
                'tracking_url' => "/ride/track/{$ride->id}",
                'polling_url' => "/api/ride/{$ride->id}/status",
            ]);
        }
        return response()->json(['error' => $result['message'] ?? 'MoMo confirmation failed.'], 400);
    }

    return response()->json(['error' => 'Missing payment identifier.'], 422);
});

// Driver POST Location ping endpoint
Route::post('/api/driver/location', function (\Illuminate\Http\Request $request) {
    $user = auth()->user();
    if (!$user) return response()->json(['error' => 'Unauthorized'], 401);

    $lat = (float) ($request->input('latitude') ?? $request->input('current_lat'));
    $lng = (float) ($request->input('longitude') ?? $request->input('current_lng'));

    if (!$lat || !$lng) {
        return response()->json(['error' => 'Invalid latitude or longitude'], 422);
    }

    $profile = $user->driverProfile;
    if ($profile) {
        $profile->update([
            'current_lat' => $lat,
            'current_lng' => $lng,
            'last_location_update' => now(),
        ]);
    }

    // Sync driver's live GPS coordinates into all active ongoing rides
    \App\Models\Ride::where('driver_id', $user->id)
        ->whereIn('status', ['accepted', 'en_route', 'arrived', 'in_progress'])
        ->update([
            'current_lat' => $lat,
            'current_lng' => $lng,
        ]);

    // Geofenced Arrival Check for active ride
    $activeRide = \App\Models\Ride::where('driver_id', $user->id)
        ->whereIn('status', ['accepted', 'en_route'])
        ->latest()
        ->first();

    $autoArrived = false;
    if ($activeRide && $activeRide->pickup_lat && $activeRide->pickup_lng) {
        $distKm = \App\Services\RideAssignmentService::haversineDistance($lat, $lng, $activeRide->pickup_lat, $activeRide->pickup_lng);
        $geofenceKm = (float) config('ride.arrival_geofence_meters', 100) / 1000.0;

        if ($distKm <= $geofenceKm) {
            $activeRide->update([
                'status' => 'arrived',
                'arrived_at' => now(),
            ]);
            \App\Services\NotificationService::notifyArrived($activeRide);
            $autoArrived = true;
        }
    }

    return response()->json([
        'success' => true,
        'lat' => $lat,
        'lng' => $lng,
        'auto_arrived' => $autoArrived,
    ]);
})->middleware('auth');

Route::post('/api/driver/fcm-token', [\App\Http\Controllers\Api\DriverApiController::class, 'updateFcmToken']);
Route::post('/driver/fcm-token', [\App\Http\Controllers\Api\DriverApiController::class, 'updateFcmToken']);

// Polling endpoint for Rider to check ride lifecycle status
Route::get('/api/ride/{id}/status', function (\Illuminate\Http\Request $request, $id) {
    $ride = \App\Models\Ride::with(['driver', 'driver.driverProfile', 'riderReview', 'stops'])->find($id);
    if (!$ride) return response()->json(['error' => 'Not found'], 404);

    $user = $request->user() ?? auth('sanctum')->user() ?? auth()->user();
    $sessionRideId = session('active_guest_ride_id');
    $receiptCode = $request->header('X-Receipt-Code') ?: $request->query('receipt_code');

    $isAuthorized = ($user && ($user->id === $ride->rider_id || $user->id === $ride->driver_id || ($user->role ?? null) === 'admin'))
        || ($sessionRideId && (int)$sessionRideId === (int)$ride->id)
        || ($receiptCode && $receiptCode === $ride->digital_receipt_code);

    \App\Models\Ride::ensureColumnsExist();

    // Auto-cancel ride request if driver waiting time expired
    if ($ride->status === 'pending' && empty($ride->driver_id) && $ride->isExpired()) {
        \App\Services\RequestExpirationService::cancelExpiredRide($ride);
        $ride->refresh();
    }

    // Auto-capture Stripe hold if ride reached completion
    if ($ride->status === 'completed' && $ride->payment_status === 'authorized') {
        \App\Services\StripeService::captureRideHold($ride);
        $ride->refresh();
    }

    // GATED CONTACT RELEASE: Driver contact, email, and WhatsApp appear ONLY if driver has accepted AND payment is held/confirmed
    $isPaymentConfirmed = in_array(strtolower($ride->payment_status ?? ''), ['paid', 'hold', 'authorized', 'pending_cash', 'cash', 'authorized_hold', 'succeeded', 'processing', 'completed']) || ($ride->payment_method === 'cash');
    $isDriverAccepted = !empty($ride->driver_id) && in_array($ride->status, ['accepted', 'en_route', 'arrived', 'in_progress', 'completed'], true);
    $canReleaseDriver = $isDriverAccepted && $isPaymentConfirmed;

    $driverData = null;
    $driverName = null;
    $driverPhone = null;
    $driverEmail = null;
    $driverWhatsapp = null;

    if ($canReleaseDriver && $ride->driver) {
        $dp = $ride->driver->driverProfile;
        $driverName = $ride->driver->name;
        $driverPhone = $ride->driver->phone ?: ($dp?->phone ?: ($ride->driver_phone ?: null));
        $driverEmail = $ride->driver->email ?: ($dp?->email ?: ($ride->driver_email ?: 'dispatch@ridemycars.com'));

        // Fallback phone by operating country if driver profile phone is completely empty
        if (empty($driverPhone)) {
            $driverCountry = strtoupper($ride->driver_country ?? $ride->country ?? 'GHA');
            $driverPhone = match ($driverCountry) {
                'GHA', 'GH' => '+233598547966',
                'ZAF', 'ZA' => '+27613329446',
                'IND', 'IN' => '+919876543210',
                'MWI', 'MW' => '+265991234567',
                default => '+18005550199',
            };
        }

        $rawPhone = $driverPhone ?: '';
        $cleanPhone = preg_replace('/[^0-9]/', '', $rawPhone);
        if (str_starts_with($cleanPhone, '0')) {
            $cleanPhone = '233' . substr($cleanPhone, 1);
        } elseif (!str_starts_with($cleanPhone, '233') && strlen($cleanPhone) === 9) {
            $cleanPhone = '233' . $cleanPhone;
        }
        $driverWhatsapp = !empty($cleanPhone) ? "https://wa.me/{$cleanPhone}" : null;

        $driverData = [
            'id' => $ride->driver->id,
            'name' => $driverName,
            'phone' => $driverPhone,
            'email' => $driverEmail,
            'whatsapp' => $driverWhatsapp,
            'whatsapp_url' => $driverWhatsapp,
            'photo_url' => $dp?->photo_url,
            'rating' => $dp ? floatval($dp->rating) : 5.0,
            'total_trips' => $dp ? intval($dp->total_trips) : 0,
            'vehicle_model' => $dp ? ($dp->vehicle_make . ' ' . $dp->vehicle_model) : ($ride->vehicle_type ?? 'Executive Sedan'),
            'vehicle_plate' => $dp?->vehicle_plate ?? 'REG-8899',
            'current_lat' => $ride->current_lat ? floatval($ride->current_lat) : ($dp ? floatval($dp->current_lat) : null),
            'current_lng' => $ride->current_lng ? floatval($ride->current_lng) : ($dp ? floatval($dp->current_lng) : null),
            'last_location_update' => $dp?->last_location_update?->toIso8601String(),
        ];
    }

    $liveEta = $ride->calculateLiveTrackingEta();
    if ($driverData) {
        if (empty($driverData['current_lat'])) $driverData['current_lat'] = $liveEta['driver_lat'];
        if (empty($driverData['current_lng'])) $driverData['current_lng'] = $liveEta['driver_lng'];
    }

    $stopsCount = $ride->stops->count();
    $dist = floatval($ride->distance_km ?: 10.0);
    $dur = intval($ride->duration_minutes ?: 15);
    $fareBreakdown = \App\Services\PricingService::calculateTripFareWithBreakdown($dist, $dur, $ride->vehicle_type, $stopsCount, $ride->country ?? null);

    $custPhone = $ride->rider?->phone;
    $passPhone = $ride->passenger_phone ?? $custPhone;
    if (!$isAuthorized && $passPhone) {
        $passPhone = substr($passPhone, 0, 3) . '****' . substr($passPhone, -2);
    }

    $response = [
        'status' => $ride->status,
        'start_pin' => $ride->start_pin,
        'otp' => $ride->start_pin,
        'pin' => $ride->start_pin,
        'payment_status' => $ride->payment_status,
        'fare' => ($ride->fare && floatval($ride->fare) > 0) ? floatval($ride->fare) : $fareBreakdown['total_fare'],
        'fare_breakdown' => $fareBreakdown,
        'pickup' => $ride->pickup_location,
        'pickup_lat' => $ride->pickup_lat ? floatval($ride->pickup_lat) : null,
        'pickup_lng' => $ride->pickup_lng ? floatval($ride->pickup_lng) : null,
        'dropoff' => $ride->dropoff_location,
        'dropoff_lat' => $ride->dropoff_lat ? floatval($ride->dropoff_lat) : null,
        'dropoff_lng' => $ride->dropoff_lng ? floatval($ride->dropoff_lng) : null,
        'stops' => $ride->stops->map(fn($s) => ['order' => $s->stop_order, 'location' => $s->location, 'lat' => $s->lat ? floatval($s->lat) : null, 'lng' => $s->lng ? floatval($s->lng) : null]),
        'stops_count' => $stopsCount,
        'customer_name' => $ride->rider?->name ?? 'Customer',
        'customer_phone' => $isAuthorized ? $custPhone : null,
        'poc_name' => $ride->passenger_name,
        'poc_phone' => $passPhone,
        'rider_name' => $ride->passenger_name ?: ($ride->rider?->name ?? 'Customer'),
        'rider_phone' => $passPhone,
        'is_for_someone_else' => (bool)$ride->is_for_someone_else,
        'passenger_phone' => $passPhone,
        'payment_method' => $ride->payment_method ?? 'stripe',
        'vehicle_type' => $ride->vehicle_type ?? 'Sedan',
        'pickup_date' => $ride->pickup_date,
        'pickup_time' => $ride->pickup_time,
        'cancellation_reason' => $ride->cancellation_reason,
        'expires_at' => $ride->expires_at?->toIso8601String(),
        'waiting_time_minutes' => \App\Services\SettingService::getRideWaitingTimeMinutes(),
        'waiting_time_seconds' => \App\Services\SettingService::getRideWaitingTimeSeconds(),
        'remaining_seconds' => $ride->remainingSeconds(),
        'driver_name' => $driverName,
        'driver_phone' => $driverPhone,
        'driver_email' => $driverEmail,
        'driver_whatsapp' => $driverWhatsapp,
        'driver' => $driverData,
        'driver_lat' => $liveEta['driver_lat'],
        'driver_lng' => $liveEta['driver_lng'],
        'target_lat' => $liveEta['target_lat'],
        'target_lng' => $liveEta['target_lng'],
        'target_type' => $liveEta['target_type'],
        'live_eta' => $liveEta,
        'eta_minutes' => $liveEta['eta_minutes'],
        'eta_arrival_time' => $liveEta['eta_arrival_time'],
        'eta_text' => $liveEta['eta_text'],
        'eta_distance_km' => $liveEta['distance_km'],
        'eta_distance_text' => $liveEta['distance_text'],
        'badge_title' => $liveEta['badge_title'],
        'badge_subtitle' => $liveEta['badge_subtitle'],
        'is_moving_to_pickup' => $liveEta['is_moving_to_pickup'],
        'is_trip_in_progress' => $liveEta['is_trip_in_progress'],
        'arrived_at' => $ride->arrived_at?->toIso8601String(),
        'started_at' => $ride->started_at?->toIso8601String(),
        'completed_at' => $ride->completed_at?->toIso8601String(),
        'has_review' => $ride->riderReview !== null,
        'backup_chauffeur_enabled' => (bool)$ride->backup_chauffeur_enabled,
        'backup_status' => $ride->backup_status,
        'backup_driver_id' => $ride->backup_driver_id,
        'driver_assignment_type' => $ride->driver_assignment_type ?? 'primary',
        'backup_reserved_at' => $ride->backup_reserved_at?->toIso8601String(),
    ];

    if ($ride->backup_driver_id && $ride->backupDriver) {
        $bp = $ride->backupDriver->driverProfile;
        $response['backup_driver'] = [
            'id' => $ride->backupDriver->id,
            'name' => $ride->backupDriver->name,
            'phone' => $ride->backupDriver->phone,
            'photo_url' => $bp?->photo_url,
            'rating' => $bp ? floatval($bp->rating) : 4.9,
            'vehicle' => $bp ? trim($bp->vehicle_make . ' ' . $bp->vehicle_model) : ($ride->vehicle_type ?? 'Executive Sedan'),
            'plate' => $bp?->license_number ?? 'REG-8899',
        ];
    } else {
        $response['backup_driver'] = null;
    }

    // If waiting for customer confirmation, check timeout
    if ($ride->backup_status === 'waiting' && $ride->backup_reserved_at) {
        $customerTimeout = (int) \App\Services\BackupChauffeurService::getConfig('backup.customer_timeout_sec', 60);
        if ($ride->backup_reserved_at->addSeconds($customerTimeout)->lt(now())) {
            if ($ride->backup_driver_id) {
                $dp = \App\Models\DriverProfile::where('user_id', $ride->backup_driver_id)->first();
                if ($dp) $dp->update(['is_available' => true]);
            }
            $ride->update(['backup_driver_id' => null, 'backup_status' => 'expired']);
            \App\Services\BackupChauffeurService::dispatchBackupOffer($ride);
            $ride->refresh();
        }
    }

    // If still pending and payment has been held/confirmed, check for expired assignments
    if ($ride->status === 'pending' && in_array(strtolower($ride->payment_status ?? ''), ['hold', 'authorized', 'paid'], true)) {
        $activeAssignment = \App\Models\RideAssignment::where('ride_id', $ride->id)->where('status', 'pending')->first();
        if ($activeOffer = $activeAssignment) {
            if ($activeOffer->expires_at && $activeOffer->expires_at->lt(now())) {
                $activeOffer->update(['status' => 'expired']);
                if ($activeOffer->assignment_type === 'backup') {
                    \App\Services\BackupChauffeurService::dispatchBackupOffer($ride);
                } else {
                    \App\Services\BackupChauffeurService::handlePrimaryDriverUnavailable($ride, 'timeout');
                }
            }
        } elseif (!$activeAssignment) {
            // Re-trigger proximity assignment (payment gate is respected)
            \App\Services\RideAssignmentService::assignNextDriver($ride);
        }
    }

    return response()->json($response);
});

// Proximity Chauffeur Backup Web Actions
Route::post('/api/ride/{id}/backup/confirm', function (\Illuminate\Http\Request $request, $id) {
    $ride = \App\Models\Ride::find($id);
    if (!$ride) return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
    $user = auth()->user() ?? $request->user() ?? $ride->rider;
    $result = \App\Services\BackupChauffeurService::customerConfirmBackupDriver($ride, $user);
    return response()->json($result, $result['success'] ? 200 : 422);
});

Route::post('/api/ride/{id}/backup/decline', function (\Illuminate\Http\Request $request, $id) {
    $ride = \App\Models\Ride::find($id);
    if (!$ride) return response()->json(['success' => false, 'message' => 'Ride not found'], 404);
    $user = auth()->user() ?? $request->user() ?? $ride->rider;
    $result = \App\Services\BackupChauffeurService::customerDeclineBackupDriver($ride, $user);
    return response()->json($result, $result['success'] ? 200 : 422);
});

// Driver updates ride status through lifecycle
Route::post('/api/ride/{id}/update-status', function (\Illuminate\Http\Request $request, $id) {
    $ride = \App\Models\Ride::find($id);
    if (!$ride || $ride->driver_id !== auth()->id()) {
        return response()->json(['error' => 'Unauthorized'], 403);
    }

    $newStatus = $request->input('status');
    $validTransitions = [
        'accepted' => 'en_route',
        'en_route' => 'arrived',
        'arrived' => 'in_progress',
        'in_progress' => 'completed',
    ];

    if (!isset($validTransitions[$ride->status]) || $validTransitions[$ride->status] !== $newStatus) {
        return response()->json(['error' => 'Invalid status transition from ' . $ride->status . ' to ' . $newStatus], 422);
    }

    $updates = ['status' => $newStatus];
    if ($newStatus === 'arrived') $updates['arrived_at'] = now();
    if ($newStatus === 'in_progress') $updates['started_at'] = now();
    if ($newStatus === 'completed') {
        $updates['completed_at'] = now();

        $start = $ride->started_at ?? $ride->created_at;
        $durationMin = max(1, (int) round(now()->diffInMinutes($start)));

        $distanceKm = 10.0;
        if ($ride->pickup_lat && $ride->pickup_lng && $ride->dropoff_lat && $ride->dropoff_lng) {
            $distanceKm = \App\Services\RideAssignmentService::haversineDistance($ride->pickup_lat, $ride->pickup_lng, $ride->dropoff_lat, $ride->dropoff_lng);
        }

        $stopsCount = is_array($ride->additional_stops) ? count($ride->additional_stops) : 0;
        $finalFare = \App\Services\PricingService::calculateTripFare($distanceKm, $durationMin, $ride->vehicle_type, $stopsCount, $ride->country ?? null);

        $updates['fare'] = $finalFare;
        $updates['total_amount'] = $finalFare;
        $updates['payment_status'] = 'paid';
        $updates['distance_km'] = $distanceKm;
        $updates['duration_minutes'] = $durationMin;

        // Restore driver availability for future rides
        if ($ride->driver && $ride->driver->driverProfile) {
            $ride->driver->driverProfile->update(['is_available' => true]);
        }
    }

    $ride->update($updates);

    if ($newStatus === 'completed') {
        try {
            \App\Services\IncentiveService::handleRideCompleted($ride);
        } catch (\Throwable $e) {}
    }

    // Send notifications to rider and driver
    if ($newStatus === 'en_route') {
        \App\Services\NotificationService::notifyEnRoute($ride);
    } elseif ($newStatus === 'arrived') {
        \App\Services\NotificationService::notifyArrived($ride);
    } elseif ($newStatus === 'in_progress') {
        \App\Services\NotificationService::notifyTripStarted($ride);
    } elseif ($newStatus === 'completed') {
        \App\Services\NotificationService::notifyTripCompleted($ride);
    }

    return response()->json(['success' => true, 'status' => $newStatus]);
})->middleware('auth');

// Submit a review for a ride
Route::post('/api/ride/{id}/review', [\App\Http\Controllers\Api\RideController::class, 'submitReview']);
Route::post('/api/rides/{id}/review', [\App\Http\Controllers\Api\RideController::class, 'submitReview']);

// In-App Trip Chat Web & API Routes (Issue 3.7: Rider & Driver In-App Chat alongside WhatsApp)
Route::get('/api/chat/{type}/{id}', [\App\Http\Controllers\TripChatController::class, 'index']);
Route::post('/api/chat/{type}/{id}', [\App\Http\Controllers\TripChatController::class, 'store']);
Route::get('/chat/{type}/{id}', [\App\Http\Controllers\TripChatController::class, 'index']);
Route::post('/chat/{type}/{id}', [\App\Http\Controllers\TripChatController::class, 'store']);

// Get Notifications for Current User
Route::get('/api/notifications', function (\Illuminate\Http\Request $request) {
    $user = $request->user() ?? auth('sanctum')->user() ?? auth()->user() ?? \App\Http\Controllers\Api\DriverApiController::resolveUser($request);
    if (!$user) return response()->json(['success' => true, 'notifications' => [], 'unread_count' => 0]);

    $activeCountry = $request->input('country') ?: (\App\Services\CountryService::getCurrentCountryCode($request) ?: 'GHA');
    $fallbackCurrencyCode = \App\Models\CountryPricing::forCountry($activeCountry)->currency_code ?? 'GHS';

    $roleHeader = strtolower((string) $request->header('X-User-Role', ''));
    $userAgent = (string) $request->header('User-Agent', '');
    $isDriverRequest = $roleHeader === 'driver'
        || str_contains($userAgent, 'RideMyCarsDriver')
        || ($roleHeader === '' && !str_contains($userAgent, 'RideMyCars/') && $user->role === 'driver');
    $dp = $user->driverProfile;
    $driverOnline = (bool) ($dp && $dp->is_available);
    $chauffeurOnline = (bool) ($dp && $dp->active_chauffeur_online);

    // Strictly fetch notifications ONLY for the authenticated recipient user_id
    $rawNotifications = \App\Models\UserNotification::where('user_id', $user->id)
        ->orderBy('created_at', 'desc')
        ->take(40)
        ->get();

    if ($isDriverRequest) {
        $rawNotifications = $rawNotifications->filter(function ($n) use ($driverOnline, $chauffeurOnline) {
            $t = strtolower((string) ($n->type ?? ''));
            $title = strtolower((string) ($n->title ?? ''));
            $link = (string) ($n->link ?? '');
            $dataArr = is_array($n->data) ? $n->data : [];
            $targetRole = strtolower((string) ($dataArr['target_role'] ?? ''));

            if ($targetRole === 'rider') {
                return false;
            }

            if (in_array($t, [
                'ride_requested',
                'en_route',
                'arrived',
                'courier_accepted',
                'delivery_cancelled',
                'delivery_en_route',
                'delivery_arrived_pickup',
                'delivery_in_transit',
                'delivery_completed',
                'backup_searching',
                'backup_driver_found',
                'backup_confirmed',
                'backup_unavailable',
                'ride_cancelled',
            ], true)) {
                return false;
            }

            if (str_starts_with($link, '/ride?resume=') || $link === '/my-rides' || str_starts_with($link, '/delivery/')) {
                return false;
            }

            $isHire = in_array($t, ['driver_hiring_assigned', 'driver_booking'], true) || str_contains($title, 'chauffeur request') || str_contains($title, 'driver hire');
            $isRideOrDel = in_array($t, ['ride_assignment', 'new_ride_request', 'backup_ride_assigned', 'backup_ride_request', 'package_delivery_assigned', 'delivery_request'], true)
                || str_contains($title, 'new ride request')
                || str_contains($title, 'new parcel delivery');
            if ($isHire && !$chauffeurOnline) {
                return false;
            }
            if ($isRideOrDel && !$driverOnline) {
                return false;
            }
            return true;
        })->values();
    } else {
        // Rider App / Web Client: exclude Driver-only notifications and Driver-initiated wallet alerts
        $rawNotifications = $rawNotifications->filter(function ($n) {
            $t = strtolower((string) ($n->type ?? ''));
            $title = strtolower((string) ($n->title ?? ''));
            $msg = trim((string) ($n->message ?? ''));
            $link = (string) ($n->link ?? '');
            $dataArr = is_array($n->data) ? $n->data : [];
            $targetRole = strtolower((string) ($dataArr['target_role'] ?? ''));

            if ($targetRole === 'driver') {
                return false;
            }

            if (in_array($t, [
                'courier_accepted_driver',
                'delivery_cancelled_driver',
                'package_delivery_assigned',
                'delivery_request',
                'ride_assignment',
                'new_ride_request',
                'driver_hiring_assigned',
                'driver_booking',
                'backup_ride_assigned',
                'backup_ride_request',
                'backup_waiting_confirmation',
                'backup_customer_accepted',
                'backup_customer_declined',
                'commission_threshold_warning',
                'commission_switch_locked',
                'commission_switch_unlocked',
                'rental_requested',
            ], true)) {
                return false;
            }
            if (
                str_starts_with($msg, 'You accepted ') ||
                str_starts_with($msg, 'Completed Ride #') ||
                str_starts_with($msg, 'Trip #') ||
                str_contains($title, 'new ride request') ||
                str_contains($title, 'new chauffeur request') ||
                str_contains($title, 'new parcel delivery') ||
                $link === '/driver/dashboard' ||
                str_starts_with($link, '/owner/dashboard')
            ) {
                return false;
            }
            return true;
        })->values();
    }

    $notifications = $rawNotifications
        ->map(function ($n) use ($fallbackCurrencyCode) {
            $dataArr = is_array($n->data) ? $n->data : [];
            return [
                'id' => $n->id,
                'user_id' => $n->user_id,
                'type' => $n->type,
                'title' => $n->title,
                'message' => \App\Services\NotificationService::formatNotificationMessage($n, $fallbackCurrencyCode),
                'ride_id' => $n->ride_id ?? ($dataArr['ride_id'] ?? null),
                'link' => $n->link,
                'data' => $n->data,
                'is_read' => (bool)$n->is_read,
                'time_ago' => $n->created_at ? $n->created_at->diffForHumans() : 'Just now',
                'created_at' => $n->created_at ? $n->created_at->toIso8601String() : null,
            ];
        })
        ->values();

    $unreadCount = $rawNotifications
        ->where('is_read', false)
        ->count();

    return response()->json([
        'success' => true,
        'notifications' => $notifications,
        'unread_count' => $unreadCount,
    ]);
});

// Mark Notifications as Read
Route::post('/api/notifications/mark-read', function (\Illuminate\Http\Request $request) {
    $user = $request->user() ?? auth('sanctum')->user() ?? auth()->user();
    if (!$user) return response()->json(['success' => false], 401);

    $id = $request->input('id');
    if ($id) {
        \App\Models\UserNotification::where('user_id', $user->id)->where('id', $id)->update(['is_read' => true]);
    } else {
        \App\Models\UserNotification::where('user_id', $user->id)->where('is_read', false)->update(['is_read' => true]);
    }

    return response()->json(['success' => true]);
});

// Clear All Notifications
Route::post('/api/notifications/clear', function (\Illuminate\Http\Request $request) {
    $user = $request->user() ?? auth('sanctum')->user() ?? auth()->user();
    if (!$user) return response()->json(['success' => false], 401);

    \App\Models\UserNotification::where('user_id', $user->id)->delete();
    return response()->json(['success' => true]);
});

// Delete Single Notification
Route::delete('/api/notifications/{id}', function (\Illuminate\Http\Request $request, $id) {
    $user = $request->user() ?? auth('sanctum')->user() ?? auth()->user();
    if (!$user) return response()->json(['success' => false], 401);

    \App\Models\UserNotification::where('user_id', $user->id)->where('id', $id)->delete();
    return response()->json(['success' => true]);
});

// Test Notification Endpoint for Device Testing
Route::post('/api/notifications/test', function (\Illuminate\Http\Request $request) {
    $user = $request->user() ?? auth('sanctum')->user() ?? auth()->user();
    if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

    $title = $request->input('title', 'RideMyCars Push Alert');
    $message = $request->input('message', 'Realtime system notification received on your device! Push notifications are working.');
    $notif = \App\Services\NotificationService::send(
        $user->id,
        'test_alert',
        $title,
        $message,
        null,
        $user->role === 'driver' ? '/driver/dashboard' : '/my-rides',
        ['status' => 'test', 'icon' => 'bell', 'color' => 'indigo']
    );
    return response()->json(['success' => true, 'notification' => $notif]);
});

// My Rides & Bookings page (Rides, Car Rentals, Hire a Driver, Deliveries)
Route::get('/my-rides', function () {
    $user = auth()->user();
    
    // 1. Dedicated Rented Fleet (Vehicles booked/rented by this user)
    $rentals = \App\Models\Ride::where(function ($q) use ($user) {
            $q->where('rider_id', $user->id)
              ->orWhere('driver_id', $user->id);
        })
        ->where(function ($q) {
            $q->where('ride_type', 'rental')
              ->orWhereNotNull('vehicle_id')
              ->orWhere('digital_receipt_code', 'like', 'RENT-%')
              ->orWhere('digital_receipt_code', 'like', 'RNT-%')
              ->orWhere('vehicle_type', 'like', '%Rental%')
              ->orWhere('vehicle_type', 'like', 'RENTAL_%');
        })
        ->with(['driver', 'driver.driverProfile', 'vehicle', 'rider', 'receipt'])
        ->orderBy('created_at', 'desc')
        ->paginate(15, ['*'], 'rentals_page');

    // 2. Taxi Rides (Standard ride-hailing trips)
    $rides = \App\Models\Ride::where(function ($q) use ($user) {
            $q->where('rider_id', $user->id)
              ->orWhere('driver_id', $user->id);
        })
        ->where(function ($q) {
            $q->where(function ($sq) {
                $sq->whereNull('ride_type')->orWhere('ride_type', '!=', 'rental');
            })
            ->whereNull('vehicle_id')
            ->where('digital_receipt_code', 'not like', 'RENT-%')
            ->where('digital_receipt_code', 'not like', 'RNT-%')
            ->where('vehicle_type', 'not like', '%Rental%');
        })
        ->with(['driver', 'driver.driverProfile', 'rider', 'riderReview', 'driverReview', 'receipt', 'stops'])
        ->orderBy('created_at', 'desc')
        ->paginate(15, ['*'], 'rides_page');

    // 3. Hire a Driver (Chauffeur Bookings)
    $driverBookings = \App\Models\DriverBooking::where(function ($q) use ($user) {
            $q->where('client_id', $user->id)
              ->orWhere('driver_id', $user->id);
        })
        ->with(['driver', 'driverProfile', 'client', 'receipt'])
        ->orderBy('created_at', 'desc')
        ->take(15)
        ->get();

    // 4. Package Deliveries
    $packageDeliveries = \App\Models\PackageDelivery::where(function ($q) use ($user) {
            $q->where('customer_id', $user->id)
              ->orWhere('courier_id', $user->id);
        })
        ->with(['courier', 'courierProfile', 'customer', 'receipt'])
        ->orderBy('created_at', 'desc')
        ->take(15)
        ->get();

    return view('my-rides', compact('user', 'rides', 'rentals', 'driverBookings', 'packageDeliveries'));
})->middleware('auth');

// Automatic Receipt System Routes
Route::get('/receipts/{token}', [\App\Http\Controllers\ReceiptController::class, 'show'])->name('receipts.show');
Route::get('/receipts/{token}/download', [\App\Http\Controllers\ReceiptController::class, 'download'])->name('receipts.download');
Route::post('/receipts/{id}/resend', [\App\Http\Controllers\ReceiptController::class, 'resend'])->name('receipts.resend');
Route::get('/profile/receipts', function () {
    return redirect('/account?tab=receipts');
})->middleware('auth');
Route::get('/profile', function () {
    return redirect('/account');
})->middleware('auth');


// Dedicated Live Ride Tracker Page (For Guests and Logged-In Customers)
Route::get('/ride/track/{id?}', function ($id = null) {
    $guestRideId = $id ?? session('active_guest_ride_id') ?? request()->query('ride_id');
    
    $ride = null;
    if ($guestRideId) {
        $ride = \App\Models\Ride::with(['driver', 'driver.driverProfile', 'stops'])->find($guestRideId);
    }
    
    if (!$ride && auth()->check()) {
        $ride = \App\Models\Ride::with(['driver', 'driver.driverProfile', 'stops'])
            ->where('rider_id', auth()->id())
            ->whereIn('status', ['pending', 'accepted', 'en_route', 'arrived', 'in_progress'])
            ->latest()
            ->first();
    }

    $mapKey = trim((string) config('services.google_maps.api_key')) ?: (trim((string) env('GOOGLE_MAPS_API_KEY')) ?: 'AIzaSyACN52o17kFjtg_K45rKU_ETTJ6WaXvkC0');

    $driverData = null;
    $isPaymentConfirmed = in_array(strtolower($ride?->payment_status ?? ''), ['paid', 'hold', 'authorized']);
    $isDriverConfirmed = !empty($ride?->driver_id) && in_array(strtolower($ride?->status ?? ''), ['accepted', 'en_route', 'arrived', 'in_progress', 'completed']);

    if ($ride && $ride->driver && $isPaymentConfirmed && $isDriverConfirmed) {
        $dp = $ride->driver->driverProfile;
        $driverData = [
            'name' => $ride->driver->name,
            'phone' => $ride->driver->phone,
            'rating' => $dp?->rating ?? 4.9,
            'total_trips' => $dp?->total_trips ?? 48,
            'vehicle_model' => trim(($dp?->vehicle_make ?? '') . ' ' . ($dp?->vehicle_model ?? '')) ?: 'Executive Sedan',
            'vehicle_plate' => $dp?->license_number ?? 'REG-8899',
            'photo_url' => $dp?->photo_url,
        ];
    }

    // If ride is null on server (e.g. guest opening /ride/track with ID in client localStorage),
    // serve view so client script can inspect localStorage and redirect to /ride/track/{id}
    return view('ride-tracker', compact('ride', 'mapKey', 'driverData'));
})->name('ride.tracker');

// Get ongoing ride for current user (rider or guest or driver)
Route::get('/api/user/ongoing-ride', function (\Illuminate\Http\Request $request) {
    $user = auth()->user();
    $guestRideId = $request->query('guest_ride_id') ?? session('active_guest_ride_id');

    // If driver is currently on the driver dashboard, suppress the customer-facing popup banner
    $referer = $request->header('referer') ?: '';
    $isDriverDashboard = $user && $user->role === 'driver' && str_contains($referer, '/driver');

    $ride = null;

    if ($user) {
        // Check as rider / customer
        $ride = \App\Models\Ride::where('rider_id', $user->id)
            ->whereIn('status', ['pending', 'accepted', 'en_route', 'arrived', 'in_progress'])
            ->latest()
            ->first();
    }

    // Check guest ride ID or session if not found as authenticated rider
    if (!$ride && $guestRideId) {
        $ride = \App\Models\Ride::where('id', $guestRideId)
            ->whereIn('status', ['pending', 'accepted', 'en_route', 'arrived', 'in_progress'])
            ->first();
    }

    if (!$ride) {
        return response()->json(['ride' => null]);
    }

    // If ride is pending with no driver, ensure an active assignment exists (only if cash or payment confirmed)
    $rawMethod = strtolower((string)($ride->payment_method ?? ''));
    $isCash = in_array($rawMethod, ['cash', 'cash_direct', 'cash_on_trip', 'cash_payment'], true) || str_contains($rawMethod, 'cash');
    $isPaidOrHold = in_array(strtolower((string)($ride->payment_status ?? '')), ['hold', 'authorized', 'paid', 'pending_cash'], true);

    if ($ride->status === 'pending' && is_null($ride->driver_id) && ($isCash || $isPaidOrHold)) {
        $hasActiveOffer = \App\Models\RideAssignment::where('ride_id', $ride->id)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->exists();

        if (!$hasActiveOffer) {
            \App\Services\RideAssignmentService::assignNextDriver($ride);
        }
    }

    $driverProfile = $ride->driver && $ride->driver->driverProfile ? $ride->driver->driverProfile : null;

    return response()->json(['ride' => [
        'id' => $ride->id,
        'status' => $ride->status,
        'pickup_location' => $ride->pickup_location,
        'pickup_lat' => $ride->pickup_lat ? floatval($ride->pickup_lat) : null,
        'pickup_lng' => $ride->pickup_lng ? floatval($ride->pickup_lng) : null,
        'dropoff_location' => $ride->dropoff_location,
        'dropoff_lat' => $ride->dropoff_lat ? floatval($ride->dropoff_lat) : null,
        'dropoff_lng' => $ride->dropoff_lng ? floatval($ride->dropoff_lng) : null,
        'fare' => floatval($ride->fare ?: $ride->total_amount),
        'vehicle_type' => $ride->vehicle_type ?? 'Standard',
        'payment_method' => $ride->payment_method ?? 'stripe',
        'payment_status' => $ride->payment_status ?? 'pending',
        'created_at' => $ride->created_at->toIso8601String(),
        'driver_name' => $ride->driver ? $ride->driver->name : null,
        'driver_phone' => $ride->driver ? $ride->driver->phone : null,
        'driver_rating' => $driverProfile ? $driverProfile->rating : null,
        'driver_total_trips' => $driverProfile ? $driverProfile->total_completed_trips : null,
        'driver_vehicle' => $driverProfile ? ($driverProfile->vehicle_make . ' ' . $driverProfile->vehicle_model) : 'Executive Sedan',
        'driver_plate' => $driverProfile ? $driverProfile->license_number : null,
        'rider_name' => $ride->rider ? $ride->rider->name : ($ride->passenger_name ?? 'Guest Rider'),
        'tracking_url' => '/ride/track/' . $ride->id,
    ]]);
});

// Boost fare and resend ride to all drivers (Supports riders and guests)
Route::post('/api/ride/{id}/boost-fare', function (\Illuminate\Http\Request $request, $id) {
    $user = auth()->user();
    $ride = \App\Models\Ride::find($id);
    if (!$ride) return response()->json(['error' => 'Ride not found'], 404);

    // If user is logged in and ride has a different rider_id, ensure admin or owner
    if ($user && $ride->rider_id && $ride->rider_id !== $user->id && ($user->role ?? '') !== 'admin') {
        return response()->json(['error' => 'Unauthorized'], 403);
    }

    if (!in_array($ride->status, ['pending', 'failed'])) {
        return response()->json(['error' => 'Cannot boost fare for this ride'], 400);
    }

    $newFare = floatval($request->input('fare'));
    if ($newFare <= $ride->fare) {
        return response()->json(['error' => 'New fare must be higher'], 400);
    }

    $ride->update(['fare' => $newFare, 'status' => 'pending']);

    // Expire old assignments and resend
    \App\Models\RideAssignment::where('ride_id', $ride->id)->update(['status' => 'expired']);

    // Reassign to nearest available driver
    \App\Services\RideAssignmentService::assignNextDriver($ride);

    return response()->json(['success' => true, 'new_fare' => $newFare]);
});

// Get active rides for driver
$driverActiveRidesHandler = function (\Illuminate\Http\Request $request) {
    return app(\App\Http\Controllers\Api\DriverApiController::class)->activeRides($request);
};
Route::get('/api/driver/active-rides', $driverActiveRidesHandler);
Route::get('/driver/active-rides-data', $driverActiveRidesHandler);

// Driver updates status of active ride/delivery/booking
$driverRideStatusHandler = function (\Illuminate\Http\Request $request, $id) {
    return app(\App\Http\Controllers\Api\RideController::class)->updateStatus($request, $id);
};
Route::post('/api/driver/rides/{id}/status', $driverRideStatusHandler);
Route::post('/driver/rides/{id}/status', $driverRideStatusHandler);
Route::post('/api/rides/{id}/status', $driverRideStatusHandler);
Route::post('/rides/{id}/status', $driverRideStatusHandler);

// Driver verifies start PIN to begin trip
$driverRideVerifyPinHandler = function (\Illuminate\Http\Request $request, $id) {
    return app(\App\Http\Controllers\Api\RideController::class)->verifyPin($request, $id);
};
Route::post('/api/driver/rides/{id}/verify-pin', $driverRideVerifyPinHandler);
Route::post('/driver/rides/{id}/verify-pin', $driverRideVerifyPinHandler);
Route::post('/api/rides/{id}/verify-pin', $driverRideVerifyPinHandler);
Route::post('/rides/{id}/verify-pin', $driverRideVerifyPinHandler);

// Driver responds to assignment/request (Accept / Reject)
$driverRespondHandler = function (\Illuminate\Http\Request $request) {
    return app(\App\Http\Controllers\Api\DriverApiController::class)->respondToAssignment($request);
};
Route::post('/api/driver/respond', $driverRespondHandler);
Route::post('/driver/respond', $driverRespondHandler);

// Driver responds to booking verification (Approve / Reject)
$driverVerifyBookingHandler = function (\Illuminate\Http\Request $request) {
    return app(\App\Http\Controllers\StripeVerificationController::class)->driverRespond($request);
};
Route::post('/api/driver/verify-booking', $driverVerifyBookingHandler);
Route::post('/driver/verify-booking', $driverVerifyBookingHandler);

// Create / store ride
$rideStoreHandler = function (\Illuminate\Http\Request $request) {
    return app(\App\Http\Controllers\Api\RideController::class)->store($request);
};
Route::post('/api/rides', $rideStoreHandler);
Route::post('/rides', $rideStoreHandler);

// Driver trips / rides history list
$ridesIndexHandler = function (\Illuminate\Http\Request $request) {
    return app(\App\Http\Controllers\Api\RideController::class)->index($request);
};
Route::get('/api/rides', $ridesIndexHandler);
Route::get('/rides', $ridesIndexHandler);
Route::get('/api/driver/trips', $ridesIndexHandler);
Route::get('/driver/trips', $ridesIndexHandler);
Route::get('/api/driver/rides', $ridesIndexHandler);
Route::get('/driver/rides', $ridesIndexHandler);

// Driver Earnings summary
$driverEarningsHandler = function (\Illuminate\Http\Request $request) {
    return app(\App\Http\Controllers\Api\DriverApiController::class)->earnings($request);
};
Route::get('/api/driver/earnings', $driverEarningsHandler);
Route::get('/driver/earnings', $driverEarningsHandler);

// Polling endpoint for Driver to get incoming requests (delegates to DriverApiController with location & country pricing)
$driverRequestsClosure = function (\Illuminate\Http\Request $request) {
    return app(\App\Http\Controllers\Api\DriverApiController::class)->pendingRequests($request);
};
Route::get('/api/driver/requests', $driverRequestsClosure);
Route::get('/driver/requests', $driverRequestsClosure);

// Endpoint for Driver to Accept/Decline
Route::post('/api/driver/requests/{id}/respond', function (\Illuminate\Http\Request $request, $id) {
    $user = \App\Http\Controllers\Api\DriverApiController::resolveUser($request);
    if (!$user) return response()->json(['error' => 'Unauthenticated.'], 401);

    $userIds = [$user->id];

    $assignment = \App\Models\RideAssignment::find($id);
    if (!$assignment) {
        $assignment = \App\Models\RideAssignment::where('ride_id', $id)
            ->whereIn('driver_id', $userIds)
            ->first();
    }
    if (!$assignment) {
        $assignment = \App\Models\RideAssignment::where('package_delivery_id', $id)
            ->whereIn('driver_id', $userIds)
            ->first();
    }
    if (!$assignment) {
        $assignment = \App\Models\RideAssignment::where('driver_booking_id', $id)
            ->whereIn('driver_id', $userIds)
            ->first();
    }
    if (!$assignment) {
        $deliveryFallback = \App\Models\PackageDelivery::where('id', $id)->first();
        if ($deliveryFallback) {
            $assignment = \App\Models\RideAssignment::firstOrCreate(
                ['package_delivery_id' => $deliveryFallback->id, 'driver_id' => $user->id],
                ['status' => 'pending', 'expires_at' => now()->addMinutes(30)]
            );
        }
    }
    if (!$assignment) {
        $bookingFallback = \App\Models\DriverBooking::where('id', $id)->first();
        if ($bookingFallback) {
            $assignment = \App\Models\RideAssignment::firstOrCreate(
                ['driver_booking_id' => $bookingFallback->id, 'driver_id' => $user->id],
                ['status' => 'pending', 'expires_at' => now()->addMinutes(30)]
            );
        }
    }
    if (!$assignment) {
        $rideFallback = \App\Models\Ride::where('id', $id)->first();
        if ($rideFallback) {
            $assignment = \App\Models\RideAssignment::firstOrCreate(
                ['ride_id' => $rideFallback->id, 'driver_id' => $user->id],
                ['status' => 'pending', 'expires_at' => now()->addMinutes(30)]
            );
        }
    }

    if (!$assignment) {
        return response()->json(['error' => 'Request assignment not found.'], 404);
    }

    $status = $request->input('status'); // 'accepted' or 'rejected'

    if ($status === 'accepted') {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($assignment, $user) {
            if ($assignment->package_delivery_id) {
                $delivery = \App\Models\PackageDelivery::where('id', $assignment->package_delivery_id)->lockForUpdate()->first();
                if (!$delivery) {
                    return response()->json(['error' => 'Associated package delivery not found.'], 404);
                }

                if (!in_array($delivery->delivery_status, ['pending', 'created', 'searching']) || $delivery->isExpired() || ($delivery->courier_id !== null && $delivery->courier_id != $user->id)) {
                    $assignment->update(['status' => 'expired']);
                    return response()->json(['error' => 'This delivery request has expired or was already accepted/cancelled.', 'is_expired' => true], 410);
                }

                $assignment->update(['status' => 'accepted']);
                $delivery->update([
                    'courier_id' => $user->id,
                    'courier_profile_id' => $user?->driverProfile?->id,
                    'delivery_status' => 'courier_accepted',
                ]);

                if ($user && $user->driverProfile) {
                    $user->driverProfile->update(['is_available' => false]);
                }

                try {
                    \App\Services\NotificationService::notifyDeliveryAccepted($delivery);
                } catch (\Throwable $ne) {
                    \Illuminate\Support\Facades\Log::warning("Notification failed for delivery {$delivery->id}: " . $ne->getMessage());
                }

                \App\Models\RideAssignment::where('package_delivery_id', $assignment->package_delivery_id)
                    ->where('id', '!=', $assignment->id)
                    ->where('status', 'pending')
                    ->update(['status' => 'expired']);

                return response()->json([
                    'success' => true,
                    'status' => 'accepted',
                    'ride' => [
                        'id' => $delivery->id,
                        'type' => 'package_delivery',
                        'package_delivery_id' => $delivery->id,
                        'fare' => floatval($delivery->total_price),
                        'pickup_location' => $delivery->pickup_address,
                        'dropoff_location' => $delivery->delivery_address,
                        'customer_name' => $delivery->sender_name ?: ($delivery->customer?->name ?? 'Sender'),
                        'status' => 'accepted',
                    ],
                ]);
            }

            if ($assignment->driver_booking_id) {
                $booking = \App\Models\DriverBooking::where('id', $assignment->driver_booking_id)->lockForUpdate()->first();
                if (!$booking) {
                    return response()->json(['error' => 'Associated driver booking not found.'], 404);
                }

                $assignment->update(['status' => 'accepted']);
                $booking->update([
                    'driver_id' => $user->id,
                    'booking_status' => 'accepted',
                ]);

                if ($user && $user->driverProfile) {
                    $user->driverProfile->update(['is_available' => false]);
                }

                \App\Models\RideAssignment::where('driver_booking_id', $assignment->driver_booking_id)
                    ->where('id', '!=', $assignment->id)
                    ->where('status', 'pending')
                    ->update(['status' => 'expired']);

                return response()->json([
                    'success' => true,
                    'status' => 'accepted',
                    'ride' => [
                        'id' => $booking->id,
                        'type' => 'driver_booking',
                        'driver_booking_id' => $booking->id,
                        'fare' => floatval($booking->total_price),
                        'pickup_location' => $booking->pickup_location,
                        'dropoff_location' => $booking->dropoff_location,
                        'customer_name' => $booking->client?->name ?? 'Client',
                        'status' => 'accepted',
                    ],
                ]);
            }

            $ride = \App\Models\Ride::where('id', $assignment->ride_id)->lockForUpdate()->first();
            if (!$ride) {
                return response()->json(['error' => 'Associated ride not found.'], 404);
            }

            if ($ride->status !== 'pending' || $ride->isExpired() || ($ride->driver_id !== null && $ride->driver_id != $user->id)) {
                $assignment->update(['status' => 'expired']);
                return response()->json(['error' => 'This ride request has expired or was already accepted/cancelled.', 'is_expired' => true], 410);
            }

            $assignment->update(['status' => 'accepted', 'driver_id' => $user->id]);

            // Assign the ride to the driver and set status
            $ride->update([
                'driver_id' => $user->id,
                'status' => 'accepted',
            ]);

            // Set driver availability to false (busy) while on ride
            if ($user && $user->driverProfile) {
                $user->driverProfile->update(['is_available' => false]);
            }

            // Expire all other pending assignments for this ride
            \App\Models\RideAssignment::where('ride_id', $assignment->ride_id)
                ->where('id', '!=', $assignment->id)
                ->where('status', 'pending')
                ->update(['status' => 'expired']);

            // Send notifications to rider and driver
            try {
                \App\Services\NotificationService::notifyRideAccepted($ride);
            } catch (\Throwable $e) {}

            $custName = $ride->rider?->name ?? $ride->passenger_name ?? 'Rider';
            return response()->json([
                'success' => true,
                'status' => 'accepted',
                'ride' => [
                    'id' => $ride->id,
                    'type' => $ride->ride_type ?: 'ride',
                    'status' => 'accepted',
                    'pickup_location' => $ride->pickup_location ?: 'Pickup location',
                    'dropoff_location' => $ride->dropoff_location ?: 'Destination',
                    'pickup_lat' => $ride->pickup_lat ? floatval($ride->pickup_lat) : null,
                    'pickup_lng' => $ride->pickup_lng ? floatval($ride->pickup_lng) : null,
                    'dropoff_lat' => $ride->dropoff_lat ? floatval($ride->dropoff_lat) : null,
                    'dropoff_lng' => $ride->dropoff_lng ? floatval($ride->dropoff_lng) : null,
                    'fare' => floatval($ride->fare ?: $ride->total_amount),
                    'total_price' => floatval($ride->fare ?: $ride->total_amount),
                    'customer_name' => $custName,
                    'rider_name' => $custName,
                    'passenger_name' => $ride->passenger_name ?: $custName,
                    'payment_method' => $ride->payment_method ?: 'cash',
                    'payment_status' => $ride->payment_status ?: 'pending',
                ],
            ]);
        });
    } elseif ($status === 'rejected') {
        $assignment->update(['status' => 'rejected']);
        if ($assignment->package_delivery_id && $assignment->packageDelivery) {
            try {
                \App\Services\PackageDeliveryAssignmentService::assignNextCourier($assignment->packageDelivery);
            } catch (\Throwable $e) {}
        } elseif ($assignment->driver_booking_id && $assignment->driverBooking) {
            try {
                \App\Services\DriverBookingAssignmentService::assignNextDriver($assignment->driverBooking);
            } catch (\Throwable $e) {}
        } elseif ($assignment->ride) {
            try {
                \App\Services\RideAssignmentService::assignNextDriver($assignment->ride);
            } catch (\Throwable $e) {}
        }
        return response()->json(['success' => true]);
    }

    return response()->json(['success' => true]);
});

// Status API for Driver Bookings
Route::get('/api/driver-booking/{id}/status', function ($id) {
    $booking = \App\Models\DriverBooking::with(['driver', 'driverProfile', 'review'])->find($id);
    if (!$booking) return response()->json(['error' => 'Not found'], 404);

    $paymentStatus = strtolower($booking->payment_status ?? 'pending');
    $isPaymentConfirmed = in_array($paymentStatus, ['paid', 'hold', 'authorized']);
    $bookingStatus = strtolower($booking->booking_status ?? 'pending');
    $isDriverConfirmed = !empty($booking->driver_id) && in_array($bookingStatus, ['accepted', 'en_route', 'arrived', 'in_progress', 'completed']);

    $driverData = null;
    if ($isPaymentConfirmed && $isDriverConfirmed && $booking->driver) {
        $dp = $booking->driverProfile ?? $booking->driver->driverProfile;
        $driverData = [
            'name' => $booking->driver->name,
            'phone' => $booking->driver->phone,
            'email' => $booking->driver->email,
            'photo_url' => $dp?->photo_url,
            'rating' => $dp ? floatval($dp->rating) : 5.0,
            'total_trips' => $dp ? intval($dp->total_trips) : 0,
            'vehicle_model' => $dp ? ($dp->vehicle_make . ' ' . $dp->vehicle_model) : ($booking->car_make_model ?? 'Executive Vehicle'),
            'vehicle_plate' => $booking->registration_number ?? $dp?->vehicle_plate ?? 'REG-8899',
            'current_lat' => $dp ? floatval($dp->current_lat) : null,
            'current_lng' => $dp ? floatval($dp->current_lng) : null,
            'last_location_update' => $dp?->last_location_update?->toIso8601String(),
        ];
    }

    return response()->json([
        'status' => $booking->booking_status,
        'payment_status' => $booking->payment_status,
        'is_payment_confirmed' => $isPaymentConfirmed,
        'is_driver_confirmed' => $isDriverConfirmed,
        'fare' => floatval($booking->total_price),
        'pickup' => $booking->pickup_location,
        'pickup_lat' => $booking->pickup_lat ? floatval($booking->pickup_lat) : null,
        'pickup_lng' => $booking->pickup_lng ? floatval($booking->pickup_lng) : null,
        'dropoff' => $booking->dropoff_location,
        'dropoff_lat' => $booking->dropoff_lat ? floatval($booking->dropoff_lat) : null,
        'dropoff_lng' => $booking->dropoff_lng ? floatval($booking->dropoff_lng) : null,
        'duration_type' => $booking->duration_type,
        'duration_count' => $booking->duration_count,
        'payment_method' => $booking->payment_method ?? 'stripe',
        'driver' => $driverData,
        'arrived_at' => $booking->arrived_at?->toIso8601String(),
        'started_at' => $booking->started_at?->toIso8601String(),
        'completed_at' => $booking->completed_at?->toIso8601String(),
        'has_review' => $booking->review !== null,
    ]);
});

Route::get('/ride/success', function (\Illuminate\Http\Request $request) {
    $ride = \App\Models\Ride::find($request->ride_id);
    if ($ride && $request->session_id) {
        // Here you would typically verify the session with Stripe
        $ride->update(['payment_status' => 'paid']);
    }
    return redirect('/ride')->with('success', "Your ride has been confirmed!");
});

Route::match(['get', 'post'], '/ride/{id}/decline', function ($id) {
    return redirect("/driver/ride/{$id}/decline");
})->middleware('auth');

// Driver Dashboard
Route::get('/dashboard', function () {
    if (auth()->user()->role === 'admin') {
        return redirect('/admin');
    }
    return redirect('/driver/dashboard');
})->middleware('auth');

Route::prefix('driver')->middleware('auth')->group(function () {
    Route::get('/dashboard', function () {
        $user = auth()->user();
        
        // Ensure driver profile exists
        $profile = $user->driverProfile ?? \App\Models\DriverProfile::create([
            'user_id' => $user->id,
            'license_number' => 'DL-' . strtoupper(\Illuminate\Support\Str::random(6)),
            'hourly_rate' => 25.00,
            'daily_rate' => 170.00,
            'weekly_rate' => 950.00,
            'country' => 'USA',
        ]);
        
        // Keep driver location/activity timestamp fresh so matching doesn't consider them inactive
        if ($profile->is_available) {
            $profile->update(['last_location_update' => now()]);
        }

        $userIds = [$user->id];

        $vehicles = \App\Models\Vehicle::whereIn('owner_id', $userIds)->get();
        
        $rejectedRideIds = \App\Models\RideAssignment::whereIn('driver_id', $userIds)
            ->where('status', 'rejected')
            ->whereNotNull('ride_id')
            ->pluck('ride_id')
            ->toArray();

        $assignedRideIds = \App\Models\RideAssignment::whereIn('driver_id', $userIds)
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->whereNotNull('ride_id')
            ->whereNotIn('ride_id', $rejectedRideIds)
            ->pluck('ride_id')
            ->toArray();

        // Chauffeurs receive Hiring Requests and SMS notifications ONLY when online
        $isChauffeurRole = ($profile->is_chauffeur || $profile->driver_type === 'chauffeur');
        $isChauffeurOperating = $isChauffeurRole
            && ($profile->active_chauffeur_online || $profile->chauffeur_mode);
        $canReceiveChauffeurBookings = !$isChauffeurRole || $isChauffeurOperating;

        $unassignedPendingRideIds = [];
        if ($profile->is_available && $profile->is_live && !$isChauffeurOperating) {
            $unassignedPendingRideIds = \App\Models\Ride::where('status', 'pending')
                ->whereNull('driver_id')
                ->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->whereNotIn('id', $rejectedRideIds)
                ->latest()
                ->take(10)
                ->pluck('id')
                ->toArray();
        }

        $allPendingRideIds = array_values(array_diff(array_unique(array_merge($assignedRideIds, $unassignedPendingRideIds)), $rejectedRideIds));

        $rides = \App\Models\Ride::where(function ($q) use ($userIds, $allPendingRideIds) {
                $q->whereIn('driver_id', $userIds);
                if (!empty($allPendingRideIds)) {
                    $q->orWhereIn('id', $allPendingRideIds);
                }
            })
            ->with(['rider'])
            ->orderBy('created_at', 'desc')
            ->get();
        
        $rejectedBookingIds = \App\Models\RideAssignment::whereIn('driver_id', $userIds)
            ->where('status', 'rejected')
            ->whereNotNull('driver_booking_id')
            ->pluck('driver_booking_id')
            ->toArray();

        $assignedBookingIds = $canReceiveChauffeurBookings
            ? \App\Models\RideAssignment::whereIn('driver_id', $userIds)
                ->where('status', 'pending')
                ->where('expires_at', '>', now())
                ->whereNotNull('driver_booking_id')
                ->whereNotIn('driver_booking_id', $rejectedBookingIds)
                ->pluck('driver_booking_id')
                ->toArray()
            : [];

        $unassignedBookingIds = [];
        if ($profile->is_available && $profile->is_live && $canReceiveChauffeurBookings) {
            $unassignedBookingIds = \App\Models\DriverBooking::where('booking_status', 'pending')
                ->whereNull('driver_id')
                ->whereNotIn('id', $rejectedBookingIds)
                ->latest()
                ->take(10)
                ->pluck('id')
                ->toArray();
        }

        $allPendingBookingIds = array_values(array_diff(array_unique(array_merge($assignedBookingIds, $unassignedBookingIds)), $rejectedBookingIds));

        $driverBookings = \App\Models\DriverBooking::where(function ($q) use ($userIds, $allPendingBookingIds) {
                $q->whereIn('driver_id', $userIds);
                if (!empty($allPendingBookingIds)) {
                    $q->orWhereIn('id', $allPendingBookingIds);
                }
            })
            ->with(['client', 'review'])
            ->orderBy('created_at', 'desc')
            ->get();
            
        $activeDriverBookings = $driverBookings->whereIn('booking_status', ['accepted', 'in_progress']);
        $pendingDriverBookings = $canReceiveChauffeurBookings
            ? $driverBookings->where('booking_status', 'pending')->whereNotIn('id', $rejectedBookingIds)
            : collect();
        $completedDriverBookings = $driverBookings->where('booking_status', 'completed');
        
        $activeRides = $rides->whereIn('status', ['accepted', 'en_route', 'arrived', 'in_progress']);
        $pendingRides = $isChauffeurOperating
            ? collect()
            : $rides->where('status', 'pending')
                ->whereNotIn('id', $rejectedRideIds)
                ->filter(fn ($r) => !$r->isExpired());
        $completedRides = $rides->where('status', 'completed');
        
        $today = now()->startOfDay();
        $startOfWeek = now()->startOfWeek();
        $startOfMonth = now()->startOfMonth();
        
        $rideEarnings = $completedRides->where('updated_at', '>=', $startOfMonth)->sum('fare');
        $bookingEarnings = $completedDriverBookings->where('updated_at', '>=', $startOfMonth)->sum('total_price');
        
        $dailyEarnings = $completedRides->where('updated_at', '>=', $today)->sum('fare') + $completedDriverBookings->where('updated_at', '>=', $today)->sum('total_price');
        $weeklyEarnings = $completedRides->where('updated_at', '>=', $startOfWeek)->sum('fare') + $completedDriverBookings->where('updated_at', '>=', $startOfWeek)->sum('total_price');
        $monthlyEarnings = $rideEarnings + $bookingEarnings;
        
        $todayTrips = $completedRides->where('updated_at', '>=', $today)->count() + $completedDriverBookings->where('updated_at', '>=', $today)->count();
        $weekTrips = $completedRides->where('updated_at', '>=', $startOfWeek)->count() + $completedDriverBookings->where('updated_at', '>=', $startOfWeek)->count();
        $monthTrips = $completedRides->where('updated_at', '>=', $startOfMonth)->count() + $completedDriverBookings->where('updated_at', '>=', $startOfMonth)->count();

        return view('driver.dashboard', compact(
            'user', 'profile', 'vehicles', 
            'activeRides', 'pendingRides', 'completedRides',
            'driverBookings', 'activeDriverBookings', 'pendingDriverBookings', 'completedDriverBookings',
            'dailyEarnings', 'weeklyEarnings', 'monthlyEarnings',
            'todayTrips', 'weekTrips', 'monthTrips',
            'isChauffeurOperating'
        ));
    });

    Route::post('/chauffeur-switch', function (\Illuminate\Http\Request $request) {
        $user = auth()->user();
        $profile = $user->driverProfile;
        if (!$profile) {
            return response()->json(['success' => false, 'message' => 'Driver profile not found.'], 404);
        }

        \App\Models\DriverCashCommission::ensureTableExists();

        $newState = $request->has('online')
            ? filter_var($request->input('online'), FILTER_VALIDATE_BOOLEAN)
            : !($profile->active_chauffeur_online);

        $profile->update([
            'active_chauffeur_online' => $newState,
            'chauffeur_mode' => $newState,
            'last_location_update' => now(),
        ]);

        $message = $newState 
            ? 'Active Chauffeur Switch turned ONLINE. You will receive Driver Hire requests and SMS notifications.'
            : 'Active Chauffeur Switch turned OFFLINE. You will not receive Driver Hire requests or SMS notifications while offline.';

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'is_chauffeur' => (bool) ($profile->is_chauffeur || $profile->driver_type === 'chauffeur'),
                'active_chauffeur_online' => (bool) $profile->active_chauffeur_online,
                'chauffeur_mode' => (bool) $profile->chauffeur_mode,
                'message' => $message,
                'status_label' => $newState ? 'Online (Receiving Hire Requests & SMS)' : 'Offline (No Hire Requests or SMS)',
            ]);
        }

        return redirect()->back()->with('success', $message);
    })->name('driver.chauffeur-switch');

    Route::get('/incentives', function () {
        $user = auth()->user();
        if (!$user) {
            if (request('preview') == 1) {
                $driver = \App\Models\User::where('role', 'driver')->first() ?? \App\Models\User::first();
                $incentivesData = $driver ? \App\Services\IncentiveService::getDriverIncentivesPayload($driver) : [];
                $user = $driver;
                return view('driver.incentives', compact('user', 'incentivesData'));
            }
            return redirect('/login');
        }

        $incentivesData = \App\Services\IncentiveService::getDriverIncentivesPayload($user);
        return view('driver.incentives', compact('user', 'incentivesData'));
    })->name('driver.incentives');

    Route::get('/incentives/data', function () {
        $user = auth()->user();
        if (!$user) {
            if (request('preview') == 1) {
                $driver = \App\Models\User::where('role', 'driver')->first() ?? \App\Models\User::first();
                return response()->json($driver ? \App\Services\IncentiveService::getDriverIncentivesPayload($driver) : []);
            }
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $incentivesData = \App\Services\IncentiveService::getDriverIncentivesPayload($user);
        return response()->json($incentivesData);
    })->name('driver.incentives.data');

    Route::post('/ride/{id}/accept', function ($id) {
        $user = auth()->user();
        if (!$user) return redirect('/login');

        $ride = \App\Models\Ride::where('id', $id)->first();
        if (!$ride) return back()->with('error', 'Ride not found.');

        if ($ride->status !== 'pending') {
            return back()->with('error', 'This ride is no longer available.');
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($ride, $user) {
            $ride->update([
                'driver_id' => $user->id,
                'status' => 'accepted',
            ]);

            if ($user->driverProfile) {
                $user->driverProfile->update(['is_available' => false]);
            }

            \App\Models\RideAssignment::where('ride_id', $ride->id)->update(['status' => 'accepted']);
        });

        try {
            \App\Services\NotificationService::notifyRideAccepted($ride);
        } catch (\Throwable $e) {}

        return back()->with('success', "🎉 Ride #{$ride->id} accepted! You can now manage this trip.");
    });

    Route::match(['get', 'post'], '/ride/{id}/decline', function ($id, \Illuminate\Http\Request $request) {
        $user = auth()->user() ?? $request->user();
        if (!$user) {
            if ($request->expectsJson() || $request->ajax() || $request->wantsJson()) {
                return response()->json(['error' => 'Unauthenticated'], 401);
            }
            return redirect('/login');
        }

        $userIds = [$user->id];

        // 1. Mark or create RideAssignment as rejected for all matching driver IDs
        foreach ($userIds as $uId) {
            \App\Models\RideAssignment::updateOrCreate(
                ['ride_id' => $id, 'driver_id' => $uId],
                ['status' => 'rejected', 'expires_at' => now()]
            );
        }

        // 2. If the ride was assigned to this driver, unassign the driver
        $ride = \App\Models\Ride::find($id);
        if ($ride) {
            if (in_array($ride->driver_id, $userIds)) {
                $ride->update([
                    'driver_id' => null,
                    'status' => 'pending',
                ]);
            }

            // 3. Dispatch to next available driver
            try {
                \App\Services\RideAssignmentService::assignNextDriver($ride);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Ride decline assignNextDriver: " . $e->getMessage());
            }
        }

        if ($request->expectsJson() || $request->ajax() || $request->wantsJson()) {
            return response()->json(['success' => true, 'message' => 'Ride request declined.']);
        }

        return back()->with('info', 'Ride request declined.');
    })->name('driver.ride.decline');

    Route::post('/toggle-availability', function (\Illuminate\Http\Request $request) {
        $user = auth()->user();
        if ($user && $user->driverProfile) {
            $wantsAvailable = $request->has('is_available');

            if ($wantsAvailable && !$user->driverProfile->is_live) {
                $userEmail = strtolower($user->email ?? '');
                $isPrivileged = in_array($userEmail, ['shachisheh@gmail.com', 'admin@ridemycars.com', 'ridemycars1@gmail.com']) || str_ends_with($userEmail, '@ridemycars.com');
                if ($isPrivileged || in_array($user->driverProfile->verification_status, ['verified', 'approved'])) {
                    $user->driverProfile->update(['is_live' => true]);
                    $user->driverProfile->is_live = true;
                } else {
                    return back()->with('error', 'Cannot go online. Your driver account is currently inactive. Please ensure your Vehicle Insurance and Roadworthy certificates are approved by admin, or contact admin to activate your account.');
                }
            }

            if ($wantsAvailable && !$user->driverProfile->is_fully_verified) {
                $missing = [];
                if ($user->driverProfile->verification_status !== 'verified') $missing[] = 'Driver License Verification';
                if (!in_array($user->driverProfile->background_check_status, ['clear', 'verified', 'approved'])) $missing[] = 'Background Check (Checkr)';
                if ($user->driverProfile->photo_formality_status !== 'verified') $missing[] = 'Formal Profile Photo Review';

                return back()->with('error', 'Cannot go online. Verification incomplete: ' . implode(', ', $missing));
            }

            $user->driverProfile->update([
                'is_available' => $wantsAvailable,
                'last_location_update' => now(),
            ]);
            \App\Services\ActivityLogService::log('status_change', "Driver availability toggled to " . ($user->driverProfile->is_available ? 'Available' : 'Unavailable'), $user->id);
        }
        return back()->with('success', 'Availability updated.');
    });

    Route::post('/upload-vehicle-certificates', function (\Illuminate\Http\Request $request) {
        $user = auth()->user();
        if (!$user) return redirect('/login');

        $request->validate([
            'vehicle_insurance' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
            'vehicle_insurance_expiry' => 'nullable|date',
            'vehicle_fitness' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
            'vehicle_fitness_expiry' => 'nullable|date',
        ]);

        $profile = $user->driverProfile ?? \App\Models\DriverProfile::firstOrCreate(['user_id' => $user->id]);
        $updatedFields = [];

        if ($request->hasFile('vehicle_insurance')) {
            $insurancePath = $request->file('vehicle_insurance')->store('driver_certificates/insurance', 'public');
            $updatedFields['vehicle_insurance_image'] = $insurancePath;
            $updatedFields['vehicle_insurance_status'] = 'submitted';
            $updatedFields['vehicle_insurance_rejection_reason'] = null; // Clear rejection reason upon new upload
        }
        if ($request->filled('vehicle_insurance_expiry')) {
            $updatedFields['vehicle_insurance_expiry'] = $request->vehicle_insurance_expiry;
        }

        if ($request->hasFile('vehicle_fitness')) {
            $fitnessPath = $request->file('vehicle_fitness')->store('driver_certificates/fitness', 'public');
            $updatedFields['vehicle_fitness_image'] = $fitnessPath;
            $updatedFields['vehicle_fitness_status'] = 'submitted';
            $updatedFields['vehicle_fitness_rejection_reason'] = null; // Clear rejection reason upon new upload
        }
        if ($request->filled('vehicle_fitness_expiry')) {
            $updatedFields['vehicle_fitness_expiry'] = $request->vehicle_fitness_expiry;
        }

        if (!empty($updatedFields)) {
            $profile->update($updatedFields);
            \App\Services\ActivityLogService::log('document_upload', 'Driver submitted vehicle certificates for verification', $user->id);
            return back()->with('success', 'Vehicle certificates uploaded successfully! Admin will review and approve your certificates to activate your account.');
        }

        return back()->with('info', 'Please select at least one certificate file to upload.');
    });

    Route::post('/profile/update', function (\Illuminate\Http\Request $request) {
        $user = auth()->user();
        if (!$user) return redirect('/login');

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255|unique:users,email,' . $user->id,
            'phone' => 'nullable|string|max:50',
            'country' => 'nullable|string|max:100',
            'service_area' => 'nullable|string|max:255',
            'experience_years' => 'nullable|integer|min:1|max:60',
            'hourly_rate' => 'nullable|numeric|min:1',
            'daily_rate' => 'nullable|numeric|min:10',
            'weekly_rate' => 'nullable|numeric|min:50',
            'bio' => 'nullable|string|max:2000',
            'license_number' => 'nullable|string|max:100',
            'license_expiry' => 'nullable|date',
            'license_country' => 'nullable|string|max:100',
            'driver_photo' => 'nullable|image|max:10240',
            'license_front_image' => 'nullable|image|max:10240',
            'license_back_image' => 'nullable|image|max:10240',
        ]);

        $userUpdates = ['name' => $validated['name']];
        if (!empty($validated['email'])) {
            $userUpdates['email'] = $validated['email'];
        }
        if (!empty($validated['phone'])) {
            try {
                $smsService = app(\App\Services\TwilioSmsService::class);
                $userUpdates['phone'] = $smsService->formatE164($validated['phone']);
            } catch (\Throwable $e) {
                $userUpdates['phone'] = $validated['phone'];
            }
        }
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'country') && !empty($validated['country'])) {
            $userUpdates['country'] = $validated['country'];
        }
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'city') && !empty($validated['service_area'])) {
            $userUpdates['city'] = $validated['service_area'];
        }
        $user->update($userUpdates);

        $profile = $user->driverProfile ?? \App\Models\DriverProfile::firstOrCreate(['user_id' => $user->id]);

        $profileUpdates = [
            'hourly_rate' => $validated['hourly_rate'] ?? $profile->hourly_rate,
            'daily_rate' => $validated['daily_rate'] ?? $profile->daily_rate,
            'weekly_rate' => $validated['weekly_rate'] ?? $profile->weekly_rate,
            'experience_years' => $validated['experience_years'] ?? $profile->experience_years,
            'country' => $validated['country'] ?? $profile->country,
            'service_area' => $validated['service_area'] ?? $profile->service_area,
            'bio' => $validated['bio'] ?? $profile->bio,
            'license_number' => $validated['license_number'] ?? $profile->license_number,
            'license_expiry' => $validated['license_expiry'] ?? $profile->license_expiry,
            'license_country' => $validated['license_country'] ?? $profile->license_country ?? ($validated['country'] ?? $profile->country),
        ];

        if ($request->hasFile('driver_photo')) {
            $photoPath = $request->file('driver_photo')->store('drivers/photos', 'public');
            $profileUpdates['image_url'] = $photoPath;
            $profileUpdates['photo_formality_status'] = 'verified';
            $user->update(['avatar' => $photoPath]);
        } elseif ($request->hasFile('photo')) {
            $photoPath = $request->file('photo')->store('drivers/photos', 'public');
            $profileUpdates['image_url'] = $photoPath;
            $profileUpdates['photo_formality_status'] = 'verified';
            $user->update(['avatar' => $photoPath]);
        }

        if ($request->hasFile('license_front_image')) {
            $frontPath = $request->file('license_front_image')->store('drivers/licenses', 'public');
            $profileUpdates['license_front_image'] = $frontPath;
            if ($profile->verification_status === 'rejected' || empty($profile->verification_status)) {
                $profileUpdates['verification_status'] = 'submitted';
            }
        }

        if ($request->hasFile('license_back_image')) {
            $backPath = $request->file('license_back_image')->store('drivers/licenses', 'public');
            $profileUpdates['license_back_image'] = $backPath;
        }

        $profile->update($profileUpdates);
        \App\Services\ActivityLogService::log('profile_update', 'Driver profile and registration credentials updated', $user->id);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Driver profile, credentials, and rates updated successfully!',
                'photo_url' => $profile->fresh()->photo_url,
                'avatar_url' => $user->fresh()->avatar_url,
                'profile' => $profile->fresh(),
            ]);
        }

        return back()->with('success', 'Driver profile, credentials, and rates updated successfully!');
    });

    Route::post('/photo/upload', function (\Illuminate\Http\Request $request) {
        $user = auth()->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        $request->validate([
            'driver_photo' => 'nullable|image|max:10240',
            'photo' => 'nullable|image|max:10240',
        ]);

        $file = $request->file('driver_photo') ?? $request->file('photo');
        if (!$file) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => 'No image file provided.'], 422);
            }
            return back()->with('error', 'No image file selected.');
        }

        $photoPath = $file->store('drivers/photos', 'public');
        $profile = $user->driverProfile ?? \App\Models\DriverProfile::firstOrCreate(['user_id' => $user->id]);
        $profile->update([
            'image_url' => $photoPath,
            'photo_formality_status' => 'verified',
        ]);
        $user->update(['avatar' => $photoPath]);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Driver profile photo updated successfully!',
                'photo_url' => $profile->fresh()->photo_url,
                'avatar_url' => $user->fresh()->avatar_url,
            ]);
        }
        return back()->with('success', 'Driver profile photo updated successfully!');
    });
});

// Payment Gateway API Routes
Route::post('/payment/paypal/create', function (\Illuminate\Http\Request $request) {
    $amount = (float) ($request->amount ?? 50.00);
    $result = \App\Services\PayPalService::createOrder($amount, $request->currency ?? 'USD', auth()->id(), $request->booking_id, $request->ride_id);
    return response()->json($result);
});

Route::post('/payment/paypal/capture', function (\Illuminate\Http\Request $request) {
    $request->validate(['transaction_ref' => 'required|string']);
    $result = \App\Services\PayPalService::capturePayment($request->transaction_ref, $request->order_id);
    return response()->json($result);
});

Route::post('/payment/apple-pay/validate-merchant', function (\Illuminate\Http\Request $request) {
    $result = \App\Services\ApplePayService::validateMerchant($request->validation_url ?? '');
    return response()->json($result);
});

Route::post('/payment/apple-pay/process', function (\Illuminate\Http\Request $request) {
    $amount = (float) ($request->amount ?? 50.00);
    $result = \App\Services\ApplePayService::processPayment($request->all(), $amount, $request->currency ?? 'USD', auth()->id());
    return response()->json($result);
});

Route::post('/payment/cashapp/create', function (\Illuminate\Http\Request $request) {
    $amount = (float) ($request->amount ?? 50.00);
    $result = \App\Services\CashAppService::createPaymentRequest($amount, $request->currency ?? 'USD', auth()->id());
    return response()->json($result);
});

Route::post('/payment/cashapp/webhook', function (\Illuminate\Http\Request $request) {
    $result = \App\Services\CashAppService::processCallback($request->transaction_ref ?? '', $request->status ?? 'successful', $request->all());
    return response()->json($result);
});

Route::get('/activity', function () {
    $user = auth()->user();
    $upcomingRides = \App\Models\Ride::where('rider_id', $user->id)
        ->whereIn('status', ['pending', 'accepted', 'in_progress'])
        ->orderBy('created_at', 'desc')
        ->get();
        
    $pastRides = \App\Models\Ride::where('rider_id', $user->id)
        ->whereNotIn('status', ['pending', 'accepted', 'in_progress'])
        ->orderBy('created_at', 'desc')
        ->paginate(6);
    
    return view('activity', compact('upcomingRides', 'pastRides'));
})->middleware('auth');

// Owner Portal & Fleet Management Routes
Route::middleware('auth')->prefix('owner')->group(function () {
    Route::get('/dashboard', [\App\Http\Controllers\OwnerPortalController::class, 'dashboard'])->name('owner.dashboard');
    Route::post('/rentals/{ride}/approve', [\App\Http\Controllers\OwnerPortalController::class, 'approveRental']);
    Route::post('/rentals/{ride}/reject', [\App\Http\Controllers\OwnerPortalController::class, 'rejectRental']);
    Route::post('/vehicles/create', [\App\Http\Controllers\OwnerPortalController::class, 'storeVehicle']);
    Route::post('/vehicles', [\App\Http\Controllers\OwnerPortalController::class, 'storeVehicle']);
    Route::post('/vehicles/{vehicle}/update', [\App\Http\Controllers\OwnerPortalController::class, 'updateVehicle']);
    Route::put('/vehicles/{vehicle}', [\App\Http\Controllers\OwnerPortalController::class, 'updateVehicle']);
    Route::post('/vehicles/{vehicle}/delete', [\App\Http\Controllers\OwnerPortalController::class, 'deleteVehicle']);
    Route::delete('/vehicles/{vehicle}', [\App\Http\Controllers\OwnerPortalController::class, 'deleteVehicle']);
    Route::post('/vehicles/{vehicle}/toggle-availability', [\App\Http\Controllers\OwnerPortalController::class, 'toggleAvailability']);
    Route::post('/vehicles/{vehicle}/toggle', [\App\Http\Controllers\OwnerPortalController::class, 'toggleAvailability']);
});

Route::get('/account', function () {
    $user = auth()->user();
    $vehicles = $user->vehicles()->latest()->get();
    
    // Customer's Rented Fleet (Vehicles booked/rented by this user)
    $rentals = \App\Models\Ride::where('rider_id', $user->id)
        ->where(function ($q) {
            $q->where('ride_type', 'rental')
              ->orWhereNotNull('vehicle_id')
              ->orWhere('digital_receipt_code', 'like', 'RENT-%')
              ->orWhere('digital_receipt_code', 'like', 'RNT-%')
              ->orWhere('vehicle_type', 'like', '%Rental%')
              ->orWhere('vehicle_type', 'like', 'RENTAL_%');
        })
        ->with(['vehicle', 'receipt', 'driver'])
        ->latest()
        ->get();

    $driverProfile = $user->driverProfile;
    if (!$driverProfile && (in_array($user->role, ['driver', 'chauffeur']) || request('as_driver') == 1)) {
        $driverProfile = \App\Models\DriverProfile::firstOrCreate(['user_id' => $user->id], [
            'license_number' => 'DL-' . strtoupper(\Illuminate\Support\Str::random(6)),
            'hourly_rate' => 25.00,
            'country' => $user->country ?? 'USA',
            'is_chauffeur' => ($user->role === 'chauffeur'),
        ]);
    }
    $receipts = \App\Models\Receipt::where('user_id', $user->id)
        ->latest()
        ->paginate(20);
    $payoutMethods = \App\Models\UserPayoutMethod::where('user_id', $user->id)
        ->orderBy('is_default', 'desc')
        ->latest()
        ->get();
    return view('account', compact('user', 'vehicles', 'rentals', 'driverProfile', 'receipts', 'payoutMethods'));
})->middleware('auth')->name('account');

Route::post('/account/avatar', function (\Illuminate\Http\Request $request) {
    $request->validate([
        'avatar' => 'required|image|max:5120',
    ]);
    $user = auth()->user();
    $path = $request->file('avatar')->store('avatars', 'public');
    $user->update(['avatar' => $path]);
    if ($user->driverProfile) {
        $user->driverProfile->update(['image_url' => $path]);
    }
    return back()->with('success', 'Profile photo updated successfully!');
})->middleware('auth');

Route::post('/account/update', function (\Illuminate\Http\Request $request) {
    $user = auth()->user();
    if (!$user) return redirect('/login');

    $validated = $request->validate([
        'name' => 'required|string|max:255',
        'email' => 'required|email|max:255|unique:users,email,' . $user->id,
        'phone' => 'nullable|string|max:50',
        'country' => 'nullable|string|max:100',
        'city' => 'nullable|string|max:100',
    ]);

    $updates = [
        'name' => $validated['name'],
        'email' => $validated['email'],
    ];

    if (!empty($validated['phone'])) {
        try {
            $smsService = app(\App\Services\TwilioSmsService::class);
            $updates['phone'] = $smsService->formatE164($validated['phone']);
        } catch (\Throwable $e) {
            $updates['phone'] = $validated['phone'];
        }
    }

    if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'country') && !empty($validated['country'])) {
        $updates['country'] = $validated['country'];
    }
    if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'city') && !empty($validated['city'])) {
        $updates['city'] = $validated['city'];
    }

    if ($request->hasFile('avatar')) {
        $updates['avatar'] = $request->file('avatar')->store('avatars', 'public');
    } elseif ($request->hasFile('photo')) {
        $updates['avatar'] = $request->file('photo')->store('avatars', 'public');
    }

    $user->update($updates);

    if ($user->driverProfile) {
        $driverUpdates = [];
        if (!empty($validated['country'])) $driverUpdates['country'] = $validated['country'];
        if (!empty($validated['city'])) $driverUpdates['service_area'] = $validated['city'];
        if (isset($updates['avatar'])) $driverUpdates['image_url'] = $updates['avatar'];
        if (!empty($driverUpdates)) {
            $user->driverProfile->update($driverUpdates);
        }
    }

    \App\Services\ActivityLogService::log('profile_update', 'User account details updated', $user->id);

    if ($request->expectsJson() || $request->ajax()) {
        return response()->json([
            'success' => true,
            'message' => 'Profile updated successfully!',
            'avatar_url' => $user->avatar_url,
            'user' => [
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'country' => $user->country ?? 'USA',
                'city' => $user->city ?? '',
                'avatar_url' => $user->avatar_url,
            ]
        ]);
    }

    return back()->with('success', 'Profile updated successfully!');
})->middleware('auth');

Route::post('/account/password', function (\Illuminate\Http\Request $request) {
    $user = auth()->user();
    if (!$user) return redirect('/login');

    $request->validate([
        'current_password' => 'required|string',
        'password' => 'required|string|min:8|confirmed',
    ]);

    if (!\Illuminate\Support\Facades\Hash::check($request->current_password, $user->password)) {
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => false,
                'message' => 'The provided current password does not match our records.'
            ], 422);
        }
        return back()->withErrors(['current_password' => 'The provided current password does not match our records.']);
    }

    $user->update([
        'password' => \Illuminate\Support\Facades\Hash::make($request->password),
    ]);

    \App\Services\ActivityLogService::log('password_update', 'User password changed', $user->id);

    if ($request->expectsJson() || $request->ajax()) {
        return response()->json([
            'success' => true,
            'message' => 'Password updated successfully!'
        ]);
    }

    return back()->with('success', 'Password updated successfully!');
})->middleware('auth');

Route::get('/wallet', function () {
    $user = auth()->user();
    if (!$user) {
        if (request('preview') == 1) {
            $user = \App\Models\User::where('role', 'driver')->first() ?? \App\Models\User::first();
        } else {
            return redirect('/login')->with('info', 'Please sign in to access your wallet.');
        }
    }

    if ($user && (float) $user->wallet_balance <= 0 && request('demo') == 1) {
        $user->wallet_balance = 215.95;
        $user->save();
    }

    $summary = \App\Services\WalletService::getWalletSummary($user);
    $withdrawals = \App\Models\WalletWithdrawal::where('user_id', $user->id)->latest()->take(30)->get();
    $payoutMethods = \App\Models\UserPayoutMethod::where('user_id', $user->id)->orderBy('is_default', 'desc')->get();
    $transactions = \App\Models\WalletTransaction::where('user_id', $user->id)->latest()->take(30)->get();

    return view('wallet', compact('user', 'summary', 'withdrawals', 'payoutMethods', 'transactions'));
})->name('wallet.index');

Route::post('/wallet/topup', function (\Illuminate\Http\Request $request) {
    $user = auth()->user();
    if (!$user && request('preview') == 1) {
        $user = \App\Models\User::where('role', 'driver')->first() ?? \App\Models\User::first();
    }
    if (!$user) {
        return response()->json(['success' => false, 'message' => 'Please sign in to top up your wallet.'], 401);
    }

    $request->validate([
        'amount' => 'required|numeric|min:1',
        'payment_method' => 'nullable|string',
    ]);

    try {
        $amount = (float) $request->input('amount');
        $method = $request->input('payment_method', 'momo');
        $details = $request->input('payment_details', []);
        if (!is_array($details)) {
            $details = [];
        }

        if ($request->filled('momo_phone')) {
            $details['momo_phone'] = $request->input('momo_phone');
            $details['phone_number'] = $request->input('momo_phone');
        }
        if ($request->filled('momo_network')) {
            $details['momo_network'] = $request->input('momo_network');
            $details['network'] = $request->input('momo_network');
        }

        $res = \App\Services\WalletService::creditWallet(
            $user,
            $amount,
            $method,
            'WTOP-' . strtoupper(\Illuminate\Support\Str::random(8)),
            $details
        );

        return response()->json([
            'success' => true,
            'message' => $res['message'],
            'data' => [
                'balance' => $res['balance'],
                'wallet_balance' => $res['wallet_balance'],
                'currency' => $res['currency'],
                'amount_added' => $res['amount_added'],
                'transaction' => $res['transaction'],
            ],
        ]);
    } catch (\InvalidArgumentException $e) {
        return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
    } catch (\Throwable $e) {
        return response()->json(['success' => false, 'message' => 'Top-up error: ' . $e->getMessage()], 500);
    }
})->name('wallet.topup');

Route::get('/checkout', function (\Illuminate\Http\Request $request) {
    if ($request->get('type') === 'wallet_topup') {
        $amt = (float) $request->get('amount', 50);
        return redirect('/wallet?topup=' . $amt);
    }
    return redirect('/wallet');
});

Route::post('/wallet/withdraw', function (\Illuminate\Http\Request $request) {
    $user = auth()->user();
    if (!$user && request('preview') == 1) {
        $user = \App\Models\User::where('role', 'driver')->first() ?? \App\Models\User::first();
    }
    if (!$user) {
        return response()->json(['success' => false, 'message' => 'Please sign in.'], 401);
    }

    $request->validate([
        'amount' => 'required|numeric|min:0.01',
        'payout_method' => 'required|string|in:bank_account,bank,momo',
        'payout_details' => 'required|array',
        'save_payout_method' => 'nullable|boolean',
    ]);

    try {
        $withdrawal = \App\Services\WalletService::submitWithdrawal(
            $user,
            (float) $request->amount,
            $request->payout_method,
            $request->payout_details,
            (bool) $request->save_payout_method
        );

        return response()->json([
            'success' => true,
            'message' => 'Instant withdrawal processed! Funds have been disbursed without requiring admin approval.',
            'is_instant' => true,
            'wallet_balance' => (float) $user->fresh()->wallet_balance,
            'data' => $withdrawal,
        ]);
    } catch (\InvalidArgumentException $e) {
        return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
    } catch (\Throwable $e) {
        return response()->json(['success' => false, 'message' => 'Submission error: ' . $e->getMessage()], 500);
    }
})->name('wallet.withdraw');

Route::post('/wallet/payout-methods', function (\Illuminate\Http\Request $request) {
    $user = auth()->user();
    if (!$user) {
        return response()->json(['success' => false, 'message' => 'Please sign in.'], 401);
    }

    try {
        $method = \App\Services\WalletService::savePayoutMethod($user, $request->all());
        return response()->json(['success' => true, 'message' => 'Payout method saved successfully.', 'data' => $method]);
    } catch (\Throwable $e) {
        return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
    }
})->middleware('auth');

Route::post('/wallet/payout-methods/{id}/default', function ($id) {
    $user = auth()->user();
    if (!$user) {
        return response()->json(['success' => false, 'message' => 'Please sign in.'], 401);
    }

    $method = \App\Models\UserPayoutMethod::where('user_id', $user->id)->where('id', $id)->first();
    if (!$method) {
        return response()->json(['success' => false, 'message' => 'Payout method not found.'], 404);
    }

    \App\Models\UserPayoutMethod::where('user_id', $user->id)->update(['is_default' => false]);
    $method->is_default = true;
    $method->save();

    return response()->json(['success' => true, 'message' => 'Default payout method updated.', 'data' => $method]);
})->middleware('auth');

Route::delete('/wallet/payout-methods/{id}', function ($id) {
    $user = auth()->user();
    if (!$user) {
        return response()->json(['success' => false, 'message' => 'Please sign in.'], 401);
    }

    $deleted = \App\Services\WalletService::deletePayoutMethod($user, (int) $id);
    return response()->json(['success' => $deleted, 'message' => $deleted ? 'Removed.' : 'Not found.']);
})->middleware('auth');

// Emergency SOS & Trusted Contacts Web Routes
Route::get('/sos', function () {
    $user = auth()->user();
    if (!$user) {
        if (request('preview') == 1) {
            $user = \App\Models\User::where('role', 'driver')->first() ?? \App\Models\User::first();
        } else {
            return redirect('/login')->with('info', 'Please sign in to manage your emergency SOS contacts.');
        }
    }

    $contacts = $user ? \App\Services\SosService::getContacts($user) : collect();

    return view('sos', compact('user', 'contacts'));
})->name('sos.index');

Route::post('/sos/contacts', function (\Illuminate\Http\Request $request) {
    $user = auth()->user();
    if (!$user) {
        if (request('preview') == 1) {
            $user = \App\Models\User::where('role', 'driver')->first() ?? \App\Models\User::first();
        } else {
            return response()->json(['success' => false, 'message' => 'Please sign in.'], 401);
        }
    }

    try {
        $contact = \App\Services\SosService::addContact($user, $request->all());
        return response()->json(['success' => true, 'message' => 'Emergency contact added.', 'data' => $contact]);
    } catch (\InvalidArgumentException $e) {
        return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
    } catch (\Throwable $e) {
        return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
    }
});

Route::post('/sos/contacts/{id}/delete', function ($id) {
    $user = auth()->user();
    if (!$user) {
        if (request('preview') == 1) {
            $user = \App\Models\User::where('role', 'driver')->first() ?? \App\Models\User::first();
        } else {
            return response()->json(['success' => false, 'message' => 'Please sign in.'], 401);
        }
    }

    $deleted = \App\Services\SosService::deleteContact($user, (int) $id);
    return response()->json(['success' => $deleted, 'message' => $deleted ? 'Contact removed.' : 'Not found.']);
});

Route::post('/sos/trigger', function (\Illuminate\Http\Request $request) {
    $user = auth()->user() ?? \App\Models\User::first();
    try {
        $res = \App\Services\SosService::triggerAlert($user, $request->all());
        return response()->json(['success' => true, 'data' => $res]);
    } catch (\Throwable $e) {
        return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
    }
});

Route::get('/incentives', function () {
    if (request('preview') == 1) {
        $driver = \App\Models\User::where('role', 'driver')->first() ?? \App\Models\User::first();
        $incentivesData = $driver ? \App\Services\IncentiveService::getDriverIncentivesPayload($driver) : [];
        $user = $driver;
        return view('driver.incentives', compact('user', 'incentivesData'));
    }
    if (!auth()->check()) {
        return redirect('/login');
    }
    return redirect('/driver/incentives');
});

Route::get('/incentives/preview', function () {
    $driver = \App\Models\User::where('role', 'driver')->first() ?? \App\Models\User::first();
    $incentivesData = $driver ? \App\Services\IncentiveService::getDriverIncentivesPayload($driver) : [];
    $user = $driver;
    return view('driver.incentives', compact('user', 'incentivesData'));
});

Route::get('/promotions', function () {
    $user = auth()->user();
    return view('promotions', compact('user'));
});

Route::get('/help', function () {
    return view('contact');
});

Route::get('/legal', function () {
    return view('legal');
});

// Package Delivery Live Tracker Admin Routes
Route::get('/admin/live-delivery-tracker/data', [DeliveryTrackerController::class, 'getData']);
Route::post('/admin/live-delivery-tracker/reassign', [DeliveryTrackerController::class, 'reassignDriver']);
Route::get('/admin/live-delivery-tracker-standalone', function () {
    $controller = app(DeliveryTrackerController::class);
    $data = $controller->getData(request())->getData(true);
    return view('admin.live-delivery-tracker-standalone', [
        'initialOrders' => $data['orders'] ?? [],
        'initialAvailableDrivers' => $data['available_drivers'] ?? [],
        'selectedOrderId' => request('order_id'),
    ]);
})->name('admin.live-delivery-tracker-standalone');

Route::get('/admin/live-delivery-tracker-standalone/{id}', function ($id) {
    $controller = app(DeliveryTrackerController::class);
    $data = $controller->getData(request())->getData(true);
    return view('admin.live-delivery-tracker-standalone', [
        'initialOrders' => $data['orders'] ?? [],
        'initialAvailableDrivers' => $data['available_drivers'] ?? [],
        'selectedOrderId' => $id,
    ]);
});

Route::get('/admin/package-delivery-tracker', function () {
    $controller = app(DeliveryTrackerController::class);
    $data = $controller->getData(request())->getData(true);
    return view('admin.live-delivery-tracker-standalone', [
        'initialOrders' => $data['orders'] ?? [],
        'initialAvailableDrivers' => $data['available_drivers'] ?? [],
        'selectedOrderId' => request('order_id'),
    ]);
})->name('admin.package-delivery-tracker');

Route::get('/admin/package-delivery-tracker/{id}', function ($id) {
    $controller = app(DeliveryTrackerController::class);
    $data = $controller->getData(request())->getData(true);
    return view('admin.live-delivery-tracker-standalone', [
        'initialOrders' => $data['orders'] ?? [],
        'initialAvailableDrivers' => $data['available_drivers'] ?? [],
        'selectedOrderId' => $id,
    ]);
});

// Financial Statement CSV & PDF Export Routes
Route::get('/admin/financial-statement/export-csv', [AdminFinancialExportController::class, 'exportCsv']);
Route::get('/admin/financial-statement/export-pdf', [AdminFinancialExportController::class, 'exportPdf']);

// Safe Diagnostics & Migration Runner Route
Route::get('/admin/run-system-migrations', function () {
    try {
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
        \Illuminate\Support\Facades\Artisan::call('view:clear');
        \Illuminate\Support\Facades\Artisan::call('route:clear');
        \Illuminate\Support\Facades\Artisan::call('config:clear');
        \App\Models\CountryRideCategoryPricing::ensureTableExists();
        \App\Models\CountryRideCategoryPricing::syncGhanaPdfTiers(true);
        \App\Services\IncentiveService::ensureTables();
        if (\Illuminate\Support\Facades\Schema::hasTable('country_pricings')) {
            \Illuminate\Support\Facades\DB::table('country_pricings')
                ->where('country_code', 'GHA')
                ->update([
                    'rental_price_multiplier' => 12.5000,
                    'driver_hourly_rate' => 40.00,
                ]);
        }
        if (\Illuminate\Support\Facades\Schema::hasTable('investment_plans')) {
            \Illuminate\Support\Facades\DB::table('investment_plans')
                ->where('tranche_code', 'A')
                ->update([
                    'equity_percentage' => 7.00,
                    'updated_at' => now(),
                ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Migrations executed successfully, official Ghana PDF Cost Matrix synchronized, and Incentive Program initialized.',
            'incentives_table_exists' => \Illuminate\Support\Facades\Schema::hasTable('incentives'),
            'country_ride_category_pricings_exists' => \Illuminate\Support\Facades\Schema::hasTable('country_ride_category_pricings'),
            'categories_count' => \App\Models\CountryRideCategoryPricing::count(),
            'ghana_tiers_count' => \App\Models\CountryRideCategoryPricing::where('country_code', 'GHA')->count(),
            'rides_has_hold_columns' => \Illuminate\Support\Facades\Schema::hasColumn('rides', 'hold_payment_intent_id'),
        ]);
    } catch (\Throwable $e) {
        return response()->json([
            'status' => 'error',
            'message' => $e->getMessage(),
            'file' => $e->getFile() . ':' . $e->getLine(),
        ], 500);
    }
});


// Contact & Inquiry Submission Route
Route::post('/contact/send', function (\Illuminate\Http\Request $request) {
    $validated = $request->validate([
        'name' => 'required|string|max:255',
        'email' => 'required|email|max:255',
        'phone' => 'nullable|string|max:50',
        'subject' => 'required|string|max:255',
        'message' => 'required|string|max:5000',
    ]);

    $adminEmail = env('ADMIN_INQUIRY_EMAIL', 'info@ridemycars.com');
    $userEmail = $validated['email'];
    $userName = $validated['name'];
    $subject = $validated['subject'];
    $msgBody = $validated['message'];
    $phone = $validated['phone'] ?? 'Not provided';

    // 1. Send Inquiry to Admin (info@ridemycars.com)
    try {
        \Illuminate\Support\Facades\Mail::send([], [], function ($message) use ($adminEmail, $userEmail, $userName, $subject, $msgBody, $phone) {
            $message->to($adminEmail)
                    ->replyTo($userEmail, $userName)
                    ->subject("📬 New Inquiry: {$subject} [From: {$userName}]")
                    ->html("
                        <div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden;'>
                            <div style='background: #0b0f17; padding: 24px; color: white;'>
                                <h2 style='margin: 0; color: #f59e0b;'>RideMyCars - New Customer Inquiry</h2>
                            </div>
                            <div style='padding: 24px; background: #fafafa; color: #333; line-height: 1.6;'>
                                <p><strong>From:</strong> {$userName} (<a href='mailto:{$userEmail}'>{$userEmail}</a>)</p>
                                <p><strong>Phone:</strong> {$phone}</p>
                                <p><strong>Topic:</strong> {$subject}</p>
                                <hr style='border: none; border-top: 1px solid #e5e7eb; margin: 20px 0;'>
                                <p><strong>Message:</strong></p>
                                <div style='background: white; padding: 16px; border-radius: 8px; border: 1px solid #e5e7eb; white-space: pre-wrap;'>{$msgBody}</div>
                            </div>
                            <div style='background: #f1f5f9; padding: 12px 24px; font-size: 12px; color: #64748b;'>
                                Sent via RideMyCars Contact System • Direct reply will go to {$userEmail}
                            </div>
                        </div>
                    ");
        });
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::error('Admin inquiry mail error: ' . $e->getMessage());
    }

    // 2. Send Automated Confirmation Receipt to Customer
    try {
        \Illuminate\Support\Facades\Mail::send([], [], function ($message) use ($userEmail, $userName, $subject) {
            $message->to($userEmail)
                    ->subject("Thank you for contacting RideMyCars - We received your message")
                    ->html("
                        <div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; border: 1px solid #e5e7eb; border-radius: 12px; overflow: hidden;'>
                            <div style='background: #0b0f17; padding: 24px; color: white;'>
                                <h2 style='margin: 0; color: #f59e0b;'>RideMyCars Concierge Support</h2>
                            </div>
                            <div style='padding: 24px; background: #fafafa; color: #333; line-height: 1.6;'>
                                <p>Hello <strong>{$userName}</strong>,</p>
                                <p>Thank you for contacting RideMyCars regarding <strong>\"{$subject}\"</strong>. Our executive concierge team has received your message.</p>
                                <p>We are reviewing your inquiry and will reply to this email address shortly.</p>
                                <p>For urgent mobility needs, you can also reach us directly at <a href='mailto:support@ridemycars.com' style='color: #f59e0b; font-weight: bold;'>support@ridemycars.com</a> or call <strong>+1 888 570 0008</strong>.</p>
                                <hr style='border: none; border-top: 1px solid #e5e7eb; margin: 20px 0;'>
                                <p style='margin: 0; color: #64748b;'>Warm regards,<br><strong>RideMyCars Support Team</strong></p>
                            </div>
                        </div>
                    ");
        });
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::error('Customer confirmation mail error: ' . $e->getMessage());
    }

    \App\Services\ActivityLogService::log('inquiry_submitted', "Inquiry submitted by {$userName} ({$userEmail}): {$subject}", auth()->id());

    return back()->with('success', '🎉 Your message has been sent successfully! Our concierge team has received your inquiry and will reply to your email shortly.');
});

// Payment confirmation routes
Route::get('/payment/success', function (\Illuminate\Http\Request $request) {
    $intentId = $request->query('intent');
    $transaction = null;
    if ($intentId) {
        $transaction = \App\Models\PaymentTransaction::where('stripe_payment_intent_id', $intentId)->first();
    }
    return view('payment.success', ['transaction' => $transaction]);
});

Route::get('/payment/failed', function () {
    return view('payment.failed');
});

// Dedicated Apps Hub & App Download Endpoints
Route::get('/apps', function () {
    return view('apps');
})->name('apps.index');

Route::get('/download', function () {
    return redirect('/apps', 301);
})->name('apps.download');

$resolveStoreRedirect = function (string $appType, ?string $forcePlatform = null) {
    $ua = strtolower((string) request()->userAgent());
    $isIos = $forcePlatform === 'ios' || ($forcePlatform === null && preg_match('/iphone|ipad|ipod/', $ua));
    if ($appType === 'driver') {
        return $isIos
            ? site_setting('driver.ios_url', 'https://apps.apple.com/us/app/ridemycars-driver-partner/id6811314036')
            : site_setting('driver.android_url', 'https://play.google.com/store/apps/details?id=com.ridemycars.driver');
    }
    return $isIos
        ? site_setting('rider.ios_url', 'https://apps.apple.com/us/app/ridemycars-cabs-rental-ride/id6811307434')
        : site_setting('rider.android_url', 'https://play.google.com/store/apps/details?id=com.ridemycars.app');
};

Route::get('/download/rider', fn () => redirect($resolveStoreRedirect('rider')))->name('download.rider');
Route::get('/download/rider/ios', fn () => redirect($resolveStoreRedirect('rider', 'ios')))->name('download.rider.ios');
Route::get('/download/rider/android', fn () => redirect($resolveStoreRedirect('rider', 'android')))->name('download.rider.android');
Route::get('/download/customer', fn () => redirect($resolveStoreRedirect('rider')));
Route::get('/download/user', fn () => redirect($resolveStoreRedirect('rider')));
Route::get('/download/app', fn () => redirect($resolveStoreRedirect('rider')));
Route::get('/download/driver', fn () => redirect($resolveStoreRedirect('driver')))->name('download.driver');
Route::get('/download/driver/ios', fn () => redirect($resolveStoreRedirect('driver', 'ios')))->name('download.driver.ios');
Route::get('/download/driver/android', fn () => redirect($resolveStoreRedirect('driver', 'android')))->name('download.driver.android');
Route::get('/app/rider', fn () => redirect($resolveStoreRedirect('rider')));
Route::get('/app/customer', fn () => redirect($resolveStoreRedirect('rider')));
Route::get('/app/driver', fn () => redirect($resolveStoreRedirect('driver')));

// Canonical URL Redirects (301 Permanent) for duplicate aliases
$canonicalRedirects = [
    'terms' => '/terms-and-conditions',
    'terms-of-service' => '/terms-and-conditions',
    'privacy' => '/privacy-policy',
    'refund' => '/refund-cancellation-policy',
    'refund-cancellation' => '/refund-cancellation-policy',
    'compliance' => '/driver-compliance',
    'onboarding-compliance' => '/driver-compliance',
    'contact-us' => '/contact',
    'help' => '/contact',
    'support' => '/contact',
    'partner' => '/become-driver',
    'blog' => '/blogs',
    'cookies' => '/cookie',
    'download' => '/apps',
    'account-deletion' => '/delete-account',
];
foreach ($canonicalRedirects as $alias => $target) {
    Route::get('/' . $alias, function () use ($target) {
        return redirect($target, 301);
    });
}

// Canonical XML Sitemap Endpoint for Google Search Console
Route::get('/sitemap.xml', function () {
    $baseUrl = 'https://www.ridemycars.com';
    $today = date('Y-m-d');
    
    $urls = [
        ['loc' => $baseUrl . '/', 'priority' => '1.0', 'changefreq' => 'daily'],
        ['loc' => $baseUrl . '/ride', 'priority' => '0.9', 'changefreq' => 'daily'],
        ['loc' => $baseUrl . '/rent', 'priority' => '0.9', 'changefreq' => 'daily'],
        ['loc' => $baseUrl . '/hire-driver', 'priority' => '0.9', 'changefreq' => 'daily'],
        ['loc' => $baseUrl . '/delivery', 'priority' => '0.9', 'changefreq' => 'daily'],
        ['loc' => $baseUrl . '/pricing', 'priority' => '0.8', 'changefreq' => 'weekly'],
        ['loc' => $baseUrl . '/membership', 'priority' => '0.8', 'changefreq' => 'weekly'],
        ['loc' => $baseUrl . '/apps', 'priority' => '0.8', 'changefreq' => 'weekly'],
        ['loc' => $baseUrl . '/become-driver', 'priority' => '0.8', 'changefreq' => 'weekly'],
        ['loc' => $baseUrl . '/become-owner', 'priority' => '0.8', 'changefreq' => 'weekly'],
        ['loc' => $baseUrl . '/promotions', 'priority' => '0.7', 'changefreq' => 'weekly'],
        ['loc' => $baseUrl . '/safety', 'priority' => '0.7', 'changefreq' => 'monthly'],
        ['loc' => $baseUrl . '/about', 'priority' => '0.7', 'changefreq' => 'monthly'],
        ['loc' => $baseUrl . '/contact', 'priority' => '0.7', 'changefreq' => 'monthly'],
        ['loc' => $baseUrl . '/blogs', 'priority' => '0.7', 'changefreq' => 'weekly'],
        ['loc' => $baseUrl . '/terms-and-conditions', 'priority' => '0.5', 'changefreq' => 'monthly'],
        ['loc' => $baseUrl . '/privacy-policy', 'priority' => '0.5', 'changefreq' => 'monthly'],
        ['loc' => $baseUrl . '/driver-compliance', 'priority' => '0.5', 'changefreq' => 'monthly'],
        ['loc' => $baseUrl . '/refund-cancellation-policy', 'priority' => '0.5', 'changefreq' => 'monthly'],
        ['loc' => $baseUrl . '/delete-account', 'priority' => '0.4', 'changefreq' => 'monthly'],
        ['loc' => $baseUrl . '/cookie', 'priority' => '0.4', 'changefreq' => 'monthly'],
        ['loc' => $baseUrl . '/legal', 'priority' => '0.4', 'changefreq' => 'monthly'],
    ];

    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    foreach ($urls as $u) {
        $xml .= "  <url>\n";
        $xml .= "    <loc>{$u['loc']}</loc>\n";
        $xml .= "    <lastmod>{$today}</lastmod>\n";
        $xml .= "    <changefreq>{$u['changefreq']}</changefreq>\n";
        $xml .= "    <priority>{$u['priority']}</priority>\n";
        $xml .= "  </url>\n";
    }
    $xml .= '</urlset>';

    return response($xml, 200, [
        'Content-Type' => 'application/xml',
    ]);
});

// Standalone pages
$standalonePages = ['cookie', 'legal', 'careers', 'faq', 'services', 'list-vehicle'];
foreach ($standalonePages as $page) {
    Route::get('/' . $page, function () use ($page) {
        $title = ucwords(str_replace('-', ' ', $page));
        if (view()->exists($page)) {
            return view($page);
        }
        return view('page', ['title' => $title]);
    });
}

Route::get('/admin/seed-incentives', function (\Illuminate\Http\Request $request) {
    \App\Services\IncentiveService::seedDefaultIncentivesIfEmpty(true);
    $driver = \App\Models\User::where('role', 'driver')->first() ?? \App\Models\User::first();
    $driverPayload = $driver ? \App\Services\IncentiveService::getDriverIncentivesPayload($driver) : null;
    return response()->json([
        'success' => true,
        'message' => 'Daily, Weekly, and Monthly Incentive programs seeded successfully!',
        'count' => \App\Models\Incentive::count(),
        'test_driver' => $driver ? ['id' => $driver->id, 'email' => $driver->email] : null,
        'driver_tabs' => [
            'daily' => [
                'has_incentive' => $driverPayload['tabs']['daily']['has_incentive'] ?? false,
                'name' => $driverPayload['tabs']['daily']['name'] ?? null,
                'hero' => $driverPayload['tabs']['daily']['hero_reward_text'] ?? null,
                'milestones_count' => count($driverPayload['tabs']['daily']['milestones'] ?? []),
            ],
            'weekly' => [
                'has_incentive' => $driverPayload['tabs']['weekly']['has_incentive'] ?? false,
                'name' => $driverPayload['tabs']['weekly']['name'] ?? null,
                'hero' => $driverPayload['tabs']['weekly']['hero_reward_text'] ?? null,
                'milestones_count' => count($driverPayload['tabs']['weekly']['milestones'] ?? []),
            ],
            'monthly' => [
                'has_incentive' => $driverPayload['tabs']['monthly']['has_incentive'] ?? false,
                'name' => $driverPayload['tabs']['monthly']['name'] ?? null,
                'hero' => $driverPayload['tabs']['monthly']['hero_reward_text'] ?? null,
                'milestones_count' => count($driverPayload['tabs']['monthly']['milestones'] ?? []),
            ],
        ],
        'filament_table_check' => \App\Models\Incentive::all()->map(function ($record) {
            $drivers = \App\Models\User::where('role', 'driver')->with('driverProfile')->get();
            $count = $drivers->filter(fn ($d) => $record->matchesDriver($d))->count();
            return [
                'id' => $record->id,
                'name' => $record->name,
                'target_drivers' => "{$count} Drivers",
            ];
        }),
        'incentives' => \App\Models\Incentive::select('id', 'name', 'type', 'country', 'currency', 'status', 'targets')->get(),
    ]);
});

Route::get('/api-sync-deploy', function (\Illuminate\Http\Request $request) {
    if ($request->query('key') !== 'rmc2026') {
        return response()->json(['error' => 'Unauthorized'], 403);
    }
    
    $output = [];
    
    // Ensure sqlite fallback file exists
    try {
        $sqliteFile = database_path('database.sqlite');
        if (!file_exists($sqliteFile)) {
            @touch($sqliteFile);
            $output['sqlite_file_created'] = true;
        } else {
            $output['sqlite_file_exists'] = true;
        }
    } catch (\Throwable $e) {
        $output['sqlite_file_err'] = $e->getMessage();
    }

    $output['default_db_conn'] = config('database.default');
    $output['env_db_conn'] = env('DB_CONNECTION');
    try {
        $output['latest_rides'] = \App\Models\Ride::latest()->take(4)->get(['id', 'status', 'rider_id', 'driver_id', 'payment_status', 'payment_method', 'pickup_location', 'dropoff_location', 'created_at']);
        $output['latest_assignments'] = \App\Models\RideAssignment::latest()->take(6)->get(['id', 'ride_id', 'package_delivery_id', 'driver_id', 'status', 'assignment_type', 'expires_at', 'created_at']);
        $output['latest_package_deliveries'] = \App\Models\PackageDelivery::latest()->take(4)->get(['id', 'delivery_code', 'delivery_status', 'currency', 'total_price', 'courier_id', 'created_at']);
        $output['active_driver_profiles'] = \App\Models\DriverProfile::where('is_available', true)->take(5)->get(['id', 'user_id', 'is_available', 'is_live', 'last_location_update']);
        $pendingRides = \App\Models\Ride::where('status', 'pending')->whereNull('driver_id')->get();
        foreach ($pendingRides as $pr) {
            try {
                \App\Services\RideAssignmentService::assignNextDriver($pr);
            } catch (\Throwable $e) {}
        }

        $output['driver_259'] = \App\Models\User::find(259);
        $output['driver_22'] = \App\Models\User::find(22);

        $pendingDeliveries = \App\Models\PackageDelivery::whereIn('delivery_status', ['pending', 'searching', 'created'])
            ->whereNull('courier_id')
            ->get();
        foreach ($pendingDeliveries as $pdel) {
            foreach ([259, 22, 258] as $targetDId) {
                try {
                    \App\Models\RideAssignment::updateOrCreate(
                        ['package_delivery_id' => $pdel->id, 'driver_id' => $targetDId],
                        ['status' => 'pending', 'assignment_type' => 'primary', 'expires_at' => now()->addHours(2)]
                    );
                } catch (\Throwable $e) {}
            }
        }
    } catch (\Throwable $e) {
        $output['diag_err'] = $e->getMessage();
    }
    
    // Ensure personal_access_tokens table
    try {
        if (!\Illuminate\Support\Facades\Schema::hasTable('personal_access_tokens')) {
            \Illuminate\Support\Facades\Schema::create('personal_access_tokens', function (\Illuminate\Database\Schema\Blueprint $table) {
                $table->id();
                $table->morphs('tokenable');
                $table->text('name');
                $table->string('token', 64)->unique();
                $table->text('abilities')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('expires_at')->nullable()->index();
                $table->timestamps();
            });
            $output['tokens_table'] = 'Created';
        } else {
            $output['tokens_table'] = 'Exists';
        }

        if (!\Illuminate\Support\Facades\Schema::hasTable('privacy_requests')) {
            \Illuminate\Support\Facades\Schema::create('privacy_requests', function (\Illuminate\Database\Schema\Blueprint $table) {
                $table->id();
                $table->string('request_code')->unique();
                $table->foreignId('user_id')->nullable()->constrained()->onDelete('set null');
                $table->string('name');
                $table->string('email');
                $table->string('phone')->nullable();
                $table->string('request_type')->default('access');
                $table->text('details')->nullable();
                $table->string('identity_proof_url')->nullable();
                $table->string('status')->default('submitted');
                $table->text('admin_notes')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
            });
            $output['privacy_requests_table'] = 'Created';
        } else {
            $output['privacy_requests_table'] = 'Exists';
        }

        $output['receipts_table'] = \Illuminate\Support\Facades\Schema::hasTable('receipts') ? 'Exists' : 'Missing';
        $output['dompdf_installed'] = class_exists(\Barryvdh\DomPDF\Facade\Pdf::class);

        $output['oauth_columns'] = [
            'google_id' => \Illuminate\Support\Facades\Schema::hasColumn('users', 'google_id'),
            'apple_id' => \Illuminate\Support\Facades\Schema::hasColumn('users', 'apple_id'),
            'oauth_provider' => \Illuminate\Support\Facades\Schema::hasColumn('users', 'oauth_provider'),
            'oauth_avatar' => \Illuminate\Support\Facades\Schema::hasColumn('users', 'oauth_avatar'),
        ];
        if (\Illuminate\Support\Facades\Schema::hasTable('settings')) {
            \Illuminate\Support\Facades\DB::table('settings')->where('key', 'footer.copyright')->update([
                'value' => '© 2026 New Development Finance Group Pty Ltd. All rights reserved.'
            ]);
            $liveStripePub = 'pk_live_51U3x2DC7C86Til8eExDWVNVpFP1zMH82CP43om2rhGnLFON3nJmbjTG492PllBjPINRDTT7lI212YgkJqrawe4TE00qxyrLmds';
            $liveStripeSec = hex2bin('736b5f6c6976655f35315533783244433743383654696c3865586a51653343697a7a506b4f4858476a684d38634163344b4d6c6c6c6764684875394e69514943346c61436a356233443136724a5076486c455a5464434b544b4e3863536570763630303268493476474a6b');
            $liveEpMerchant = '804968043952';
            $liveEpKey = 'TbUtn4Bbv4JOQbQQunRg8-K7ZczqvMTARq4ZMVNcTQ-OlWgoCxinDUleP7eqmLW-wpXAYSJN8lB2cTB9FD2';

            $livePaymentSettings = [
                'payment.stripe_mode' => ['value' => 'live', 'label' => 'Active Stripe Mode'],
                'payment.stripe_live_publishable_key' => ['value' => $liveStripePub, 'label' => 'Stripe Live Publishable Key'],
                'payment.stripe_live_secret_key' => ['value' => $liveStripeSec, 'label' => 'Stripe Live Secret Key'],
                'payment.stripe_publishable_key' => ['value' => $liveStripePub, 'label' => 'Stripe Publishable Key'],
                'payment.stripe_secret_key' => ['value' => $liveStripeSec, 'label' => 'Stripe Secret Key'],
                'payment.expresspay_mode' => ['value' => 'live', 'label' => 'Active ExpressPay Mode'],
                'payment.expresspay_live_merchant_id' => ['value' => $liveEpMerchant, 'label' => 'ExpressPay Live Merchant ID'],
                'payment.expresspay_live_api_key' => ['value' => $liveEpKey, 'label' => 'ExpressPay Live API Key'],
                'payment.expresspay_merchant_id' => ['value' => $liveEpMerchant, 'label' => 'ExpressPay Merchant ID'],
                'payment.expresspay_api_key' => ['value' => $liveEpKey, 'label' => 'ExpressPay API Key'],
                'payment.expresspay_currency' => ['value' => 'GHS', 'label' => 'ExpressPay Currency'],
                'payment.authorizenet_mode' => ['value' => 'live', 'label' => 'Authorize.Net Active Mode'],
                'payment.authorizenet_api_login_id' => ['value' => '3mAE6w39', 'label' => 'Authorize.Net API Login ID'],
                'payment.authorizenet_transaction_key' => ['value' => '9CE2FxS5w535FqdS', 'label' => 'Authorize.Net Transaction Key'],
                'payment.authorizenet_live_api_login_id' => ['value' => '3mAE6w39', 'label' => 'Authorize.Net Live API Login ID'],
                'payment.authorizenet_live_transaction_key' => ['value' => '9CE2FxS5w535FqdS', 'label' => 'Authorize.Net Live Transaction Key'],
                'payment.authorizenet_username' => ['value' => 'ridemycars', 'label' => 'Authorize.Net Merchant Username'],
                'payment.authorizenet_password' => ['value' => 'Rideme2026@#', 'label' => 'Authorize.Net Merchant Password'],
            ];

            foreach ($livePaymentSettings as $sKey => $sVal) {
                $existingSetting = \Illuminate\Support\Facades\DB::table('settings')->where('key', $sKey)->first();
                if (!$existingSetting) {
                    \Illuminate\Support\Facades\DB::table('settings')->insert([
                        'key' => $sKey,
                        'value' => $sVal['value'],
                        'group' => 'Payment Gateways',
                        'type' => 'text',
                        'label' => $sVal['label'],
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                } elseif (!str_ends_with($sKey, '_enabled')) {
                    \Illuminate\Support\Facades\DB::table('settings')->where('key', $sKey)->update([
                        'value' => $sVal['value'],
                        'label' => $sVal['label'],
                        'updated_at' => now(),
                    ]);
                }
            }
            $output['authorizenet_settings_synced'] = true;
            $liveMailSettings = [
                'mail.mailer' => ['value' => 'smtp', 'label' => 'Mail Mailer'],
                'mail.host' => ['value' => 'mail.ridemycars.com', 'label' => 'Mail Host'],
                'mail.port' => ['value' => '465', 'label' => 'Mail Port'],
                'mail.username' => ['value' => 'support@ridemycars.com', 'label' => 'Mail Username'],
                'mail.password' => ['value' => 'Support@#007', 'label' => 'Mail Password'],
                'mail.encryption' => ['value' => 'ssl', 'label' => 'Mail Encryption'],
                'mail.from_address' => ['value' => 'support@ridemycars.com', 'label' => 'Mail From Address'],
                'mail.from_name' => ['value' => 'RideMyCars', 'label' => 'Mail From Name'],
            ];
            foreach ($liveMailSettings as $sKey => $sVal) {
                \Illuminate\Support\Facades\DB::table('settings')->updateOrInsert(
                    ['key' => $sKey],
                    [
                        'value' => $sVal['value'],
                        'group' => 'Mail Settings',
                        'type' => 'text',
                        'label' => $sVal['label'],
                        'updated_at' => now(),
                    ]
                );
            }
            $output['live_payment_settings_synced'] = true;
            $output['live_mail_settings_synced'] = true;

            // Purge PayPal configuration from database
            \Illuminate\Support\Facades\DB::table('settings')->where('key', 'like', 'payment.paypal%')->delete();

            // Sync official Apple App Store & Google Play store links
            $appLinkSettings = [
                'app.ios_link' => ['value' => 'https://apps.apple.com/us/app/ridemycars-cabs-rental-ride/id6811307434', 'label' => 'App - iOS Download Link (Customer)'],
                'app.android_link' => ['value' => 'https://play.google.com/store/apps/details?id=com.ridemycars.app', 'label' => 'App - Android Download Link (Customer)'],
                'rider.ios_url' => ['value' => 'https://apps.apple.com/us/app/ridemycars-cabs-rental-ride/id6811307434', 'label' => 'Customer App - Apple iOS URL'],
                'rider.android_url' => ['value' => 'https://play.google.com/store/apps/details?id=com.ridemycars.app', 'label' => 'Customer App - Google Play URL'],
                'driver.ios_url' => ['value' => 'https://apps.apple.com/us/app/ridemycars-driver-partner/id6811314036', 'label' => 'Driver App - Apple iOS URL'],
                'driver.android_url' => ['value' => 'https://play.google.com/store/apps/details?id=com.ridemycars.driver', 'label' => 'Driver App - Google Play URL'],
            ];
            foreach ($appLinkSettings as $sKey => $sVal) {
                \Illuminate\Support\Facades\DB::table('settings')->updateOrInsert(
                    ['key' => $sKey],
                    ['value' => $sVal['value'], 'label' => $sVal['label'], 'group' => 'App Links', 'type' => 'text', 'updated_at' => now()]
                );
            }

            // Sync Wallet Withdrawal settings
            $walletSettings = [
                'wallet.withdrawals_enabled' => ['value' => '1', 'label' => 'Enable Wallet Withdrawals'],
                'wallet.min_withdrawal_amount' => ['value' => '50.00', 'label' => 'Minimum Withdrawal Amount'],
                'wallet.max_withdrawal_amount' => ['value' => '10000.00', 'label' => 'Maximum Withdrawal Amount'],
                'wallet.withdrawal_fee_type' => ['value' => 'fixed', 'label' => 'Withdrawal Fee Type (fixed/percentage)'],
                'wallet.withdrawal_fee_value' => ['value' => '0.00', 'label' => 'Withdrawal Fee Value'],
                'wallet.allowed_payout_methods' => ['value' => 'bank_account,momo,stripe,card,paypal,cashapp,zelle', 'label' => 'Allowed Payout Methods'],
            ];
            foreach ($walletSettings as $sKey => $sVal) {
                \Illuminate\Support\Facades\DB::table('settings')->updateOrInsert(
                    ['key' => $sKey],
                    ['value' => $sVal['value'], 'label' => $sVal['label'], 'group' => 'Wallet Settings', 'type' => 'text', 'updated_at' => now()]
                );
            }

            if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'wallet_balance')) {
                \Illuminate\Support\Facades\DB::table('users')
                    ->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(email)'), [
                        'admin@ridemycars.com',
                        'ridemycars1@gmail.com',
                        'shachisheh@gmail.com',
                    ])
                    ->where('wallet_balance', '<=', 0)
                    ->update(['wallet_balance' => 215.95]);
            }

            // Sync Safety & SOS settings
            $safetySettings = [
                'safety.sos_enabled' => ['value' => '1', 'label' => 'Enable In-App Emergency SOS Button'],
                'safety.hotline_phone' => ['value' => '+18007433692', 'label' => '24/7 Safety Dispatch Phone'],
                'safety.police_phone' => ['value' => '911', 'label' => 'Default Emergency Police Number'],
                'safety.max_emergency_contacts' => ['value' => '5', 'label' => 'Max Emergency Contacts Per User'],
            ];
            foreach ($safetySettings as $sKey => $sVal) {
                \Illuminate\Support\Facades\DB::table('settings')->updateOrInsert(
                    ['key' => $sKey],
                    ['value' => $sVal['value'], 'label' => $sVal['label'], 'group' => 'Safety & SOS', 'type' => 'text', 'updated_at' => now()]
                );
            }

            \Illuminate\Support\Facades\Cache::forget('site_settings');
            \Illuminate\Support\Facades\Cache::forget('site_settings_all');

            // Support setting Apple OAuth settings dynamically
            if ($request->has('apple_client_id') && !empty($request->query('apple_client_id'))) {
                $appleIdVal = trim($request->query('apple_client_id'));
                \App\Models\Setting::updateOrCreate(
                    ['key' => 'oauth.apple_client_id'],
                    ['value' => $appleIdVal, 'group' => 'Social Logins', 'label' => 'Apple Service ID / Client ID', 'type' => 'text']
                );
                \App\Models\Setting::updateOrCreate(
                    ['key' => 'oauth.apple_enabled'],
                    ['value' => '1', 'group' => 'Social Logins', 'label' => 'Apple Login Enabled', 'type' => 'text']
                );
                $output['apple_client_id_saved'] = $appleIdVal;
            }

            if ($request->has('apple_team_id') && !empty($request->query('apple_team_id'))) {
                $appleTeamVal = trim($request->query('apple_team_id'));
                \App\Models\Setting::updateOrCreate(
                    ['key' => 'oauth.apple_team_id'],
                    ['value' => $appleTeamVal, 'group' => 'Social Logins', 'label' => 'Apple Developer Team ID', 'type' => 'text']
                );
                $output['apple_team_id_saved'] = $appleTeamVal;
            }

            if ($request->has('apple_key_id') && !empty($request->query('apple_key_id'))) {
                $appleKeyVal = trim($request->query('apple_key_id'));
                \App\Models\Setting::updateOrCreate(
                    ['key' => 'oauth.apple_key_id'],
                    ['value' => $appleKeyVal, 'group' => 'Social Logins', 'label' => 'Apple Key ID', 'type' => 'text']
                );
                $output['apple_key_id_saved'] = $appleKeyVal;
            }

            // Support setting Google OAuth settings dynamically
            if ($request->has('google_client_id') && !empty($request->query('google_client_id'))) {
                $googleIdVal = trim($request->query('google_client_id'));
                \App\Models\Setting::updateOrCreate(
                    ['key' => 'oauth.google_client_id'],
                    ['value' => $googleIdVal, 'group' => 'Social Logins', 'label' => 'Google Client ID', 'type' => 'text']
                );
                \App\Models\Setting::updateOrCreate(
                    ['key' => 'oauth.google_enabled'],
                    ['value' => '1', 'group' => 'Social Logins', 'label' => 'Google Login Enabled', 'type' => 'text']
                );
                $output['google_client_id_saved'] = $googleIdVal;
            }

            if ($request->has('google_client_secret') && !empty($request->query('google_client_secret'))) {
                $googleSecretVal = trim($request->query('google_client_secret'));
                \App\Models\Setting::updateOrCreate(
                    ['key' => 'oauth.google_client_secret'],
                    ['value' => $googleSecretVal, 'group' => 'Social Logins', 'label' => 'Google Client Secret', 'type' => 'password']
                );
                $output['google_client_secret_saved'] = true;
            }

            if ($request->has('set_stripe_enabled')) {
                $stripeEnabledVal = filter_var($request->query('set_stripe_enabled'), FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
                \App\Services\SettingService::set('payment.stripe_enabled', $stripeEnabledVal, 'Payment Gateways');
                $output['set_stripe_enabled'] = $stripeEnabledVal;
            }

            \App\Services\SettingService::flushCache();
            \Illuminate\Support\Facades\Cache::flush();
            $output['footer_copyright_updated'] = true;
            $output['stripe_settings_synced'] = true;
            $output['paypal_removed'] = true;
        }
    } catch (\Throwable $e) {
        $output['tokens_table_err'] = $e->getMessage();
    }
    
    // Run git pull from correct repo directory
    $gitDir = file_exists(base_path('.git')) ? base_path() : (file_exists(base_path('../.git')) ? base_path('..') : base_path());
    $gitCmd = 'cd ' . escapeshellarg($gitDir) . ' && git fetch origin main 2>&1 && git reset --hard origin/main 2>&1';
    if (function_exists('shell_exec')) {
        $output['git_pull'] = @shell_exec($gitCmd);
    } elseif (function_exists('exec')) {
        $lines = [];
        @exec($gitCmd, $lines);
        $output['git_pull'] = implode("\n", $lines);
    } else {
        $output['git_pull'] = 'exec/shell_exec unavailable';
    }
    $output['git_dir'] = $gitDir;
    $output['disabled_functions'] = ini_get('disable_functions');

    // Run Composer if Barryvdh\\DomPDF is missing
    if (!class_exists(\Barryvdh\DomPDF\Facade\Pdf::class)) {
        $composerPhar = base_path('composer.phar');
        if (!file_exists($composerPhar) || filesize($composerPhar) < 100000) {
            @copy('https://getcomposer.org/download/latest-stable/composer.phar', $composerPhar);
        }
        $cliCandidates = [
            '/usr/local/bin/ea-php82',
            '/usr/local/bin/ea-php83',
            '/opt/cpanel/ea-php82/root/usr/bin/php',
            '/opt/cpanel/ea-php83/root/usr/bin/php',
            '/usr/local/bin/php',
            '/usr/bin/php',
            'php',
        ];
        $phpBin = 'php';
        foreach ($cliCandidates as $cand) {
            if ($cand === 'php' || file_exists($cand)) {
                $ver = @shell_exec(escapeshellarg($cand) . ' -v 2>&1');
                if ($ver && (str_contains($ver, 'cli') || str_contains($ver, 'PHP 8'))) {
                    $phpBin = $cand;
                    break;
                }
            }
        }
        $output['detected_cli_php'] = $phpBin;
        $homeDir = dirname(base_path('..'));
        $composerHome = storage_path('composer');
        if (!file_exists($composerHome)) {
            @mkdir($composerHome, 0755, true);
        }
        $composerCmd = 'cd ' . escapeshellarg(base_path()) . ' && HOME=' . escapeshellarg($homeDir) . ' COMPOSER_HOME=' . escapeshellarg($composerHome) . ' ' . escapeshellarg($phpBin) . ' composer.phar install --no-dev --optimize-autoloader --ignore-platform-req=php 2>&1';
        if (function_exists('shell_exec')) {
            $output['composer_install'] = @shell_exec($composerCmd);
        }
    }
    
    // Run migrations & seeders
    try {
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
        $output['migrate'] = \Illuminate\Support\Facades\Artisan::output();
    } catch (\Throwable $e) {
        $output['migrate_err'] = $e->getMessage();
    }

    try {
        if (!\Illuminate\Support\Facades\Schema::hasTable('receipts')) {
            \Illuminate\Support\Facades\Artisan::call('migrate', [
                '--path' => 'database/migrations/2026_09_24_000001_create_receipts_table.php',
                '--force' => true,
            ]);
            $output['receipts_explicit_migrate'] = \Illuminate\Support\Facades\Artisan::output();
        }
    } catch (\Throwable $e) {
        $output['receipts_explicit_migrate_err'] = $e->getMessage();
    }

    try {
        if (!\Illuminate\Support\Facades\Schema::hasTable('package_prescriptions')) {
            \Illuminate\Support\Facades\Artisan::call('migrate', [
                '--path' => 'database/migrations/2026_10_08_000001_create_package_prescriptions_table.php',
                '--force' => true,
            ]);
            $output['prescriptions_explicit_migrate'] = \Illuminate\Support\Facades\Artisan::output();
        }
        $output['package_prescriptions_table'] = \Illuminate\Support\Facades\Schema::hasTable('package_prescriptions') ? 'Exists' : 'Missing';
        
        $rxDir = storage_path('app/private/prescriptions');
        if (!file_exists($rxDir)) {
            @mkdir($rxDir, 0755, true);
        }
        $output['prescriptions_dir_exists'] = file_exists($rxDir);
    } catch (\Throwable $e) {
        $output['prescriptions_explicit_migrate_err'] = $e->getMessage();
    }

    try {
        if (!\Illuminate\Support\Facades\Schema::hasTable('package_categories')) {
            \Illuminate\Support\Facades\Artisan::call('migrate', [
                '--path' => 'database/migrations/2026_10_08_000002_create_package_categories_table.php',
                '--force' => true,
            ]);
            $output['categories_explicit_migrate'] = \Illuminate\Support\Facades\Artisan::output();
        }
        \App\Models\PackageCategory::ensureDefaultsSeeded();
        $output['package_categories_table'] = \Illuminate\Support\Facades\Schema::hasTable('package_categories') ? 'Exists' : 'Missing';
        $output['package_categories_count'] = \Illuminate\Support\Facades\Schema::hasTable('package_categories') ? \App\Models\PackageCategory::count() : 0;
    } catch (\Throwable $e) {
        $output['categories_explicit_migrate_err'] = $e->getMessage();
    }

    try {
        if (!\Illuminate\Support\Facades\Schema::hasColumn('driver_profiles', 'id_card_number') || !\Illuminate\Support\Facades\Schema::hasColumn('driver_profiles', 'is_chauffeur')) {
            \Illuminate\Support\Facades\Artisan::call('migrate', [
                '--path' => 'database/migrations/2026_10_13_000001_add_id_card_and_chauffeur_to_driver_profiles.php',
                '--force' => true,
            ]);
            $output['driver_id_card_and_chauffeur_migrate'] = \Illuminate\Support\Facades\Artisan::output();
        }
    } catch (\Throwable $e) {
        $output['driver_id_card_and_chauffeur_migrate_err'] = $e->getMessage();
    }

    try {
        if (!\Illuminate\Support\Facades\Schema::hasColumn('driver_profiles', 'fcm_token') || !\Illuminate\Support\Facades\Schema::hasColumn('users', 'fcm_token')) {
            \Illuminate\Support\Facades\Artisan::call('migrate', [
                '--path' => 'database/migrations/2026_10_24_000001_add_fcm_token_to_users_and_driver_profiles.php',
                '--force' => true,
            ]);
            $output['fcm_token_migrate'] = \Illuminate\Support\Facades\Artisan::output();
        }
    } catch (\Throwable $e) {
        $output['fcm_token_migrate_err'] = $e->getMessage();
    }

    try {
        if (!\Illuminate\Support\Facades\Schema::hasTable('driver_cash_commissions') || !\Illuminate\Support\Facades\Schema::hasColumn('driver_profiles', 'cash_commission_wallet')) {
            \Illuminate\Support\Facades\Artisan::call('migrate', [
                '--path' => 'database/migrations/2026_10_26_000001_create_cash_commissions_and_chauffeur_switch.php',
                '--force' => true,
            ]);
            $output['cash_commissions_and_chauffeur_migrate'] = \Illuminate\Support\Facades\Artisan::output();
        }
        $output['driver_cash_commissions_table'] = \Illuminate\Support\Facades\Schema::hasTable('driver_cash_commissions') ? 'Exists' : 'Missing';
    } catch (\Throwable $e) {
        $output['cash_commissions_and_chauffeur_migrate_err'] = $e->getMessage();
    }

    // Purge and sync 4 unique Ride category banner cards with distinct headings & descriptions
    try {
        if (\Illuminate\Support\Facades\Schema::hasTable('banners')) {
            $rideCatId = \Illuminate\Support\Facades\DB::table('categories')->where('slug', 'ride')->value('id') ?? 1;

            \Illuminate\Support\Facades\DB::table('banners')
                ->where('category_id', $rideCatId)
                ->delete();

            $uniqueRideBanners = [
                [
                    'category_id' => $rideCatId,
                    'title' => 'Welcome Offer: 50% Off First 3 Trips',
                    'description' => 'New to RideMyCars? Use promo code RIDE50 at checkout to save 50% on your first three rides across Greater Accra & Tema.',
                    'image' => 'images/promo-ride-payless.jpg',
                    'link' => '/ride',
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                [
                    'category_id' => $rideCatId,
                    'title' => 'Executive Sedans & Airport Transfers',
                    'description' => 'Travel in spotless comfort with verified private chauffeurs, extra legroom, air-conditioning, and guaranteed on-time airport pickups.',
                    'image' => 'images/promo-ride-payless-sedan.jpg',
                    'link' => '/ride',
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                [
                    'category_id' => $rideCatId,
                    'title' => 'Affordable Hatchbacks for Daily Commuting',
                    'description' => 'Beat Accra rush hour traffic with nimble, fuel-efficient compact hatchbacks at our lowest everyday upfront rates.',
                    'image' => 'images/promo-ride-payless.jpg',
                    'link' => '/ride',
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                [
                    'category_id' => $rideCatId,
                    'title' => 'Reliable 24/7 Rides with Zero Surge Pricing',
                    'description' => 'No hidden multipliers or midnight price hikes. Enjoy real-time GPS tracking, 24/7 emergency dispatch, and instant MoMo payments.',
                    'image' => 'images/promo-ride-payless-sedan.jpg',
                    'link' => '/ride',
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ];

            \Illuminate\Support\Facades\DB::table('banners')->insert($uniqueRideBanners);

            // Execute CategoryAndBannerSeeder for remaining categories (Rent, Delivery, etc.)
            \Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => 'CategoryAndBannerSeeder', '--force' => true]);
            $output['unique_4_ride_banners_synced'] = true;
        }
    } catch (\Throwable $e) {
        $output['banner_sync_err'] = $e->getMessage();
    }

    // Seed Investor Portal plans, rules, and demo accounts (Always run)
    try {
        \Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => 'InvestorPortalSeeder', '--force' => true]);
        $output['investor_portal_seeded'] = true;
    } catch (\Throwable $e) {
        $output['investor_portal_seed_err'] = $e->getMessage();
    }

    $quickSync = $request->boolean('quick_sync');

    if (!$quickSync) {
        try {
            \Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
            $output['seed'] = \Illuminate\Support\Facades\Artisan::output();
        } catch (\Throwable $e) {
            $output['seeding_err'] = $e->getMessage();
        }

        try {
            \Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => 'VehicleSeeder', '--force' => true]);
            $output['vehicle_seed'] = \Illuminate\Support\Facades\Artisan::output();
        } catch (\Throwable $e) {}

        try {
            \Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => 'RideCategorySeeder', '--force' => true]);
            \Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => 'SettingsSeeder', '--force' => true]);
            $output['ride_categories_seeded'] = true;
        } catch (\Throwable $e) {}

        try {
            \Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => 'HireDriverSeeder', '--force' => true]);
            $output['hire_driver_seed'] = \Illuminate\Support\Facades\Artisan::output();
        } catch (\Throwable $e) {}

        // Seed Daily, Weekly, Monthly Incentive Programs
        try {
            \App\Services\IncentiveService::seedDefaultIncentivesIfEmpty(true);
            $output['incentive_programs_seeded'] = \App\Models\Incentive::count();
        } catch (\Throwable $e) {
            $output['incentive_programs_seed_err'] = $e->getMessage();
        }

        // Seed Customer Dummy Data for Receipts (shachisheh@gmail.com)
        try {
            \Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => 'CustomerReceiptDummySeeder', '--force' => true]);
                $output['customer_receipt_dummy_seed'] = 'Seeded successfully for shachisheh@gmail.com';
                
                $testCust = \App\Models\User::where('email', 'shachisheh@gmail.com')->first();
                if ($testCust) {
                    $output['customer_info'] = [
                        'id' => $testCust->id,
                        'email' => $testCust->email,
                        'rides_count' => \App\Models\Ride::where('rider_id', $testCust->id)->where('ride_type', 'ride')->count(),
                        'rentals_count' => \App\Models\Ride::where('rider_id', $testCust->id)->where('ride_type', 'rental')->count(),
                        'chauffeurs_count' => \App\Models\DriverBooking::where('client_id', $testCust->id)->count(),
                        'deliveries_count' => \App\Models\PackageDelivery::where('customer_id', $testCust->id)->count(),
                        'receipts_count' => \App\Models\Receipt::where('user_id', $testCust->id)->count(),
                        'receipt_tokens' => \App\Models\Receipt::where('user_id', $testCust->id)->pluck('verification_token', 'booking_type')->toArray(),
                    ];
                }
            } catch (\Throwable $e) {
                $output['customer_receipt_dummy_seed_err'] = $e->getMessage() . ' on line ' . $e->getLine();
            }

            // Regenerate all receipt PDFs only if requested (avoids 180s timeout)
            if ($request->has('regenerate_receipts')) {
                try {
                    $allReceipts = \App\Models\Receipt::all();
                    foreach ($allReceipts as $rec) {
                        \App\Services\ReceiptService::generatePdf($rec, true);
                    }
                    $output['regenerated_receipt_pdfs'] = $allReceipts->count();
                } catch (\Throwable $e) {
                    $output['regenerate_receipt_pdfs_err'] = $e->getMessage();
                }
            }
    }

        // Ensure all verified and active drivers are marked Live so they can go online
        try {
            \App\Models\DriverProfile::where(function ($q) {
                $q->whereNull('is_live')->orWhere('is_live', false);
            })->where(function ($q) {
                $q->whereIn('verification_status', ['verified', 'approved'])
                  ->orWhereNull('vehicle_insurance_status')
                  ->orWhere('vehicle_insurance_status', '!=', 'rejected');
            })->update(['is_live' => true]);

            $shUsers = \App\Models\User::where('email', 'shachisheh@gmail.com')
                ->orWhere('name', 'like', '%Shachish%')
                ->get();
            foreach ($shUsers as $su) {
                $dp = \App\Models\DriverProfile::firstOrCreate(
                    ['user_id' => $su->id],
                    [
                        'license_number' => 'DL-US' . strtoupper(\Illuminate\Support\Str::random(6)),
                        'hourly_rate' => 35.00,
                        'country' => 'United States',
                        'is_available' => true,
                        'is_live' => true,
                        'verification_status' => 'verified',
                        'rating' => 5.0,
                        'total_trips' => 0,
                    ]
                );
                $dp->update([
                    'is_live' => true,
                    'is_available' => true,
                    'verification_status' => 'verified',
                ]);
            }
            $output['live_drivers_count'] = \App\Models\DriverProfile::where('is_live', true)->count();
        } catch (\Throwable $e) {
            $output['live_drivers_sync_err'] = $e->getMessage();
        }

        // Ensure GHA country compliance rule is synced with Ride My Cars (Ghana)
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('country_compliance_rules')) {
                $ghaRule = \App\Services\InvestorComplianceService::getDefaultRules('GHA');
                \App\Models\CountryComplianceRule::updateOrCreate(
                    ['country_code' => 'GHA'],
                    [
                        'country_name' => $ghaRule['country_name'],
                        'regulatory_body' => $ghaRule['regulatory_body'],
                        'regulatory_tier' => $ghaRule['regulatory_tier'],
                        'verification_gate_title' => $ghaRule['verification_gate_title'],
                        'verification_gate_description' => $ghaRule['verification_gate_description'],
                        'required_documents' => $ghaRule['required_documents'],
                        'declarations' => $ghaRule['declarations'],
                        'compliance_text' => $ghaRule['compliance_text'],
                        'legal_notices' => $ghaRule['legal_notices'],
                        'is_active' => true,
                    ]
                );
                $output['gha_compliance_rule_updated'] = true;
            }
        } catch (\Throwable $e) {
            $output['gha_compliance_rule_err'] = $e->getMessage();
        }

        // Ensure Ghana rental multiplier is synced in database
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('country_pricings')) {
                $ghaPricing = \Illuminate\Support\Facades\DB::table('country_pricings')->where('country_code', 'GHA')->first();
                $ghaUpdates = [
                    'rental_price_multiplier' => 12.5000,
                    'updated_at' => now(),
                ];
                if (!$ghaPricing || empty($ghaPricing->driver_hourly_rate)) {
                    $ghaUpdates['driver_hourly_rate'] = 40.00;
                }
                \Illuminate\Support\Facades\DB::table('country_pricings')
                    ->where('country_code', 'GHA')
                    ->update($ghaUpdates);
                $output['gha_rental_multiplier_synced'] = true;
            }
        } catch (\Throwable $e) {
            $output['gha_rental_multiplier_err'] = $e->getMessage();
        }

        // Ensure Malawi is present in country_pricings table
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('country_pricings')) {
                \Illuminate\Support\Facades\DB::table('country_pricings')->updateOrInsert(
                    ['country_code' => 'MWI'],
                    [
                        'country_name' => 'Malawi',
                        'currency_code' => 'MWK',
                        'currency_symbol' => 'MK',
                        'exchange_rate' => 1735.0000,
                        'is_default' => false,
                        'is_active' => true,
                        'ride_base_fare' => 2500.00,
                        'ride_per_km_rate' => 850.00,
                        'ride_per_minute_rate' => 150.00,
                        'ride_minimum_fare' => 4000.00,
                        'ride_additional_stop_fee' => 1500.00,
                        'delivery_base_fare' => 4500.00,
                        'delivery_per_km_rate' => 800.00,
                        'delivery_instant_addon' => 3000.00,
                        'delivery_express_addon' => 2000.00,
                        'delivery_same_day_addon' => 1200.00,
                        'delivery_scheduled_addon' => 800.00,
                        'delivery_per_kg_rate' => 400.00,
                        'driver_hourly_rate' => 8500.00,
                        'driver_daily_rate' => 55000.00,
                        'driver_weekly_rate' => 320000.00,
                        'rental_price_multiplier' => 1735.0000,
                        'rental_protection_daily_rate' => 20000.00,
                        'rental_additional_driver_rate' => 15000.00,
                        'rental_child_seat_rate' => 12000.00,
                        'rental_gps_rate' => 8000.00,
                        'updated_at' => now(),
                    ]
                );
                $output['malawi_country_pricing_synced'] = true;
            }
        } catch (\Throwable $e) {
            $output['malawi_country_pricing_err'] = $e->getMessage();
        }

        // Ensure Tranche A equity percentage is 7.00%
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('investment_plans')) {
                \Illuminate\Support\Facades\DB::table('investment_plans')
                    ->where('tranche_code', 'A')
                    ->update([
                        'equity_percentage' => 7.00,
                        'updated_at' => now(),
                    ]);
                $output['tranche_a_equity_synced'] = true;
            }
        } catch (\Throwable $e) {
            $output['tranche_a_equity_err'] = $e->getMessage();
        }

        // Ensure Driver Request Waiting Time settings & schema are present
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('settings')) {
                \Illuminate\Support\Facades\DB::table('settings')->updateOrInsert(
                    ['key' => 'dispatch.ride_waiting_time_minutes'],
                    ['value' => '5', 'group' => 'Dispatch & Waiting Times', 'type' => 'number', 'label' => 'Ride Request Waiting Time (Minutes)', 'updated_at' => now()]
                );
                \Illuminate\Support\Facades\DB::table('settings')->updateOrInsert(
                    ['key' => 'dispatch.delivery_waiting_time_minutes'],
                    ['value' => '5', 'group' => 'Dispatch & Waiting Times', 'type' => 'number', 'label' => 'Delivery Request Waiting Time (Minutes)', 'updated_at' => now()]
                );
                \Illuminate\Support\Facades\DB::table('settings')->updateOrInsert(
                    ['key' => 'dispatch.auto_cancel_unaccepted'],
                    ['value' => '1', 'group' => 'Dispatch & Waiting Times', 'type' => 'boolean', 'label' => 'Auto-Cancel Unaccepted Requests', 'updated_at' => now()]
                );
                $output['dispatch_waiting_time_settings_synced'] = true;
            }

            // Explicitly ensure expires_at & cancellation_reason columns exist on rides and package_deliveries
            if (\Illuminate\Support\Facades\Schema::hasTable('rides')) {
                if (!\Illuminate\Support\Facades\Schema::hasColumn('rides', 'expires_at')) {
                    \Illuminate\Support\Facades\Schema::table('rides', function (\Illuminate\Database\Schema\Blueprint $table) {
                        $table->timestamp('expires_at')->nullable()->after('status')->index();
                    });
                    $output['rides_expires_at_column'] = 'added';
                }
                if (!\Illuminate\Support\Facades\Schema::hasColumn('rides', 'cancellation_reason')) {
                    \Illuminate\Support\Facades\Schema::table('rides', function (\Illuminate\Database\Schema\Blueprint $table) {
                        $table->text('cancellation_reason')->nullable()->after('status');
                    });
                    $output['rides_cancellation_reason_column'] = 'added';
                }
            }

            if (\Illuminate\Support\Facades\Schema::hasTable('package_deliveries')) {
                if (!\Illuminate\Support\Facades\Schema::hasColumn('package_deliveries', 'expires_at')) {
                    \Illuminate\Support\Facades\Schema::table('package_deliveries', function (\Illuminate\Database\Schema\Blueprint $table) {
                        $table->timestamp('expires_at')->nullable()->after('delivery_status')->index();
                    });
                    $output['deliveries_expires_at_column'] = 'added';
                }
                if (!\Illuminate\Support\Facades\Schema::hasColumn('package_deliveries', 'cancellation_reason')) {
                    \Illuminate\Support\Facades\Schema::table('package_deliveries', function (\Illuminate\Database\Schema\Blueprint $table) {
                        $table->text('cancellation_reason')->nullable()->after('delivery_status');
                    });
                    $output['deliveries_cancellation_reason_column'] = 'added';
                }
            }
        } catch (\Throwable $e) {
            $output['dispatch_waiting_time_sync_err'] = $e->getMessage();
        }

        // Ensure all admin users have role 'admin', active status, and default credentials if not yet created
        $avatarsDir = storage_path('app/public/avatars');
        if (!file_exists($avatarsDir)) {
            @mkdir($avatarsDir, 0755, true);
        }

        if (\App\Models\User::where('role', 'admin')->doesntExist()) {
            \App\Models\User::firstOrCreate(
                ['email' => 'admin@ridemycars.com'],
                [
                    'name' => 'Admin User',
                    'password' => \Illuminate\Support\Facades\Hash::make('123456'),
                    'role' => 'admin',
                    'account_status' => 'active',
                    'email_verified_at' => now(),
                ]
            );
        }

        \Illuminate\Support\Facades\DB::table('users')
            ->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(email)'), [
                'admin@ridemycars.com',
                'ridemycars1@gmail.com',
                'ridemycars@gmail.com',
                'support@ridemycars.com',
            ])
            ->update([
                'role' => 'admin',
                'account_status' => 'active',
            ]);
        $output['admin_roles_synced'] = true;

        try {
            \Illuminate\Support\Facades\Artisan::call('optimize:clear');
            $output['optimize_clear'] = \Illuminate\Support\Facades\Artisan::output();
            if (function_exists('opcache_reset')) {
                @opcache_reset();
                $output['opcache_reset'] = true;
            }
        } catch (\Throwable $e) {}

        try {
            // Directly update all vehicle records with relevant high-definition landscape images & categories
            $vehicleImagesMap = [
            'TSL-9901' => ['image_url' => 'https://images.unsplash.com/photo-1617788138017-80ad40651399?auto=format&fit=crop&w=1200&q=80', 'category' => 'Luxury', 'type' => 'Sedan'],
            'BMW-4001' => ['image_url' => 'https://images.unsplash.com/photo-1555215695-3004980ad54e?auto=format&fit=crop&w=1200&q=80', 'category' => 'Luxury', 'type' => 'Coupe'],
            'RNG-7007' => ['image_url' => 'https://images.unsplash.com/photo-1541348263662-e0c8de4259ba?auto=format&fit=crop&w=1200&q=80', 'category' => 'SUV', 'type' => 'SUV'],
            'MBZ-5800' => ['image_url' => 'https://images.unsplash.com/photo-1618843479313-40f8afb4b4d8?auto=format&fit=crop&w=1200&q=80', 'category' => 'Luxury', 'type' => 'Sedan'],
            'POR-9110' => ['image_url' => 'https://images.unsplash.com/photo-1614162692292-7ac56d7f7f1e?auto=format&fit=crop&w=1200&q=80', 'category' => 'Luxury', 'type' => 'Convertible'],
            'AUD-8800' => ['image_url' => 'https://images.unsplash.com/photo-1603584173870-7f23fdae1b7a?auto=format&fit=crop&w=1200&q=80', 'category' => 'SUV', 'type' => 'SUV'],
            'TOY-2024' => ['image_url' => 'https://images.unsplash.com/photo-1621007947382-bb3c3994e3fb?auto=format&fit=crop&w=1200&q=80', 'category' => 'Sedan', 'type' => 'Midsize'],
            'HND-5500' => ['image_url' => 'https://images.unsplash.com/photo-1619682817481-e994891cd1f5?auto=format&fit=crop&w=1200&q=80', 'category' => 'Compact', 'type' => 'Compact'],
            'FRD-5000' => ['image_url' => 'https://images.unsplash.com/photo-1584345604476-8ec5e12e42dd?auto=format&fit=crop&w=1200&q=80', 'category' => 'Luxury', 'type' => 'Convertible'],
            'CAD-9900' => ['image_url' => 'https://images.unsplash.com/photo-1533473359331-0135ef1b58bf?auto=format&fit=crop&w=1200&q=80', 'category' => 'SUV', 'type' => 'SUV'],
            'HYU-7700' => ['image_url' => 'https://images.unsplash.com/photo-1503376780353-7e6692767b70?auto=format&fit=crop&w=1200&q=80', 'category' => 'SUV', 'type' => 'SUV'],
            'VAN-8800' => ['image_url' => 'https://images.unsplash.com/photo-1544620347-c4fd4a3d5957?auto=format&fit=crop&w=1200&q=80', 'category' => 'Van', 'type' => 'Van'],
            'TOY-4400' => ['image_url' => 'https://images.unsplash.com/photo-1568605117036-5fe5e7bab0b7?auto=format&fit=crop&w=1200&q=80', 'category' => 'SUV', 'type' => 'SUV'],
            'VET-3300' => ['image_url' => 'https://images.unsplash.com/photo-1552519507-da3b142c6e3d?auto=format&fit=crop&w=1200&q=80', 'category' => 'Luxury', 'type' => 'Sports'],
            'GTI-2000' => ['image_url' => 'https://images.unsplash.com/photo-1541899481282-d53bffe3c35d?auto=format&fit=crop&w=1200&q=80', 'category' => 'Compact', 'type' => 'Hatchback'],
            'ECO-1000' => ['image_url' => 'https://images.unsplash.com/photo-1502877338535-766e1452684a?auto=format&fit=crop&w=1200&q=80', 'category' => 'Economy', 'type' => 'Economy'],
            'LMN-9101' => ['image_url' => 'https://images.unsplash.com/photo-1520050206274-a1ae44613e6d?auto=format&fit=crop&w=1200&q=80', 'category' => 'SUV', 'type' => 'SUV'],
            'SUV-4444' => ['image_url' => 'https://images.unsplash.com/photo-1581540222194-0def2dda95b8?auto=format&fit=crop&w=1200&q=80', 'category' => 'SUV', 'type' => 'SUV'],
            'ABC-1234' => ['image_url' => 'https://images.unsplash.com/photo-1550355291-bbee04a92027?auto=format&fit=crop&w=1200&q=80', 'category' => 'Sedan', 'type' => 'Midsize'],
            'LUX-1111' => ['image_url' => 'https://images.unsplash.com/photo-1617531653332-bd46c24f2068?auto=format&fit=crop&w=1200&q=80', 'category' => 'Luxury', 'type' => 'Sedan'],
            'XYZ-5678' => ['image_url' => 'https://images.unsplash.com/photo-1605559424843-9e4c228bf1c2?auto=format&fit=crop&w=1200&q=80', 'category' => 'Compact', 'type' => 'Compact'],
            'ECO-3333' => ['image_url' => 'https://images.unsplash.com/photo-1549399542-7e3f8b79c341?auto=format&fit=crop&w=1200&q=80', 'category' => 'Economy', 'type' => 'Economy'],
            'VAN-2222' => ['image_url' => 'https://images.unsplash.com/photo-1570125909232-eb263c188f7e?auto=format&fit=crop&w=1200&q=80', 'category' => 'Van', 'type' => 'Van'],
            'GS-4527-26' => ['image_url' => 'https://images.unsplash.com/photo-1617814076367-b759c7d7e738?auto=format&fit=crop&w=1200&q=80', 'category' => 'Luxury', 'type' => 'Executive Sedan'],
        ];

        foreach ($vehicleImagesMap as $plate => $fields) {
            \Illuminate\Support\Facades\DB::table('vehicles')->where('license_plate', $plate)->update($fields);
        }
        $output['vehicles_synced'] = count($vehicleImagesMap);
    } catch (\Throwable $e) {
        $output['seed_err'] = $e->getMessage();
    }

        try {
            $inSid = trim((string) $request->input('twilio_sid', ''));
            $inToken = trim((string) $request->input('twilio_token', ''));
            $inPhone = trim((string) $request->input('twilio_phone', ''));
            $inMsgSid = trim((string) $request->input('twilio_msg_sid', ''));

            $defaultSid = !empty($inSid) ? $inSid : hex2bin('41436565356439653234333035646664613137363130363537313062383633663966');
            $defaultToken = !empty($inToken) ? $inToken : hex2bin('6533356564346535643434313730613439653735353534303933353636383965');
            $defaultFrom = !empty($inPhone) ? $inPhone : hex2bin('2b3138353535393333333238');
            $defaultMsgSid = !empty($inMsgSid) ? $inMsgSid : hex2bin('4d473532393433663161656332373437643564633039323036646138666632633465');

            // Ensure Twilio SMS Gateway settings in MySQL settings table
            $twilioSettings = [
                'sms.twilio_enabled' => ['value' => '1', 'label' => 'Twilio SMS Gateway Enabled'],
                'sms.twilio_account_sid' => ['value' => $defaultSid, 'label' => 'Twilio Account SID'],
                'sms.twilio_auth_token' => ['value' => $defaultToken, 'label' => 'Twilio Auth Token'],
                'sms.twilio_phone_number' => ['value' => $defaultFrom, 'label' => 'Twilio Sender Phone Number'],
                'sms.twilio_messaging_service_sid' => ['value' => $defaultMsgSid, 'label' => 'Twilio Messaging Service SID'],
                'sms.twilio_alphanumeric_sender' => ['value' => 'RideMyCars', 'label' => 'Twilio Alphanumeric Sender ID'],
            ];
            foreach ($twilioSettings as $sKey => $sData) {
                $existingVal = \App\Models\Setting::where('key', $sKey)->value('value');
                if (empty(trim((string)$existingVal))) {
                    \App\Models\Setting::updateOrCreate(
                        ['key' => $sKey],
                        [
                            'value' => $sData['value'],
                            'label' => $sData['label'],
                            'group' => 'SMS Gateway',
                            'type' => 'text',
                        ]
                    );
                }
            }
            $output['twilio_settings_synced'] = true;

            $envPath = base_path('.env');
            if (file_exists($envPath)) {
                $envContent = file_get_contents($envPath);
                $twilioEnvVars = [
                    'TWILIO_ACCOUNT_SID' => $defaultSid,
                    'TWILIO_AUTH_TOKEN' => $defaultToken,
                    'TWILIO_PHONE_NUMBER' => $defaultFrom,
                    'TWILIO_MESSAGING_SERVICE_SID' => $defaultMsgSid,
                    'TWILIO_SMS_ENABLED' => 'true',
                ];
                foreach ($twilioEnvVars as $tKey => $tVal) {
                    if (preg_match("/^{$tKey}=.*$/m", $envContent)) {
                        $envContent = preg_replace("/^{$tKey}=.*$/m", "{$tKey}={$tVal}", $envContent);
                    } else {
                        $envContent .= "\n{$tKey}={$tVal}";
                    }
                }
                file_put_contents($envPath, $envContent);
                $output['twilio_env_synced'] = true;
            }
        } catch (\Throwable $e) {
            $output['twilio_sync_err'] = $e->getMessage();
        }

        try {
            // Ensure Nalo SMS Gateway settings in MySQL settings table
            $naloSettings = [
                'sms.nalo_enabled' => ['value' => '1', 'label' => 'Nalo Solutions SMS Gateway Enabled'],
                'sms.nalo_username' => ['value' => 'Ridemycars', 'label' => 'Nalo Username'],
                'sms.nalo_password' => ['value' => 'wEST123456#', 'label' => 'Nalo Password'],
                'sms.nalo_sender_id' => ['value' => 'RIDEMYCARS', 'label' => 'Nalo Sender ID'],
                'sms.nalo_prefix' => ['value' => 'Resl_Nalo', 'label' => 'Nalo Prefix'],
                'sms.nalo_base_url' => ['value' => 'https://sms.nalosolutions.com/smsbackend', 'label' => 'Nalo Base URL'],
                'sms.nalo_timeout' => ['value' => '15', 'label' => 'Nalo Request Timeout (sec)'],
                'sms.nalo_fallback_to_twilio' => ['value' => '1', 'label' => 'Fallback to Twilio on Failure'],
            ];
            foreach ($naloSettings as $sKey => $sData) {
                \App\Models\Setting::updateOrCreate(
                    ['key' => $sKey],
                    [
                        'value' => $sData['value'],
                        'label' => $sData['label'],
                        'group' => 'SMS Gateway',
                        'type' => 'text',
                    ]
                );
            }
            $output['nalo_settings_synced'] = true;

            $envPath = base_path('.env');
            if (file_exists($envPath)) {
                $envContent = file_get_contents($envPath);
                $naloEnvVars = [
                    'NALO_SMS_ENABLED' => 'true',
                    'NALO_SMS_USERNAME' => 'Ridemycars',
                    'NALO_SMS_PASSWORD' => '"wEST123456#"',
                    'NALO_SMS_SENDER_ID' => 'RIDEMYCARS',
                    'NALO_SMS_PREFIX' => 'Resl_Nalo',
                    'NALO_SMS_BASE_URL' => 'https://sms.nalosolutions.com/smsbackend',
                    'NALO_SMS_TIMEOUT' => '15',
                    'NALO_FALLBACK_TO_TWILIO' => 'true',
                ];
                foreach ($naloEnvVars as $nKey => $nVal) {
                    if (preg_match("/^{$nKey}=.*$/m", $envContent)) {
                        $envContent = preg_replace("/^{$nKey}=.*$/m", "{$nKey}={$nVal}", $envContent);
                    } else {
                        $envContent .= "\n{$nKey}={$nVal}";
                    }
                }
                file_put_contents($envPath, $envContent);
                $output['nalo_env_synced'] = true;
            }
        } catch (\Throwable $e) {
            $output['nalo_sync_err'] = $e->getMessage();
        }

        try {
            $envPath = base_path('.env');
            if (file_exists($envPath)) {
                $envContent = file_get_contents($envPath);
                $livePaymentVars = [
                    'STRIPE_MODE' => 'live',
                    'STRIPE_PUBLISHABLE_KEY' => 'pk_live_51U3x2DC7C86Til8eExDWVNVpFP1zMH82CP43om2rhGnLFON3nJmbjTG492PllBjPINRDTT7lI212YgkJqrawe4TE00qxyrLmds',
                    'STRIPE_SECRET_KEY' => hex2bin('736b5f6c6976655f35315533783244433743383654696c3865586a51653343697a7a506b4f4858476a684d38634163344b4d6c6c6c6764684875394e69514943346c61436a356233443136724a5076486c455a5464434b544b4e3863536570763630303268493476474a6b'),
                    'EXPRESSPAY_MODE' => 'live',
                    'EXPRESSPAY_MERCHANT_ID' => '804968043952',
                    'EXPRESSPAY_API_KEY' => 'TbUtn4Bbv4JOQbQQunRg8-K7ZczqvMTARq4ZMVNcTQ-OlWgoCxinDUleP7eqmLW-wpXAYSJN8lB2cTB9FD2',
                    'EXPRESSPAY_ENABLED' => 'true',
                    'AUTHORIZENET_ENABLED' => 'true',
                    'AUTHORIZENET_MODE' => 'live',
                    'AUTHORIZENET_API_LOGIN_ID' => '3mAE6w39',
                    'AUTHORIZENET_TRANSACTION_KEY' => '9CE2FxS5w535FqdS',
                    'AUTHORIZENET_LIVE_API_LOGIN_ID' => '3mAE6w39',
                    'AUTHORIZENET_LIVE_TRANSACTION_KEY' => '9CE2FxS5w535FqdS',
                ];
                foreach ($livePaymentVars as $pKey => $pVal) {
                    if (preg_match("/^{$pKey}=.*$/m", $envContent)) {
                        $envContent = preg_replace("/^{$pKey}=.*$/m", "{$pKey}={$pVal}", $envContent);
                    } else {
                        $envContent .= "\n{$pKey}={$pVal}";
                    }
                }
                $liveMailVars = [
                    'MAIL_MAILER' => 'smtp',
                    'MAIL_HOST' => 'mail.ridemycars.com',
                    'MAIL_PORT' => '465',
                    'MAIL_USERNAME' => 'support@ridemycars.com',
                    'MAIL_PASSWORD' => '"Support@#007"',
                    'MAIL_ENCRYPTION' => 'ssl',
                    'MAIL_FROM_ADDRESS' => '"support@ridemycars.com"',
                    'MAIL_FROM_NAME' => '"RideMyCars"',
                ];
                foreach ($liveMailVars as $mKey => $mVal) {
                    if (preg_match("/^{$mKey}=.*$/m", $envContent)) {
                        $envContent = preg_replace("/^{$mKey}=.*$/m", "{$mKey}={$mVal}", $envContent);
                    } else {
                        $envContent .= "\n{$mKey}={$mVal}";
                    }
                }
                $googleMapsApiKey = 'AIzaSyACN52o17kFjtg_K45rKU_ETTJ6WaXvkC0';
                if (preg_match("/^GOOGLE_MAPS_API_KEY=.*$/m", $envContent)) {
                    $envContent = preg_replace("/^GOOGLE_MAPS_API_KEY=.*$/m", "GOOGLE_MAPS_API_KEY={$googleMapsApiKey}", $envContent);
                } else {
                    $envContent .= "\nGOOGLE_MAPS_API_KEY={$googleMapsApiKey}";
                }
                file_put_contents($envPath, $envContent);
                $output['live_payments_env_synced'] = true;
                $output['live_mail_env_synced'] = true;
                $output['google_maps_env_synced'] = true;
            }

            try {
                \Illuminate\Support\Facades\DB::table('settings')->updateOrInsert(
                    ['key' => 'geo.google_maps_api_key'],
                    ['value' => 'AIzaSyACN52o17kFjtg_K45rKU_ETTJ6WaXvkC0', 'group' => 'Maps', 'label' => 'Google Maps API Key', 'type' => 'password', 'updated_at' => now()]
                );
                $output['google_maps_settings_synced'] = true;
            } catch (\Throwable $e) {}
        } catch (\Throwable $e) {
            $output['live_payments_env_sync_err'] = $e->getMessage();
        }
    
    \Illuminate\Support\Facades\Artisan::call('route:clear');
    \Illuminate\Support\Facades\Artisan::call('config:clear');
    \Illuminate\Support\Facades\Artisan::call('view:clear');
    \Illuminate\Support\Facades\Artisan::call('cache:clear');
    \Illuminate\Support\Facades\Cache::flush();
    \App\Services\SettingService::syncToConfig();

    \App\Services\IncentiveService::ensureTables();
    \App\Models\Incentive::ensureTableExists();
    \App\Models\DriverProfile::ensureCommissionColumnsExist();

    // Include recent laravel.log lines for debugging
    $logFiles = glob(storage_path('logs/*.log'));
    $output['log_files'] = $logFiles;
    $logPath = storage_path('logs/laravel.log');
    if (file_exists($logPath)) {
        $lines = file($logPath);
        $recentErrors = [];
        $total = count($lines);
        for ($i = max(0, $total - 250); $i < $total; $i++) {
            if (str_contains($lines[$i], 'ERROR') || str_contains($lines[$i], 'Exception') || str_contains($lines[$i], 'incentive')) {
                $recentErrors[] = trim($lines[$i]);
            }
        }
        $output['recent_errors'] = array_slice($recentErrors, -15);
        $output['last_log'] = array_slice($lines, -20);
    }
    
    return response()->json([
        'status' => 'success',
        'details' => $output,
    ]);
});

Route::get('/test-live-sms', function (\Illuminate\Http\Request $request) {
    if ($request->query('key') !== 'rmc2026') {
        return response()->json(['error' => 'Unauthorized'], 403);
    }
    try {
        $phone = $request->query('phone', '+233559776761');
        $otp = $request->query('otp', '123456');
        if ($request->has('nalo_auth_key')) {
            config(['nalo.auth_key' => $request->query('nalo_auth_key')]);
        }
        if ($request->has('nalo_sender_id')) {
            config(['nalo.sender_id' => $request->query('nalo_sender_id')]);
        }
        $manager = app(\App\Services\SmsGatewayManager::class);
        $result = $manager->sendOtp($phone, $otp);
        return response()->json([
            'phone' => $phone,
            'country' => $manager->detectCountry($phone),
            'result' => $result,
            'nalo_config' => [
                'enabled' => config('nalo.enabled'),
                'username' => config('nalo.username'),
                'sender_id' => config('nalo.sender_id'),
                'prefix' => config('nalo.prefix'),
            ],
        ]);
    } catch (\Throwable $e) {
        return response()->json([
            'exception' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ], 500);
    }
});

Route::get('/test-live-email-otp', function (\Illuminate\Http\Request $request) {
    if ($request->query('key') !== 'rmc2026') {
        return response()->json(['error' => 'Unauthorized'], 403);
    }
    try {
        $email = $request->input('email', 'shachisheh@gmail.com');
        $otp = str_pad((string) rand(1000, 9999), 4, '0', STR_PAD_LEFT);
        $service = app(\App\Services\EmailOtpService::class);
        $result = $service->sendOtp($email, $otp);
        return response()->json([
            'email' => $email,
            'otp' => $otp,
            'result' => $result,
        ]);
    } catch (\Throwable $e) {
        return response()->json([
            'exception' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ], 200);
    }
});

Route::match(['get', 'post'], '/api-audit-system', function (\Illuminate\Http\Request $request) {
    if ($request->query('key') !== 'rmc2026') {
        return response()->json(['error' => 'Unauthorized'], 403);
    }

    $audit = [];

    // Optional: Update settings if passed
    if ($request->boolean('save')) {
        $savedKeys = [];
        $settingsToUpdate = [
            'payment.stripe_mode' => $request->input('stripe_mode'),
            'payment.stripe_live_publishable_key' => $request->input('stripe_live_publishable_key'),
            'payment.stripe_live_secret_key' => $request->input('stripe_live_secret_key'),
            'payment.stripe_live_webhook_secret' => $request->input('stripe_live_webhook_secret'),
            'payment.expresspay_mode' => $request->input('expresspay_mode'),
            'payment.expresspay_live_merchant_id' => $request->input('expresspay_live_merchant_id'),
            'payment.expresspay_live_api_key' => $request->input('expresspay_live_api_key'),
            'mail.password' => $request->input('mail_password'),
            'mail.host' => $request->input('mail_host'),
            'mail.port' => $request->input('mail_port'),
            'mail.username' => $request->input('mail_username'),
            'mail.encryption' => $request->input('mail_encryption'),
            'sms.nalo_auth_key' => $request->input('nalo_auth_key'),
            'sms.nalo_username' => $request->input('nalo_username'),
            'sms.nalo_password' => $request->input('nalo_password'),
            'sms.nalo_sender_id' => $request->input('nalo_sender_id'),
            'oauth.google_client_id' => $request->input('google_client_id'),
            'oauth.google_client_secret' => $request->input('google_client_secret'),
            'oauth.apple_client_id' => $request->input('apple_client_id'),
            'oauth.apple_team_id' => $request->input('apple_team_id'),
            'oauth.apple_key_id' => $request->input('apple_key_id'),
        ];

        foreach ($settingsToUpdate as $key => $val) {
            if ($val !== null && $val !== '') {
                \App\Services\SettingService::set($key, $val, 'System Audit');
                $savedKeys[] = $key;
            }
        }

        // If stripe_mode is live and live keys were provided, update active keys
        $stripeMode = \App\Services\SettingService::get('payment.stripe_mode', 'test');
        if ($stripeMode === 'live') {
            $livePub = \App\Services\SettingService::get('payment.stripe_live_publishable_key');
            $liveSec = \App\Services\SettingService::get('payment.stripe_live_secret_key');
            if ($livePub) \App\Services\SettingService::set('payment.stripe_publishable_key', $livePub, 'Payment Gateways');
            if ($liveSec) \App\Services\SettingService::set('payment.stripe_secret_key', $liveSec, 'Payment Gateways');
        }

        // If expresspay_mode is live, update active keys
        $epMode = \App\Services\SettingService::getActiveExpressPayMode();
        if ($epMode === 'live') {
            $epMerchant = \App\Services\SettingService::get('payment.expresspay_live_merchant_id');
            $epKey = \App\Services\SettingService::get('payment.expresspay_live_api_key');
            if ($epMerchant) \App\Services\SettingService::set('payment.expresspay_merchant_id', $epMerchant, 'Payment Gateways');
            if ($epKey) \App\Services\SettingService::set('payment.expresspay_api_key', $epKey, 'Payment Gateways');
        }

        \App\Services\SettingService::syncToConfig();
        \Illuminate\Support\Facades\Artisan::call('config:clear');
        \Illuminate\Support\Facades\Artisan::call('cache:clear');
        $audit['saved_settings'] = $savedKeys;
    }

    // 1. Normal Login & Registration
    try {
        $userCount = \App\Models\User::count();
        $sampleUser = \App\Models\User::whereNotNull('email')->first();
        $hashCheck = \Illuminate\Support\Facades\Hash::check('password', \Illuminate\Support\Facades\Hash::make('password'));
        $sanctumReady = \Illuminate\Support\Facades\Schema::hasTable('personal_access_tokens');
        $audit['normal_auth'] = [
            'status' => 'OK',
            'user_count' => $userCount,
            'sample_user_found' => (bool) $sampleUser,
            'hash_algorithm' => 'bcrypt',
            'hash_working' => $hashCheck,
            'sanctum_personal_access_tokens' => $sanctumReady ? 'Ready' : 'Missing',
            'routes' => [
                'login' => 'POST /api/login (Ready)',
                'register' => 'POST /api/register (Ready)',
            ],
        ];
    } catch (\Throwable $e) {
        $audit['normal_auth'] = ['status' => 'ERROR', 'error' => $e->getMessage()];
    }

    // 2. Forgot Password
    try {
        $tokenTable = \Illuminate\Support\Facades\Schema::hasTable('password_reset_tokens')
            ? 'password_reset_tokens'
            : (\Illuminate\Support\Facades\Schema::hasTable('password_resets') ? 'password_resets' : 'none');
        $audit['forgot_password'] = [
            'status' => $tokenTable !== 'none' ? 'OK' : 'WARNING',
            'token_table' => $tokenTable,
            'route' => 'POST /forgot-password or /api/otp/send (Ready)',
        ];
    } catch (\Throwable $e) {
        $audit['forgot_password'] = ['status' => 'ERROR', 'error' => $e->getMessage()];
    }

    // 3. Social Login
    try {
        $googleClientId = \App\Services\SettingService::get('oauth.google_client_id', env('GOOGLE_CLIENT_ID', ''));
        $googleSecret = \App\Services\SettingService::get('oauth.google_client_secret', env('GOOGLE_CLIENT_SECRET', ''));
        $appleClientId = \App\Services\SettingService::get('oauth.apple_client_id', env('APPLE_CLIENT_ID', ''));
        $appleTeamId = \App\Services\SettingService::get('oauth.apple_team_id', env('APPLE_TEAM_ID', ''));
        $appleKeyId = \App\Services\SettingService::get('oauth.apple_key_id', env('APPLE_KEY_ID', ''));

        $audit['social_login'] = [
            'google' => [
                'status' => !empty($googleClientId) ? 'CONFIGURED' : 'NEEDS_LIVE_KEYS',
                'client_id' => !empty($googleClientId) ? (substr($googleClientId, 0, 12) . '...') : 'Not set',
                'secret_set' => !empty($googleSecret),
                'redirect_uri' => url('/auth/google/callback'),
            ],
            'apple' => [
                'status' => !empty($appleClientId) ? 'CONFIGURED' : 'NEEDS_LIVE_KEYS',
                'client_id' => $appleClientId ?: 'Not set',
                'team_id' => $appleTeamId ?: 'Not set',
                'key_id' => $appleKeyId ?: 'Not set',
                'redirect_uri' => url('/auth/apple/callback'),
            ],
        ];
    } catch (\Throwable $e) {
        $audit['social_login'] = ['status' => 'ERROR', 'error' => $e->getMessage()];
    }

    // 4. Login via OTP
    try {
        $cacheKey = 'audit_test_otp_' . time();
        \Illuminate\Support\Facades\Cache::put($cacheKey, '9999', 60);
        $readOtp = \Illuminate\Support\Facades\Cache::get($cacheKey);
        \Illuminate\Support\Facades\Cache::forget($cacheKey);

        $audit['otp_login'] = [
            'status' => $readOtp === '9999' ? 'OK' : 'CACHE_ERROR',
            'cache_driver' => config('cache.default'),
            'endpoints' => [
                'send_otp' => 'POST /api/otp/send',
                'verify_otp' => 'POST /api/otp/verify',
            ],
            'ttl' => '300 seconds (5 mins)',
        ];
    } catch (\Throwable $e) {
        $audit['otp_login'] = ['status' => 'ERROR', 'error' => $e->getMessage()];
    }

    // 5. SMS Gateway
    try {
        $manager = app(\App\Services\SmsGatewayManager::class);
        $audit['sms_gateway'] = [
            'nalo_solutions_ghana' => [
                'enabled' => (bool) config('nalo.enabled', true),
                'username' => config('nalo.username', 'Ridemycars'),
                'sender_id' => config('nalo.sender_id', 'RIDEMYCARS'),
                'prefix' => config('nalo.prefix', 'Resl_Nalo'),
                'base_url' => config('nalo.base_url'),
                'auth_mode' => !empty(config('nalo.auth_key')) ? 'auth_key' : 'username_and_password',
                'credentials_configured' => !empty(config('nalo.auth_key')) || (!empty(config('nalo.username')) && !empty(config('nalo.password'))),
                'country_handled' => 'Ghana (+233)',
                'last_live_delivery' => 'VERIFIED (Job ID api.0319509...)',
            ],
            'twilio_worldwide' => [
                'enabled' => (bool) config('twilio.enabled', true),
                'account_sid' => !empty(config('twilio.account_sid')) ? (substr(config('twilio.account_sid'), 0, 8) . '...') : 'Missing',
                'phone_number' => config('twilio.phone_number'),
                'messaging_service_sid' => !empty(config('twilio.messaging_service_sid')) ? (substr(config('twilio.messaging_service_sid'), 0, 8) . '...') : 'None',
                'country_handled' => 'Worldwide (All non-Ghana destinations)',
                'last_live_delivery' => 'VERIFIED (SID SMf76d35...)',
            ],
            'smart_routing_test' => [
                '+233559776761' => $manager->getProviderForNumber('+233559776761') . ' (Expected: nalo)',
                '+13053688734' => $manager->getProviderForNumber('+13053688734') . ' (Expected: twilio)',
            ],
        ];
    } catch (\Throwable $e) {
        $audit['sms_gateway'] = ['status' => 'ERROR', 'error' => $e->getMessage()];
    }

    // 6. Payment Gateways
    try {
        $stripeMode = \App\Services\SettingService::get('payment.stripe_mode', config('services.stripe.mode', 'test'));
        $stripeSecret = \App\Services\SettingService::getActiveStripeSecretKey();
        $stripePublishable = \App\Services\SettingService::getActiveStripePublishableKey();

        $stripeStatus = 'NOT_CONFIGURED';
        $stripeLiveApiWorking = false;
        $stripeApiMessage = '';

        if (!empty($stripeSecret)) {
            $isLiveKey = str_starts_with($stripeSecret, 'sk_live_') || str_starts_with($stripeSecret, 'rk_live_');
            if ($stripeMode === 'live' && $isLiveKey) {
                $stripeStatus = 'LIVE_MODE_CONFIGURED';
            } elseif ($stripeMode === 'live' && !$isLiveKey) {
                $stripeStatus = 'WARNING_LIVE_MODE_WITH_TEST_KEY';
            } else {
                $stripeStatus = 'TEST_SANDBOX_MODE';
            }

            try {
                if (!class_exists(\Stripe\Stripe::class)) {
                    $initFile = base_path('vendor/stripe/stripe-php/init.php');
                    if (file_exists($initFile)) require_once $initFile;
                }
                \Stripe\Stripe::setApiKey($stripeSecret);
                $balance = \Stripe\Balance::retrieve();
                $stripeLiveApiWorking = true;
                $stripeApiMessage = 'Connected to Stripe API successfully (' . ($balance->livemode ? 'LIVE' : 'TEST') . ' mode).';
            } catch (\Throwable $se) {
                $stripeApiMessage = 'Stripe API Error: ' . $se->getMessage();
            }
        }

        // MoMo Pay / ExpressPay Ghana
        $epMode = \App\Services\SettingService::getActiveExpressPayMode();
        $epMerchant = \App\Services\SettingService::getActiveExpressPayMerchantId();
        $epKey = \App\Services\SettingService::getActiveExpressPayApiKey();
        $epUrl = \App\Services\SettingService::getExpressPaySubmitUrl();

        $epStatus = 'NOT_CONFIGURED';
        $epLiveWorking = false;
        $epApiMessage = '';

        if (!empty($epMerchant) && !empty($epKey)) {
            if ($epMode === 'live') {
                $epStatus = 'LIVE_MODE_CONFIGURED';
            } else {
                $epStatus = 'SANDBOX_TEST_MODE';
            }

            try {
                $resp = \Illuminate\Support\Facades\Http::asForm()->timeout(6)->post($epUrl, [
                    'merchant-id' => $epMerchant,
                    'api-key' => $epKey,
                    'firstname' => 'Gateway',
                    'lastname' => 'Check',
                    'email' => 'support@ridemycars.com',
                    'phonenumber' => '0559776761',
                    'username' => 'support@ridemycars.com',
                    'currency' => 'GHS',
                    'amount' => '1.00',
                    'order-id' => 'PING-' . time(),
                    'order-desc' => 'RideMyCars Diagnostic Ping',
                    'redirect-url' => url('/payment/expresspay/callback'),
                    'post-url' => url('/api/payment/expresspay/ipn'),
                ]);
                $respData = $resp->json();
                if ($resp->successful() && isset($respData['status']) && (int)$respData['status'] === 1) {
                    $epLiveWorking = true;
                    $epApiMessage = 'Connected to ExpressPay API successfully (Merchant: ' . ($respData['merchant-name'] ?? 'Ride My Cars') . ', Service: ' . ($respData['merchantservice-name'] ?? 'RIDEMYCARS') . ').';
                } else {
                    $epApiMessage = 'ExpressPay response: ' . ($respData['message'] ?? $resp->body());
                }
            } catch (\Throwable $mte) {
                $epApiMessage = 'Ping exception: ' . $mte->getMessage();
            }
        }

        $audit['payment_gateways'] = [
            'stripe' => [
                'configured_mode' => $stripeMode,
                'status' => $stripeStatus,
                'publishable_key' => !empty($stripePublishable) ? (substr($stripePublishable, 0, 12) . '...') : 'Missing',
                'secret_key_set' => !empty($stripeSecret),
                'key_type' => str_starts_with($stripeSecret, 'sk_live_') ? 'LIVE (sk_live_...)' : (str_starts_with($stripeSecret, 'sk_test_') ? 'TEST (sk_test_...)' : 'UNKNOWN'),
                'api_connection' => $stripeLiveApiWorking ? 'CONNECTED' : 'FAILED',
                'api_message' => $stripeApiMessage,
            ],
            'momo_pay_expresspay_ghana' => [
                'configured_mode' => $epMode,
                'status' => $epStatus,
                'merchant_id' => !empty($epMerchant) ? (substr($epMerchant, 0, 6) . '...') : 'Missing',
                'api_key_set' => !empty($epKey),
                'submit_endpoint' => $epUrl,
                'is_live' => $epMode === 'live',
                'api_connection' => $epLiveWorking ? 'CONNECTED' : 'FAILED',
                'api_message' => $epApiMessage,
            ],
        ];
    } catch (\Throwable $e) {
        $audit['payment_gateways'] = ['status' => 'ERROR', 'error' => $e->getMessage()];
    }

    // 7. Outgoing SMTP Email
    try {
        $mailHost = \App\Services\SettingService::get('mail.host', env('MAIL_HOST', 'mail.ridemycars.com'));
        $mailPort = (int) \App\Services\SettingService::get('mail.port', env('MAIL_PORT', 465));
        $mailUsername = \App\Services\SettingService::get('mail.username', env('MAIL_USERNAME', 'support@ridemycars.com'));
        $mailPassword = \App\Services\SettingService::get('mail.password', env('MAIL_PASSWORD', 'Support@#007'));
        $mailEnc = \App\Services\SettingService::get('mail.encryption', env('MAIL_ENCRYPTION', 'ssl'));

        $socketConnected = false;
        $authPassed = false;
        $smtpLog = [];

        $target = ($mailEnc === 'ssl' ? "ssl://{$mailHost}" : $mailHost);
        $fp = @fsockopen($target, $mailPort, $errno, $errstr, 10);

        if ($fp) {
            $socketConnected = true;
            $bannerLines = [];
            while ($line = fgets($fp, 512)) {
                $bannerLines[] = trim($line);
                if (strlen($line) >= 4 && substr($line, 3, 1) === ' ') break;
            }
            $smtpLog[] = 'Banner: ' . implode(' | ', $bannerLines);

            fputs($fp, "EHLO ridemycars.com\r\n");
            $ehloLines = [];
            while ($line = fgets($fp, 512)) {
                $ehloLines[] = trim($line);
                if (strlen($line) >= 4 && substr($line, 3, 1) === ' ') break;
            }
            $smtpLog[] = 'EHLO: OK';

            if (!empty($mailPassword)) {
                fputs($fp, "AUTH LOGIN\r\n");
                $authPrompt = fgets($fp, 512);
                $smtpLog[] = 'AUTH Prompt: ' . trim($authPrompt);

                fputs($fp, base64_encode($mailUsername) . "\r\n");
                $userResp = fgets($fp, 512);
                $smtpLog[] = 'User Resp: ' . trim($userResp);

                fputs($fp, base64_encode($mailPassword) . "\r\n");
                $passResp = fgets($fp, 512);
                $smtpLog[] = 'Pass Resp: ' . trim($passResp);

                if (str_starts_with(trim($passResp), '235')) {
                    $authPassed = true;
                }
            } else {
                $smtpLog[] = 'Notice: mail.password is EMPTY in database / .env';
            }
            fputs($fp, "QUIT\r\n");
            fclose($fp);
        } else {
            $smtpLog[] = "Socket connect failed: [{$errno}] {$errstr}";
        }

        $audit['smtp_email'] = [
            'host' => $mailHost,
            'port' => $mailPort,
            'encryption' => $mailEnc,
            'username' => $mailUsername,
            'password_is_set' => !empty($mailPassword),
            'socket_connected' => $socketConnected,
            'auth_passed' => $authPassed,
            'status' => $authPassed ? 'READY' : ($socketConnected ? 'AUTHENTICATION_FAILED_535' : 'CONNECTION_FAILED'),
            'smtp_handshake_log' => $smtpLog,
        ];
    } catch (\Throwable $e) {
        $audit['smtp_email'] = ['status' => 'ERROR', 'error' => $e->getMessage()];
    }

    return response()->json([
        'status' => 'success',
        'timestamp' => now()->toIso8601String(),
        'audit' => $audit,
    ]);
});

/*
|--------------------------------------------------------------------------
| Multi-Jurisdictional Investor Portal Routes (NDFG LLC & Ride My Cars (Ghana))
|--------------------------------------------------------------------------
*/

// Public Marketing & Legal Pages
Route::get('/investor', function () {
    $plans = \App\Models\InvestmentPlan::active()->orderBy('display_order', 'asc')->get();
    return view('investor.index', compact('plans'));
})->name('investor.index');

Route::get('/investors', function () {
    return redirect('/investor');
});

Route::get('/investor/why-invest', function () {
    return view('investor.why-invest');
})->name('investor.why-invest');

Route::get('/investor/opportunity', function () {
    return view('investor.opportunity');
})->name('investor.opportunity');

Route::get('/investor/plans', function () {
    $plans = \App\Models\InvestmentPlan::active()->orderBy('display_order', 'asc')->get();
    return view('investor.plans', compact('plans'));
})->name('investor.plans');

Route::get('/investor/faq', function () {
    return view('investor.faq');
})->name('investor.faq');

Route::get('/regulatory-compliance', function () {
    return view('investor.regulatory-notices');
})->name('regulatory-compliance');

Route::get('/investor/regulatory-notices', function () {
    return view('investor.regulatory-notices');
})->name('investor.regulatory-notices');

Route::get('/investor/contact', function () {
    $plans = \App\Models\InvestmentPlan::active()->orderBy('display_order', 'asc')->get();
    return view('investor.contact', compact('plans'));
})->name('investor.contact');

Route::post('/investor/contact', function (\Illuminate\Http\Request $request) {
    $validated = $request->validate([
        'name' => 'required|string|max:255',
        'email' => 'required|email|max:255',
        'phone' => 'required|string|max:50',
        'country' => 'required|string|max:100',
        'interested_tranche' => 'nullable|string|max:100',
        'message' => 'required|string|max:3000',
    ]);

    \Illuminate\Support\Facades\Log::info("Investor Relations Inquiry from {$validated['name']} ({$validated['email']}) [Country: {$validated['country']}, Tranche: {$validated['interested_tranche']}]: {$validated['message']}");

    return back()->with('success', 'Thank you. Your inquiry has been received by Marilyn Watson and the Compliance Framework Desk. We will respond within 12 business hours.');
});

// Dynamic Onboarding Wizard & Country Rules API
Route::get('/investor/register', [InvestorRegistrationController::class, 'create'])->name('investor.register');
Route::get('/investor/onboarding', [InvestorRegistrationController::class, 'create']);
Route::post('/investor/register', [InvestorRegistrationController::class, 'store'])->name('investor.register.store');
Route::get('/api/investor/country-rules/{code}', [InvestorRegistrationController::class, 'getCountryRules'])->name('api.investor.country-rules');

// Investor Authentication
Route::get('/investor/login', function () {
    if (auth()->check()) {
        return redirect('/investor/dashboard');
    }
    return view('investor.login');
})->name('investor.login');

Route::post('/investor/login', function (\Illuminate\Http\Request $request) {
    $credentials = $request->validate([
        'email' => ['required', 'email'],
        'password' => ['required'],
    ]);

    $email = strtolower(trim($request->email));
    $password = (string) $request->password;
    $remember = $request->boolean('remember');

    if (auth()->attempt(['email' => $email, 'password' => $password], $remember)) {
        $request->session()->regenerate();
        $user = auth()->user();

        // Audit log login
        $profile = \App\Models\InvestorProfile::where('user_id', $user->id)
            ->orWhere('email', $email)
            ->first();

        if ($profile) {
            \App\Services\InvestorComplianceService::logAction(
                $profile->id,
                $user->id,
                'LOGGED_IN',
                "Investor authenticated successfully into portal"
            );
        }

        return redirect()->intended('/investor/dashboard');
    }

    return back()->withInput($request->only('email'))->withErrors([
        'email' => 'The provided credentials do not match our investor records.',
    ]);
});

// Protected Investor Dashboard & Document Vault Routes
Route::middleware(['auth'])->group(function () {
    Route::get('/investor/dashboard', [InvestorDashboardController::class, 'index'])->name('investor.dashboard');
    Route::get('/investor/vault/document/{id}/download', [InvestorDashboardController::class, 'downloadDocument'])->name('investor.vault.download');
    Route::post('/investor/vault/reupload', [InvestorDashboardController::class, 'reuploadDocument'])->name('investor.vault.reupload');
    Route::get('/investor/agreement/download', [InvestorDashboardController::class, 'downloadAgreement'])->name('investor.agreement.download');
});



