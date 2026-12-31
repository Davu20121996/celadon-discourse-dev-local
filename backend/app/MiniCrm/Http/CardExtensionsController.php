<?php
namespace App\MiniCrm\Http;

use App\MiniCrm\Services\CardPolicy;
use App\MiniCrm\Services\Crm;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class CardExtensionsController
{
    private function ownCard(Request $r,int $card,bool $staff,bool $lock=false): object
    {
        if ($staff) Crm::allow($r,'bql');
        $row=Crm::cardRows()->where('minicrm_cards.id',$card)->first();
        abort_unless($row && $row->type==='resident',404);
        abort_if(in_array($row->status,['revoked','rejected','lost'],true),409,'card_not_available');
        if ($lock) Crm::apartment($row->apartment_id,true);
        if (!$staff) {
            $user=$r->attributes->get('crm_user');
            abort_unless($user && (int)$row->user_id===(int)$user->id,403);
            Crm::requireOperationalApartment($row->apartment_id);
            Crm::member($row->apartment_id,$user->id);
        }
        return $row;
    }
    public function upload(Request $r,int $card) { return $this->uploadFace($r,$card,false); }
    public function staffUpload(Request $r,int $card) { return $this->uploadFace($r,$card,true); }
    private function uploadFace(Request $r,int $card,bool $staff)
    {
        $d=$r->validate(['photo'=>'required|file|image|mimes:jpg,jpeg,png,webp|max:2048|dimensions:max_width=4000,max_height=4000','consent'=>'required|accepted',...($staff?['revision'=>'nullable|uuid']:[])],[
            'photo.required'=>'Vui lòng chọn ảnh FaceID.',
            'photo.uploaded'=>'Không tải được ảnh lên máy chủ. Vui lòng chọn ảnh nhỏ hơn.',
            'photo.file'=>'Tệp ảnh không hợp lệ.',
            'photo.image'=>'Ảnh phải có định dạng JPG, PNG hoặc WebP.',
            'photo.mimes'=>'Ảnh phải có định dạng JPG, PNG hoặc WebP.',
            'photo.max'=>'Ảnh FaceID tối đa 2 MB.',
            'photo.dimensions'=>'Chiều rộng và chiều cao ảnh tối đa 4000 pixel.',
            'consent.required'=>'Vui lòng xác nhận đồng ý sử dụng ảnh.',
            'consent.accepted'=>'Vui lòng xác nhận đồng ý sử dụng ảnh.',
        ]);
        $file=$d['photo'];
        $mime=$file->getMimeType();
        abort_unless(in_array($mime,['image/jpeg','image/png','image/webp'],true),422);
        $bytes=$file->get();
        // Keep encrypted bytes only in a private table, never return image data
        // on any resident endpoint. No biometric template or recognition.
        $encrypted=Crypt::encryptString(base64_encode($bytes));
        return DB::transaction(function()use($r,$card,$staff,$mime,$encrypted,$d){
            $row=$this->ownCard($r,$card,$staff,true);
            $this->ownCard($r,$card,$staff);
            // Staff must replace the exact image they reviewed, not a newly uploaded one.
            if ($staff) {
                $current=Crm::table('card_faces')->where('card_id',$card)->lockForUpdate()->first();
                abort_unless(($current->revision??null)===($d['revision']??null),409,'face_changed');
            }
            $revision=(string)Str::uuid();
            Crm::table('card_faces')->updateOrInsert(['card_id'=>$card],[
                'revision'=>$revision,'mime'=>$mime,'image_encrypted'=>$encrypted,'status'=>'pending',
                'uploaded_by'=>$r->attributes->get('crm_actor'),'reviewed_by'=>null,'reviewed_at'=>null,'created_at'=>now(),'updated_at'=>now(),
            ]);
            Crm::audit($r,'face.uploaded','card',$card,['apartment_id'=>$row->apartment_id,'status'=>'pending','revision'=>$revision]);
            return response()->json(['data'=>['has_face_image'=>true,'face_status'=>'pending']]);
        },3);
    }
    public function image(Request $r,int $card)
    {
        $row=$this->ownCard($r,$card,true);
        $face=Crm::table('card_faces')->where('card_id',$card)->first();
        abort_unless($face,404);
        $d=$r->validate(['revision'=>'sometimes|required|uuid']);
        if (isset($d['revision'])) abort_unless($face->revision===$d['revision'],409,'face_changed');
        Crm::audit($r,'face.viewed','card',$card,['apartment_id'=>$row->apartment_id]);
        return response(base64_decode(Crypt::decryptString($face->image_encrypted),true),200,[
            'Content-Type'=>$face->mime,'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff','Content-Disposition'=>'inline',
        ]);
    }
    public function review(Request $r,int $card)
    {
        $d=$r->validate(['revision'=>'required|uuid','decision'=>'required|in:approved,rejected,delete']);
        return DB::transaction(function()use($r,$card,$d){
            $row=$this->ownCard($r,$card,true);
            Crm::apartment($row->apartment_id,true);
            $this->ownCard($r,$card,true);
            $q=Crm::table('card_faces')->where('card_id',$card);
            $face=$q->lockForUpdate()->first();
            abort_unless($face,404);
            abort_unless($face->revision===$d['revision'],409,'face_changed');
            if ($d['decision']==='delete') $q->delete();
            else {
                abort_unless($face->status==='pending',409,'face_already_reviewed');
                $q->update(['status'=>$d['decision'],'reviewed_by'=>$r->attributes->get('crm_actor'),'reviewed_at'=>now(),'updated_at'=>now()]);
            }
            Crm::audit($r,'face.'.$d['decision'],'card',$card,['apartment_id'=>$row->apartment_id,'revision'=>$face->revision]);
            return response()->json(['data'=>['has_face_image'=>$d['decision']!=='delete','face_status'=>$d['decision']==='delete'?null:$d['decision']]]);
        },3);
    }
    public function spaces(Request $r)
    {
        Crm::allow($r,'bql');
        $d=$r->validate(['apartment_id'=>'required|integer|min:1']);
        Crm::apartment($d['apartment_id']);
        return response()->json(['data'=>CardPolicy::parking((int)$d['apartment_id'])]);
    }
    public function saveSpace(Request $r,?int $space=null)
    {
        Crm::allow($r,'bql');
        $r->merge(['code'=>mb_strtoupper(trim((string)$r->input('code')))]);
        $d=$r->validate(['code'=>['required','string','max:64','regex:/\A[A-Z0-9_-]+\z/',Rule::unique('minicrm_parking_spaces')->ignore($space)],'apartment_id'=>'required|integer|min:1']);
        return DB::transaction(function()use($r,$space,$d){
            $old=$space?Crm::table('parking_spaces')->find($space):null;
            abort_if($space&&!$old,404);
            $ids=array_unique([(int)$d['apartment_id'],(int)($old->apartment_id??$d['apartment_id'])]);sort($ids);
            foreach($ids as $id) Crm::apartment($id,true);
            if ($old) {
                $current=Crm::table('parking_spaces')->where('id',$space)->lockForUpdate()->first();
                abort_unless($current && (int)$current->apartment_id===(int)$old->apartment_id,409);
                if ($current->code!==$d['code'] || (int)$current->apartment_id!==(int)$d['apartment_id']) {
                    abort_if(Crm::table('cards')->where('parking_space_id',$space)->whereIn('status',CardPolicy::RESERVED)->exists(),409,'parking_space_in_use');
                }
                Crm::table('parking_spaces')->where('id',$space)->update($d+['updated_at'=>now()]);
            } else $space=Crm::table('parking_spaces')->insertGetId($d+['created_at'=>now(),'updated_at'=>now()]);
            Crm::audit($r,'parking.saved','parking_space',$space,['apartment_id'=>(int)$d['apartment_id'],'previous_apartment_id'=>$old->apartment_id??null,'code'=>$d['code']]);
            return response()->json(['data'=>Crm::table('parking_spaces')->find($space)]);
        },3);
    }
    public function assignSpace(Request $r,int $card)
    {
        Crm::allow($r,'bql');
        $d=$r->validate(['parking_space_id'=>'required|integer|min:1']);
        return DB::transaction(function()use($r,$card,$d){
            $row=Crm::cardRows()->where('minicrm_cards.id',$card)->first();
            abort_unless($row && $row->type==='car',404);
            $a=Crm::apartment($row->apartment_id,true);
            $current=Crm::table('cards')->where('id',$card)->lockForUpdate()->first();
            abort_unless($current && in_array($current->status,CardPolicy::RESERVED,true),409);
            if ((int)$current->parking_space_id===(int)$d['parking_space_id'])return response()->json(['data'=>['id'=>$card]]);
            $space=CardPolicy::assertCapacity($a,'car',(int)$d['parking_space_id']);
            Crm::table('cards')->where('id',$card)->update(['parking_space_id'=>$space->id,'parking_position'=>$space->code,'updated_at'=>now()]);
            Crm::audit($r,'parking.assigned','card',$card,['apartment_id'=>$a->id,'parking_space_id'=>$space->id]);
            return response()->json(['data'=>['id'=>$card]]);
        },3);
    }
}
