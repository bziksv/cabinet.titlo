<?php

namespace App;

use App\Classes\Xml\SimplifiedXmlFacade;
use App\Jobs\Relevance\RemoveRelevanceProgress;
use App\Support\HybridRelevanceMetrics;
use App\Support\RelevancePhraseNgrams;
use App\Support\TextAnalyzerStopWords;
use App\Support\TfidfMetrics;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class Relevance
{
    public $countWords = 0;

    public $countSymbols = 0;

    public $countNotIgnoredSites = 0;

    public $countSitesForTextAvg = 0;

    public $countWordsForTextAvg = 0;

    public $countSymbolsForTextAvg = 0;

    private const MIN_SYMBOLS_FOR_TEXT_AVG = 500;

    public $mainPageIsRelevance = false;

    public $competitorsTextAndLinks = '';

    public $competitorsLinks = '';

    public $competitorsText = '';

    public $competitorsCloud = [];

    public $recommendations = [];

    public $ignoredWords = [];

    public $tfCompClouds = [];

    public $wordForms = [];

    public $mainPage = [];

    public $domains = [];

    public $pages = [];

    public $avg = [];

    public $competitorsTextAndLinksCloud;

    public $competitorsLinksCloud;

    public $competitorsTextCloud;

    public $countSymbolsInMyPage;

    public $countWordsInMyPage;

    public $avgCoveragePercent;

    public $maxWordLength;

    public $coverageInfo;

    public $phrases;

    public $request;

    public $phrase;

    public $params;

    public $sites;

    public $queue;

    public $userId;

    public $scanHash;

    /** @var array<string, int|float>|null */
    private $storedCompetitorCorpusZones = null;

    /** @var array<string, string|null> */
    private $morphyBaseCache = [];

    /** @var Morphy|null */
    private $morphyInstance = null;

    public function __construct($request, $userId, bool $queue = false)
    {
        $this->queue = $queue;
        $this->request = $request;
        $this->userId = $userId;
        $this->scanHash = $request['hash'] ?? 'no hash';

        $this->maxWordLength = $request['separator'];
        $this->phrase = $request['phrase'] ?? '';
        $this->request['searchPassages'] = isset($this->request['searchPassages'])
            ? filter_var($this->request['searchPassages'], FILTER_VALIDATE_BOOLEAN)
            : false;

        $params = [
            'user_id' => $this->userId,
            'page_hash' => $this->queue ? null : $request['pageHash']
        ];

        $this->params = RelevanceAnalyseResults::firstOrNew($params);

        $this->params['main_page_link'] = isset($request['link']) ? $request['link'] : '';
        $this->params['sites'] = '';
        $this->params['html_main_page'] = '';
    }

    public function getMainPageHtml()
    {
        $html = TextAnalyzer::removeStylesAndScripts(TextAnalyzer::curlInitV2($this->params['main_page_link']));
        if (! is_string($html) || trim($html) === '') {
            $why = TextAnalyzer::$lastFetchError !== '' ? TextAnalyzer::$lastFetchError : 'fetch_empty_html';
            throw new \RuntimeException($why);
        }
        $this->setMainPage($html);
    }

    public function parseSites($xmlResponse = false, $searchPosition = false)
    {
        $mainUrl = parse_url($this->params['main_page_link']);
        $host = isset($mainUrl['host']) ? Str::lower($mainUrl['host']) : '';

        $fetched = TextAnalyzer::curlInitV2Many(array_map(function ($item) {
            return Str::lower($item['item']);
        }, $this->domains));

        foreach ($this->domains as $key => $item) {
            $domain = Str::lower($item['item']);

            $result = TextAnalyzer::removeStylesAndScripts($fetched[$domain]['html'] ?? '');

            $this->sites[$domain]['danger'] = $result == '' || $result == null;
            $this->sites[$domain]['html'] = $result;
            $this->sites[$domain]['defaultHtml'] = $result;
            $this->sites[$domain]['site'] = $domain;
            $this->sites[$domain]['position'] = $item['position'];

            $compUrl = parse_url($domain);

            $this->sites[$domain]['equallyHost'] = isset($compUrl['host']) && $host === $compUrl['host'];

            if ($domain === Str::lower($this->params['main_page_link']) ||
                $domain === Str::lower($this->params['main_page_link']) . '/' ||
                $domain . '/' === Str::lower($this->params['main_page_link'])) {
                $this->mainPageIsRelevance = true;
                $this->sites[$domain]['mainPage'] = true;
                $this->sites[$domain]['inRelevance'] = $item['inRelevance'] ?? true;
                $this->sites[$domain]['ignored'] = false;
            } else {
                $this->sites[$domain]['mainPage'] = false;
                $this->sites[$domain]['ignored'] = $item['ignored'];
            }
        }

        if (!$this->mainPageIsRelevance) {
            if ($xmlResponse) {
                $position = array_search(Str::lower($this->params['main_page_link']), $xmlResponse);
                if ($position === false) {
                    $position = array_search(Str::lower($this->params['main_page_link'] . '/'), $xmlResponse);
                }
            } elseif ($searchPosition) {
                $position = SimplifiedXmlFacade::getPosition($this->request);
            } else {
                $position = count($this->domains) + 1;
            }

            $this->sites[$this->params['main_page_link']] = [
                'inRelevance' => false,
                'danger' => $this->mainPage['html'] === '',
                'ignored' => false,
                'mainPage' => true,
                'defaultHtml' => $this->mainPage['html'],
                'html' => $this->mainPage['html'],
                'site' => $this->params['main_page_link'],
                'position' => $position
            ];
        }
    }

    public function analysis($historyId = false)
    {
        $this->removeNoIndex();
        $this->getHiddenData();
        $this->separateLinksFromText();

        // TLPs: служебные слова оставляем в словосочетаниях, даже если вырезаем их из униграмм.
        $sitesForTlps = null;
        if (($this->request['conjunctionsPrepositionsPronouns'] ?? '') == 'false') {
            $sitesForTlps = self::copySitesTextZones($this->sites);
        }

        $this->removePartsOfSpeech();
        $this->removeListWords();

        if ($sitesForTlps !== null && self::shouldApplyExcludedWordsList($this->request)) {
            $listWords = (string) $this->request['listWords'];
            foreach ($sitesForTlps as $key => $page) {
                if (!is_array($page)) {
                    continue;
                }
                foreach (['html', 'linkText', 'hiddenText'] as $zone) {
                    $sitesForTlps[$key][$zone] = TextAnalyzer::removeWords($listWords, $sitesForTlps[$key][$zone] ?? '');
                }
            }
        }

        $this->getTextFromCompetitors();
        $this->separateAllText();

        if ($sitesForTlps !== null) {
            foreach ($sitesForTlps as $key => $page) {
                if (!is_array($page)) {
                    continue;
                }
                // Для TLPs короткие предлоги/союзы не выкидываем (иначе «для/на/в» пропадают).
                $sitesForTlps[$key]['html'] = $this->separateTextKeepStopWords($page['html'] ?? '');
                $sitesForTlps[$key]['linkText'] = $this->separateTextKeepStopWords($page['linkText'] ?? '');
                $sitesForTlps[$key]['hiddenText'] = $this->separateTextKeepStopWords($page['hiddenText'] ?? '');
            }
        }

        $this->searchWordForms();
        $this->processingOfGeneralInformation();
        RelevanceProgress::editProgress(82, $this->request);
        $this->prepareUnigramTable();
        $this->prepareAnalysedSitesTable();
        RelevanceProgress::editProgress(85, $this->request);
        $this->analyseRecommendations();
        $this->preparePhrasesTable($sitesForTlps);
        RelevanceProgress::editProgress(88, $this->request);
        $this->prepareClouds();
        $this->applyTableTfidfToUnigramTable();
        // Заголовок группы — форма с max TF-IDF (после расчёта метрик), не словарная лемма.
        $this->wordForms = self::relabelWordFormGroupsByHeaviestSurface($this->wordForms);
        $this->applyHybridTfCloudsFromUnigramTable();
        $this->applyHybridTfCompCloudsFromUnigramTable();
        $this->saveHistory($historyId);

        UsersJobs::where('user_id', '=', $this->params['user_id'])->decrement('count_jobs');

        RemoveRelevanceProgress::dispatch($this->scanHash)
            ->onQueue('default')
            ->delay(now()->addSeconds(100));
    }

    /**
     * Копия текстовых зон сайтов (для TLPs со служебными словами).
     *
     * @param array<string, array<string, mixed>> $sites
     * @return array<string, array<string, mixed>>
     */
    private static function copySitesTextZones(array $sites): array
    {
        $copy = [];
        foreach ($sites as $key => $site) {
            if (!is_array($site)) {
                $copy[$key] = $site;
                continue;
            }
            $row = $site;
            foreach (['html', 'linkText', 'hiddenText', 'passages', 'defaultHtml'] as $zone) {
                if (array_key_exists($zone, $site)) {
                    $row[$zone] = $site[$zone];
                }
            }
            $copy[$key] = $row;
        }

        return $copy;
    }

    /**
     * Быстрое обновление только посадочной: конкуренты и TLP берутся из сохранённого результата.
     */
    public function analysisMainPageRefresh($historyId = false): void
    {
        $storedResult = RelevanceHistoryResult::where('project_id', '=', (int) $historyId)->first();
        if ($storedResult === null) {
            $this->analysis($historyId);

            return;
        }

        RelevanceProgress::editProgress(10, $this->request);
        $this->hydrateFromStoredResult($storedResult);

        RelevanceProgress::editProgress(20, $this->request);
        $this->getMainPageHtml();
        $this->syncMainPageIntoSites();
        $this->prepareMainPageTextPipeline();

        RelevanceProgress::editProgress(60, $this->request);
        $this->refreshMainPageCountsInWordForms();
        $this->prepareUnigramTable();

        RelevanceProgress::editProgress(75, $this->request);
        $this->refreshMainPageCountsInPhrases();
        $this->refreshMainPageSiteAnalytics();
        $this->analyseRecommendations();

        RelevanceProgress::editProgress(88, $this->request);
        $this->prepareMainPageClouds();
        $this->applyTableTfidfToUnigramTable();
        $this->wordForms = self::relabelWordFormGroupsByHeaviestSurface($this->wordForms);
        $this->applyHybridTfCloudsFromUnigramTable();
        $this->applyHybridTfCompCloudsFromUnigramTable();
        $this->saveHistory($historyId);

        UsersJobs::where('user_id', '=', $this->params['user_id'])->decrement('count_jobs');

        RemoveRelevanceProgress::dispatch($this->scanHash)
            ->onQueue('default')
            ->delay(now()->addSeconds(100));
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodeCompressedJsonField(?string $value): array
    {
        if (!is_string($value) || $value === '') {
            return [];
        }

        $raw = @gzuncompress(base64_decode($value, true));
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function hydrateFromStoredResult(RelevanceHistoryResult $storedResult): void
    {
        $this->wordForms = self::decodeCompressedJsonField($storedResult->unigram_table);
        $this->wordForms = self::recanonicalizeStoredWordForms($this->wordForms);
        $this->phrases = self::decodeCompressedJsonField($storedResult->phrases);
        $this->recommendations = self::decodeCompressedJsonField($storedResult->recommendations);
        $this->sites = self::decodeCompressedJsonField($storedResult->sites);
        $this->tfCompClouds = self::decodeCompressedJsonField($storedResult->tf_comp_clouds);

        $avg = $storedResult->average_values;
        $this->avg = is_string($avg) ? (json_decode($avg, true) ?: []) : [];

        $mainPageMeta = self::decodeCompressedJsonField($storedResult->main_page);
        $this->countWordsInMyPage = (int) ($mainPageMeta['countWords'] ?? 0);
        $this->countSymbolsInMyPage = (int) ($mainPageMeta['countSymbols'] ?? 0);
        $this->storedCompetitorCorpusZones = [
            'competitorCorpusWords' => max(1, (int) ($mainPageMeta['competitorCorpusWords'] ?? 1)),
            'competitorTextWords' => max(1, (int) ($mainPageMeta['competitorTextWords'] ?? 1)),
            'competitorLinkWords' => max(1, (int) ($mainPageMeta['competitorLinkWords'] ?? 1)),
            'avgCompetitorDocWords' => max(1.0, (float) ($mainPageMeta['avgCompetitorDocWords'] ?? 1)),
            'documentCount' => max(1, self::competitorDocumentCountFromSites($this->sites)),
            'competitorSiteCount' => max(1, self::competitorDocumentCountFromSites($this->sites)),
        ];

        $cloudsComp = self::decodeCompressedJsonField($storedResult->clouds_competitors);
        $this->competitorsCloud = [
            'totalTf' => json_decode($cloudsComp['totalTf'] ?? '[]', true) ?: [],
            'textTf' => json_decode($cloudsComp['textTf'] ?? '[]', true) ?: [],
            'linkTf' => json_decode($cloudsComp['linkTf'] ?? '[]', true) ?: [],
        ];
        $this->competitorsTextAndLinksCloud = json_decode($cloudsComp['textAndLinks'] ?? '[]', true) ?: [];
        $this->competitorsLinksCloud = json_decode($cloudsComp['links'] ?? '[]', true) ?: [];
        $this->competitorsTextCloud = json_decode($cloudsComp['text'] ?? '[]', true) ?: [];

        $this->competitorsLinks = '';
        $this->competitorsText = '';
        foreach ($this->sites as $page) {
            if (!empty($page['ignored']) || !empty($page['mainPage'])) {
                continue;
            }

            $this->competitorsLinks .= ' ' . ($page['linkText'] ?? '') . ' ';
            $this->competitorsText .= ' ' . ($page['hiddenText'] ?? '') . ' ' . ($page['html'] ?? '') . ' ';
        }
        $this->competitorsTextAndLinks = ' ' . $this->competitorsLinks . ' ' . $this->competitorsText . ' ';
    }

    private function syncMainPageIntoSites(): void
    {
        $mainKey = $this->findMainPageSiteKey();
        if ($mainKey === null) {
            return;
        }

        $rawHtml = (string) ($this->params['html_main_page'] ?? '');
        $this->sites[$mainKey]['defaultHtml'] = $rawHtml;
        $this->sites[$mainKey]['html'] = $rawHtml;
        $this->sites[$mainKey]['danger'] = $rawHtml === '';
    }

    private function prepareMainPageTextPipeline(): void
    {
        RelevanceProgress::editProgress(30, $this->request);
        $mainKey = $this->findMainPageSiteKey();
        if ($mainKey === null) {
            return;
        }

        if (self::shouldStripNoindex($this->request['noIndex'] ?? null)) {
            $this->sites[$mainKey]['html'] = TextAnalyzer::removeNoindexText($this->sites[$mainKey]['html']);
        }

        if (isset($this->request['hiddenText']) && $this->request['hiddenText'] == 'true') {
            $this->sites[$mainKey]['hiddenText'] = self::getHiddenText($this->sites[$mainKey]['html']);
        } else {
            $this->sites[$mainKey]['hiddenText'] = '';
        }

        $this->separateMainPageLinksFromText($mainKey);

        if (($this->request['conjunctionsPrepositionsPronouns'] ?? '') == 'false') {
            foreach (['html', 'linkText', 'hiddenText'] as $zone) {
                $this->sites[$mainKey][$zone] = TextAnalyzer::removeConjunctionsPrepositionsPronouns($this->sites[$mainKey][$zone] ?? '');
            }
        }

        if (self::shouldApplyExcludedWordsList($this->request)) {
            $listWords = (string) $this->request['listWords'];
            foreach (['html', 'linkText', 'hiddenText'] as $zone) {
                $this->sites[$mainKey][$zone] = TextAnalyzer::removeWords($listWords, $this->sites[$mainKey][$zone] ?? '');
            }
        }

        $this->mainPage['html'] = $this->separateText($this->sites[$mainKey]['html'] ?? '');
        $this->mainPage['linkText'] = $this->separateText($this->sites[$mainKey]['linkText'] ?? '');
        $this->mainPage['hiddenText'] = $this->separateText($this->sites[$mainKey]['hiddenText'] ?? '');
        $this->mainPage['passages'] = $this->separateText($this->sites[$mainKey]['passages'] ?? '');

        $this->sites[$mainKey]['html'] = $this->mainPage['html'];
        $this->sites[$mainKey]['linkText'] = $this->mainPage['linkText'];
        $this->sites[$mainKey]['hiddenText'] = $this->mainPage['hiddenText'];
        $this->sites[$mainKey]['passages'] = $this->mainPage['passages'];
    }

    private function separateMainPageLinksFromText(string $mainKey): void
    {
        $html = $this->sites[$mainKey]['html'] ?? '';
        $this->sites[$mainKey]['linkText'] = TextAnalyzer::getLinkText($html);
        $this->sites[$mainKey]['html'] = TextAnalyzer::deleteEverythingExceptCharacters(
            TextAnalyzer::clearHTMLFromLinks($html)
        );

        if ($this->request['searchPassages']) {
            $this->sites[$mainKey]['passages'] = self::searchPassages($this->sites[$mainKey]['defaultHtml'] ?? '');

            $passagesArray = explode(' ', $this->sites[$mainKey]['passages']);
            $processedHtml = ' ' . $this->sites[$mainKey]['html'] . ' ';
            foreach ($passagesArray as $item) {
                $search = " $item ";
                $pos = strpos($processedHtml, $search);
                if ($pos !== false) {
                    $processedHtml = substr_replace($processedHtml, ' ', $pos, strlen($search));
                }
            }

            $this->sites[$mainKey]['html'] = trim($processedHtml);
        } else {
            $this->sites[$mainKey]['passages'] = '';
        }
    }

    private function refreshMainPageCountsInWordForms(): void
    {
        $myText = self::wordFrequencyMap(trim(($this->mainPage['html'] ?? '') . ' ' . ($this->mainPage['hiddenText'] ?? '')));
        $myLink = self::wordFrequencyMap(strip_tags($this->mainPage['linkText'] ?? ''));
        $myPassages = self::wordFrequencyMap(strip_tags($this->mainPage['passages'] ?? ''));

        $m = new Morphy();
        $candidates = [];
        foreach ($this->wordForms as $root => $wordForm) {
            if (!is_array($wordForm)) {
                continue;
            }
            foreach ($wordForm as $word => $form) {
                if ($word === 'total' || !is_string($word)) {
                    continue;
                }
                if (isset($candidates[$word])) {
                    continue;
                }
                $forms = $m->baseForms($word);
                $candidates[$word] = $forms !== [] ? $forms : [mb_strtolower($word, 'UTF-8')];
            }
            $rootKey = (string) $root;
            if ($rootKey !== '' && !isset($candidates[$rootKey])) {
                $forms = $m->baseForms($rootKey);
                $candidates[$rootKey] = $forms !== [] ? $forms : [mb_strtolower($rootKey, 'UTF-8')];
            }
        }
        foreach (array_keys($myText + $myLink + $myPassages) as $token) {
            $token = (string) $token;
            if ($token === '' || isset($candidates[$token])) {
                continue;
            }
            $forms = $m->baseForms($token);
            $candidates[$token] = $forms !== [] ? $forms : [mb_strtolower($token, 'UTF-8')];
        }
        $resolved = $candidates !== [] ? $m->resolveRootsFromCandidates($candidates) : [];

        foreach ($this->wordForms as $root => &$wordForm) {
            unset($wordForm['total']);

            $groupLemmas = [];
            foreach ($wordForm as $word => $form) {
                if ($word === 'total' || !is_string($word)) {
                    continue;
                }
                $groupLemmas[$resolved[$word] ?? mb_strtolower($word, 'UTF-8')] = true;
            }
            $groupLemmas[$resolved[(string) $root] ?? mb_strtolower((string) $root, 'UTF-8')] = true;

            foreach ($resolved as $token => $lemma) {
                if (!isset($groupLemmas[$lemma])) {
                    continue;
                }
                if (isset($wordForm[$token]) && is_array($wordForm[$token])) {
                    continue;
                }
                if (isset($myText[$token]) || isset($myLink[$token]) || isset($myPassages[$token])) {
                    $wordForm[$token] = [
                        'tf' => 0,
                        'idf' => 0,
                        'score' => 0,
                        'countTopText' => 0,
                        'countTopLink' => 0,
                        'numberOccurrences' => 0,
                        'reSpam' => 0,
                        'avgInTotalCompetitors' => 0,
                        'avgInLink' => 0,
                        'avgInText' => 0,
                        'avgInPassages' => 0,
                        'repeatInLinkMainPage' => 0,
                        'repeatInTextMainPage' => 0,
                        'repeatInPassagesMainPage' => 0,
                        'totalRepeatMainPage' => 0,
                        'occurrences' => [],
                    ];
                }
            }

            foreach ($wordForm as $word => &$form) {
                if (!is_string($word) || !is_array($form)) {
                    continue;
                }

                $repeatInTextMainPage = (int) ($myText[$word] ?? 0);
                $repeatLinkInMainPage = (int) ($myLink[$word] ?? 0);
                $repeatInPassagesMainPage = (int) ($myPassages[$word] ?? 0);

                $form['repeatInTextMainPage'] = $repeatInTextMainPage;
                $form['repeatInLinkMainPage'] = $repeatLinkInMainPage;
                $form['repeatInPassagesMainPage'] = $repeatInPassagesMainPage;
                $form['totalRepeatMainPage'] = $repeatInTextMainPage + $repeatLinkInMainPage;
            }
            unset($form);
        }
        unset($wordForm);
    }

    private function refreshMainPageCountsInPhrases(): void
    {
        if (!is_array($this->phrases) || $this->phrases === []) {
            return;
        }

        RelevancePhraseNgrams::configureLemmaContext($this->wordForms);

        try {
            $mainText = self::concatenation([$this->mainPage['html'] ?? '', $this->mainPage['hiddenText'] ?? '']);
            $corpusZones = $this->hybridCorpusZoneStats();

            foreach ($this->phrases as $phrase => &$row) {
                if (!is_string($phrase) || !is_array($row)) {
                    continue;
                }

                $repeatInTextMainPage = RelevancePhraseNgrams::countLemmaPhraseOccurrences($phrase, $mainText);
                $repeatLinkInMainPage = RelevancePhraseNgrams::countLemmaPhraseOccurrences(
                    $phrase,
                    $this->mainPage['linkText'] ?? ''
                );

                $row['repeatInTextMainPage'] = $repeatInTextMainPage;
                $row['repeatInLinkMainPage'] = $repeatLinkInMainPage;
                $row['totalRepeatMainPage'] = $repeatInTextMainPage + $repeatLinkInMainPage;

                HybridRelevanceMetrics::applyTableTfidfToWordStats($row, $corpusZones);
                HybridRelevanceMetrics::applyTableBm25ToWordStats($row, $corpusZones);
            }
            unset($row);
        } finally {
            RelevancePhraseNgrams::resetLemmaContext();
        }
    }

    private function refreshMainPageSiteAnalytics(): void
    {
        $mainKey = $this->findMainPageSiteKey();
        if ($mainKey === null) {
            return;
        }

        $page = $this->sites[$mainKey];
        $allText = self::concatenation([$page['html'] ?? '', $page['linkText'] ?? '', $page['hiddenText'] ?? '']);
        $coverageObject = ($page['html'] ?? '') . ' ' . ($page['linkText'] ?? '') . ' ' . ($page['hiddenText'] ?? '');

        $totalTf = 0.0;
        foreach ($this->wordForms as $wordForm) {
            $totalTf += (float) ($wordForm['total']['tf'] ?? 0);
        }

        $coverage = $this->calculateCoverage($coverageObject);
        $this->sites[$mainKey]['coverage'] = round($coverage['text'] / 10, 2);
        $this->sites[$mainKey]['coverageTf'] = $totalTf > 0
            ? round($coverage['tf'] / ($totalTf / 100), 2)
            : 0.0;
        $this->sites[$mainKey]['density'] = $this->calculateDensityPoints($allText);

        $text = trim(implode(' ', array_filter([
            $page['html'] ?? '',
            $page['hiddenText'] ?? '',
            strip_tags($page['linkText'] ?? ''),
        ])));
        $this->sites[$mainKey]['countSymbols'] = Str::length($text);
        $this->sites[$mainKey]['countWords'] = count(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY));
        $this->countSymbolsInMyPage = $this->sites[$mainKey]['countSymbols'];
        $this->countWordsInMyPage = $this->sites[$mainKey]['countWords'];

        $this->calculateWidthPoints();
        $this->calculateTotalPoints();
        $this->calculateAvg();
    }

    private function prepareMainPageClouds(): void
    {
        $documentFrequencyMap = $this->buildDocumentFrequencyMap();
        $mainPage = self::concatenation([
            $this->mainPage['html'],
            $this->mainPage['hiddenText'],
            $this->mainPage['linkText'],
        ]);
        $textMainPage = self::concatenation([
            $this->mainPage['html'],
            $this->mainPage['hiddenText'],
        ]);

        $this->mainPage['totalTf'] = $this->prepareTfCloud($mainPage, $documentFrequencyMap);
        $this->mainPage['textTf'] = $this->prepareTfCloud($textMainPage, $documentFrequencyMap);
        $this->mainPage['linkTf'] = $this->prepareTfCloud($this->mainPage['linkText'], $documentFrequencyMap);
        $this->mainPage['textWithLinks'] = TextAnalyzer::prepareCloud($mainPage);
        $this->mainPage['text'] = TextAnalyzer::prepareCloud($textMainPage);
        $this->mainPage['links'] = TextAnalyzer::prepareCloud($this->mainPage['linkText']);

        $mainKey = $this->findMainPageSiteKey();
        if ($mainKey !== null) {
            $this->tfCompClouds[$mainKey] = $this->prepareTfCloud(
                $this->separateText(($this->sites[$mainKey]['html'] ?? '') . ' ' . ($this->sites[$mainKey]['linkText'] ?? '')),
                $documentFrequencyMap
            );
        }

        $this->applyExcludedWordsToPreparedClouds();
    }

    private function findMainPageSiteKey(): ?string
    {
        foreach ($this->sites as $key => $site) {
            if (!empty($site['mainPage'])) {
                return (string) $key;
            }
        }

        return null;
    }

    /**
     * Вырезать текст noindex только когда «Отслеживать текст в теге noindex» выключено.
     * true == 'false' в PHP истинно, поэтому булев true из API раньше тоже вырезал текст.
     *
     * @param mixed $flag
     */
    public static function shouldStripNoindex($flag): bool
    {
        if ($flag === null || $flag === '') {
            return false;
        }
        if (is_bool($flag)) {
            return $flag === false;
        }
        if (is_int($flag) || is_float($flag)) {
            return (int) $flag === 0;
        }

        $value = strtolower(trim((string) $flag));

        return in_array($value, ['0', 'false', 'no', 'off'], true);
    }

    /**
     * Удалить текст, который помечен <noindex>
     * @return void
     */
    public function removeNoIndex()
    {
        RelevanceProgress::editProgress(20, $this->request);

        if (self::shouldStripNoindex($this->request['noIndex'] ?? null)) {
            $this->mainPage['html'] = TextAnalyzer::removeNoindexText($this->mainPage['html']);
            foreach ($this->sites as $key => $page) {
                $this->sites[$key]['html'] = TextAnalyzer::removeNoindexText($page['html']);
            }
        }
    }

    public function separateAllText()
    {
        $this->competitorsLinks = $this->separateText($this->competitorsLinks);
        $this->competitorsText = $this->separateText($this->competitorsText);
        $this->mainPage['html'] = $this->separateText($this->mainPage['html']);
        $this->mainPage['linkText'] = $this->separateText($this->mainPage['linkText']);
        $this->mainPage['hiddenText'] = $this->separateText($this->mainPage['hiddenText']);
        $this->competitorsTextAndLinks = ' ' . $this->competitorsLinks . ' ' . $this->competitorsText . ' ';
    }

    public function separateLinksFromText()
    {
        foreach ($this->sites as $key => $page)
        {
            $this->sites[$key]['linkText'] = TextAnalyzer::getLinkText($this->sites[$key]['html']);
            $this->sites[$key]['html'] = TextAnalyzer::deleteEverythingExceptCharacters(TextAnalyzer::clearHTMLFromLinks($this->sites[$key]['html']));

            if ($this->request['searchPassages']) {

                $this->sites[$key]['passages'] = Relevance::searchPassages($this->sites[$key]['defaultHtml']);

                $passagesArray = explode(' ', $this->sites[$key]['passages']);
                $html = ' ' . $this->sites[$key]['html'] . ' ';
                foreach ($passagesArray as $item) {
                    $search = " $item ";
                    $pos = strpos($html, $search);
                    if ($pos !== false) {
                        $html = substr_replace($html, " ", $pos, strlen($search));
                    }
                }

                $this->sites[$key]['html'] = trim($html);

            } else {
                $this->sites[$key]['passages'] = '';
            }

            if ($this->sites[$key]['mainPage']) {
                $this->mainPage['linkText'] = $this->sites[$key]['linkText'];
                $this->mainPage['html'] = $this->sites[$key]['html'];
                $this->mainPage['passages'] = $this->sites[$key]['passages'];
            }
        }
    }

    public static function searchPassages($html): string
    {
        $passages = '';
        preg_match_all('/<li\b[^>]*>(.*?)<\/li>/isu', $html, $li, PREG_SET_ORDER);

        foreach ($li as $item) {
            $ul = str_replace('>', '> ', $item[1]);
            $ul = TextAnalyzer::clearHTMLFromLinks($ul);

            $text = trim(strip_tags($ul));
            $text = preg_replace('| +|', ' ', $text);
            $text = trim(TextAnalyzer::deleteEverythingExceptCharacters($text));
            if (mb_strlen($text) < 200 && $text != "") {
                $passages .= ' ' . $text;
            }
        }

        return trim($passages);
    }

    public function getHiddenData()
    {
        if (isset($this->request['hiddenText']) && $this->request['hiddenText'] == 'true') {
            $this->mainPage['hiddenText'] = Relevance::getHiddenText($this->mainPage['html']);
            foreach ($this->sites as $key => $page) {
                $this->sites[$key]['hiddenText'] = Relevance::getHiddenText($this->sites[$key]['html']);
            }
        } else {
            $this->mainPage['hiddenText'] = '';
            foreach ($this->sites as $key => $page) {
                $this->sites[$key]['hiddenText'] = '';
            }
        }
    }

    public function getTextFromCompetitors()
    {
        RelevanceProgress::editProgress(40, $this->request);
        foreach ($this->sites as $key => $page) {
            if (!$this->sites[$key]['ignored']) {
                $this->competitorsLinks .= ' ' . $this->sites[$key]['linkText'] . ' ';
                $this->competitorsText .= ' ' . $this->sites[$key]['hiddenText'] . ' ' . $this->sites[$key]['html'] . ' ';
            }

            $this->sites[$key]['coverage'] = 0;
            $this->sites[$key]['coverageTf'] = 0;
        }
    }

    public function calculateCoveragePoints()
    {
        $totalTf = 0;
        foreach ($this->wordForms as $wordForm) {
            $totalTf += $wordForm['total']['tf'];
        }

        foreach ($this->sites as $pageKey => $page) {
            $object = $page['html'] . ' ' . $page['linkText'] . ' ' . $page['hiddenText'];
            $coverage = $this->calculateCoverage($object);

            $this->sites[$pageKey]['coverage'] = round($coverage['text'] / 10, 2);
            $this->sites[$pageKey]['coverageTf'] = round($coverage['tf'] / ($totalTf / 100), 2);
        }
    }

    public function calculateCoverage($object): array
    {
        $text = 0;
        $tf = 0;
        foreach ($this->wordForms as $wordForm) {
            foreach ($wordForm as $word => $form) {
                if ($word != 'total') {
                    if (strpos($object, " $word ") !== false) {
                        $text++;
                        break;
                    }
                }
            }
        }

        foreach ($this->wordForms as $wordForm) {
            foreach ($wordForm as $word => $form) {
                if ($word != 'total') {
                    if (strpos($object, " $word ") !== false) {
                        $tf += $form['tf'];
                    }
                }
            }
        }

        return [
            'text' => $text,
            'tf' => $tf,
        ];
    }

    public function calculateWidthPoints()
    {
        $this->avgCoveragePercent = $iterator = 0;
        foreach ($this->sites as $site) {
            if (!$site['ignored']) {
                if ($iterator == 10) {
                    break;
                }
                $this->avgCoveragePercent += $site['coverage'];
                $iterator++;
            }
        }

        $this->avgCoveragePercent /= 10;
        foreach ($this->sites as $key => $site) {
            $points = $this->sites[$key]['coverage'] / ($this->avgCoveragePercent / 100);
            $points = min($points, 100);
            $this->sites[$key]['width'] = round($points, 2);
        }
    }

    public function calculateTotalPoints()
    {
        foreach ($this->sites as $key => $site) {
            $points = $site['coverage'] + $site['coverageTf'] + $site['density']['densityMainPercent'];
            $this->sites[$key]['mainPoints'] = min(round(($points / 3) * 2, 2), 100);
        }
    }

    public function calculateTextInfo()
    {
        foreach ($this->sites as $key => $site) {
            $text = trim(implode(' ', array_filter([
                $site['html'] ?? '',
                $site['hiddenText'] ?? '',
                strip_tags($site['linkText'] ?? ''),
            ])));
            $countSymbols = Str::length($text);
            $countWords = count(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY));

            $this->sites[$key]['countWords'] = max($countWords, 0);
            $this->sites[$key]['countSymbols'] = max($countSymbols, 0);

            if ($this->sites[$key]['mainPage']) {
                $this->countSymbolsInMyPage = $countSymbols;
                $this->countWordsInMyPage = $countWords;
            } elseif (!$site['ignored']) {
                $this->countNotIgnoredSites++;
                $this->countSymbols += $countSymbols;
                $this->countWords += $countWords;

                if ($countSymbols >= self::MIN_SYMBOLS_FOR_TEXT_AVG) {
                    $this->countSitesForTextAvg++;
                    $this->countWordsForTextAvg += $countWords;
                    $this->countSymbolsForTextAvg += $countSymbols;
                } else {
                    $this->sites[$key]['excludedFromTextAvg'] = true;
                }
            }
        }
    }

    public function analyseRecommendations()
    {
        // Иначе при refresh посадочной остаются рекомендации из снимка hydrate.
        $this->recommendations = [];

        foreach ($this->wordForms as $wordForm) {
            if (empty($wordForm['total']) || !is_array($wordForm['total'])) {
                continue;
            }

            foreach ($wordForm as $word => $form) {
                if ($word === 'total') {
                    continue;
                }

                if ($wordForm['total']['avgInTotalCompetitors'] >= 10) {
                    $recommendationMin = ceil($wordForm['total']['avgInTotalCompetitors'] * 0.9);
                    $recommendationMax = ceil($wordForm['total']['avgInTotalCompetitors'] * 1.1);
                } else if ($wordForm['total']['avgInTotalCompetitors'] >= 2) {
                    $recommendationMin = $wordForm['total']['avgInTotalCompetitors'] - 1;
                    $recommendationMax = $wordForm['total']['avgInTotalCompetitors'] + 1;
                } else {
                    $recommendationMin = 1;
                    $recommendationMax = 2;
                }

                if ($wordForm['total']['totalRepeatMainPage'] < $recommendationMin) {
                    $this->recommendations[$word] = [
                        'onPage' => $wordForm['total']['totalRepeatMainPage'],
                        'tf' => round($wordForm['total']['tf'], 5),
                        'avg' => $wordForm['total']['avgInTotalCompetitors'],
                        'diapason' => $recommendationMin . ' - ' . $recommendationMax,
                        'spam' => 0,
                        'add' => ($recommendationMin - $wordForm['total']['totalRepeatMainPage']) . ' - ' . ($recommendationMax - $wordForm['total']['totalRepeatMainPage']),
                        'remove' => 0,
                    ];
                    break;
                } else if ($wordForm['total']['totalRepeatMainPage'] > $recommendationMax) {
                    $this->recommendations[$word] = [
                        'onPage' => $wordForm['total']['totalRepeatMainPage'],
                        'tf' => round($wordForm['total']['tf'], 5),
                        'avg' => $wordForm['total']['avgInTotalCompetitors'],
                        'diapason' => $recommendationMin . ' - ' . $recommendationMax,
                        'spam' => round(($wordForm['total']['totalRepeatMainPage'] - $recommendationMax) / ($recommendationMax / 100)) . '%',
                        'add' => 0,
                        'remove' => ($wordForm['total']['totalRepeatMainPage'] - $recommendationMax) . ' - ' . ($wordForm['total']['totalRepeatMainPage'] - $recommendationMin),
                    ];
                    break;
                }
            }
        }
    }

    public function prepareAnalysedSitesTable()
    {
        $this->calculateDensity();
        $this->calculateCoveragePoints();
        $this->calculateWidthPoints();
        $this->calculateTotalPoints();
        $this->calculateTextInfo();
        $this->calculateAvg();
    }

    public static function getHiddenText($html)
    {
        $hiddenText = '';
        $regex = ["<.*?title=\"(.*?)\".*>", "<.*?alt=\"(.*?)\".*>", "<.*?data-text=\"(.*?)\".*>"];
        foreach ($regex as $reg) {
            preg_match_all($reg, $html, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                if ($match[1] != "") {
                    $hiddenText .= $match[1] . ' ';
                }
            }
        }

        return TextAnalyzer::deleteEverythingExceptCharacters($hiddenText);
    }

    public function removePartsOfSpeech()
    {
        if ($this->request['conjunctionsPrepositionsPronouns'] == 'false') {
            $this->mainPage['html'] = TextAnalyzer::removeConjunctionsPrepositionsPronouns($this->mainPage['html']);
            $this->mainPage['linkText'] = TextAnalyzer::removeConjunctionsPrepositionsPronouns($this->mainPage['linkText']);
            $this->mainPage['hiddenText'] = TextAnalyzer::removeConjunctionsPrepositionsPronouns($this->mainPage['hiddenText']);
            foreach ($this->sites as $key => $page) {
                $this->sites[$key]['html'] = TextAnalyzer::removeConjunctionsPrepositionsPronouns($this->sites[$key]['html']);
                $this->sites[$key]['linkText'] = TextAnalyzer::removeConjunctionsPrepositionsPronouns($this->sites[$key]['linkText']);
                $this->sites[$key]['hiddenText'] = TextAnalyzer::removeConjunctionsPrepositionsPronouns($this->sites[$key]['hiddenText']);
            }
        }
    }

    public function removeListWords()
    {
        if (!self::shouldApplyExcludedWordsList($this->request)) {
            return;
        }

        $listWords = (string) $this->request['listWords'];
        $this->ignoredWords = TextAnalyzer::parseExcludeWordList($listWords);

        foreach ($this->sites as $key => $page) {
            $this->sites[$key]['html'] = TextAnalyzer::removeWords($listWords, $this->sites[$key]['html']);
            $this->sites[$key]['linkText'] = TextAnalyzer::removeWords($listWords, $this->sites[$key]['linkText']);
            $this->sites[$key]['hiddenText'] = TextAnalyzer::removeWords($listWords, $this->sites[$key]['hiddenText']);

            if ($this->sites[$key]['mainPage']) {
                $this->mainPage['html'] = $this->sites[$key]['html'];
                $this->mainPage['linkText'] = $this->sites[$key]['linkText'];
                $this->mainPage['hiddenText'] = $this->sites[$key]['hiddenText'];
            }
        }
    }

    public static function shouldApplyExcludedWordsList($request): bool
    {
        if (!is_array($request)) {
            return false;
        }

        return filter_var($request['switchMyListWords'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && trim((string) ($request['listWords'] ?? '')) !== '';
    }

    public static function excludedWordsLookup($request): array
    {
        if (!self::shouldApplyExcludedWordsList($request)) {
            return [];
        }

        return array_flip(TextAnalyzer::parseExcludeWordList((string) $request['listWords']));
    }

    public static function isExcludedLemma(string $word, array $excludeLookup): bool
    {
        if (!$excludeLookup) {
            return false;
        }

        $lemma = mb_strtolower(trim($word), 'UTF-8');

        return $lemma !== '' && isset($excludeLookup[$lemma]);
    }

    public static function filterCloudPayload($cloud, array $excludeLookup)
    {
        if (!is_array($cloud) || !$excludeLookup) {
            return $cloud;
        }

        $filtered = [];
        foreach ($cloud as $item) {
            if (!is_array($item) || !isset($item['text'])) {
                continue;
            }
            if (self::isExcludedLemma((string) $item['text'], $excludeLookup)) {
                continue;
            }
            $filtered[] = $item;
        }
        $filtered['count'] = count($filtered);

        return $filtered;
    }

    public static function filterStoredDetailsExcludedWords(array &$data, array $request): void
    {
        $excludeLookup = self::excludedWordsLookup($request);
        if (!$excludeLookup) {
            return;
        }

        foreach (['clouds_competitors', 'clouds_main_page'] as $section) {
            if (empty($data[$section]) || !is_array($data[$section])) {
                continue;
            }
            foreach ($data[$section] as $key => $cloud) {
                $data[$section][$key] = self::filterCloudPayload($cloud, $excludeLookup);
            }
        }

        if (!empty($data['tf_comp_clouds']) && is_array($data['tf_comp_clouds'])) {
            foreach ($data['tf_comp_clouds'] as $site => $cloud) {
                $data['tf_comp_clouds'][$site] = self::filterCloudPayload($cloud, $excludeLookup);
            }
        }

        if (!empty($data['unigram_table']) && is_array($data['unigram_table'])) {
            foreach ($data['unigram_table'] as $root => $wordForm) {
                if (!is_array($wordForm)) {
                    unset($data['unigram_table'][$root]);
                    continue;
                }

                if (self::isExcludedLemma((string) $root, $excludeLookup)) {
                    unset($data['unigram_table'][$root]);
                    continue;
                }

                foreach ($wordForm as $word => $item) {
                    if ($word === 'total') {
                        continue;
                    }
                    if (self::isExcludedLemma((string) $word, $excludeLookup)) {
                        unset($data['unigram_table'][$root][$word]);
                    }
                }

                if (!array_diff(array_keys($data['unigram_table'][$root]), ['total'])) {
                    unset($data['unigram_table'][$root]);
                }
            }
        }

        if (!empty($data['phrases']) && is_array($data['phrases'])) {
            $data['phrases'] = TextAnalyzer::filterExcludedFromPhrases(
                $data['phrases'],
                (string) ($request['listWords'] ?? '')
            );
        }
    }

    private function applyExcludedWordsToPreparedClouds(): void
    {
        $excludeLookup = self::excludedWordsLookup($this->request);
        if (!$excludeLookup) {
            return;
        }

        foreach (['totalTf', 'textTf', 'linkTf', 'text', 'links', 'textWithLinks'] as $key) {
            if (isset($this->mainPage[$key])) {
                $this->mainPage[$key] = self::filterCloudPayload($this->mainPage[$key], $excludeLookup);
            }
        }

        foreach (['totalTf', 'textTf', 'linkTf', 'text', 'links', 'textAndLinks'] as $key) {
            if (isset($this->competitorsCloud[$key])) {
                $this->competitorsCloud[$key] = self::filterCloudPayload($this->competitorsCloud[$key], $excludeLookup);
            }
        }

        foreach ($this->tfCompClouds as $site => $cloud) {
            $this->tfCompClouds[$site] = self::filterCloudPayload($cloud, $excludeLookup);
        }
    }

    public static function mbStrReplace($search, $replace, $string): string
    {
        $charset = mb_detect_encoding($string);

        $unicodeString = iconv($charset, "UTF-8", $string);

        return preg_replace('| +|', ' ', str_replace($search, $replace, $unicodeString));
    }

    /**
     * Ключ группы = словоформа с наибольшим весом (как в Redbox), не словарная лемма.
     * Группировка по лемме сохраняется; меняется только отображаемый ключ.
     *
     * @param array<string, array<string, mixed>> $wordForms
     * @return array<string, array<string, mixed>>
     */
    public static function relabelWordFormGroupsByHeaviestSurface(array $wordForms): array
    {
        $out = [];

        foreach ($wordForms as $root => $wordForm) {
            if (!is_array($wordForm)) {
                continue;
            }

            $bestWord = null;
            $bestScore = -INF;

            foreach ($wordForm as $word => $data) {
                if ($word === 'total' || !is_string($word) || !is_array($data)) {
                    continue;
                }

                $score = (float) ($data['tfidfTop'] ?? $data['tf'] ?? $data['score'] ?? 0);
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestWord = $word;
                } elseif ($score === $bestScore && $bestWord !== null && strcmp($word, $bestWord) < 0) {
                    $bestWord = $word;
                }
            }

            $label = $bestWord !== null ? $bestWord : (string) $root;

            if (!isset($out[$label])) {
                $out[$label] = $wordForm;
                continue;
            }

            foreach ($wordForm as $word => $data) {
                if ($word === 'total') {
                    if (!isset($out[$label]['total']) || !is_array($out[$label]['total'])) {
                        $out[$label]['total'] = $data;
                        continue;
                    }
                    if (!is_array($data)) {
                        continue;
                    }
                    $existingTf = (float) ($out[$label]['total']['tf'] ?? 0);
                    $newTf = (float) ($data['tf'] ?? 0);
                    if ($newTf > $existingTf) {
                        $out[$label]['total'] = $data;
                    }
                    continue;
                }

                if (!isset($out[$label][$word])) {
                    $out[$label][$word] = $data;
                }
            }
        }

        return $out;
    }

    /**
     * Сливает группы словоформ по выбранной лемме (на случай расхождения bucket-ключей).
     *
     * @param array<string, array<string, int>> $wordWorms
     * @param array<string, string> $resolvedRoots
     * @return array<string, array<string, int>>
     */
    private static function canonicalizeWordFormGroups(array $wordWorms, array $resolvedRoots): array
    {
        $merged = [];

        foreach ($wordWorms as $root => $wordWorm) {
            if (!is_array($wordWorm)) {
                continue;
            }

            foreach ($wordWorm as $surface => $count) {
                if (!is_string($surface) || $surface === 'total') {
                    continue;
                }

                $canonical = $resolvedRoots[$surface] ?? (string) $root;
                $merged[$canonical][$surface] = ($merged[$canonical][$surface] ?? 0) + (int) $count;
            }
        }

        return $merged;
    }

    /**
     * Перегруппировка сохранённого unigram_table (актуальные правила лемматизации).
     *
     * @param array<string, array<string, mixed>> $wordForms
     * @return array<string, array<string, mixed>>
     */
    private static function recanonicalizeStoredWordForms(array $wordForms): array
    {
        if ($wordForms === []) {
            return [];
        }

        $m = new Morphy();
        $candidates = [];

        foreach ($wordForms as $wordForm) {
            if (!is_array($wordForm)) {
                continue;
            }

            foreach ($wordForm as $surface => $data) {
                if ($surface === 'total' || !is_string($surface)) {
                    continue;
                }

                $forms = $m->baseForms($surface);
                $candidates[$surface] = $forms !== [] ? $forms : [mb_strtolower($surface, 'UTF-8')];
            }
        }

        $resolvedRoots = $m->resolveRootsFromCandidates($candidates);
        $merged = [];

        foreach ($wordForms as $root => $wordForm) {
            if (!is_array($wordForm)) {
                continue;
            }

            foreach ($wordForm as $surface => $data) {
                if ($surface === 'total' || !is_array($data)) {
                    continue;
                }

                $canonical = $resolvedRoots[$surface] ?? mb_strtolower((string) $root, 'UTF-8');
                $merged[$canonical][$surface] = $data;
            }
        }

        return $merged;
    }

    public function searchWordForms()
    {
        $m = new Morphy();
        $wordWorms = [];

        $array = explode(' ', $this->competitorsTextAndLinks);
        $array = array_count_values($array);
        arsort($array);
        $excludeLookup = self::excludedWordsLookup($this->request);

        $candidates = [];
        foreach (array_keys($array) as $key) {
            if (self::isExcludedLemma((string) $key, $excludeLookup)) {
                continue;
            }

            $forms = $m->baseForms($key);
            $candidates[$key] = $forms !== [] ? $forms : [mb_strtolower((string) $key, 'UTF-8')];
        }

        $resolvedRoots = $m->resolveRootsFromCandidates($candidates);

        foreach ($array as $key => $item) {
            if (self::isExcludedLemma((string) $key, $excludeLookup)) {
                continue;
            }
            if (!in_array($key, $this->ignoredWords)) {
                $this->ignoredWords[] = $key;

                $root = $resolvedRoots[$key] ?? mb_strtolower((string) $key, 'UTF-8');

                $wordWorms[$root][$key] = $item;

                if (count($wordWorms) >= 3500) {
                    break;
                }
            }
        }

        $this->wordForms = self::canonicalizeWordFormGroups($wordWorms, $resolvedRoots);

        uasort($this->wordForms, function ($l, $r) {
            $first = array_sum($r);
            $second = array_sum($l);

            if ($first == $second) return 0;
            return ($first < $second) ? -1 : 1;
        });

        $this->wordForms = array_slice($this->wordForms, 0, 1000);
    }

    public function processingOfGeneralInformation()
    {
        RelevanceProgress::editProgress(80, $this->request);
        $countSites = 0;
        $topLimit = max(1, (int) ($this->request['count'] ?? 20));
        $siteWordMaps = [];

        foreach ($this->sites as $key => $site) {
            if (!$site['ignored']) {
                $countSites++;
            }

            $siteWordMaps[$key] = [
                'html' => self::wordFrequencyMap($site['html'] ?? ''),
                'hiddenText' => self::wordFrequencyMap($site['hiddenText'] ?? ''),
                'linkText' => self::wordFrequencyMap($site['linkText'] ?? ''),
                'passages' => self::wordFrequencyMap($site['passages'] ?? ''),
            ];
        }

        $countSites = max(1, $countSites);
        $documentCount = $this->competitorDocumentCount();

        $myText = $this->mainPage['html'] . ' ' . $this->mainPage['hiddenText'];
        $myText = explode(" ", $myText);
        $myText = array_count_values($myText);

        $myLink = strip_tags($this->mainPage['linkText']);
        $myLink = explode(" ", $myLink);
        $myLink = array_count_values($myLink);

        $myPassages = strip_tags($this->mainPage['passages']);
        $myPassages = explode(" ", $myPassages);
        $myPassages = array_count_values($myPassages);

        $wordCount = count(explode(' ', $this->competitorsTextAndLinks));

        // Формы с посадочной, которых нет у конкурентов, но лемма та же — тоже в группу
        // (иначе «инвалидный» на вашей странице не попадает в расчёт при лейбле-лемме).
        $m = new Morphy();
        $mainTokens = array_unique(array_merge(
            array_keys($myText),
            array_keys($myLink),
            array_keys($myPassages)
        ));
        $mainCandidates = [];
        foreach ($mainTokens as $token) {
            $token = (string) $token;
            if ($token === '') {
                continue;
            }
            $forms = $m->baseForms($token);
            $mainCandidates[$token] = $forms !== [] ? $forms : [mb_strtolower($token, 'UTF-8')];
        }
        $mainResolved = $mainCandidates !== []
            ? $m->resolveRootsFromCandidates($mainCandidates)
            : [];

        foreach ($this->wordForms as $root => $wordForm) {
            foreach ($mainResolved as $token => $lemma) {
                if ($lemma !== (string) $root) {
                    continue;
                }
                if (!isset($this->wordForms[$root][$token])) {
                    $this->wordForms[$root][$token] = 0;
                }
            }
        }

        foreach ($this->wordForms as $root => $wordForm) {
            foreach ($wordForm as $word => $item) {
                $reSpam = $numberTextOccurrences = $numberLinkOccurrences = $numberOccurrences = $numberPassageOccurrences = 0;
                $occurrences = [];
                $inc = 1;

                foreach ($this->sites as $key => $page) {
                    if (!$page['ignored'] && $topLimit >= $inc) {
                        $bags = $siteWordMaps[$key];
                        $htmlCount = (int) ($bags['html'][$word] ?? 0);
                        $hiddenTextCount = (int) ($bags['hiddenText'][$word] ?? 0);
                        $linkTextCount = (int) ($bags['linkText'][$word] ?? 0);
                        $passagesCount = (int) ($bags['passages'][$word] ?? 0);

                        if ($htmlCount > 0) {
                            $numberTextOccurrences += $htmlCount;
                        }

                        if ($hiddenTextCount > 0) {
                            $numberTextOccurrences += $hiddenTextCount;
                        }

                        if ($linkTextCount > 0) {
                            $numberLinkOccurrences += $linkTextCount;
                        }

                        if ($passagesCount > 0) {
                            $numberPassageOccurrences += $passagesCount;
                        }

                        if ($htmlCount > 0 || $hiddenTextCount > 0 || $linkTextCount > 0) {
                            $countRepeat = $htmlCount + $hiddenTextCount + $linkTextCount;
                            $numberOccurrences++;
                            $occurrences[$key] = $countRepeat;
                            if ($reSpam < $countRepeat) {
                                $reSpam = $countRepeat;
                            }
                        }

                        $inc += 1;
                    }
                }

                arsort($occurrences);
                $repeatInTextMainPage = $myText[$word] ?? 0;
                $repeatLinkInMainPage = $myLink[$word] ?? 0;
                $repeatInPassagesMainPage = $myPassages[$word] ?? 0;

                $tf = TfidfMetrics::termFrequency((float) $item, (float) $wordCount);
                $idf = TfidfMetrics::inverseDocumentFrequency($documentCount, max(1, $numberOccurrences));
                $score = TfidfMetrics::score($tf, $idf);

                $this->wordForms[$root][$word] = [
                    'tf' => $tf,
                    'idf' => $idf,
                    'score' => $score,
                    'countTopText' => $numberTextOccurrences,
                    'countTopLink' => $numberLinkOccurrences,
                    'numberOccurrences' => $numberOccurrences,
                    'reSpam' => $reSpam,
                    'avgInTotalCompetitors' => (int)ceil(($numberLinkOccurrences + $numberTextOccurrences) / $countSites),
                    'avgInLink' => (int)ceil($numberLinkOccurrences / $countSites),
                    'avgInText' => (int)ceil($numberTextOccurrences / $countSites),
                    'avgInPassages' => (int)ceil($numberPassageOccurrences / $countSites),
                    'repeatInLinkMainPage' => $repeatLinkInMainPage,
                    'repeatInTextMainPage' => $repeatInTextMainPage,
                    'repeatInPassagesMainPage' => $repeatInPassagesMainPage,
                    'totalRepeatMainPage' => $repeatLinkInMainPage + $repeatInTextMainPage + $repeatInPassagesMainPage,
                    'occurrences' => $occurrences,
                ];
            }
        }
    }

    /**
     * Частоты токенов (как substr_count по пробелам, но один раз на зону).
     *
     * @return array<string, int>
     */
    public static function wordFrequencyMap(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }

        $parts = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($parts) || $parts === []) {
            return [];
        }

        return array_count_values($parts);
    }

    public function prepareUnigramTable()
    {
        $this->coverageInfo['sum'] = 0;

        foreach ($this->wordForms as $key => $wordForm) {
            $tf = $reSpam = $repeatInPassages = $repeatInText = $repeatInLink = $avgInText = $avgInPassages = 0;
            $avgInLink = $avgInTotalCompetitors = $totalRepeatMainPage = $countTopText = $countTopLink = 0;
            $occurrences = [];
            $danger = false;

            foreach ($wordForm as $wordKey => $word) {
                if ($wordKey === 'total' || !is_array($word)) {
                    continue;
                }

                $danger = $danger || $word['repeatInTextMainPage'] == 0 || $word['repeatInLinkMainPage'] == 0;

                $tf += $word['tf'];
                $countTopText += (int) ($word['countTopText'] ?? 0);
                $countTopLink += (int) ($word['countTopLink'] ?? 0);

                $avgInTotalCompetitors += $word['avgInTotalCompetitors'];
                $totalRepeatMainPage += $word['totalRepeatMainPage'];

                $avgInText += $word['avgInText'];
                $avgInLink += $word['avgInLink'];

                $repeatInText += $word['repeatInTextMainPage'];
                $repeatInLink += $word['repeatInLinkMainPage'];

                $avgInPassages += $word['avgInPassages'];
                $repeatInPassages += $word['repeatInPassagesMainPage'];

                if ($reSpam < $word['reSpam']) {
                    $reSpam = $word['reSpam'];
                }

                foreach ($word['occurrences'] as $key2 => $value) {
                    if (key_exists($key2, $occurrences)) {
                        $occurrences[$key2] += $value;
                    } else {
                        $occurrences[$key2] = $value;
                    }
                }
            }
            arsort($occurrences);

            $documentCount = $this->competitorDocumentCount();
            $documentFrequency = max(1, count($occurrences));
            $idf = TfidfMetrics::inverseDocumentFrequency($documentCount, $documentFrequency);
            $corpusWords = max(1, HybridRelevanceMetrics::countWordsInText(trim($this->competitorsTextAndLinks)));
            $score = HybridRelevanceMetrics::hybridTfidfTop(
                (float) array_sum($occurrences),
                (float) $corpusWords,
                $documentFrequency,
                $documentCount
            );

            $this->wordForms[$key]['total'] = [
                'tf' => $tf,
                'idf' => $idf,
                'score' => $score,
                'countTopText' => $countTopText,
                'countTopLink' => $countTopLink,
                'avgInTotalCompetitors' => (int)ceil($avgInTotalCompetitors),
                'avgInText' => (int)ceil($avgInText),
                'avgInLink' => (int)ceil($avgInLink),
                'repeatInTextMainPage' => $repeatInText,
                'repeatInLinkMainPage' => $repeatInLink,
                'totalRepeatMainPage' => $totalRepeatMainPage,
                'numberOccurrences' => count($occurrences),
                'reSpam' => $reSpam,
                'danger' => $danger,
                'occurrences' => $occurrences,
            ];

            if ($this->request['searchPassages']) {
                $this->wordForms[$key]['total']['avgInPassages'] = $avgInPassages;
                $this->wordForms[$key]['total']['repeatInPassagesMainPage'] = $repeatInPassages;
            }
        }

        $collection = collect($this->wordForms);

        $this->wordForms = $collection->sortByDesc(function ($wordForm) {
            return $wordForm['total']['score'] ?? 0;
        })->toArray();

        $this->filterWordFormsExcluded();
    }

    private function filterWordFormsExcluded(): void
    {
        $excludeLookup = self::excludedWordsLookup($this->request);
        if (!$excludeLookup) {
            return;
        }

        foreach ($this->wordForms as $root => $wordForm) {
            if (!is_array($wordForm)) {
                unset($this->wordForms[$root]);
                continue;
            }

            if (self::isExcludedLemma((string) $root, $excludeLookup)) {
                unset($this->wordForms[$root]);
                continue;
            }

            foreach ($wordForm as $word => $item) {
                if ($word === 'total') {
                    continue;
                }
                if (self::isExcludedLemma((string) $word, $excludeLookup)) {
                    unset($this->wordForms[$root][$word]);
                }
            }

            if (!array_diff(array_keys($this->wordForms[$root]), ['total'])) {
                unset($this->wordForms[$root]);
            }
        }
    }

  /**
   * @return array<string, int> lemma => df (число сайтов конкурентов с термином)
   */
    private function buildDocumentFrequencyMap(): array
    {
        $map = [];

        foreach ($this->wordForms as $wordForm) {
            foreach ($wordForm as $word => $data) {
                if ($word === 'total' || !is_array($data)) {
                    continue;
                }

                $df = (int) ($data['numberOccurrences'] ?? 0);
                if ($df < 1) {
                    continue;
                }

                if (!isset($map[$word]) || $df > $map[$word]) {
                    $map[$word] = $df;
                }
            }
        }

        return $map;
    }

    public function prepareClouds()
    {
        RelevanceProgress::editProgress(90, $this->request);
        $documentFrequencyMap = $this->buildDocumentFrequencyMap();
        $mainPage = Relevance::concatenation([
            $this->mainPage['html'],
            $this->mainPage['hiddenText'],
            $this->mainPage['linkText']
        ]);
        $textMainPage = Relevance::concatenation([
            $this->mainPage['html'],
            $this->mainPage['hiddenText']
        ]);
        $this->mainPage['totalTf'] = $this->prepareTfCloud($mainPage, $documentFrequencyMap);
        $this->mainPage['textTf'] = $this->prepareTfCloud($textMainPage, $documentFrequencyMap);
        $this->mainPage['linkTf'] = $this->prepareTfCloud($this->mainPage['linkText'], $documentFrequencyMap);

        $this->mainPage['textWithLinks'] = TextAnalyzer::prepareCloud($mainPage);
        $this->mainPage['text'] = TextAnalyzer::prepareCloud($textMainPage);
        $this->mainPage['links'] = TextAnalyzer::prepareCloud($this->mainPage['linkText']);

        $this->competitorsCloud['totalTf'] = $this->prepareTfCloud($this->competitorsTextAndLinks, $documentFrequencyMap);
        $this->competitorsCloud['textTf'] = $this->prepareTfCloud($this->competitorsText, $documentFrequencyMap);
        $this->competitorsCloud['linkTf'] = $this->prepareTfCloud($this->competitorsLinks, $documentFrequencyMap);

        $this->competitorsTextAndLinksCloud = TextAnalyzer::prepareCloud($this->competitorsTextAndLinks);
        $this->competitorsTextCloud = TextAnalyzer::prepareCloud($this->competitorsText);
        $this->competitorsLinksCloud = TextAnalyzer::prepareCloud($this->competitorsLinks);

        foreach ($this->sites as $key => $page) {
            $this->tfCompClouds[$key] = $this->prepareTfCloud(
                $this->separateText($page['html'] . ' ' . $page['linkText']),
                $documentFrequencyMap
            );
        }

        $this->applyExcludedWordsToPreparedClouds();
    }

    /**
     * TF-IDF облака — те же гибридные метрики, что в колонках TLP (не prepareTfCloud).
     */
    private function applyHybridTfCloudsFromUnigramTable(): void
    {
        self::applyHybridTfCloudsFromUnigramToPrepared(
            $this->wordForms,
            $this->competitorsCloud,
            $this->mainPage
        );
    }

    /**
     * @param array<string, mixed> $unigramTable
     * @param array<string, mixed> $competitorsCloud
     * @param array<string, mixed> $mainPageCloud
     */
    public static function applyHybridTfCloudsFromUnigramToPrepared(
        array $unigramTable,
        array &$competitorsCloud,
        array &$mainPageCloud
    ): void {
        $competitorsCloud['totalTf'] = self::buildHybridTfCloudFromUnigram($unigramTable, 'tfidfTop');
        $competitorsCloud['textTf'] = self::buildHybridTfCloudFromUnigram($unigramTable, 'tfidfTopText');
        $competitorsCloud['linkTf'] = self::buildHybridTfCloudFromUnigram($unigramTable, 'tfidfTopLink');
        $mainPageCloud['totalTf'] = self::buildHybridTfCloudFromUnigram($unigramTable, 'tfidfSite');
        $mainPageCloud['textTf'] = self::buildHybridTfCloudFromUnigram($unigramTable, 'tfidfSiteText');
        $mainPageCloud['linkTf'] = self::buildHybridTfCloudFromUnigram($unigramTable, 'tfidfSiteLink');
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function applyHybridTfCloudsFromUnigram(array &$data): void
    {
        if (empty($data['unigram_table']) || !is_array($data['unigram_table'])) {
            return;
        }

        if (!isset($data['clouds_competitors']) || !is_array($data['clouds_competitors'])) {
            $data['clouds_competitors'] = [];
        }
        if (!isset($data['clouds_main_page']) || !is_array($data['clouds_main_page'])) {
            $data['clouds_main_page'] = [];
        }

        self::applyHybridTfCloudsFromUnigramToPrepared(
            $data['unigram_table'],
            $data['clouds_competitors'],
            $data['clouds_main_page']
        );
    }

    /**
     * Облака по каждому конкуренту — гибридный TF-IDF документа (как tfidfSite у нашей страницы).
     *
     * @param array<string, array<string, mixed>> $sites
     * @param array<string, mixed> $unigramTable
     * @param array<string, int|float> $corpusZones
     */
    public static function buildHybridTfCompCloudsFromSitesAndUnigram(
        array $sites,
        array $unigramTable,
        array $corpusZones,
        int $limit = 200
    ): array {
        $result = [];
        $documentCount = max(1, (int) ($corpusZones['documentCount'] ?? $corpusZones['competitorSiteCount'] ?? 1));
        $corpusWords = max(1.0, (float) ($corpusZones['competitorCorpusWords'] ?? 1));
        $siteWordCounts = [];

        foreach ($sites as $siteUrl => $site) {
            if (!is_array($site) || !empty($site['ignored']) || !empty($site['mainPage'])) {
                continue;
            }

            $siteWordCounts[$siteUrl] = self::siteWordCountForTfCloud($site);
        }

        foreach ($sites as $siteUrl => $site) {
            if (!is_array($site) || !empty($site['ignored']) || !empty($site['mainPage'])) {
                continue;
            }

            $siteWords = (float) ($siteWordCounts[$siteUrl] ?? 1);
            $items = [];

            foreach ($unigramTable as $root => $wordForm) {
                if (!is_array($wordForm) || empty($wordForm['total']) || !is_array($wordForm['total'])) {
                    continue;
                }

                $total = $wordForm['total'];
                $occurrences = $total['occurrences'] ?? [];
                if (empty($occurrences[$siteUrl])) {
                    continue;
                }

                $siteRepeats = (float) $occurrences[$siteUrl];
                $rawTopTotal = !empty($occurrences)
                    ? (float) array_sum($occurrences)
                    : max(1.0, (float) ($total['tf'] ?? 0) * $corpusWords);
                $documentFrequency = max(1, (int) ($total['numberOccurrences'] ?? count($occurrences)));

                $score = HybridRelevanceMetrics::hybridTfidfSite(
                    $siteRepeats,
                    max(1.0, $rawTopTotal),
                    $siteWords,
                    $corpusWords,
                    $documentFrequency,
                    $documentCount
                );

                if ($score <= 0) {
                    continue;
                }

                $items[] = [
                    'text' => (string) $root,
                    'weight' => $score,
                    'tfidfScore' => $score,
                    'tf' => $siteWords > 0 ? round($siteRepeats / $siteWords, 7) : 0.0,
                    'idf' => (float) ($total['idf'] ?? 0),
                ];
            }

            usort($items, static function ($a, $b) {
                return ($b['weight'] ?? 0) <=> ($a['weight'] ?? 0);
            });

            if (count($items) > $limit) {
                $items = array_slice($items, 0, $limit);
            }

            $items['count'] = count($items);
            $result[$siteUrl] = $items;
        }

        return $result;
    }

    public static function applyHybridTfCompCloudsFromUnigram(array &$data): void
    {
        if (empty($data['unigram_table']) || !is_array($data['unigram_table'])
            || empty($data['sites']) || !is_array($data['sites'])) {
            return;
        }

        $data['tf_comp_clouds'] = self::buildHybridTfCompCloudsFromSitesAndUnigram(
            $data['sites'],
            $data['unigram_table'],
            HybridRelevanceMetrics::corpusZoneStatsFromData($data)
        );
    }

    private function applyHybridTfCompCloudsFromUnigramTable(): void
    {
        $this->tfCompClouds = self::buildHybridTfCompCloudsFromSitesAndUnigram(
            $this->sites,
            $this->wordForms,
            $this->hybridCorpusZoneStats()
        );
    }

    /**
     * @param array<string, mixed> $unigramTable
     */
    public static function buildHybridTfCloudFromUnigram(array $unigramTable, string $scoreKey, int $limit = 200): array
    {
        $items = [];

        foreach ($unigramTable as $root => $wordForm) {
            if (!is_array($wordForm) || empty($wordForm['total']) || !is_array($wordForm['total'])) {
                continue;
            }

            $total = $wordForm['total'];
            if (!isset($total[$scoreKey])) {
                continue;
            }

            $score = round((float) $total[$scoreKey], 7);
            if ($score <= 0) {
                continue;
            }

            $items[] = [
                'text' => (string) $root,
                'weight' => $score,
                'tfidfScore' => $score,
                'tf' => (float) ($total['tf'] ?? 0),
                'idf' => (float) ($total['idf'] ?? 0),
            ];
        }

        usort($items, static function ($a, $b) {
            return ($b['weight'] ?? 0) <=> ($a['weight'] ?? 0);
        });

        if (count($items) > $limit) {
            $items = array_slice($items, 0, $limit);
        }

        $items['count'] = count($items);

        return $items;
    }

    private function applyTableTfidfToUnigramTable(): void
    {
        self::applyTableTfidfToUnigramWordForms($this->wordForms, $this->hybridCorpusZoneStats());
    }

    /**
     * @param array<string, mixed> $wordForms
     * @param array<string, int|float> $corpusZones
     */
    public static function applyTableTfidfToUnigramWordForms(array &$wordForms, array $corpusZones): void
    {
        foreach ($wordForms as &$wordForm) {
            if (!is_array($wordForm)) {
                continue;
            }

            foreach ($wordForm as $wordKey => &$word) {
                if ($wordKey === 'total' || !is_array($word)) {
                    continue;
                }

                HybridRelevanceMetrics::applyTableTfidfToWordStats($word, $corpusZones);
                HybridRelevanceMetrics::applyTableBm25ToWordStats($word, $corpusZones);
            }
            unset($word);

            if (!isset($wordForm['total']) || !is_array($wordForm['total'])) {
                continue;
            }

            HybridRelevanceMetrics::applyTableTfidfToWordStats($wordForm['total'], $corpusZones);
            HybridRelevanceMetrics::applyTableBm25ToWordStats($wordForm['total'], $corpusZones);
        }
        unset($wordForm);
    }

    /**
     * TF-idf облака сортируем по Tf из униграммы (как в таблице TLP), а не по score из ссылок.
     */
    private function applyUnigramTfToPreparedTfClouds(): void
    {
        $lookup = self::buildUnigramTfLookup($this->wordForms);
        if (!$lookup) {
            return;
        }

        $tfKeys = ['totalTf', 'textTf', 'linkTf'];
        foreach ($tfKeys as $key) {
            if (isset($this->mainPage[$key])) {
                $this->mainPage[$key] = self::remapTfCloudWithUnigramTf($this->mainPage[$key], $lookup);
            }
            if (isset($this->competitorsCloud[$key])) {
                $this->competitorsCloud[$key] = self::remapTfCloudWithUnigramTf($this->competitorsCloud[$key], $lookup);
            }
        }

        foreach ($this->tfCompClouds as $site => $cloud) {
            $this->tfCompClouds[$site] = self::remapTfCloudWithUnigramTf($cloud, $lookup);
        }
    }

    public static function buildUnigramTfLookup(array $unigramTable): array
    {
        $lookup = [];

        foreach ($unigramTable as $root => $wordForm) {
            if (!is_array($wordForm)) {
                continue;
            }

            $rootKey = mb_strtolower((string) $root, 'UTF-8');
            if (isset($wordForm['total']['tf'])) {
                $lookup[$rootKey] = max($lookup[$rootKey] ?? 0, (float) $wordForm['total']['tf']);
            }

            foreach ($wordForm as $word => $data) {
                if ($word === 'total' || !is_array($data) || !isset($data['tf'])) {
                    continue;
                }

                $wordKey = mb_strtolower((string) $word, 'UTF-8');
                $lookup[$wordKey] = max($lookup[$wordKey] ?? 0, (float) $data['tf']);
            }
        }

        return $lookup;
    }

    public static function remapTfCloudWithUnigramTf($cloud, array $lookup)
    {
        if (!is_array($cloud) || !$lookup) {
            return $cloud;
        }

        $items = [];
        foreach ($cloud as $item) {
            if (!is_array($item) || !isset($item['text'])) {
                continue;
            }

            $key = mb_strtolower((string) $item['text'], 'UTF-8');
            if (!isset($item['tfidfScore']) || $item['tfidfScore'] === '' || $item['tfidfScore'] === null) {
                $item['tfidfScore'] = $item['html']['title'] ?? $item['weight'] ?? null;
            }
            if (isset($lookup[$key])) {
                $item['weight'] = $lookup[$key];
                $item['tf'] = $lookup[$key];
            }

            $items[] = $item;
        }

        usort($items, function ($a, $b) {
            return ($b['weight'] ?? 0) <=> ($a['weight'] ?? 0);
        });
        $items['count'] = count($items);

        return $items;
    }

    public static function ensureCloudTfidfScoresBeforeRemap(array &$data): void
    {
        foreach (['clouds_competitors', 'clouds_main_page'] as $section) {
            if (empty($data[$section]) || !is_array($data[$section])) {
                continue;
            }

            foreach (['totalTf', 'textTf', 'linkTf'] as $key) {
                if (isset($data[$section][$key])) {
                    $data[$section][$key] = self::ensureCloudItemsTfidfScore($data[$section][$key]);
                }
            }
        }

        if (!empty($data['tf_comp_clouds']) && is_array($data['tf_comp_clouds'])) {
            foreach ($data['tf_comp_clouds'] as $site => $cloud) {
                $data['tf_comp_clouds'][$site] = self::ensureCloudItemsTfidfScore($cloud);
            }
        }
    }

    /**
     * Старые сохранённые облака: weight = TF×IDF, tfidfScore ещё нет.
     *
     * @param mixed $cloud
     * @return mixed
     */
    public static function ensureCloudItemsTfidfScore($cloud)
    {
        if (!is_array($cloud)) {
            return $cloud;
        }

        $items = [];
        foreach ($cloud as $item) {
            if (!is_array($item) || !isset($item['text'])) {
                continue;
            }

            if (!isset($item['tfidfScore']) || $item['tfidfScore'] === '' || $item['tfidfScore'] === null) {
                if (isset($item['html']['title']) && is_numeric($item['html']['title'])) {
                    $item['tfidfScore'] = (float) $item['html']['title'];
                } elseif (isset($item['tf'], $item['idf']) && is_numeric($item['tf']) && is_numeric($item['idf'])) {
                    $item['tfidfScore'] = TfidfMetrics::score((float) $item['tf'], (float) $item['idf']);
                } elseif (isset($item['weight']) && is_numeric($item['weight'])) {
                    $item['tfidfScore'] = (float) $item['weight'];
                }
            }

            $items[] = $item;
        }

        $items['count'] = count($items);

        return $items;
    }

    public static function applyUnigramTfToStoredTfClouds(array &$data): void
    {
        if (empty($data['unigram_table']) || !is_array($data['unigram_table'])) {
            return;
        }

        $lookup = self::buildUnigramTfLookup($data['unigram_table']);
        if (!$lookup) {
            return;
        }

        foreach (['clouds_competitors', 'clouds_main_page'] as $section) {
            if (empty($data[$section]) || !is_array($data[$section])) {
                continue;
            }

            foreach (['totalTf', 'textTf', 'linkTf'] as $key) {
                if (isset($data[$section][$key])) {
                    $data[$section][$key] = self::remapTfCloudWithUnigramTf($data[$section][$key], $lookup);
                }
            }
        }

        if (!empty($data['tf_comp_clouds']) && is_array($data['tf_comp_clouds'])) {
            foreach ($data['tf_comp_clouds'] as $site => $cloud) {
                $data['tf_comp_clouds'][$site] = self::remapTfCloudWithUnigramTf($cloud, $lookup);
            }
        }
    }

    public function removeIgnoredDomains($request, $sites, $exp)
    {
        $ignoredDomains = str_replace("\r\n", "\n", $request['ignoredDomains']);
        $ignoredDomains = explode("\n", $ignoredDomains);
        $ignoredDomains = array_map("mb_strtolower", $ignoredDomains);
        $iterator = 0;

        foreach ($sites as $key => $item) {
            if (str_contains($item, '.pdf') || str_contains($item, 'video')) {
                continue;
            }

            $domain = parse_url($item);
            $domain = str_replace('www.', "", mb_strtolower($domain['host']));

            if ($iterator < $request['count']) {
                $this->domains[$key] = [
                    'item' => $item,
                    'position' => $key + 1,
                ];

                if (in_array($domain, $ignoredDomains)) {
                    $this->domains[$key]['ignored'] = true;
                } else {
                    $this->domains[$key]['ignored'] = false;
                    $iterator++;
                }

            } else {
                if (filter_var($exp, FILTER_VALIDATE_BOOLEAN) && $key < 50) {
                    $this->domains[$key] = [
                        'exp' => true,
                        'ignored' => true,
                        'item' => $item,
                        'position' => $key + 1,
                    ];
                } else {
                    break;
                }
            }
        }
    }

    public function setMainPage($html)
    {
        $this->mainPage['html'] = $html;
        $this->params['html_main_page'] = $html;
    }

    public function setSites($sites)
    {
        $mainPageInRelevance = false;
        $this->params['sites'] = $sites;

        foreach (json_decode($sites, true) as $key => $site) {
            if (isset($this->sites[$key]['mainPage']) && $this->sites[$key]['mainPage']) {
                $this->sites[$key] = [
                    'danger' => false,
                    'html' => $this->mainPage['html'],
                    'defaultHtml' => $this->mainPage['html'],
                    'ignored' => false,
                    'mainPage' => true,
                    'equallyHost' => false,
                    'site' => $key,
                    'position' => $site['position'],
                ];

                $mainPageInRelevance = true;
            } else {
                $this->sites[$key] = [
                    'danger' => $site['danger'],
                    'html' => gzuncompress(base64_decode($site['defaultHtml'])),
                    'defaultHtml' => gzuncompress(base64_decode($site['defaultHtml'])),
                    'ignored' => $site['ignored'],
                    'mainPage' => $site['mainPage'],
                    'equallyHost' => $site['equallyHost'] ?? false,
                    'site' => $key,
                    'position' => $site['position'],
                ];
            }

            if (!$mainPageInRelevance) {
                $this->sites[$this->params['main_page_link']] = [
                    'danger' => false,
                    'html' => $this->mainPage['html'],
                    'defaultHtml' => $this->mainPage['html'],
                    'ignored' => false,
                    'mainPage' => true,
                    'equallyHost' => false,
                    'site' => $this->params['main_page_link'],
                    'position' => 0,
                ];
            }
        }
    }

    public function setDomains($domains)
    {
        $array = json_decode($domains, true);

        foreach ($array as $key => $item) {
            $this->domains[$key] = [
                'item' => $item['site'],
                'ignored' => $item['ignored'],
                'position' => $item['position'],
            ];

            if (isset($item['inRelevance']) && !$item['inRelevance']) {
                $this->domains[$key]['inRelevance'] = false;
            }
        }

    }

    public static function concatenation(array $array): string
    {
        return implode(' ', $array);
    }

    public function prepareTfCloud($text, array $documentFrequencyMap = []): array
    {
        $wordForms = $cloud = [];
        $documentCount = max(1, (int) $this->countNotIgnoredSites);

        $array = array_count_values(explode(' ', $text));
        arsort($array);
        $array = array_slice($array, 0, 199);

        $wordCount = max(1, count(explode(' ', $text)));
        $excludeLookup = self::excludedWordsLookup($this->request);
        foreach ($array as $key => $item) {
            if (self::isExcludedLemma((string) $key, $excludeLookup)) {
                continue;
            }
            $tf = TfidfMetrics::termFrequency((float) $item, (float) $wordCount);
            $documentFrequency = max(1, (int) ($documentFrequencyMap[$key] ?? 1));
            $idf = TfidfMetrics::inverseDocumentFrequency($documentCount, $documentFrequency);
            $score = TfidfMetrics::score($tf, $idf);
            $cloud[] = [
                'text' => $key,
                'weight' => $score,
                'tfidfScore' => $score,
                'tf' => $tf,
                'idf' => $idf,
            ];
        }

        // Попарное сравнение до 199×199 слов на каждое облако: лемму и признаки алфавита
        // считаем один раз на слово, similar_text — только когда он влияет на условие.
        $isCyrillic = $isLatin = $bases = [];
        foreach ($cloud as $key => $item) {
            $isCyrillic[$key] = (bool) preg_match("/[А-я]/", $item['text']);
            $isLatin[$key] = (bool) preg_match("/[A-Za-z]/", $item['text']);
            $bases[$key] = $this->morphyBaseCached((string) $item['text']);
        }

        foreach ($cloud as $key1 => $item1) {
            $weight = 0;
            foreach ($cloud as $key2 => $item2) {
                $matched = $isCyrillic[$key1] && $bases[$key1] == $bases[$key2];
                if (! $matched && $isLatin[$key2]) {
                    similar_text($item1['text'], $item2['text'], $percent);
                    $matched = $percent >= 82;
                }
                if ($matched) {
                    $weight += $item2['weight'];
                    unset($cloud[$key1]);
                    unset($cloud[$key2]);
                }
            }

            $totalWeight = $item1['weight'] + $weight;
            $wordForms[] = [
                'text' => $item1['text'],
                'weight' => $totalWeight,
                'tfidfScore' => $totalWeight,
                'html' => [
                    'title' => $totalWeight
                ]
            ];

            if (count($wordForms) == 200) {
                break;
            }
        }
        $wordForms['count'] = count($wordForms) - 1;
        $collection = collect($wordForms);

        $dense = [];
        foreach ($collection->sortByDesc('weight')->values()->all() as $item) {
            if (is_array($item) && isset($item['text'])) {
                $dense[] = $item;
            }
        }
        $dense['count'] = count($dense);

        return $dense;
    }

    private function morphyBaseCached(string $word): ?string
    {
        if (! array_key_exists($word, $this->morphyBaseCache)) {
            if ($this->morphyInstance === null) {
                $this->morphyInstance = new Morphy();
            }
            $this->morphyBaseCache[$word] = $this->morphyInstance->base($word);
        }

        return $this->morphyBaseCache[$word];
    }

    public function separateText($text): string
    {
        $text = explode(" ", $text);
        foreach ($text as $key => $item) {
            if (Str::length($item) < $this->maxWordLength) {
                unset($text[$key]);
            }
        }

        return implode(" ", $text);
    }

    /**
     * Как separateText, но служебные слова (предлоги/союзы) оставляем даже короткие —
     * иначе при separator=3 пропадают «в/на/с/к/по», а при 4 ещё и «для».
     */
    public function separateTextKeepStopWords($text): string
    {
        return self::filterTextByMinLengthKeepStopWords((string) $text, (int) $this->maxWordLength);
    }

    public static function filterTextByMinLengthKeepStopWords(string $text, int $minLen): string
    {
        if ($text === '') {
            return '';
        }
        if ($minLen < 1) {
            $minLen = 1;
        }

        $parts = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $kept = [];
        foreach ($parts as $item) {
            $item = trim((string) $item);
            if ($item === '') {
                continue;
            }
            if (TextAnalyzerStopWords::isPhraseStopWord($item)) {
                $kept[] = $item;
                continue;
            }
            if (Str::length($item) >= $minLen) {
                $kept[] = $item;
            }
        }

        return implode(' ', $kept);
    }

    public function preparePhrasesTable(?array $sitesForTlps = null)
    {
        $sites = $sitesForTlps ?? $this->sites;
        $mainPage = self::mainPageFromSites($sites);
        if ($mainPage === []) {
            $mainPage = $this->mainPage;
        }

        $this->phrases = self::buildPhrasesTableFromSites(
            $sites,
            $mainPage,
            $this->hybridCorpusZoneStats(),
            $this->wordForms ?: null
        );
        $this->phrases = TextAnalyzer::filterExcludedFromPhrases(
            $this->phrases,
            (string) ($this->request['listWords'] ?? '')
        );
    }

    /**
     * @param array<string, array<string, mixed>> $sites
     * @param array<string, mixed> $mainPage
     * @param array<string, int|float> $corpusZones
     * @return array<string, array<string, mixed>>
     */
    public static function buildPhrasesTableFromSites(
        array $sites,
        array $mainPage,
        array $corpusZones,
        ?array $unigramTable = null
    ): array {
        RelevancePhraseNgrams::configureLemmaContext($unigramTable);

        try {
            return self::buildPhrasesTableFromSitesWithLemmaContext($sites, $mainPage, $corpusZones, $unigramTable);
        } finally {
            RelevancePhraseNgrams::resetLemmaContext();
        }
    }

    /**
     * @param array<string, array<string, mixed>> $sites
     * @param array<string, mixed> $mainPage
     * @param array<string, int|float> $corpusZones
     * @return array<string, array<string, mixed>>
     */
    private static function buildPhrasesTableFromSitesWithLemmaContext(
        array $sites,
        array $mainPage,
        array $corpusZones,
        ?array $unigramTable = null
    ): array {
        $result = [];
        $phraseCandidates = RelevancePhraseNgrams::candidatePhrases($sites);
        $documentCount = max(1, (int) ($corpusZones['documentCount'] ?? self::competitorDocumentCountFromSites($sites)));
        $totalCandidates = max(1, count($phraseCandidates));

        foreach ($phraseCandidates as $phrase) {
            if ($phrase === '' || !RelevancePhraseNgrams::isValidUnigramPhrase($phrase)) {
                continue;
            }

            $row = self::phraseStatsRow($phrase, $sites, $mainPage, $documentCount, $totalCandidates);
            if ($row === null) {
                continue;
            }

            if ((int) ($row['numberOccurrences'] ?? 0) < 2) {
                // Связки с предлогом допускаем с 1 сайта — иначе их почти нет в TLP.
                $tokens = RelevancePhraseNgrams::phraseTokens($phrase);
                if (!RelevancePhraseNgrams::hasInternalStopWord($tokens)
                    || (int) ($row['numberOccurrences'] ?? 0) < 1
                ) {
                    continue;
                }
            }

            HybridRelevanceMetrics::applyTableTfidfToWordStats($row, $corpusZones);
            HybridRelevanceMetrics::applyTableBm25ToWordStats($row, $corpusZones);
            $result[$phrase] = $row;
        }

        $result = RelevancePhraseNgrams::filterQualityPhrases($result, $unigramTable);
        $result = RelevancePhraseNgrams::deduplicatePermutedPhrases($result);
        $result = RelevancePhraseNgrams::deduplicateOverlappingPhrases($result);

        $collection = collect($result)->sortByDesc(static function (array $row, string $phrase) {
            $tokens = RelevancePhraseNgrams::phraseTokens($phrase);
            $tfidf = (float) ($row['tfidfTop'] ?? $row['score'] ?? 0);
            // Связки с предлогом поднимаем в топ (×1.5), иначе их не видно за биграммами.
            if (RelevancePhraseNgrams::hasInternalStopWord($tokens)) {
                $tfidf *= 1.5;
            }

            return [
                $tfidf,
                (float) ($row['bm25Top'] ?? 0),
                RelevancePhraseNgrams::phraseLengthScore($tokens),
                (int) ($row['numberOccurrences'] ?? 0),
            ];
        });

        return $collection->slice(0, 600)->toArray();
    }

    /**
     * @param array<string, array<string, mixed>> $sites
     * @param array<string, mixed> $mainPage
     */
    private static function phraseStatsRow(
        string $phrase,
        array $sites,
        array $mainPage,
        int $documentCount,
        int $totalCandidates
    ): ?array {
        $reSpam = 0;
        $numberTextOccurrences = 0;
        $numberLinkOccurrences = 0;
        $numberOccurrences = 0;
        $occurrences = [];
        $perSiteCounts = [];

        foreach ($sites as $key => $page) {
            if (!empty($page['ignored']) || !empty($page['mainPage'])) {
                continue;
            }

            $htmlCount = RelevancePhraseNgrams::countLemmaPhraseOccurrences($phrase, $page['html'] ?? '');
            $hiddenTextCount = RelevancePhraseNgrams::countLemmaPhraseOccurrences($phrase, $page['hiddenText'] ?? '');
            $linkTextCount = RelevancePhraseNgrams::countLemmaPhraseOccurrences($phrase, $page['linkText'] ?? '');

            if ($htmlCount > 0) {
                $numberTextOccurrences += $htmlCount;
            }
            if ($hiddenTextCount > 0) {
                $numberTextOccurrences += $hiddenTextCount;
            }
            if ($linkTextCount > 0) {
                $numberLinkOccurrences += $linkTextCount;
            }

            if ($linkTextCount > 0 || $hiddenTextCount > 0 || $htmlCount > 0) {
                $countRepeat = $linkTextCount + $hiddenTextCount + $htmlCount;
                $numberOccurrences++;
                $occurrences[$key] = $countRepeat;
                $perSiteCounts[] = $countRepeat;
                if ($reSpam < $countRepeat) {
                    $reSpam = $countRepeat;
                }
            }
        }

        if ($numberOccurrences <= 0) {
            return null;
        }

        $countOccurrences = $numberTextOccurrences + $numberLinkOccurrences;
        $tf = TfidfMetrics::termFrequency((float) $countOccurrences, (float) max(1, $totalCandidates));
        $idf = TfidfMetrics::inverseDocumentFrequency($documentCount, $numberOccurrences);
        $score = TfidfMetrics::score($tf, $idf);

        $mainText = Relevance::concatenation([$mainPage['html'] ?? '', $mainPage['hiddenText'] ?? '']);
        $repeatInTextMainPage = RelevancePhraseNgrams::countLemmaPhraseOccurrences($phrase, $mainText);
        $repeatLinkInMainPage = RelevancePhraseNgrams::countLemmaPhraseOccurrences($phrase, $mainPage['linkText'] ?? '');
        $countSites = max(1, $documentCount);
        arsort($occurrences);

        return [
            'tf' => $tf,
            'idf' => $idf,
            'score' => $score,
            'numberOccurrences' => $numberOccurrences,
            'medianInCompetitors' => self::medianCount($perSiteCounts),
            'reSpam' => $reSpam,
            'avgInTotalCompetitors' => (int) ceil(($numberLinkOccurrences + $numberTextOccurrences) / $countSites),
            'avgInLink' => (int) ceil($numberLinkOccurrences / $countSites),
            'avgInText' => (int) ceil($numberTextOccurrences / $countSites),
            'repeatInLinkMainPage' => $repeatLinkInMainPage,
            'repeatInTextMainPage' => $repeatInTextMainPage,
            'totalRepeatMainPage' => $repeatLinkInMainPage + $repeatInTextMainPage,
            'occurrences' => $occurrences,
        ];
    }

    /**
     * @param list<int> $values
     */
    private static function medianCount(array $values): int
    {
        $values = array_values(array_filter($values, static function ($value) {
            return (int) $value > 0;
        }));
        if ($values === []) {
            return 0;
        }

        sort($values);
        $count = count($values);
        $middle = (int) floor($count / 2);

        if ($count % 2 === 1) {
            return (int) $values[$middle];
        }

        return (int) round(($values[$middle - 1] + $values[$middle]) / 2);
    }

    /**
     * @param array<string, mixed> $site
     */
    private static function siteWordCountForTfCloud(array $site): int
    {
        $countWords = (int) ($site['countWords'] ?? 0);
        if ($countWords > 0) {
            return $countWords;
        }

        $siteText = self::concatenation([
            $site['html'] ?? '',
            $site['hiddenText'] ?? '',
            $site['linkText'] ?? '',
        ]);

        return max(1, HybridRelevanceMetrics::countWordsInText($siteText));
    }

    public static function decodeStoredSiteHtml($raw): string
    {
        if (!is_string($raw) || $raw === '') {
            return '';
        }

        $decoded = @gzuncompress(base64_decode($raw, true));
        if (is_string($decoded) && $decoded !== '') {
            return $decoded;
        }

        return $raw;
    }

    /**
     * В истории saveResults() удаляет html/linkText/hiddenText, оставляя только defaultHtml.
     * Для пересборки TLPs восстанавливаем текстовые зоны тем же пайплайном, что при анализе.
     *
     * @param array<string, array<string, mixed>> $sites
     */
    public static function hydrateStoredSitesTextZones(array &$sites, array $request = [], ?string $mainPageRawHtml = null): void
    {
        $searchPassages = filter_var($request['searchPassages'] ?? false, FILTER_VALIDATE_BOOLEAN);

        foreach ($sites as $key => &$site) {
            if (!is_array($site) || !self::storedSiteNeedsTextHydration($site)) {
                continue;
            }

            $rawHtml = '';
            if (!empty($site['mainPage']) && is_string($mainPageRawHtml) && $mainPageRawHtml !== '') {
                $rawHtml = $mainPageRawHtml;
            } elseif (!empty($site['defaultHtml'])) {
                $rawHtml = self::decodeStoredSiteHtml((string) $site['defaultHtml']);
            }

            if ($rawHtml === '') {
                continue;
            }

            $zones = self::processStoredSiteTextZones($rawHtml, $request, $searchPassages);
            $site['html'] = $zones['html'];
            $site['linkText'] = $zones['linkText'];
            $site['hiddenText'] = $zones['hiddenText'];
            $site['passages'] = $zones['passages'];
        }
        unset($site);
    }

    /**
     * @param array<string, mixed> $site
     */
    private static function storedSiteNeedsTextHydration(array $site): bool
    {
        return trim((string) ($site['html'] ?? '')) === ''
            && trim((string) ($site['linkText'] ?? '')) === ''
            && trim((string) ($site['hiddenText'] ?? '')) === ''
            && (!empty($site['defaultHtml']) || !empty($site['mainPage']));
    }

    /**
     * @return array{html:string,linkText:string,hiddenText:string,passages:string}
     */
    private static function processStoredSiteTextZones(string $rawHtml, array $request, bool $searchPassages): array
    {
        $html = $rawHtml;

        if (self::shouldStripNoindex($request['noIndex'] ?? null)) {
            $html = TextAnalyzer::removeNoindexText($html);
        }

        $hiddenText = '';
        if (($request['hiddenText'] ?? '') === 'true') {
            $hiddenText = self::getHiddenText($html);
        }

        $sourceHtml = $html;
        $linkText = TextAnalyzer::getLinkText($html);
        $html = TextAnalyzer::deleteEverythingExceptCharacters(TextAnalyzer::clearHTMLFromLinks($html));

        $passages = '';
        if ($searchPassages) {
            $passages = self::searchPassages($sourceHtml);
            $passagesArray = explode(' ', $passages);
            $htmlSpaced = ' ' . $html . ' ';
            foreach ($passagesArray as $item) {
                if ($item === '') {
                    continue;
                }
                $search = ' ' . $item . ' ';
                $pos = strpos($htmlSpaced, $search);
                if ($pos !== false) {
                    $htmlSpaced = substr_replace($htmlSpaced, ' ', $pos, strlen($search));
                }
            }
            $html = trim($htmlSpaced);
        }

        if (($request['conjunctionsPrepositionsPronouns'] ?? '') === 'false') {
            $html = TextAnalyzer::removeConjunctionsPrepositionsPronouns($html);
            $linkText = TextAnalyzer::removeConjunctionsPrepositionsPronouns($linkText);
            $hiddenText = TextAnalyzer::removeConjunctionsPrepositionsPronouns($hiddenText);
        }

        if (self::shouldApplyExcludedWordsList($request)) {
            $listWords = (string) ($request['listWords'] ?? '');
            $html = TextAnalyzer::removeWords($listWords, $html);
            $linkText = TextAnalyzer::removeWords($listWords, $linkText);
            $hiddenText = TextAnalyzer::removeWords($listWords, $hiddenText);
        }

        // Мин. длина слова из настроек, но служебные слова для TLPs не режем.
        $minLen = (int) ($request['separator'] ?? 0);
        if ($minLen > 0) {
            $html = self::filterTextByMinLengthKeepStopWords($html, $minLen);
            $linkText = self::filterTextByMinLengthKeepStopWords($linkText, $minLen);
            $hiddenText = self::filterTextByMinLengthKeepStopWords($hiddenText, $minLen);
        }

        return [
            'html' => trim($html),
            'linkText' => trim($linkText),
            'hiddenText' => trim($hiddenText),
            'passages' => trim($passages),
        ];
    }

    public function searchPhrases(): array
    {
        return RelevancePhraseNgrams::candidatePhrases($this->sites);
    }

    public function calculateDensity()
    {
        foreach ($this->sites as $keyPage => $page) {
            $allText = Relevance::concatenation([$page['html'], $page['linkText'], $page['hiddenText']]);

            $this->sites[$keyPage]['density'] = $this->calculateDensityPoints($allText);
        }
    }

    public function calculateDensityPoints($text): array
    {
        $result = [];
        $array = explode(' ', $text);
        $array = array_count_values($array);
        $densityMain = 0;
        $testMainIterator = 0;
        foreach ($this->wordForms as $wordForm) {
            if (empty($wordForm['total']) || !is_array($wordForm['total'])) {
                continue;
            }

            $countRepeatInPage = 0;
            foreach ($wordForm as $word => $form) {
                if ($word == 'total') {
                    continue;
                }
                if (array_key_exists($word, $array)) {
                    foreach ($wordForm as $w => $info) {
                        if ($w == 'total') {
                            continue;
                        }
                        $countRepeatInPage += $array[$w] ?? 0;
                    }

                    $avg = (float) ($wordForm['total']['avgInTotalCompetitors'] ?? 0);
                    $points = $avg > 0 ? min($countRepeatInPage / ($avg / 100), 100) : 0;
                    $densityMain += $points;

                    break;
                }
            }
            $testMainIterator++;
        }

        $result['densityMain'] = min(round($densityMain), 100);
        $result['densityMainPercent'] = round($densityMain / 1000);

        return $result;
    }

    public function saveResults()
    {
        $saveObject = [];
        foreach ($this->sites as $key => $site) {
            if (!array_key_exists('exp', $this->sites[$key])) {
                unset($this->sites[$key]['html']);
                unset($this->sites[$key]['linkText']);
                unset($this->sites[$key]['hiddenText']);
                $this->sites[$key]['defaultHtml'] = base64_encode(gzcompress($this->sites[$key]['defaultHtml'], 9));

                $saveObject[$key] = $this->sites[$key];
            }
        }

        if (!$this->queue) {
            $this->params['sites'] = json_encode($saveObject);
            $this->params->save();
        }
    }

    public function saveHistory($historyId)
    {
        $this->saveResults();
        $this->saveStatistic();

        $time = Carbon::now()->toDateTimeString();
        $link = parse_url($this->params['main_page_link']);

        $main = ProjectRelevanceHistory::createOrUpdate($link['host'], $time, $this->userId);

        foreach ($this->sites as $site) {
            if ($site['mainPage']) {
                $stat = [
                    'mainPoints' => $site['mainPoints'],
                    'coverage' => $site['coverage'],
                    'coverageTf' => $site['coverageTf'],
                    'width' => $site['width'],
                    'density' => $site['density']['densityMainPercent'],
                    'position' => $site['position']
                ];

                $id = RelevanceHistory::createOrUpdate(
                    $this->phrase,
                    $this->params['main_page_link'],
                    $this->request,
                    $stat,
                    $time,
                    $main,
                    true,
                    $historyId,
                    base64_encode(gzcompress($this->params['html_main_page'], 9)),
                    json_encode($this->sites)
                );

                $this->saveHistoryResult($id);

                ProjectRelevanceHistory::calculateInfo($main);
            }
        }

        // Старые заглушки ожидания (position/points/coverage/density = 0).
        // Раньше был DELETE с html_main_page (longtext) без нормального индекса —
        // минуты на запрос и локи на всю таблицу. Сначала PK, потом узкий WHERE без longtext.
        $this->deleteRelevanceHistoryStubs($historyId);

        // 100% только после записи result — иначе API отдаёт history без TLP/облаков
        RelevanceProgress::editProgress(100, $this->request);
    }

    /**
     * Удаляет пустые заготовки relevance_history после успешного сохранения результата.
     *
     * @param int|false|null $historyId
     */
    private function deleteRelevanceHistoryStubs($historyId): void
    {
        if ($historyId !== false && (int) $historyId > 0) {
            RelevanceHistory::whereKey((int) $historyId)
                ->where('position', 0)
                ->where('points', 0)
                ->delete();
        }

        $phrase = (string) ($this->request['phrase'] ?? $this->phrase ?? '');
        $link = (string) ($this->request['link'] ?? '');
        if ($phrase === '' || $link === '' || ! $this->userId) {
            return;
        }

        RelevanceHistory::where('user_id', (int) $this->userId)
            ->where('phrase', $phrase)
            ->where('main_link', $link)
            ->where('position', 0)
            ->where('points', 0)
            ->where('coverage', 0)
            ->where('density', 0)
            ->delete();
    }

    public function saveHistoryResult($id)
    {
        $result = RelevanceHistoryResult::firstOrNew(['project_id' => $id]);

        $result->clouds_competitors = base64_encode(gzcompress(json_encode([
            'totalTf' => json_encode($this->competitorsCloud['totalTf']),
            'textTf' => json_encode($this->competitorsCloud['textTf']),
            'linkTf' => json_encode($this->competitorsCloud['linkTf']),

            'textAndLinks' => json_encode($this->competitorsTextAndLinksCloud),
            'links' => json_encode($this->competitorsLinksCloud),
            'text' => json_encode($this->competitorsTextCloud),
        ]), 9));


        $result->clouds_main_page = base64_encode(gzcompress(json_encode([
            'totalTf' => json_encode($this->mainPage['totalTf']),
            'textTf' => json_encode($this->mainPage['textTf']),
            'linkTf' => json_encode($this->mainPage['linkTf']),
            'textWithLinks' => json_encode($this->mainPage['textWithLinks']),
            'links' => json_encode($this->mainPage['links']),
            'text' => json_encode($this->mainPage['text']),
        ]), 9));

        $result->avg = base64_encode(gzcompress(json_encode([
            'countWords' => $this->countWordsForTextAvg / max(1, $this->countSitesForTextAvg),
            'countSymbols' => $this->countSymbolsForTextAvg / max(1, $this->countSitesForTextAvg),
        ]), 9));

        $corpusZones = $this->hybridCorpusZoneStats();

        $result->main_page = base64_encode(gzcompress(json_encode([
            'countWords' => $this->countWordsInMyPage,
            'countSymbols' => $this->countSymbolsInMyPage,
            'competitorCorpusWords' => $corpusZones['competitorCorpusWords'],
            'competitorTextWords' => $corpusZones['competitorTextWords'],
            'competitorLinkWords' => $corpusZones['competitorLinkWords'],
            'mainPageTextWords' => $corpusZones['mainPageTextWords'],
            'mainPageLinkWords' => $corpusZones['mainPageLinkWords'],
            'avgCompetitorDocWords' => $corpusZones['avgCompetitorDocWords'],
        ]), 9));

        $result->average_values = json_encode($this->avg);
        $result->unigram_table = base64_encode(gzcompress(json_encode($this->wordForms), 9));
        $result->sites = base64_encode(gzcompress(json_encode($this->sites), 9));
        $result->tf_comp_clouds = base64_encode(gzcompress(json_encode($this->tfCompClouds), 9));
        $result->phrases = base64_encode(gzcompress(json_encode($this->phrases), 9));
        $result->avg_coverage_percent = base64_encode(gzcompress(json_encode($this->avgCoveragePercent), 9));
        $result->recommendations = base64_encode(gzcompress(json_encode($this->recommendations), 9));
        $result->hash = $this->scanHash;

        $result->compressed = true;
        $result->save();
    }

    public function analysisByPhrase($request, $exp)
    {
        RelevanceProgress::editProgress(10, $request);
        $engine = strtolower((string) ($request['searchEngine'] ?? 'yandex')) === 'google' ? 'google' : 'yandex';
        $depth = max(10, (int) ($request['count'] ?? 10));
        $xmlResponse = SimplifiedXmlFacade::fetchSerpUrls(
            (string) ($request['region'] ?? ''),
            (string) ($request['phrase'] ?? ''),
            $engine,
            $depth
        );

        $this->removeIgnoredDomains($request, $xmlResponse, $exp);
        $this->parseSites($xmlResponse);
    }

    public function analysisByList($request)
    {
        RelevanceProgress::editProgress(10, $request);
        $this->prepareDomains($request['siteList']);
        $this->parseSites(false, true);
    }

    public function prepareDomains($siteList)
    {
        $sitesList = str_replace("\r\n", "\n", $siteList);
        $sitesList = explode("\n", $sitesList);

        foreach ($sitesList as $item) {
            $this->domains[] = [
                'item' => str_replace('www.', '', mb_strtolower(trim($item))),
                'ignored' => false,
                'position' => count($this->domains) + 1
            ];
        }
    }

    public function saveStatistic()
    {
        $toDay = RelevanceStatistics::firstOrNew(['date' => Carbon::now()->toDateString()]);
        if ($toDay->id) {
            $toDay->count_checks += 1;
        } else {
            $toDay->count_checks = 1;
        }
        $toDay->save();

        RelevanceUniquePages::firstOrCreate(['name' => Str::lower($this->params['main_page_link'])]);

        $mainUrl = parse_url($this->params['main_page_link']);
        RelevanceUniqueDomains::firstOrCreate(['name' => Str::lower($mainUrl['host'])]);

        foreach ($this->sites as $url => $item) {
            RelevanceAllUniquePages::firstOrCreate(['name' => Str::lower($url)]);

            $link = parse_url($url);
            RelevanceAllUniqueDomains::firstOrCreate(['name' => Str::lower($link['host'])]);
        }
    }

    public function calculateAvg()
    {
        // Всегда с нуля: иначе при «Повторный анализ посадочной» hydrateFromStoredResult
        // подставляет старые average_values, а calculate() их суммирует → 99+99≈196.
        $this->avg = [];

        $coverage = $coverageTf = $density = $width = $points = $countSymbols = [];
        foreach ($this->sites as $site) {
            $coverage[] = $site['coverage'];
            $coverageTf[] = $site['coverageTf'];
            $density[] = $site['density']['densityMainPercent'];
            $width[] = $site['width'];
            $points[] = $site['mainPoints'];
            $countSymbols[] = $site['countSymbols'];
        }

        rsort($coverage);
        rsort($coverageTf);
        rsort($density);
        rsort($width);
        rsort($points);
        rsort($countSymbols);

        $n = min(5, count($coverage));
        if ($n <= 0) {
            return;
        }
        for ($i = 0; $i < $n; $i++) {
            $this->calculate('coverage', $coverage[$i] / $n);
            $this->calculate('coverageTf', $coverageTf[$i] / $n);
            $this->calculate('densityPercent', $density[$i] / $n);
            $this->calculate('width', $width[$i] / $n);
            $this->calculate('points', $points[$i] / $n);
            $this->calculate('countSymbols', $countSymbols[$i] / $n);
        }
    }

    public function calculate($key, $elem)
    {
        if (isset($this->avg[$key])) {
            $this->avg[$key] += $elem;
        } else {
            $this->avg[$key] = $elem;
        }
    }

    public function saveError($exception)
    {
        Log::debug('Relevance Error', [
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'message' => $exception->getMessage(),
        ]);

        $toDay = RelevanceStatistics::firstOrNew(['date' => date('Y-m-d')]);
        $toDay->increment('count_fails');
        $toDay->save();

        UsersJobs::where('user_id', '=', $this->params['user_id'])->decrement('count_jobs');
        RelevanceProgress::where('hash', $this->scanHash)->update(['error' => 1]);

        // Integration API: в progress.error только tinyint, текст кладём в analysis.
        try {
            $public = self::publicIntegrationFailureCode($exception);
            Log::warning('Relevance integration analysis failed', [
                'hash' => $this->scanHash,
                'public' => $public,
                'message' => $exception->getMessage(),
            ]);
            IntegrationAnalysis::where('progress_hash', $this->scanHash)
                ->whereIn('status', [
                    IntegrationAnalysis::STATUS_QUEUED,
                    IntegrationAnalysis::STATUS_RUNNING,
                ])
                ->update([
                    'status' => IntegrationAnalysis::STATUS_FAILED,
                    'error' => $public,
                ]);
        } catch (\Throwable $e) {
            // не критично для UI-сканов без integration_analyses
        }
    }

    /**
     * Стабильный код ошибки для магазина (без путей/SQL/hostnames).
     */
    public static function publicIntegrationFailureCode($exception): string
    {
        $msg = '';
        if (is_object($exception) && method_exists($exception, 'getMessage')) {
            $msg = trim((string) $exception->getMessage());
        } elseif (is_string($exception)) {
            $msg = trim($exception);
        }
        $lower = mb_strtolower($msg);
        if ($msg === '') {
            return 'analysis_failed';
        }
        if (preg_match('/^fetch_(timeout|empty_html|curl|http_\d{3})$/', $msg)) {
            return $msg;
        }
        if (strpos($lower, 'fetch') !== false
            || strpos($lower, 'curl') !== false
            || strpos($lower, 'empty html') !== false
            || strpos($lower, 'не удалось получить') !== false
            || strpos($lower, 'timeout') !== false
            || strpos($lower, 'timed out') !== false
        ) {
            return 'fetch_failed';
        }
        if (strpos($lower, 'serp') !== false
            || strpos($lower, 'xml') !== false
            || strpos($lower, 'выдач') !== false
        ) {
            return 'serp_failed';
        }
        if (strpos($lower, 'limit') !== false || strpos($lower, 'баланс') !== false) {
            return 'limit_exhausted';
        }
        return 'analysis_failed';
    }

    /**
     * Колонки relevance_history_result для частичного get-details-history.
     * Не тянем longtext sites/clouds, пока они не нужны.
     *
     * @return string[]|null null = все колонки
     */
    public static function historyResultColumnsForPart(string $part): ?array
    {
        $base = ['id', 'project_id', 'cleaning', 'compressed', 'updated_at', 'created_at'];

        switch ($part) {
            case 'meta':
                return array_merge($base, [
                    'avg',
                    'main_page',
                ]);
            case 'tables':
                return array_merge($base, [
                    'avg',
                    'main_page',
                    'unigram_table',
                    'phrases',
                    'clouds_competitors',
                    'clouds_main_page',
                    'tf_comp_clouds',
                    'recommendations',
                    'avg_coverage_percent',
                ]);
            case 'sites':
                return array_merge($base, [
                    'sites',
                    'avg_coverage_percent',
                    'average_values',
                ]);
            default:
                return null;
        }
    }

    /**
     * @param mixed $history
     * @param string $part full|meta|tables|sites
     * @return array|null
     */
    public static function uncompress($history, string $part = 'full')
    {
        if (!isset($history)) {
            return null;
        }

        if (is_string($history)) {
            $history = json_decode($history, true);
        } elseif ($history instanceof \Illuminate\Database\Eloquent\Model) {
            $history = $history->toArray();
        } elseif (is_object($history)) {
            $history = json_decode(json_encode($history), true);
        }

        if (!is_array($history)) {
            return null;
        }

        if (!in_array($part, ['full', 'meta', 'tables', 'sites'], true)) {
            $part = 'full';
        }

        $wantMeta = ($part === 'full' || $part === 'meta');
        $wantTables = ($part === 'full' || $part === 'tables');
        $wantSites = ($part === 'full' || $part === 'sites');
        // tables enrich: avg/main_page + оценка числа документов без longtext sites
        $wantAvgMain = ($wantMeta || $wantTables);
        $hasSitesColumn = array_key_exists('sites', $history) && $history['sites'] !== null && $history['sites'] !== '';

        if (!empty($history['cleaning'])) {
            $data = [
                'history_id' => $history['id'] ?? null,
                'cleaning' => true,
            ];
            if ($wantSites && $hasSitesColumn) {
                $data['sites'] = self::decodeGzJsonField($history['sites']);
            }
            if ($wantSites || $wantMeta) {
                if (array_key_exists('avg_coverage_percent', $history)) {
                    $data['avg_coverage_percent'] = self::decodeGzJsonField($history['avg_coverage_percent'] ?? null);
                }
                if (array_key_exists('average_values', $history)) {
                    $data['average_values'] = self::decodeJsonField($history['average_values'] ?? null);
                }
            }

            return $data;
        }

        $data = [
            'history_id' => $history['id'] ?? null,
            'cleaning' => false,
        ];

        if ($wantAvgMain) {
            $avg = self::decodeGzJsonField($history['avg'] ?? null) ?: [];
            $main_page = self::decodeGzJsonField($history['main_page'] ?? null) ?: [];
            $data['avg'] = [
                'countWords' => self::decodeJsonField($avg['countWords'] ?? null),
                'countSymbols' => self::decodeJsonField($avg['countSymbols'] ?? null),
            ];
            $data['main_page'] = [
                'countWords' => self::decodeJsonField($main_page['countWords'] ?? null),
                'countSymbols' => self::decodeJsonField($main_page['countSymbols'] ?? null),
            ];
            // доп. поля main_page (corpus sizes) — если лежали рядом
            foreach (['mainPageTextWords', 'mainPageLinkWords', 'competitorTextWords', 'competitorLinkWords', 'competitorCorpusWords', 'avgCompetitorDocWords'] as $extraKey) {
                if (isset($main_page[$extraKey])) {
                    $data['main_page'][$extraKey] = $main_page[$extraKey];
                }
            }
        }

        if ($wantTables && array_key_exists('recommendations', $history)) {
            $data['recommendations'] = self::decodeGzJsonField($history['recommendations'] ?? null) ?: [];
        }

        if (($wantSites || $wantTables) && array_key_exists('avg_coverage_percent', $history)) {
            $data['avg_coverage_percent'] = self::decodeGzJsonField($history['avg_coverage_percent'] ?? null);
        }
        if ($wantSites && array_key_exists('average_values', $history)) {
            $data['average_values'] = self::decodeJsonField($history['average_values'] ?? null);
        }

        if ($wantTables) {
            $clouds_competitors = self::decodeGzJsonField($history['clouds_competitors'] ?? null) ?: [];
            $clouds_main_page = self::decodeGzJsonField($history['clouds_main_page'] ?? null) ?: [];
            $data['clouds_competitors'] = [
                'totalTf' => self::decodeJsonField($clouds_competitors['totalTf'] ?? null),
                'textTf' => self::decodeJsonField($clouds_competitors['textTf'] ?? null),
                'linkTf' => self::decodeJsonField($clouds_competitors['linkTf'] ?? null),
                'textAndLinks' => self::decodeJsonField($clouds_competitors['textAndLinks'] ?? null),
                'links' => self::decodeJsonField($clouds_competitors['links'] ?? null),
                'text' => self::decodeJsonField($clouds_competitors['text'] ?? null),
            ];
            $data['clouds_main_page'] = [
                'totalTf' => self::decodeJsonField($clouds_main_page['totalTf'] ?? null),
                'textTf' => self::decodeJsonField($clouds_main_page['textTf'] ?? null),
                'linkTf' => self::decodeJsonField($clouds_main_page['linkTf'] ?? null),
                'textWithLinks' => self::decodeJsonField($clouds_main_page['textWithLinks'] ?? null),
                'links' => self::decodeJsonField($clouds_main_page['links'] ?? null),
                'text' => self::decodeJsonField($clouds_main_page['text'] ?? null),
            ];
            $data['unigram_table'] = self::decodeGzJsonField($history['unigram_table'] ?? null) ?: [];
            $data['phrases'] = self::decodeGzJsonField($history['phrases'] ?? null) ?: [];
            $data['tf_comp_clouds'] = self::decodeGzJsonField($history['tf_comp_clouds'] ?? null);
        }

        if ($wantSites && $hasSitesColumn) {
            $data['sites'] = self::decodeGzJsonField($history['sites']);
        }

        // Для tables без sites: stub-сайты по avg_coverage, чтобы BM25/IDF не считались от documentCount=1
        $stubbedSites = false;
        $sitesLoadedForPhraseRebuild = false;
        if ($wantTables && empty($data['sites']) && !empty($data['avg_coverage_percent']) && is_array($data['avg_coverage_percent'])) {
            $n = count($data['avg_coverage_percent']);
            if ($n > 0) {
                $data['sites'] = array_fill(0, $n, ['ignored' => false]);
                $stubbedSites = true;
            }
        }

        if ($wantTables) {
            self::recalculateStoredTfidf($data);
            self::ensureCloudTfidfScoresBeforeRemap($data);
        }

        $historyRequest = null;
        $historyRow = null;
        if (($wantTables || $wantMeta) && !empty($history['project_id'])) {
            $historyRow = RelevanceHistory::find($history['project_id']);
            if ($historyRow && !empty($historyRow->request)) {
                $historyRequest = json_decode($historyRow->request, true);
            }
        }
        if ($wantTables && is_array($historyRequest)) {
            self::filterStoredDetailsExcludedWords($data, $historyRequest);
        }

        // Для пересборки TLPs со служебными словами / краёв нужны реальные sites (не stub).
        if ($wantTables && $stubbedSites
            && (
                self::shouldRebuildPhrasesToKeepStopWords($data['phrases'] ?? null, $historyRequest)
                || self::shouldRebuildPhrasesToFixStopWordEdges($data['phrases'] ?? null)
                || self::shouldRebuildPhrasesMissingStopConnectors($data['phrases'] ?? null, $historyRequest)
                || self::shouldRebuildPhrasesToSurfaceForms($data['phrases'] ?? null)
            )
            && !empty($history['id'])
        ) {
            $sitesColumn = RelevanceHistoryResult::where('id', (int) $history['id'])->value('sites');
            $realSites = self::decodeGzJsonField($sitesColumn);
            if (is_array($realSites) && $realSites !== []) {
                $data['sites'] = $realSites;
                $stubbedSites = false;
                $sitesLoadedForPhraseRebuild = true;
            }
        }

        if ($wantTables && !$stubbedSites && !empty($data['sites']) && is_array($data['sites'])) {
            $storedPhrases = $data['phrases'] ?? null;
            $shouldRebuildPhrases = self::shouldRebuildStoredPhrases($storedPhrases)
                || self::shouldRebuildPhrasesToKeepStopWords($storedPhrases, $historyRequest)
                || self::shouldRebuildPhrasesToFixStopWordEdges($storedPhrases)
                || self::shouldRebuildPhrasesMissingStopConnectors($storedPhrases, $historyRequest)
                || self::shouldRebuildPhrasesToSurfaceForms($storedPhrases);

            if ($shouldRebuildPhrases) {
                $sitesForPhrases = $data['sites'];
                $mainPageRawHtml = null;
                if ($historyRow && !empty($historyRow->html_main_page)) {
                    $mainPageRawHtml = self::decodeStoredSiteHtml((string) $historyRow->html_main_page);
                }
                // TLPs всегда со служебными словами (предлоги/союзы), даже если в анализе их вырезали.
                $requestForPhrases = is_array($historyRequest) ? $historyRequest : [];
                $requestForPhrases['conjunctionsPrepositionsPronouns'] = 'true';
                self::hydrateStoredSitesTextZones($sitesForPhrases, $requestForPhrases, $mainPageRawHtml);

                $mainPageSite = self::mainPageFromSites($sitesForPhrases);
                $corpusZones = HybridRelevanceMetrics::corpusZoneStatsFromData($data);
                $data['phrases'] = self::buildPhrasesTableFromSites(
                    $sitesForPhrases,
                    $mainPageSite,
                    $corpusZones,
                    $data['unigram_table'] ?? null
                );
                if (is_array($historyRequest)) {
                    $data['phrases'] = TextAnalyzer::filterExcludedFromPhrases(
                        $data['phrases'],
                        (string) ($historyRequest['listWords'] ?? '')
                    );
                }

                if (!empty($history['project_id']) && is_array($data['phrases'])) {
                    try {
                        RelevanceHistoryResult::where('project_id', (int) $history['project_id'])
                            ->update([
                                'phrases' => base64_encode(gzcompress(json_encode($data['phrases']), 9)),
                            ]);
                    } catch (\Throwable $e) {
                        Log::warning('relevance.phrases.persist_rebuild_failed', [
                            'project_id' => (int) $history['project_id'],
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            } else {
                self::enrichPhrasesHybridMetrics($data);
            }
        } elseif ($wantTables && !empty($data['phrases']) && is_array($data['phrases'])) {
            self::enrichPhrasesHybridMetrics($data);
        }

        if ($wantTables) {
            self::enrichUnigramHybridMetrics($data);
            self::applyHybridTfCloudsFromUnigram($data);
            self::applyHybridTfCompCloudsFromUnigram($data);
            if (is_array($historyRequest)) {
                $excludeLookup = self::excludedWordsLookup($historyRequest);
                if ($excludeLookup && !empty($data['tf_comp_clouds']) && is_array($data['tf_comp_clouds'])) {
                    foreach ($data['tf_comp_clouds'] as $site => $cloud) {
                        $data['tf_comp_clouds'][$site] = self::filterCloudPayload($cloud, $excludeLookup);
                    }
                }
            }
        }

        if ($stubbedSites || $sitesLoadedForPhraseRebuild) {
            unset($data['sites']);
        }

        return $data;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function decodeGzJsonField($value)
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value)) {
            return null;
        }
        $raw = @gzuncompress(base64_decode($value, true) ?: '');
        if ($raw === false || $raw === '') {
            return null;
        }

        return json_decode($raw, true);
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function decodeJsonField($value)
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value)) {
            return $value;
        }

        return json_decode($value, true);
    }

    public static function enrichPhrasesHybridMetrics(array &$data): void
    {
        if (empty($data['phrases']) || !is_array($data['phrases'])) {
            return;
        }

        RelevancePhraseNgrams::configureLemmaContext($data['unigram_table'] ?? null);

        try {
            self::enrichPhrasesHybridMetricsWithLemmaContext($data);
        } finally {
            RelevancePhraseNgrams::resetLemmaContext();
        }
    }

    private static function enrichPhrasesHybridMetricsWithLemmaContext(array &$data): void
    {
        $corpusZones = HybridRelevanceMetrics::corpusZoneStatsFromData($data);

        foreach ($data['phrases'] as &$phrase) {
            if (!is_array($phrase)) {
                continue;
            }

            HybridRelevanceMetrics::applyTableTfidfToWordStats($phrase, $corpusZones);
            HybridRelevanceMetrics::applyTableBm25ToWordStats($phrase, $corpusZones);
        }
        unset($phrase);

        $data['phrases'] = RelevancePhraseNgrams::filterQualityPhrases(
            $data['phrases'],
            $data['unigram_table'] ?? null
        );
        $data['phrases'] = RelevancePhraseNgrams::deduplicatePermutedPhrases($data['phrases']);
        $data['phrases'] = RelevancePhraseNgrams::deduplicateOverlappingPhrases($data['phrases']);

        $data['phrases'] = collect($data['phrases'])
            ->sortByDesc(static function (array $row, string $phrase) {
                return [
                    (float) ($row['tfidfTop'] ?? $row['score'] ?? 0),
                    (float) ($row['bm25Top'] ?? 0),
                    RelevancePhraseNgrams::phraseLengthScore(RelevancePhraseNgrams::phraseTokens($phrase)),
                    (int) ($row['numberOccurrences'] ?? 0),
                ];
            })
            ->take(600)
            ->all();
    }

    /**
     * @param array<string, array<string, mixed>>|null $phrases
     */
    public static function shouldRebuildStoredPhrases(?array $phrases): bool
    {
        if (!is_array($phrases) || $phrases === []) {
            return true;
        }

        if (count($phrases) > 600) {
            return true;
        }

        $singleSite = 0;
        $total = 0;
        foreach ($phrases as $row) {
            if (!is_array($row)) {
                continue;
            }

            $total++;
            if ((int) ($row['numberOccurrences'] ?? 0) < 2) {
                $singleSite++;
            }
        }

        if ($total > 0 && $singleSite > (int) floor($total / 2)) {
            return true;
        }

        // Нет tfidfTop у старых снимков — дообогащаем enrichPhrasesHybridMetrics (~мс),
        // а не полной пересборкой через hydrate HTML/morphy (~десятки секунд).
        return false;
    }

    /**
     * Старые TLPs собраны после вырезания предлогов — пересобрать со служебными словами.
     *
     * @param array<string, array<string, mixed>>|null $phrases
     * @param array<string, mixed>|null $historyRequest
     */
    public static function shouldRebuildPhrasesToKeepStopWords(?array $phrases, ?array $historyRequest): bool
    {
        if (!is_array($phrases) || $phrases === []) {
            return false;
        }

        // Если в анализе служебные слова уже учитывались — пересобирать не нужно.
        if (is_array($historyRequest)
            && ($historyRequest['conjunctionsPrepositionsPronouns'] ?? '') !== 'false'
            && ($historyRequest['conjunctionsPrepositionsPronouns'] ?? '') !== false
            && ($historyRequest['conjunctionsPrepositionsPronouns'] ?? '') !== '0'
            && ($historyRequest['conjunctionsPrepositionsPronouns'] ?? '') !== 0
        ) {
            return false;
        }

        $checked = 0;
        foreach ($phrases as $phrase => $row) {
            if (!is_string($phrase) || $phrase === '') {
                continue;
            }
            $tokens = preg_split('/\s+/u', trim($phrase), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($tokens as $token) {
                if (TextAnalyzerStopWords::isPhraseStopWord((string) $token)) {
                    return false;
                }
            }
            $checked++;
            if ($checked >= 40) {
                break;
            }
        }

        return $checked > 0;
    }

    /**
     * TLPs со служебными словами на краях («увеличение для») — мусор, пересобрать.
     *
     * @param array<string, array<string, mixed>>|null $phrases
     */
    public static function shouldRebuildPhrasesToFixStopWordEdges(?array $phrases): bool
    {
        if (!is_array($phrases) || $phrases === []) {
            return false;
        }

        $checked = 0;
        foreach ($phrases as $phrase => $row) {
            if (!is_string($phrase) || $phrase === '') {
                continue;
            }
            $tokens = preg_split('/\s+/u', trim($phrase), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($tokens === []) {
                continue;
            }
            if (!RelevancePhraseNgrams::isWellFormedPhraseTokens($tokens)) {
                return true;
            }
            $checked++;
            if ($checked >= 60) {
                break;
            }
        }

        return false;
    }

    /**
     * В анализе вырезали союзы/предлоги, а в TLPs почти нет связок вида «X для Y» —
     * пересобрать (часто после separateText коротких предлогов не осталось).
     *
     * @param array<string, array<string, mixed>>|null $phrases
     * @param array<string, mixed>|null $historyRequest
     */
    public static function shouldRebuildPhrasesMissingStopConnectors(?array $phrases, ?array $historyRequest): bool
    {
        if (!is_array($phrases) || $phrases === []) {
            return false;
        }

        $excludedStops = is_array($historyRequest)
            && (
                ($historyRequest['conjunctionsPrepositionsPronouns'] ?? '') === 'false'
                || ($historyRequest['conjunctionsPrepositionsPronouns'] ?? '') === false
                || ($historyRequest['conjunctionsPrepositionsPronouns'] ?? '') === '0'
                || ($historyRequest['conjunctionsPrepositionsPronouns'] ?? '') === 0
            );
        if (!$excludedStops) {
            return false;
        }

        $checked = 0;
        $withInternalStop = 0;
        foreach ($phrases as $phrase => $row) {
            if (!is_string($phrase) || $phrase === '') {
                continue;
            }
            $tokens = preg_split('/\s+/u', trim($phrase), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (!RelevancePhraseNgrams::isWellFormedPhraseTokens($tokens)) {
                $checked++;
                continue;
            }
            $n = count($tokens);
            for ($i = 1; $i < $n - 1; $i++) {
                if (TextAnalyzerStopWords::isPhraseStopWord((string) $tokens[$i])) {
                    $withInternalStop++;
                    break;
                }
            }
            $checked++;
            if ($checked >= 80) {
                break;
            }
        }

        // Меньше ~5% нормальных фраз со связкой — похоже на «предлоги вырезаны».
        return $checked >= 20 && $withInternalStop < max(2, (int) floor($checked * 0.05));
    }

    /**
     * Старые TLPs полностью лемматизированы («для диагностика» вместо «для диагностики») —
     * пересобрать с сохранением словоформ.
     *
     * @param array<string, array<string, mixed>>|null $phrases
     */
    public static function shouldRebuildPhrasesToSurfaceForms(?array $phrases): bool
    {
        if (!is_array($phrases) || $phrases === []) {
            return false;
        }

        $afterPrep = 0;
        $looksLemmatized = 0;
        $looksInflected = 0;

        foreach ($phrases as $phrase => $row) {
            if (!is_string($phrase) || $phrase === '') {
                continue;
            }
            if (!preg_match_all('/\b(для|без|от|из|около|вместо)\s+([а-яё]+)/u', mb_strtolower($phrase, 'UTF-8'), $matches, PREG_SET_ORDER)) {
                continue;
            }
            foreach ($matches as $m) {
                $word = $m[2];
                if (TextAnalyzerStopWords::isPhraseStopWord($word)) {
                    continue;
                }
                $afterPrep++;
                // Род.п. после «для/без/от/из» часто на -и/-ы; лемма чаще именительный -а/-я/-о/-е или голый корень.
                if (preg_match('/[иы]$/u', $word)) {
                    $looksInflected++;
                } elseif (preg_match('/[аяоеь]$/u', $word) || !preg_match('/[аеёиоуыэюя]$/u', $word)) {
                    $looksLemmatized++;
                }
            }
            if ($afterPrep >= 12) {
                break;
            }
        }

        return $afterPrep >= 3 && $looksInflected === 0 && $looksLemmatized >= 2;
    }

    /**
     * @param array<string, array<string, mixed>> $sites
     * @return array<string, mixed>
     */
    public static function mainPageFromSites(array $sites): array
    {
        foreach ($sites as $page) {
            if (!empty($page['mainPage']) && is_array($page)) {
                return $page;
            }
        }

        return [];
    }

    /**
     * Пересчёт IDF/score для сохранённых результатов (fix: countNotIgnoredSites был 0 при первичном расчёте).
     */
    public static function recalculateStoredTfidf(array &$data): void
    {
        if (empty($data['sites']) || !is_array($data['sites'])) {
            return;
        }

        $documentCount = self::competitorDocumentCountFromSites($data['sites']);

        if (!empty($data['unigram_table']) && is_array($data['unigram_table'])) {
            foreach ($data['unigram_table'] as &$wordForm) {
                foreach ($wordForm as $wordKey => &$word) {
                    if ($wordKey === 'total' || !is_array($word)) {
                        continue;
                    }

                    $documentFrequency = max(1, (int) ($word['numberOccurrences'] ?? 1));
                    $tf = (float) ($word['tf'] ?? 0);
                    $word['idf'] = TfidfMetrics::inverseDocumentFrequency($documentCount, $documentFrequency);
                    $word['score'] = TfidfMetrics::score($tf, $word['idf']);
                }
                unset($word);

                if (!isset($wordForm['total']) || !is_array($wordForm['total'])) {
                    continue;
                }

                $documentFrequency = max(1, (int) count($wordForm['total']['occurrences'] ?? []));
                $tf = (float) ($wordForm['total']['tf'] ?? 0);
                $wordForm['total']['numberOccurrences'] = $documentFrequency;
                $wordForm['total']['idf'] = TfidfMetrics::inverseDocumentFrequency($documentCount, $documentFrequency);
                $wordForm['total']['score'] = TfidfMetrics::score($tf, $wordForm['total']['idf']);
            }
            unset($wordForm);
        }

        if (!empty($data['phrases']) && is_array($data['phrases'])) {
            foreach ($data['phrases'] as &$phrase) {
                if (!is_array($phrase)) {
                    continue;
                }

                $documentFrequency = max(1, (int) ($phrase['numberOccurrences'] ?? 1));
                $tf = (float) ($phrase['tf'] ?? 0);
                $phrase['idf'] = TfidfMetrics::inverseDocumentFrequency($documentCount, $documentFrequency);
                $phrase['score'] = TfidfMetrics::score($tf, $phrase['idf']);
            }
            unset($phrase);
        }
    }

    public static function enrichUnigramHybridMetrics(array &$data): void
    {
        if (empty($data['unigram_table']) || !is_array($data['unigram_table'])) {
            return;
        }

        $corpusZones = HybridRelevanceMetrics::corpusZoneStatsFromData($data);

        foreach ($data['unigram_table'] as &$wordForm) {
            foreach ($wordForm as $wordKey => &$word) {
                if ($wordKey === 'total' || !is_array($word)) {
                    continue;
                }

                HybridRelevanceMetrics::applyTableTfidfToWordStats($word, $corpusZones);
                HybridRelevanceMetrics::applyTableBm25ToWordStats($word, $corpusZones);
            }
            unset($word);

            if (!isset($wordForm['total']) || !is_array($wordForm['total'])) {
                continue;
            }

            HybridRelevanceMetrics::applyTableTfidfToWordStats($wordForm['total'], $corpusZones);
            HybridRelevanceMetrics::applyTableBm25ToWordStats($wordForm['total'], $corpusZones);
        }
        unset($wordForm);

        // Как в Redbox: заголовок группы — форма с наибольшим TF/TF-IDF, не словарная лемма.
        $data['unigram_table'] = self::relabelWordFormGroupsByHeaviestSurface($data['unigram_table']);
    }

    private function hybridCorpusStats(): array
    {
        return $this->hybridCorpusZoneStats();
    }

    private function hybridCorpusZoneStats(): array
    {
        $mainPageText = trim(($this->mainPage['html'] ?? '') . ' ' . ($this->mainPage['hiddenText'] ?? ''));
        $mainPageLink = trim(strip_tags($this->mainPage['linkText'] ?? ''));

        $mainZones = [
            'mainPageWords' => max(1, (int) $this->countWordsInMyPage),
            'mainPageTextWords' => max(1, HybridRelevanceMetrics::countWordsInText($mainPageText)),
            'mainPageLinkWords' => max(1, HybridRelevanceMetrics::countWordsInText($mainPageLink)),
        ];

        if (is_array($this->storedCompetitorCorpusZones)) {
            return array_merge($this->storedCompetitorCorpusZones, $mainZones);
        }

        return array_merge($mainZones, [
            'competitorCorpusWords' => max(1, HybridRelevanceMetrics::countWordsInText(trim($this->competitorsTextAndLinks))),
            'competitorTextWords' => max(1, HybridRelevanceMetrics::countWordsInText(trim($this->competitorsText ?? ''))),
            'competitorLinkWords' => max(1, HybridRelevanceMetrics::countWordsInText(trim($this->competitorsLinks ?? ''))),
            'avgCompetitorDocWords' => $this->countWords / max(1, $this->competitorDocumentCount()),
            'documentCount' => $this->competitorDocumentCount(),
            'competitorSiteCount' => max(1, $this->competitorDocumentCount()),
        ]);
    }

    public static function competitorDocumentCountFromSites(array $sites): int
    {
        $count = 0;
        foreach ($sites as $site) {
            if (!empty($site['ignored']) || !empty($site['mainPage'])) {
                continue;
            }
            $count++;
        }

        return max(1, $count);
    }

    private function competitorDocumentCount(): int
    {
        return self::competitorDocumentCountFromSites($this->sites);
    }

    /**
     * Части ответа /get-details-history — чтобы не парсить 3+ MB JSON одним куском в браузере.
     */
    public static function historyDetailsPart(array $data, string $part): array
    {
        switch ($part) {
            case 'meta':
                return [
                    'history_id' => $data['history_id'] ?? null,
                    'cleaning' => $data['cleaning'] ?? false,
                    'avg' => $data['avg'] ?? null,
                    'main_page' => $data['main_page'] ?? null,
                ];
            case 'sites':
                return [
                    'sites' => $data['sites'] ?? [],
                    'avg_coverage_percent' => $data['avg_coverage_percent'] ?? null,
                    'average_values' => $data['average_values'] ?? null,
                ];
            case 'tables':
                return [
                    'unigram_table' => $data['unigram_table'] ?? [],
                    'phrases' => $data['phrases'] ?? [],
                    'clouds_competitors' => $data['clouds_competitors'] ?? null,
                    'clouds_main_page' => $data['clouds_main_page'] ?? null,
                    'tf_comp_clouds' => $data['tf_comp_clouds'] ?? null,
                    'recommendations' => $data['recommendations'] ?? [],
                    'history_id' => $data['history_id'] ?? null,
                ];
            default:
                return $data;
        }
    }

    public static function uncompressItem($item) {
        return json_decode(gzuncompress(base64_decode($item)), true);
    }
}
