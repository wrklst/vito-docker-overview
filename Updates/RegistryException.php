<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Updates;

use RuntimeException;

/**
 * A registry that did not answer the question. Its message is shown as the reason why an update state is unknown,
 * and its kind decides what happens next.
 */
class RegistryException extends RuntimeException
{
    /** The registry does not have that image or tag. */
    public const string NOT_FOUND = 'not_found';

    /** The registry wants a sign-in. For a repository that does not exist Docker Hub answers the same. */
    public const string DENIED = 'denied';

    /** The registry limits requests. It is left alone until the time it named, or for an hour. */
    public const string RATE_LIMITED = 'rate_limited';

    /** No answer in time, or no connection. */
    public const string UNREACHABLE = 'unreachable';

    /** Vito does not ask this registry at all: it is not public, or asking is switched off. */
    public const string NOT_ASKED = 'not_asked';

    public const string ERROR = 'error';

    public function __construct(string $message, public readonly string $kind = self::ERROR)
    {
        parent::__construct($message);
    }

    /**
     * Whether the answer means "nobody here knows that image", as opposed to "ask again later".
     */
    public static function meansAbsent(?string $kind): bool
    {
        return in_array($kind, [self::NOT_FOUND, self::DENIED], true);
    }
}
