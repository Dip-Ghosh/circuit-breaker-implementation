<?php

namespace App\Shared\Messaging;

use RuntimeException;

/** A message that no retry can fix (malformed envelope or data): it is dead-lettered at once. */
class PoisonMessage extends RuntimeException {}
