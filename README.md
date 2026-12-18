# arnOjsPlugin

The Aksara Reviewer Network plugin for OJS 3.3, GPL v3. For installing and setting it up, see [plugins/generic/arn/README.md](plugins/generic/arn/README.md).

```
plugins/generic/arn/   the plugin (what a journal installs)
tests/                 PHPUnit: signature, event processor
dev/                   dev stack entrypoint, seed script, fake ARN API
tools/                 version_scan.py, send_event.py
```

## How it works

- `ArnHandler` receives `POST {journal}/arn/pool/webhooks/{ARN journal id}`. It checks `ARN-Signature` with `ArnSignature`: HMAC-SHA256 over `{ARN-Timestamp}.{raw body}`, compared with `hash_equals`, within ±300 s. A bad signature gets 401 and changes nothing.
- `ArnPollTask` (Acron or cron, every 15 minutes) reads `GET /connections/me/events?after=<cursor>` with the journal's key.
- Both paths call `ArnEventProcessor::handle`. It records the event id in `arn_events_seen` first, so a duplicate is handled once. Then:
  - `job.funded` / `job.accepted`: assign the reviewer in the submission named by `data.external_ref`.
  - `job.cancelled`: cancel the plugin's unsubmitted assignment.
  - Anything else: noted only.
  - A failure is recorded with its reason, and the journal managers are told.
- `ArnReviewerAssigner` is the only class that touches OJS 3.3 DAOs and services. A port to OJS 3.4/3.5 replaces this one class.

## Development

Needs Docker. No local PHP is needed.

```bash
docker compose up -d
```

This starts OJS 3.3 at http://localhost:8090 (admin / admin) and Mailpit at http://localhost:8091. On the first start the entrypoint installs OJS, and on every start it registers the plugin. The plugin folder is mounted live.

```bash
docker compose exec -u apache ojs php /dev-tools/seed.php
```

The seed creates journal `jua` with the plugin enabled, plus a submission in review. It prints the submission id.

Then save the settings (Settings → Website → Plugins → Aksara Reviewer Network → Settings): secret `whsec_dev`, and for polling and "Test connection", API URL `http://host.docker.internal:8095/api/v1` and key `arnk_dev`, served by:

```bash
python3 dev/fake_arn.py --port 8095 --events dev/events.json
```

To send a signed event as ARN would:

```bash
python3 tools/send_event.py --base http://localhost:8090/index.php/jua/arn --secret whsec_dev --type job.accepted --submission 1
```

Add `--bad-signature` or `--skew -400` to get a 401.

To poll now instead of waiting for Acron:

```bash
docker compose exec -u apache ojs php tools/runScheduledTasks.php plugins/generic/arn/scheduledTasks.xml
```

To run the tests and lint:

```bash
docker run --rm --entrypoint sh -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD":/app -w /app pkpofficial/ojs:3_3_0-21 -c 'php /usr/local/bin/composer.phar install -q && vendor/bin/phpunit && find plugins -name "*.php" -exec php -l {} \;'
```

`docker compose down -v` removes the stack and its data.

## Version scan

```bash
python3 tools/version_scan.py --sample 600
```

This samples Indonesian journals from OpenAlex and reads each homepage's `generator` meta tag. The result from 2026-12-17 is in ARN's `docs/ideas/ojs-connector.md`: OJS 3.3 is 54% of OJS sites, and 3.4 and 3.5 are 14% each.

## Release

```bash
tar -czf dist/arn-1.0.0.tar.gz -C plugins/generic arn
```

Upload the tarball through OJS's "Upload a new plugin".
