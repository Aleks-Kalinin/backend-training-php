<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The request is well formed but conflicts with the current state of the
 * resource. Rendered as `409 Conflict` by bootstrap/app.php.
 *
 * Spec 02 section 5: "Duplicate names/mappings or deletion blocked by
 * bindings." The named constructors below are the complete list of conflicts
 * the RBAC management API can produce.
 */
class ResourceConflictException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function roleNameTaken(): self
    {
        return new self('ROLE_NAME_TAKEN', 'A role with this name already exists.');
    }

    public static function permissionNameTaken(): self
    {
        return new self('PERMISSION_NAME_TAKEN', 'A permission with this name already exists.');
    }

    public static function grantAlreadyExists(): self
    {
        return new self('GRANT_ALREADY_EXISTS', 'This role already has a grant for that permission.');
    }

    public static function roleInUse(): self
    {
        return new self('ROLE_IN_USE', 'This role still has grants or user assignments.');
    }

    public static function permissionInUse(): self
    {
        return new self('PERMISSION_IN_USE', 'This permission is still granted to at least one role.');
    }
}
