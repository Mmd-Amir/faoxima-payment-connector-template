<?php
declare(strict_types=1);

namespace FaoximaPay\Provider;

final class ProviderFactory
{
    private static ?Provider $instance = null;

    public static function make(): Provider
    {
        return self::$instance ??= new DemoProvider();
    }
}
