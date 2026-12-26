<?php
declare(strict_types=1);
namespace App\Agents;
interface AgentInterface {
    public function getMetadata(): array;
    public function checkRequirements(): array;
    public function run(array $payload): array;
}
