<?php

declare(strict_types=1);

namespace Pressmind\MCP;

use InvalidArgumentException;
use PhpMcp\Server\Attributes\McpTool;
use Pressmind\MCP\Service\ProfileService;

/** Named arguments are reflected by both php-mcp/server and the offline catalog generator. */
final class ProfileTools
{
    public function __construct(private ProfileService $service)
    {
    }

    #[McpTool(name: 'search', description: 'List public objects. Use get_categories for category IDs and page through the results.')]
    public function search(
        ?string $object_type = null, ?string $query = null, ?array $categories = null,
        ?string $date_from = null, ?string $date_to = null, ?string $date_expression = null,
        ?int $price_min = null, ?int $price_max = null, ?int $duration_min = null, ?int $duration_max = null,
        ?string $transport_type = null, ?string $board_type = null, ?string $order = null,
        ?int $occupancy = null, int $page = 1, ?int $page_size = null
    ): string {
        return $this->call(__FUNCTION__, get_defined_vars());
    }

    #[McpTool(name: 'get_categories', description: 'List category aliases for an object type, then get values and IDs for a selected alias.')]
    public function get_categories(?string $object_type = null, ?string $field_name = null, ?string $parent_id = null): string
    {
        return $this->call(__FUNCTION__, get_defined_vars());
    }

    #[McpTool(name: 'get_filter_options', description: 'Discover available ranges and choices for the selected type.')]
    public function get_filter_options(?string $object_type = null): string
    {
        return $this->call(__FUNCTION__, get_defined_vars());
    }

    #[McpTool(name: 'fetch', description: 'Get the configured public fields of one object, using its type and ID from search.')]
    public function fetch(string $id, ?string $object_type = null): string
    {
        return $this->call(__FUNCTION__, get_defined_vars());
    }

    #[McpTool(name: 'get_calendar', description: 'Get departure dates and the lowest available price per day.')]
    public function get_calendar(
        string $id, ?string $object_type = null, ?string $month = null,
        ?int $occupancy = null, ?string $id_booking_package = null
    ): string {
        return $this->call(__FUNCTION__, get_defined_vars());
    }

    #[McpTool(name: 'get_cheapest_prices', description: 'Get prices and package IDs for one product.')]
    public function get_cheapest_prices(
        string $id, ?string $object_type = null, ?string $date_from = null, ?string $date_to = null,
        ?int $price_min = null, ?int $price_max = null, ?int $duration_min = null, ?int $duration_max = null,
        ?int $occupancy = null, ?string $id_booking_package = null, ?string $order = null,
        ?string $transport_type = null, int $limit = 10
    ): string {
        return $this->call(__FUNCTION__, get_defined_vars());
    }

    #[McpTool(name: 'get_touristic_options', description: 'List extras, tickets and sightseeing options for one product or package.')]
    public function get_touristic_options(
        string $id, ?string $object_type = null, ?string $id_booking_package = null, ?string $type = null
    ): string {
        return $this->call(__FUNCTION__, get_defined_vars());
    }

    #[McpTool(name: 'get_starting_points', description: 'List departure and pick-up points for one product or package.')]
    public function get_starting_points(string $id, ?string $object_type = null, ?string $id_booking_package = null): string
    {
        return $this->call(__FUNCTION__, get_defined_vars());
    }

    private function call(string $tool, array $args): string
    {
        try {
            $result = $this->service->execute($tool, array_filter($args, static fn($v) => $v !== null));
            return json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (\Throwable) {
            // The MCP transport returns exception messages to anonymous clients.
            throw new \RuntimeException('Unable to retrieve public data.');
        }
    }
}
