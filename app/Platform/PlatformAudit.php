<?php

namespace App\Platform;

use App\Models\Platform\PlatformAuditLog;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Records who did what, to which target, why, and how it ended. */
class PlatformAudit
{
    private const HIDDEN = ['password', 'token', 'secret', 'authorization', 'provider_token', 'payload'];

    public function __construct(private PlatformActor $actor) {}

    /**
     * Saves a local change and its audit record together, so neither can exist without the other.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @param  (Closure(T): array)|null  $after
     * @return T
     */
    public function change(string $action, Model $target, ?int $restaurantId, ?string $reason, array $before, Closure $change, ?Closure $after = null): mixed
    {
        return DB::transaction(function () use ($action, $target, $restaurantId, $reason, $before, $change, $after) {
            $result = $change();
            $this->record($action, 'succeeded', $target, $restaurantId, $reason, $before, $after ? $after($result) : []);

            return $result;
        });
    }

    /**
     * Records the request before calling the payment provider and the result afterwards, because a
     * provider action cannot be rolled back.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @param  (Closure(T): array)|null  $after
     * @return T
     */
    public function provider(string $action, Model $target, ?int $restaurantId, ?string $reason, array $before, Closure $work, ?Closure $after = null): mixed
    {
        $this->record($action, 'requested', $target, $restaurantId, $reason, $before);
        try {
            $result = $work();
        } catch (Throwable $exception) {
            $this->record($action, 'failed', $target, $restaurantId, $reason, [], ['error' => class_basename($exception)]);
            throw $exception;
        }
        $this->record($action, 'succeeded', $target, $restaurantId, $reason, [], $after ? $after($result) : []);

        return $result;
    }

    public function record(string $action, string $result, ?Model $target, ?int $restaurantId = null, ?string $reason = null, array $before = [], array $after = []): void
    {
        PlatformAuditLog::create([
            'actor_id' => $this->actor->id(), 'actor_label' => $this->actor->label, 'action' => $action, 'result' => $result,
            'target_type' => $target ? Str::snake(class_basename($target)) : 'platform', 'target_id' => $target?->getKey(),
            'restaurant_id' => $restaurantId, 'reason' => $reason ? Str::limit($reason, 495) : null,
            'before' => $this->redact($before) ?: null, 'after' => $this->redact($after) ?: null,
            'correlation_id' => $this->actor->correlationId(), 'ip_address' => app()->runningInConsole() ? null : request()->ip(),
        ]);
    }

    private function redact(array $values): array
    {
        return array_diff_key($values, array_flip(self::HIDDEN));
    }
}
