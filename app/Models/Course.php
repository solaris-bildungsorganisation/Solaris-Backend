<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Spatie\Translatable\HasTranslations;

class Course extends Model
{
    use HasFactory, HasTranslations, HasUuids, SoftDeletes;

    public array $translatable = ['description'];

    protected $fillable = [
        'name',
        'description',
        'language',
        'type',
        'delivery_mode',
        'level',
        'duration_hours',
        'starts_at',
        'ends_at',
        'organization_id',
        'country_id',
        'region_id',
        'status',
        'created_by',
    ];

    protected $hidden = [
        'id',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'duration_hours' => 'integer',
        ];
    }

    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
    public function staff(): BelongsToMany
    {
        return $this->belongsToMany(
            User::class,
            'course_staff',
            'course_id',
            'user_id'
        )->using(CourseStaff::class)
            ->withPivot(['role', 'assigned_by'])
            ->withTimestamps();
    }
}
