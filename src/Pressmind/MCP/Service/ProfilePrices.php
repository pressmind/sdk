<?php

declare(strict_types=1);

namespace Pressmind\MCP\Service;

use DateTime;
use InvalidArgumentException;
use Pressmind\MCP\ObjectTypeProfiles;
use Pressmind\ORM\Object\MediaObject;
use Pressmind\Search\CheapestPrice;
use Pressmind\Search\Query;

/** Use the same price selection for calendar days and individual offers. */
class ProfilePrices
{
    public function __construct(private ?string $currency)
    {
    }

    public static function stateLabels(array $overrides): array
    {
        return $overrides + [
            CheapestPrice::STATE_BOOKABLE => 'Bookable',
            CheapestPrice::STATE_REQUEST => 'On request',
        ];
    }

    protected function rows(int $id, CheapestPrice $filter, array $order): iterable
    {
        $product = new MediaObject($id, false);
        // Keep memory bounded for products with many departures and combinations.
        for ($offset = 0; ; $offset += 100) {
            $rows = $product->getCheapestPrices($filter, $order + ['id' => 'ASC'], [$offset, 100]);
            yield from $rows;
            if (count($rows) < 100) {
                break;
            }
        }
    }

    public function get(int $id, array $settings, array $args, bool $calendar): array
    {
        $args = ObjectTypeProfiles::ranges($args);
        $filter = new CheapestPrice();
        $filter->state = ($settings['bookable_only'] ?? true) ? CheapestPrice::STATE_BOOKABLE : null;
        $filter->state_fallback_order = [];
        $filter->occupancies_disable_fallback = true;
        $filter->occupancies = [$args['occupancy'] ?? $settings['default_occupancy'] ?? 2];
        $filter->id_booking_package = $args['id_booking_package'] ?? null;
        $filter->agency = Query::$agency_id_price_index;
        if (isset($args['month'])) {
            if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $args['month'])) {
                throw new InvalidArgumentException('Use YYYY-MM.');
            }
            $filter->date_from = new DateTime($args['month'] . '-01');
            $filter->date_to = (clone $filter->date_from)->modify('last day of this month');
        } elseif (isset($args['date_from'])) {
            $filter->date_from = new DateTime($args['date_from']);
            $filter->date_to = new DateTime($args['date_to']);
        }
        if (isset($args['price_max'])) {
            $filter->price_from = $args['price_min'];
            $filter->price_to = $args['price_max'];
        }
        if (isset($args['duration_min'])) {
            $filter->duration_from = $args['duration_min'];
            $filter->duration_to = $args['duration_max'];
        }
        if (isset($args['transport_type'])) {
            $filter->transport_types = [$args['transport_type']];
        }
        $order = match ($args['order'] ?? '') {
            'date_departure-desc' => ['date_departure' => 'DESC', 'price_total' => 'ASC'],
            'date_departure-asc' => ['date_departure' => 'ASC', 'price_total' => 'ASC'],
            'price-desc' => ['price_total' => 'DESC', 'date_departure' => 'ASC'],
            default => ['price_total' => 'ASC', 'date_departure' => 'ASC'],
        };
        $today = new DateTime('today');
        $labels = self::stateLabels($settings['state_labels'] ?? []);
        $rows = [];
        foreach ($this->rows($id, $filter, $order) as $cp) {
            if ($cp->is_virtual_created_price || $cp->date_departure < $today
                || (int) $cp->id_origin !== (int) Query::$touristic_origin
                || !in_array((int) $cp->state, [CheapestPrice::STATE_BOOKABLE, CheapestPrice::STATE_REQUEST], true)
                || ($filter->state !== null && (int) $cp->state !== $filter->state)) {
                continue;
            }
            $date = $cp->date_departure->format('Y-m-d');
            $row = [
                'date_departure' => $date, 'date_arrival' => $cp->date_arrival?->format('Y-m-d'),
                'price_total' => $cp->price_total, 'duration' => $cp->duration, 'state' => $cp->state,
                'price_basis' => $settings['price_basis'] ?? 'unspecified',
                'state_label' => $labels[(int) $cp->state],
                'id_option' => $cp->id_option !== null ? (string) $cp->id_option : null,
                'option_name' => $cp->option_name, 'option_occupancy' => $cp->option_occupancy,
                'id_date' => $cp->id_date, 'id_booking_package' => $cp->id_booking_package,
                'id_housing_package' => $cp->id_housing_package, 'transport_type' => $cp->transport_type,
            ];
            if ($calendar) {
                $rows[$date] ??= $row;
            } else {
                $rows[] = $row;
                if (count($rows) >= ($args['limit'] ?? 10)) {
                    break;
                }
            }
        }
        if ($calendar) {
            ksort($rows);
        }
        return ['id_media_object' => (string) $id, 'currency' => $this->currency, 'total' => count($rows),
            ($calendar ? 'dates' : 'prices') => array_values($rows)];
    }
}
