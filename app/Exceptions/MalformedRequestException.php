<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The request could not be understood at all - a body that is not valid JSON,
 * or one whose top level cannot carry named fields.
 *
 * This is the only 400 in the API (spec 01 section 4). Anything that parses but
 * carries the wrong values is a 422 instead: validation can describe it, and
 * this cannot.
 */
class MalformedRequestException extends RuntimeException
{
    public const ERROR_CODE = 'MALFORMED_REQUEST';
}
