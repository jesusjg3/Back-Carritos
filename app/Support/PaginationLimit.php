<?php

namespace App\Support;

use Illuminate\Http\Request;

class PaginationLimit
{
    public const MIN_PER_PAGE = 1;
    public const MAX_PER_PAGE = 100;

    /**
     * Clamp the client-supplied page size so a single request cannot load an unbounded result set.
     */
    public static function fromRequest(Request $request, int $default = 10, int $max = self::MAX_PER_PAGE): int
    {
        return self::clamp($request->integer('per_page', $default), $max);
    }

    public static function clamp(int $perPage, int $max = self::MAX_PER_PAGE): int
    {
        return min(max($perPage, self::MIN_PER_PAGE), $max);
    }
}
