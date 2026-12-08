<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class MiniAppDatabase
{
    private const TABLE = 'miniapp_content_objects';

    public function publish(string $manifest, Closure $save): void
    {
        DB::transaction(function () use ($manifest, $save): void {
            DB::table(self::TABLE)->where('object_key', $manifest)->lockForUpdate()->first(['object_key']);
            $save();
        }, 3);
    }

    public function read(string $object): ?string
    {
        $encoded = DB::table(self::TABLE)->where('object_key', $object)->value('payload');
        if ($encoded === null) {
            return null;
        }

        $contents = base64_decode($encoded, strict: true);
        if ($contents === false) {
            throw new RuntimeException('Invalid Mini App object in database.');
        }

        return $contents;
    }

    public function write(string $object, string $contents): void
    {
        // Text storage keeps binary uploads portable across the supported databases.
        DB::table(self::TABLE)->upsert(
            [['object_key' => $object, 'payload' => base64_encode($contents)]],
            ['object_key'],
            ['payload'],
        );
    }
}
