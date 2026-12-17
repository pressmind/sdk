<?php

declare(strict_types=1);

namespace Pressmind\Search\Condition\MongoDB;

/** Indexer maps bookable/request/stop to 100/200/300, unlike the SQL price table. */
final class OfferState
{
    private array $states;

    public function __construct(bool $bookableOnly)
    {
        $this->states = $bookableOnly ? [100] : [100, 200];
    }

    public function getType(): string
    {
        return 'OfferState';
    }

    public function getQuery(string $type = 'first_match'): ?array
    {
        return match ($type) {
            'first_match' => ['prices' => ['$elemMatch' => ['state' => ['$in' => $this->states]]]],
            'prices_filter' => [['$in' => ['$$this.state', $this->states]]],
            default => null,
        };
    }
}
