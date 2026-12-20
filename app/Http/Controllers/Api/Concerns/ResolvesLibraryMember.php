<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\LibraryMember;
use App\Services\Library\LibraryMemberService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

trait ResolvesLibraryMember
{
    /**
     * @return array{member: ?LibraryMember, error: ?string, status: int}
     */
    protected function resolveMemberContext(Request $request, LibraryMemberService $members): array
    {
        $user = $request->user();
        $identifier = $request->input('member_id') ?? $request->query('member_id');

        if ($identifier !== null && $identifier !== '') {
            $member = $members->findByIdentifier($user->tenant_id, (string) $identifier);
            if (! $member) {
                return ['member' => null, 'error' => 'Library member not found.', 'status' => 404];
            }
            if (! $members->canActOnBehalf($user)) {
                $self = $members->resolveMemberForUser($user);
                if (! $self || $self->id !== $member->id) {
                    return ['member' => null, 'error' => 'You are not allowed to act on behalf of this member.', 'status' => 403];
                }
            }

            return ['member' => $member, 'error' => null, 'status' => 200];
        }

        $member = $members->resolveMemberForUser($user);
        if (! $member) {
            return [
                'member' => null,
                'error' => 'No library member profile is linked to this account. Provide member_id or link a student/teacher/staff profile.',
                'status' => 422,
            ];
        }

        return ['member' => $member, 'error' => null, 'status' => 200];
    }

    protected function libraryError(string $message, int $status = 422, array $extra = []): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => $message,
        ] + $extra, $status);
    }

    protected function ensureLibraryTenant(Request $request, string $tenantId): void
    {
        if ($request->user()->tenant_id !== $tenantId) {
            abort(404);
        }
    }
}
