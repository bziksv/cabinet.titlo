<?php

namespace App\Services\SiteAudit;

use App\SiteAuditFindingCopy;

/**
 * Персональные title / help / client_help для кодов отчётов Site Audit.
 * Пустое поле override = стандарт из config + SiteAuditFindingHelp.
 */
class SiteAuditFindingCopyResolver
{
    /** @var array<int, array<string, array{title:?string,help:?string,client_help:?string}>> */
    private $cache = [];

    /**
     * @return array<string, array{title:?string,help:?string,client_help:?string}>
     */
    public function forUser(int $userId): array
    {
        if ($userId < 1) {
            return [];
        }
        if (array_key_exists($userId, $this->cache)) {
            return $this->cache[$userId];
        }
        if (! SiteAuditFindingCopy::tableReady()) {
            return $this->cache[$userId] = [];
        }

        $map = [];
        $rows = SiteAuditFindingCopy::query()
            ->where('user_id', $userId)
            ->get(['code', 'title', 'help', 'client_help']);

        foreach ($rows as $row) {
            $code = (string) $row->code;
            if ($code === '') {
                continue;
            }
            $map[$code] = [
                'title' => $this->nullIfEmpty($row->title),
                'help' => $this->nullIfEmpty($row->help),
                'client_help' => $this->nullIfEmpty($row->client_help),
            ];
        }

        return $this->cache[$userId] = $map;
    }

    public function forgetUser(int $userId): void
    {
        unset($this->cache[$userId]);
    }

    /**
     * @param  array<string, array<string, mixed>>  $configFindings
     * @return array<string, array<string, mixed>>
     */
    public function mergeCatalog(array $configFindings, int $userId): array
    {
        if ($userId < 1 || $configFindings === []) {
            return $configFindings;
        }

        $overrides = $this->forUser($userId);
        if ($overrides === []) {
            return $configFindings;
        }

        foreach ($configFindings as $code => $meta) {
            if (! is_array($meta)) {
                continue;
            }
            $ov = $overrides[$code] ?? null;
            if ($ov === null) {
                continue;
            }
            if (! empty($ov['title'])) {
                $meta['title'] = $ov['title'];
                $meta['custom_title'] = true;
            }
            if (! empty($ov['help'])) {
                $meta['custom_help'] = $ov['help'];
            }
            if (! empty($ov['client_help'])) {
                $meta['custom_client_help'] = $ov['client_help'];
            }
            $configFindings[$code] = $meta;
        }

        return $configFindings;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public function resolveMeta(int $userId, string $code, array $meta): array
    {
        if ($meta === []) {
            return $meta;
        }
        $merged = $this->mergeCatalog([$code => $meta], $userId);

        return $merged[$code] ?? $meta;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function resolveTitle(int $userId, string $code, array $meta = []): string
    {
        if ($meta === []) {
            $meta = (array) config('site_audit.findings.' . $code, []);
        }
        $ov = $this->forUser($userId)[$code] ?? null;
        if ($ov && ! empty($ov['title'])) {
            return (string) $ov['title'];
        }

        return (string) ($meta['title'] ?? $code);
    }

    /**
     * Подсказка сотруднику для чеклиста / UI.
     *
     * @param  array<string, mixed>  $meta
     * @param  array<int, string>  $sampleUrls
     */
    public function resolveStaffHelp(int $userId, string $code, array $meta = [], array $sampleUrls = []): string
    {
        $ov = $this->forUser($userId)[$code] ?? null;
        if ($ov && ! empty($ov['help'])) {
            return (string) $ov['help'];
        }

        return $this->defaultStaffHelp($code, $meta, $sampleUrls);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<int, string>  $sampleUrls
     */
    public function defaultStaffHelp(string $code, array $meta = [], array $sampleUrls = []): string
    {
        if ($meta === []) {
            $meta = (array) config('site_audit.findings.' . $code, []);
        }
        $help = SiteAuditFindingHelp::forCode($code, $meta);
        $parts = [];
        if (! empty($help['what'])) {
            $parts[] = 'Что найдено: ' . trim((string) $help['what']);
        }
        if (! empty($help['why'])) {
            $parts[] = 'Почему важно: ' . trim((string) $help['why']);
        }
        if (! empty($help['how'])) {
            $parts[] = 'Как исправить: ' . trim((string) $help['how']);
        }
        if ($sampleUrls !== []) {
            $parts[] = "Примеры URL:\n- " . implode("\n- ", array_slice($sampleUrls, 0, 5));
        }

        return implode("\n\n", $parts);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function resolveClientHelp(int $userId, string $code, array $meta = []): ?string
    {
        if ($meta === []) {
            $meta = (array) config('site_audit.findings.' . $code, []);
        }
        $ov = $this->forUser($userId)[$code] ?? null;
        if ($ov && ! empty($ov['client_help'])) {
            return (string) $ov['client_help'];
        }
        $desc = trim((string) ($meta['description'] ?? ''));

        return $desc !== '' ? $desc : null;
    }

    /**
     * Owner проекта аудита (не зритель).
     */
    public static function ownerUserId($projectOrCrawl): int
    {
        if ($projectOrCrawl === null) {
            return 0;
        }
        if (isset($projectOrCrawl->project) && $projectOrCrawl->project) {
            return (int) ($projectOrCrawl->project->user_id ?: $projectOrCrawl->user_id ?: 0);
        }
        if (isset($projectOrCrawl->user_id)) {
            return (int) $projectOrCrawl->user_id;
        }

        return 0;
    }

    /**
     * Upsert одной строки; пустые поля → null; все null → delete.
     *
     * @param  array{title?:mixed,help?:mixed,client_help?:mixed}  $payload
     */
    public function saveForUser(int $userId, string $code, array $payload): void
    {
        if ($userId < 1 || $code === '' || ! SiteAuditFindingCopy::tableReady()) {
            return;
        }
        if (! config('site_audit.findings.' . $code)) {
            return;
        }

        $title = $this->nullIfEmpty($payload['title'] ?? null);
        $help = $this->nullIfEmpty($payload['help'] ?? null);
        $clientHelp = $this->nullIfEmpty($payload['client_help'] ?? null);

        /** @var SiteAuditFindingCopy|null $row */
        $row = SiteAuditFindingCopy::query()
            ->where('user_id', $userId)
            ->where('code', $code)
            ->first();

        if ($title === null && $help === null && $clientHelp === null) {
            if ($row) {
                $row->delete();
            }
            $this->forgetUser($userId);

            return;
        }

        if (! $row) {
            $row = new SiteAuditFindingCopy([
                'user_id' => $userId,
                'code' => $code,
            ]);
        }
        $row->title = $title;
        $row->help = $help;
        $row->client_help = $clientHelp;
        $row->save();
        $this->forgetUser($userId);
    }

    private function nullIfEmpty($value): ?string
    {
        if ($value === null) {
            return null;
        }
        $s = trim((string) $value);

        return $s === '' ? null : $s;
    }
}
