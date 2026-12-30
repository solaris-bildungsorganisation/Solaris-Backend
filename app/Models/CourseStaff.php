<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;

class CourseStaff extends Pivot
{
    protected $table = 'course_staff';

    public $incrementing = false;

    protected $primaryKey = null;

    protected $fillable = [
        'course_id',
        'user_id',
        'role',
        'assigned_by',
    ];
    public function staff(): BelongsToMany
    {
        return $this->belongsToMany(
            User::class,
            'course_staff',
            'course_id',
            'user_id'
        )
            ->using(CourseStaff::class)
            ->withPivot(['role', 'assigned_by'])
            ->withTimestamps();
    }
}
