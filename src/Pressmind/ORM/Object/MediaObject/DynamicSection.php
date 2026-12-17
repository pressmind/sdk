<?php

namespace Pressmind\ORM\Object\MediaObject;

use Pressmind\ORM\Object\AbstractObject;
use Pressmind\Registry;
use Pressmind\HelperFunctions;

/** One formatted Webcore value for a media object, language, field and departure period. */
class DynamicSection extends AbstractObject
{
    private const TABLE = 'pmt2core_media_object_dynamic_sections';

    protected $_definitions = [
        'class' => ['name' => self::class],
        'database' => [
            'table_name' => self::TABLE,
            'primary_key' => 'id',
            'indexes' => [
                'media_object_field' => ['type' => 'index', 'columns' => ['id_media_object', 'language', 'var_name']],
            ],
        ],
        'properties' => [
            'id' => ['name' => 'id', 'type' => 'integer', 'required' => true, 'validators' => [['name' => 'maxlength', 'params' => 22]]],
            'id_media_object' => ['name' => 'id_media_object', 'type' => 'integer', 'required' => true, 'validators' => [['name' => 'maxlength', 'params' => 22]]],
            'language' => ['name' => 'language', 'type' => 'string', 'required' => true, 'validators' => [['name' => 'maxlength', 'params' => 32]]],
            'var_name' => ['name' => 'var_name', 'type' => 'string', 'required' => true, 'validators' => [['name' => 'maxlength', 'params' => 255]]],
            'section' => ['name' => 'section', 'type' => 'string', 'required' => true, 'validators' => [['name' => 'maxlength', 'params' => 16]]],
            'relative_date' => ['name' => 'relative_date', 'type' => 'boolean', 'required' => false],
            'valid_from_departure' => ['name' => 'valid_from_departure', 'type' => 'date', 'required' => false],
            'valid_to_departure' => ['name' => 'valid_to_departure', 'type' => 'date', 'required' => false],
            'value' => ['name' => 'value', 'type' => 'longtext', 'required' => true],
            'field_columns' => ['name' => 'field_columns', 'type' => 'longtext', 'required' => false],
        ],
    ];

    /** Old Webcore versions can also set section_control on a resolved static "default" value. */
    public static function isDepartureRow(object $field): bool
    {
        return ($field->section_control ?? false) === true && ($field->section ?? null) === 'dynamic';
    }

    /** Keep attachment relations for multiple periods of the same field separate. */
    public static function attachmentSectionName(object $field): string
    {
        return 'pressmind:departure:' . $field->valid_from_departure . ':' . $field->valid_to_departure;
    }

    /** Only remove references associated with an actual previously imported departure period. */
    public static function clearAttachmentRelations(int $idMediaObject): void
    {
        $db = Registry::getInstance()->get('db');
        $prefix = $db->getTablePrefix();
        $db->execute('DELETE a FROM ' . $prefix . 'pmt2core_attachment_to_media_object a
            JOIN ' . $prefix . self::TABLE . " s ON a.id_media_object = s.id_media_object
            AND a.language = s.language AND BINARY a.var_name = BINARY s.var_name
            AND a.section_name = CONCAT('pressmind:departure:',
                IF(s.relative_date, RIGHT(s.valid_from_departure, 5), COALESCE(s.valid_from_departure, '')), ':',
                IF(s.relative_date, RIGHT(s.valid_to_departure, 5), COALESCE(s.valid_to_departure, '')))
            WHERE s.id_media_object = ?", [$idMediaObject]);
    }

    /** Replace even an empty snapshot, so removed periods, fields and languages disappear. */
    public static function replaceForMediaObject(int $idMediaObject, array $rows): void
    {
        $byLanguageAndField = [];
        $relative = null;
        foreach ($rows as $row) {
            $mode = $row['relative_date'] ?? false;
            if ($relative !== null && $mode !== $relative) {
                throw new \UnexpectedValueException('Mixed departure date modes for media object ' . $idMediaObject);
            }
            $relative = $mode;
            $byLanguageAndField[$row['language']][$row['var_name']][] = $row;
        }
        foreach ($byLanguageAndField as $fields) {
            foreach ($fields as $name => $periods) {
                self::validateRanges($periods, $name);
            }
        }
        // DATE columns need a leap year. Only relative_date identifies an annual range.
        foreach ($rows as &$row) {
            if (!empty($row['relative_date'])) {
                $row['valid_from_departure'] = '2000-' . $row['valid_from_departure'];
                $row['valid_to_departure'] = '2000-' . $row['valid_to_departure'];
            }
            unset($row['relative_date']);
            $row['relative_date'] = (int) $relative;
        }
        unset($row);
        $db = Registry::getInstance()->get('db');
        $ownTransaction = !$db->inTransaction();
        if ($ownTransaction) {
            $db->beginTransaction();
        }
        try {
            // Serialize replacements/deletions for this object even when it has no existing periods.
            $found = $db->fetchOne('SELECT id FROM ' . $db->getTablePrefix() . 'pmt2core_media_objects WHERE id = ? LIMIT 1 FOR UPDATE', [$idMediaObject]);
            if ($found === null && $rows !== []) {
                throw new \RuntimeException('Cannot store departure sections without media object ' . $idMediaObject);
            }
            self::deleteForMediaObject($idMediaObject);
            foreach (array_chunk($rows, 250) as $chunk) {
                $db->batchInsert(self::TABLE, array_keys($chunk[0]), $chunk, false);
            }
            if ($ownTransaction) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                $db->rollback();
            }
            throw $e;
        }
    }

    /** Boundaries are inclusive. Empty gaps are allowed, overlapping periods are ambiguous. */
    public static function validateRanges(array $rows, string $name): void
    {
        $periods = [];
        $mode = null;
        foreach ($rows as $row) {
            if (!is_array($row) || !array_key_exists('valid_from_departure', $row) || !array_key_exists('valid_to_departure', $row)) {
                throw new \UnexpectedValueException('Missing departure dates for ' . $name);
            }
            $relative = array_key_exists('relative_date', $row) ? $row['relative_date'] : false;
            if (!is_bool($relative) || ($mode !== null && $mode !== $relative)) {
                throw new \UnexpectedValueException('Invalid departure date mode for ' . $name);
            }
            $mode = $relative;
            $from = $row['valid_from_departure'];
            $to = $row['valid_to_departure'];
            foreach ([$from, $to] as $date) {
                if (!$relative && $date === null) {
                    continue;
                }
                if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $relative ? '2000-' . $date : $date, $parts)
                    || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                    throw new \UnexpectedValueException('Invalid departure date for ' . $name);
                }
            }
            if ($from !== null && $to !== null && $from > $to) {
                if (!$relative) {
                    throw new \UnexpectedValueException('Reversed departure range for ' . $name);
                }
                $periods[] = [$from, '12-31'];
                $periods[] = ['01-01', $to];
            } else {
                $periods[] = [$from, $to];
            }
        }
        usort($periods, static fn(array $a, array $b): int => strcmp($a[0] ?? '', $b[0] ?? ''));
        foreach ($periods as $index => [$from, $to]) {
            if ($index > 0 && ($from === null || $previousEnd === null || $from <= $previousEnd)) {
                throw new \UnexpectedValueException('Overlapping departure ranges for ' . $name);
            }
            $previousEnd = $to;
        }
    }

    /** Same selection for field values and catalog assignments, independent of Webcore row order. */
    public static function selectForDeparture(array $rows, string $date): ?array
    {
        $last = null;
        foreach ($rows as $row) {
            $from = $row['valid_from_departure'];
            $to = $row['valid_to_departure'];
            if (!empty($row['relative_date'])) {
                $day = substr($date, 5);
                $matches = $from > $to ? ($day >= $from || $day <= $to) : ($day >= $from && $day <= $to);
            } else {
                $matches = ($from === null || $date >= $from) && ($to === null || $date <= $to);
                if ($last === null || $from > $last['valid_from_departure']) {
                    $last = $row;
                }
            }
            if ($matches) {
                $row['possibly_outdated'] = false;
                return $row;
            }
        }
        if ($last !== null && $last['valid_to_departure'] !== null && $date > $last['valid_to_departure']) {
            $last['possibly_outdated'] = true;
            return $last;
        }
        return null;
    }

    public static function deleteForMediaObject(int $idMediaObject): void
    {
        Registry::getInstance()->get('db')->delete(self::TABLE, ['id_media_object = ?', $idMediaObject]);
    }

    /** Return Webcore field rows in chronological order, keeping lists, objects, nulls and scalars. */
    public static function getRows(int $idMediaObject, string $language, string $varName, bool $matchPropertyName = false): array
    {
        $db = Registry::getInstance()->get('db');
        $table = $db->getTablePrefix() . self::TABLE;
        $query = 'SELECT var_name, section, language, relative_date, valid_from_departure, valid_to_departure, value, field_columns
            FROM ' . $table . ' WHERE id_media_object = ? AND language = ? AND var_name = CAST(? AS BINARY)
            ORDER BY valid_from_departure ASC, valid_to_departure ASC, id ASC';
        $language = strtolower($language);
        $rows = $db->fetchAll($query, [$idMediaObject, $language, $varName]);
        if (!$rows && $matchPropertyName) {
            // Older generated classes do not record the mapping (e.g. Reise-Termine -> reise_termine).
            $names = $db->fetchAll('SELECT DISTINCT CAST(var_name AS BINARY) AS var_name FROM ' . $table .
                ' WHERE id_media_object = ? AND language = ?', [$idMediaObject, $language]);
            $matches = [];
            foreach ($names as $candidate) {
                if (HelperFunctions::human_to_machine($candidate->var_name) === $varName) {
                    $matches[] = $candidate->var_name;
                }
            }
            if (count($matches) === 1) {
                $rows = $db->fetchAll($query, [$idMediaObject, $language, $matches[0]]);
            }
        }
        $result = [];
        foreach ($rows as $record) {
            $row = (array) $record;
            if (!empty($row['relative_date'])) {
                $row['relative_date'] = true;
                $row['valid_from_departure'] = substr($row['valid_from_departure'], 5);
                $row['valid_to_departure'] = substr($row['valid_to_departure'], 5);
            } else {
                unset($row['relative_date']);
            }
            $row['value'] = json_decode($row['value'], false, 512, JSON_THROW_ON_ERROR);
            if ($row['field_columns'] !== null) {
                $row['columns'] = json_decode($row['field_columns'], false, 512, JSON_THROW_ON_ERROR);
            }
            unset($row['field_columns']);
            $result[] = $row;
        }
        return $result;
    }
}
