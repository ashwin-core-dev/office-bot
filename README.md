# Stack Overflow Discord Tracker

Uses up to four Stack Exchange API requests per run, searching separately for Stack Overflow questions tagged `websocket`, `realtime`, `pusher`, or `ably`. Results are deduplicated and posted to Discord once per hour. Posts include the question description, matching topics, score, and answer count. This avoids Firecrawl usage; Stack Exchange API quotas still apply.

## PieApp deployment

1. Deploy this repository as a custom PHP app.
2. Set the PHP version to 8.5 and the public directory to `public`.
3. Add `DISCORD_WEBHOOK_URL` and `CONNECTION_STRING` in the PieApp Environment settings. Use a MySQL URI in this format: `mysql://username:password@host:3306/database`. PieDB credentials containing reserved URI characters must be percent-encoded. PieApp stores these settings in `/app/.env`; the cron script reads that file if a variable is not available in the process environment. Never commit credentials to this repository.
4. Deploy. The question tracker runs `/app/hello.php` once per hour, at the start of each hour.

The tracker creates its MySQL tables (`discord_tracker_state`, `discord_seen_questions`, and `discord_api_cooldown`) automatically. Sent-question IDs and the latest-question checkpoint persist across redeployments. API retry delays are also stored so scheduled runs honor Stack Exchange throttling instead of retrying early. PHP must have the `pdo_mysql` and `curl` extensions enabled. The MySQL connection uses TLS and verifies the server certificate with the bundled `pie-host-ca.pem`; set `MYSQL_SSL_CA` to a readable PEM CA bundle path only to override it. If a local `seen_questions.json` exists and the MySQL tables are empty, its state is imported on the next non-dry run.

## Local testing

- Run `php hello.php --dry-run` to fetch and list matching questions without sending a Discord message or changing the sent-question state.
- Run `php hello.php` to post new questions. On the first run, it posts the 10 newest matching questions and records a checkpoint so older results are not sent as a backlog on the next run. Later runs post only questions newer than that checkpoint.
- Set `DISCORD_WEBHOOK_URL` and `CONNECTION_STRING` in the ignored `.env` file locally or in PieApp's Environment settings when running without `--dry-run`.

When no new posts are found, the status is written to the cron log rather than Discord. Cron output is redirected to `/var/log/discord-webhook-cron.log`.
