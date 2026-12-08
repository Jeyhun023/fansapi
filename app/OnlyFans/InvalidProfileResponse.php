<?php

namespace App\OnlyFans;

use RuntimeException;

/**
 * The upstream answered, but the body is not a profile we can trust.
 */
final class InvalidProfileResponse extends RuntimeException {}
