<?php

namespace App\Shared\Messaging;

use InvalidArgumentException;

/** Valid JSON that is not a CONTRACTS section 4 envelope: retrying cannot help, so it is dead-lettered at once. */
final class MalformedEnvelope extends InvalidArgumentException {}
