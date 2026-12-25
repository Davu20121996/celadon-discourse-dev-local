<?php

namespace App\Helpdesk;

use Illuminate\Support\Facades\DB;

final class Categories
{
    public const KINDS = ['incident','request'];

    /** Existing environment mappings remain available until overridden in Admin. */
    public static function all(string $kind): array
    {
        $items = [];
        foreach ((array)config('helpdesk.categories.'.$kind,[]) as $id=>$label) {
            if (ctype_digit((string)$id) && (int)$id > 0 && is_string($label) && trim($label) !== '') {
                $items[(int)$id] = ['id'=>(int)$id,'kind'=>$kind,'label'=>$label,'is_active'=>true];
            }
        }
        foreach (DB::table('helpdesk_categories')->where('kind',$kind)->orderBy('id')->get() as $row) {
            $items[$row->glpi_id] = ['id'=>(int)$row->glpi_id,'kind'=>$kind,'label'=>$row->label,'is_active'=>(bool)$row->is_active];
        }
        return array_values($items);
    }

    public static function active(string $kind): array
    {
        return array_values(array_map(fn ($item)=>['id'=>$item['id'],'label'=>$item['label']],array_filter(self::all($kind),fn ($item)=>$item['is_active'])));
    }
}
