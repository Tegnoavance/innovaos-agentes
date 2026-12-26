<?php
// Copiar a env.php. No guardar secretos reales en Git.
return [
    'APP_NAME' => 'InnovaOS',
    'APP_URL' => 'https://ejemplo.com',
    // Generar con: php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
    'APP_KEY' => 'REEMPLAZAR_CON_32_BYTES_EN_BASE64',
    'DB_HOST' => 'localhost',
    'DB_PORT' => 3306,
    'DB_NAME' => 'innovaos',
    'DB_USER' => 'innovaos',
    'DB_PASS' => '',
    'SESSION_SECURE' => true,
    // Tarifas USD por millón de tokens: completar según el proveedor contratado.
    // Sin tarifa explícita, se bloquean las generaciones para proteger el presupuesto.
    // Cota USD por llamada multimedia (no por millón de tokens), según tu contrato.
    // Sin tarifa explícita se bloquea esa generación. Incluye margen suficiente.
    'MEDIA_PRICES' => [
        // 'freepik:mystic' => 0.00,
        // 'freepik:flux' => 0.00,
        // 'freepik:magnific' => 0.00,
        // 'openai:gpt-image-1' => 0.00,
        // 'video:ID_EXACTO_DEL_MODELO' => 0.00,
    ],
    'LLM_PRICES' => [
        // 'openai:modelo-exacto' => ['input' => 0.0, 'output' => 0.0],
        // 'anthropic:modelo-exacto' => ['input' => 0.0, 'output' => 0.0],
    ],
];
