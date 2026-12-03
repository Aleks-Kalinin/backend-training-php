<?php

namespace App\Exceptions\Rbac;

use RuntimeException;

/**
 * The authorization policy could not be loaded from any source.
 *
 * Spec 02 section 4: "Authorization MUST fail closed if policy state cannot be
 * loaded." Nothing outside App\Services\Rbac catches this - the service turns
 * it into a denial, so an unreadable policy can never read as permission.
 */
class PolicyUnavailableException extends RuntimeException {}
