<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Helpdesk\Categories;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('helpdesk_categories', fn (Blueprint $table) => $table->string('asset_kind',32)->nullable());
        // Preserve old category IDs and labels for existing tickets; disable them for new tickets.
        DB::table('helpdesk_categories')->update(['is_active'=>false,'updated_at'=>now()]);
        foreach(Categories::KINDS as $kind){
            foreach((array)config('helpdesk.categories.'.$kind,[]) as $id=>$label){
                if(ctype_digit((string)$id)&&(int)$id>0&&(int)$id<Categories::LOCAL_BASE&&is_string($label)&&trim($label)!==''){
                    DB::table('helpdesk_categories')->insertOrIgnore(['kind'=>$kind,'glpi_id'=>(int)$id,'label'=>$label,'is_active'=>false,'is_local'=>false,'created_at'=>now(),'updated_at'=>now()]);
                }
            }
            foreach(Categories::ASSET_LABELS as $assetKind=>$label){
                $existing=DB::table('helpdesk_categories')->where('kind',$kind)->where('label',$label)->orderBy('id')->first();
                if($existing){
                    DB::table('helpdesk_categories')->where('id',$existing->id)->update(['asset_kind'=>$assetKind,'is_active'=>true,'updated_at'=>now()]);
                }else{
                    DB::table('helpdesk_categories')->insert(['kind'=>$kind,'asset_kind'=>$assetKind,'label'=>$label,'glpi_id'=>null,'is_local'=>true,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
                }
            }
        }
    }

    // Keep existing ticket category IDs and user edits on rollback.
    public function down(): void { Schema::table('helpdesk_categories', fn (Blueprint $table) => $table->dropColumn('asset_kind')); }
};
