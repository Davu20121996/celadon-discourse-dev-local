<?php

namespace App\MiniAppContent;

final class CampaignText
{
    public const DEFAULT_BANNER_BADGE = 'Sự kiện cư dân';

    public static function limits(string $kind): array
    {
        $limits = json_decode(file_get_contents(resource_path('campaign-limits.json')), true, 512, JSON_THROW_ON_ERROR);
        return $limits[$kind === 'popup' ? 'popup' : 'banner'];
    }
}
