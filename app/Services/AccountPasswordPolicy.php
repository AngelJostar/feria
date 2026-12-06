<?php

namespace App\Services;

class AccountPasswordPolicy
{
    public static function isDemo(): bool
    {
        return config('auth.demo_passwords') === true && app()->environment(['local', 'testing']);
    }

    public static function registrationMinimum(): int
    {
        return self::isDemo() ? 4 : 8;
    }

    public static function changeMinimum(): int
    {
        return self::isDemo() ? 4 : 12;
    }

    /** @return array{registrationMinLength: int, changeMinLength: int, maxLength: int, allowSamePassword: bool} */
    public static function toArray(): array
    {
        return [
            'registrationMinLength' => self::registrationMinimum(),
            'changeMinLength' => self::changeMinimum(),
            'maxLength' => 128,
            'allowSamePassword' => self::isDemo(),
        ];
    }
}
