<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The request could not be understood at all - a body that is not valid JSON,
 * or one whose top level cannot carry named fields.
 *
 * A body that parses but carries the wrong values is a 422 instead (spec 01
 * section 4): validation can describe it, and this cannot. The exception is
 * the RBAC management API, where spec 02 section 5 asks for 400 on a rejected
 * payload - see App\Exceptions\InvalidPayloadException.
 */
class MalformedRequestException extends RuntimeException
{
    public const ERROR_CODE = 'MALFORMED_REQUEST';
}
