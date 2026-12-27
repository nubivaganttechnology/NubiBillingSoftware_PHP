<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\ResendOtpRequest;
use App\Http\Requests\Auth\VerifyOtpRequest;
use App\Http\Responses\ApiResponse;
use App\Jobs\SendFcmNotificationJob;
use App\Mail\SendOtpMail;
use App\Models\EmailOtp;
use App\Models\TermsAndCondition;
use App\Models\User;
use App\Models\UserDocument;
use App\Services\Email\EmailManagerService;
use App\Services\Email\EmailSanitizer;
use App\Services\EmployeePermissionService;
use App\Services\PasswordSecurityService;
use App\Services\SuperUserAlertService;
use App\Services\TurnstileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;

class AuthController extends Controller
{
    public function __construct(
        private readonly TurnstileService $turnstile,
        private readonly ?PasswordSecurityService $passwordSecurity = null,
    ) {}

    private function passwordSecurity(): PasswordSecurityService
    {
        return $this->passwordSecurity ?? app(PasswordSecurityService::class);
    }

    /**
     * Handle user registration (multipart).
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        if (! $this->turnstile->verify($request)) {
            return ApiResponse::error(
                'Security verification failed. Please complete the challenge and try again.',
                422,
                null,
                'TURNSTILE_FAILED'
            );
        }

        $registrationEnabled = DB::table('app_remote_feature_flags')
            ->where('feature_key', 'registration')
            ->value('is_enabled');

        if ($registrationEnabled === null || ! (bool) $registrationEnabled) {
            return ApiResponse::error(
                'New user registration is temporarily unavailable. Please try again later.',
                503,
                null,
                'REGISTRATION_DISABLED'
            );
        }

        $uploadedFiles = [];
        $txResult = DB::transaction(function () use ($request, &$uploadedFiles) {
            $currentTerms = TermsAndCondition::query()
                ->published()
                ->orderByDesc('published_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (! $currentTerms) {
                return ApiResponse::error(
                    'No Terms & Conditions have been published yet. Registration cannot proceed until Terms & Conditions are available.',
                    422,
                    ['terms_version' => ['No published Terms & Conditions are currently available.']],
                    'TERMS_NOT_PUBLISHED'
                );
            }

            $submittedVersion = trim((string) $request->input('terms_version'));
            if ($submittedVersion !== (string) $currentTerms->version) {
                return ApiResponse::error(
                    'The Terms & Conditions have been updated. Please review and accept the latest version before registering.',
                    422,
                    ['terms_version' => ['The submitted Terms & Conditions version is outdated. Please review and accept the latest version.']],
                    'TERMS_VERSION_OUTDATED',
                    ['current_version' => $currentTerms->version]
                );
            }

            $photoPath = null;
            if ($request->hasFile('photo')) {
                $photoPath = $request->file('photo')->store('photos', 'private');
                $uploadedFiles[] = $photoPath;
            }

            // Create user with forced INACTIVE status, USER role, and server-recorded Terms acceptance
            $user = new User([
                'name' => $request->name,
                'email' => $request->email,
                'phone' => $request->phone,
                'address' => $request->address,
                'photo_path' => $photoPath,
                'password' => $this->passwordSecurity()->hash((string) $request->password),
            ]);
            $user->role = 'USER';
            $user->status = 'INACTIVE'; // Explicitly enforce INACTIVE regardless of request
            $user->accepted_terms_version = $currentTerms->version;
            $user->terms_accepted_at = now();
            $user->save();

            // Store Aadhaar Document (Optional)
            if ($request->hasFile('aadhaar_file')) {
                $aadhaarPath = $request->file('aadhaar_file')->store('documents', 'private');
                $uploadedFiles[] = $aadhaarPath;
                UserDocument::create([
                    'user_id' => $user->id,
                    'type' => 'AADHAAR',
                    'file_path' => $aadhaarPath,
                    'status' => 'PENDING',
                ]);
            }

            // Store PAN Document (Mandatory)
            $panPath = $request->file('pan_file')->store('documents', 'private');
            $uploadedFiles[] = $panPath;
            UserDocument::create([
                'user_id' => $user->id,
                'type' => 'PAN',
                'file_path' => $panPath,
                'status' => 'PENDING',
            ]);

            // Store Voter Card Document (Mandatory)
            $voterPath = $request->file('voter_file')->store('documents', 'private');
            $uploadedFiles[] = $voterPath;
            UserDocument::create([
                'user_id' => $user->id,
                'type' => 'VOTER',
                'file_path' => $voterPath,
                'status' => 'PENDING',
            ]);

            // Generate cryptographically secure 6-digit OTP (5-minute expiration)
            $otp = (string) random_int(100000, 999999);
            $otpRecord = EmailOtp::create([
                'email' => $user->email,
                'purpose' => EmailOtp::PURPOSE_REGISTRATION,
                'code_hash' => Hash::make($otp),
                'expires_at' => now()->addMinutes(5),
                'attempts' => 0,
                'created_at' => now(),
            ]);

            return [
                'user' => $user,
                'otp' => $otp,
                'otp_id' => $otpRecord->id,
            ];
        });

        if ($txResult instanceof JsonResponse) {
            return $txResult;
        }

        /** @var User $user */
        $user = $txResult['user'];
        $otp = $txResult['otp'];
        $otpId = $txResult['otp_id'];

        // Dispatch OTP email synchronously OUTSIDE the terms_and_conditions lock transaction
        try {
            $sendResult = app(EmailManagerService::class)->send(
                'noreply',
                $user->email,
                new SendOtpMail($otp, EmailOtp::PURPOSE_REGISTRATION, 5),
                [
                    'category' => 'OTP_REGISTRATION',
                    'user_id' => (string) $user->id,
                    'related_type' => 'email_otp',
                    'related_id' => (string) $otpId,
                    'contains_sensitive_secret' => true,
                    'subject_hint' => 'Verify Your NubiBilling Account',
                    'throw_on_failure' => false,
                ]
            );

            if (! $sendResult['accepted']) {
                // CRITICAL: Never delete an account when SMTP outcome was ambiguous (email may already be in flight!)
                if ($sendResult['outcome'] === \App\Models\EmailMessage::SMTP_AMBIGUOUS) {
                    Log::warning('Registration OTP SMTP outcome ambiguous; preserving INACTIVE account for OTP resend recovery', [
                        'event' => 'registration_otp_ambiguous',
                        'user_id' => (string) $user->id,
                    ]);

                    return ApiResponse::success(
                        ['email' => $user->email],
                        'Registration received. If you do not receive a verification code shortly, please use Resend OTP.',
                        201
                    );
                }

                Log::error('Registration OTP definitive send failure', [
                    'event' => 'registration_otp_failed',
                    'outcome' => $sendResult['outcome'],
                ]);

                // Transactional, idempotent compensation: NEVER delete concurrently verified/activated accounts
                // or accounts where another registration OTP generation has progressed concurrently.
                $shouldDeleteFiles = false;
                try {
                    $shouldDeleteFiles = DB::transaction(function () use ($user, $otpId): bool {
                        $lockedUser = User::withTrashed()->where('id', $user->id)->lockForUpdate()->first();
                        if (! $lockedUser) {
                            return false;
                        }
                        if ($lockedUser->email_verified_at !== null || strtoupper((string) $lockedUser->status) !== 'INACTIVE') {
                            return false;
                        }

                        $normalizedEmail = EmailSanitizer::normalizeEmail((string) $lockedUser->email);
                        $hasSiblingOtp = EmailOtp::where('email', $normalizedEmail)
                            ->where('purpose', EmailOtp::PURPOSE_REGISTRATION)
                            ->where('id', '!=', $otpId)
                            ->lockForUpdate()
                            ->exists();
                        if ($hasSiblingOtp) {
                            return false;
                        }

                        EmailOtp::where('id', $otpId)->delete();
                        UserDocument::where('user_id', $lockedUser->id)->delete();
                        $lockedUser->forceDelete();

                        return true;
                    });
                } catch (\Throwable $cleanupErr) {
                    Log::error('Registration compensation DB cleanup failed', [
                        'event' => 'registration_compensation_db_failed',
                        'user_id' => (string) $user->id,
                        'exception_class' => $cleanupErr::class,
                    ]);
                }

                if ($shouldDeleteFiles) {
                    foreach ($uploadedFiles as $path) {
                        try {
                            Storage::disk('private')->delete($path);
                        } catch (\Throwable $fileErr) {
                            Log::error('Registration compensation KYC file cleanup failed', [
                                'event' => 'registration_compensation_file_failed',
                                'exception_class' => $fileErr::class,
                            ]);
                        }
                    }
                }

                throw new \RuntimeException('Unable to send the verification email right now. Please try again later.');
            }
        } catch (\RuntimeException $re) {
            throw $re;
        } catch (\Throwable $e) {
            Log::error('Registration OTP dispatch error', [
                'event' => 'registration_otp_exception',
                'exception_class' => $e::class,
            ]);

            throw new \RuntimeException('Unable to send the verification email right now. Please try again later.');
        }

        return ApiResponse::success(
            ['email' => $user->email],
            'Registration successful. Please verify your email with the OTP sent.',
            201
        );
    }

    /**
     * Resend verification OTP with 60-second cooldown.
     */
    public function resendOtp(ResendOtpRequest $request): JsonResponse
    {
        $email = EmailSanitizer::normalizeEmail((string) $request->email);
        $smtpTimeout = max(5, (int) config('mail.mailers.noreply.timeout', config('mail.mailers.smtp.timeout', 30)));
        // Socket timeout is not a hard total deadline (DNS + TLS + auth + bcrypt + DB); use generous margin
        $lockTtl = max(60, ($smtpTimeout * 2) + 30);
        $lock = Cache::lock('otp_send:registration:'.sha1($email), $lockTtl);
        if (! $lock->get()) {
            return ApiResponse::error(
                'A verification code request is already being processed. Please wait a moment and try again.',
                429,
                null,
                'THROTTLED'
            );
        }

        try {
            // Check 60-second cooldown inside atomic lock
            $latestOtp = EmailOtp::where('email', $email)
                ->where('purpose', EmailOtp::PURPOSE_REGISTRATION)
                ->latest('created_at')
                ->first();

            if ($latestOtp && $latestOtp->created_at->diffInSeconds(now()) < 60) {
                $remaining = 60 - $latestOtp->created_at->diffInSeconds(now());

                return ApiResponse::error(
                    "Please wait {$remaining} seconds before requesting a new OTP.",
                    429,
                    null,
                    'THROTTLED'
                );
            }

            // Capture exact existing OTP generation IDs BEFORE inserting the new OTP (prevents out-of-order invalidation)
            $previousOtpIds = EmailOtp::where('email', $email)
                ->where('purpose', EmailOtp::PURPOSE_REGISTRATION)
                ->whereNull('consumed_at')
                ->pluck('id')
                ->all();

            // Generate fresh 6-digit OTP (5-minute expiration); keep previous OTPs valid until SMTP accepts
            $otp = (string) random_int(100000, 999999);
            $otpRecord = EmailOtp::create([
                'email' => $email,
                'purpose' => EmailOtp::PURPOSE_REGISTRATION,
                'code_hash' => Hash::make($otp),
                'expires_at' => now()->addMinutes(5),
                'attempts' => 0,
                'created_at' => now(),
            ]);

            $sendResult = app(EmailManagerService::class)->send(
                'noreply',
                $email,
                new SendOtpMail($otp, EmailOtp::PURPOSE_REGISTRATION, 5),
                [
                    'category' => 'OTP_REGISTRATION',
                    'related_type' => 'email_otp',
                    'related_id' => (string) $otpRecord->id,
                    'contains_sensitive_secret' => true,
                    'subject_hint' => 'Verify Your NubiBilling Account',
                    'throw_on_failure' => false,
                ]
            );

            if (! $sendResult['accepted']) {
                // Ambiguous outcome: email may already be delivered — preserve BOTH new and old OTPs!
                if ($sendResult['outcome'] === \App\Models\EmailMessage::SMTP_AMBIGUOUS) {
                    Log::warning('Resend OTP delivery outcome ambiguous; preserving OTP generation', [
                        'event' => 'otp_resend_ambiguous',
                        'purpose' => EmailOtp::PURPOSE_REGISTRATION,
                    ]);

                    return ApiResponse::success(
                        null,
                        'If you do not receive a verification code shortly, please try again after the cooldown.'
                    );
                }

                Log::error('Resend OTP delivery failed', [
                    'event' => 'otp_resend_failed',
                    'purpose' => EmailOtp::PURPOSE_REGISTRATION,
                    'outcome' => $sendResult['outcome'],
                ]);
                // Delete unsent OTP record ONLY on confirmed submission failure
                $otpRecord->delete();

                return ApiResponse::error(
                    'Unable to send the verification email right now. Please try again later.',
                    500,
                    null,
                    'EMAIL_DELIVERY_FAILED'
                );
            }

            // Invalidate ONLY the exact older generation IDs captured before sending (never newer OTPs!)
            if ($previousOtpIds !== []) {
                EmailOtp::whereIn('id', $previousOtpIds)
                    ->whereNull('consumed_at')
                    ->update(['consumed_at' => now()]);
            }

            return ApiResponse::success(
                null,
                'A new verification code has been sent to your email.'
            );
        } finally {
            $lock->release();
        }
    }

    /**
     * Verify email with OTP.
     */
    public function verifyOtp(VerifyOtpRequest $request): JsonResponse
    {
        $email = EmailSanitizer::normalizeEmail((string) $request->email);
        $otp = trim((string) $request->otp);
        $alertUser = null;

        $response = DB::transaction(function () use ($email, $otp, &$alertUser) {
            $alertUser = null;

            $unconsumed = EmailOtp::where('email', $email)
                ->where('purpose', EmailOtp::PURPOSE_REGISTRATION)
                ->whereNull('consumed_at')
                ->orderByDesc('created_at')
                ->lockForUpdate()
                ->get();

            if ($unconsumed->isEmpty()) {
                return ApiResponse::error(
                    'No pending verification code found. Please request a new one.',
                    422,
                    null,
                    'OTP_INVALID'
                );
            }

            /** @var EmailOtp $latest */
            $latest = $unconsumed->first();
            $effectiveAttempts = (int) $unconsumed->sum('attempts');

            if ($latest->isLocked() || $effectiveAttempts >= 5) {
                return ApiResponse::error(
                    'Verification code locked due to too many failed attempts. Please request a new one.',
                    422,
                    null,
                    'OTP_LOCKED'
                );
            }

            $validCandidates = $unconsumed->filter(static fn (EmailOtp $row): bool => ! $row->isExpired());
            if ($validCandidates->isEmpty()) {
                return ApiResponse::error(
                    'Verification code has expired. Please request a new one.',
                    422,
                    null,
                    'OTP_EXPIRED'
                );
            }

            // Check all unexpired unconsumed generations so a previously delivered OTP stays usable after an ambiguous resend
            $matched = $validCandidates->first(static fn (EmailOtp $row): bool => Hash::check($otp, $row->code_hash));

            if (! $matched instanceof EmailOtp) {
                $latest->increment('attempts');
                if (($effectiveAttempts + 1) >= 5) {
                    return ApiResponse::error(
                        'Maximum verification attempts exceeded. Code has been locked.',
                        422,
                        null,
                        'OTP_LOCKED'
                    );
                }

                return ApiResponse::error(
                    'Invalid verification code. Please check and try again.',
                    422,
                    null,
                    'OTP_INVALID'
                );
            }

            // Atomic consumption of matched OTP + atomic invalidation of all sibling unconsumed generations
            $consumed = EmailOtp::where('id', $matched->id)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);
            if ($consumed !== 1) {
                return ApiResponse::error(
                    'Verification code has already been used. Please request a new one.',
                    422,
                    null,
                    'OTP_INVALID'
                );
            }

            EmailOtp::where('email', $email)
                ->where('purpose', EmailOtp::PURPOSE_REGISTRATION)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);

            $user = User::whereRaw('LOWER(email) = ?', [$email])
                ->lockForUpdate()
                ->first();

            if ($user && ! $user->email_verified_at) {
                $user->email_verified_at = now();
                $user->save();

                if (strtoupper((string) $user->status) === 'INACTIVE') {
                    $alertUser = $user;
                }
            }

            return ApiResponse::success(
                null,
                'Email verified successfully.'
            );
        });

        if ($alertUser instanceof User) {
            app(SuperUserAlertService::class)->sendNewOwnerApprovalAlert($alertUser);
        }

        return $response;
    }

    /**
     * Authenticate user.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        if (! $this->turnstile->verify($request)) {
            return ApiResponse::error(
                'Security verification failed. Please complete the challenge and try again.',
                422,
                null,
                'TURNSTILE_FAILED'
            );
        }

        $email = strtolower(trim((string) $request->email));
        $pairKey = 'login-lockout:pair:'.sha1($email.'|'.$request->ip());
        $accountKey = 'login-lockout:account:'.sha1($email);
        $maxPairAttempts = max(3, (int) config('security.auth.lockout_max_attempts', 5));
        $maxAccountAttempts = $maxPairAttempts * 2;
        $decaySeconds = max(60, (int) config('security.auth.lockout_decay_seconds', 900));

        if (RateLimiter::tooManyAttempts($pairKey, $maxPairAttempts)
            || RateLimiter::tooManyAttempts($accountKey, $maxAccountAttempts)) {
            $retryAfter = max(
                RateLimiter::availableIn($pairKey),
                RateLimiter::availableIn($accountKey),
                1
            );

            return ApiResponse::error(
                "Too many failed login attempts. Please try again in {$retryAfter} seconds.",
                429,
                null,
                'TOO_MANY_LOGIN_ATTEMPTS'
            )->withHeaders(['Retry-After' => (string) $retryAfter]);
        }

        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
        $verification = $user
            ? $this->passwordSecurity()->verifyWithUpgradeCheck((string) $request->password, $user->password)
            : ['verified' => false, 'needs_rehash' => false];

        if (! $user || ! $verification['verified']) {
            RateLimiter::hit($pairKey, $decaySeconds);
            RateLimiter::hit($accountKey, $decaySeconds);

            return ApiResponse::error(
                'Invalid email or password.',
                401,
                null,
                'INVALID_CREDENTIALS'
            );
        }

        RateLimiter::clear($pairKey);
        RateLimiter::clear($accountKey);

        if ($verification['needs_rehash']) {
            $user->password = $this->passwordSecurity()->hash((string) $request->password);
            $user->save();
        }

        if (! $user->email_verified_at) {
            return ApiResponse::error(
                'Your email has not been verified yet.',
                403,
                null,
                'EMAIL_NOT_VERIFIED'
            );
        }

        if (! $user->isActive()) {
            return ApiResponse::error(
                'Your account is awaiting administrator approval.',
                403,
                null,
                'ACCOUNT_INACTIVE'
            );
        }

        $token = $user->createToken('auth-token', ['db:read', 'db:write', 'sync:push'])->plainTextToken;

        return ApiResponse::success([
            'token' => $token,
            'user' => [
                ...$user->toApiArray(),
                'permissions' => app(EmployeePermissionService::class)->permissionsFor($user) ?? [],
            ],
        ], 'Login successful.');
    }

    /**
     * Get authenticated user details.
     */
    public function me(Request $request): JsonResponse
    {
        return ApiResponse::success($request->user()->toApiArray());
    }

    /**
     * Log out authenticated user.
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return ApiResponse::success(null, 'Logged out successfully.');
    }

    /**
     * Send password reset OTP for an owner account.
     */
    public function sendForgotPasswordOtp(Request $request): JsonResponse
    {
        if (! $this->turnstile->verify($request)) {
            return ApiResponse::error(
                'Security verification failed. Please complete the challenge and try again.',
                422,
                null,
                'TURNSTILE_FAILED'
            );
        }

        $validated = $request->validate([
            'email' => 'required|email|max:255',
        ]);

        $email = EmailSanitizer::normalizeEmail((string) $validated['email']);
        $user = User::where('email', $email)->first();
        $preventEnumeration = (bool) config('security.auth.prevent_user_enumeration', true);

        if (! $user) {
            if ($preventEnumeration) {
                return ApiResponse::success(
                    ['email' => $email, 'expiresInMinutes' => 5],
                    'If an eligible owner account exists with this email address, a password reset verification code has been sent.'
                );
            }

            return ApiResponse::error('No account found with this email address.', 404, null, 'USER_NOT_FOUND');
        }

        if (strtoupper((string) $user->role) === 'STAFF') {
            if ($preventEnumeration) {
                return ApiResponse::success(
                    ['email' => $email, 'expiresInMinutes' => 5],
                    'If an eligible owner account exists with this email address, a password reset verification code has been sent.'
                );
            }

            return ApiResponse::error('Staff password resets must be performed by the store owner or administrator in Users & Staff.', 403, null, 'STAFF_ACCOUNT');
        }

        $smtpTimeout = max(5, (int) config('mail.mailers.noreply.timeout', config('mail.mailers.smtp.timeout', 30)));
        $lockTtl = max(60, ($smtpTimeout * 2) + 30);
        $lock = Cache::lock('otp_send:forgot_password:'.sha1($email), $lockTtl);
        if (! $lock->get()) {
            return ApiResponse::error(
                'A verification code request is already being processed. Please wait a moment and try again.',
                429,
                null,
                'THROTTLED'
            );
        }

        try {
            // Check 60-second cooldown inside atomic lock
            $latestOtp = EmailOtp::where('email', $email)
                ->where('purpose', EmailOtp::PURPOSE_FORGOT_PASSWORD)
                ->latest('created_at')
                ->first();

            if ($latestOtp && $latestOtp->created_at->diffInSeconds(now()) < 60) {
                $remaining = 60 - $latestOtp->created_at->diffInSeconds(now());

                return ApiResponse::error(
                    "Please wait {$remaining} seconds before requesting a new OTP.",
                    429,
                    null,
                    'THROTTLED'
                );
            }

            // Capture exact existing OTP generation IDs BEFORE inserting the new OTP (prevents out-of-order invalidation)
            $previousOtpIds = EmailOtp::where('email', $email)
                ->where('purpose', EmailOtp::PURPOSE_FORGOT_PASSWORD)
                ->whereNull('consumed_at')
                ->pluck('id')
                ->all();

            // Generate fresh 6-digit OTP (5-minute expiration); keep previous OTPs valid until SMTP accepts
            $otp = (string) random_int(100000, 999999);
            $otpRecord = EmailOtp::create([
                'email' => $email,
                'purpose' => EmailOtp::PURPOSE_FORGOT_PASSWORD,
                'code_hash' => Hash::make($otp),
                'expires_at' => now()->addMinutes(5),
                'attempts' => 0,
                'created_at' => now(),
            ]);

            $sendResult = app(EmailManagerService::class)->send(
                'noreply',
                $email,
                new SendOtpMail($otp, EmailOtp::PURPOSE_FORGOT_PASSWORD, 5),
                [
                    'category' => 'OTP_FORGOT_PASSWORD',
                    'user_id' => (string) $user->id,
                    'related_type' => 'email_otp',
                    'related_id' => (string) $otpRecord->id,
                    'contains_sensitive_secret' => true,
                    'subject_hint' => 'Reset Your NubiBilling Password',
                    'throw_on_failure' => false,
                ]
            );

            if (! $sendResult['accepted']) {
                // Ambiguous outcome: email may already be delivered — preserve BOTH new and old OTPs!
                if ($sendResult['outcome'] === \App\Models\EmailMessage::SMTP_AMBIGUOUS) {
                    Log::warning('Forgot password OTP delivery outcome ambiguous; preserving OTP generation', [
                        'event' => 'otp_forgot_password_ambiguous',
                        'purpose' => EmailOtp::PURPOSE_FORGOT_PASSWORD,
                    ]);

                    return ApiResponse::success(
                        ['email' => $email, 'expiresInMinutes' => 5],
                        'If you do not receive a verification code shortly, please try again after the cooldown.'
                    );
                }

                Log::error('Forgot password OTP delivery failed', [
                    'event' => 'otp_forgot_password_failed',
                    'purpose' => EmailOtp::PURPOSE_FORGOT_PASSWORD,
                    'outcome' => $sendResult['outcome'],
                ]);
                $otpRecord->delete();

                return ApiResponse::error(
                    'Unable to send the verification email right now. Please try again later.',
                    500,
                    null,
                    'EMAIL_DELIVERY_FAILED'
                );
            }

            // Invalidate ONLY the exact older generation IDs captured before sending (never newer OTPs!)
            if ($previousOtpIds !== []) {
                EmailOtp::whereIn('id', $previousOtpIds)
                    ->whereNull('consumed_at')
                    ->update(['consumed_at' => now()]);
            }

            // Never expose OTP or debug_otp in the response
            $responseData = [
                'email' => $email,
                'expiresInMinutes' => 5,
            ];

            return ApiResponse::success(
                $responseData,
                'Password reset verification code sent to your registered email address.'
            );
        } finally {
            $lock->release();
        }
    }

    /**
     * Reset password using verified OTP for an owner account.
     */
    public function resetPasswordWithOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email|max:255',
            'otp' => 'required|string|size:6',
            'password' => 'required|string|min:8|max:255',
        ]);

        $email = EmailSanitizer::normalizeEmail((string) $validated['email']);
        $otp = trim($validated['otp']);
        $newPassword = $validated['password'];

        $user = User::where('email', $email)->first();
        if (! $user) {
            return ApiResponse::error('User account not found.', 404, null, 'USER_NOT_FOUND');
        }

        if (strtoupper((string) $user->role) === 'STAFF') {
            return ApiResponse::error('Staff password resets must be performed by the store owner or administrator.', 403, null, 'STAFF_ACCOUNT');
        }

        return DB::transaction(function () use ($email, $otp, $newPassword) {
            $unconsumed = EmailOtp::where('email', $email)
                ->where('purpose', EmailOtp::PURPOSE_FORGOT_PASSWORD)
                ->whereNull('consumed_at')
                ->orderByDesc('created_at')
                ->lockForUpdate()
                ->get();

            if ($unconsumed->isEmpty()) {
                return ApiResponse::error(
                    'No pending verification code found. Please request a new one.',
                    422,
                    null,
                    'OTP_INVALID'
                );
            }

            /** @var EmailOtp $latest */
            $latest = $unconsumed->first();
            $effectiveAttempts = (int) $unconsumed->sum('attempts');

            if ($latest->isLocked() || $effectiveAttempts >= 5) {
                return ApiResponse::error(
                    'Verification code locked due to too many failed attempts. Please request a new one.',
                    422,
                    null,
                    'OTP_LOCKED'
                );
            }

            $validCandidates = $unconsumed->filter(static fn (EmailOtp $row): bool => ! $row->isExpired());
            if ($validCandidates->isEmpty()) {
                return ApiResponse::error(
                    'Verification code has expired. Please request a new one.',
                    422,
                    null,
                    'OTP_EXPIRED'
                );
            }

            // Check all unexpired unconsumed generations so a previously delivered OTP stays usable after an ambiguous resend
            $matched = $validCandidates->first(static fn (EmailOtp $row): bool => Hash::check($otp, $row->code_hash));

            if (! $matched instanceof EmailOtp) {
                $latest->increment('attempts');
                if (($effectiveAttempts + 1) >= 5) {
                    return ApiResponse::error(
                        'Maximum verification attempts exceeded. Code has been locked.',
                        422,
                        null,
                        'OTP_LOCKED'
                    );
                }

                return ApiResponse::error(
                    'Invalid verification code. Please check and try again.',
                    422,
                    null,
                    'OTP_INVALID'
                );
            }

            // Atomic consumption of matched OTP + atomic invalidation of all sibling unconsumed generations
            $consumed = EmailOtp::where('id', $matched->id)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);
            if ($consumed !== 1) {
                return ApiResponse::error(
                    'Verification code has already been used. Please request a new one.',
                    422,
                    null,
                    'OTP_INVALID'
                );
            }

            EmailOtp::where('email', $email)
                ->where('purpose', EmailOtp::PURPOSE_FORGOT_PASSWORD)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);

            // Securely update user password via PasswordSecurityService
            $user = User::where('email', $email)->first();
            if (! $user) {
                return ApiResponse::error('User account not found.', 404, null, 'USER_NOT_FOUND');
            }

            $user->password = $this->passwordSecurity()->hash($newPassword);
            if (! $user->email_verified_at) {
                $user->email_verified_at = now();
            }
            $user->save();

            // Invalidate all existing personal access tokens for security
            if (method_exists($user, 'tokens')) {
                $user->tokens()->delete();
            }

            SendFcmNotificationJob::dispatch(
                [(string) $user->id],
                null,
                'Password Changed Successfully',
                'Your NubiBill account password was recently reset via OTP. All prior sessions were signed out.',
                [
                    'target_screen' => 'dashboard',
                    'category' => 'SECURITY',
                    'type' => 'password_reset_security',
                ]
            );

            return ApiResponse::success(
                ['email' => $email],
                'Password has been reset successfully. You can now log in with your new password.'
            );
        });
    }
}
