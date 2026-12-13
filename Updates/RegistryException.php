<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Updates;

use RuntimeException;

/**
 * A registry that did not answer the question. Its message is shown as the reason why an update state is unknown.
 */
class RegistryException extends RuntimeException {}
