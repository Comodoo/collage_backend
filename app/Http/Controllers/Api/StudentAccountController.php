<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

class StudentAccountController extends Controller
{
    /**
     * Put a student's account back on the default password and make them
     * choose a new one at their next login. Signs them out everywhere.
     */
    public function resetPassword(Request $request, $userId)
    {
        $user = User::findOrFail($userId);

        // This resets student logins only; staff passwords are managed elsewhere.
        if ($user->role !== 'student') {
            return response()->json(['message' => 'Only student accounts can be reset here.'], 422);
        }

        $user->forceFill([
            'password' => User::DEFAULT_STUDENT_PASSWORD,
            'must_change_password' => true,
        ])->save();

        $user->tokens()->delete();

        return response()->json([
            'message' => 'Password reset. The student must set a new password at their next login.',
        ]);
    }
}
