<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Registration;
use App\Models\User;
use App\Services\PermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(protected PermissionService $permissions)
    {
    }
    public function register(Request $request)
    {
        $request->validate([
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:8|confirmed',
            'phone' => 'nullable|string|max:20',
            'date_of_birth' => 'nullable|date',
            'gender' => 'nullable|in:male,female,other',
        ]);

        $user = User::create([
            'first_name' => $request->first_name,
            'last_name' => $request->last_name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'phone' => $request->phone,
            'date_of_birth' => $request->date_of_birth,
            'gender' => $request->gender ?? 'other',
            // Public sign-up only creates students. Staff are created by an administrator.
            'role' => 'student',
        ]);

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'user' => $user,
            'roles' => $this->permissions->rolesFor($user),
            'permissions' => $this->permissions->codesFor($user),
            'can_access_admin_panel' => $this->permissions->canAccessAdminPanel($user),
            'token' => $token,
            'token_type' => 'Bearer',
        ], 201);
    }

    public function login(Request $request)
    {
        // "email" may hold an email address or, for students, their registration number.
        $request->validate([
            'email' => 'required|string|max:255',
            'password' => 'required|string',
        ]);

        $identifier = trim($request->email);

        if (str_contains($identifier, '@')) {
            $user = User::where('email', $identifier)->first();
        } else {
            $user = Registration::where('registration_number', $identifier)
                ->where('status', 'approved')
                ->whereNotNull('user_id')
                ->first()?->user;
        }

        if (!$user || !Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'user' => $user,
            'roles' => $this->permissions->rolesFor($user),
            'permissions' => $this->permissions->codesFor($user),
            'can_access_admin_panel' => $this->permissions->canAccessAdminPanel($user),
            'profile_missing' => $user->profileMissingFields(),
            'token' => $token,
            'token_type' => 'Bearer',
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Successfully logged out',
        ]);
    }

    public function user(Request $request)
    {
        return response()->json([
            'user' => $request->user(),
            'roles' => $this->permissions->rolesFor($request->user()),
            'permissions' => $this->permissions->codesFor($request->user()),
            'can_access_admin_panel' => $this->permissions->canAccessAdminPanel($request->user()),
            'profile_missing' => $request->user()->profileMissingFields(),
        ]);
    }

    public function changePassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:8|confirmed|different:current_password',
        ]);

        $user = $request->user();

        // Students do not manage their own passwords: the administration resets
        // them. The only change a student can make is the one forced on them
        // (first login, or after an admin reset).
        if ($user->role === 'student' && !$user->must_change_password) {
            return response()->json([
                'message' => 'Your password is managed by the administration. Please contact the admissions office to have it reset.',
            ], 403);
        }

        if (!Hash::check($request->current_password, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['The current password is incorrect.'],
            ]);
        }

        $user->update([
            'password' => Hash::make($request->password),
            'must_change_password' => false,
        ]);

        // Sign out every other session.
        $currentId = $user->currentAccessToken()?->id;
        $user->tokens()->when($currentId, fn ($query) => $query->where('id', '!=', $currentId))->delete();

        return response()->json(['message' => 'Password changed successfully']);
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'first_name' => 'sometimes|string|max:255',
            'last_name' => 'sometimes|string|max:255',
            'phone' => 'nullable|string|max:20',
            'date_of_birth' => 'nullable|date',
            'gender' => 'nullable|in:male,female,other',
        ]);

        $user->update($request->only(['first_name', 'last_name', 'phone', 'date_of_birth', 'gender']));

        return response()->json([
            'message' => 'Profile updated successfully',
            'user' => $user,
        ]);
    }
}
