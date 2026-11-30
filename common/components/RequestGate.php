<?php

declare(strict_types=1);

namespace common\components;

use Throwable;
use yii\redis\Connection;

/**
 * Cheap front door, called from frontend/config/bootstrap.php BEFORE the Yii application is
 * created, so turning a scraper away costs a fraction of a megabyte instead of a full app
 * request (each one keeps a ~200 MB PHP-FPM worker busy on the shared MyDevil host).
 *
 * 1. Declared bots that are not on the allow list (SEO crawlers, scripts, headless browsers,
 *    empty user agent; see BotDetector) get 403. Search engines, link previews and AI
 *    assistants pass.
 * 2. Per-IP rate limit (per minute and per hour) with counters in Redis that expire within two
 *    hours; the IP is hashed and never stored elsewhere. Over the limit: a small 429 page.
 *    Set GATE_RATE_LIMIT=observe in the environment to only count instead of blocking.
 *
 * 0. Requests for any host other than GATE_HOSTS (default gamentator.com, www.gamentator.com)
 *    get a 301 to the canonical host: the wildcard DNS record would otherwise serve the whole
 *    site on every made-up subdomain bots try.
 *
 * Fails open: no Redis, a bad config or any error lets the request through untouched.
 * Daily counters per reason live in Redis under gamentator:gate:stats:<host>:<Y-m-d>.
 */
final class RequestGate
{
    /** Bots we want: search engines, link previews, AI assistants. */
    private const GOOD_BOTS = '/googlebot|google-inspectiontool|googleother|adsbot-google|storebot-google|mediapartners-google'
        . '|google-extended|feedfetcher-google|bingbot|bingpreview|msnbot|adidxbot|applebot|yandex|duckduck'
        . '|facebookexternalhit|facebookbot|meta-externalagent|whatsapp|telegram|discord|slack|twitterbot|linkedinbot'
        . '|pinterest|gptbot|oai-searchbot|chatgpt-user|claudebot|claude-user|claude-searchbot|perplexity/i';

    /** Never gated: JSON API, OAuth callbacks, crawler plumbing and static files that reach PHP. */
    private const ALWAYS_ALLOWED = '~^/(api/|auth/|robots\.txt|sitemap[^/]*\.xml|assets/|css/|js/|img/|favicon|site\.webmanifest)~';

    private const NAMESPACE = 'gamentator';
    private const STATS_TTL = 40 * 86400;
    private const PER_MINUTE = 40;
    private const PER_HOUR = 150;

    public static function guard(): void
    {
        try {
            if (PHP_SAPI === 'cli' || getenv('GATE_ENABLED') === '0') {
                return;
            }
            // Only the real site answers. The wildcard DNS record sends any made-up subdomain
            // (stage., m., click., ...) here; bots probe them and each one would boot the full
            // app and show Google a duplicate of the whole site. One cheap 301 instead.
            $host = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
            $hosts = array_filter(array_map('trim', explode(',', (string) (getenv('GATE_HOSTS') ?: 'gamentator.com,www.gamentator.com'))));
            if ($host !== '' && !in_array($host, $hosts, true) && !str_ends_with($host, '.localhost') && $host !== 'localhost' && filter_var($host, FILTER_VALIDATE_IP) === false) {
                self::redirectToCanonical(reset($hosts) ?: 'gamentator.com');
            }

            $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
            if (preg_match(self::ALWAYS_ALLOWED, $path) === 1) {
                return;
            }

            $ua = trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
            $verdict = self::classify($ua);
            if ($verdict === 'good') {
                return;
            }

            $redis = self::redis();
            $host = $host !== '' ? $host : 'site';

            if ($verdict === 'bad') {
                self::count($redis, $host, 'bot');
                self::deny(403, 'text/plain', "Automated access is not allowed.\n");
            }

            if ($redis === null) {
                return;
            }
            [$ip, $public] = self::clientIp();
            if (!$public) {
                self::count($redis, $host, 'ip_private'); // behind a proxy: never limit a shared IP
                return;
            }

            $base = self::NAMESPACE . ':gate:rl:' . $host . ':' . md5($ip);
            $now = time();
            $minuteKey = $base . ':m' . intdiv($now, 60);
            $hourKey = $base . ':h' . intdiv($now, 3600);
            $m = (int) $redis->executeCommand('INCR', [$minuteKey]);
            $redis->executeCommand('EXPIRE', [$minuteKey, 120]);
            $h = (int) $redis->executeCommand('INCR', [$hourKey]);
            $redis->executeCommand('EXPIRE', [$hourKey, 7200]);
            if ($m <= self::PER_MINUTE && $h <= self::PER_HOUR) {
                return;
            }

            $enforce = getenv('GATE_RATE_LIMIT') !== 'observe';
            self::count($redis, $host, $enforce ? 'rate' : 'rate_observed');
            if ($enforce) {
                header('Retry-After: ' . ($m > self::PER_MINUTE ? 60 : 3600));
                self::deny(429, 'text/html', self::slowDownPage());
            }
        } catch (Throwable) {
            // fail open
        }
    }

    /** 'good' (allowed bot), 'bad' (declared bot we refuse) or 'browser'. */
    public static function classify(string $ua): string
    {
        if ($ua === '') {
            return 'bad';
        }
        if (preg_match(self::GOOD_BOTS, $ua) === 1) {
            return 'good';
        }

        return BotDetector::isBot($ua) ? 'bad' : 'browser';
    }

    /**
     * Visitor IP and whether it is public: REMOTE_ADDR unless it is private/loopback (a local
     * proxy), then the first public address from X-Forwarded-For / X-Real-IP.
     *
     * @return array{0:string, 1:bool}
     */
    private static function clientIp(): array
    {
        $public = static fn (string $ip): bool => filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) !== false;
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($public($remote)) {
            return [$remote, true];
        }
        $forwarded = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ($_SERVER['HTTP_X_REAL_IP'] ?? ''));
        foreach (array_map('trim', explode(',', $forwarded)) as $candidate) {
            if ($public($candidate)) {
                return [$candidate, true];
            }
        }

        return [$remote, false];
    }

    /** Same settings as the app's redis component (environments/prod/common/config/main-local.php). */
    private static function redis(): ?Connection
    {
        $socket = (string) getenv('REDIS_SOCKET');
        $host = (string) getenv('REDIS_HOST');
        if ($socket === '' && $host === '') {
            return null;
        }
        try {
            $redis = new Connection([
                'unixSocket' => $socket !== '' ? $socket : null,
                'hostname' => $host !== '' ? $host : 'localhost',
                'port' => (int) (getenv('REDIS_PORT') ?: 6379),
                'password' => getenv('REDIS_PASSWORD') ?: null,
                'database' => (int) (getenv('REDIS_DB') ?: 0),
                'connectionTimeout' => 0.2,
                'dataTimeout' => 0.3,
            ]);
            $redis->open();

            return $redis;
        } catch (Throwable) {
            return null;
        }
    }

    private static function count(?Connection $redis, string $host, string $reason): void
    {
        if ($redis === null) {
            return;
        }
        try {
            $key = self::NAMESPACE . ':gate:stats:' . $host . ':' . date('Y-m-d');
            $redis->executeCommand('HINCRBY', [$key, $reason, 1]);
            $redis->executeCommand('EXPIRE', [$key, self::STATS_TTL]);
        } catch (Throwable) {
        }
    }

    private static function slowDownPage(): string
    {
        $retry = htmlspecialchars((string) ($_SERVER['REQUEST_URI'] ?? '/'), ENT_QUOTES, 'UTF-8');

        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
            . '<title>Slow down a little | Gamentator</title><style>'
            . 'body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0f1218;color:#e5e7eb;'
            . 'font-family:ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;padding:1.5rem}'
            . '.box{max-width:30rem;text-align:center;background:#171b24;border:1px solid #2a3140;border-radius:1rem;padding:2.4rem 2rem}'
            . 'h1{font-size:1.55rem;margin:0 0 .5rem;color:#fff}p{color:#9aa4b2;line-height:1.55;margin:0}'
            . '.btn{display:inline-block;margin-top:1.4rem;background:#4f8cff;color:#fff;border-radius:.6rem;padding:.7rem 1.4rem;'
            . 'font-weight:600;text-decoration:none}small{display:block;margin-top:1rem;color:#6b7383;font-size:.78rem}'
            . '</style></head><body><div class="box">'
            . '<h1>Whoa, speedrunner.</h1>'
            . '<p>You opened a lot of pages in a very short time, so we paused things for a minute. Take a breather, then reload.</p>'
            . '<a class="btn" href="' . $retry . '">Try again</a><small>Error 429 · Too many requests</small></div></body></html>';
    }

    private static function redirectToCanonical(string $canonicalHost): never
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        if ($uri === '' || $uri[0] !== '/') {
            $uri = '/';
        }
        http_response_code(301);
        header('Location: https://' . $canonicalHost . $uri);
        header('Cache-Control: public, max-age=86400');
        exit;
    }

    private static function deny(int $status, string $type, string $body): never
    {
        http_response_code($status);
        header('Content-Type: ' . $type . '; charset=UTF-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        echo $body;
        exit;
    }
}
