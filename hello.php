<?php

function getEnvironmentValue(string $name): ?string
{
    $value = getenv($name);
    if ($value !== false && $value !== '') {
        return $value;
    }

    foreach ([$_ENV[$name] ?? null, $_SERVER[$name] ?? null] as $value) {
        if (is_string($value) && $value !== '') {
            return $value;
        }
    }

    $envFile = __DIR__ . '/.env';
    if (!is_file($envFile)) {
        return null;
    }

    $lines = file($envFile, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        fwrite(STDERR, "Unable to read the .env file.\n");
        exit(1);
    }

    foreach ($lines as $line) {
        if (preg_match('/^\s*(?:export\s+)?' . preg_quote($name, '/') . '\s*=\s*(.*?)\s*$/', $line, $matches)) {
            $value = trim($matches[1]);
            if (
                strlen($value) >= 2
                && (($value[0] === '"' && substr($value, -1) === '"')
                    || ($value[0] === "'" && substr($value, -1) === "'"))
            ) {
                $value = substr($value, 1, -1);
            }

            return $value;
        }
    }

    return null;
}

$webhookUrl = getEnvironmentValue('DISCORD_WEBHOOK_URL');

if ($webhookUrl === null || $webhookUrl === '') {
    fwrite(STDERR, "Set DISCORD_WEBHOOK_URL in the process environment or /app/.env first.\n");
    exit(1);
}

$urlParts = parse_url($webhookUrl);
if (
    $urlParts === false
    || ($urlParts['scheme'] ?? '') !== 'https'
    || ($urlParts['host'] ?? '') !== 'discord.com'
    || !preg_match('~^/api/webhooks/\d+/[^/]+$~', $urlParts['path'] ?? '')
) {
    fwrite(STDERR, "DISCORD_WEBHOOK_URL must be a valid Discord webhook URL.\n");
    exit(1);
}

if (!function_exists('curl_init')) {
    fwrite(STDERR, "PHP's cURL extension is required.\n");
    exit(1);
}

$payload = json_encode(['content' => 'Hello!']);
$curl = curl_init($webhookUrl);

curl_setopt_array($curl, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $payload,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 20,
]);

$response = curl_exec($curl);
$curlError = $response === false;
$curlErrorNumber = curl_errno($curl);
$statusCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);

if ($curlError) {
    fwrite(STDERR, "Failed to send the Discord webhook request (cURL error {$curlErrorNumber}).\n");
    exit(1);
}

if ($statusCode < 200 || $statusCode >= 300) {
    fwrite(STDERR, "Discord returned HTTP status {$statusCode}.\n");
    exit(1);
}

fwrite(STDOUT, "Hello message sent successfully.\n");
