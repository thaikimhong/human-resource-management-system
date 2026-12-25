<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/** A requested record does not exist. The message is shown to API clients. */
final class NotFoundException extends RuntimeException
{
}
