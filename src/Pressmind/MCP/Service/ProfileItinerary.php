<?php

declare(strict_types=1);

namespace Pressmind\MCP\Service;

/** Project only the configured section of the base itinerary in step order. */
final class ProfileItinerary
{
    public static function days(iterable $steps, string $sectionName, ?string $language): array
    {
        $days = [];
        $next = 1;
        foreach ($steps as $step) {
            if (!empty($step->id_variant) || !in_array($step->type, ['course', 'course_port'], true)) {
                continue;
            }
            $start = $next;
            // Each board record represents one day. Keep gaps if a step has no public text.
            $next += max(1, count($step->board ?? []));
            foreach ($step->sections ?? [] as $section) {
                if ($section->varname !== $sectionName || ($section->language ?? null) !== $language) {
                    continue;
                }
                $title = self::text($section->content->headline ?? '');
                $description = self::text($section->content->description ?? '');
                if ($title !== '' || $description !== '') {
                    $days[] = [
                        'day_from' => $start, 'day_to' => $next - 1,
                        'title' => $title, 'description' => $description,
                    ];
                    break;
                }
            }
        }
        return $days;
    }

    private static function text(string $html): string
    {
        $html = preg_replace('~<(?:br\b[^>]*|/(?:p|div|li|h[1-6]))>~i', ' ', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text));
    }
}
