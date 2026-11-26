<?php

namespace App\Http\Concerns;

use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Standard JSON envelope for AJAX endpoints and data grids:
 * {"success": bool, "data": mixed, "meta": object, "message": ?string}
 */
trait RespondsWithJson
{
    /**
     * @param  array<string, mixed>  $meta
     */
    protected function jsonSuccess(mixed $data = null, array $meta = [], ?string $message = null, int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $data,
            'meta' => (object) $meta,
            'message' => $message,
        ], $status);
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    protected function jsonError(string $message, int $status = 422, array $errors = []): JsonResponse
    {
        return response()->json([
            'success' => false,
            'data' => null,
            'meta' => (object) ['errors' => (object) $errors],
            'message' => $message,
        ], $status);
    }

    protected function jsonPaginated(LengthAwarePaginator $paginator): JsonResponse
    {
        return $this->jsonSuccess($paginator->items(), [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ]);
    }
}
