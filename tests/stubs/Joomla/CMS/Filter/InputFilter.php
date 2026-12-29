<?php

declare(strict_types=1);

namespace Joomla\CMS\Filter;

/**
 * Minimal stub of Joomla\CMS\Filter\InputFilter for unit tests.
 *
 * `clean()` only imitates the safe-HTML default (script elements and event
 * attributes go, other text stays); the real filter's rules are checked on a
 * live site.
 */
class InputFilter
{
    public const ONLY_BLOCK_DEFINED_TAGS = 1;

    public const ONLY_BLOCK_DEFINED_ATTRIBUTES = 1;

    public static function getInstance(array $tagsArray = [], array $attrArray = [], int $tagsMethod = 0, int $attrMethod = 0): static
    {
        return new static();
    }

    public function clean(mixed $source, string $type = 'string'): string
    {
        $value = (string) $source;
        $value = (string) preg_replace('#<script\b.*?</script>#is', '', $value);

        return (string) preg_replace('#\s+on\w+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $value);
    }

    public static function checkAttribute(array $attrSubSet): bool
    {
        return false;
    }
}
