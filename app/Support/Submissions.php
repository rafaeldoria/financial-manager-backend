<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Makes a creation safe to retry. The client sends a fresh UUID `submission_id` per purchase, income, transfer or series;
 * a replay with the same details returns the existing resource instead of creating another one.
 * Call both methods inside the transaction that creates the resource, so a rejected request leaves no key behind.
 */
final class Submissions
{
    /**
     * @param  array<string, mixed>  $fields  The details that identify the submission. Keep their order stable.
     * @param  Closure(int): mixed  $find  Loads the resource created by an earlier submission, or null when it no longer exists.
     * @return mixed The existing resource for a replay, or null when the caller must create it.
     */
    public static function claim(int|string $userId, string $key, string $kind, array $fields, Closure $find): mixed
    {
        $key = strtolower($key);
        $fingerprint = hash('sha256', $kind.json_encode($fields, JSON_THROW_ON_ERROR));

        // The primary key serializes concurrent retries before either can create the resource.
        DB::table('submissions')->upsert([
            'user_id' => $userId, 'submission_id' => $key, 'kind' => $kind, 'fingerprint' => $fingerprint,
        ], ['user_id', 'submission_id'], ['submission_id']);
        $submission = DB::table('submissions')->where(['user_id' => $userId, 'submission_id' => $key])->lockForUpdate()->first();
        if ($submission->fingerprint !== $fingerprint) {
            throw ValidationException::withMessages(['submission_id' => 'This submission was already used for different details. Check your history before creating a new one.']);
        }

        if (! $submission->completed) {
            return null;
        }

        return $find((int) $submission->resource_id)
            ?? throw ValidationException::withMessages(['submission_id' => 'The record from this submission was deleted.']);
    }

    public static function complete(int|string $userId, string $key, int $resourceId): void
    {
        DB::table('submissions')->where(['user_id' => $userId, 'submission_id' => strtolower($key)])
            ->update(['resource_id' => $resourceId, 'completed' => true]);
    }
}
