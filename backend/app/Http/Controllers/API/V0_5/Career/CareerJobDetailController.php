<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V0_5\Career;

use App\Domain\Career\Display\CareerContentV3CanonicalReader;
use App\Domain\Career\Display\CareerCurrentAuthorityPackageFailure;
use App\Domain\Career\Display\CareerCurrentIdentity;
use App\Domain\Career\Display\CareerPageProjector;
use App\Http\Controllers\Concerns\RespondsWithNotFound;
use App\Http\Controllers\Controller;
use App\Services\Career\CareerFilePageReader;
use App\Support\Career\CareerVerifyOnlyRequestAuthorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class CareerJobDetailController extends Controller
{
    use RespondsWithNotFound;

    private const PUBLIC_READ_CACHE_HEADER = 'X-Fermat-Public-Read-Cache';

    public function show(Request $request, string $slug): JsonResponse
    {
        return app(CareerContentV3CanonicalReader::class)->forPageRequest(fn (): JsonResponse => $this->tracedRead($request, $slug));
    }

    private function tracedRead(Request $request, string $slug): JsonResponse
    {
        $requestId = (string) $request->header('X-Request-Id');
        if (! app()->environment('staging') || $request->header('X-Fermat-Career-Timing') !== '1' || ! Str::isUuid($requestId)) {
            return $this->readResponse($request, $slug);
        }

        $started = hrtime(true);
        $readAt = $started;
        $response = $this->readResponse($request, $slug, $readAt);
        $finished = hrtime(true);
        $readMs = round(($readAt - $started) / 1e6, 2);
        $encodeMs = round(($finished - $readAt) / 1e6, 2);
        $phpMs = round(max(0, microtime(true) - (float) $request->server('REQUEST_TIME_FLOAT', LARAVEL_START)) * 1000, 2);
        $response->headers->set('X-Request-Id', $requestId);
        $response->headers->set('Server-Timing', sprintf(
            'career_php;dur=%.2F, career_read;dur=%.2F, career_encode;dur=%.2F',
            $phpMs,
            $readMs,
            $encodeMs,
        ), false);
        Log::info('career_detail_api_read', [
            'request_id' => $requestId,
            'attempt' => $request->header('X-Fermat-Read-Attempt') === '2' ? 2 : 1,
            'php_ms' => $phpMs,
            'read_ms' => $readMs,
            'encode_ms' => $encodeMs,
            'status' => $response->getStatusCode(),
            'bytes' => strlen((string) $response->getContent()),
        ]);

        return $response;
    }

    private function readResponse(Request $request, string $slug, ?int &$readAt = null): JsonResponse
    {
        $slug = app(CareerCurrentIdentity::class)->canonicalSlug($slug);
        $publicLocale = is_string($request->query('locale')) ? (string) $request->query('locale') : 'zh-CN';
        try {
            $payload = app(CareerFilePageReader::class)->read(
                $slug,
                $publicLocale,
                ! app(CareerVerifyOnlyRequestAuthorizer::class)->isAuthorized($request),
                $request->query('projection_contract') === 'career.detail.presence.v1',
                $request->query('include_alternate_index') === '1',
                $request->query('projection_contract') === CareerPageProjector::LIGHTWEIGHT_VERSION,
            );
        } catch (CareerCurrentAuthorityPackageFailure $error) {
            if ($readAt !== null) {
                $readAt = hrtime(true);
            }

            return response()->json(['error' => 'CAREER_PAGE_UNAVAILABLE', 'code' => $error->safeCode], 503)->header('Cache-Control', 'private, no-store');
        }
        if ($readAt !== null) {
            $readAt = hrtime(true);
        }
        if ($payload === null) {
            return $this->notFoundResponse('career job detail bundle unavailable.')->header('Cache-Control', 'private, no-store');
        }

        return response()->json($payload)->header(self::PUBLIC_READ_CACHE_HEADER, 'fresh')->header('Cache-Control', 'private, no-store');
    }
}
