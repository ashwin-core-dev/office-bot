# Stack Overflow Discord Tracker

This PHP cron job searches Stack Overflow for recent questions tagged `websocket`, `realtime`, `pusher`, or `ably` and posts new matches to a Discord channel through a webhook. It checks each tag separately with the Stack Exchange API, combines and deduplicates results by question ID, then posts questions in chronological order.

## How it works

1. At each scheduled run, the script reads its configuration and connects to MySQL over TLS.
2. It creates the tracking tables if they do not already exist, then checks whether the Stack Exchange API has asked the tracker to wait before making more requests.
3. If there is no active cooldown, it makes one Stack Exchange API search for each of the four tags. Each search requests up to 100 newest questions, including question bodies.
4. It deduplicates results that match more than one tag and compares them with the saved question watermark and seen-question IDs.
5. New questions are sent to Discord in batches of at most 10 embeds. Each embed contains the decoded title, link, a plain-text description excerpt (up to 250 characters), matching tracker topics, score, answer count, and creation time.
6. After each successful Discord batch, the sent IDs and latest-question watermark are saved to MySQL. The script prints progress or no-new-question status to standard output for the cron log.

### First run and later runs

- On a fresh install, the first non-dry run posts the 10 newest questions found across the four searches and saves a watermark. This seeds the tracker without posting the entire recent search history.
- Later runs post questions newer than that watermark that have not already been recorded. Questions are sent oldest-first within each run.
- A question matching multiple tracked tags is sent only once, with all matching tags shown.
- The script keeps up to 500 seen IDs in its state. The watermark also prevents questions older than the last successfully posted batch from being resent.
- Each tag search returns at most 100 results. If a large backlog exceeds that window between successful runs, older questions outside the returned results cannot be discovered by that search.
- If Discord posting fails, the script exits with an error and does not mark the failed batch as sent. State is saved after each successfully posted batch.

## Requirements

- PHP 8.5 on PieApp (or a compatible PHP CLI runtime)
- PHP extensions: `curl` and `pdo_mysql`
- A MySQL database reachable from the app
- A Discord incoming webhook for the destination channel
- A readable PEM certificate authority bundle for verifying the MySQL TLS connection

## Configuration

Set these variables in the process environment or in the ignored `.env` file at the project root:

| Variable | Required | Description |
| --- | --- | --- |
| `DISCORD_WEBHOOK_URL` | For posting | Discord webhook URL in the form `https://discord.com/api/webhooks/<id>/<token>`. It is not needed for a dry run. |
| `CONNECTION_STRING` | Yes | MySQL URI in the form `mysql://username:password@host:3306/database`. |
| `MYSQL_SSL_CA` | No | Path to a readable PEM CA bundle. When omitted, the script tries the bundled `pie-host-ca.pem`, followed by common system CA bundle paths. |

Environment values take precedence over values in `.env`. The script recognizes simple `NAME=value`, `export NAME=value`, and quoted values in `.env`. Percent-encode reserved URI characters in the MySQL username or password (for example, `@` as `%40`); the database name, username, and password must all be present.

Never commit `.env` or webhook/database credentials. `.env`, `seen_questions.json`, and `seen_questions.json.tmp` are ignored by Git.

## Deploy to PieApp

1. Deploy the repository as a custom PHP application.
2. Select PHP 8.5 and set the public directory to `public`.
3. Add `DISCORD_WEBHOOK_URL` and `CONNECTION_STRING` in PieApp's Environment settings. Add `MYSQL_SSL_CA` only if you need to override the default certificate bundle.
4. Confirm the app has the `curl` and `pdo_mysql` PHP extensions and can connect to the configured MySQL server using TLS.
5. Deploy and review the cron output at `/var/log/discord-webhook-cron.log`.

The schedule is defined in [`pie.json`](pie.json): `/app/hello.php` runs at minute 0 of every hour (`0 * * * *`). The database tables are created automatically; no manual schema setup is required.

## Run locally

Run commands from the repository root. Ensure PHP has the `curl` and `pdo_mysql` extensions enabled and that `CONNECTION_STRING` points to a reachable MySQL database.

```powershell
php -l hello.php
php hello.php --dry-run
```

`--dry-run` fetches and formats matching questions without sending a Discord message or saving question IDs/watermark state. It still needs the database connection and may create the tracking tables. If the Stack Exchange API returns a backoff or throttle response, the requested cooldown is saved to MySQL even during a dry run.

To post locally, configure `DISCORD_WEBHOOK_URL` and run:

```powershell
php hello.php
```

The first normal run posts the initial 10 newest questions if no tracker state exists. Avoid running multiple copies concurrently against the same database and webhook; the tracker is designed for its scheduled, single-run cadence.

## MySQL state

The application creates and maintains these InnoDB tables:

| Table | Purpose |
| --- | --- |
| `discord_tracker_state` | Stores the latest successful question watermark as a creation timestamp and question ID. |
| `discord_seen_questions` | Stores question IDs already sent, preventing duplicate posts. The retained set is capped at 500 IDs. |
| `discord_api_cooldown` | Stores the next permitted API retry time after Stack Exchange requests a backoff or reports a throttle violation. |

If a legacy `seen_questions.json` file exists and the database does not yet have tracker state, the script reads it and migrates that state on a non-dry run. The file is not needed after migration. Keep the same database across deployments to preserve progress and API cooldowns.

## API throttling and failures

The tracker uses the Stack Exchange API v2.3 `search/advanced` endpoint for the Stack Overflow site. It does not configure an API key. Stack Exchange may limit anonymous requests; when the response supplies a backoff delay, the script stores the retry time and skips subsequent scheduled runs until that time has passed. It also honors throttle-violation retry delays. A skipped run exits normally and writes its reason to standard output.

Other HTTP, JSON, database, TLS, or Discord errors are reported to standard error and cause a non-zero exit. Check the PieApp cron log, environment variables, database connectivity, PHP extensions, CA bundle, and webhook URL when diagnosing a failure.
