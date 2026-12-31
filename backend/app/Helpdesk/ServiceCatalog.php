<?php

namespace App\Helpdesk;

/** Service items are distinct from GLPI category IDs and CRM workflows. */
final class ServiceCatalog
{
    public static function items(array $types, array $apartments): array
    {
        if (!$apartments) return [];
        $all = array_values(array_map(fn ($a) => (int)$a->id, $apartments));
        $managers = array_values(array_map(fn ($a) => (int)$a->id, array_filter($apartments, fn ($a) => $a->can_request_services)));
        $items = [];
        foreach ($types as $type) {
            $kind = $type['id'];
            $eligible = $kind === 'request' ? $managers : $all;
            if (!$eligible) continue;
            foreach ($type['categories'] as $category) {
                $asset = $category['asset_kind'] ?? null;
                $assetLabel = Categories::ASSET_LABELS[$asset] ?? null;
                $items[] = [
                    'key' => $kind.':'.$category['id'],
                    'kind' => $kind,
                    'label' => $category['service_label'],
                    'workflow' => 'ticket',
                    'category_id' => $category['id'],
                    'asset_kind' => $asset,
                    'apartment_ids' => $eligible,
                    'allow_common' => $asset === null,
                    'form' => [
                        'show_urgency' => $kind === 'incident',
                        'show_impact' => $kind === 'incident',
                        'title_label' => $kind === 'incident' ? 'Tiêu đề sự cố' : 'Tiêu đề yêu cầu',
                        'description_label' => $assetLabel
                            ? ($kind === 'incident' ? 'Mô tả sự cố' : 'Nội dung yêu cầu').' — '.$assetLabel
                            : ($kind === 'incident' ? 'Mô tả sự cố' : 'Nội dung yêu cầu'),
                        'asset_label' => $assetLabel,
                        'extra_fields' => self::extraFields($kind, $asset),
                    ],
                ];
            }
        }
        // Use the existing card business endpoints, not a duplicate helpdesk ticket.
        foreach ([
            ['resident', 'request', 'Cấp thẻ cư dân', 'resident_card'],
            ['car', 'request', 'Cấp thẻ ô tô', 'car_card'],
            ['lost', 'incident', 'Báo mất thẻ', 'resident_card'],
            ['replacement', 'request', 'Cấp lại thẻ', 'resident_card'],
        ] as [$action, $kind, $label, $asset]) {
            $items[] = [
                'key' => 'card:'.$action, 'kind' => $kind, 'label' => $label,
                'workflow' => 'card', 'card_action' => $action,
                'asset_kind' => $asset, 'apartment_ids' => $all, 'allow_common' => false,
            ];
        }
        return $items;
    }

    /** Optional structured inputs for the existing ticket workflow. */
    public static function extraFields(string $kind, ?string $asset): array
    {
        $field = match ($kind.':'.$asset) {
            'incident:apartment' => ['key'=>'area','label'=>'Khu vực xảy ra sự cố','placeholder'=>'Ví dụ: phòng khách, nhà vệ sinh'],
            'incident:parking' => ['key'=>'parking_issue','label'=>'Vị trí / hiện tượng','placeholder'=>'Ví dụ: lối vào, thiết bị, biển báo'],
            'incident:resident_card', 'incident:car_card' => ['key'=>'card_issue','label'=>'Tình trạng thẻ','placeholder'=>'Ví dụ: không đọc được thẻ'],
            'request:apartment' => ['key'=>'preferred_time','label'=>'Thời gian hỗ trợ mong muốn','placeholder'=>'Ví dụ: chiều thứ Hai'],
            'request:parking' => ['key'=>'license_plate','label'=>'Biển số ô tô','placeholder'=>'Nhập biển số nếu có'],
            'request:resident_card', 'request:car_card' => ['key'=>'change_info','label'=>'Thông tin cần thay đổi','placeholder'=>'Nhập thông tin cần cập nhật'],
            default => null,
        };
        return $field ? [$field + ['type'=>'text','required'=>false,'max_length'=>200]] : [];
    }
}
