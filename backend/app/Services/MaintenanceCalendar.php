<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;

final class MaintenanceCalendar
{
    public function __construct(private readonly DiscoursePublicReader $reader, private readonly PublicForumContent $content) {}

    public function month(string $month): array
    {
        $settings = DiscourseMiniAppSettings::current();
        $category = DiscourseMiniAppSettings::memberCategoryIds($settings)['maintenance'] ?? null;
        abort_unless($this->reader->isMember() && $category !== null, 404);
        $zone = new DateTimeZone('Asia/Ho_Chi_Minh');
        $from = new DateTimeImmutable($month.'-01 00:00:00', $zone);
        $until = $from->modify('+1 month');
        $query = http_build_query([
            'category_id' => $category,
            'include_subcategories' => 'false',
            'after' => $from->modify('-1 second')->format(DATE_ATOM),
            'before' => $until->format(DATE_ATOM),
        ]);
        $data = $this->reader->fetch($settings['base_url'], '/discourse-post-event/events.json?'.$query);
        abort_unless(is_array($data['events'] ?? null), 503);
        $events = [];
        foreach ($data['events'] as $event) {
            $topic = $event['post']['topic'] ?? null;
            if (! is_array($topic) || ! $this->reader->canPreview($topic)
                || DiscoursePublicReader::id($event['category_id'] ?? $topic['category_id'] ?? null) !== $category
                || ! empty($event['is_private']) || ($event['status'] ?? '') === 'private'
                || ! empty($event['post']['hidden']) || ! empty($event['post']['deleted_at'])) {
                continue;
            }
            $title = $this->content->text($event['name'] ?? '', 240) ?: $this->content->text($topic['title'], 240);
            $dates = is_array($event['occurrences'] ?? null) ? $event['occurrences'] : [];
            $dates[] = $event;
            foreach ($dates as $date) {
                $start = $this->localTime($date['starts_at'] ?? null, $zone);
                $end = $this->localTime($date['ends_at'] ?? null, $zone);
                if (! $start || $start >= $until || ($start < $from && (! $end || $end <= $from))) {
                    continue;
                }
                $events[$topic['id'].'-'.$start->getTimestamp()] = [
                    'topic_id' => (string) $topic['id'],
                    'title' => $title,
                    'start' => $start->format('Y-m-d H:i'),
                    'end' => $end && $end > $start ? $end->format('Y-m-d H:i') : null,
                    'all_day' => ($event['all_day'] ?? false) || strlen($date['starts_at']) === 10,
                ];
            }
        }
        usort($events, fn ($a, $b) => $a['start'] <=> $b['start']);

        return ['month' => $month, 'events' => $events];
    }

    private function localTime(mixed $value, DateTimeZone $zone): ?DateTimeImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}.*)?$/D', $value)) {
            return null;
        }
        try {
            return (new DateTimeImmutable($value, $zone))->setTimezone($zone);
        } catch (\Exception) {
            return null;
        }
    }
}
