# Stack Overflow Discord Tracker

Uses the public Stack Exchange API to find new Stack Overflow questions tagged `websocket`, `realtime`, `pusher`, or `ably` and posts them to Discord every 30 minutes. This avoids Firecrawl usage; Stack Exchange API quotas still apply. A separate cron sends a `Hello!` message every 30 minutes.

## PieApp deployment

1. Deploy this repository as a custom PHP app.
2. Set the PHP version to 8.5 and the public directory to `public`.
3. Add `DISCORD_WEBHOOK_URL` in the PieApp Environment settings. PieApp stores these settings in `/app/.env`; the cron script reads that file if the variable is not available in the process environment. Use a newly generated Discord webhook URL; never commit it to this repository.
4. Deploy. The question tracker runs `/app/hello.php` every 30 minutes. The greeting runs `/app/hello.php --hello` every 30 minutes.

## Local testing

- Run `php hello.php --dry-run` to fetch and list matching questions without sending a Discord message or changing the sent-question state.
- Run `php hello.php --hello --dry-run` to verify the greeting schedule mode without sending a message.
- Run `php hello.php` to post new questions. On the first run, it posts the 10 newest matching questions and records a checkpoint so older results are not sent as a backlog on the next run. Later runs post only questions newer than that checkpoint.
- Run `php hello.php --hello` to send a `Hello!` message immediately.
- Keep `DISCORD_WEBHOOK_URL` in the ignored `.env` file locally or in PieApp's Environment settings when running without `--dry-run`.

The `seen_questions.json` state file is ignored by Git and stores sent IDs plus the latest-question checkpoint. Older ID-list state is migrated on the next real run. Cron output is redirected to `/var/log/discord-webhook-cron.log`.
