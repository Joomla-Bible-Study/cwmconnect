<?php

declare(strict_types=1);

namespace Joomla\CMS\User;

/**
 * Minimal stub of Joomla\CMS\User\User for unit tests.
 */
class User
{
    public int $id = 0;

    public string $name = '';

    public string $username = '';

    public string $email = '';

    public int $block = 0;

    public function __construct(int $id = 0)
    {
        $this->id = $id;
    }

    public function authorise(string $action, ?string $assetname = null): bool
    {
        return false;
    }
}
