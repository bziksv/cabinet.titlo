<?php

namespace Tests\Unit;

use App\Classes\AnalyzeRelevance\RelevanceQueues;
use PHPUnit\Framework\TestCase;

class RelevanceQueuesSerializedSummaryTest extends TestCase
{
    private function parse(string $serialized): array
    {
        $method = new \ReflectionMethod(RelevanceQueues::class, 'parseSerializedProperties');
        $method->setAccessible(true);
        return $method->invoke(null, $serialized);
    }

    public function testDoesNotTreatPhraseValueAsPhraseKey(): void
    {
        $object = new RelevanceQueuesSummaryParserFixture();
        $object->request = ['kind' => 'phrase', 'phrase' => 'real phrase'];
        $parsed = $this->parse(serialize($object));
        $this->assertSame('real phrase', $parsed['request']['phrase']);
    }

    public function testReadsSeparatorLinkAndUnicodeEscapedQuotesBySerializedLengths(): void
    {
        $object = new RelevanceQueuesSummaryParserFixture();
        $object->request = ['phrase' => '«фраза \\"тест\\"»', 'separator' => ' / ', 'link' => 'https://пример.рф/путь'];
        $parsed = $this->parse(serialize($object));
        $this->assertSame('«фраза \\"тест\\"»', $parsed['request']['phrase']);
        $this->assertSame(' / ', $parsed['request']['separator']);
        $this->assertSame('https://пример.рф/путь', $parsed['request']['link']);
    }

    public function testBoundedJsonPrefixKeepsFieldsBeforeHugeBody(): void
    {
        $object = new RelevanceQueuesSummaryParserFixture();
        $object->request = ['type' => 'phrase', 'phrase' => 'купить "окна"', 'link' => 'https://пример.рф/'];
        $object->body = str_repeat('x', 200000);
        $payload = json_encode(['data' => ['command' => serialize($object)]]);
        $method = new \ReflectionMethod(RelevanceQueues::class, 'extractCommand');
        $method->setAccessible(true);
        $command = $method->invoke(null, substr($payload, 0, 65536));
        $parsed = $this->parse($command);
        $this->assertSame($object->request, $parsed['request']);
        $this->assertArrayNotHasKey('body', $parsed);
    }

    public function testProtectedPropertiesAndExplicitMetadata(): void
    {
        $object = new RelevanceQueuesSummaryProtectedFixture();
        $parsed = $this->parse(serialize($object));
        $this->assertSame(42, $parsed['integrationAnalysisId']);
        $this->assertSame('api', $parsed['request']['_launch_source']);
        $this->assertSame('test-hash', $parsed['request']['hash']);
    }

    public function testNullAndFalseRequestValuesDoNotHideFollowingFields(): void
    {
        $object = new RelevanceQueuesSummaryParserFixture();
        $object->request = ['empty' => null, 'disabled' => false, 'enabled' => true, 'phrase' => 'actual phrase'];
        $parsed = $this->parse(serialize($object));
        $this->assertSame($object->request, $parsed['request']);
    }

    public function testTruncatedRequestRetainsOnlyCompletePairs(): void
    {
        $object = new RelevanceQueuesSummaryParserFixture();
        $object->request = ['type' => 'phrase', 'phrase' => 'actual phrase', 'body' => str_repeat('x', 200000)];
        $method = new \ReflectionMethod(RelevanceQueues::class, 'extractCommand');
        $method->setAccessible(true);
        $command = $method->invoke(null, substr(json_encode(['data' => ['command' => serialize($object)]]), 0, 65536));
        $parsed = $this->parse($command);
        $this->assertSame(['type' => 'phrase', 'phrase' => 'actual phrase'], $parsed['request']);
    }

    public function testNestedFinishJobRetainsRequestBeforeHugeBody(): void
    {
        $relevance = new RelevanceQueuesSummaryProtectedFixture();
        $job = new \stdClass();
        $job->timeout = 0;
        $job->relevance = $relevance;
        $job->body = str_repeat('x', 200000);
        $method = new \ReflectionMethod(RelevanceQueues::class, 'extractCommand');
        $method->setAccessible(true);
        $command = $method->invoke(null, substr(json_encode(['data' => ['command' => serialize($job)]]), 0, 65536));
        $parsed = $this->parse($command);
        $this->assertSame('test-hash', $parsed['relevance']['request']['hash']);
        $this->assertSame('api', $parsed['relevance']['request']['_launch_source']);
    }

    public function testPrefixCanEndInsideJsonUnicodeOrQuoteEscape(): void
    {
        $object = new RelevanceQueuesSummaryParserFixture();
        $object->request = ['phrase' => 'actual phrase'];
        $object->body = '漢字😀"suffix';
        $method = new \ReflectionMethod(RelevanceQueues::class, 'extractCommand');
        $method->setAccessible(true);
        foreach ([0, JSON_UNESCAPED_UNICODE] as $flags) {
            $payload = json_encode(['data' => ['command' => serialize($object)]], $flags);
            $tail = strpos($payload, 'body');
            for ($length = $tail + 20; $length < strlen($payload) - 4; $length++) {
                $parsed = $this->parse($method->invoke(null, substr($payload, 0, $length)));
                $this->assertSame('actual phrase', $parsed['request']['phrase']);
            }
        }
    }

    public function testSummaryContractWithoutDatabase(): void
    {
        $job = new \stdClass();
        $job->relevance = new RelevanceQueuesSummaryProtectedFixture();
        $job->body = str_repeat('x', 200000);
        $row = (object) ['id' => 123, 'queue' => 'relevance_high_priority', 'head' => substr(json_encode([
            'displayName' => 'App\\Jobs\\Relevance\\RunRelevanceAnalyseQueue',
            'data' => ['command' => serialize($job)],
        ]), 0, 65536)];
        $query = new RelevanceQueuesSummaryQueryFixture($row);
        $reflection = new \ReflectionClass(RelevanceQueues::class);
        $queues = $reflection->newInstanceWithoutConstructor();
        $property = $reflection->getProperty('job');
        $property->setAccessible(true);
        $property->setValue($queues, $query);
        $summary = $queues->summaries(['relevance_high_priority'])->first();
        $this->assertSame(123, $summary->jobId);
        $this->assertSame(42, $summary->integrationAnalysisId);
        $this->assertSame('test-hash', $summary->hash);
        $this->assertSame('api', $summary->_launch_source);
        $this->assertSame('single', $summary->_launch_mode);
        $this->assertSame('42', $summary->_launch_id);
        $this->assertSame('RunRelevanceAnalyseQueue', $summary->job);
    }

    public function testMalformedAndTruncatedInputDoesNotInventValues(): void
    {
        $this->assertSame([], $this->parse('O:1:"X":1:{s:7:"request";a:1:{s:6:"phrase";s:99:"phrase";}}'));
        $this->assertSame([], $this->parse('O:1:"X":1:{s:7:"request";a:'));
    }
}

class RelevanceQueuesSummaryParserFixture
{
    public $request;
    public $body;
}

class RelevanceQueuesSummaryProtectedFixture
{
    protected $integrationAnalysisId = 42;
    protected $request = ['hash' => 'test-hash', '_launch_source' => 'api', '_launch_mode' => 'single', '_launch_id' => '42'];
}

class RelevanceQueuesSummaryQueryFixture
{
    private $row;

    public function __construct($row) { $this->row = $row; }
    public function newQuery() { return $this; }
    public function selectRaw($sql) { return $this; }
    public function whereIn($column, $values) { return $this; }
    public function orderBy($column) { return $this; }
    public function get() { return collect([$this->row]); }
}
