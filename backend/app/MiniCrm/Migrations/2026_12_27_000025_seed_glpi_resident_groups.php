<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Mirror the two verified GLPI group names; do not assign users or staff permissions.
        foreach(['glpi-chu-so-huu'=>'Chủ sở hữu','glpi-cu-dan'=>'Cư dân'] as $slug=>$name){
            if(!DB::table('minicrm_groups')->where('name',$name)->exists()){
                DB::table('minicrm_groups')->insertOrIgnore(['slug'=>$slug,'name'=>$name,'created_at'=>now(),'updated_at'=>now()]);
            }
        }
    }

    // Preserve groups and any resident assignments created since deployment.
    public function down(): void {}
};
