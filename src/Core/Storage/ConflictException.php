<?php

declare(strict_types=1);

namespace App\Core\Storage;

use RuntimeException;

/**
 * A write was refused because of what is already stored. Nothing was changed.
 * The message is shown to API clients, so it must not contain internal details.
 */
class ConflictException extends RuntimeException
{
}
