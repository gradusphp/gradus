<?php

declare(strict_types=1);

namespace Gradus\Baseline;

/** The app has a login page but no table of users: nobody to sign in as, so its pages are seen as a visitor. */
final class NoUsersTable extends \RuntimeException
{
}
