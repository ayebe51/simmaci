<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthService extends BaseService
{
    /** @var UserRepositoryInterface */
    protected $userRepository;

    public function __construct(UserRepositoryInterface $userRepository)
    {
        $this->userRepository = $userRepository;
        parent::__construct($userRepository);
    }

    /**
     * Attempt login and return user + token
     */
    public function login(array $credentials, string $ip): array
    {
        $user = $this->userRepository->findByEmail($credentials['email']);

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['Username/password salah.'],
            ]);
        }

        if (! $user->is_active) {
            throw ValidationException::withMessages([
                'email' => ['Akun tidak aktif.'],
            ]);
        }

        // Prune old tokens: operators support multi-device/multi-tab sessions (up to 5 active sessions)
        // whereas privileged admin accounts enforce single-device sessions.
        if ($user->isOperator()) {
            $tokenIds = $user->tokens()->orderByDesc('created_at')->skip(4)->take(10)->pluck('id');
            if ($tokenIds->isNotEmpty()) {
                $user->tokens()->whereIn('id', $tokenIds)->delete();
            }
        } else {
            $user->tokens()->delete();
        }

        $ttlMinutes = $user->hasGlobalTenantAccess()
            ? (int) config('sanctum.privileged_expiration', 480)
            : (int) config('sanctum.expiration', 1440);
        $expiresAt = now()->addMinutes(max(1, $ttlMinutes));

        $token = $user->createToken('auth-token', ['*'], $expiresAt)->plainTextToken;

        $logCallback = fn () => ActivityLog::log(
            description: "User {$user->name} logged in from {$ip}",
            event: 'login',
            logName: 'auth',
            causer: $user,
            schoolId: $user->school_id
        );

        if ($user->school_id && ! $user->hasGlobalTenantAccess()) {
            RlsContext::runForTenant((int) $user->school_id, $logCallback);
        } else {
            RlsContext::runAsPrivileged($logCallback);
        }

        return [
            'user' => $this->formatUserResponse($user),
            'token' => $token,
            'expiresAt' => $expiresAt->toIso8601String(),
        ];
    }

    /**
     * Logout user
     */
    public function logout(User $user): void
    {
        $user->currentAccessToken()?->delete();
    }

    /**
     * Format user for API response (CamelCase)
     */
    public function formatUserResponse(User $user): array
    {
        return [
            'id' => $user->id,
            'email' => $user->email,
            'name' => $user->name,
            'role' => $user->role,
            'unitKerja' => $user->unit,
            'schoolId' => $user->school_id,
            'isActive' => (bool)$user->is_active,
        ];
    }
}
