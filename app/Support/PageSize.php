<?php

namespace App\Support;

/** The sizes a list can be asked for. Without one, each list keeps its own default. */
final class PageSize
{
    public const RULE = ['sometimes', 'integer', 'in:10,25,50,100'];
}
