<?php

namespace App\Support;

use App\DomainInformation;
use Carbon\Carbon;

class DomainInformationDisplay
{
    /**
     * Дней до окончания регистрации из сохранённого блока WHOIS (null — неизвестно).
     */
    public static function daysUntilExpiry(DomainInformation $project): ?int
    {
        $block = self::registrationBlock($project);
        if ($block === '—' || trim($block) === '') {
            return null;
        }

        if (preg_match('/' . preg_quote(__('through'), '/') . '\s+(\d+)\s+' . preg_quote(__('days'), '/') . '/u', $block, $m)) {
            return (int) $m[1];
        }

        if (preg_match('/(\d{4}-\d{2}-\d{2})/', $block, $dateMatch)) {
            try {
                $expiry = Carbon::parse($dateMatch[1])->startOfDay();

                return (int) $expiry->diffInDays(Carbon::now()->startOfDay());
            } catch (\Exception $e) {
                return null;
            }
        }

        return null;
    }

    public static function expiryDate(DomainInformation $project): ?string
    {
        $block = self::registrationBlock($project);
        if ($block === '—' || trim($block) === '') {
            return null;
        }
        if (preg_match('/(?:истекает|expires|expiry)[^\d]{0,24}(\d{4}-\d{2}-\d{2})/iu', $block, $dateMatch)) {
            return $dateMatch[1];
        }
        if (preg_match('/(?:истекает|expires|expiry)[^\d]{0,24}(\d{2})\.(\d{2})\.(\d{4})/iu', $block, $dateMatch)) {
            return $dateMatch[3] . '-' . $dateMatch[2] . '-' . $dateMatch[1];
        }
        if (preg_match_all('/(\d{4}-\d{2}-\d{2})/', $block, $all) && !empty($all[1])) {
            return $all[1][count($all[1]) - 1];
        }
        if (preg_match_all('/(\d{2})\.(\d{2})\.(\d{4})/', $block, $all) && !empty($all[0])) {
            $i = count($all[0]) - 1;

            return $all[3][$i] . '-' . $all[2][$i] . '-' . $all[1][$i];
        }

        return null;
    }

    public static function dnsBlock(DomainInformation $project): string
    {
        if ($project->dns !== null && trim((string) $project->dns) !== '') {
            return (string) $project->dns;
        }

        return self::extractDnsFromLegacy((string) $project->domain_information) ?: '—';
    }

    public static function registrationBlock(DomainInformation $project): string
    {
        $info = trim((string) ($project->domain_information ?? ''));

        if ($info === '') {
            return '—';
        }

        if (self::looksLikeLegacyCombined($info)) {
            $parts = preg_split("/\n\n+/", $info, 2);

            return trim($parts[1] ?? $info);
        }

        return $info;
    }

    protected static function looksLikeLegacyCombined(string $info): bool
    {
        return stripos($info, 'DNS:') === 0;
    }

    protected static function extractDnsFromLegacy(string $info): ?string
    {
        if (!self::looksLikeLegacyCombined($info)) {
            return null;
        }

        $parts = preg_split("/\n\n+/", $info, 2);
        $dnsPart = trim($parts[0] ?? '');

        return $dnsPart !== '' ? $dnsPart : null;
    }
}
