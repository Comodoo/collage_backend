<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HrProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class StaffController extends Controller
{
    // Get all staff (non-students)
    /**
     * A head of department only sees staff of their own department: employees filed under it in HR,
     * lecturers assigned to its courses, and themselves. Everyone else is not limited.
     */
    private function limitToDepartments($query, User $viewer): void
    {
        $departmentIds = $viewer->restrictedDepartmentIds();
        if ($departmentIds === null) {
            return;
        }

        $query->where(function ($q) use ($departmentIds, $viewer) {
            $q->where('users.id', $viewer->id)
                ->orWhereIn('users.id', HrProfile::whereIn('department_id', $departmentIds)->whereNotNull('user_id')->select('user_id'))
                ->orWhereIn('users.id', \App\Models\InstructorAssignment::whereHas('course', fn ($c) => $c->whereIn('department_id', $departmentIds))->select('instructor_id'))
                ->orWhereIn('users.id', \App\Models\CourseOffering::whereHas('course', fn ($c) => $c->whereIn('department_id', $departmentIds))->select('instructor_id'));
        });
    }

    public function index(Request $request)
    {
        if (!$request->user()->isAdmin() && !$request->user()->canAction('staff', 'view')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $query = User::with('roles')->where('role', '!=', 'student');
        $this->limitToDepartments($query, $request->user());

        if ($request->has('role')) {
            $query->where('role', $request->role);
        }

        $perPage = min((int) $request->input('per_page', 100), 500);

        return response()->json($query->orderBy('created_at', 'desc')->paginate($perPage));
    }

    // Create a new staff member
    public function store(Request $request)
    {
        if (!$request->user()->isAdmin() && !$request->user()->canAction('staff', 'create')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $rules = [
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'role' => 'required|in:admin,instructor,accountant,operations',
            'phone' => 'nullable|string|max:20',
            // Admin-panel and operations accounts have no access of their own: their roles are their access.
            'role_ids' => ['nullable', 'array', 'required_if:role,admin,operations', 'min:' . (in_array($request->input('role'), ['admin', 'operations'], true) ? 1 : 0)],
            'role_ids.*' => ['string', 'exists:roles,id'],
        ];

        // If use_default_password is not true, validate custom password rules
        if (!$request->boolean('use_default_password')) {
            $rules['password'] = [
                'required',
                'confirmed',
                Password::min(8)
                    ->letters()
                    ->mixedCase()
                    ->numbers()
                    ->symbols(),
            ];
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $usingDefault = $request->boolean('use_default_password');
        $password = $usingDefault ? User::DEFAULT_STAFF_PASSWORD : $request->password;

        $user = User::create([
            'first_name' => $request->first_name,
            'last_name' => $request->last_name,
            'email' => $request->email,
            'role' => $request->role,
            'phone' => $request->phone,
            'password' => Hash::make($password),
            // A shared starting password must be replaced at first login.
            'must_change_password' => $usingDefault,
        ]);

        if ($request->has('role_ids')) {
            $user->roles()->sync($request->input('role_ids', []));
        }

        return response()->json([
            'message' => 'Staff member created successfully',
            'user' => $user->load('roles')
        ], 201);
    }

    // HR employees (with or without a login) in limited form, for managing system access
    public function employees(Request $request)
    {
        if (!$request->user()->isAdmin() && !$request->user()->canAction('staff', 'view')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $query = HrProfile::with(['user:id,first_name,last_name,email,role,must_change_password', 'user.roles:id,name']);

        // Heads of department only see employees of their own department.
        if (($departmentIds = $request->user()->restrictedDepartmentIds()) !== null) {
            $query->whereIn('department_id', $departmentIds);
        }

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('position_title', 'like', "%{$search}%")
                    ->orWhere('employee_number', 'like', "%{$search}%");
            });
        }
        if ($request->input('access') === 'with') {
            $query->whereNotNull('user_id');
        } elseif ($request->input('access') === 'without') {
            $query->whereNull('user_id');
        }

        // Summary numbers follow the same department limit as the list.
        $scoped = fn () => HrProfile::query()->when(
            $request->user()->restrictedDepartmentIds() !== null,
            fn ($q) => $q->whereIn('department_id', $request->user()->restrictedDepartmentIds())
        );

        $perPage = min((int) $request->input('per_page', 15), 100);
        $page = $query->orderBy('first_name')->orderBy('last_name')->paginate($perPage);

        $page->getCollection()->transform(function (HrProfile $p) {
            return [
                'id' => $p->id,
                'employee_number' => $p->employee_number,
                'first_name' => $p->first_name ?: $p->user?->first_name,
                'last_name' => $p->last_name ?: $p->user?->last_name,
                'position_title' => $p->position_title,
                'unit' => $p->unit,
                'phone' => $p->phone,
                'employment_status' => $p->employment_status,
                'has_access' => (bool) $p->user_id,
                'user' => $p->user ? [
                    'id' => $p->user->id,
                    'email' => $p->user->email,
                    'role' => $p->user->role,
                    'must_change_password' => (bool) $p->user->must_change_password,
                    'roles' => $p->user->roles->map(fn ($r) => ['id' => $r->id, 'name' => $r->name])->values(),
                ] : null,
            ];
        });

        return response()->json([
            'summary' => [
                'total' => $scoped()->count(),
                'with_access' => $scoped()->whereNotNull('user_id')->count(),
                'without_access' => $scoped()->whereNull('user_id')->count(),
            ],
            'employees' => $page,
        ]);
    }

    // Give an HR employee a login account (default password, must change at first login)
    public function grantAccess(Request $request, $profileId)
    {
        if (!$request->user()->isAdmin() && !$request->user()->canAction('staff', 'create')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $profile = HrProfile::findOrFail($profileId);
        if ($profile->user_id) {
            return response()->json(['message' => 'This employee already has system access.'], 422);
        }

        $validator = Validator::make($request->all(), [
            'email' => 'required|string|email|max:255|unique:users',
            'role' => 'required|in:admin,instructor,accountant,operations',
            'role_ids' => ['nullable', 'array', 'required_if:role,admin,operations', 'min:' . (in_array($request->input('role'), ['admin', 'operations'], true) ? 1 : 0)],
            'role_ids.*' => ['string', 'exists:roles,id'],
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }
        if (!$profile->first_name || !$profile->last_name) {
            return response()->json(['message' => 'The employee needs a first and last name in HR first.'], 422);
        }

        $user = DB::transaction(function () use ($request, $profile) {
            $user = User::create([
                'first_name' => $profile->first_name,
                'last_name' => $profile->last_name,
                'email' => $request->email,
                'role' => $request->role,
                'phone' => $profile->phone,
                'password' => Hash::make(User::DEFAULT_STAFF_PASSWORD),
                'must_change_password' => true,
            ]);
            if ($request->has('role_ids')) {
                $user->roles()->sync($request->input('role_ids', []));
            }
            $profile->update(['user_id' => $user->id]);
            return $user;
        });

        return response()->json([
            'message' => 'System access created. The default password must be changed at first login.',
            'user' => $user->load('roles'),
        ], 201);
    }

    // Reset a staff member's password back to the default (forces a change at next login)
    public function resetPassword(Request $request, $id)
    {
        if (!$request->user()->isAdmin() && !$request->user()->canAction('staff', 'update')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $user = User::where('role', '!=', 'student')->findOrFail($id);
        if ($user->isAdmin() && !$request->user()->isAdmin()) {
            return response()->json(['message' => 'Only an administrator can reset an administrator\'s password.'], 403);
        }

        $user->update(['password' => Hash::make(User::DEFAULT_STAFF_PASSWORD), 'must_change_password' => true]);
        $user->tokens()->delete();

        return response()->json(['message' => 'Password reset to the default. It must be changed at next login.']);
    }

    // Get a specific staff member
    public function show(Request $request, $id)
    {
        if (!$request->user()->isAdmin() && !$request->user()->canAction('staff', 'view')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $query = User::with('roles')->where('role', '!=', 'student');
        $this->limitToDepartments($query, $request->user());
        $user = $query->findOrFail($id);
        return response()->json($user);
    }

    // Update staff member
    public function update(Request $request, $id)
    {
        if (!$request->user()->isAdmin() && !$request->user()->canAction('staff', 'update')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $user = User::with('roles')->where('role', '!=', 'student')->findOrFail($id);

        $rules = [
            'first_name' => 'sometimes|string|max:255',
            'last_name' => 'sometimes|string|max:255',
            'email' => 'sometimes|string|email|max:255|unique:users,email,' . $id,
            'role' => 'sometimes|in:admin,instructor,accountant,operations',
            'phone' => 'nullable|string|max:20',
            'role_ids' => ['sometimes', 'array'],
            'role_ids.*' => ['string', 'exists:roles,id'],
        ];

        if ($request->filled('password')) {
            $rules['password'] = [
                'confirmed',
                Password::min(8)
                    ->letters()
                    ->mixedCase()
                    ->numbers()
                    ->symbols(),
            ];
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $data = $request->only(['first_name', 'last_name', 'email', 'role', 'phone']);
        
        if ($request->filled('password')) {
            $data['password'] = Hash::make($request->password);
        }

        $user->update($data);

        if ($request->has('role_ids')) {
            $user->roles()->sync($request->input('role_ids', []));
            app(\App\Services\PermissionService::class)->forget($user);
        }

        return response()->json([
            'message' => 'Staff member updated successfully',
            'user' => $user->load('roles')
        ]);
    }

    // Delete a staff member
    public function destroy(Request $request, $id)
    {
        if (!$request->user()->isAdmin() && !$request->user()->canAction('staff', 'delete')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        // Prevent self-deletion
        if ($request->user()->id == $id) {
            return response()->json(['message' => 'You cannot delete your own account'], 400);
        }

        $user = User::where('role', '!=', 'student')->findOrFail($id);

        // Deleting a login must not erase the employee's HR record.
        HrProfile::where('user_id', $user->id)->update(['user_id' => null]);
        $user->delete();

        return response()->json(['message' => 'Staff member deleted successfully']);
    }
}
