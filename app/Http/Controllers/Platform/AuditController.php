<?php

namespace App\Http\Controllers\Platform;

use App\Models\Platform\PlatformAuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditController extends PlatformController
{
    public function __invoke(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'actor' => ['nullable', 'string', 'max:190'], 'action' => ['nullable', 'string', 'max:80'],
            'restaurant_id' => ['nullable', 'integer'], 'user_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'correlation_id' => ['nullable', 'string', 'max:64'],
        ]);
        $query = PlatformAuditLog::query();
        foreach (['actor' => 'actor_label', 'action' => 'action'] as $filter => $column) {
            $query->when($filters[$filter] ?? null, fn ($rows, $text) => $rows->whereLike($column, "%{$text}%"));
        }
        foreach (['restaurant_id', 'correlation_id'] as $column) {
            $query->when($filters[$column] ?? null, fn ($rows, $value) => $rows->where($column, $value));
        }

        return response()->json($query
            ->when($filters['user_id'] ?? null, fn ($rows, $id) => $rows->where('target_type', 'user')->where('target_id', $id))
            ->when($filters['from'] ?? null, fn ($rows, $date) => $rows->whereDate('created_at', '>=', $date))
            ->when($filters['to'] ?? null, fn ($rows, $date) => $rows->whereDate('created_at', '<=', $date))
            ->orderByDesc('id')->paginate(50));
    }
}
