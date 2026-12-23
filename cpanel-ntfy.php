#!/usr/bin/env php
<?php

/**
 * cpanel-ntfy: phone alerts from a cPanel hosting account through ntfy.
 *
 * One file, started by a cron job of the account. It reads the account with cPanel's own `uapi` command, so it needs no
 * API token and no root. https://github.com/arabyhost/cpanel-ntfy
 */

declare(strict_types=1);

ini_set('display_errors', 'stderr');

const VERSION = '1.0.0';

const TEXTS = [
    'en' => [
        'disk' => ['Disk space: %d%% used', '%s of %s used on %s. When it is full, email stops arriving and the site cannot save anything.'],
        'files' => ['Number of files: %d%% used', '%s of %s files on %s. Old backups, caches and mail are the usual reason.'],
        'down' => ['%s is down', '%s'],
        'certificate' => ['%s: certificate problem', '%s'],
        'expires' => ['%s: certificate ends soon (days left: %d)', 'It ends on %s. The automatic renewal should have replaced it by now: run AutoSSL in cPanel under SSL/TLS Status.'],
        'errors' => ['%s: new PHP errors (%d)', "%s\n\nFile: %s"],
        'cron' => ['Cron job failed: %s', "It ended with code %d after %s.\n\n%s"],
        'solved' => ['Solved: %s', 'It lasted %s.'],
        'test' => ['Alerts work', '%s will write here when something is wrong. Watched sites: %s'],
        'answer' => 'The site answered with HTTP %d.',
        'silent' => 'No answer: %s.',
        'untrusted' => 'Browsers show visitors a warning: %s.',
        'nothing' => 'It wrote nothing.',
        'sizes' => ['MB', 'GB'],
        'times' => ['s', 'min', 'h'],
    ],
    'ar' => [
        'disk' => ['المساحة: مستخدم %d%%', 'مستخدم %s من %s في حساب %s. إذا امتلأت المساحة يتوقف وصول البريد ولا يستطيع الموقع حفظ شيء.'],
        'files' => ['عدد الملفات: مستخدم %d%%', '%s من %s ملف في حساب %s. السبب المعتاد نسخ احتياطية قديمة أو ملفات كاش أو بريد متراكم.'],
        'down' => ['توقف موقع %s', '%s'],
        'certificate' => ['مشكلة في شهادة %s', '%s'],
        'expires' => ['شهادة %s تقترب من نهايتها (الأيام الباقية: %d)', 'تنتهي في %s. كان يجب أن تتجدد تلقائيًا قبل الآن: شغّل AutoSSL من صفحة SSL/TLS Status في cPanel.'],
        'errors' => ['%s: أخطاء PHP جديدة (%d)', "%s\n\nالملف: %s"],
        'cron' => ['فشلت المهمة المجدولة: %s', "انتهت بالكود %d بعد %s.\n\n%s"],
        'solved' => ['انتهت المشكلة: %s', 'استمرت %s.'],
        'test' => ['التنبيهات تعمل', 'سيصلك هنا تنبيه من %s عند حدوث مشكلة. المواقع المراقبة: %s'],
        'answer' => 'رد الموقع بالكود HTTP %d.',
        'silent' => 'لا رد: %s.',
        'untrusted' => 'يرى الزائر تحذيرًا من المتصفح: %s.',
        'nothing' => 'لم تكتب المهمة شيئًا.',
        'sizes' => ['ميجابايت', 'جيجابايت'],
        // one, two, three to ten; from eleven on the word is singular again
        'times' => [['ثانية', 'ثانيتين', 'ثوانٍ'], ['دقيقة', 'دقيقتين', 'دقائق'], ['ساعة', 'ساعتين', 'ساعات']],
    ],
];

exit(main(array_slice($argv, 1)));

function main(array $arguments): int
{
    $home = getenv('HOME') ?: (posix_getpwuid(posix_geteuid())['dir'] ?? '.');
    $file = getenv('CPANEL_NTFY_CONFIG') ?: $home.'/.cpanel-ntfy.ini';
    $command = array_shift($arguments) ?? 'check';

    try {
        switch ($command) {
            case 'setup':
                return setup($file);
            case 'check':
                return check(settings($file), $home, in_array('--dry-run', $arguments, true));
            case 'test':
                $settings = settings($file);
                send($settings, 'test', [], [account($home), implode(', ', sites($settings)) ?: '-'], 3, 'white_check_mark');
                echo "Sent. It is on every phone that follows the topic.\n";

                return 0;
            case 'run':
                return run(settings($file), $arguments);
            case '--version':
                echo VERSION, "\n";

                return 0;
        }
    } catch (RuntimeException $error) {
        fwrite(STDERR, 'cpanel-ntfy: '.$error->getMessage()."\n");

        return 2;
    }

    fwrite(STDERR, "Usage: php cpanel-ntfy.php [setup | test | check [--dry-run] | run [--name NAME] -- COMMAND]\n");

    return 2;
}

/** Writes a configuration with a topic nobody can guess. */
function setup(string $file): int
{
    if (is_file($file)) {
        throw new RuntimeException("$file is already there. Change it in a text editor.");
    }
    $topic = 'cpanel-'.bin2hex(random_bytes(10));
    $lines = <<<INI
    ; Follow this address in the ntfy app. Whoever knows it can read the alerts, so keep it to yourself.
    topic = "https://ntfy.sh/$topic"
    ; An access token, when the topic is protected
    token = ""
    ; en or ar
    language = "en"
    ; Sites to open, separated by commas. Empty: every domain of the account
    sites = ""
    ; Alert when this much of the disk space or of the number of files is used, in percent
    disk = 85
    files = 85
    ; Alert when a certificate ends within this many days
    certificate_days = 10
    ; Alert on new fatal PHP errors in the error_log files of the sites: on or off
    php_errors = on
    ; Say it again after this many hours while the problem is still there. 0: say it once
    repeat_hours = 24

    INI;
    $mask = umask(0077);
    $written = file_put_contents($file, preg_replace('/^    /m', '', $lines));
    umask($mask);
    if ($written === false) {
        throw new RuntimeException("cannot write $file");
    }
    $here = realpath(__FILE__);
    $php = is_file('/usr/local/bin/php') ? '/usr/local/bin/php' : PHP_BINARY; // A cron job needs the full path.
    echo <<<TEXT
    Settings: $file

    1. Install the ntfy app and follow this address:
       https://ntfy.sh/$topic
    2. Try it:
       php $here test
    3. Add this line in cPanel under Cron Jobs:
       */10 * * * * $php $here

    TEXT;

    return 0;
}

function settings(string $file): array
{
    if (! is_file($file)) {
        throw new RuntimeException("there are no settings in $file. Run: php cpanel-ntfy.php setup");
    }
    $given = @parse_ini_file($file, false, INI_SCANNER_TYPED);
    if ($given === false) {
        throw new RuntimeException("$file is not a valid settings file");
    }
    $settings = array_merge(['topic' => '', 'token' => '', 'language' => 'en', 'sites' => '', 'disk' => 85, 'files' => 85, 'certificate_days' => 10, 'php_errors' => true, 'repeat_hours' => 24], $given);
    if (! preg_match('#^(https?://[^/\s]+)/([A-Za-z0-9_-]{1,64})$#', (string) $settings['topic'])) {
        throw new RuntimeException('topic must be a full address such as https://ntfy.sh/my-topic');
    }
    if (! isset(TEXTS[$settings['language']])) {
        throw new RuntimeException('language must be en or ar');
    }
    if (! function_exists('curl_init')) {
        throw new RuntimeException('this PHP has no curl extension');
    }

    return $settings;
}

/** Looks at the account and says what changed since the last time. */
function check(array $settings, string $home, bool $dryRun): int
{
    $memory = $home.'/.cpanel-ntfy.json';
    $lock = fopen($memory.'.lock', 'c');
    if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
        return 0; // The last check is still working.
    }
    $before = is_file($memory) ? (json_decode((string) file_get_contents($memory), true) ?: []) : [];
    $before += ['problems' => [], 'suspected' => [], 'logs' => []];
    $now = time();
    $suspected = [];
    $logs = $before['logs'];
    $account = account($home);

    $problems = quota($settings, $account);
    foreach (look(sites($settings)) as $site => $seen) {
        foreach (judge($site, $seen, (int) $settings['certificate_days'], $settings['language']) as $key => $problem) {
            // One lost request is not an outage: a site has to fail two checks in a row.
            if (str_starts_with($key, 'down:') && ! isset($before['suspected'][$key]) && ! isset($before['problems'][$key]) && ! $dryRun) {
                $suspected[$key] = $now;

                continue;
            }
            $problems[$key] = $problem;
        }
    }

    foreach ($settings['php_errors'] ? errors($home, $logs) : [] as $log => $found) {
        $alert = ['kind' => 'errors', 'title' => [basename(dirname($log)), $found['count']], 'body' => [$found['last'], $log], 'priority' => 4, 'tag' => 'beetle'];
        $dryRun ? show($settings, $alert) : send($settings, $alert['kind'], $alert['title'], $alert['body'], $alert['priority'], $alert['tag']);
    }

    if ($dryRun) {
        foreach ($problems as $problem) {
            show($settings, $problem);
        }
        echo $problems ? '' : "Nothing to report.\n";

        return 0;
    }

    $kept = [];
    foreach ($problems as $key => $problem) {
        $old = $before['problems'][$key] ?? null;
        $repeat = (float) $settings['repeat_hours'] * 3600;
        $due = $old === null || $problem['priority'] > $old['priority'] || ($repeat > 0 && $now - $old['said'] >= $repeat);
        if ($due) {
            send($settings, $problem['kind'], $problem['title'], $problem['body'], $problem['priority'], $problem['tag'], $problem['click'] ?? null);
        }
        $kept[$key] = ['since' => $old['since'] ?? $now, 'said' => $due ? $now : $old['said'], 'priority' => $problem['priority'], 'name' => text($settings, $problem['kind'], 0, $problem['title'])];
    }
    foreach (array_diff_key($before['problems'], $problems) as $old) {
        send($settings, 'solved', [$old['name']], [duration($settings, $now - $old['since'])], 3, 'white_check_mark');
    }

    $mask = umask(0077);
    file_put_contents($memory.'.new', json_encode(['problems' => $kept, 'suspected' => $suspected, 'logs' => $logs], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT));
    rename($memory.'.new', $memory);
    umask($mask);

    return 0;
}

/** Runs a cron job and writes only when it fails. */
function run(array $settings, array $arguments): int
{
    $name = null;
    if (($arguments[0] ?? '') === '--name') {
        $name = $arguments[1] ?? null;
        $arguments = array_slice($arguments, 2);
    }
    if (($arguments[0] ?? '') === '--') {
        array_shift($arguments);
    }
    if ($arguments === []) {
        throw new RuntimeException('no command given. Example: run --name backup -- /bin/sh ~/backup.sh');
    }

    $started = microtime(true);
    $process = proc_open($arguments, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes);
    if ($process === false) {
        throw new RuntimeException('cannot start '.$arguments[0]);
    }
    $tail = '';
    while (! feof($pipes[1])) {
        $part = (string) fread($pipes[1], 8192);
        echo $part;
        $tail = substr($tail.$part, -4000);
    }
    fclose($pipes[1]);
    $code = proc_close($process);
    if ($code !== 0) {
        $lines = array_slice(preg_split('/\R/', trim($tail)), -12);
        send($settings, 'cron', [$name ?? basename($arguments[0])], [$code, duration($settings, (int) round(microtime(true) - $started)), implode("\n", $lines) ?: TEXTS[$settings['language']]['nothing']], 4, 'rotating_light');
    }

    return $code;
}

function account(string $home): string
{
    return posix_getpwuid(posix_geteuid())['name'] ?? basename($home);
}

/** One answer of cPanel's command, or null when this machine has no cPanel. */
function uapi(string $module, string $function): ?array
{
    static $command = null;
    if ($command === null) {
        $command = getenv('CPANEL_NTFY_UAPI') ?: (is_executable('/usr/bin/uapi') ? '/usr/bin/uapi' : '/usr/local/cpanel/bin/uapi');
    }
    if (! is_executable($command)) {
        return null;
    }
    $process = proc_open([$command, '--output=json', $module, $function], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
    if ($process === false) {
        return null;
    }
    $answer = json_decode((string) stream_get_contents($pipes[1]), true);
    fclose($pipes[1]);
    proc_close($process);

    return ($answer['result']['status'] ?? 0) == 1 ? ($answer['result']['data'] ?? null) : null;
}

function quota(array $settings, string $account): array
{
    $quota = uapi('Quota', 'get_quota_info');
    $problems = [];
    foreach (['disk' => ['megabytes_used', 'megabyte_limit'], 'files' => ['inodes_used', 'inode_limit']] as $kind => [$used, $limit]) {
        $most = (float) ($quota[$limit] ?? 0);
        $now = (float) ($quota[$used] ?? 0);
        if ($most <= 0 || $now / $most * 100 < (float) $settings[$kind]) {
            continue; // 0 means that the account has no limit.
        }
        $percent = (int) floor($now / $most * 100);
        [$mega, $giga] = TEXTS[$settings['language']]['sizes'];
        $say = $kind === 'disk' ? static fn (float $n): string => $n >= 1024 ? round($n / 1024, 1)." $giga" : round($n)." $mega" : static fn (float $n): string => number_format($n);
        $problems[$kind] = ['kind' => $kind, 'title' => [$percent], 'body' => [$say($now), $say($most), $account], 'priority' => $percent >= 95 ? 5 : 4, 'tag' => 'floppy_disk'];
    }

    return $problems;
}

/** The addresses to open: those in the settings, or every domain of the account. */
function sites(array $settings): array
{
    $sites = array_filter(array_map('trim', explode(',', (string) $settings['sites'])));
    if ($sites === []) {
        $domains = uapi('DomainInfo', 'list_domains') ?? [];
        $sites = array_merge([$domains['main_domain'] ?? ''], $domains['addon_domains'] ?? []);
    }

    return array_values(array_unique(array_filter(array_map(static fn (string $s): string => $s === '' || str_contains($s, '://') ? $s : 'https://'.$s.'/', $sites))));
}

/** Opens all the sites at the same time. */
function look(array $sites): array
{
    $all = curl_multi_init();
    $open = [];
    foreach ($sites as $site) {
        $open[$site] = curl_init($site);
        curl_setopt_array($open[$site], [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_CERTINFO => true,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 25, CURLOPT_USERAGENT => 'cpanel-ntfy/'.VERSION, CURLOPT_RANGE => '0-65535']);
        curl_multi_add_handle($all, $open[$site]);
    }
    $errors = [];
    do {
        curl_multi_exec($all, $running);
        while ($done = curl_multi_info_read($all)) {
            $errors[spl_object_id($done['handle'])] = $done['result'];
        }
    } while ($running && curl_multi_select($all) >= -1);

    $seen = [];
    foreach ($open as $site => $handle) {
        $ends = curl_getinfo($handle, CURLINFO_CERTINFO)[0]['Expire date'] ?? null;
        $seen[$site] = ['error' => $errors[spl_object_id($handle)] ?? 0, 'text' => curl_error($handle), 'status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'ends' => $ends === null ? null : (strtotime($ends) ?: null)];
        curl_multi_remove_handle($all, $handle);
    }

    return $seen;
}

function judge(string $site, array $seen, int $days, string $language): array
{
    $name = preg_replace('#^https?://|/$#', '', $site);
    $say = TEXTS[$language];
    // 51 and 60: curl reached the site and does not trust its certificate.
    if (in_array($seen['error'], [51, 60], true)) {
        return ["certificate:$name" => ['kind' => 'certificate', 'title' => [$name], 'body' => [sprintf($say['untrusted'], $seen['text'])], 'priority' => 5, 'tag' => 'lock', 'click' => $site]];
    }
    // 18 and 56 with a status: the site answered, and the connection was closed without a proper goodbye. That is not an outage.
    if (in_array($seen['error'], [18, 56], true) && $seen['status'] > 0) {
        $seen['error'] = 0;
    }
    if ($seen['error'] !== 0 || $seen['status'] >= 500) {
        $why = $seen['error'] !== 0 ? sprintf($say['silent'], $seen['text'] ?: curl_strerror($seen['error'])) : sprintf($say['answer'], $seen['status']);

        return ["down:$name" => ['kind' => 'down', 'title' => [$name], 'body' => [$why], 'priority' => 5, 'tag' => 'rotating_light', 'click' => $site]];
    }
    $left = $seen['ends'] === null ? PHP_INT_MAX : (int) floor(($seen['ends'] - time()) / 86400);
    if ($left <= $days) {
        return ["certificate:$name" => ['kind' => 'expires', 'title' => [$name, $left], 'body' => [date('Y-m-d', $seen['ends'])], 'priority' => $left <= 3 ? 5 : 4, 'tag' => 'lock', 'click' => $site]];
    }

    return [];
}

/** New fatal errors since the last check, in the error_log of each site's folder. The first time only remembers where the file ends. */
function errors(string $home, array &$logs): array
{
    $files = array_merge(glob($home.'/public_html/error_log') ?: [], glob($home.'/public_html/*/error_log') ?: []);
    $found = [];
    foreach ($files as $file) {
        $size = (int) filesize($file);
        $from = $logs[$file] ?? $size;
        $logs[$file] = $size;
        if ($size <= $from) {
            continue; // Nothing new, or the file was emptied.
        }
        $new = (string) file_get_contents($file, false, null, max($from, $size - 262144));
        if (preg_match_all('/^.*PHP (?:Fatal|Parse) error:.*$/m', $new, $lines)) {
            $last = preg_replace('/^\[[^\]]*\]\s*/', '', end($lines[0]));
            $found[$file] = ['count' => count($lines[0]), 'last' => substr($last, 0, 400)];
        }
    }
    $logs = array_intersect_key($logs, array_flip($files));

    return $found;
}

function duration(array $settings, int $seconds): string
{
    if ($seconds < 60) {
        return amount($settings, $seconds, 0);
    }
    if ($seconds < 3600) {
        return amount($settings, intdiv($seconds, 60), 1);
    }
    $minutes = intdiv($seconds % 3600, 60);

    return amount($settings, intdiv($seconds, 3600), 2).($minutes === 0 ? '' : ($settings['language'] === 'ar' ? ' و' : ' ').amount($settings, $minutes, 1));
}

function amount(array $settings, int $number, int $unit): string
{
    $word = TEXTS[$settings['language']]['times'][$unit];
    if (is_string($word)) {
        return "$number $word";
    }

    return match (true) {
        $number === 1 => $word[0],
        $number === 2 => $word[1],
        $number >= 3 && $number <= 10 => "$number $word[2]",
        default => "$number $word[0]",
    };
}

function text(array $settings, string $kind, int $part, array $values): string
{
    return vsprintf(TEXTS[$settings['language']][$kind][$part], $values);
}

function show(array $settings, array $alert): void
{
    echo '- ', text($settings, $alert['kind'], 0, $alert['title']), "\n  ", text($settings, $alert['kind'], 1, $alert['body']), "\n";
}

function send(array $settings, string $kind, array $title, array $body, int $priority, string $tag, ?string $click = null): void
{
    preg_match('#^(https?://[^/]+)/(.+)$#', $settings['topic'], $address);
    $message = ['topic' => $address[2], 'title' => text($settings, $kind, 0, $title), 'message' => text($settings, $kind, 1, $body), 'priority' => $priority, 'tags' => [$tag]];
    if ($click !== null) {
        $message['click'] = $click;
    }
    $request = curl_init($address[1].'/');
    curl_setopt_array($request, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => 'cpanel-ntfy/'.VERSION,
        CURLOPT_POSTFIELDS => json_encode($message, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $settings['token'] !== '' ? ['Authorization: Bearer '.$settings['token']] : [])]);
    $answer = curl_exec($request);
    $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    if ($answer === false || $status !== 200) {
        throw new RuntimeException('ntfy did not take the alert: '.($answer === false ? curl_error($request) : "HTTP $status ".substr((string) $answer, 0, 200)));
    }
}
