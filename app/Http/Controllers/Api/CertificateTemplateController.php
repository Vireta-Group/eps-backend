<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Models\CertificateTemplate;
use App\Services\Certificate\CertificateTemplateService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Certificate Management', description: 'Module 18 Phase 1: Certificate Template Management - visual drag-and-drop design data with canvas sizes, background styles, layered elements (text, image, shape, signature, QR, barcode, table, decoration), typography, multilingual/bilingual layouts, asset defaults, version snapshot history, side-by-side comparison, rollback, live/print/batch preview and test certificate generation.')]
class CertificateTemplateController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificateTemplateService $templates
    ) {
    }

    protected function templateRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'certificate_type_id' => ['sometimes', 'nullable', 'uuid'],
            'name' => [$required, 'required', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string'],
            'canvas_size' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateTemplate::CANVAS_SIZES))],
            'width_mm' => ['sometimes', 'nullable', 'numeric', 'min:20', 'max:2000'],
            'height_mm' => ['sometimes', 'nullable', 'numeric', 'min:20', 'max:2000'],
            'background_type' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateTemplate::BACKGROUND_TYPES))],
            'background_color' => ['sometimes', 'nullable', 'string', 'max:20'],
            'background_gradient' => ['sometimes', 'nullable', 'array'],
            'background_gradient.type' => ['sometimes', 'nullable', Rule::in(['linear', 'radial'])],
            'background_gradient.angle' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:360'],
            'background_gradient.colors' => ['sometimes', 'nullable', 'array', 'min:2', 'max:8'],
            'background_gradient.colors.*' => ['string', 'max:30'],
            'background_pattern' => ['sometimes', 'nullable', 'string', 'max:80'],
            'background_image_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'background_opacity' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'default_language' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateTemplate::LANGUAGES))],
            'languages' => ['sometimes', 'nullable', 'array'],
            'languages.*' => [Rule::in(array_keys(CertificateTemplate::LANGUAGES))],
            'is_bilingual' => ['sometimes', 'nullable', 'boolean'],
            'bilingual_layout' => ['sometimes', 'nullable', 'array'],
            'bilingual_layout.left_language' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateTemplate::LANGUAGES))],
            'bilingual_layout.right_language' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateTemplate::LANGUAGES))],
            'bilingual_layout.divider' => ['sometimes', 'nullable', 'boolean'],
            'bilingual_layout.column_gap_mm' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'settings' => ['sometimes', 'nullable', 'array'],
            'elements' => ['sometimes', 'nullable', 'array', 'max:200'],
            'elements.*' => ['array'],
            'elements.*.element_key' => ['sometimes', 'nullable', 'string', 'max:80'],
            'elements.*.name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'elements.*.type' => ['required', Rule::in(array_keys(CertificateTemplate::ELEMENT_TYPES))],
            'elements.*.layer' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateTemplate::LAYERS))],
            'elements.*.x' => ['sometimes', 'nullable', 'numeric', 'min:-500', 'max:3000'],
            'elements.*.y' => ['sometimes', 'nullable', 'numeric', 'min:-500', 'max:3000'],
            'elements.*.width' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:3000'],
            'elements.*.height' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:3000'],
            'elements.*.rotation' => ['sometimes', 'nullable', 'numeric', 'min:-360', 'max:360'],
            'elements.*.opacity' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'elements.*.z_index' => ['sometimes', 'nullable', 'integer', 'min:-100', 'max:1000'],
            'elements.*.locked' => ['sometimes', 'nullable', 'boolean'],
            'elements.*.visible' => ['sometimes', 'nullable', 'boolean'],
            'elements.*.content' => ['sometimes', 'nullable', 'string'],
            'elements.*.content_translations' => ['sometimes', 'nullable', 'array'],
            'elements.*.content_translations.*' => ['sometimes', 'nullable', 'string'],
            'elements.*.font_family' => ['sometimes', 'nullable', 'string', 'max:100'],
            'elements.*.font_size' => ['sometimes', 'nullable', 'numeric', 'min:1', 'max:500'],
            'elements.*.font_weight' => ['sometimes', 'nullable', Rule::in(['normal', 'bold'])],
            'elements.*.font_style' => ['sometimes', 'nullable', Rule::in(['normal', 'italic'])],
            'elements.*.text_align' => ['sometimes', 'nullable', Rule::in(['left', 'center', 'right', 'justify'])],
            'elements.*.letter_spacing' => ['sometimes', 'nullable', 'numeric', 'min:-20', 'max:100'],
            'elements.*.line_height' => ['sometimes', 'nullable', 'numeric', 'min:0.5', 'max:10'],
            'elements.*.color' => ['sometimes', 'nullable', 'string', 'max:30'],
            'elements.*.text_shadow' => ['sometimes', 'nullable', 'string', 'max:120'],
            'elements.*.source_type' => ['sometimes', 'nullable', Rule::in(['custom', 'logo', 'background', 'decorative', 'photo', 'seal', 'signature', 'qr_code'])],
            'elements.*.image_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'elements.*.alt' => ['sometimes', 'nullable', 'string', 'max:255'],
            'elements.*.object_fit' => ['sometimes', 'nullable', Rule::in(['contain', 'cover', 'fill'])],
            'elements.*.shape_type' => ['sometimes', 'nullable', Rule::in(['rectangle', 'circle', 'line', 'border_frame', 'decorative_border'])],
            'elements.*.fill' => ['sometimes', 'nullable', 'string', 'max:60'],
            'elements.*.border_color' => ['sometimes', 'nullable', 'string', 'max:30'],
            'elements.*.border_width' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'elements.*.border_radius' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:500'],
            'elements.*.signatory_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'elements.*.designation' => ['sometimes', 'nullable', 'string', 'max:150'],
            'elements.*.signature_type' => ['sometimes', 'nullable', Rule::in(['scanned', 'digital_drawn'])],
            'elements.*.signature_id' => ['sometimes', 'nullable', 'uuid'],
            'elements.*.date_mode' => ['sometimes', 'nullable', Rule::in(['auto', 'manual', 'fixed'])],
            'elements.*.date_value' => ['sometimes', 'nullable', 'string', 'max:120'],
            'elements.*.show_date' => ['sometimes', 'nullable', 'boolean'],
            'elements.*.show_name' => ['sometimes', 'nullable', 'boolean'],
            'elements.*.show_designation' => ['sometimes', 'nullable', 'boolean'],
            'elements.*.value' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'elements.*.label' => ['sometimes', 'nullable', 'string', 'max:255'],
            'elements.*.format' => ['sometimes', 'nullable', Rule::in(['CODE128', 'CODE39', 'EAN13'])],
            'elements.*.show_text' => ['sometimes', 'nullable', 'boolean'],
            'elements.*.data_source' => ['sometimes', 'nullable', Rule::in(['static', 'fields'])],
            'elements.*.headers' => ['sometimes', 'nullable', 'array'],
            'elements.*.headers.*' => ['string', 'max:150'],
            'elements.*.rows' => ['sometimes', 'nullable', 'array'],
            'elements.*.rows.*' => ['array'],
            'elements.*.rows.*.*' => ['nullable'],
            'elements.*.field_keys' => ['sometimes', 'nullable', 'array'],
            'elements.*.field_keys.*' => ['string', 'max:100'],
            'elements.*.show_header' => ['sometimes', 'nullable', 'boolean'],
            'elements.*.decoration_type' => ['sometimes', 'nullable', Rule::in(['star', 'ribbon', 'seal', 'custom'])],
            'elements.*.text' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateTemplate::STATUSES))],
            'change_notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->templates->meta($request->user()->tenant_id));
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateTemplate::STATUSES))],
            'certificate_type_id' => ['sometimes', 'nullable', 'uuid'],
            'language' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateTemplate::LANGUAGES))],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->templates->listTemplates(
            $request->user()->tenant_id,
            $validated,
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can create certificate templates.')) {
            return $denied;
        }

        $validated = $request->validate($this->templateRules(true));

        return $this->attempt(
            fn () => $this->templates->createTemplate($request->user()->tenant_id, $validated, $request->user()),
            'Certificate template created.',
            201
        );
    }

    public function show(Request $request, string $template): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->templates->showTemplate($request->user()->tenant_id, $template));
    }

    public function update(Request $request, string $template): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can update certificate templates.')) {
            return $denied;
        }

        $validated = $request->validate($this->templateRules(false));

        return $this->attempt(
            fn () => $this->templates->updateTemplate($request->user()->tenant_id, $template, $validated, $request->user()),
            'Certificate template updated.'
        );
    }

    public function destroy(Request $request, string $template): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can delete certificate templates.')) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->templates->deleteTemplate($request->user()->tenant_id, $template, $request->user()),
            'Certificate template deleted.'
        );
    }

    public function publish(Request $request, string $template): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can publish certificate templates.')) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->templates->publishTemplate($request->user()->tenant_id, $template, $request->user()),
            'Certificate template published.'
        );
    }

    public function versions(Request $request, string $template): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        return $this->success($this->templates->listVersions($request->user()->tenant_id, $template));
    }

    public function versionShow(Request $request, string $template, string $version): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }
        if (! ctype_digit($version)) {
            return $this->certificateError('Invalid template version.', 404);
        }

        return $this->success($this->templates->showVersion($request->user()->tenant_id, $template, (int) $version));
    }

    public function compare(Request $request, string $template): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'from' => ['required', 'integer', 'min:1'],
            'to' => ['required', 'integer', 'min:1'],
        ]);

        return $this->success($this->templates->compareVersions(
            $request->user()->tenant_id,
            $template,
            (int) $validated['from'],
            (int) $validated['to']
        ));
    }

    public function rollback(Request $request, string $template): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateAdmin($request, 'Only admin can rollback certificate templates.')) {
            return $denied;
        }

        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'change_notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        return $this->attempt(
            fn () => $this->templates->rollbackTemplate(
                $request->user()->tenant_id,
                $template,
                (int) $validated['version'],
                $validated['change_notes'] ?? null,
                $request->user()
            ),
            'Certificate template rolled back.'
        );
    }

    public function preview(Request $request, string $template): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'language' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateTemplate::LANGUAGES))],
            'student_id' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        return $this->success($this->templates->previewTemplate(
            $request->user()->tenant_id,
            $template,
            $validated['language'] ?? null,
            $validated['student_id'] ?? null
        ));
    }

    public function batchPreview(Request $request, string $template): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'student_ids' => ['required', 'array', 'min:1', 'max:50'],
            'student_ids.*' => ['required', 'string', 'max:100'],
            'language' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateTemplate::LANGUAGES))],
        ]);

        return $this->success($this->templates->batchPreview(
            $request->user()->tenant_id,
            $template,
            $validated['student_ids'],
            $validated['language'] ?? null
        ));
    }

    public function testGenerate(Request $request, string $template): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'language' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateTemplate::LANGUAGES))],
            'recipient_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'recipient_name_en' => ['sometimes', 'nullable', 'string', 'max:150'],
            'recipient_name_bn' => ['sometimes', 'nullable', 'string', 'max:150'],
            'recipient_class' => ['sometimes', 'nullable', 'string', 'max:100'],
            'recipient_section' => ['sometimes', 'nullable', 'string', 'max:50'],
            'recipient_roll' => ['sometimes', 'nullable', 'string', 'max:30'],
            'recipient_id_number' => ['sometimes', 'nullable', 'string', 'max:60'],
            'recipient_dob' => ['sometimes', 'nullable', 'date'],
            'recipient_photo' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'certificate_title' => ['sometimes', 'nullable', 'string', 'max:150'],
            'certificate_number' => ['sometimes', 'nullable', 'string', 'max:80'],
            'issue_date' => ['sometimes', 'nullable', 'date'],
            'issue_date_text' => ['sometimes', 'nullable', 'string', 'max:80'],
            'authority_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'authority_designation' => ['sometimes', 'nullable', 'string', 'max:150'],
            'authority_signature' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'school_seal' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'fields' => ['sometimes', 'nullable', 'array'],
        ]);

        return $this->success($this->templates->testGenerate(
            $request->user()->tenant_id,
            $template,
            $validated,
            $validated['language'] ?? null,
            $request->user()
        ));
    }
}
