<?php
declare(strict_types=1);

namespace FaoximaPay\Provider;

interface Provider
{
    public function capabilities(): array;

    public function create(array $order): array;

    public function find(string $orderRef): ?array;

    public function status(array $payment): array;

    public function callback(string $method, array $query, string $raw, array $headers): ?string;
}
