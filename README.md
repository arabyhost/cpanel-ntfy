# cpanel-ntfy

Phone alerts from a cPanel hosting account, through [ntfy](https://ntfy.sh). One PHP file and one cron job: no root, no API token, no server of your own.

A hosting account rarely tells you that it is in trouble. The disk fills up and email stops arriving, a certificate does not renew, or the nightly backup has failed since March. This tool runs inside the account, reads it with cPanel's own `uapi` command, and writes to your phone when something changes.

| It tells you | When |
|---|---|
| Disk space, or the number of files, is running out | at 85%, and louder at 95% |
| A site is down | after two failed checks in a row |
| A certificate is refused by browsers, or was not renewed in time | at once, or 10 days before it ends |
| The site writes new fatal PHP errors | with the last error and its file |
| A cron job failed | with its exit code and its last lines |
| A problem is over | with how long it lasted |

Each problem is said once, again when it gets worse, and once a day while it stays. When all is well you hear nothing.

## Set it up

1. Install the ntfy app on your phone (Android or iPhone).
2. Put [`cpanel-ntfy.php`](cpanel-ntfy.php) in your home folder, **not** in `public_html`, with cPanel's File Manager or Git Version Control.
3. In cPanel's Terminal, or over SSH:

   ```
   php ~/cpanel-ntfy.php setup
   ```

   It writes the settings with a topic nobody can guess, and prints the address to follow in the app.
4. Send yourself a test:

   ```
   php ~/cpanel-ntfy.php test
   ```

5. Add a cron job in cPanel under **Cron Jobs**, every ten minutes:

   ```
   */10 * * * * /usr/local/bin/php ~/cpanel-ntfy.php
   ```

No Terminal in your plan? Copy [`settings.example.ini`](settings.example.ini) to `.cpanel-ntfy.ini` in your home folder with the File Manager, write your own long topic name in it, and add the cron job.

## Know when a cron job fails

Put `run` in front of the command. The job's own output and exit code stay as they are.

```
30 3 * * * /usr/local/bin/php ~/cpanel-ntfy.php run --name backup -- /bin/sh ~/backup.sh
```

## Settings

They are in `~/.cpanel-ntfy.ini`.

| Name | Default | What it does |
|---|---|---|
| `topic` | made by `setup` | The full address of the ntfy topic, on ntfy.sh or on your own server |
| `token` | | An access token, when the topic is protected |
| `language` | `en` | `en`, or `ar` for alerts in Arabic |
| `sites` | every domain of the account | Addresses to open, separated by commas |
| `disk`, `files` | `85` | Percent used that starts an alert |
| `certificate_days` | `10` | Days left on a certificate that start an alert |
| `php_errors` | `on` | Alerts for new fatal errors in the `error_log` files |
| `repeat_hours` | `24` | Hours before the same problem is said again. `0` says it once |

`php ~/cpanel-ntfy.php check --dry-run` prints what it would send and sends nothing.

## Good to know

- **It watches from the inside.** When the whole server is down, the cron job is down too and nothing is sent. For that you need a monitor somewhere else, such as Uptime Kuma or a free uptime service.
- **A topic on ntfy.sh is a public address.** Whoever knows its name can read the alerts and write to it. `setup` makes a long random name: keep it private, or use a protected topic with a token.
- Alerts hold the account's name, its domains and the last PHP error. An error can contain a file path. Set `php_errors = off` if that should not leave the server.
- It needs PHP 8.1 or newer with the curl extension, and a host that offers cron jobs. Without cPanel's `uapi` command it still watches the addresses in `sites` and your cron jobs.

## Tests

`python3 tests/run.py` runs the tool against real web servers with good, ending and refused certificates. In every change it also runs against a real ntfy server, on PHP 8.1 to 8.5.

## More

- [cPanel alerts on your phone, step by step](https://arabyhost.com/en/guides/cpanel-ntfy-alerts/), also [in Arabic](https://arabyhost.com/guides/cpanel-ntfy-alerts/).
- [Monitoring a cPanel account](https://arabyhost.com/en/guides/monitor-cpanel-account/) with Prometheus, Zabbix, Checkmk or Nagios.

Made by [ArabyHost](https://arabyhost.com/en/), a web hosting company for Egypt and the Arab world. It works on any cPanel host and is not made by cPanel or ntfy. Questions: support@arabyhost.com. Security reports: see [SECURITY.md](SECURITY.md).

MIT licence.
