<?php

namespace App\Support;

/** Validation rules for the client's confirmation of the negative balances a change would cause. */
final class BalanceConfirmation
{
    public const string AMOUNT = '/\A-(?:[1-9][0-9]*\.[0-9]{2}|0\.(?!00)[0-9]{2})\z/';

    public const array RULES = [
        'confirmed_balances' => ['sometimes', 'array'],
        'confirmed_balances.*' => ['required', 'string', 'regex:'.self::AMOUNT],
    ];
}
