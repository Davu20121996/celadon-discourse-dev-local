<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('minicrm_checkout_history', function (Blueprint $t) {
            $t->id();
            $t->foreignId('apartment_id')->constrained('minicrm_apartments')->restrictOnDelete();
            $t->string('apartment_code',64);
            $t->string('source_kind',24);
            $t->unsignedBigInteger('source_id');
            $t->unsignedBigInteger('user_id')->nullable()->index();
            $t->string('member_name',200);
            $t->string('role',32)->nullable();
            $t->string('relationship',24)->nullable();
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('valid_until')->nullable();
            $t->timestamp('checked_out_at');
            $t->string('actor',64);
            $t->text('reason')->nullable();
            $t->text('cards');
            $t->boolean('legacy')->default(false);
            $t->index(['apartment_id','checked_out_at']);
        });
        // Preserve old revoked records and their vehicle data, without inventing an exact checkout date.
        DB::table('minicrm_memberships as m')->join('minicrm_apartments as a','a.id','=','m.apartment_id')->join('users as u','u.id','=','m.user_id')
            ->where('m.status','revoked')->select('m.*','a.code as apartment_code','u.name as member_name')->orderBy('m.id')->chunkById(100,function ($rows) {
                foreach ($rows as $m) DB::table('minicrm_checkout_history')->insert(['apartment_id'=>$m->apartment_id,'apartment_code'=>$m->apartment_code,'source_kind'=>'membership','source_id'=>$m->id,'user_id'=>$m->user_id,'member_name'=>mb_substr($m->member_name,0,200),'role'=>$m->role,'relationship'=>$m->relationship,'starts_at'=>$m->starts_at ?? $m->created_at,'valid_until'=>$m->valid_until,'checked_out_at'=>$m->updated_at ?? now(),'actor'=>'legacy','cards'=>json_encode(DB::table('minicrm_cards')->where('membership_id',$m->id)->get(),JSON_THROW_ON_ERROR),'legacy'=>true]);
            },'m.id','id');
        DB::table('minicrm_household_members as m')->join('minicrm_apartments as a','a.id','=','m.apartment_id')->where('m.status','revoked')->select('m.*','a.code as apartment_code')->orderBy('m.id')->chunkById(100,function ($rows) {
            foreach ($rows as $m) DB::table('minicrm_checkout_history')->insert(['apartment_id'=>$m->apartment_id,'apartment_code'=>$m->apartment_code,'source_kind'=>'household','source_id'=>$m->id,'member_name'=>$m->name,'relationship'=>$m->relationship,'starts_at'=>$m->created_at,'checked_out_at'=>$m->updated_at ?? now(),'actor'=>'legacy','cards'=>'[]','legacy'=>true]);
        },'m.id','id');
    }
    public function down(): void
    {
        if (DB::table('minicrm_checkout_history')->exists()) throw new \RuntimeException('Checkout history must be preserved.');
        Schema::dropIfExists('minicrm_checkout_history');
    }
};
