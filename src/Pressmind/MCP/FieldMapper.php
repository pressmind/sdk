<?php

declare(strict_types=1);

namespace Pressmind\MCP;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/** Projects only explicitly configured editorial fields. Never serializes ORM objects. */
final class FieldMapper
{
    private const TYPES = [
        'string', 'text', 'integer', 'float', 'boolean', 'date', 'datetime',
        'picture', 'file', 'categorytree', 'objectlink',
    ];

    public static function validate(array $field): void
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/D', $field['field'] ?? '') ||
            !in_array($field['type'] ?? null, self::TYPES, true) ||
            ($field['type'] === 'objectlink' && !is_int($field['target'] ?? null))) {
            throw new InvalidArgumentException('Invalid MCP field or missing objectlink target.');
        }
    }

    public function __construct(private string $siteUrl)
    {
    }

    /** The link resolver checks the target profile and its public search index. */
    public function project(object $data, array $fields, callable $resolveLink): array
    {
        $out = [];
        foreach ($fields as $key => $field) {
            $value = $data->{$field['field']} ?? null;
            $values = is_array($value) ? $value : [$value];
            $mapped = [];
            foreach ($values as $entry) {
                if ($entry === null) {
                    continue;
                }
                $item = $this->convert($entry, $field, $resolveLink);
                if ($item !== null && $item !== '') {
                    $mapped[] = $item;
                }
            }
            if ($mapped) {
                $out[$key] = !empty($field['multiple']) ? $mapped : $mapped[0];
            }
        }
        return $out;
    }

    private function convert(mixed $value, array $field, callable $resolveLink): mixed
    {
        if (is_scalar($value)) {
            return match ($field['type']) {
                'string' => (string) $value,
                'text' => trim(html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                'integer' => filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE),
                'float' => filter_var($value, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE),
                'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
                'date', 'datetime' => $this->date((string) $value, $field['type']),
                default => null,
            };
        }
        if ($value instanceof DateTimeInterface && in_array($field['type'], ['date', 'datetime'], true)) {
            return $value->format($field['type'] === 'date' ? 'Y-m-d' : DATE_ATOM);
        }
        if (!is_object($value)) {
            return null;
        }
        if ($field['type'] === 'objectlink' && !empty($value->id_media_object_link)) {
            return $resolveLink($field['target'], (string) $value->id_media_object_link);
        }
        if ($field['type'] === 'categorytree' && isset($value->id_item)) {
            return ['id' => (string) $value->id_item, 'name' => $value->item->name ?? null,
                'parent_id' => $value->item->id_parent ?? null];
        }
        if (!in_array($field['type'], ['picture', 'file'], true) || !empty($value->disabled) || !method_exists($value, 'getUri')) {
            return null;
        }
        $picture = $field['type'] === 'picture';
        $url = $picture ? $value->getUri($field['derivative'] ?? null) : $value->getUri();
        if (!is_string($url) || $url === '') {
            return null;
        }
        if (!preg_match('~^https?://~i', $url)) {
            $url = rtrim($this->siteUrl, '/') . '/' . ltrim($url, '/');
        }
        return $picture
            ? [
                'url' => $url, 'title' => $value->title ?? null, 'alt' => $value->alt ?? null,
                'caption' => $this->convert($value->caption ?? null, ['type' => 'text'], $resolveLink),
            ]
            : ['url' => $url, 'name' => $value->file_name ?? null, 'mime_type' => $value->mime_type ?? null];
    }

    private function date(string $value, string $type): ?string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ].*)?$/D', $value, $matches)
            || !checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            return null;
        }
        try {
            return (new DateTimeImmutable($value))->format($type === 'date' ? 'Y-m-d' : DATE_ATOM);
        } catch (\Exception) {
            return null;
        }
    }
}
