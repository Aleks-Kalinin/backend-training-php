<?php

/*
|--------------------------------------------------------------------------
| Role-Based Access Control
|--------------------------------------------------------------------------
|
| Spec: specs-php/02-rbac/spec.md
|
| PostgreSQL is the source of truth for everything that is actually policy -
| roles, permissions and grants live in tables, not here. This file holds only
| the knobs the application needs before it can read that policy.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Shared cache
    |--------------------------------------------------------------------------
    |
    | Spec 02 section 4: invalidation MUST be visible across all application
    | instances, so in a deployed environment this names a shared store
    | (Redis). `null` means "the application's default store", which keeps
    | local development on the database driver - spec 00 section 2 is explicit
    | that Redis must not be required yet.
    |
    | `ttl` is a safety net, not the invalidation mechanism.
    |
    */

    'cache' => [
        'store' => env('RBAC_CACHE_STORE'),
        'prefix' => env('RBAC_CACHE_PREFIX', 'rbac'),
        'ttl' => (int) env('RBAC_CACHE_TTL', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | The permission that guards the management API
    |--------------------------------------------------------------------------
    |
    | Spec 02 section 3.2: "All routes require an authenticated session and the
    | appropriate RBAC administration permission." Named once here so the
    | routes and the seeder cannot disagree about it.
    |
    */

    'administration_permission' => 'rbac.admin',

    /*
    |--------------------------------------------------------------------------
    | Allowlists
    |--------------------------------------------------------------------------
    |
    | Spec 02 section 6: "validate all fields against allowlists". Role,
    | permission and action names are lowercase dotted identifiers; a field
    | name has to look like a model attribute, because that is what the
    | field-level policies of section 2 refer to.
    |
    */

    'patterns' => [
        'role' => '/^[a-z0-9]+(?:[._-][a-z0-9]+)*$/',
        'permission' => '/^[a-z0-9]+(?:[._-][a-z0-9]+)*$/',
        'action' => '/^[a-z0-9]+(?:[._-][a-z0-9]+)*$/',
        'field' => '/^[a-zA-Z][a-zA-Z0-9_]*$/',
    ],

    /*
    |--------------------------------------------------------------------------
    | Size limits
    |--------------------------------------------------------------------------
    |
    | Bounds on what a management payload may carry, so that a single request
    | cannot define a permission with ten thousand actions.
    |
    */

    'limits' => [
        'name' => 100,
        'description' => 255,
        'actions' => 50,
        'fields' => 100,
    ],

];
