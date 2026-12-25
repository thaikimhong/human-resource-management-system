<?php

declare(strict_types=1);

namespace App\Core\Storage;

use Closure;

/**
 * Makes a rule that spans collections hold while writing, e.g. "a position's
 * department exists". Run the check AND the write inside one call.
 *
 * The protocol only works if every writer follows it: any code that creates,
 * moves or deletes a record that others refer to must use this lock.
 *
 * It is not a transaction: nothing is rolled back. Write at most once inside.
 */
interface IntegrityLock
{
    /** Runs the operation alone and returns its result. */
    public function run(Closure $operation): mixed;
}
