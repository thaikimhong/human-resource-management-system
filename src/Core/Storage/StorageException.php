<?php

declare(strict_types=1);

namespace App\Core\Storage;

use RuntimeException;

/** Storage is unreadable, unwritable or corrupted. Clients only ever see a generic 500. */
final class StorageException extends RuntimeException
{
}
