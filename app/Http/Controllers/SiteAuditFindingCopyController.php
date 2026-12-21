<?php

namespace App\Http\Controllers;

use App\Services\SiteAudit\SiteAuditFindingCopyResolver;
use App\Services\SiteAudit\SiteAuditFindingHelp;
use App\SiteAuditFindingCopy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class SiteAuditFindingCopyController extends Controller
{
    private const SEVERITY_ORDER = [
        'critical' => 1,
        'important' => 2,
        'warning' => 3,
        'other' => 4,
        'info' => 5,
    ];

    private const SEVERITY_LABELS = [
        'critical' => 'Грубые',
        'important' => 'Важные замечания',
        'warning' => 'Предупреждения',
        'other' => 'Прочие',
        'info' => 'Инфо',
    ];

    public function index(): View
    {
        abort_unless(SiteAuditFindingCopy::tableReady(), 503, 'Таблица каталога ещё не создана. Выполните миграции.');

        $userId = (int) Auth::id();
        $resolver = app(SiteAuditFindingCopyResolver::class);
        $overrides = $resolver->forUser($userId);
        $catalog = config('site_audit.findings', []);

        $rows = [];
        foreach ($catalog as $code => $meta) {
            if (! is_array($meta)) {
                continue;
            }
            $code = (string) $code;
            $ov = $overrides[$code] ?? null;
            $defaultTitle = (string) ($meta['title'] ?? $code);
            $defaultDesc = trim((string) ($meta['description'] ?? ''));
            $helpMap = SiteAuditFindingHelp::forCode($code, $meta);
            $defaultStaff = trim((string) ($helpMap['what'] ?? ''));
            if ($defaultStaff === '' && $defaultDesc !== '') {
                $defaultStaff = $defaultDesc;
            }

            $sev = (string) ($meta['severity'] ?? 'other');
            $rows[] = [
                'code' => $code,
                'severity' => $sev,
                'severity_label' => self::SEVERITY_LABELS[$sev] ?? $sev,
                'group' => (string) ($meta['group'] ?? ''),
                'default_title' => $defaultTitle,
                'default_help' => $defaultStaff,
                'default_client_help' => $defaultDesc,
                'title' => $ov['title'] ?? null,
                'help' => $ov['help'] ?? null,
                'client_help' => $ov['client_help'] ?? null,
                'has_custom' => $ov !== null && (
                    ! empty($ov['title']) || ! empty($ov['help']) || ! empty($ov['client_help'])
                ),
            ];
        }

        usort($rows, static function (array $a, array $b) {
            $oa = self::SEVERITY_ORDER[$a['severity']] ?? 99;
            $ob = self::SEVERITY_ORDER[$b['severity']] ?? 99;
            if ($oa !== $ob) {
                return $oa <=> $ob;
            }

            return strcasecmp($a['default_title'], $b['default_title']);
        });

        return view('pages.site-audit-finding-copy', [
            'rows' => $rows,
            'severityLabels' => self::SEVERITY_LABELS,
            'customCount' => count(array_filter($rows, static function ($r) {
                return ! empty($r['has_custom']);
            })),
        ]);
    }

    public function update(Request $request, string $code): JsonResponse
    {
        abort_unless(SiteAuditFindingCopy::tableReady(), 503);

        $code = trim($code);
        abort_unless($code !== '' && (bool) config('site_audit.findings.' . $code), 404);

        $validated = $request->validate([
            'title' => 'nullable|string|max:255',
            'help' => 'nullable|string|max:5000',
            'client_help' => 'nullable|string|max:5000',
        ]);

        $userId = (int) Auth::id();
        app(SiteAuditFindingCopyResolver::class)->saveForUser($userId, $code, $validated);

        $row = SiteAuditFindingCopy::query()
            ->where('user_id', $userId)
            ->where('code', $code)
            ->first();

        return response()->json([
            'ok' => true,
            'message' => 'Сохранено',
            'has_custom' => $row ? $row->hasAnyOverride() : false,
            'title' => $row ? $row->title : null,
            'help' => $row ? $row->help : null,
            'client_help' => $row ? $row->client_help : null,
        ]);
    }
}
