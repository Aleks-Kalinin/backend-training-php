<?php

namespace App\Http\Middleware;

use App\Exceptions\MalformedRequestException;
use Closure;
use Illuminate\Http\Request;
use JsonException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answer 400 for a body that cannot be parsed (spec 01 section 4).
 *
 * Laravel decodes an unparseable JSON body to an empty input bag rather than
 * failing, so without this the caller gets a 422 claiming every field is
 * missing - which is misleading: the fields may well have been there, in a body
 * the server could not read.
 */
class EnsureJsonBodyIsWellFormed
{
    public function handle(Request $request, Closure $next): Response
    {
        $content = $request->getContent();

        // An absent body is not malformed; validation decides what it owes.
        if ($request->isJson() && $content !== '' && $content !== false) {
            try {
                $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new MalformedRequestException('The request body is not valid JSON.');
            }

            // A top-level scalar or null cannot carry named fields.
            if (! is_array($decoded)) {
                throw new MalformedRequestException('The request body must be a JSON object.');
            }
        }

        return $next($request);
    }
}
