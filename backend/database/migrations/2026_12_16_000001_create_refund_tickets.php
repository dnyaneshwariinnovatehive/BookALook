<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('refund_tickets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('appointment_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 24)->default('open')->index();
            $table->timestamps();
        });
        Schema::create('refund_ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('refund_ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('author_id')->constrained('users');
            $table->string('author_role', 24);
            $table->text('body');
            $table->string('status', 24)->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refund_ticket_messages');
        Schema::dropIfExists('refund_tickets');
    }
};
