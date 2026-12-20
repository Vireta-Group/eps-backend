<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesLibraryMember;
use App\Http\Controllers\Controller;
use App\Models\LibraryCard;
use App\Models\LibraryCardTemplate;
use App\Models\LibraryMember;
use App\Services\Library\LibraryCardService;
use App\Services\Library\LibraryMemberService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

#[Group('Library Management', description: 'Digital resources, online reading, digital borrowing, members, policies, cards and analytics.', weight: 115)]
class LibraryCardController extends Controller
{
    use ResolvesLibraryMember;

    public function __construct(
        protected LibraryCardService $cards,
        protected LibraryMemberService $members
    ) {}

    // ── Card Templates ──────────────────────────────────────────

    public function indexTemplates(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $templates = LibraryCardTemplate::where('tenant_id', $tenant->id)
            ->withCount('cards')
            ->when($request->query('is_active') !== null, fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $templates,
        ]);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;
        $validated = $request->validate($this->templateRules(true));

        $signaturePath = null;
        if ($request->hasFile('signature')) {
            $signaturePath = $this->storeSignature($request, $tenant->id);
        }

        $isDefault = (bool) ($validated['is_default'] ?? false);
        if ($isDefault) {
            LibraryCardTemplate::where('tenant_id', $tenant->id)->update(['is_default' => false]);
        }

        $template = LibraryCardTemplate::create([
            'tenant_id' => $tenant->id,
            'name' => $validated['name'],
            'front_layout' => $validated['front_layout'] ?? null,
            'back_layout' => $validated['back_layout'] ?? null,
            'signature_path' => $signaturePath,
            'is_default' => $isDefault,
            'is_active' => $validated['is_active'] ?? true,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Card template created.',
            'data' => $template,
        ], 201);
    }

    public function showTemplate(Request $request, LibraryCardTemplate $template): JsonResponse
    {
        $this->ensureLibraryTenant($request, $template->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $template->loadCount('cards'),
        ]);
    }

    public function updateTemplate(Request $request, LibraryCardTemplate $template): JsonResponse
    {
        $this->ensureLibraryTenant($request, $template->tenant_id);
        $validated = $request->validate($this->templateRules(false));

        $updates = [];
        foreach (['name', 'front_layout', 'back_layout', 'is_default', 'is_active'] as $field) {
            if (array_key_exists($field, $validated)) {
                $updates[$field] = $validated[$field];
            }
        }

        if ($request->hasFile('signature')) {
            $newSignature = $this->storeSignature($request, $template->tenant_id);
            $oldSignature = $template->signature_path;
            $updates['signature_path'] = $newSignature;
            if ($oldSignature) {
                try {
                    Storage::disk('public')->delete($oldSignature);
                } catch (\Throwable) {
                    // best-effort cleanup
                }
            }
        } elseif ($request->boolean('remove_signature')) {
            if ($template->signature_path) {
                try {
                    Storage::disk('public')->delete($template->signature_path);
                } catch (\Throwable) {
                    // best-effort cleanup
                }
            }
            $updates['signature_path'] = null;
        }

        if (! empty($updates['is_default'])) {
            LibraryCardTemplate::where('tenant_id', $template->tenant_id)
                ->where('id', '!=', $template->id)
                ->update(['is_default' => false]);
        }

        $template->update($updates);

        return response()->json([
            'status' => 'success',
            'message' => 'Card template updated.',
            'data' => $template->fresh()->loadCount('cards'),
        ]);
    }

    public function deleteTemplate(Request $request, LibraryCardTemplate $template): JsonResponse
    {
        $this->ensureLibraryTenant($request, $template->tenant_id);

        if ($template->signature_path) {
            try {
                Storage::disk('public')->delete($template->signature_path);
            } catch (\Throwable) {
                // best-effort cleanup
            }
        }

        $template->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Card template deleted.',
        ]);
    }

    public function setDefaultTemplate(Request $request, LibraryCardTemplate $template): JsonResponse
    {
        $this->ensureLibraryTenant($request, $template->tenant_id);

        LibraryCardTemplate::where('tenant_id', $template->tenant_id)->update(['is_default' => false]);
        $template->update(['is_default' => true, 'is_active' => true]);

        return response()->json([
            'status' => 'success',
            'message' => 'Default card template updated.',
            'data' => $template->fresh(),
        ]);
    }

    private function templateRules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'max:150'],
            'front_layout' => ['sometimes', 'nullable', 'array'],
            'back_layout' => ['sometimes', 'nullable', 'array'],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'remove_signature' => ['sometimes', 'boolean'],
            'signature' => ['sometimes', 'nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ];
    }

    private function storeSignature(Request $request, string $tenantId): string
    {
        $file = $request->file('signature');
        $ext = strtolower($file->getClientOriginalExtension());
        $filename = 'signature_'.Str::uuid()->toString().'.'.$ext;

        return $file->storeAs("library/{$tenantId}/card-signatures", $filename, 'public');
    }

    // ── Cards (issue / reissue / lost / invalidate / data) ──────

    public function indexCards(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $query = LibraryCard::where('tenant_id', $tenant->id)
            ->with([
                'member:id,member_id,member_type,name_bn,name_en,photo_path,class_id,section_id,status',
                'template:id,name,is_default',
            ]);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($templateId = $request->query('template_id')) {
            $query->where('template_id', $templateId);
        }
        if ($memberIdentifier = $request->query('member_id')) {
            $member = $this->members->findByIdentifier($tenant->id, (string) $memberIdentifier);
            $query->where('member_id', $member?->id ?? $memberIdentifier);
        }
        if ($search = $request->query('search')) {
            $like = "%{$search}%";
            $query->where(function ($q) use ($like) {
                $q->where('card_number', 'ilike', $like)
                    ->orWhere('barcode', 'ilike', $like)
                    ->orWhere('qr_code', 'ilike', $like);
            });
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->orderByDesc('created_at')->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    public function memberCards(Request $request, LibraryMember $member): JsonResponse
    {
        $this->ensureLibraryTenant($request, $member->tenant_id);

        $cards = LibraryCard::where('member_id', $member->id)
            ->with('template:id,name,is_default')
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'member' => $member->only(['id', 'member_id', 'member_type', 'name_bn', 'name_en', 'status']),
                'active_card' => $cards->firstWhere('status', LibraryCard::STATUS_ACTIVE),
                'cards' => $cards,
            ],
        ]);
    }

    public function issueCard(Request $request, LibraryMember $member): JsonResponse
    {
        $this->ensureLibraryTenant($request, $member->tenant_id);

        if ($member->cards()->where('status', LibraryCard::STATUS_ACTIVE)->exists()) {
            return $this->libraryError('Member already has an active library card. Use reissue for a lost or damaged card.', 422);
        }

        $validated = $request->validate([
            'template_id' => ['sometimes', 'nullable', 'uuid'],
            'expiry_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:today'],
        ]);

        if (! empty($validated['template_id'])) {
            $exists = LibraryCardTemplate::where('tenant_id', $member->tenant_id)->where('id', $validated['template_id'])->exists();
            if (! $exists) {
                return $this->libraryError('Card template not found for this tenant.', 422);
            }
        }

        try {
            $card = $this->cards->issue($member, $validated['template_id'] ?? null, $validated['expiry_date'] ?? null, $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Library card issued.',
            'data' => $card,
        ], 201);
    }

    public function reissueCard(Request $request, LibraryCard $card): JsonResponse
    {
        $this->ensureLibraryTenant($request, $card->tenant_id);

        if ($card->status === LibraryCard::STATUS_REISSUED) {
            return $this->libraryError('This card has already been reissued.', 422);
        }

        $otherActive = LibraryCard::where('member_id', $card->member_id)
            ->where('id', '!=', $card->id)
            ->where('status', LibraryCard::STATUS_ACTIVE)
            ->exists();
        if ($otherActive) {
            return $this->libraryError('Member already has an active card. Reissue that card instead.', 422);
        }

        $validated = $request->validate([
            'reissue_fee' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'template_id' => ['sometimes', 'nullable', 'uuid'],
            'expiry_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:today'],
        ]);

        if (! empty($validated['template_id'])) {
            $exists = LibraryCardTemplate::where('tenant_id', $card->tenant_id)->where('id', $validated['template_id'])->exists();
            if (! $exists) {
                return $this->libraryError('Card template not found for this tenant.', 422);
            }
        }

        try {
            $newCard = $this->cards->reissue(
                $card,
                isset($validated['reissue_fee']) ? (float) $validated['reissue_fee'] : null,
                $validated['reason'] ?? null,
                $validated['template_id'] ?? null,
                $request->user()->id,
                $validated['expiry_date'] ?? null
            );
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Card reissued. Previous card is now invalid.',
            'data' => [
                'new_card' => $newCard,
                'invalidated_card' => $card->fresh(),
                'reissue_fee' => $newCard->reissue_fee,
            ],
        ], 201);
    }

    public function markCardLost(Request $request, LibraryCard $card): JsonResponse
    {
        $this->ensureLibraryTenant($request, $card->tenant_id);

        $validated = $request->validate([
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $card = $this->cards->markLost($card, $validated['reason'] ?? null);

        return response()->json([
            'status' => 'success',
            'message' => 'Card marked as lost and invalidated.',
            'data' => $card,
        ]);
    }

    public function invalidateCard(Request $request, LibraryCard $card): JsonResponse
    {
        $this->ensureLibraryTenant($request, $card->tenant_id);
        $card = $this->cards->invalidate($card);

        return response()->json([
            'status' => 'success',
            'message' => 'Card invalidated.',
            'data' => $card,
        ]);
    }

    public function cardPrintData(Request $request, LibraryCard $card): JsonResponse
    {
        $this->ensureLibraryTenant($request, $card->tenant_id);

        $data = $this->cards->buildCardData($card);
        $data['print'] = [
            'supported' => true,
            'front_layout' => $data['template']['front_layout'] ?? null,
            'back_layout' => $data['template']['back_layout'] ?? null,
            'card_size' => $data['card_size'],
        ];

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function digitalCard(Request $request, LibraryCard $card): JsonResponse
    {
        $this->ensureLibraryTenant($request, $card->tenant_id);

        $data = $this->cards->buildCardData($card);
        $data['digital_card'] = true;

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function cardHistory(Request $request, LibraryCard $card): JsonResponse
    {
        $this->ensureLibraryTenant($request, $card->tenant_id);

        $cards = LibraryCard::where('member_id', $card->member_id)
            ->with('template:id,name')
            ->orderBy('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $cards,
        ]);
    }

    public function scanCard(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'code' => ['required_without:card_code', 'string', 'max:120'],
            'card_code' => ['required_without:code', 'string', 'max:120'],
        ]);

        $code = trim((string) ($validated['code'] ?? $validated['card_code']));
        $card = $this->cards->findCardByCode($tenant->id, $code);

        if (! $card) {
            return $this->libraryError('Library card not found.', 404);
        }

        $card->loadMissing('member');
        $valid = $card->isCurrentlyValid();
        $reason = null;
        if ($card->status !== LibraryCard::STATUS_ACTIVE) {
            $reason = 'Card status is '.$card->status.'.';
        } elseif ($card->expiry_date && $card->expiry_date->copy()->endOfDay()->isPast()) {
            $reason = 'Card expired on '.$card->expiry_date->toDateString().'.';
        }

        $member = $card->member;

        return response()->json([
            'status' => 'success',
            'data' => [
                'valid' => $valid,
                'reason' => $reason,
                'card' => $card,
                'card_data' => $this->cards->buildCardData($card),
                'member' => $member ? [
                    'id' => $member->id,
                    'member_id' => $member->member_id,
                    'member_type' => $member->member_type,
                    'name_bn' => $member->name_bn,
                    'name_en' => $member->name_en,
                    'photo_path' => $member->photo_path,
                    'class_id' => $member->class_id,
                    'section_id' => $member->section_id,
                    'roll_number' => $member->roll_number,
                    'department' => $member->department,
                    'status' => $member->status,
                    'membership_expiry_date' => $member->membership_expiry_date?->toDateString(),
                    'limits' => $this->members->limitsSummary($member),
                ] : null,
            ],
        ]);
    }
}
