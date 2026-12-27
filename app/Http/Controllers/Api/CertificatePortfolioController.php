<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Models\CertificatePortfolio;
use App\Services\Certificate\CertificatePortfolioService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Certificate Management', description: 'Module 18 Phase 4: Digital Certificate Portfolio - provision and sync holder portfolios from issued certificates, profile/share settings, public link, password-protected private link, share links and print-ready PDF export.', weight: 133)]
class CertificatePortfolioController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificatePortfolioService $portfolios
    ) {
    }

    protected function listRules(): array
    {
        return [
            'holder_type' => ['sometimes', 'nullable', Rule::in(array_keys(CertificatePortfolio::HOLDER_TYPES))],
            'public_enabled' => ['sometimes', 'nullable', 'boolean'],
            'private_enabled' => ['sometimes', 'nullable', 'boolean'],
            'is_active' => ['sometimes', 'nullable', 'boolean'],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'class_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->portfolios->meta($request->user()->tenant_id));
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->listRules());
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return $this->attempt(fn () => $this->portfolios->portfoliosIndex(
            $request->user()->tenant_id,
            $validated,
            $perPage
        ));
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'holder_type' => ['required', Rule::in(array_keys(CertificatePortfolio::HOLDER_TYPES))],
            'holder_id' => ['nullable', 'required_without:holder_code', 'string', 'max:100'],
            'holder_code' => ['nullable', 'required_without:holder_id', 'string', 'max:100'],
            'headline' => ['sometimes', 'nullable', 'string', 'max:200'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:150'],
            'settings' => ['sometimes', 'nullable', 'array'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return $this->attempt(
            fn () => $this->portfolios->store($request->user()->tenant_id, $validated, $request->user()),
            'Portfolio synced from issued certificates.',
            201
        );
    }

    public function syncAll(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->portfolios->syncAll($request->user()->tenant_id, $request->user()),
            'Digital portfolios synchronized for all certificate holders.'
        );
    }

    public function show(Request $request, string $portfolio): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(function () use ($request, $portfolio) {
            $model = $this->portfolios->findPortfolio($request->user()->tenant_id, $portfolio);

            return $this->portfolios->portfolioPayload($model, true);
        });
    }

    public function update(Request $request, string $portfolio): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'headline' => ['sometimes', 'nullable', 'string', 'max:200'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:150'],
            'is_active' => ['sometimes', 'boolean'],
            'settings' => ['sometimes', 'nullable', 'array'],
            'holder_email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'holder_phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'holder_photo_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'change_notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        return $this->attempt(
            fn () => $this->portfolios->update($request->user()->tenant_id, $portfolio, $validated, $request->user()),
            'Portfolio updated.'
        );
    }

    public function syncPortfolio(Request $request, string $portfolio): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->portfolios->syncPortfolio($request->user()->tenant_id, $portfolio, $request->user()),
            'Portfolio synced.'
        );
    }

    public function exportPdf(Request $request, string $portfolio): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->portfolios->exportPdf($request->user()->tenant_id, $portfolio, $request->user()),
            'Portfolio PDF ready for print/export.'
        );
    }

    public function setPublic(Request $request, string $portfolio): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        return $this->attempt(
            fn () => $this->portfolios->setPublic(
                $request->user()->tenant_id,
                $portfolio,
                (bool) $validated['enabled'],
                $request->user()
            ),
            (bool) $validated['enabled'] ? 'Public portfolio link enabled.' : 'Public portfolio link disabled.'
        );
    }

    public function privateUpdate(Request $request, string $portfolio): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'password' => ['sometimes', 'nullable', 'string', 'min:6', 'max:128'],
            'regenerate_token' => ['sometimes', 'boolean'],
        ]);

        return $this->attempt(
            fn () => $this->portfolios->privateUpdate(
                $request->user()->tenant_id,
                $portfolio,
                $validated,
                $request->user()
            ),
            'Private portfolio settings updated.'
        );
    }

    public function privateDisable(Request $request, string $portfolio): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->portfolios->privateUpdate(
                $request->user()->tenant_id,
                $portfolio,
                ['enabled' => false],
                $request->user()
            ),
            'Private portfolio link disabled.'
        );
    }

    public function shareLinks(Request $request, string $portfolio): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->portfolios->shareLinks($request->user()->tenant_id, $portfolio)
        );
    }
}
