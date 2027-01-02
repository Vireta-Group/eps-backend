<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\Student;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

trait InteractsWithStudentPortal
{
    protected function portalError(string $message, int $status = 422, array $extra = []): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => $message,
        ] + $extra, $status);
    }

    /**
     * Resolve the authenticated portal user's linked student within their tenant.
     * Every student portal action must use this guard.
     */
    protected function resolveStudentOrError(Request $request): Student|JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $this->portalError('Unauthenticated.', 401);
        }

        $tenantId = $user->tenant_id ?? $user->tenant?->id;
        if (! $tenantId) {
            return $this->portalError('Tenant context is missing.', 403);
        }

        $studentId = null;

        if (in_array($user->profile_type, ['student', 'student_portal'], true) && $user->profile_id) {
            $studentId = $user->profile_id;
        } elseif ($user->user_type === 'student' && $user->profile_id) {
            $studentId = $user->profile_id;
        } elseif (is_array($user->metadata) && ! empty($user->metadata['student_id'])) {
            $studentId = (string) $user->metadata['student_id'];
        }

        $query = Student::where('tenant_id', $tenantId);

        if ($studentId !== null) {
            $student = $query->where('id', $studentId)->first();
        } elseif ($user->user_type === 'student' && $user->email) {
            $student = $query->where('email', $user->email)->first();
        } else {
            $student = null;
        }

        if (! $student) {
            return $this->portalError('No student profile is linked to this portal account.', 403);
        }

        if (! $student->is_active) {
            return $this->portalError('This student profile is inactive.', 403);
        }

        return $student;
    }

    protected function portalSuccess(mixed $data, ?string $message = null, int $status = 200): JsonResponse
    {
        $payload = ['status' => 'success', 'data' => $data];
        if ($message !== null) {
            $payload['message'] = $message;
        }

        return response()->json($payload, $status);
    }

    protected function portalAttempt(callable $callback, ?string $message = null, int $status = 200): JsonResponse
    {
        try {
            $data = $callback();
        } catch (ValidationException $e) {
            return $this->portalValidationFailure($e);
        }

        return $this->portalSuccess($data, $message, $status);
    }

    protected function portalValidationFailure(ValidationException $e): JsonResponse
    {
        return $this->portalError($e->getMessage(), 422, ['errors' => $e->errors()]);
    }

    protected function portalPerPage(Request $request, int $default = 25, int $max = 100): int
    {
        $value = (int) $request->query('per_page', $default);

        return max(1, min($max, $value));
    }

    protected function portalPrintHtml(
        string $title,
        string $schoolName,
        array $meta = [],
        array $columns = [],
        array $rows = [],
        array $notes = []
    ): string {
        $esc = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'.$esc($title).'</title>';
        $html .= '<style>body{font-family:Arial,sans-serif;color:#111;margin:24px;}h1{font-size:20px;margin:0 0 4px;}h2{font-size:16px;margin:0 0 16px;font-weight:500;}table{width:100%;border-collapse:collapse;margin:12px 0;}th,td{border:1px solid #999;padding:6px 8px;font-size:12px;text-align:left;}th{background:#f1f5f9;}ul{margin:8px 0 0 18px;font-size:12px;}small{color:#555;}</style>';
        $html .= '</head><body>';
        $html .= '<h1>'.$esc($title).'</h1><h2>'.$esc($schoolName).'</h2>';

        if ($meta !== []) {
            $html .= '<table><tbody>';
            foreach ($meta as $label => $value) {
                $html .= '<tr><th>'.$esc($label).'</th><td>'.$esc(is_scalar($value) || $value === null ? $value : json_encode($value)).'</td></tr>';
            }
            $html .= '</tbody></table>';
        }

        if ($columns !== []) {
            $html .= '<table><thead><tr>';
            foreach ($columns as $column) {
                $html .= '<th>'.$esc($column).'</th>';
            }
            $html .= '</tr></thead><tbody>';
            foreach ($rows as $row) {
                $html .= '<tr>';
                foreach (array_values((array) $row) as $cell) {
                    $html .= '<td>'.$esc(is_scalar($cell) || $cell === null ? $cell : json_encode($cell)).'</td>';
                }
                $html .= '</tr>';
            }
            if ($rows === []) {
                $html .= '<tr><td colspan="'.count($columns).'">No records found.</td></tr>';
            }
            $html .= '</tbody></table>';
        }

        if ($notes !== []) {
            $html .= '<ul>';
            foreach ($notes as $note) {
                $html .= '<li>'.$esc($note).'</li>';
            }
            $html .= '</ul>';
        }

        $html .= '</body></html>';

        return $html;
    }
}
