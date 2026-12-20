<?php

namespace Webid\Laravel;

use RuntimeException;
use Throwable;

/**
 * webid did not answer (down, slow, or the network between): nothing is wrong with the visitor or the site's key.
 */
class Unreachable extends RuntimeException
{
    /** What the visitor's session gets as webid_error. */
    public const MESSAGE = 'webid is not answering. Try again in a moment.';

    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(self::MESSAGE, 0, $previous);
    }
}
