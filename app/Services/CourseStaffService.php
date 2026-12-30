<?php


namespace App\Services;

use App\Models\Course;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CourseStaffService
{
    private const ROLES = ['instructor', 'trainer', 'manager'];

    public function list(Course $course)
    {
        return $course->staff()
            ->with('organizations')
            ->orderBy('name')
            ->get();
    }

    public function assign(
        Course $course,
        User   $user,
        string $role,
        User   $assignedBy
    ): void
    {
        if (!in_array($role, self::ROLES, true)) {
            throw ValidationException::withMessages([
                'role' => 'The selected role is invalid.',
            ]);
        }

        if ($user->status !== 'active') {
            throw ValidationException::withMessages([
                'user_id' => 'Only active users can be assigned to a course.',
            ]);
        }

        DB::transaction(function () use ($course, $user, $role, $assignedBy) {
            $exists = DB::table('course_staff')
                ->where('course_id', $course->getKey())
                ->where('user_id', $user->getKey())
                ->exists();

            if ($exists) {
                throw ValidationException::withMessages([
                    'user_id' => 'This user is already assigned to the course.',
                ]);
            }

            $course->staff()->attach($user->getKey(), [
                'role' => $role,
                'assigned_by' => $assignedBy->getKey(),
            ]);

            activity('courses.staff')
                ->causedBy($assignedBy)
                ->performedOn($course)
                ->withProperties([
                    'user_id' => $user->getKey(),
                    'role' => $role,
                ])
                ->log('Course staff member assigned');
        });
    }

    public function remove(
        Course $course,
        User   $user,
        User   $removedBy
    ): void
    {
        DB::transaction(function () use ($course, $user, $removedBy) {
            $staff = DB::table('course_staff')
                ->where('course_id', $course->getKey())
                ->where('user_id', $user->getKey())
                ->lockForUpdate()
                ->first();

            if (!$staff) {
                throw ValidationException::withMessages([
                    'user_id' => 'This user is not assigned to the course.',
                ]);
            }

            if ($staff->role === 'manager') {
                $managersCount = DB::table('course_staff')
                    ->where('course_id', $course->getKey())
                    ->where('role', 'manager')
                    ->count();

                if ($managersCount <= 1) {
                    throw ValidationException::withMessages([
                        'user_id' => 'The last course manager cannot be removed.',
                    ]);
                }
            }

            $course->staff()->detach($user->getKey());

            activity('courses.staff')
                ->causedBy($removedBy)
                ->performedOn($course)
                ->withProperties([
                    'user_id' => $user->getKey(),
                    'role' => $staff->role,
                ])
                ->log('Course staff member removed');
        });
    }
}
