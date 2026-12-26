<?php
declare(strict_types=1);
namespace App\Services;
interface CrmAdapterInterface {
    public function source(): string;
    public function fetch(): array;
    public function normalize(array $payload,string $receivedAt): array;
}
