<?php
declare(strict_types=1);

final class HealthController
{
    public function handle(ApiRequest $request): void
    {
        if ($request->method !== 'GET') {
            ApiResponse::error('METHOD_NOT_ALLOWED', 'Method is not allowed for this endpoint.', 405);
        }

        ApiResponse::json(['status' => 'ok']);
    }
}
