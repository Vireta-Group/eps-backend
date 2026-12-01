<?php

namespace App\Services\Fee;

use App\Models\FeeHead;
use App\Models\FeeStructureItem;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class FeeStructureService
{
    /**
     * Load structure items (with heads) effective for the given month.
     * Mid-year fee changes (effective_date) only apply from their month onward.
     *
     * @return Collection<int, array>
     */
    public static function resolveItems(string $tenantId, string $structureId, int $year, int $month): Collection
    {
        $monthEnd = Carbon::create($year, $month, 1)->endOfMonth()->toDateString();

        return FeeStructureItem::where('tenant_id', $tenantId)
            ->where('fee_structure_id', $structureId)
            ->where(function ($q) use ($monthEnd) {
                $q->whereNull('effective_date')->orWhereDate('effective_date', '<=', $monthEnd);
            })
            ->with('feeHead')
            ->get()
            ->filter(fn ($item) => $item->feeHead && $item->feeHead->is_active)
            ->map(fn ($item) => self::toArray($item))
            ->values();
    }

    /**
     * Resolve the applicable item per fee head for a class/section/shift.
     * Section rate overrides class rate; class+shift overrides class; class overrides generic.
     *
     * @return Collection<int, array>
     */
    public static function resolveApplicable(Collection $items, ?string $classId, ?string $sectionId, ?string $shift): Collection
    {
        $grouped = $items->groupBy('head_id');

        return $grouped->map(function ($group) use ($classId, $sectionId, $shift) {
            $candidates = $group->filter(function ($item) use ($classId, $sectionId, $shift) {
                if ($item['class_id'] !== null && $item['class_id'] !== $classId) {
                    return false;
                }

                if ($item['section_id'] !== null && $item['section_id'] !== $sectionId) {
                    return false;
                }

                if ($item['shift'] !== null && $shift !== null && $item['shift'] !== $shift) {
                    return false;
                }

                return true;
            });

            if ($candidates->isEmpty()) {
                return null;
            }

            // Most specific wins: section > class+shift > class > generic
            return $candidates->sortByDesc(fn ($item) => self::specificity($item))->first();
        })->filter()->values();
    }

    protected static function specificity(array $item): int
    {
        $score = 0;

        if ($item['section_id'] !== null) {
            $score += 4;
        }

        if ($item['class_id'] !== null) {
            $score += 2;
        }

        if ($item['shift'] !== null) {
            $score += 1;
        }

        return $score;
    }

    /**
     * @return array{item_id: string, head_id: string, head: FeeHead, head_type: string, frequency: string, class_id: ?string, section_id: ?string, section_name: ?string, shift: ?string, room_type: ?string, meal_plan: ?string, amount: float, effective_date: ?string, applies_to_existing: bool}
     */
    protected static function toArray(FeeStructureItem $item): array
    {
        return [
            'item_id' => $item->id,
            'head_id' => $item->fee_head_id,
            'head' => $item->feeHead,
            'head_type' => $item->feeHead->head_type,
            'frequency' => $item->feeHead->frequency,
            'class_id' => $item->school_class_id,
            'section_id' => $item->school_section_id,
            'section_name' => $item->schoolSection?->section_name,
            'shift' => $item->shift,
            'room_type' => $item->room_type,
            'meal_plan' => $item->meal_plan,
            'amount' => (float) $item->amount,
            'effective_date' => $item->effective_date?->toDateString(),
            'applies_to_existing' => (bool) $item->applies_to_existing,
        ];
    }
}
