<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Services\Certificate\CertificatePortfolioService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

#[Group('Certificate Management', description: 'Module 18 Phase 4: Public Digital Portfolio - public professional portfolio page and password-protected private portfolio access (no login required).', weight: 134)]
class PublicCertificatePortfolioController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificatePortfolioService $portfolios
    ) {
    }

    protected function mapped(callable $callback): JsonResponse
    {
        try {
            return $this->success($callback());
        } catch (ValidationException $e) {
            $message = $e->getMessage();
            if (stripos($message, 'not found') !== false) {
                return $this->certificateError($message, 404);
            }

            return $this->validationFailure($e);
        }
    }

    public function show(Request $request, string $identifier): JsonResponse
    {
        return $this->mapped(fn () => $this->portfolios->publicPortfolio($identifier));
    }

    public function privateShow(Request $request, string $token): JsonResponse
    {
        $password = $request->input('password', $request->query('password'));
        if (trim((string) $password) === '') {
            return $this->certificateError('Password is required for this private portfolio.', 401);
        }

        return $this->mapped(fn () => $this->portfolios->privateAccess($token, (string) $password));
    }

    public function unlock(Request $request, string $token): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string', 'max:128'],
        ]);

        return $this->mapped(fn () => $this->portfolios->privateAccess($token, (string) $validated['password']));
    }
}
