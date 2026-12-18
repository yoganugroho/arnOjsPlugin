# arnOjsPlugin

The Aksara Reviewer Network plugin for OJS 3.3, 3.4 and 3.5, GPL v3. For installing and setting it up, see [plugins/generic/arn/README.md](plugins/generic/arn/README.md).

```
plugins/generic/arn/   the plugin (what a journal installs)
tests/                 PHPUnit: signature, event processor, locales
dev/                   dev stack entrypoint, seed script, fake ARN API
tools/                 version_scan.py, send_event.py
```

## How it works

- `ArnHandler` receives `POST {journal}/arn/pool/webhooks/{ARN journal id}`. It checks `ARN-Signature` with `ArnSignature`: HMAC-SHA256 over `{ARN-Timestamp}.{raw body}`, compared with `hash_equals`, within ±300 s. A bad signature gets 401 and changes nothing.
- `ArnPollTask` (every 15 minutes, from Acron or cron on 3.3 and 3.4, from OJS's own task runner on 3.5) reads `GET /connections/me/events?after=<cursor>` with the journal's key.
- Both paths call `ArnEventProcessor::handle`. It records the event id in `arn_events_seen` first, so a duplicate is handled once. Then:
  - `job.funded` / `job.accepted`: assign the reviewer in the submission named by `data.external_ref`.
  - `job.cancelled`: cancel the plugin's unsubmitted assignment.
  - Anything else: noted only.
  - A failure is recorded with its reason, and the journal managers are told.
- `ArnReviewerAssigner` is the only class that touches OJS's DAOs and repositories.

## One folder, three OJS versions

OJS 3.4 and 3.5 load the namespaced class `APP\plugins\generic\arn\ArnPlugin` (`ArnPlugin.php`) before they look at `index.php`; OJS 3.3 only knows `index.php`. So one `arn.tar.gz` installs on all three, and a journal that upgrades OJS keeps the plugin, its settings (`arnplugin`) and its tables.

```
index.php, *.inc.php, classes/*.inc.php   OJS 3.3
classes/ArnEventProcessor, ArnPorts,      shared by every version: plain PHP,
  ArnSignature, ArnClient .inc.php          global namespace, no OJS calls
ArnPlugin.php, ojs34/                     OJS 3.4 and 3.5 (namespace APP\plugins\generic\arn)
scheduledTasks.xml / scheduledTasks34.xml Acron task list for 3.3 / 3.4; 3.5 uses registerSchedules()
locale/en_US, id_ID / locale/en, id       3.3 / 3.4+, same messages (tests/ArnLocaleTest.php)
templates/settings.tpl                    shared; the forms pass in the URLs
```

Where 3.4 and 3.5 differ (review assignments through a DAO or `Repo::reviewAssignment()`, notifications, one-click access, task scheduling), `ArnPluginBase::isOjs35()` decides. OJS 3.3 never reads `ArnPlugin.php` or `ojs34/`, so those files may use PHP 8 syntax; the shared files may not.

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

`runScheduledTasks.php` skips the poll if it ran in the last 15 minutes: clear `last_run` for `ArnPollTask` in `scheduled_tasks` first.

### OJS 3.4 and 3.5

Two more stacks, each with its own database, share Mailpit and the live plugin folder: OJS 3.4 at http://localhost:8092 and OJS 3.5 at http://localhost:8093 (admin / admin). Name the service, or compose also starts the 3.3 stack.

```bash
docker compose --profile ojs34 up -d ojs34
```

```bash
docker compose --profile ojs35 up -d ojs35
```

```bash
docker compose --profile ojs34 exec -u apache ojs34 php /dev-tools/seed34.php
```

```bash
docker compose --profile ojs35 exec -u www-data ojs35 php /dev-tools/seed34.php
```

Settings and `send_event.py` work as on 3.3. The base URLs are `http://localhost:8092/index.php/jua/arn` and, on 3.5, which puts the locale in the URL, `http://localhost:8093/index.php/jua/en/arn`. To poll now:

```bash
docker compose --profile ojs34 exec -u apache ojs34 php tools/runScheduledTasks.php plugins/generic/arn/scheduledTasks34.xml
```

```bash
docker compose --profile ojs35 exec -u www-data ojs35 php lib/pkp/tools/scheduler.php run
```

On 3.5, `run` starts the poll only on a quarter hour (`scheduler.php list` shows the next run).

### Tests

Install PHPUnit once (only the 3.3 image has Composer), then run the tests and lint in each OJS image (PHP 8.1 for 3.3, 8.3 for 3.4 and 3.5):

```bash
docker run --rm --entrypoint sh -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD":/app -w /app pkpofficial/ojs:3_3_0-21 -c 'php /usr/local/bin/composer.phar install -q'
```

```bash
for img in 3_3_0-21 3_4_0-13 3_5_0-7; do docker run --rm --entrypoint sh -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD":/app -w /app pkpofficial/ojs:$img -c 'vendor/bin/phpunit && find plugins -name "*.php" -exec php -l {} \; | grep -v "^No syntax errors"'; done
```

`docker compose --profile ojs34 --profile ojs35 down -v` removes the stacks and their data.

## Version scan

```bash
python3 tools/version_scan.py --sample 600
```

This samples Indonesian journals from OpenAlex and reads each homepage's `generator` meta tag. The result from 2026-12-17: OJS 3.3 is 54% of OJS sites, and 3.4 and 3.5 are 14% each.

## Release

1. Bump `release` and `date` in `plugins/generic/arn/version.xml`.
2. Build the file. Keep the name `arn.tar.gz`: OJS 3.3 takes the plugin's name from it, and the download URL stays the same.

   ```bash
   tar -czf dist/arn.tar.gz -C plugins/generic arn
   ```

3. Try it through OJS's "Upload a new plugin" on each dev stack: 3.3 at :8090, 3.4 at :8092 and 3.5 at :8093.
4. Upload it over `https://cdn.aksara.science/arn.tar.gz`, then purge that URL from the CDN cache, which keeps it for 4 hours.

The Reviewer Network links to that URL through `NEXT_PUBLIC_OJS_PLUGIN_URL`, so a release needs no change there.
