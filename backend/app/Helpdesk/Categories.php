<?php

namespace App\Helpdesk;

use Illuminate\Support\Facades\DB;

final class Categories
{
    public const KINDS = ['incident','request'];
    public const ASSET_LABELS=['apartment'=>'Căn hộ','parking'=>'Ô xe ô tô','resident_card'=>'Thẻ cư dân','car_card'=>'Thẻ xe ô tô'];
    // Separate numeric namespace from legacy remote IDs without changing the Mini App API.
    public const LOCAL_BASE = 1000000000000;

    /** Existing environment mappings remain available until overridden in Admin. */
    public static function all(string $kind): array
    {
        $items = [];
        foreach ((array)config('helpdesk.categories.'.$kind,[]) as $id=>$label) {
            if (ctype_digit((string)$id) && (int)$id > 0 && (int)$id < self::LOCAL_BASE && is_string($label) && trim($label) !== '') {
                $items[(int)$id] = ['id'=>(int)$id,'glpi_id'=>(int)$id,'kind'=>$kind,'label'=>$label,'is_active'=>true,'is_local'=>false,'asset_kind'=>null];
            }
        }
        foreach (DB::table('helpdesk_categories')->where('kind',$kind)->orderBy('id')->get() as $row) {
            $id=$row->is_local ? self::LOCAL_BASE+(int)$row->id : (int)$row->glpi_id;
            $items[$id] = ['id'=>$id,'glpi_id'=>$row->glpi_id===null?null:(int)$row->glpi_id,'kind'=>$kind,'label'=>$row->label,'is_active'=>(bool)$row->is_active,'is_local'=>(bool)$row->is_local,'asset_kind'=>$row->asset_kind];
        }
        return array_values($items);
    }

    public static function active(string $kind): array
    {
        return array_values(array_map(fn ($item)=>(['id'=>$item['id'],'label'=>$item['label']]+($item['asset_kind']?['asset_kind'=>$item['asset_kind']]:[])),array_filter(self::all($kind),fn ($item)=>$item['is_active'])));
    }

    public static function find(string $kind,int $id): ?array
    {
        return collect(self::all($kind))->firstWhere('id',$id);
    }
}
