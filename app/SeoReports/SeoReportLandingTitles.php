<?php

namespace App\SeoReports;

use App\SiteAuditCrawl;
use App\SiteAuditPage;
use App\SiteAuditProject;
use App\Support\HomeUserSites;
use Throwable;

/**
 * Заголовки посадочных из последней проверки аудита сайта.
 */
class SeoReportLandingTitles
{
    /**
     * @param  array<string,mixed>  $snapshot
     * @return array<string,string> path => title
     */
    public static function forSnapshot(array $snapshot, string $domain, int $userId = 0): array
    {
        $paths = self::collectPaths($snapshot, $domain);
        if ($paths === []) {
            return [];
        }

        $crawlId = (int) (($snapshot['titlo_audit']['crawl_id'] ?? 0));
        if ($crawlId < 1) {
            $crawlId = self::latestCrawlId($domain, $userId);
        }
        if ($crawlId < 1) {
            return [];
        }

        try {
            $pages = SiteAuditPage::query()
                ->where('crawl_id', $crawlId)
                ->whereIn('url', self::candidateUrls($domain, $paths))
                ->get(['url', 'final_url', 'title']);
        } catch (Throwable $e) {
            return [];
        }

        $map = [];
        foreach ($pages as $page) {
            $title = trim((string) ($page->title ?? ''));
            foreach ([(string) ($page->url ?? ''), (string) ($page->final_url ?? '')] as $raw) {
                $path = self::pathKey($raw);
                if ($path === '') {
                    continue;
                }
                if ($title === '' && $path === '/') {
                    $title = 'Главная';
                }
                if ($title !== '' && !isset($map[$path])) {
                    $map[$path] = $title;
                }
            }
        }

        if (!isset($map['/'])) {
            $map['/'] = 'Главная';
        }

        return $map;
    }

    public static function titleFor(?string $value, array $titles): ?string
    {
        $path = self::pathKey((string) $value);
        if ($path === '' || empty($titles[$path])) {
            return null;
        }

        return (string) $titles[$path];
    }

    public static function pathKey(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $raw) === 1) {
            $path = (string) (parse_url($raw, PHP_URL_PATH) ?: '/');
            $query = (string) (parse_url($raw, PHP_URL_QUERY) ?: '');
        } elseif (isset($raw[0]) && $raw[0] === '/') {
            $parts = explode('?', $raw, 2);
            $path = $parts[0];
            $query = $parts[1] ?? '';
        } else {
            return '';
        }

        $path = '/' . ltrim($path, '/');
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }
        if ($query !== '') {
            $path .= '?' . $query;
        }

        return $path === '' ? '/' : $path;
    }

    /**
     * @param  array<string,mixed>  $snapshot
     * @return list<string>
     */
    private static function collectPaths(array $snapshot, string $domain): array
    {
        $found = [];
        self::walk($snapshot, $found, $domain);

        return array_keys($found);
    }

    /**
     * @param  mixed  $node
     * @param  array<string,bool>  $found
     */
    private static function walk($node, array &$found, string $domain): void
    {
        if (!is_array($node)) {
            return;
        }
        foreach (['name', 'url', 'page'] as $key) {
            if (!empty($node[$key]) && is_string($node[$key]) && self::belongsToDomain($node[$key], $domain)) {
                $path = self::pathKey($node[$key]);
                if ($path !== '') {
                    $found[$path] = true;
                }
            }
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                self::walk($child, $found, $domain);
            }
        }
    }

    private static function belongsToDomain(string $raw, string $domain): bool
    {
        $raw = trim($raw);
        if ($raw === '') {
            return false;
        }
        if (isset($raw[0]) && $raw[0] === '/') {
            return true;
        }
        if (preg_match('#^https?://#i', $raw) !== 1) {
            return false;
        }
        $host = strtolower((string) (parse_url($raw, PHP_URL_HOST) ?: ''));
        $host = preg_replace('#^www\.#', '', $host) ?: '';
        $want = HomeUserSites::normalizeDomain($domain);
        $want = preg_replace('#^www\.#', '', $want) ?: '';

        return $host !== '' && $want !== '' && $host === $want;
    }

    /**
     * @param  list<string>  $paths
     * @return list<string>
     */
    private static function candidateUrls(string $domain, array $paths): array
    {
        $host = HomeUserSites::normalizeDomain($domain);
        if ($host === '') {
            return [];
        }
        $hosts = [$host];
        if (strpos($host, 'www.') === 0) {
            $hosts[] = substr($host, 4);
        } else {
            $hosts[] = 'www.' . $host;
        }

        $urls = [];
        foreach ($paths as $path) {
            $variants = [$path];
            if ($path !== '/' && substr($path, -1) === '/') {
                $variants[] = rtrim($path, '/');
            } elseif ($path !== '/') {
                $variants[] = $path . '/';
            }
            foreach ($hosts as $h) {
                foreach (['https://', 'http://'] as $scheme) {
                    foreach ($variants as $variant) {
                        $urls[] = $scheme . $h . $variant;
                    }
                }
            }
        }

        return array_values(array_unique($urls));
    }

    private static function latestCrawlId(string $domain, int $userId): int
    {
        $domain = HomeUserSites::normalizeDomain($domain);
        if ($domain === '') {
            return 0;
        }

        try {
            $query = SiteAuditProject::query()->where('domain', $domain);
            if ($userId > 0) {
                $query->where('user_id', $userId);
            }
            $project = $query->orderByDesc('id')->first();
            if (!$project) {
                return 0;
            }
            $crawl = SiteAuditCrawl::query()
                ->where('project_id', $project->id)
                ->where('status', SiteAuditCrawl::STATUS_DONE)
                ->orderByDesc('finished_at')
                ->orderByDesc('id')
                ->first();
        } catch (Throwable $e) {
            return 0;
        }

        return $crawl ? (int) $crawl->id : 0;
    }
}
