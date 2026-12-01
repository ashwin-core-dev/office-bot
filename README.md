# Stack Overflow Discord Tracker

Posts new Stack Overflow questions tagged `websocket`, `realtime`, `pusher`, or `ably` to Discord. The cron in `pie.json` checks every 30 minutes.

## PieApp deployment

1. Deploy this repository as a custom PHP app.
2. Set the PHP version to 8.5 and the public directory to `public`.
3. Add `DISCORD_WEBHOOK_URL` in the PieApp Environment settings. PieApp stores these settings in `/app/.env`; the cron script reads that file if the variable is not available in the process environment. Use a newly generated Discord webhook URL; never commit it to this repository.
4. Deploy. The scheduled job runs `/app/hello.php` every 30 minutes, at minute 0 and minute 30 of each hour.

## Local testing

- Run `php hello.php --dry-run` to fetch and list matching questions without sending a Discord message or changing the sent-question state.
- Run `php hello.php` to post new questions. On the first run, it posts the 10 newest matching questions. Later runs post questions not recorded in `seen_questions.json`.
- Keep `DISCORD_WEBHOOK_URL` in the ignored `.env` file locally or in PieApp's Environment settings when running without `--dry-run`.

The `seen_questions.json` state file is ignored by Git. Cron output is redirected to `/var/log/discord-webhook-cron.log`.
