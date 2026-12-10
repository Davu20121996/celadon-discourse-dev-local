<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_account_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('service', 32);
            $table->string('instance_key', 64);
            $table->string('remote_id', 191);
            $table->string('remote_username')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'service', 'instance_key'], 'service_account_links_owner_unique');
            $table->unique(['service', 'instance_key', 'remote_id'], 'service_account_links_remote_unique');
        });

        DB::table('discourse_user_contacts as contacts')
            ->join('external_identities as identities', 'identities.id', '=', 'contacts.zalo_identity_id')
            ->select('contacts.id', 'contacts.forum_key', 'contacts.discourse_user_id', 'identities.user_id')
            ->where('identities.provider', 'zalo')
            ->chunkByIdDesc(250, function ($contacts): void {
                foreach ($contacts as $contact) {
                    DB::table('service_account_links')->insertOrIgnore([
                        'user_id' => $contact->user_id,
                        'service' => 'discourse',
                        'instance_key' => $contact->forum_key,
                        'remote_id' => $contact->discourse_user_id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }, 'contacts.id', 'id');
    }

    public function down(): void
    {
        Schema::dropIfExists('service_account_links');
    }
};
