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
        return array_values(array_map(fn ($item)=>$item+['service_label'=>self::serviceLabel($item)],$items));
    }

    public static function active(string $kind): array
    {
        return array_values(array_map(fn ($item)=>(['id'=>$item['id'],'label'=>$item['label'],'service_label'=>$item['service_label']]+($item['asset_kind']?['asset_kind'=>$item['asset_kind']]:[])),array_filter(self::all($kind),fn ($item)=>$item['is_active'])));
    }

    /** Catalog forms use the same ITIL routing for support and business tickets. */
    public static function ticketType(string $kind): int
    {
        return match($kind){'incident'=>1,'request'=>2};
    }

    /** Multiple service labels may share one category; never guess between different IDs. */
    public static function mappedAssetCategory(string $kind,string $assetKind): int
    {
        $ids=array_values(array_unique(array_column(array_filter(self::all($kind),fn($c)=>
            $c['is_active']&&$c['asset_kind']===$assetKind&&!empty($c['glpi_id'])
        ),'glpi_id')));
        return count($ids)===1?(int)$ids[0]:0;
    }

    // The GLPI category stays a routing key. Display a service/action name instead
    // of the bare asset name, and preserve custom service names configured by BQL.
    private static function serviceLabel(array $item): string
    {
        $asset=$item['asset_kind'];
        if (!$asset || !isset(self::ASSET_LABELS[$asset]) || $item['label']!==self::ASSET_LABELS[$asset]) return $item['label'];
        return ($item['kind']==='incident' ? [
            'apartment'=>'Báo sự cố trong căn hộ','parking'=>'Báo sự cố ô xe ô tô','resident_card'=>'Báo sự cố thẻ cư dân','car_card'=>'Báo sự cố thẻ xe ô tô',
        ] : [
            'apartment'=>'Yêu cầu hỗ trợ căn hộ','parking'=>'Yêu cầu đăng ký / thay đổi ô xe ô tô','resident_card'=>'Yêu cầu hỗ trợ / thay đổi thẻ cư dân','car_card'=>'Yêu cầu hỗ trợ / thay đổi thẻ xe ô tô',
        ])[$asset];
    }

    public static function find(string $kind,int $id): ?array
    {
        return collect(self::all($kind))->firstWhere('id',$id);
    }
}
