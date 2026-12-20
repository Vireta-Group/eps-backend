<?php

namespace App\Services\Library;

use App\Models\LibraryCard;
use App\Models\LibraryCardTemplate;
use App\Models\LibraryMember;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

class LibraryCardService
{
    /**
     * Issue a new active library card for a member.
     */
    public function issue(
        LibraryMember $member,
        ?string $templateId = null,
        ?string $expiryDate = null,
        ?string $issuedBy = null
    ): LibraryCard {
        $existing = LibraryCard::where('member_id', $member->id)
            ->where('status', LibraryCard::STATUS_ACTIVE)
            ->first();

        if ($existing) {
            return $existing;
        }

        $template = $this->resolveTemplate($member->tenant_id, $templateId);
        $cardNumber = LibraryCard::generateCardNumber($member->tenant_id, $member->member_type);

        $expiry = $expiryDate;
        if (! $expiry && $member->membership_expiry_date && ! $member->membership_expiry_date->copy()->endOfDay()->isPast()) {
            $expiry = $member->membership_expiry_date->toDateString();
        }

        return LibraryCard::create([
            'tenant_id' => $member->tenant_id,
            'member_id' => $member->id,
            'template_id' => $template?->id,
            'card_number' => $cardNumber,
            'barcode' => $cardNumber,
            'qr_code' => LibraryCard::generateQrToken($member->tenant_id),
            'issue_date' => now()->toDateString(),
            'expiry_date' => $expiry,
            'status' => LibraryCard::STATUS_ACTIVE,
            'issued_by' => $issuedBy,
        ]);
    }

    /**
     * Reissue a card: old card is automatically invalidated and history is
     * preserved via reissued_from_card_id chain.
     */
    public function reissue(
        LibraryCard $oldCard,
        ?float $reissueFee = null,
        ?string $reason = null,
        ?string $templateId = null,
        ?string $issuedBy = null,
        ?string $expiryDate = null
    ): LibraryCard {
        if ($oldCard->status === LibraryCard::STATUS_REISSUED) {
            throw new InvalidArgumentException('This card has already been reissued.');
        }

        return DB::transaction(function () use ($oldCard, $reissueFee, $reason, $templateId, $issuedBy, $expiryDate) {
            $oldCard->update([
                'status' => LibraryCard::STATUS_REISSUED,
                'invalidated_at' => now(),
                'reissued_at' => now(),
            ]);

            $member = LibraryMember::findOrFail($oldCard->member_id);
            $template = $templateId
                ? $this->resolveTemplate($member->tenant_id, $templateId)
                : ($oldCard->template_id ? LibraryCardTemplate::find($oldCard->template_id) : $this->resolveTemplate($member->tenant_id));
            $cardNumber = LibraryCard::generateCardNumber($member->tenant_id, $member->member_type);

            $expiry = $expiryDate ?: ($oldCard->expiry_date && ! $oldCard->expiry_date->copy()->endOfDay()->isPast()
                ? $oldCard->expiry_date->toDateString()
                : ($member->membership_expiry_date && ! $member->membership_expiry_date->copy()->endOfDay()->isPast()
                    ? $member->membership_expiry_date->toDateString()
                    : null));

            return LibraryCard::create([
                'tenant_id' => $member->tenant_id,
                'member_id' => $member->id,
                'template_id' => $template?->id,
                'card_number' => $cardNumber,
                'barcode' => $cardNumber,
                'qr_code' => LibraryCard::generateQrToken($member->tenant_id),
                'issue_date' => now()->toDateString(),
                'expiry_date' => $expiry,
                'status' => LibraryCard::STATUS_ACTIVE,
                'reissue_fee' => $reissueFee,
                'reissued_from_card_id' => $oldCard->id,
                'reissue_reason' => $reason,
                'reissued_at' => now(),
                'issued_by' => $issuedBy,
            ]);
        });
    }

    public function markLost(LibraryCard $card, ?string $reason = null): LibraryCard
    {
        if ($card->status === LibraryCard::STATUS_ACTIVE) {
            $card->update([
                'status' => LibraryCard::STATUS_LOST,
                'invalidated_at' => now(),
                'reissue_reason' => $reason ?: $card->reissue_reason,
            ]);
        }

        return $card->fresh();
    }

    public function invalidate(LibraryCard $card, string $status = LibraryCard::STATUS_INVALID): LibraryCard
    {
        if ($card->status === LibraryCard::STATUS_ACTIVE) {
            $card->update([
                'status' => $status,
                'invalidated_at' => now(),
            ]);
        }

        return $card->fresh();
    }

    /**
     * Card data for print (front/back) and digital card in app.
     */
    public function buildCardData(LibraryCard $card): array
    {
        $card->loadMissing(['member.schoolClass', 'member.section', 'member.tenant', 'template', 'reissuedFrom']);

        $member = $card->member;
        $tenant = $member?->tenant;
        $template = $card->template;

        $qrPayload = [
            'type' => 'library_member_card',
            'tenant_id' => $card->tenant_id,
            'card_number' => $card->card_number,
            'barcode' => $card->barcode,
            'qr_code' => $card->qr_code,
            'member_id' => $member?->member_id,
            'member_uuid' => $member?->id,
        ];

        return [
            'card_size' => [
                'width_mm' => LibraryCardTemplate::CARD_WIDTH_MM,
                'height_mm' => LibraryCardTemplate::CARD_HEIGHT_MM,
                'orientation' => 'landscape',
            ],
            'school' => [
                'name_bn' => $tenant?->name_bn,
                'name_en' => $tenant?->name_en,
                'logo_url' => $tenant?->logo_url,
            ],
            'member' => [
                'id' => $member?->id,
                'member_id' => $member?->member_id,
                'member_type' => $member?->member_type,
                'name_bn' => $member?->name_bn,
                'name_en' => $member?->name_en,
                'photo_url' => $this->mediaUrl($member?->photo_path),
                'class_id' => $member?->class_id,
                'class_name' => $member?->schoolClass?->class_name,
                'class_name_bn' => $member?->schoolClass?->class_name_bn,
                'section_id' => $member?->section_id,
                'section_name' => $member?->section?->section_name,
                'section_name_bn' => $member?->section?->section_name_bn,
                'roll_number' => $member?->roll_number,
                'department' => $member?->department,
                'status' => $member?->status,
                'membership_expiry_date' => $member?->membership_expiry_date?->toDateString(),
            ],
            'card' => [
                'id' => $card->id,
                'card_number' => $card->card_number,
                'barcode' => $card->barcode,
                'qr_code' => $card->qr_code,
                'qr_payload' => $qrPayload,
                'issue_date' => $card->issue_date?->toDateString(),
                'expiry_date' => $card->expiry_date?->toDateString(),
                'status' => $card->status,
                'is_valid' => $card->isCurrentlyValid(),
                'invalidated_at' => $card->invalidated_at?->toIso8601String(),
                'reissue_fee' => $card->reissue_fee,
                'reissue_reason' => $card->reissue_reason,
                'reissued_from_card_id' => $card->reissued_from_card_id,
                'reissued_at' => $card->reissued_at?->toIso8601String(),
            ],
            'template' => $template ? [
                'id' => $template->id,
                'name' => $template->name,
                'front_layout' => $template->front_layout,
                'back_layout' => $template->back_layout,
            ] : null,
            'librarian_signature_url' => $this->mediaUrl($template?->signature_path),
        ];
    }

    public function findCardByCode(string $tenantId, string $code): ?LibraryCard
    {
        return LibraryCard::where('tenant_id', $tenantId)
            ->where(function ($q) use ($code) {
                $q->where('card_number', $code)
                    ->orWhere('barcode', $code)
                    ->orWhere('qr_code', $code);
            })
            ->latest('created_at')
            ->first();
    }

    private function resolveTemplate(string $tenantId, ?string $templateId = null): ?LibraryCardTemplate
    {
        if ($templateId) {
            $template = LibraryCardTemplate::where('tenant_id', $tenantId)->find($templateId);
            if (! $template) {
                throw new InvalidArgumentException('Card template not found.');
            }

            return $template;
        }

        return LibraryCardTemplate::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderByDesc('created_at')
            ->first();
    }

    private function mediaUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }
        if (Str::startsWith($path, ['http://', 'https://', '/'])) {
            return $path;
        }

        return Storage::disk('public')->url($path);
    }
}
