<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A structurally valid JSON body whose contents the endpoint will not accept.
 *
 * Rendered as `400 Bad Request` by bootstrap/app.php.
 *
 * Spec 02 section 5 asks for 400 on "invalid action arrays, malformed payload,
 * or invalid field policy", which is a narrower answer than the 422 that spec
 * 01's form requests return for ordinary field validation. Both shapes
 * coexist: the RBAC form requests convert their validation failures into this
 * exception, everything else keeps returning 422.
 */
class InvalidPayloadException extends RuntimeException
{
    public const ERROR_CODE = 'INVALID_PAYLOAD';

    /**
     * @param  array<string, array<int, string>>  $details  field => messages
     */
    public function __construct(
        public readonly array $details = [],
        string $message = 'The request payload was rejected.',
    ) {
        parent::__construct($message);
    }
}
