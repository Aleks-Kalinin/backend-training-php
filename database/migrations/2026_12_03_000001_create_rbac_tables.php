<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec: specs-php/02-rbac/spec.md section 2 (entities) and section 4 (persistence).
 *
 * Action and field lists are stored as JSON rather than a PostgreSQL `text[]`:
 * the lists are read whole, never queried element-wise, and JSON is the one
 * shape Eloquent casts identically on PostgreSQL and on the SQLite database the
 * test suite runs against (phpunit.xml).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            // UUID primary keys: specs-php/00-platform-stack/spec.md section 5.
            // IDs are server-generated; a client may never choose one.
            $table->uuid('id')->primary();
            $table->string('name')->unique();
            $table->string('description')->nullable();
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->uuid('id')->primary();

            // The resource key the feature specs refer to, e.g. `users.list.admin`.
            $table->string('name')->unique();

            // Every action this permission defines. A grant may narrow this
            // list but never widen it.
            $table->json('actions');

            // Field-level policy. NULL and [] both mean "no field is allowed":
            // spec 02 section 2 makes field policies default-deny.
            $table->json('readable_fields')->nullable();
            $table->json('writable_fields')->nullable();

            $table->timestamps();
        });

        Schema::create('grants', function (Blueprint $table) {
            $table->uuid('id')->primary();

            // restrictOnDelete is the database half of the 409 in spec 02
            // section 5: a role or permission with grants cannot be deleted.
            // The service layer checks first and answers 409; this is the
            // backstop that holds when two requests race.
            $table->foreignUuid('role_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('permission_id')->constrained()->restrictOnDelete();

            // Omitted or empty means "all actions the permission defines"
            // (spec 02 section 2).
            $table->json('actions')->nullable();

            $table->timestamps();

            // One grant per role/permission pair; narrowing happens inside
            // `actions`, not by adding a second row.
            $table->unique(['role_id', 'permission_id']);
        });

        Schema::create('user_roles', function (Blueprint $table) {
            // Deleting a user drops their assignments; deleting a role while
            // assignments remain is blocked, the same as for grants.
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('role_id')->constrained()->restrictOnDelete();
            $table->timestamps();

            $table->primary(['user_id', 'role_id']);
            $table->index('role_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_roles');
        Schema::dropIfExists('grants');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('roles');
    }
};
