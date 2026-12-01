<?php

function fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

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
        fail('Unable to read the .env file.');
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

function getDiscordWebhookUrl(): string
{
    $webhookUrl = getEnvironmentValue('DISCORD_WEBHOOK_URL');
    if ($webhookUrl === null || $webhookUrl === '') {
        fail('Set DISCORD_WEBHOOK_URL in the process environment or /app/.env first.');
    }

    $urlParts = parse_url($webhookUrl);
    if (
        $urlParts === false
        || ($urlParts['scheme'] ?? '') !== 'https'
        || ($urlParts['host'] ?? '') !== 'discord.com'
        || !preg_match('~^/api/webhooks/\d+/[^/]+$~', $urlParts['path'] ?? '')
    ) {
        fail('DISCORD_WEBHOOK_URL must be a valid Discord webhook URL.');
    }

    return $webhookUrl;
}

function postToDiscord(string $webhookUrl, array $payload): void
{
    try {
        $jsonPayload = json_encode($payload, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        fail('Unable to encode the Discord message: ' . $exception->getMessage());
    }

    $curl = curl_init($webhookUrl);
    if ($curl === false) {
        fail('Unable to initialize the Discord request.');
    }

    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $jsonPayload,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
    ]);

    $response = curl_exec($curl);
    $curlError = curl_error($curl);
    $statusCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);

    if ($response === false) {
        fail('Failed to send the Discord request: ' . $curlError);
    }

    if ($statusCode < 200 || $statusCode >= 300) {
        fail("Discord returned HTTP status {$statusCode}: {$response}");
    }
}

function saveQuestionState(string $path, array $seenIds): void
{
    try {
        $contents = json_encode([
            'seen_ids' => array_values(array_unique($seenIds)),
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
    } catch (JsonException $exception) {
        fail('Unable to encode the sent-question state: ' . $exception->getMessage());
    }

    if (file_put_contents($path, $contents, LOCK_EX) === false) {
        fail("Unable to save sent-question state to {$path}.");
    }
}

if (!function_exists('curl_init')) {
    fail("PHP's cURL extension is required.");
}

$dryRun = in_array('--dry-run', $argv, true);
if (in_array('--hello', $argv, true)) {
    if ($dryRun) {
        fwrite(STDOUT, "Dry run: would send the Hello! message; nothing was sent." . PHP_EOL);
        exit(0);
    }

    postToDiscord(getDiscordWebhookUrl(), ['content' => 'Hello!']);
    fwrite(STDOUT, "Hello message sent successfully." . PHP_EOL);
    exit(0);
}

$tags = ['websocket', 'realtime', 'pusher', 'ably'];
$seenFile = __DIR__ . '/seen_questions.json';
$isFirstRun = !is_file($seenFile);
$seenIds = [];

if (!$isFirstRun) {
    $savedState = file_get_contents($seenFile);
    if ($savedState === false) {
        fail("Unable to read sent-question state from {$seenFile}.");
    }

    try {
        $decodedState = json_decode($savedState, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        fail('Sent-question state is not valid JSON: ' . $exception->getMessage());
    }

    if (!is_array($decodedState)) {
        fail('Sent-question state must be a JSON array or an object containing seen_ids.');
    }

    $savedIds = array_is_list($decodedState)
        ? $decodedState
        : ($decodedState['seen_ids'] ?? null);
    if (!is_array($savedIds)) {
        fail('Sent-question state does not contain a valid seen_ids list.');
    }

    foreach ($savedIds as $questionId) {
        if (!is_int($questionId)) {
            fail('Sent-question state contains an invalid question ID.');
        }
        $seenIds[] = $questionId;
    }

    if ($seenIds === []) {
        $isFirstRun = true;
    }
}

$firecrawlApiKey = getEnvironmentValue('FIRECRAWL_API_KEY');
if ($firecrawlApiKey === null || $firecrawlApiKey === '') {
    $firecrawlApiKey = getEnvironmentValue('FIRECRAWLER_API_KEY');
}
if ($firecrawlApiKey === null || $firecrawlApiKey === '') {
    fail('Set FIRECRAWL_API_KEY in the process environment or /app/.env first.');
}

$searchQuery = 'site:stackoverflow.com/questions (websocket OR realtime OR pusher OR ably)';
try {
    $searchPayload = json_encode([
        'query' => $searchQuery,
        'sources' => [['type' => 'web']],
        'limit' => 10,
        'tbs' => 'qdr:w',
    ], JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    fail('Unable to encode the Firecrawl search request: ' . $exception->getMessage());
}

$curl = curl_init('https://api.firecrawl.dev/v2/search');
if ($curl === false) {
    fail('Unable to initialize the Firecrawl search request.');
}

curl_setopt_array($curl, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $searchPayload,
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . $firecrawlApiKey,
        'Content-Type: application/json',
    ],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 60,
]);

$searchResponse = curl_exec($curl);
$curlError = curl_error($curl);
$searchStatusCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);

if ($searchResponse === false) {
    fail('Firecrawl search request failed: ' . $curlError);
}

if ($searchStatusCode < 200 || $searchStatusCode >= 300) {
    fail("Firecrawl returned HTTP status {$searchStatusCode}: {$searchResponse}");
}

try {
    $searchData = json_decode($searchResponse, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    fail('Firecrawl returned invalid JSON: ' . $exception->getMessage());
}

if (($searchData['success'] ?? false) !== true || !isset($searchData['data']['web']) || !is_array($searchData['data']['web'])) {
    $searchError = $searchData['error'] ?? 'The response did not contain web search results.';
    fail('Unexpected Firecrawl response: ' . $searchError);
}

$questionsById = [];
foreach ($searchData['data']['web'] as $result) {
    if (
        !isset($result['title'], $result['url'])
        || !is_string($result['title'])
        || !is_string($result['url'])
    ) {
        fail('Firecrawl returned a search result with an unexpected format.');
    }

    $urlParts = parse_url($result['url']);
    if (
        $urlParts === false
        || !in_array(strtolower($urlParts['host'] ?? ''), ['stackoverflow.com', 'www.stackoverflow.com'], true)
        || !preg_match('~^/questions/(\d+)(?:/|$)~', $urlParts['path'] ?? '', $matches)
    ) {
        continue;
    }

    $questionId = (int) $matches[1];
    if ($questionId <= 0) {
        continue;
    }

    $questionsById[$questionId] = [
        'question_id' => $questionId,
        'description' => is_string($result['description'] ?? null) ? $result['description'] : '',
    ];
}

if ($questionsById === []) {
    fwrite(STDOUT, "Firecrawl found no Stack Overflow question pages for the selected topics." . PHP_EOL);
    exit(0);
}

$questionIds = array_keys($questionsById);
$detailsUrl = 'https://api.stackexchange.com/2.3/questions/' . implode(';', $questionIds) . '?' . http_build_query([
    'site' => 'stackoverflow',
], '', '&', PHP_QUERY_RFC3986);
$curl = curl_init($detailsUrl);
if ($curl === false) {
    fail('Unable to initialize the Stack Overflow question details request.');
}

curl_setopt_array($curl, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_ENCODING => '',
    CURLOPT_USERAGENT => 'DiscordSOTrackerBot/1.0',
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 30,
]);

$detailsResponse = curl_exec($curl);
$curlError = curl_error($curl);
$detailsStatusCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);

if ($detailsResponse === false) {
    fail('Stack Overflow question details request failed: ' . $curlError);
}

if ($detailsStatusCode < 200 || $detailsStatusCode >= 300) {
    fail("Stack Overflow API returned HTTP status {$detailsStatusCode}: {$detailsResponse}");
}

try {
    $detailsData = json_decode($detailsResponse, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    fail('Stack Overflow API returned invalid JSON: ' . $exception->getMessage());
}

if (!isset($detailsData['items']) || !is_array($detailsData['items'])) {
    $detailsError = $detailsData['error_message'] ?? 'The response did not contain question details.';
    fail('Unexpected Stack Overflow API response: ' . $detailsError);
}

$recentQuestionsById = [];
$newerThan = time() - (7 * 24 * 60 * 60);
foreach ($detailsData['items'] as $question) {
    if (
        !isset($question['question_id'], $question['title'], $question['link'], $question['tags'], $question['creation_date'])
        || !is_int($question['question_id'])
        || !is_string($question['title'])
        || !is_string($question['link'])
        || !is_array($question['tags'])
        || !is_int($question['creation_date'])
    ) {
        fail('Stack Overflow API returned question details with an unexpected format.');
    }

    if ($question['creation_date'] < $newerThan || !isset($questionsById[$question['question_id']])) {
        continue;
    }

    $searchDescription = $questionsById[$question['question_id']]['description'];
    $searchText = strtolower($question['title'] . ' ' . $searchDescription . ' ' . implode(' ', $question['tags']));
    $matchedTopics = array_values(array_filter(
        $tags,
        static fn (string $tag): bool => strpos($searchText, $tag) !== false
    ));

    $recentQuestionsById[$question['question_id']] = [
        'question_id' => $question['question_id'],
        'title' => $question['title'],
        'link' => $question['link'],
        'tags' => $matchedTopics !== [] ? $matchedTopics : ['Stack Overflow topic search'],
        'creation_date' => $question['creation_date'],
    ];
}

$questionsById = $recentQuestionsById;
if ($questionsById === []) {
    fwrite(STDOUT, "No Stack Overflow questions from the past week matched the search." . PHP_EOL);
    exit(0);
}

$questions = array_values($questionsById);
$baselineSeenIds = $seenIds;
$seenLookup = array_fill_keys($seenIds, true);
$newQuestions = [];

if ($isFirstRun) {
    $baselineSeenIds = array_column($questions, 'question_id');
    $newQuestions = array_slice($questions, 0, 10);
} else {
    foreach ($questions as $question) {
        if (!isset($seenLookup[$question['question_id']])) {
            $newQuestions[] = $question;
            $seenLookup[$question['question_id']] = true;
        }
    }
}

if ($newQuestions === []) {
    if (!$dryRun) {
        saveQuestionState($seenFile, $baselineSeenIds);
    }
    fwrite(STDOUT, "No new questions since last check." . PHP_EOL);
    exit(0);
}

if ($dryRun) {
    fwrite(STDOUT, 'Dry run: found ' . count($newQuestions) . " question(s); nothing was sent or saved." . PHP_EOL);
    foreach ($newQuestions as $question) {
        $title = html_entity_decode($question['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        fwrite(STDOUT, '- ' . $title . PHP_EOL);
        fwrite(STDOUT, '  ' . $question['link'] . PHP_EOL);
        fwrite(STDOUT, '  Matched topics: ' . implode(', ', $question['tags']) . PHP_EOL);
    }
    exit(0);
}

$webhookUrl = getDiscordWebhookUrl();

$batches = array_chunk($newQuestions, 10);
foreach ($batches as $batchIndex => $batch) {
    $embeds = [];
    $batchIds = [];

    foreach ($batch as $question) {
        $embeds[] = [
            'title' => html_entity_decode($question['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'url' => $question['link'],
            'color' => 16027660,
            'fields' => [
                [
                    'name' => 'Matched topics',
                    'value' => implode(', ', $question['tags']),
                    'inline' => true,
                ],
            ],
        ];
        $batchIds[] = $question['question_id'];
    }

    postToDiscord($webhookUrl, [
        'content' => '**New Stack Overflow questions (via Firecrawl):**',
        'embeds' => $embeds,
    ]);

    $seenIds = array_slice(array_values(array_unique(array_merge($baselineSeenIds, $batchIds))), -500);
    saveQuestionState($seenFile, $seenIds);
    $baselineSeenIds = $seenIds;

    $batchNumber = $batchIndex + 1;
    fwrite(STDOUT, 'Posted batch ' . $batchNumber . '/' . count($batches) . ' (' . count($batch) . " questions)." . PHP_EOL);
}
