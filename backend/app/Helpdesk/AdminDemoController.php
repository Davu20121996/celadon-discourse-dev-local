<?php

namespace App\Helpdesk;

use App\MiniCrm\Services\Crm;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminDemoController
{
    public function settings(Request $r)
    {
        Crm::allow($r,'bql');
        return response()->json(['data'=>['enabled'=>Demo::enabled()]]);
    }

    public function set(Request $r)
    {
        Crm::allow($r); // Only super admin may redirect new requests into the demo workspace.
        $d=$r->validate(['enabled'=>'required|boolean']);
        DB::transaction(function()use($r,$d){
            DB::table('minicrm_settings')->where('id',1)->update(['helpdesk_demo_enabled'=>(bool)$d['enabled'],'updated_at'=>now()]);
            Crm::audit($r,'helpdesk.demo_mode','settings',1,['enabled'=>(bool)$d['enabled']]);
        });
        return $this->settings($r);
    }

    private function ticket(string $id,bool $lock=false): object
    {
        $q=DB::table('helpdesk_tickets')->where('id',$id)->where('sync_state','demo')->whereNull('glpi_id')->whereNull('deleted_at');
        $row=($lock?$q->lockForUpdate():$q)->first();
        abort_unless($row,404);
        return $row;
    }

    public function show(Request $r,string $id)
    {
        Crm::allow($r,'bql');
        $row=$this->ticket($id);
        return response()->json(['data'=>['id'=>$row->id,'number'=>Demo::number($row),'title'=>$row->title,'description'=>$row->description,'location'=>$row->location,'category_label'=>$row->category_label,'status'=>(int)$row->demo_status,'allowed_statuses'=>Demo::TRANSITIONS[(int)$row->demo_status]??[],'timeline'=>Demo::timeline($id)]]);
    }

    public function update(Request $r,string $id)
    {
        Crm::allow($r,'bql');
        $d=$r->validate(['status'=>'required|integer|in:2,3,5,7','body'=>'nullable|string|max:4000']);
        DB::transaction(function()use($r,$id,$d){
            $row=$this->ticket($id,true);
            $status=(int)$d['status'];
            abort_unless($status===(int)$row->demo_status || in_array($status,Demo::TRANSITIONS[(int)$row->demo_status]??[],true),409,'helpdesk_demo_transition_invalid');
            if ($status===(int)$row->demo_status) return;
            DB::table('helpdesk_tickets')->where('id',$id)->update(['demo_status'=>$status,'updated_at'=>now()]);
            if (trim($d['body']??'')!=='') $this->append($id,trim($d['body']));
            Crm::audit($r,'helpdesk.demo_status','settings',1,['ticket_id'=>$id,'before'=>$row->demo_status,'after'=>$status]);
        });
        return $this->show($r,$id);
    }

    private function append(string $id,string $body): void
    {
        DB::table('helpdesk_replies')->insert(['id'=>(string)Str::uuid(),'ticket_id'=>$id,'request_key'=>(string)Str::uuid(),'payload_hash'=>hash('sha256',$body),'body'=>$body,'sync_state'=>'demo','author_role'=>'staff','created_at'=>now(),'updated_at'=>now()]);
    }

    public function reply(Request $r,string $id)
    {
        Crm::allow($r,'bql');
        $d=$r->validate(['body'=>'required|string|max:4000']);
        DB::transaction(function()use($id,$d){
            $row=$this->ticket($id,true);
            abort_unless(in_array((int)$row->demo_status,[1,2,3,5],true),409,'helpdesk_ticket_closed');
            $this->append($id,$d['body']);
        });
        return $this->show($r,$id);
    }
}
