<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /** Shared starting password for student logins created or reset by an admin. */
    public const DEFAULT_STUDENT_PASSWORD = 'Zanmetro@27';

    /** Starting password for staff created with "use default password"; they must change it at first login. */
    public const DEFAULT_STAFF_PASSWORD = 'Zanmetro@27';

    protected $fillable = [
        'first_name',
        'last_name',
        'email',
        'password',
        'must_change_password',
        'role',
        'phone',
        'date_of_birth',
        'gender',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'must_change_password' => 'boolean',
        'date_of_birth' => 'date',
    ];

    public function roles()
    {
        return $this->belongsToMany(Role::class, 'role_user', 'user_id', 'role_id')
            ->withTimestamps();
    }

    /** Profile details a student still has to fill in (empty for staff). */
    public function profileMissingFields(): array
    {
        if ($this->role !== 'student') {
            return [];
        }

        $registration = $this->registrations()->where('status', 'approved')->latest('id')->first();

        return $registration ? $registration->missingProfileFields() : [];
    }

    public function registrations()
    {
        return $this->hasMany(Registration::class);
    }

    public function examResults()
    {
        return $this->hasMany(ExamResult::class, 'student_id');
    }

    public function taughtCourses()
    {
        return $this->hasMany(CourseOffering::class, 'instructor_id');
    }

    public function processedPayments()
    {
        return $this->hasMany(Payment::class, 'processed_by');
    }

    /**
     * Super administrator = holds the system ADMIN role. The `users.role` column
     * only says which portal someone lands in; it never grants access by itself,
     * otherwise any "admin"-type account would bypass the roles & permissions
     * it was given.
     */
    public function isAdmin()
    {
        return $this->superAdmin ??= $this->roles()->where('roles.id', 'ADMIN')->exists();
    }

    /** Memoised result of isAdmin() for this model instance. */
    protected ?bool $superAdmin = null;

    /**
     * Departments a head of department is limited to, or null when the user
     * is not restricted (admins, exam officers and everyone else).
     * A head with no department assigned yet gets an empty list (sees nothing).
     *
     * @return array<int, int>|null
     */
    public function restrictedDepartmentIds(): ?array
    {
        if ($this->departmentScope !== false) {
            return $this->departmentScope;
        }

        return $this->departmentScope = $this->loadDepartmentScope();
    }

    /** @var array<int, int>|null|false false = not loaded yet */
    protected array|null|false $departmentScope = false;

    private function loadDepartmentScope(): ?array
    {
        $roleIds = $this->roles()->pluck('roles.id')->all();

        if (!in_array('HOD', $roleIds, true) || array_intersect($roleIds, ['ADMIN', 'EXAM_OFFICER'])) {
            return null;
        }

        return Department::where('head_user_id', $this->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** Whether this user may work with a program (always true unless limited to a department). */
    public function managesProgram($programId): bool
    {
        $ids = $this->restrictedDepartmentIds();

        return $ids === null
            || ($programId && Program::where('id', $programId)->whereIn('department_id', $ids)->exists());
    }

    /** Whether this user may work with a department (always true unless limited to one). */
    public function managesDepartment($departmentId): bool
    {
        $ids = $this->restrictedDepartmentIds();

        return $ids === null || in_array((int) $departmentId, $ids, true);
    }

    public function isInstructor()
    {
        return $this->role === 'instructor';
    }

    public function isStudent()
    {
        return $this->role === 'student';
    }

    public function isAccountant()
    {
        return $this->role === 'accountant';
    }

    public function isOperations()
    {
        return $this->role === 'operations';
    }

    public function getFullNameAttribute()
    {
        return "{$this->first_name} {$this->last_name}";
    }

    /**
     * Permission codes granted through this user's dynamic roles.
     * Users with the built-in admin role always receive a wildcard.
     */
    public function permissionCodes(): array
    {
        if ($this->isAdmin()) {
            return ['*'];
        }

        return Permission::whereIn('id', function ($query) {
            $query->select('permission_id')
                ->from('role_permissions')
                ->whereIn('role_id', $this->roles()->pluck('roles.id'));
        })->pluck('code')->all();
    }

    public function canAction(string $module, string $action): bool
    {
        $codes = $this->permissionCodes();

        if (in_array('*', $codes, true)) {
            return true;
        }

        return in_array($module . '.' . $action, $codes, true);
    }

    public function canAnyAction(string $module, array $actions): bool
    {
        foreach ($actions as $action) {
            if ($this->canAction($module, $action)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the user may access the admin panel at all: either the built-in
     * admin role or any dynamic role carrying an admin-panel permission.
     */
    public function canAccessAdminPanel(): bool
    {
        if ($this->isAdmin()) {
            return true;
        }

        if ($this->roles()->exists()) {
            $codes = $this->permissionCodes();
            if ($codes !== ['*'] && count($codes) > 0) {
                return true;
            }
        }

        return false;
    }
}
