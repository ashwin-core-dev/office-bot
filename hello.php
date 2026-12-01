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

function compareQuestionOrder(array $first, array $second): int
{
    $dateComparison = $first['creation_date'] <=> $second['creation_date'];

    return $dateComparison !== 0
        ? $dateComparison
        : ($first['question_id'] <=> $second['question_id']);
}

function questionWatermark(array $question): array
{
    return [
        'creation_date' => $question['creation_date'],
        'question_id' => $question['question_id'],
    ];
}

function isQuestionAfterWatermark(array $question, array $watermark): bool
{
    if (isset($watermark['creation_date'])) {
        return compareQuestionOrder($question, $watermark) > 0;
    }

    return $question['question_id'] > $watermark['question_id'];
}

function saveQuestionState(string $path, array $seenIds, array $watermark): void
{
    try {
        $contents = json_encode([
            'seen_ids' => array_values(array_unique($seenIds)),
            'watermark' => $watermark,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
    } catch (JsonException $exception) {
        fail('Unable to encode the sent-question state: ' . $exception->getMessage());
    }

    if (file_put_contents($path, $contents, LOCK_EX) === false) {
        fail("Unable to save sent-question state to {$path}.");
    }
}

function getQuestionExcerpt(string $body): string
{
    $plainText = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $plainText = preg_replace('/\s+/', ' ', $plainText);
    if ($plainText === null) {
        fail('Unable to format the question description.');
    }

    if (preg_match('/^.{0,250}/us', $plainText, $matches) !== 1) {
        fail('Unable to create the question description excerpt.');
    }

    return trim($matches[0]);
}

if (!function_exists('curl_init')) {
    fail("PHP's cURL extension is required.");
}

$dryRun = in_array('--dry-run', $argv, true);
$tags = ['websocket', 'realtime', 'pusher', 'ably'];
$seenFile = __DIR__ . '/seen_questions.json';
$isFirstRun = !is_file($seenFile);
$isLegacyState = false;
$seenIds = [];
$watermark = null;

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
        fail('Sent-question state must be a JSON array or a versioned state object.');
    }

    if (array_is_list($decodedState)) {
        $isLegacyState = true;
        foreach ($decodedState as $questionId) {
            if (!is_int($questionId)) {
                fail('Sent-question state contains an invalid question ID.');
            }
            $seenIds[] = $questionId;
        }

        if ($seenIds === []) {
            $isFirstRun = true;
            $isLegacyState = false;
        }
    } else {
        if (!isset($decodedState['seen_ids'], $decodedState['watermark'])
            || !is_array($decodedState['seen_ids'])
            || !is_array($decodedState['watermark'])
            || !isset($decodedState['watermark']['question_id'])
            || !is_int($decodedState['watermark']['question_id'])
            || (isset($decodedState['watermark']['creation_date'])
                && !is_int($decodedState['watermark']['creation_date']))
        ) {
            fail('Sent-question state has an invalid format.');
        }

        foreach ($decodedState['seen_ids'] as $questionId) {
            if (!is_int($questionId)) {
                fail('Sent-question state contains an invalid question ID.');
            }
            $seenIds[] = $questionId;
        }

        $watermark = $decodedState['watermark'];
    }
}

$questionsById = [];
foreach ($tags as $tag) {
    $apiUrl = 'https://api.stackexchange.com/2.3/questions?' . http_build_query([
        'order' => 'desc',
        'sort' => 'creation',
        'tagged' => $tag,
        'site' => 'stackoverflow',
        'pagesize' => 100,
        'filter' => 'withbody',
    ], '', '&', PHP_QUERY_RFC3986);

    $curl = curl_init($apiUrl);
    if ($curl === false) {
        fail('Unable to initialize the Stack Exchange API request.');
    }

    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => 'DiscordSOTrackerBot/1.0',
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
    ]);

    $apiResponse = curl_exec($curl);
    $curlError = curl_error($curl);
    $apiStatusCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);

    if ($apiResponse === false) {
        fail("Stack Exchange API request for {$tag} failed: {$curlError}");
    }

    if ($apiStatusCode < 200 || $apiStatusCode >= 300) {
        fail("Stack Exchange API returned HTTP status {$apiStatusCode} for {$tag}: {$apiResponse}");
    }

    try {
        $apiData = json_decode($apiResponse, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        fail("Stack Exchange API returned invalid JSON for {$tag}: " . $exception->getMessage());
    }

    if (!isset($apiData['items']) || !is_array($apiData['items'])) {
        $apiError = $apiData['error_message'] ?? 'The API response did not contain an items list.';
        fail("Unexpected Stack Exchange API response for {$tag}: {$apiError}");
    }

    foreach ($apiData['items'] as $question) {
        if (
            !isset($question['question_id'], $question['title'], $question['link'], $question['tags'], $question['creation_date'])
            || !isset($question['body'], $question['score'], $question['answer_count'])
            || !is_int($question['question_id'])
            || !is_string($question['title'])
            || !is_string($question['link'])
            || !is_array($question['tags'])
            || !is_int($question['creation_date'])
            || !is_string($question['body'])
            || !is_int($question['score'])
            || !is_int($question['answer_count'])
        ) {
            fail("Stack Exchange API returned a question with an unexpected format for {$tag}.");
        }

        $questionsById[$question['question_id']] = $question;
    }
}

if ($questionsById === []) {
    fwrite(STDOUT, 'Found no Stack Overflow posts related to ' . implode(', ', $tags) . '.' . PHP_EOL);
    exit(0);
}

$questions = array_values($questionsById);
usort($questions, static function (array $first, array $second): int {
    return compareQuestionOrder($second, $first);
});
$baselineSeenIds = $seenIds;
$newQuestions = [];

if ($isFirstRun) {
    $watermark = questionWatermark($questions[0]);
    $baselineSeenIds = array_column($questions, 'question_id');
    $newQuestions = array_reverse(array_slice($questions, 0, 10));
} else {
    if ($isLegacyState) {
        $legacySeenLookup = array_fill_keys($seenIds, true);
        $latestLegacyQuestion = null;

        foreach ($questions as $question) {
            if (
                isset($legacySeenLookup[$question['question_id']])
                && ($latestLegacyQuestion === null
                    || compareQuestionOrder($question, $latestLegacyQuestion) > 0)
            ) {
                $latestLegacyQuestion = $question;
            }
        }

        if ($latestLegacyQuestion !== null) {
            $watermark = questionWatermark($latestLegacyQuestion);
        } else {
            $watermark = ['question_id' => max($seenIds)];
        }

        foreach ($questions as $question) {
            if (!isQuestionAfterWatermark($question, $watermark)) {
                $baselineSeenIds[] = $question['question_id'];
            }
        }
        $baselineSeenIds = array_slice(array_values(array_unique($baselineSeenIds)), -500);
    }

    $seenLookup = array_fill_keys($baselineSeenIds, true);
    foreach (array_reverse($questions) as $question) {
        if (
            isQuestionAfterWatermark($question, $watermark)
            && !isset($seenLookup[$question['question_id']])
        ) {
            $newQuestions[] = $question;
            $seenLookup[$question['question_id']] = true;
        }
    }
}

if ($newQuestions === []) {
    if ($isLegacyState && !$dryRun) {
        saveQuestionState($seenFile, $baselineSeenIds, $watermark);
    }
    fwrite(STDOUT, 'Found no new posts related to ' . implode(', ', $tags) . '.' . PHP_EOL);
    exit(0);
}

if ($dryRun) {
    fwrite(STDOUT, 'Dry run: found ' . count($newQuestions) . ' new posts related to ' . implode(', ', $tags) . '; nothing was sent or saved.' . PHP_EOL);
    foreach ($newQuestions as $question) {
        $title = html_entity_decode($question['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        fwrite(STDOUT, '- ' . $title . PHP_EOL);
        fwrite(STDOUT, '  ' . $question['link'] . PHP_EOL);
        fwrite(STDOUT, '  Topics: ' . implode(', ', array_intersect($tags, $question['tags'])) . PHP_EOL);
        fwrite(STDOUT, '  Description: ' . getQuestionExcerpt($question['body']) . PHP_EOL);
    }
    exit(0);
}

$webhookUrl = getDiscordWebhookUrl();

$batches = array_chunk($newQuestions, 10);
foreach ($batches as $batchIndex => $batch) {
    $embeds = [];
    $batchIds = [];
    $batchTopics = [];

    foreach ($batch as $question) {
        $matchingTopics = array_intersect($tags, $question['tags']);
        foreach ($matchingTopics as $tag) {
            $batchTopics[$tag] = true;
        }

        $embeds[] = [
            'title' => html_entity_decode($question['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'url' => $question['link'],
            'color' => 16027660,
            'description' => getQuestionExcerpt($question['body']),
            'fields' => [
                [
                    'name' => 'Topics',
                    'value' => implode(', ', $matchingTopics),
                    'inline' => true,
                ],
                [
                    'name' => 'Score / answers',
                    'value' => $question['score'] . ' / ' . $question['answer_count'],
                    'inline' => true,
                ],
            ],
            'timestamp' => gmdate('c', $question['creation_date']),
        ];
        $batchIds[] = $question['question_id'];
    }

    postToDiscord($webhookUrl, [
        'content' => 'Found ' . count($batch) . ' new posts related to ' . implode(', ', array_intersect($tags, array_keys($batchTopics))) . ':',
        'embeds' => $embeds,
    ]);

    $seenIds = array_slice(array_values(array_unique(array_merge($baselineSeenIds, $batchIds))), -500);
    $watermark = questionWatermark($batch[count($batch) - 1]);
    saveQuestionState($seenFile, $seenIds, $watermark);
    $baselineSeenIds = $seenIds;

    $batchNumber = $batchIndex + 1;
    fwrite(STDOUT, 'Posted batch ' . $batchNumber . '/' . count($batches) . ' (' . count($batch) . " questions)." . PHP_EOL);
}
