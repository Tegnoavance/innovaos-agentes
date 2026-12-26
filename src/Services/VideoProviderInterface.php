<?php
declare(strict_types=1);
namespace App\Services;

interface VideoProviderInterface {
    /** Solo desde el worker, después de confirmar un guion aprobado. */
    public function generate(array $asset): array;
    /** Consulta de una tarea existente; nunca inicia otra generación. */
    public function status(string $taskId): array;
}
