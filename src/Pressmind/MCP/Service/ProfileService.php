<?php

declare(strict_types=1);

namespace Pressmind\MCP\Service;

use InvalidArgumentException;
use Pressmind\MCP\FieldMapper;
use Pressmind\MCP\ObjectTypeProfiles;
use Pressmind\ORM\Object\MediaObject;
use Pressmind\Search\Condition\MongoDB\OfferState;
use Pressmind\Search\Query;
use Pressmind\Search\Query\Filter;

class ProfileService
{
    private array $search;

    public function __construct(private ObjectTypeProfiles $profiles, private string $siteUrl)
    {
        $this->search = $profiles->config['search'] ?? [];
    }

    public function execute(string $tool, array $args): array
    {
        $typeId = $this->profiles->resolve($tool, $args['object_type'] ?? null);
        unset($args['object_type']);
        $type = $this->profiles->type($typeId);
        return Query::isolated(function () use ($tool, $typeId, $type, $args) {
            Query::$group_keys = $this->search['group_keys'] ?? null;
            Query::$language_code = $this->search['language_code'] ?? null;
            Query::$touristic_origin = $this->search['touristic_origin'] ?? 0;
            Query::$agency_id_price_index = $this->search['agency_id_price_index'] ?? null;
            Query::$calendar_show_departures = false;
            Query::$atlas_active = $this->search['atlas']['active'] ?? false;
            Query::$atlas_definition = $this->search['atlas']['definition'] ?? null;
            $result = match ($tool) {
                'search' => $this->search($typeId, $type, $args),
                'get_categories', 'get_filter_options' => $this->facets($tool, $typeId, $type, $args),
                default => $this->product($tool, $typeId, $type, $args),
            };
            $context = ['object_type' => $type['alias']];
            if (isset($this->profiles->config['locale'])) {
                $context['locale'] = $this->profiles->config['locale'];
            }
            return $context + $result;
        });
    }

    private function search(int $typeId, array $type, array $args): array
    {
        $args = $this->profiles->searchArguments($typeId, $args);
        $config = $this->search;
        $config['profile_search_title'] = $type['search_title'] ?? 'name';
        $config['profile_bookable_only'] = isset($type['touristic']) ? ($type['touristic']['bookable_only'] ?? true) : null;
        $config['profile_state_labels'] = $type['touristic']['state_labels'] ?? [];
        $config['results_with_date_range'] = $type['touristic']['results_with_date_range'] ?? 'departures';
        $result = (new SearchService($config, $this->siteUrl))->search($args);
        if (!isset($type['touristic'])) {
            foreach ($result['results'] as &$row) {
                unset($row['price'], $row['duration'], $row['departure_date']);
            }
        } else {
            foreach ($result['results'] as &$row) {
                $row['price_basis'] = $type['touristic']['price_basis'] ?? 'unspecified';
            }
            if (isset($this->profiles->config['currency'])) {
                $result['currency'] = $this->profiles->config['currency'];
            }
        }
        return $result;
    }

    protected function query(Filter $filter): array
    {
        return Query::getResult($filter);
    }

    private function facets(string $tool, int $typeId, array $type, array $args): array
    {
        $filter = new Filter();
        $filter->request = ['pm-ot' => (string) $typeId];
        $filter->occupancy = $type['touristic']['default_occupancy'] ?? null;
        if (isset($type['touristic'])) {
            $filter->custom_conditions[] = new OfferState($type['touristic']['bookable_only'] ?? true);
        }
        $filter->getFilters = $filter->returnFiltersOnly = true;
        $data = $this->query($filter);
        if ($tool === 'get_filter_options') {
            $options = ['filters' => $type['filters']];
            foreach (['price', 'duration'] as $name) {
                if (array_intersect([$name . '_min', $name . '_max'], $type['filters'])) {
                    $options[$name] = ['min' => $data[$name . '_min'] ?? null, 'max' => $data[$name . '_max'] ?? null];
                }
            }
            if (isset($options['price'])) {
                $options['price']['currency'] = $this->profiles->config['currency'] ?? null;
                $options['price']['price_basis'] = $type['touristic']['price_basis'] ?? 'unspecified';
            }
            if (in_array('date_from', $type['filters'], true)) {
                foreach (['min', 'max'] as $bound) {
                    $date = $data['departure_' . $bound] ?? null;
                    $options['departure'][$bound] = $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : null;
                }
            }
            foreach (['board_type', 'transport_type'] as $name) {
                if (in_array($name, $type['filters'], true)) {
                    $options[$name . 's'] = [];
                    foreach ($data[$name . 's'] ?? [] as $key => $option) {
                        $options[$name . 's'][] = ['id' => (string) ($option->_id ?? $key), 'name' => $option->name ?? $key];
                    }
                }
            }
            return $options;
        }

        $alias = $args['field_name'] ?? null;
        if ($alias === null && !isset($args['parent_id'])) {
            return ['available_fields' => array_keys(array_intersect($type['categories'], array_keys($data['categories'] ?? [])))];
        }
        $field = $type['categories'][$alias] ?? throw new InvalidArgumentException('Choose a field from get_categories.');
        $rows = [];
        foreach ($data['categories'][$field] ?? [] as $level) {
            foreach ($level as $item) {
                if (isset($args['parent_id']) && (string) $item->id_parent !== $args['parent_id']) {
                    continue;
                }
                $rows[] = ['id' => (string) $item->id_item, 'name' => $item->name ?? '',
                    'id_parent' => $item->id_parent ?? null, 'count' => $item->count_in_system ?? null];
            }
        }
        return ['field_name' => $alias, 'categories' => $rows];
    }

    /** ORM reads by ID do not apply the public index's group and visibility constraints. */
    private function indexed(int $typeId, string $id): ?array
    {
        if (!preg_match('/^[1-9][0-9]{0,17}$/D', $id)) {
            return null;
        }
        $filter = new Filter();
        $filter->request = ['pm-ot' => (string) $typeId, 'pm-id' => $id];
        $filter->occupancy = null;
        $profile = $this->profiles->type($typeId);
        if (isset($profile['touristic'])) {
            $filter->custom_conditions[] = new OfferState($profile['touristic']['bookable_only'] ?? true);
        }
        $filter->page_size = 1;
        $item = $this->query($filter)['items'][0] ?? null;
        if (!$item || (string) $item['id_media_object'] !== $id || (int) $item['id_object_type'] !== $typeId) {
            return null;
        }
        return $item;
    }

    protected function load(int $id): MediaObject
    {
        return new MediaObject($id, true);
    }

    private function product(string $tool, int $typeId, array $type, array $args): array
    {
        $id = $args['id'];
        $item = $this->indexed($typeId, $id);
        if ($item === null) {
            throw new InvalidArgumentException('Object unavailable.');
        }
        if ($tool === 'fetch') {
            $object = $this->load((int) $id);
            $data = $object->getDataForLanguage(Query::$language_code);
            $mapper = new FieldMapper($this->siteUrl);
            $fields = $data ? $mapper->project($data, $type['fields'], function (int $target, string $linkedId) {
                $profile = $this->profiles->forTool('fetch')[$target] ?? null;
                if (!$profile || !$this->indexed($target, $linkedId)) {
                    return null;
                }
                return ['object_type' => $profile['alias'], 'id' => $linkedId];
            }) : [];
            if (isset($type['touristic']['itinerary_section'])) {
                $days = ProfileItinerary::days($object->getItinerarySteps(), $type['touristic']['itinerary_section'], Query::$language_code);
                if ($days) {
                    $fields['itinerary_days'] = $days;
                }
            }
            $url = $item['url'] ?? '';
            if ($url !== '' && !preg_match('~^https?://~i', $url)) {
                $url = rtrim($this->siteUrl, '/') . '/' . ltrim($url, '/');
            }
            return ['id' => $id, 'url' => $url, 'fields' => (object) $fields];
        }
        if (in_array($tool, ['get_calendar', 'get_cheapest_prices'], true)) {
            return (new ProfilePrices($this->profiles->config['currency'] ?? null))
                ->get((int) $id, $type['touristic'] ?? [], $args, $tool === 'get_calendar');
        }
        $service = new ProductService($this->siteUrl);
        $package = $args['id_booking_package'] ?? null;
        if ($tool === 'get_starting_points') {
            $result = $service->getStartingPoints((int) $id, $package);
            $result['entries'] = array_values(array_filter($result['entries'], static fn($e) => empty($e['transport']['dont_use_for_offers'])));
            return $result;
        }
        $result = $service->getTouristicOptions((int) $id, $package, $args['type'] ?? null);
        $options = array_filter($result['options'], static fn($o) => !in_array((int) $o['state'], [0, 4, 5], true));
        return ['id_media_object' => $id, 'options' => array_values($options)];
    }
}
