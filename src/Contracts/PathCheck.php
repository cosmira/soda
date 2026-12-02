<?php

declare(strict_types=1);

namespace Cosmira\Soda\Contracts;

use Cosmira\Soda\Reporting\Violation;

/** @internal A check whose findings depend on the path alone. */
interface PathCheck
{
    /**
     * Inspect a source path without using a PHP syntax tree.
     *
     * @return iterable<Violation>
     */
    public function checkPath(string $path): iterable;
}
