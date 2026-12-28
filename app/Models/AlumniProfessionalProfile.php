<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniProfessionalProfile extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_professional_profiles';

    public const EMPLOYMENT_EMPLOYED = 'employed';

    public const EMPLOYMENT_SELF_EMPLOYED = 'self_employed';

    public const EMPLOYMENT_STUDENT = 'student';

    public const EMPLOYMENT_UNEMPLOYED = 'unemployed';

    public const EMPLOYMENT_RETIRED = 'retired';

    public const EMPLOYMENT_NOT_LOOKING = 'not_looking';

    public const EMPLOYMENT_STATUSES = [
        self::EMPLOYMENT_EMPLOYED => 'Employed',
        self::EMPLOYMENT_SELF_EMPLOYED => 'Self-employed',
        self::EMPLOYMENT_STUDENT => 'Student',
        self::EMPLOYMENT_UNEMPLOYED => 'Unemployed',
        self::EMPLOYMENT_RETIRED => 'Retired',
        self::EMPLOYMENT_NOT_LOOKING => 'Not Looking',
    ];

    public const INDUSTRIES = [
        'government_service' => 'Government Service',
        'private_sector' => 'Private Sector',
        'ngo_development' => 'NGO/Development',
        'military_defense' => 'Military/Defense',
        'education' => 'Education',
        'healthcare' => 'Healthcare',
        'engineering_technology' => 'Engineering/Technology',
        'business_entrepreneurship' => 'Business/Entrepreneurship',
        'media_journalism' => 'Media/Journalism',
        'law_legal' => 'Law/Legal',
        'arts_culture' => 'Arts/Culture',
        'agriculture' => 'Agriculture',
        'custom' => 'Custom',
    ];

    protected $fillable = [
        'tenant_id',
        'alumni_id',
        'employment_status',
        'current_organization',
        'current_designation',
        'industry',
        'industry_custom',
        'department_division',
        'job_start_date',
        'work_city',
        'work_country',
        'work_email',
        'linkedin_url',
        'higher_ed_institution',
        'higher_ed_program',
        'higher_ed_degree',
        'higher_ed_expected_graduation_year',
        'higher_ed_location',
        'professional_skills',
        'expertise_areas',
        'languages_known',
        'certifications',
        'publications',
        'patents',
        'mentor_available',
        'metadata',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'job_start_date' => 'date:Y-m-d',
            'higher_ed_expected_graduation_year' => 'integer',
            'professional_skills' => 'array',
            'expertise_areas' => 'array',
            'languages_known' => 'array',
            'certifications' => 'array',
            'publications' => 'array',
            'patents' => 'array',
            'mentor_available' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function alumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'alumni_id');
    }
}
