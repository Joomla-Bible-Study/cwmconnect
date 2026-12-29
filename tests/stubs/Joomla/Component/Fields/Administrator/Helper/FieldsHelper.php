<?php

declare(strict_types=1);

namespace Joomla\Component\Fields\Administrator\Helper;

/**
 * Minimal stub of the com_fields helper for unit tests.
 */
class FieldsHelper
{
    public static int $cacheClears = 0;

    public static function clearFieldsCache(): void
    {
        ++self::$cacheClears;
    }
}
