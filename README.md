# Stack Overflow Discord Tracker

Uses the public Stack Exchange API to find new Stack Overflow questions tagged `websocket`, `realtime`, `pusher`, or `ably` and posts them to Discord every 10 minutes. Posts include the question description, matching topics, score, and answer count. This avoids Firecrawl usage; Stack Exchange API quotas still apply.

## PieApp deployment

1. Deploy this repository as a custom PHP app.
2. Set the PHP version to 8.5 and the public directory to `public`.
3. Add `DISCORD_WEBHOOK_URL` and `CONNECTION_STRING` in the PieApp Environment settings. Use a MySQL URI in this format: `mysql://username:password@host:3306/database`. PieDB credentials containing reserved URI characters must be percent-encoded. PieApp stores these settings in `/app/.env`; the cron script reads that file if a variable is not available in the process environment. Never commit credentials to this repository.
4. Deploy. The question tracker runs `/app/hello.php` every 10 minutes.

The tracker creates its MySQL state tables (`discord_tracker_state` and `discord_seen_questions`) automatically. Sent-question IDs and the latest-question checkpoint are stored there, so they persist across redeployments. PHP must have the `pdo_mysql` and `curl` extensions enabled. The MySQL connection uses TLS and verifies the server certificate with the runtime's system CA bundle; set `MYSQL_SSL_CA` to a readable PEM CA bundle path only if the runtime uses a non-standard CA. If a local `seen_questions.json` exists and the MySQL tables are empty, its state is imported on the next non-dry run.

## Local testing

- Run `php hello.php --dry-run` to fetch and list matching questions without sending a Discord message or changing the sent-question state.
- Run `php hello.php` to post new questions. On the first run, it posts the 10 newest matching questions and records a checkpoint so older results are not sent as a backlog on the next run. Later runs post only questions newer than that checkpoint.
- Set `DISCORD_WEBHOOK_URL` and `CONNECTION_STRING` in the ignored `.env` file locally or in PieApp's Environment settings when running without `--dry-run`.

When no new posts are found, the status is written to the cron log rather than Discord. Cron output is redirected to `/var/log/discord-webhook-cron.log`.
