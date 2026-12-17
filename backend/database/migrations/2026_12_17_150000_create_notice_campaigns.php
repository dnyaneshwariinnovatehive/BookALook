<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notice_campaigns', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('author_id');
            $t->string('kind');
            $t->string('name');
            $t->string('status')->index();
            $t->json('config');
            $t->timestamp('due_at')->nullable()->index();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('last_run')->nullable();
            $t->uuid('cursor')->nullable();
            $t->timestamps();
        });
        Schema::create('notice_sends', function (Blueprint $t) {
            $t->id();
            $t->char('variant', 1)->default('A');
            $t->foreignUuid('campaign_id')->constrained('notice_campaigns');
            $t->uuid('user_id')->index();
            $t->uuid('notification_id')->unique();
            $t->string('event_key', 64)->unique();
            $t->timestamp('created_at');
            $t->timestamp('opened_at')->nullable();
            $t->timestamp('clicked_at')->nullable();
            $t->index(['user_id', 'created_at']);
        });
        Schema::table('notifications', fn (Blueprint $t) => $t->timestamp('expires_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('notifications', fn (Blueprint $t) => $t->dropColumn('expires_at'));
        Schema::dropIfExists('notice_sends');
        Schema::dropIfExists('notice_campaigns');
    }
};
