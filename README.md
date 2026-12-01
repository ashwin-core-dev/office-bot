# Stack Overflow Discord Tracker

Uses Firecrawl web search to discover Stack Overflow questions about `websocket`, `realtime`, `pusher`, or `ably`, verifies their creation dates, and posts recent unseen questions to Discord every 30 minutes. A separate cron sends a `Hello!` message every 30 minutes.

## PieApp deployment

1. Deploy this repository as a custom PHP app.
2. Set the PHP version to 8.5 and the public directory to `public`.
3. Add `DISCORD_WEBHOOK_URL` and `FIRECRAWL_API_KEY` in the PieApp Environment settings. The script also accepts the existing `FIRECRAWLER_API_KEY` spelling. PieApp stores these settings in `/app/.env`; the cron script reads that file if a variable is not available in the process environment. Never commit secrets.
4. Deploy. The question tracker runs `/app/hello.php` every 30 minutes. The greeting runs `/app/hello.php --hello` every 30 minutes.

## Local testing

- Run `php hello.php --dry-run` to search Firecrawl, verify question dates with the Stack Exchange API, and list recent matches without sending a Discord message or changing the sent-question state.
- Run `php hello.php --hello --dry-run` to verify the greeting schedule mode without sending a message.
- Run `php hello.php` to post new questions. On the first run, it posts up to 10 matching results. Later runs skip results recorded in `seen_questions.json`.
- Run `php hello.php --hello` to send a `Hello!` message immediately.
- Keep `DISCORD_WEBHOOK_URL` in the ignored `.env` file locally or in PieApp's Environment settings when running without `--dry-run`.

The `seen_questions.json` state file is ignored by Git and stores sent question IDs. Results older than seven days are filtered out. Cron output is redirected to `/var/log/discord-webhook-cron.log`.
