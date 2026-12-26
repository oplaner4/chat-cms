<?php

declare(strict_types=1);

namespace ChatCms\Query;

/** An option of an entry query that cannot work. */
final class QueryError extends \InvalidArgumentException
{
    /** @param string $option JSON pointer to it, such as /where/date/from */
    public function __construct(public readonly string $option, public readonly string $problem)
    {
        parent::__construct("$option: $problem");
    }
}
