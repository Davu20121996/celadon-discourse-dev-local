<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('miniapp_campaigns',function(Blueprint $t){
            $t->id();
            $t->string('kind',16);
            $t->string('title',100);
            $t->text('body')->nullable();
            $t->string('image_mime',40)->nullable();
            $t->longText('image_base64')->nullable();
            $t->string('target_type',24)->default('all');
            $t->string('target_value',100)->nullable();
            $t->string('destination',40)->nullable();
            $t->unsignedBigInteger('topic_id')->nullable();
            $t->string('frequency',16)->default('once');
            $t->unsignedSmallInteger('max_views')->default(1);
            $t->unsignedSmallInteger('sort_order')->default(0);
            $t->string('status',16)->default('draft');
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable();
            $t->timestamps();
            $t->index(['kind','status','sort_order']);
        });
        Schema::create('miniapp_campaign_impressions',function(Blueprint $t){
            $t->id();
            $t->foreignId('campaign_id')->constrained('miniapp_campaigns')->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('delivery_key',80);
            $t->timestamp('created_at');
            $t->timestamp('dismissed_at')->nullable();
            $t->timestamp('clicked_at')->nullable();
            $t->unique(['campaign_id','user_id','delivery_key'],'campaign_impression_unique');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('miniapp_campaign_impressions');
        Schema::dropIfExists('miniapp_campaigns');
    }
};
