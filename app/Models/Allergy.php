<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Allergy extends Model
{
    use HasFactory, HasUuids;

    public const ALLERGEN_CATEGORIES = [
        'food' => 'Food',
        'medicine' => 'Medicine',
        'environmental' => 'Environmental',
        'contact' => 'Contact',
    ];

    public const ALLERGEN_SUBTYPES = [
        'food' => ['Nuts (Peanuts, Tree Nuts)', 'Dairy (Milk, Cheese)', 'Eggs', 'Seafood (Fish, Shellfish)', 'Wheat/Gluten', 'Soy', 'Sesame', 'Fruits', 'Custom Food'],
        'medicine' => ['Penicillin', 'Aspirin', 'Sulfa Drugs', 'NSAIDs', 'Custom Medicine'],
        'environmental' => ['Dust', 'Pollen', 'Mold', 'Animal Dander', 'Insect Sting'],
        'contact' => ['Latex', 'Metals', 'Chemical', 'Cosmetics'],
    ];

    public const REACTION_TYPES = [
        'mild' => 'Mild (Rash, Itching)',
        'moderate' => 'Moderate (Hives, Vomiting)',
        'severe' => 'Severe (Anaphylaxis)',
    ];

    public const ACTION_OPTIONS = [
        'avoid_allergen' => 'Avoid Allergen',
        'antihistamine_available' => 'Antihistamine Available',
        'epinephrine_required' => 'Epinephrine Required (EpiPen)',
    ];

    protected $fillable = [
        'tenant_id',
        'student_id',
        'allergy_name',
        'allergy_type',
        'severity',
        'reaction',
        'notes',
        'is_active',
        'allergen_category',
        'allergen_subtype',
        'reaction_type',
        'symptoms',
        'actions',
        'antihistamine_available',
        'epinephrine_required',
        'epipen_available',
        'epipen_location',
        'last_reaction_date',
        'document_url',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_demo' => 'boolean',
            'actions' => 'array',
            'antihistamine_available' => 'boolean',
            'epinephrine_required' => 'boolean',
            'epipen_available' => 'boolean',
            'last_reaction_date' => 'date:Y-m-d',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
