<?php

declare(strict_types=1);

namespace Tapp\FilamentFormBuilder\Tests\Fixtures;

use Tapp\FilamentFormBuilder\Models\FilamentForm;

class TestFilamentFormPolicy
{
    public static bool $allowViewEntries = true;

    public function viewEntries(TestUser $user, FilamentForm $form): bool
    {
        return self::$allowViewEntries;
    }
}
