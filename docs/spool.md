# Spool

By default each request sends its telemetry at its end, in up to three HTTP requests (one per signal). Under PHP-FPM the worker stays busy until the endpoint answers; under mod_php the visitor waits ([End of request](end-of-request.md)). An [OpenTelemetry Collector](collector.md) on the same host avoids that, but many hosts cannot run one.

With a spool, a request served over HTTP never talks to the endpoint. It writes what it would have sent to files in a directory of yours, or to a Redis server, in microseconds. A drain, run every minute by WP-Cron or a system cron, sends what waits in a few large requests. Use it where no Collector can run (shared hosting, for example), above all under mod_php. Files suit one web server with its own disk; several web servers, or containers without their own disk, need the spool [on Redis](#on-redis).

The cost is time: telemetry reaches the backend one to two minutes after the request.

## Turning it on

```php
use n5s\WpObservability\Bootstrap;
use n5s\WpObservability\Spool\FileSpool;

$bootstrap = Bootstrap::fromEnvironment()
    ->withLogger($logger)
    ->withHttpClient($client)
    ->withSpool(new FileSpool('/home/site/spool'));
```

The drain uses the rest of the configuration, so it is still needed: the endpoint and its headers (`OTEL_EXPORTER_OTLP_ENDPOINT`, `OTEL_EXPORTER_OTLP_HEADERS`), the signals that are on (`OTEL_TRACES_EXPORTER`, `OTEL_LOGS_EXPORTER`, `OTEL_METRICS_EXPORTER`), the timeouts, the compression, the batch sizes and the HTTP client. A signal that is off or has no endpoint is not written. A spool given with neither an endpoint nor an HTTP client is said once (with a client and no endpoint, the line about the client says it):

```
[wp-observability] A spool was given (Bootstrap::withSpool()) but no OTLP endpoint is set (OTEL_EXPORTER_OTLP_ENDPOINT, or a signal's own); nothing will be exported.
```

`FileSpool` takes four arguments:

| Argument | Default | Meaning |
|---|---|---|
| `$directory` | none | Where the files go. Use an absolute path: a relative one depends on the current directory, which differs between a web request and the command line. Created with mode 0700 when missing, its files with mode 0600. |
| `$maxSize` | `FileSpool::DEFAULT_MAX_SIZE`, 128 MiB | The size limit, in bytes ([Limits on what waits](#limits-on-what-waits)). |
| `$interval` | `FileSpool::DEFAULT_INTERVAL`, 60 | The window, in seconds, from 1 to 86,400. Each signal gets one file per window, sent once the window is over. Metrics get one point per series and window. |
| `$maxAge` | `FileSpool::DEFAULT_MAX_AGE`, 86,400 | The age limit, in seconds, at least 1 ([Limits on what waits](#limits-on-what-waits)). |

The directory must be:

- Outside the document root. The files hold URLs, SQL summaries, error messages and whatever the site logs, their names are easy to guess, and the package writes no `.htaccess` or `index.html`. When the directory is inside `$_SERVER['DOCUMENT_ROOT']` (compared as real paths, so a deploy's `current` link counts), the first request that writes logs this once and goes on writing:

  ```
  [wp-observability] The spool's directory /var/www/site/public/spool is inside the web server's document root /var/www/site/public: whoever guesses a file's name can download the telemetry it holds (URLs, SQL summaries, error messages). Give FileSpool a directory outside it.
  ```

- Writable by the site's user alone, never a `/tmp` shared by a host's accounts: another account could plant a file or link under a future window's name, to read the telemetry or make the site write elsewhere. The spool refuses a symbolic link, or a file whose mode is not 0600, under a window's or the lock file's name. The request then loses that signal's telemetry and logs it ([How problems are told](#how-problems-are-told)), for example `The spool refused /tmp/spool/traces-1800000000-1800000060.jsonl: it is a symbolic link. Its directory must be one only the site's user can write into.` A drain that refuses the lock file stops and says the same (the command exits 1). Delete what you did not put there, or choose another directory. The spool does not check who owns the directory.
- On a local disk. Network filesystems are not supported.
- The same path for the web server and the command line, used by the same user: run the command as the web server's user (for example `crontab -u www-data -e`). A command that cannot read and delete the files says so and exits 1.
- Never used by the command as root (`--allow-root`), not even once: `spool.lock` then belongs to root, mode 0600, and every later drain fails with "cannot open its lock file" until it is deleted.
- Not PHP's temporary directory: PHP-FPM's systemd unit sets `PrivateTmp=true`, so the service has a `/tmp` the command line does not see.

## On Redis

`RedisSpool` keeps the spool on a Redis server. Every web server writes to it, so the site has one spool and one drain anywhere sends it all. On one server with a local disk, files are simpler and a little cheaper.

It needs Redis 5.0 or later and the `redis` extension (6.0 or later) or [Predis](https://github.com/predis/predis) (`composer require predis/predis`, 2.0 or later). Build it from a DSN, which needs [symfony/cache](https://symfony.com/doc/current/components/cache.html) (`composer require symfony/cache`, 7.4 or later):

```php
use n5s\WpObservability\Spool\RedisSpool;

$bootstrap->withSpool(RedisSpool::fromDsn('redis://127.0.0.1:6379?timeout=0.5&read_timeout=0.5', 'my-site:spool'));
```

The DSN is Symfony's: a password as `redis://secret@host:6379`, a database as `redis://host:6379/2`, TLS with `rediss://`, options in the query string. Set both `timeout` (connect) and `read_timeout`, in seconds: Symfony's connect timeout is otherwise 30 seconds. `fromDsn()` builds the `redis` extension's client when the extension is loaded, unless the DSN asks for Predis (`class=Predis%5CClient`), else a Predis client. Give it one host ([Supported setups](#supported-setups)). It refuses a DSN that sets `lazy`, which would change when the client connects.

Or with a client you built:

```php
use n5s\WpObservability\Spool\RedisSpool;

// The redis extension: this form connects at the first command.
$redis = new \Redis(['host' => '127.0.0.1', 'port' => 6379, 'connectTimeout' => 0.5, 'readTimeout' => 0.5]);
// Or Predis, which connects at its first command too.
$redis = new \Predis\Client('tcp://127.0.0.1:6379?timeout=0.5&read_write_timeout=0.5');

$bootstrap->withSpool(new RedisSpool($redis, 'my-site:spool'));
```

The client must connect lazily, as in both examples: never call `connect()` or `pconnect()`. The package boots in `wp-config.php` on every request, and a client that connects there throws when Redis is down, taking the site with it. A lazy client connects at the first write, at the end of the request, where a failure only costs that request its telemetry ([How problems are told](#how-problems-are-told)).

Keep the timeouts short. When Redis is down or slow, a request waits up to the connect plus read timeout per signal it writes (three at most), plus one read timeout for a write that starts a window and checks the limits. Under mod_php the visitor waits for that; under PHP-FPM it happens after the response.

A lazy client the site already builds in its configuration works too: its key prefix is added to the spool's keys, its selected database is used, and its serializer or compression leaves the entries untouched. An object cache drop-in's client cannot be used: `object-cache.php` builds it after `wp-config.php`.

`RedisSpool` takes five arguments:

| Argument | Default | Meaning |
|---|---|---|
| `$redis` | none | A `\Redis` of the `redis` extension or a Predis client. `fromDsn()` takes a DSN instead. |
| `$prefix` | none | What every key starts with, for example `my-site:spool`. Not empty. |
| `$maxSize` | `RedisSpool::DEFAULT_MAX_SIZE`, 32 MiB | The size limit, in bytes of that Redis's memory ([Limits on what waits](#limits-on-what-waits)). |
| `$interval` | `RedisSpool::DEFAULT_INTERVAL`, 60 | The window, as for files. |
| `$maxAge` | `RedisSpool::DEFAULT_MAX_AGE`, 86,400 | The age limit, as for files. |

Things to get right:

- The web servers and the drain must use the same server, database and prefix. Two sites on one database need two prefixes, or each site's drain silently sends the other's telemetry to its own backend. This is why the prefix has no default.
- The size limit is memory shared with the Redis's other uses, such as the object cache. Set it to what that Redis can spare. Redis needs about 10 to 20 % more than the entries' bytes, and more for many small windows.
- Use the `noeviction` or a `volatile-*` `maxmemory-policy`. Under `allkeys-*`, common for a cache, a full Redis may silently delete what waits, and a full cache evicts all the time. On a Redis with `maxmemory`, the drain warns of such a policy at most once an hour, and says when expected windows are gone ([How problems are told](#how-problems-are-told)).
- `volatile-*` policies delete only keys with a lifetime, which waiting entries do not have. The drain's lock (two minutes) and the copy it writes while putting back an undelivered window (five minutes) do. If a busy cache under `volatile-ttl` deletes them, the drain stops at its next step, says it lost its lock or that the copy lost entries, and keeps the window whole. The next run resends what the stopped run had sent of that window.
- A full Redis that cannot evict refuses every write: requests lose their telemetry and say so, and the site's other uses of that Redis fail too. Keep the size limit well under its memory. The drain still runs and frees the memory by sending and deleting windows; only putting back an undelivered window is refused, and the window stays whole for the next run.
- A Redis without persistence (neither RDB snapshots nor an append-only file) loses what waits when it restarts.
- Whoever can read that database can read the telemetry. Protect it like the object cache: a password or ACL user, no outside access, TLS (`rediss://`) across a network.

### Supported setups

One Redis server, 5.0 or later, with the `redis` extension 6.0 or later or Predis 2.0 or later. The spool refuses Redis Cluster, `\RedisCluster`, `\RedisArray`, a Predis client of a cluster or of several hosts, and Relay. A client of a replicated Redis, behind Sentinel or not, is accepted and writes to its primary, but the test suite does not cover it.

### What changes beside files

- One drain serves every web server: a system cron running `wp observability flush` on one of them, or WP-Cron on whichever server takes its request. That process must reach the same Redis and export every signal the web servers write.
- Windows are named by the Redis server's clock, so web servers a few seconds apart need no care.
- A lock in Redis keeps one drain at a time. A killed drain holds it for up to two minutes.
- Give every web server the same arguments, the window above all.
- Each host writes its own metric series, and a container's host name changes at each deploy. `withServiceInstance(false)` with `withHostName(false)` gives one set of series for the site, provided no WP-CLI run or command-line script records the same metrics ([Metrics](metrics.md#with-a-spool)).

## What a request does

A request served over HTTP (front pages, admin screens, REST, ajax, `wp-cron.php`, the login page) writes one entry per signal that has something to send, when it would have sent it. A request that ends on a fatal error or out of memory writes too. It never calls the endpoint, so a mod_php visitor does not wait for it and a PHP-FPM worker is free once the entries are written.

Appending an entry of a few kilobytes takes tens of microseconds on an SSD; starting a window's file (listing the directory, creating the file under a random name, then linking it) takes a fraction of a millisecond, once per window and signal. On Redis each entry is one round trip, plus the connection when the client keeps none open: tens of microseconds close by, a fraction of a millisecond for a request's first write or a window start, plus the network's round trip across a network.

WP-CLI runs and command-line PHP scripts do not use the spool: they send their telemetry themselves ([WP-CLI](wp-cli.md#export)). A script that sets `$_SERVER['REQUEST_METHOD']` itself counts as a request served over HTTP and writes to the spool.

Each entry keeps the resource of the code that ran (`service.name`, `service.version`, `deployment.environment.name`), even if the site is deployed again before the drain.

## The drain

WP-Cron and the command run the same drain, one at a time: a second one started meanwhile returns at once. It sends the log records, then the spans, then the metrics, each signal's windows oldest first. A window's entries are merged into requests of at most `OTEL_BLRP_MAX_EXPORT_BATCH_SIZE` log records or `OTEL_BSP_MAX_EXPORT_BATCH_SIZE` spans (512 by default), whole entries only; a window's metrics go in one request.

Requests are retried by the rules of [Retries](end-of-request.md#retries) on every server, since no visitor waits: up to four attempts for a 429, 502, 503, 504 or no response. Each request gets the whole `OTEL_EXPORTER_OTLP_TIMEOUT` (or its signal's) to itself.

- An accepted request's entries are deleted.
- A request given up for a reason that may pass (retries or timeout spent) leaves its window for a later run, and that signal stops for this run; the others go on.
- A request refused for good (400, 401, 413) loses its entries, which are deleted and counted; the next request is attempted.
- A partial success is logged and not sent again.

### By WP-Cron

With a spool, the package schedules the single event `wp_observability/flush`, due at once, when none waits. Each run schedules the next one a minute ahead before draining, so a failed or killed drain does not stop the next. A run starts no request after 30 seconds and leaves the rest to the next. There is nothing to set up, but:

- WP-Cron runs in a request a visit starts at its end, before the visit wrote its own telemetry. A visit's telemetry is therefore sent by a later visit: one to two minutes later on a busy site, at the next visit on a quiet one.
- An event due every minute means about one `wp-cron.php` request per minute with a visit, per site of a network (WordPress starts one when an event is due and none started in the last 60 seconds). Each writes its own telemetry to the spool.
- A host that blocks loopback requests never runs it.
- With `DISABLE_WP_CRON`, it runs only when something calls `wp-cron.php` (a system cron fetching the URL, for example).
- With `ALTERNATE_WP_CRON`, WordPress redirects the visitor and the due events run in the visit's own PHP process, which the drain holds for up to 30 seconds plus one request's timeout.

In those cases, use the command.

### By the command

```bash
wp observability flush
```

It runs the drain once, starts no request after 50 seconds, and prints one line per signal:

```
logs: 1 request(s) sent with 12 log record(s); 0 request(s) failed, 0 log record(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left.
traces: 2 request(s) sent with 640 span(s); 0 request(s) failed, 0 span(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left.
metrics: 1 request(s) sent with 12 data point(s); 0 request(s) failed, 0 data point(s) lost, 0 rejected by the receiver, 0 unreadable entry(ies), 0 window(s) left.
```

| Exit code | When |
|---|---|
| 0 | Nothing waits and nothing was lost, or another drain holds the spool (it prints `Another drain holds the spool: it sends what waits.`). |
| 1 | A request failed or was refused; items were lost; a receiver rejected part of a request (one that always does makes every run exit 1); entries could not be read; windows are left (time ran out, or the command does not export their signal); or the drain stopped on a spool failure (files the user cannot read or write; a Redis unreachable, refusing a call, or that took the lock away), with `Error: The drain stopped:` and the reason. |

Run it every minute from a system cron, as the web server's user, in the site's directory:

```bash
* * * * * cd /var/www/site && wp observability flush
```

The command is the reliable drain: it runs without visits, and a cron monitor can watch its exit code. `wp cron event run wp_observability/flush` runs the same drain but always exits 0. The command exists only when the boot has a spool, an endpoint and an HTTP client; its own run is traced and sends its telemetry directly ([WP-CLI](wp-cli.md#the-spool)), unless the boot records nothing ([Draining without recording](#draining-without-recording)).

The drain sends with its own process's configuration: set the endpoint, the headers and the signals for the command line too, since variables set only in the PHP-FPM pool or web server are not in a cron job's environment. A signal that is off or has no endpoint there stays in the spool: its windows count as left, one line says so, and the command exits 1 until they are sent or deleted. A signal you turned off on purpose leaves its files (`metrics-….jsonl`, for example) or Redis keys to delete by hand.

With files on several web servers, each server has its own spool: run the command on each, since a WP-Cron loopback reaches one server only.

### Draining without recording

Both triggers exist only where the package boots: a WP-CLI run that leaves `boot()` out has no `wp observability flush`, and a `wp-cron.php` request that leaves it out runs the event with nothing to call. `OTEL_SDK_DISABLED=true` does the same. To stop recording a context that must still drain, keep the boot and turn the recording off there:

```php
$bootstrap
    ->withSpool(new FileSpool('/home/site/spool'))
    ->withRecording(!\defined('WP_CLI'))
    ->boot();
```

Such a boot reads the configuration, checks the options, says the lines about the export (an endpoint without a client, a spool without an endpoint, compression without zlib), registers the WP-Cron event and, in a WP-CLI run, the command. It records nothing: no trace, no log record, no metric, no error handler, no header or meta, and `Observability::get()` does nothing, as when the package is disabled. `boot()` returns `null`. The lines about `service.instance.id`, `OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN` and the SQL metric are not said, since this boot has no resource, span or metric of its own. Without a spool, the boot reads, checks, says and registers nothing, as if `boot()` were left out.

- Pass a value, computed where the boot is written. `WP_CLI` is defined before `wp-config.php` loads in every WP-CLI run. `DOING_CRON` is defined there only in a `wp-cron.php` request: with `ALTERNATE_WP_CRON` the events run inside a visitor's request, and `wp cron event run` is a WP-CLI run, and both define it after `wp-config.php`. A context WordPress finds later (a REST request under a custom prefix, for example) cannot be told apart at that point either.
- The drain's own run is not traced. It still reports through the logger of `withLogger()` and, for the command, its lines and exit code.
- A WP-CLI run that records nothing neither reads nor writes `TRACEPARENT`: a command it launches inherits the value the run received, and its outgoing HTTP calls carry no `traceparent`.
- A WP-CLI run that records nothing writes no metric series of its own, which `withServiceInstance(false)` relies on ([What changes beside files](#what-changes-beside-files)).

To leave only some commands out, set the environment of those commands instead, since each process reads its own. In a crontab, every job below is off and the drain is on:

```bash
OTEL_SDK_DISABLED=true
* * * * * cd /var/www/site && OTEL_SDK_DISABLED=false wp observability flush
*/5 * * * * cd /var/www/site && wp my-plugin sync
```

Add `OTEL_TRACES_SAMPLER=always_off` to the drain's line to keep its run out of the traces: the drain does not read the sampler, and an error in the run is still a log record.

### Turning it off

Run `wp observability flush` once before you remove `withSpool()`: afterwards nothing sends what waits, and the command is gone. Then delete the directory, or on Redis the keys under the prefix, with the site's host, port, database and password (`REDISCLI_AUTH` keeps the password off the command line; with an ACL user, add `--user` and its name to both commands):

```bash
export REDISCLI_AUTH='the password'
redis-cli -h 127.0.0.1 -p 6379 -n 0 --scan --pattern 'my-site:spool:*' | xargs -r redis-cli -h 127.0.0.1 -p 6379 -n 0 unlink
```

Behind a key prefix set on the client, the keys start with that prefix. The `wp_observability/flush` event runs once more with nothing to call and disappears silently; `wp cron event delete wp_observability/flush` removes it at once.

## What arrives, and when

A window is sent once it is over and a drain runs: one to two minutes after the request with the defaults. A browser's own data (a RUM SDK) arrives before the server's.

Spans and log records arrive as written, with their own times and ids; only the number of HTTP requests changes (twenty-five page views of twenty spans each leave in one request). Metrics are added up: one point per series and window, with the window's start and end, from the drain as the only writer. A request counts in the window in which it wrote its entry, and `service.instance.id` names the host, not the PHP worker ([Metrics](metrics.md#with-a-spool)).

Backends limit how old data may be, often to hours. Past it they refuse a request, which is lost and counted, or silently drop the old data. A spool drained every minute stays well inside that; one that waited a night may not.

## What is lost, and what may arrive twice

The spool is a buffer, not a queue with acknowledgements:

- A request killed before or during its final step loses its telemetry, as without a spool, and so does one whose final step another shutdown function stops ([End of request](end-of-request.md#end-of-request)).
- A process killed while writing loses at most that entry. The drain drops and counts unreadable entries.
- Files are not synced to disk: a power loss loses what the system had not written yet. On Redis, see persistence and eviction [above](#on-redis).
- Windows past the age limit, and the oldest ones at the size limit, are deleted.
- A drain killed mid-window resends, at its next run, that window's requests it had already delivered: the same spans and ids, the log records twice, a metric point with the same window (a reader that converts delta points drops it; one that adds points counts it twice). A drain that stops on a failure instead (its HTTP client throws, the spool cannot be rewritten) writes back what it had not delivered, and resends nothing when that succeeds.
- A request refused for good loses its entries; a partial success is never resent.

While the endpoint is down nothing is lost until a limit is reached: a day by default, or less if the size limit comes first.

## Limits on what waits

The request that starts a new window of a signal checks the age and size limits, deleting windows of any signal. The window being written is never deleted.

`$maxAge`, a day by default, deletes windows that ended longer ago, with one line:

```
[wp-observability] The spool deleted 3 window(s) older than its age limit of 86400 seconds.
```

With files it also bounds the file count: with one-minute windows and no drain, a day is 4,320 files for three signals. Each window start lists them all, which takes milliseconds for a day of files. A higher limit or shorter window costs more. Lowering the limit on a full spool deletes everything past it at the next window start, which can take seconds for tens of thousands of files.

`$maxSize`, 128 MiB for files and 32 MiB on Redis, is checked next: the oldest closed windows are deleted until the total fits, with one line:

```
[wp-observability] The spool deleted its 12 oldest window(s) to stay under its limit of 134217728 bytes.
```

Between checks, each signal's current window may grow up to the limit on its own, so for one window the spool can hold up to four times the limit. An entry that would take one signal's window past the limit is refused, and that request loses the signal. Both lines count one window per signal: one minute of three signals is three. With files, the same check removes `….tmp` files older than five minutes left by a killed process.

A warning comes earlier, when more than 15 closed windows of a signal wait, at most once per window and signal:

```
[wp-observability] 42 window(s) of traces wait in the spool: is the drain running?
```

It counts windows, not age: on a quiet site drained by WP-Cron, the last visit always waits for the next one, and an age warning would fire every morning.

## How problems are told

Through the logger given to `withLogger()`. The lines above come from the request that writes.

A request that cannot write (directory missing or read-only, full disk, file at the limit or not made by the spool; Redis unreachable, refusing or full) loses its telemetry and logs one line per signal, worded as a failed export. It does not fall back to the endpoint, and raises no PHP warning. Every request logs while this lasts.

```
[wp-observability] 25 span(s) lost: the spool did not take the entry: The spool cannot create its directory /home/site/spool: mkdir(): Permission denied
[wp-observability] 25 span(s) lost: the spool did not take the entry: The spool's call to Redis failed: Connection refused [tcp://127.0.0.1:6379]
```

The drain logs the first failed request of each signal, then one summary when those lines did not say everything:

```
[wp-observability] Spool: 512 span(s) kept for a later run: OTLP export to https://otlp.example.com/v1/traces returned HTTP 503. 4 attempts in 412 ms, no retry left.
[wp-observability] Spool: 12 log record(s) lost: OTLP export to https://otlp.example.com/v1/logs returned HTTP 400. 1 attempt in 3 ms.
```

A signal the drain's process does not export gives one line per run, and its windows stay:

```
[wp-observability] Spool: 3 window(s) of metrics left: this process exports no metrics.
```

On Redis, the eviction warning and the missing windows (counts are examples):

```
[wp-observability] The spool's Redis deletes any key when it is full (maxmemory-policy allkeys-lru), what waits in the spool included. Give it noeviction or a volatile-* policy.
[wp-observability] 3 window(s) of traces vanished from the spool before a drain took them: is its Redis deleting keys when it is full (maxmemory-policy)?
```

A window start that cannot check the limits says so and keeps its entry:

```
[wp-observability] The spool cannot stay under its limit: The spool's call to Redis failed: Connection refused [tcp://127.0.0.1:6379]
```

A drain that cannot reach Redis, or lost its lock, stops and logs it; the command exits 1 with `Error: The drain stopped:` and the same reason:

```
[wp-observability] Spool: the drain stopped: The spool's call to Redis failed: Connection refused [tcp://127.0.0.1:6379]
[wp-observability] Spool: the drain stopped: The spool lost its lock: it ended after 120 seconds without a call of this drain, Redis deleted it (a restart, or an eviction policy that takes keys with a lifetime), or another drain took it. This drain stops here, and the next run goes on.
```

A run that sent everything logs nothing. A drain run by WP-Cron is a `wp-cron.php` request: its own telemetry goes to the spool and leaves with the next run.
