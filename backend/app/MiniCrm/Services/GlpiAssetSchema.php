<?php

namespace App\MiniCrm\Services;

/** GLPI legacy API field names from the configured asset definitions (26/12/2026). */
final class GlpiAssetSchema
{
    public const DEV_ASSET_CODE = 'S2-0-28-dev';
    public const DEV_ASSET_ID = 1040;
    // Verified in the Alnata Plus GLPI SoPhongNgu dropdown. Labels from the API take precedence.
    public const BEDROOM_DROPDOWN = [11=>'Không có',12=>'2PN',13=>'3PN',14=>'4PN'];
    public const TYPES = [
        'apartment'=>'Glpi\\CustomAsset\\CanHoAsset',
        'parking'=>'Glpi\\CustomAsset\\OXeOtoAsset',
        'resident_card'=>'Glpi\\CustomAsset\\TheCuDanAsset',
        'car_card'=>'Glpi\\CustomAsset\\TheOtoAsset',
    ];
    public const FIELDS = [
        'apartment'=>['layout'=>'dropdown','loai_hinh'=>'dropdown','so_phieu_bieu_quyet'=>'number','so_phong_ngu'=>'dropdown','thap'=>'dropdown','dien_tich_thong_thuy'=>'number','dien_tich_tim_tuong'=>'number','hinh_layout'=>'dropdown','tong_dien_tich_o_xe'=>'number'],
        'parking'=>['thap'=>'dropdown','dien_tich'=>'number','can_ho'=>'relation'],
        'resident_card'=>['ho_ten_chu_the'=>'text','can_ho'=>'relation','bien_so_xe_may'=>'text','loai_xe'=>'dropdown','nhan_hieu'=>'text','mau_sac'=>'text'],
        'car_card'=>['o_xe'=>'relation','bien_so_oto'=>'text','loai_xe'=>'dropdown','nhan_hieu'=>'dropdown','mau_sac'=>'text'],
    ];

    /** Only normalize legacy residential codes with independently matching tower and floor.
     * e.g. 1503 / A6-1503, tower A6, floor 15 -> A6-15-03.
     * Preserve explicitly named assets (including P2 and S2) exactly.
     */
    public static function apartmentCode(object $a): string
    {
        $code=trim($a->code);$tower=strtoupper(trim($a->building));$floor=trim($a->floor);
        if(!in_array($tower,['A5','A6','A7','A8'],true)||!preg_match('/\A\d{1,2}\z/',$floor))return $code;
        if(preg_match('/\A(?:'.preg_quote($tower,'/').'-)?(\d{1,2})(\d{2})\z/i',$code,$m)&&(int)$m[1]===(int)$floor&&(int)$m[2]>0)return $tower.'-'.(int)$floor.'-'.$m[2];
        return $code;
    }

    public static function fields(string $kind,array $record,array $labels=[]): array
    {
        $result=[];
        foreach(self::FIELDS[$kind]??[] as $name=>$type){
            $key='custom_'.$name;
            if(!array_key_exists($key,$record)) continue;
            $value=$record[$key];
            if($type==='relation') $result[$name]=self::relationId($value);
            elseif($type==='number') $result[$name]=is_numeric($value)&&is_finite((float)$value)?(float)$value:null;
            elseif($type==='dropdown'){
                $label=$labels[$key]??$value;
                // An integer is an internal dropdown ID, not a number of bedrooms or a display label.
                $resolved=is_string($label)&&trim($label)!==''&&(!is_numeric(trim($label))||(array_key_exists($key,$labels)&&(string)$label!==(string)$value));
                $result[$name]=$resolved?mb_substr(trim($label),0,200):null;
                if($kind==='apartment'&&$name==='so_phong_ngu'&&!$resolved&&(is_int($value)||is_string($value)&&ctype_digit($value)))$result[$name]=self::BEDROOM_DROPDOWN[(int)$value]??null;
            } else $result[$name]=is_string($value)?mb_substr(trim($value),0,200):null;
        }
        if($kind==='apartment'){
            $groups=$labels['groups']??$record['groups']??$labels['group']??$record['group']??null;
            if(is_array($groups)){
                if(isset($groups['name']))$groups=[$groups];
                $names=[];
                foreach($groups as $group){
                    $name=is_array($group)?($group['name']??null):$group;
                    if(is_string($name)&&trim($name)!==''&&!is_numeric(trim($name)))$names[]=mb_substr(trim($name),0,128);
                }
                if($names||$groups===[])$result['groups']=$names?implode(', ',array_unique($names)):'—';
            }
        }
        // FaceID content is deliberately not copied, displayed or stored in this projection.
        return $result;
    }

    public static function bedroomCount(array $fields): ?int
    {
        $label=$fields['so_phong_ngu']??null;
        if(!is_string($label)||!preg_match('/\A([23])\s*(?:PN|phòng ngủ)?\z/iu',trim($label),$m))return null;
        return (int)$m[1];
    }

    private static function relationId(mixed $value): ?int
    {
        // Single-value relation as configured in GLPI. Never infer a relation from a name.
        return (is_int($value)||is_string($value)&&ctype_digit($value))&&(int)$value>0?(int)$value:null;
    }
}
