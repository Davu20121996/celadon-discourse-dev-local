<?php

namespace App\Helpdesk;

use Illuminate\Support\Facades\DB;

/** Demo records never have a GLPI ID and never enter the remote sync queue. */
final class Demo
{
    public const TRANSITIONS=[1=>[3,2,5,7],3=>[2,5,7],2=>[5,7],5=>[2],6=>[],7=>[]];

    public static function enabled(): bool
    {
        return (bool)DB::table('minicrm_settings')->where('id',1)->value('helpdesk_demo_enabled');
    }

    public static function number(object $row): string { return 'DEMO-'.strtoupper(substr($row->id,0,8)); }

    public static function timeline(string $id): array
    {
        return DB::table('helpdesk_replies')->where('ticket_id',$id)->where('sync_state','demo')->orderBy('created_at')->orderBy('id')->get()->map(fn($r)=>[
            'id'=>$r->id,'body'=>$r->body,'author_role'=>$r->author_role,'created_at'=>$r->created_at,
        ])->all();
    }
}
