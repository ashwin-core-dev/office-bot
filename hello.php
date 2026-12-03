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

function getMySqlSslOptions(): array
{
    $caFile = getEnvironmentValue('MYSQL_SSL_CA');
    if ($caFile === null || $caFile === '') {
        foreach ([
            __DIR__ . '/pie-host-ca.pem',
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/ssl/cert.pem',
            '/etc/pki/tls/certs/ca-bundle.crt',
            '/etc/ssl/ca-bundle.pem',
        ] as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                $caFile = $candidate;
                break;
            }
        }
    }

    if ($caFile === null || !is_file($caFile) || !is_readable($caFile)) {
        fail('Set MYSQL_SSL_CA to a readable PEM CA bundle to securely connect to MySQL with TLS.');
    }

    if (class_exists(\Pdo\Mysql::class)) {
        $sslCaAttribute = \Pdo\Mysql::ATTR_SSL_CA;
        $sslVerifyAttribute = \Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT;
    } else {
        $sslCaAttribute = PDO::MYSQL_ATTR_SSL_CA;
        $sslVerifyAttribute = PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT;
    }

    return [
        $sslCaAttribute => $caFile,
        $sslVerifyAttribute => true,
    ];
}

function getDatabaseConnection(): PDO
{
    $connectionString = getEnvironmentValue('CONNECTION_STRING');
    if ($connectionString === null || $connectionString === '') {
        fail('Set CONNECTION_STRING in the process environment or .env file first.');
    }

    $connection = parse_url($connectionString);
    if (
        $connection === false
        || ($connection['scheme'] ?? '') !== 'mysql'
        || empty($connection['host'])
        || !isset($connection['user'], $connection['pass'])
        || empty($connection['path'])
    ) {
        fail('CONNECTION_STRING must use mysql://username:password@host:port/database format.');
    }

    if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
        fail("PHP's PDO MySQL driver (pdo_mysql) is required.");
    }

    $host = $connection['host'];
    $port = $connection['port'] ?? 3306;
    $database = rawurldecode(ltrim($connection['path'], '/'));
    $username = rawurldecode($connection['user']);
    $password = rawurldecode($connection['pass']);
    if ($database === '' || $username === '' || $password === '') {
        fail('CONNECTION_STRING must include a database, username, and password.');
    }

    try {
        return new PDO(
            "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4",
            $username,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ] + getMySqlSslOptions()
        );
    } catch (PDOException $exception) {
        fail('Unable to connect to the MySQL database: ' . $exception->getMessage());
    }
}

function initializeQuestionStateTables(PDO $database): void
{
    try {
        $database->exec(
            'CREATE TABLE IF NOT EXISTS discord_tracker_state (
                id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
                watermark_creation_date BIGINT NULL,
                watermark_question_id BIGINT UNSIGNED NOT NULL
            ) ENGINE=InnoDB'
        );
        $database->exec(
            'CREATE TABLE IF NOT EXISTS discord_seen_questions (
                question_id BIGINT UNSIGNED NOT NULL PRIMARY KEY
            ) ENGINE=InnoDB'
        );
        $database->exec(
            'CREATE TABLE IF NOT EXISTS discord_api_cooldown (
                id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
                retry_at BIGINT UNSIGNED NOT NULL
            ) ENGINE=InnoDB'
        );
    } catch (PDOException $exception) {
        fail('Unable to initialize MySQL question state tables: ' . $exception->getMessage());
    }
}

function getApiCooldownUntil(PDO $database): ?int
{
    try {
        $retryAt = $database->query(
            'SELECT retry_at FROM discord_api_cooldown WHERE id = 1'
        )->fetchColumn();
        if ($retryAt === false) {
            return null;
        }

        $retryAt = (int) $retryAt;
        if ($retryAt <= time()) {
            $database->exec('DELETE FROM discord_api_cooldown WHERE id = 1');
            return null;
        }

        return $retryAt;
    } catch (PDOException $exception) {
        fail('Unable to read the Stack Exchange API cooldown from MySQL: ' . $exception->getMessage());
    }
}

function saveApiCooldown(PDO $database, int $delaySeconds): void
{
    try {
        $saveCooldown = $database->prepare(
            'INSERT INTO discord_api_cooldown (id, retry_at)
             VALUES (1, ?)
             ON DUPLICATE KEY UPDATE retry_at = VALUES(retry_at)'
        );
        $saveCooldown->execute([time() + $delaySeconds]);
    } catch (PDOException $exception) {
        fail('Unable to save the Stack Exchange API cooldown to MySQL: ' . $exception->getMessage());
    }
}

function getApiRetryDelay(array $apiData): ?int
{
    if (isset($apiData['backoff']) && is_int($apiData['backoff']) && $apiData['backoff'] > 0) {
        return $apiData['backoff'];
    }

    $errorMessage = $apiData['error_message'] ?? null;
    if (
        is_string($errorMessage)
        && preg_match('/more requests available in\s+(\d+)\s+seconds/i', $errorMessage, $matches) === 1
    ) {
        return (int) $matches[1];
    }

    return null;
}

function loadQuestionState(PDO $database): ?array
{
    try {
        $state = $database->query(
            'SELECT watermark_creation_date, watermark_question_id
             FROM discord_tracker_state
             WHERE id = 1'
        )->fetch();
        if ($state === false) {
            return null;
        }

        $seenIds = $database->query(
            'SELECT question_id FROM discord_seen_questions'
        )->fetchAll(PDO::FETCH_COLUMN);

        $watermark = ['question_id' => (int) $state['watermark_question_id']];
        if ($state['watermark_creation_date'] !== null) {
            $watermark['creation_date'] = (int) $state['watermark_creation_date'];
        }

        return [
            'seen_ids' => array_map('intval', $seenIds),
            'watermark' => $watermark,
        ];
    } catch (PDOException $exception) {
        fail('Unable to read question state from MySQL: ' . $exception->getMessage());
    }
}

function saveQuestionState(PDO $database, array $seenIds, array $watermark): void
{
    try {
        $database->beginTransaction();
        $database->exec('DELETE FROM discord_seen_questions');
        $insertQuestion = $database->prepare(
            'INSERT INTO discord_seen_questions (question_id) VALUES (?)'
        );
        foreach (array_values(array_unique($seenIds)) as $questionId) {
            $insertQuestion->execute([$questionId]);
        }

        $saveWatermark = $database->prepare(
            'INSERT INTO discord_tracker_state (id, watermark_creation_date, watermark_question_id)
             VALUES (1, ?, ?)
             ON DUPLICATE KEY UPDATE
                watermark_creation_date = VALUES(watermark_creation_date),
                watermark_question_id = VALUES(watermark_question_id)'
        );
        $saveWatermark->execute([
            $watermark['creation_date'] ?? null,
            $watermark['question_id'],
        ]);
        $database->commit();
    } catch (PDOException $exception) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        fail('Unable to save question state to MySQL: ' . $exception->getMessage());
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
$database = getDatabaseConnection();
initializeQuestionStateTables($database);
$apiCooldownUntil = getApiCooldownUntil($database);
if ($apiCooldownUntil !== null) {
    fwrite(STDOUT, 'Stack Exchange API is throttled; skipping this run until ' . gmdate('c', $apiCooldownUntil) . '.' . PHP_EOL);
    exit(0);
}

$storedState = loadQuestionState($database);
$isFirstRun = $storedState === null && !is_file($seenFile);
$isLegacyState = false;
$needsMigration = false;
$seenIds = [];
$watermark = null;

if ($storedState !== null) {
    $seenIds = $storedState['seen_ids'];
    $watermark = $storedState['watermark'];
} elseif (is_file($seenFile)) {
    $needsMigration = true;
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
            $needsMigration = false;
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
    $apiUrl = 'https://api.stackexchange.com/2.3/search/advanced?' . http_build_query([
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
        fail("Stack Exchange API request failed: {$curlError}");
    }

    try {
        $apiData = json_decode($apiResponse, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        fail('Stack Exchange API returned invalid JSON: ' . $exception->getMessage());
    }

    if (!is_array($apiData)) {
        fail('Stack Exchange API response must be a JSON object.');
    }

    if ($apiStatusCode < 200 || $apiStatusCode >= 300) {
        if (($apiData['error_name'] ?? null) === 'throttle_violation') {
            $retryDelay = getApiRetryDelay($apiData);
            if ($retryDelay === null) {
                fail('Stack Exchange API throttled this IP but did not provide a retry delay.');
            }

            saveApiCooldown($database, $retryDelay);
            fwrite(STDOUT, "Stack Exchange API throttled this IP; pausing requests for {$retryDelay} seconds." . PHP_EOL);
            exit(0);
        }

        fail("Stack Exchange API returned HTTP status {$apiStatusCode}: {$apiResponse}");
    }

    $apiBackoff = getApiRetryDelay($apiData);
    if ($apiBackoff !== null) {
        saveApiCooldown($database, $apiBackoff);
        fwrite(STDOUT, "Stack Exchange API requested a {$apiBackoff}-second backoff; stopping this run." . PHP_EOL);
        exit(0);
    }

    if (!isset($apiData['items']) || !is_array($apiData['items'])) {
        $apiError = $apiData['error_message'] ?? 'The API response did not contain an items list.';
        fail("Unexpected Stack Exchange API response: {$apiError}");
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
            fail('Stack Exchange API returned a question with an unexpected format.');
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
    if ($needsMigration && !$dryRun) {
        saveQuestionState($database, $baselineSeenIds, $watermark);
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
    saveQuestionState($database, $seenIds, $watermark);
    $baselineSeenIds = $seenIds;

    $batchNumber = $batchIndex + 1;
    fwrite(STDOUT, 'Posted batch ' . $batchNumber . '/' . count($batches) . ' (' . count($batch) . " questions)." . PHP_EOL);
}
