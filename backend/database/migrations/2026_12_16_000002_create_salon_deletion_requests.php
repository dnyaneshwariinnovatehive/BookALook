<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('salon_deletion_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Keep identifiers after the draft is removed so the decision remains auditable.
            $table->uuid('salon_id')->nullable()->index();
            $table->uuid('enquiry_id')->nullable()->index();
            $table->string('local_draft_id', 64)->nullable();
            $table->string('pending_key')->nullable()->unique();
            $table->foreignUuid('requested_by')->constrained('users');
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users');
            $table->string('salon_name');
            $table->text('reason');
            $table->string('status', 20)->default('pending')->index();
            $table->text('review_note')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salon_deletion_requests');
    }
};
