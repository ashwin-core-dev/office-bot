# Office Bot

A small PHP webhook sender. PieApp runs it every 30 minutes using the cron entry in `pie.json`.

## PieApp deployment

1. Deploy this repository as a custom PHP app.
2. Set the PHP version to 8.5 and the public directory to `public`.
3. Add `DISCORD_WEBHOOK_URL` in the PieApp Environment settings. PieApp stores these settings in `/app/.env`; the cron script reads that file if the variable is not available in the process environment. Use a newly generated Discord webhook URL; never commit it to this repository.
4. Deploy. The scheduled job runs `/app/hello.php` every 30 minutes, at minute 0 and minute 30 of each hour.

The status page at `/` does not send a Discord message. Cron output is redirected to `/var/log/discord-webhook-cron.log`.
