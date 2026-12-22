<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventChecklistTemplate extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_checklist_templates';

    public const TYPES = ['pre_event', 'event_day', 'post_event', 'custom'];

    protected $fillable = [
        'tenant_id',
        'name',
        'checklist_type',
        'description',
        'items',
        'is_system',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'is_system' => 'boolean',
        ];
    }

    public function checklists(): HasMany
    {
        return $this->hasMany(EventChecklist::class, 'template_id');
    }
}
