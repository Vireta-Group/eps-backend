<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Alumni\AlumniMentorshipService;
use App\Services\Alumni\AlumniNewsletterService;
use App\Services\Alumni\AlumniReunionService;
use App\Services\Alumni\AlumniStoryService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

#[Group('Alumni Management', description: 'Module 19 Phase 4: Public Alumni Engagement (no login required) - newsletter archive/tracking/sharing/unsubscribe, published reunions with approved photos/memories, published success stories with reactions/comments/shares, and public mentorship programs/mentor directory.', weight: 152)]
class PublicAlumniEngagementController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniNewsletterService $newsletters,
        protected AlumniReunionService $reunions,
        protected AlumniMentorshipService $mentorships,
        protected AlumniStoryService $stories
    ) {
    }

    public function meta(Request $request, string $tenant): JsonResponse
    {
        return $this->tenantAttempt($tenant, function (Tenant $school) {
            return [
                'school' => [
                    'id' => $school->id,
                    'name' => $school->name_en ?: $school->name_bn,
                    'name_bn' => $school->name_bn,
                    'slug' => $school->slug,
                    'logo_url' => $school->logo_url,
                ],
                'newsletters' => $this->newsletters->meta(),
                'reunions' => $this->reunions->meta(),
                'mentorship' => $this->mentorships->meta(),
                'stories' => $this->stories->meta(),
            ];
        });
    }

    // ===== Newsletters =====

    public function newsletters(Request $request, string $tenant): JsonResponse
    {
        return $this->tenantAttempt($tenant, function (Tenant $school) use ($request) {
            $filters = $request->only(['frequency', 'search']);

            return $this->newsletters->publicArchive(
                $school->id,
                $filters,
                $this->perPage($request)
            );
        });
    }

    public function newsletterShow(Request $request, string $tenant, string $newsletter): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->newsletters->publicShow(
            $school->id,
            $newsletter
        ));
    }

    public function newsletterTrackOpen(Request $request, string $tenant, string $newsletter): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->newsletters->trackOpen(
            $school->id,
            $newsletter,
            $request->all()
        ), 'Newsletter open tracked.');
    }

    public function newsletterTrackClick(Request $request, string $tenant, string $newsletter): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->newsletters->trackClick(
            $school->id,
            $newsletter,
            $request->all()
        ), 'Newsletter click tracked.');
    }

    public function newsletterShareLinks(Request $request, string $tenant, string $newsletter): JsonResponse
    {
        return $this->tenantAttempt($tenant, function (Tenant $school) use ($request, $newsletter) {
            $model = $this->newsletters->findPublicNewsletter($school->id, $newsletter);

            return $this->newsletters->shareLinks($model, $request->input('message'));
        });
    }

    public function newsletterShare(Request $request, string $tenant, string $newsletter): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->newsletters->share(
            $school->id,
            $newsletter,
            $request->all()
        ), 'Newsletter share recorded successfully.');
    }

    public function newsletterUnsubscribe(Request $request, string $tenant): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->newsletters->unsubscribe(
            $school->id,
            $request->all()
        ), 'Newsletter subscription updated.');
    }

    // ===== Reunions =====

    public function reunions(Request $request, string $tenant): JsonResponse
    {
        return $this->tenantAttempt($tenant, function (Tenant $school) use ($request) {
            $filters = $request->only(['reunion_type', 'batch_id', 'search', 'upcoming', 'past']);

            return $this->reunions->publicIndex(
                $school->id,
                $filters,
                $this->perPage($request)
            );
        });
    }

    public function reunionShow(Request $request, string $tenant, string $reunion): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->reunions->publicShow(
            $school->id,
            $reunion
        ));
    }

    public function reunionPhotos(Request $request, string $tenant, string $reunion): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->reunions->photos(
            $school->id,
            $reunion,
            true
        ));
    }

    public function reunionMemories(Request $request, string $tenant, string $reunion): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->reunions->memories(
            $school->id,
            $reunion,
            true
        ));
    }

    // ===== Success Stories =====

    public function storiesFeatured(Request $request, string $tenant): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->stories->featured(
            $school->id,
            max(1, min(30, (int) $request->input('limit', 10)))
        ));
    }

    public function storiesMostRead(Request $request, string $tenant): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->stories->mostRead(
            $school->id,
            max(1, min(30, (int) $request->input('limit', 10)))
        ));
    }

    public function stories(Request $request, string $tenant): JsonResponse
    {
        return $this->tenantAttempt($tenant, function (Tenant $school) use ($request) {
            $filters = $request->only(['industry', 'achievement_type', 'batch_year', 'country', 'is_featured', 'search']);

            return $this->stories->publicIndex(
                $school->id,
                $filters,
                $this->perPage($request)
            );
        });
    }

    public function storyShow(Request $request, string $tenant, string $story): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->stories->publicShow(
            $school->id,
            $story,
            $request->only(['visitor_token'])
        ));
    }

    public function storyReact(Request $request, string $tenant, string $story): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->stories->react(
            $school->id,
            $story,
            $request->all(),
            null
        ), 'Story reaction updated.');
    }

    public function storyComments(Request $request, string $tenant, string $story): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->stories->comments(
            $school->id,
            $story,
            $this->perPage($request),
            null
        ));
    }

    public function storyComment(Request $request, string $tenant, string $story): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->stories->comment(
            $school->id,
            $story,
            $request->all(),
            null
        ), 'Comment posted successfully.', 201);
    }

    public function storyShareLinks(Request $request, string $tenant, string $story): JsonResponse
    {
        return $this->tenantAttempt($tenant, function (Tenant $school) use ($request, $story) {
            $model = $this->stories->findPublishedStory($school->id, $story, false);

            return $this->stories->shareLinks($model, $request->input('message'));
        });
    }

    public function storyShare(Request $request, string $tenant, string $story): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->stories->share(
            $school->id,
            $story,
            $request->all(),
            null
        ), 'Story share recorded successfully.');
    }

    // ===== Mentorship =====

    public function mentorshipPrograms(Request $request, string $tenant): JsonResponse
    {
        return $this->tenantAttempt($tenant, function (Tenant $school) use ($request) {
            $filters = $request->only(['program_type', 'search']);

            return $this->mentorships->publicPrograms(
                $school->id,
                $filters,
                $this->perPage($request)
            );
        });
    }

    public function mentors(Request $request, string $tenant): JsonResponse
    {
        return $this->tenantAttempt($tenant, function (Tenant $school) use ($request) {
            $filters = $request->only(['program_id', 'industry', 'preferred_mentee', 'communication_preference', 'search']);

            return $this->mentorships->publicMentors(
                $school->id,
                $filters,
                $this->perPage($request)
            );
        });
    }

    public function mentorShow(Request $request, string $tenant, string $mentor): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->mentorships->publicMentorShow(
            $school->id,
            $mentor
        ));
    }

    protected function tenantAttempt(
        string $identifier,
        callable $callback,
        ?string $message = null,
        int $status = 200
    ): JsonResponse {
        $school = $this->resolvePublicTenant($identifier);
        if ($school instanceof JsonResponse) {
            return $school;
        }

        try {
            $data = $callback($school);
        } catch (ValidationException $e) {
            return $this->alumniError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return $this->success($data, $message, $status);
    }

    protected function resolvePublicTenant(string $identifier): Tenant|JsonResponse
    {
        $tenant = Tenant::query()
            ->where(function ($query) use ($identifier) {
                $query->where('slug', $identifier);
                if (Str::isUuid($identifier)) {
                    $query->orWhere('id', $identifier);
                }
            })
            ->first();

        if (! $tenant) {
            return $this->alumniError('School not found.', 404);
        }

        return $tenant;
    }
}
