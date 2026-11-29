<?php

namespace App\Exceptions;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class TenantInactiveException extends HttpException
{
    public const DEFAULT_MESSAGE = 'Access has been paused. This may be due to an overdue invoice or a related account issue. Please contact system administration to restore service.';

    public function __construct(
        string $message = self::DEFAULT_MESSAGE,
        ?Throwable $previous = null,
        array $headers = [],
        int $code = 0,
    ) {
        parent::__construct(Response::HTTP_SERVICE_UNAVAILABLE, $message, $previous, $headers, $code);
    }

    public function render(Request $request): Response
    {
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $this->getMessage(),
            ], $this->getStatusCode(), $this->getHeaders());
        }

        return response()->view('errors.tenant-inactive', [
            'exception' => $this,
        ], $this->getStatusCode(), $this->getHeaders());
    }
}
