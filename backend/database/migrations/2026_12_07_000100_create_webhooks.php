<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Webhook keluar: tujuan per organisasi + riwayat pengiriman. */
    public function up(): void
    {
        Schema::create('webhook_endpoints', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $t->string('url', 500);
            $t->text('secret');
            $t->json('events');
            $t->boolean('active')->default(true);
            $t->timestamps();
        });

        Schema::create('webhook_deliveries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('webhook_endpoint_id')->constrained()->cascadeOnDelete();
            $t->uuid('uuid')->unique();
            $t->string('event', 50);
            $t->json('payload');
            $t->string('status', 10)->default('pending'); // pending | success | failed
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->unsignedSmallInteger('response_code')->nullable();
            $t->string('error', 300)->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamps();
            $t->index(['webhook_endpoint_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhook_endpoints');
    }
};
