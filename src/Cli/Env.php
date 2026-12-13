<?php

declare(strict_types=1);

namespace Logophilia\Downloads\Cli;

final class Env
{
    /**
     * Resolve an option from, in order: an explicit CLI value, an environment
     * variable, and finally a hard-coded default.
     */
    public static function or(?string $cli, string $env, string $fallback): string
    {
        if ($cli !== null && $cli !== '') {
            return $cli;
        }

        $value = getenv($env);

        return ($value !== false && $value !== '') ? $value : $fallback;
    }

    private function __construct()
    {
    }
}
