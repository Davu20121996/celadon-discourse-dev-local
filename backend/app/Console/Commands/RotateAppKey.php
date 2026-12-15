<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class RotateAppKey extends Command
{
    protected $signature = 'app:rotate-key
        {--ask-old : Prompt privately for previous keys, separated by commas}
        {--apply : Re-encrypt verified rows using the configured APP_KEY}';

    protected $description = 'Check encrypted database fields without writing unless --apply is supplied';

    private const TABLES = [
        'service_connections' => ['service', ['credentials']],
        'external_identities' => ['id', ['phone_encrypted', 'avatar_url']],
        'discourse_user_contacts' => ['id', ['phone']],
        'forum_interactions' => ['id', ['body']],
        'forum_comment_images' => ['id', ['content']],
    ];

    public function handle(): int
    {
        $apply = $this->option('apply');
        $stage = 'key configuration';

        try {
            $current = $this->encrypter((string) config('app.key'));
            $keys = config('app.previous_keys', []);
            if ($this->option('ask-old')) {
                $input = $this->secret('Previous APP_KEY value(s), including base64:', false);
                if (! is_string($input) || trim($input) === '') {
                    $this->error('No previous key supplied.');

                    return self::FAILURE;
                }
                $keys = array_merge($keys, explode(',', $input));
            }
            $previous = [];
            foreach (array_unique($keys) as $key) {
                $previous[] = $this->encrypter(trim($key))->getKey();
            }
            // Never register a compromised key in the web or worker encrypter.
            $reader = (clone $current)->previousKeys($previous);
            $this->info($apply ? 'Re-encrypting in a transaction' : 'Read-only check');

            $stage = 'database';
            $changed = DB::transaction(function () use ($apply, $current, $reader, &$stage): int {
                if ($apply && DB::getDriverName() === 'pgsql') {
                    DB::statement('LOCK TABLE '.implode(', ', array_keys(self::TABLES)).' IN SHARE ROW EXCLUSIVE MODE NOWAIT');
                }
                $total = 0;
                foreach (self::TABLES as $table => [$id, $columns]) {
                    $stage = $table;
                    $total += $this->scan($table, $id, $columns, $current, $reader, $apply);
                }
                if ($apply && $total > 0) {
                    // Verify the persisted values without accepting any previous key.
                    foreach (self::TABLES as $table => [$id, $columns]) {
                        $stage = $table;
                        if ($this->scan($table, $id, $columns, $current, $current, false) !== 0) {
                            throw new RuntimeException('Verification failed');
                        }
                    }
                }

                return $total;
            });
        } catch (DecryptException) {
            $this->error("Cannot decrypt a value in {$stage}. Check the previous keys and data integrity. No changes committed.");

            return self::FAILURE;
        } catch (Throwable) {
            // Database errors can include bound parameters. Do not print or log them.
            $this->error("Rotation failed at {$stage}. Check configuration, schema and locks. Verify before retrying.");

            return self::FAILURE;
        }

        $this->info($apply ? "Rows re-encrypted or reindexed: {$changed}" : "Rows requiring changes: {$changed}");

        return self::SUCCESS;
    }

    private function encrypter(#[\SensitiveParameter] string $key): Encrypter
    {
        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
        if ($raw === false) {
            throw new RuntimeException('Invalid key encoding');
        }

        return new Encrypter($raw, config('app.cipher'));
    }

    private function scan(string $table, string $id, array $columns, Encrypter $current, Encrypter $reader, bool $apply): int
    {
        $fields = [$id, ...$columns];
        if ($table === 'external_identities') {
            $fields[] = 'phone_lookup_hash';
        }
        // Images can be several MB. Never load an entire batch of them.
        $size = $table === 'forum_comment_images' ? 1 : 100;
        $count = 0;
        foreach (DB::table($table)->select($fields)->lazyById($size, $id) as $row) {
            $updates = [];
            foreach ($columns as $column) {
                if ($row->$column === null) {
                    continue;
                }
                // Both Eloquent encrypted casts (including JSON) and images use raw strings.
                try {
                    $plain = $current->decryptString($row->$column);
                } catch (DecryptException) {
                    $plain = $reader->decryptString($row->$column);
                    $updates[$column] = $current->encryptString($plain);
                }
                if ($column === 'phone_encrypted') {
                    $hash = hash_hmac('sha256', $plain, (string) config('app.key'));
                    if ($hash !== $row->phone_lookup_hash) {
                        $updates['phone_lookup_hash'] = $hash;
                    }
                }
                unset($plain);
            }
            if ($updates !== []) {
                $count++;
                if ($apply && DB::table($table)->where($id, $row->$id)->update($updates) !== 1) {
                    throw new RuntimeException('Row changed during rotation');
                }
            }
        }

        return $count;
    }
}
