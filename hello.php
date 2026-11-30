<?php

$webhookUrl = getenv('DISCORD_WEBHOOK_URL');

if ($webhookUrl === false || $webhookUrl === '') {
    fwrite(STDERR, "Set the DISCORD_WEBHOOK_URL environment variable first.\n");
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
