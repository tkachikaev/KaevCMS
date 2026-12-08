<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    // Preserve the pre-release migration identity. Fresh installations do not
    // create a trigger; the following migration removes one from QA databases.
    public function up(): void {}

    public function down(): void {}
};
