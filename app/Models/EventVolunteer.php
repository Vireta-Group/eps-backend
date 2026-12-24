<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventVolunteer extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_volunteers';

    protected $fillable = [
        'tenant_id',
        'user_id',
        'student_id',
        'name',
        'email',
        'phone',
        'photo_url',
        'volunteer_code',
        'qr_code',
        'barcode',
        'first_volunteered_at',
        'last_volunteered_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'first_volunteered_at' => 'datetime',
            'last_volunteered_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(EventVolunteerApplication::class, 'volunteer_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(EventVolunteerAssignment::class, 'volunteer_id');
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(EventVolunteerAttendance::class, 'volunteer_id');
    }

    public function ratings(): HasMany
    {
        return $this->hasMany(EventVolunteerRating::class, 'volunteer_id');
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(EventVolunteerCertificate::class, 'volunteer_id');
    }
}
