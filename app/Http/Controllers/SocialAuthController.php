<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use App\Models\User;
use App\Models\Employee;
use App\Models\Attendance;
use App\Models\Permission;
use Illuminate\Support\Str;
use App\Models\TenantConfig;
use Illuminate\Http\Request;
use App\Models\PasswordReset;
use Illuminate\Support\Facades\DB;
use Tymon\JWTAuth\Facades\JWTAuth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Socialite\Facades\Socialite;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Notification;
use App\Notifications\ResetPasswordNotification;


class SocialAuthController extends Controller
{


    // public function handleGoogleLogin(Request $request)
    // {
    //     $token = $request->input('token');
    //     Log::info("Google token received: " . $token);
    //     try {
    //         $googleUser = Socialite::driver('google')->stateless()->userFromToken($token);
    //         $user = User::where('email', $googleUser->email)->first();

    //         if ($user && $user->is_active) {
    //             if (!$user->profile->photo) {
    //                 if ($googleUser->avatar) {
    //                     $url =  Storage::disk('local')->put("public/profiles/" . $user->id . ".png", file_get_contents($googleUser->avatar));
    //                     $url = url(Storage::url("public/profiles/" . $user->id . ".png"));
    //                     Employee::where('user_id', $user->id)->update(['photo' => $url]);
    //                     $user->image = $url;
    //                 }
    //             }
    //             $user->image = $user->profile->photo ?? $googleUser->avatar;
    //             $user->designation = @$user->profile->getDesignation->name ?? '';
    //             $jwt = JWTAuth::fromUser($user);

    //             return $this->successResponse(['token' => $jwt, 'user' => $user], "Google Auth logged in successfully", 200);
    //         } else {
    //             return $this->errorResponse('Your Account Not Activated', 401, []);
    //         }
    //     } catch (\Exception $e) {
    //         return $this->errorResponse("Invalid Google token or error fetching user", 401, $e->getMessage());
    //     }
    // }
    public function handleGoogleLogin(Request $request)
    {
        $token = $request->input('token');
        Log::info("Google token received: " . $token);

        try {
            $googleUser = Socialite::driver('google')->stateless()->userFromToken($token);

            // Extract domain from google email
            $emailDomain = Str::after($googleUser->email, '@');

            // Fetch tenant config for this domain
            $tenantConfig = TenantConfig::where('domain', $emailDomain)->first();

            if (!$tenantConfig) {
                return $this->errorResponse("You are not allowed to login with this domain", 401, []);
            }

            $user = User::where('email', $googleUser->email)->first();

            if ($user && $user->is_active) {
                // Handle photo update if missing
                if (!$user->profile->photo && $googleUser->avatar) {
                    $path = "public/profiles/" . $user->id . ".png";
                    Storage::disk('local')->put($path, file_get_contents($googleUser->avatar));
                    $url = url(Storage::url($path));

                    Employee::where('user_id', $user->id)->update(['photo' => $url]);
                    $user->image = $url;
                }

                $user->image = $user->profile->photo ?? $googleUser->avatar;
                $user->designation = @$user->profile->getDesignation->name ?? '';

                // Generate JWT
                $jwt = JWTAuth::fromUser($user);

                return $this->successResponse(
                    ['token' => $jwt, 'user' => $user],
                    "Google Auth logged in successfully",
                    200
                );
            } else {
                return $this->errorResponse('Your Account Not Activated', 401, []);
            }
        } catch (\Exception $e) {
            return $this->errorResponse("Invalid Google token or error fetching user", 401, $e->getMessage());
        }
    }


    public function googleEmailLogin(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        try {
            $user = User::where('email', $request->email)->first();

            if (!$user) {
                return $this->errorResponse("User not found", 404);
            }

            if (!$user->is_active) {
                return $this->errorResponse("User account is not active", 403);
            }

            // Update user profile image if not already set
            if (!$user->profile->photo && $request->filled('avatar')) {
                $url = Storage::disk('local')->put("public/profiles/{$user->id}.png", file_get_contents($request->avatar));
                $url = url(Storage::url("public/profiles/{$user->id}.png"));
                Employee::where('user_id', $user->id)->update(['photo' => $url]);
            }

            // Get image and designation
            $image = $user->profile->photo ?? $request->avatar ?? null;
            $designation = @$user->profile->getDesignation->name ?? '';
            $role = $user->role;
            $permissions = Permission::whereIn('_id', $role->permissions)
                ->select('id', 'name', 'description', 'slug')->groupBy('group')
                ->get();
            $token = JWTAuth::fromUser($user);
            $role = $user->role;
            $permissions = Permission::whereIn('_id', $role->permissions)
                ->select('id', 'name', 'description', 'slug')
                ->get();

            // Cleaned user data
            $cleanUser = [
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => $user->email,
                'role_id' => $user->role_id,
                'is_active' => $user->is_active,
                'tenant_id' => $user->tenant_id,
                'id' => $user->id,
                'image' => $image,
                'designation' => $designation,
                'role' => $role,
                'permissions' => $permissions
            ];
            return $this->successResponse([
                'token' => $token,
                'user' => $cleanUser
            ], "Login via email successful", 200);
        } catch (\Exception $e) {
            return $this->errorResponse("Something went wrong", 500, $e->getMessage());
        }
    }





    //Manual Register 
    public function register(Request $request)
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'role_id' => 'required|integer',
            'password' => 'required|string|min:8|',
        ]);

        $user = User::create([
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'email' => $validated['email'],
            'role_id' => (int) $validated['role_id'],
            'is_active' => true,
            'password' => bcrypt($validated['password']),
        ]);

        $token = auth('api')->login($user);

        return response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
        ]);
    }


    /**
     * @OA\Post(
     *     path="/api/login",
     *     summary="Login user",
     *     tags={"User"},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"email","password"},
     *             @OA\Property(property="email", type="string", format="email", example="john@klizos.com"),
     *             @OA\Property(property="password", type="string", format="password", example="password123")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Login successful",
     *         @OA\JsonContent(
     *             @OA\Property(property="token", type="string")
     *         )
     *     ),
     *     @OA\Response(
     *         response=401,
     *         description="Unauthorized"
     *     )
     * )
     */

    // Login user manually
    public function login(Request $request)
    {
        $credentials = $request->only('email', 'password');

        if (!$token = auth('api')->attempt($credentials)) {
            return $this->errorResponse("Invalid credentials", 401, []);
        }

        $user = auth('api')->user();

        // Extract domain from email
        $emailDomain = Str::after($user->email, '@');

        // Get tenant config for the user's tenant
        $tenantConfig = TenantConfig::where('tenant_id', $user->tenant_id)->first();

        if (!$tenantConfig || !isset($tenantConfig->domain)) {
            return $this->errorResponse("Tenant domain not configured", 403, []);
        }

        if ($tenantConfig->domain !== $emailDomain) {
            return $this->errorResponse("You are not valid user", 403, []);
        }

        // Check active status
        if (!$user->is_active) {
            return $this->errorResponse("Your account is not activated", 403, []);
        }

        $image = $user->profile->photo ?? $request->avatar ?? null;
        $designation = @$user->profile->getDesignation->name ?? '';

        $cleanUser = [
            'first_name'  => $user->first_name,
            'last_name'   => $user->last_name,
            'email'       => $user->email,
            'role_id'     => $user->role_id,
            'is_active'   => $user->is_active,
            'tenant_id'   => $user->tenant_id,
            'id'          => $user->id,
            'image'       => $image,
            'designation' => $designation,
        ];

        return $this->successResponse([
            'token' => $token,
            'user'  => $cleanUser
        ], 'Logged in successfully', 200);
    }


    public function logout()
    {
        try {
            auth('api')->logout();

            return $this->successResponse([], "Successfully logged out", 200);
        } catch (\Exception $e) {
            return $this->errorResponse("Logout failed", 401, $e->getMessage());
        }
    }

    public function forgotPassword(Request $request)
    {
        try {
            Log::info('Forgot password request received', ['email' => $request->email]);

            // 1. Validate the incoming request
            $validator = Validator::make($request->all(), [
                'email' => 'required|email|exists:users,email',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation errors',
                    'errors' => $validator->errors()
                ], 422);
            }

            // 2. Find the user
            $user = User::where('email', $request->email)
                ->select('_id', 'email', 'tenant_id')
                ->first();

            Log::info('find user', [$user]);

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not found'
                ], 404);
            }

            // 3. Check for throttling (store reset info in a separate collection, e.g. PasswordReset)
            $resetData = PasswordReset::where('email', $user->email)
                ->where('tenant_id', $user->tenant_id)
                ->first();

            if ($resetData && isset($resetData->last_hit_at)) {
                $lastHit = Carbon::parse($resetData->last_hit_at);
                $now = Carbon::now();
                $diffInSecond = (int) $lastHit->diffInSeconds($now);

                if ($diffInSecond < 180) {
                    return $this->getThrottleResponse($diffInSecond);
                }
            }

            // 4. Generate a token
            $token = Str::random(60);

            // 5. Save or update token in password_resets collection
            PasswordReset::updateOrCreate(
                ['email' => $user->email, 'tenant_id' => $user->tenant_id],
                [
                    'token'      => $token,
                    'last_hit_at' => Carbon::now(),
                    'expire_at'  => Carbon::now()->addMinutes(5),
                ]
            );

            // 6. Reset URL
            $resetUrl = route('password.reset', [
                'token' => $token,
                'email' => $user->email,
            ]);

            // 7. Send email
            Notification::send($user, new ResetPasswordNotification($token, $resetUrl));

            Log::info('Password reset email sent', ['user' => $user, 'token' => $token]);

            return $this->successResponse([
                'success' => true,
                'message' => 'Password reset link sent to your email'
            ], 200);
        } catch (\Exception $e) {
            return $this->errorResponse([
                'success' => false,
                'message' => 'An error occurred during the password reset process',
                'error' => $e->getMessage()
            ], 500);
        }
    }




    public function resetPasswordApi(Request $request)
    {
        $response = $this->handlePasswordReset($request);

        if ($response['success']) {
            return response()->json($response, 200);
        }

        return response()->json($response, 400);
    }


    private function handlePasswordReset(Request $request): array
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|exists:users,email',
            'token' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);

        if ($validator->fails()) {
            return [
                'success' => false,
                'message' => 'Validation errors',
                'errors' => $validator->errors()
            ];
        }

        $user = User::where('email', $request->email)->first();
        if (!$user) {
            return ['success' => false, 'message' => 'User not found'];
        }

        $resetRecord = PasswordReset::where('email', $request->email)
            ->where('token', $request->token)
            ->where('tenant_id', $user->tenant_id)
            ->first();

        if (!$resetRecord) {
            return ['success' => false, 'message' => 'Invalid or expired token'];
        }

        if (Carbon::now()->isAfter(Carbon::parse($resetRecord->expire_at))) {
            $resetRecord->delete();
            return ['success' => false, 'message' => 'The password reset link has expired'];
        }

        // Update password
        $user->password = Hash::make($request->password);
        $user->save();

        // Remove reset record
        $resetRecord->delete();

        return ['success' => true, 'message' => 'Password has been reset successfully'];
    }




    /**
     * Verifies if a token is valid for a specific tenant.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function verifyToken(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'email' => 'required|email|exists:users,email',
                'token' => 'required|string',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation errors',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Find the user to get their tenant_id
            $user = User::where('email', $request->email)->first();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not found'
                ], 404);
            }

            // Find the token scoped to the user's tenant
            $resetRecord = DB::collection('password_reset_tokens')
                ->where('email', $request->email)
                ->where('token', $request->token)
                ->where('tenant_id', $user->tenant_id)
                ->first();

            if (!$resetRecord) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid token'
                ], 400);
            }

            // Check if the token has expired
            $expiresAt = Carbon::parse($resetRecord['expire_at']);
            if (Carbon::now()->isAfter($expiresAt)) {
                return response()->json([
                    'success' => false,
                    'message' => 'The token has expired'
                ], 400);
            }

            return response()->json([
                'success' => true,
                'message' => 'Token is valid',
                'data' => [
                    'email' => $request->email,
                    'expires_at' => $expiresAt->toDateTimeString()
                ]
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while verifying the token',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Summary of getThrottleResponse
     * @param int $diffInSeconds
     * @return JsonResponse
     */
    private function getThrottleResponse(int $diffInSeconds)
    {
        $remainingSeconds = 180 - $diffInSeconds;
        $min = floor($remainingSeconds / 60);
        $second = $remainingSeconds % 60;
        $time = '';
        if ($min) {
            $time .= $min . ' minute' . ($min > 1 ? 's ' : ' ');
        }
        if ($second > 0) {
            $time .= $second . ' second' . ($second > 1 ? 's' : '');
        }
        return response()->json([
            'status' => false,
            'timer' => $remainingSeconds,
            'message' => 'The link has already been sent to your email. Please try again after ' . $time . '.'
        ], 422);
    }
}
