<?php

namespace App\Services;

use App\Models\DiscourseUserContact;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use ZipArchive;

final class ResidentImport
{
    private function phone(string $value): ?string
    {
        $digits = preg_replace('/[\s().-]/u', '', trim($value));

        // Excel may discard the leading zero in numeric cells.
        return preg_match('/\A(?:0|\+?84)?([35789]\d{8})\z/', $digits, $match) ? $match[1] : null;
    }

    public function preview(UploadedFile $file, string $forumKey): array
    {
        $rows = $this->rows($file);
        $index = [];
        foreach (DiscourseUserContact::where('forum_key', $forumKey)->with('zaloIdentity')->lazyById() as $contact) {
            $zalo = $contact->zaloIdentity;
            foreach ([$contact->phone, $zalo?->hasSharedMiniAppPhone() ? $zalo->phone_encrypted : null] as $value) {
                if ($phone = $this->phone((string) $value)) {
                    $index[$phone][$contact->discourse_user_id] = true;
                }
            }
        }

        $result = [];
        foreach ($rows as $row => $value) {
            $phone = $this->phone($value);
            $ids = array_keys($index[$phone] ?? []);
            $result[] = [
                'row' => $row,
                'phone' => $phone ? '0'.$phone : '',
                'id' => count($ids) === 1 ? (string) $ids[0] : null,
                'error' => match (true) {
                    ! $phone => 'Số không hợp lệ',
                    ! $ids => 'Không tìm thấy tài khoản',
                    count($ids) > 1 => 'Trùng nhiều tài khoản',
                    default => null,
                },
            ];
        }

        return $result;
    }

    private function xml(ZipArchive $zip, string $path): SimpleXMLElement
    {
        $size = $zip->statName($path)['size'] ?? 0;
        if (! $size || $size > 4_000_000) {
            $this->invalid();
        }
        $raw = $zip->getFromName($path, 4_000_000);
        if (! $raw || str_contains($raw, "\0") || stripos($raw, '<!DOCTYPE') !== false) {
            $this->invalid();
        }
        $xml = simplexml_load_string($raw, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($xml === false) {
            $this->invalid();
        }

        return $xml;
    }

    private function cellText(SimpleXMLElement $cell): string
    {
        $text = (string) $cell->t;
        foreach ($cell->r as $run) {
            $text .= (string) $run->t;
        }

        return trim($text);
    }

    private function rows(UploadedFile $file): array
    {
        $zip = new ZipArchive();
        if ($zip->open($file->getRealPath(), ZipArchive::RDONLY) !== true) {
            $this->invalid();
        }
        try {
            $strings = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                foreach ($this->xml($zip, 'xl/sharedStrings.xml')->si as $entry) {
                    $strings[] = $this->cellText($entry);
                }
            }
            $sheet = $this->xml($zip, 'xl/worksheets/sheet1.xml');
            $rows = [];
            $column = 'A';
            $first = true;
            foreach ($sheet->sheetData->row as $row) {
                $cells = [];
                foreach ($row->c as $cell) {
                    $key = preg_replace('/[0-9]/', '', (string) $cell['r']);
                    $value = match ((string) $cell['t']) {
                        's' => $strings[(int) $cell->v] ?? '',
                        'inlineStr' => $this->cellText($cell->is),
                        default => trim((string) $cell->v),
                    };
                    if ($value !== '') {
                        $cells[$key] = $value;
                    }
                }
                if (! $cells) {
                    continue;
                }
                if ($first) {
                    $first = false;
                    foreach ($cells as $key => $label) {
                        $header = preg_replace('/[^a-z]/', '', strtolower(Str::ascii($label, 'vi')));
                        if (in_array($header, ['sdt', 'sodienthoai', 'phone', 'phonenumber', 'mobile'], true)) {
                            $column = $key;
                            continue 2;
                        }
                    }
                }
                $rows[(int) $row['r']] = $cells[$column] ?? '';
                if (count($rows) > 500) {
                    throw ValidationException::withMessages(['file' => 'Mỗi lần chỉ nhập tối đa 500 dòng.']);
                }
            }
            if (! $rows) {
                $this->invalid();
            }

            return $rows;
        } finally {
            $zip->close();
        }
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['file' => 'Không đọc được dữ liệu. Hãy lưu lại dưới dạng .xlsx với một trang tính có dữ liệu.']);
    }
}
