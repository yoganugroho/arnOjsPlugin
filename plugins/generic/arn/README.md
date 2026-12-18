# Aksara Reviewer Network plugin for OJS 3.3, 3.4 and 3.5

Adds paid, vetted reviewers from [Aksara Reviewer Network](https://reviewer.aksara.science) to your OJS review rounds.

You post and run the jobs on the Aksara Review website. When a job is funded, or a free job is accepted, Aksara Review tells this plugin. The plugin then:

1. finds the reviewer's OJS account by email, or creates one (on OJS 3.3 they set their own password from the review request; on 3.4 and 3.5 OJS sends its usual reviewer registration email with a password);
2. gives them the Reviewer role in your journal;
3. adds them to the submission's current review round, with your journal's default due dates and access to the round's review files;
4. sends OJS's usual review request email.

If Aksara Review cancels the job before the reviewer submits, the plugin cancels the review assignment and sends OJS's "review cancelled" email.

The plugin handles no payments. Approving the report, asking for a revision and paying the reviewer all happen on Aksara Review.

**Requires** OJS 3.3, 3.4 or 3.5 (tested on 3.3.0-21, 3.4.0-13 and 3.5.0-7). The same file installs on all three, and the plugin keeps working when you upgrade OJS from one to the next. Older OJS versions can still use Aksara Review by hand: after funding, Aksara Review shows the reviewer's name, email and ORCID iD on the job's page, and you add them in OJS yourself.

## Install

1. Download [`arn.tar.gz`](https://cdn.aksara.science/arn.tar.gz). Don't rename it: OJS reads the plugin's name from the file name. The same steps are on [reviewer.aksara.science/ojs](https://reviewer.aksara.science/ojs), a page you can send to your site admin.
2. In OJS, go to **Settings → Website → Plugins → Upload a new plugin** and upload the file. OJS creates the plugin's two tables.

   Or, from the command line: unpack the folder to `plugins/generic/arn`, then run
   `php lib/pkp/tools/installPluginVersion.php plugins/generic/arn/version.xml` from the OJS folder.
3. Enable **Aksara Reviewer Network** in the list of generic plugins.

## Set up

On Aksara Review, in your publisher account, open the journal's connection. You need its **API key** (`arnk_…`) and **webhook secret** (`whsec_…`).

In OJS, open the plugin's **Settings**:

- **Aksara Review API URL**: leave the default, `https://reviewer.aksara.science/api/v1`.
- **API key** and **Webhook secret**: paste them. Once saved, they are never shown again. Leave a field blank to keep what is saved.
- Click **Test connection**. It should say "Connected to Aksara Review as" followed by your journal's name.
- **Base URL to give Aksara Review**: the page shows an address like `https://your.site/index.php/<journal>/arn`. Paste it into the journal's connection on Aksara Review, so it can notify OJS right away.

When you post a job on Aksara Review, enter the **OJS submission ID** (the number in the submission's workflow URL). The submission must be in the Review stage when the reviewer is ready.

### If Aksara Review can't reach your site

Some sites can't receive notifications from Aksara Review: those behind a firewall, or with `disable_path_info = On`. The plugin also checks Aksara Review every 15 minutes, so it still works, just later. This needs OJS's scheduled tasks to run:

- **OJS 3.3 and 3.4:** the **Acron** plugin enabled (Settings → Website → Plugins), or a cron job:
  - 3.3: `*/15 * * * * php /path/to/ojs/tools/runScheduledTasks.php plugins/generic/arn/scheduledTasks.xml`
  - 3.4: `*/15 * * * * php /path/to/ojs/tools/runScheduledTasks.php plugins/generic/arn/scheduledTasks34.xml`
- **OJS 3.5:** nothing to set up. OJS's built-in task runner (`[schedule] task_runner = On` in `config.inc.php`, the default) runs the check while people use the journal's site. If you run OJS's scheduler from cron instead, it runs this check too:
  `* * * * * php /path/to/ojs/lib/pkp/tools/scheduler.php run`

## When something goes wrong

If the plugin can't add a reviewer (no such submission, the submission isn't in review, it was declined, and so on), every journal manager gets an OJS task and an email that say why. Add the reviewer by hand from the details on the job's page on Aksara Review.

Each message from Aksara Review is handled once, even if it arrives twice. Your server's error log records failures without the key or the secret.

## Licence

GNU General Public License v3. See `LICENSE`.
