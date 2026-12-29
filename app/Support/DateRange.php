<?php

namespace App\Support;

use Illuminate\Http\Request;

/** The `{prefix}_from` and `{prefix}_to` parameters of an inclusive date range that may be open at either end. */
final class DateRange
{
    private const DATE = ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'];

    /** @return array<string, list<string>> */
    public static function rules(Request $request, string $prefix): array
    {
        $from = $prefix.'_from';

        return [
            $from => self::DATE,
            // The order is checked only when the start is given.
            $prefix.'_to' => $request->filled($from) ? [...self::DATE, 'after_or_equal:'.$from] : self::DATE,
        ];
    }

    /**
     * The names a form shows, so a refusal reads the same way.
     *
     * @return array<string, string>
     */
    public static function attributes(string $prefix, string $label): array
    {
        return [$prefix.'_from' => $label.' from', $prefix.'_to' => $label.' to'];
    }
}
