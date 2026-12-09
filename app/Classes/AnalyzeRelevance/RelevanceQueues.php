<?php


namespace App\Classes\AnalyzeRelevance;


use App\Http\Controllers\RelevanceController;
use App\Jobs;

class RelevanceQueues
{
    protected $job;

    public function __construct()
    {
        $this->job = new Jobs();
    }

    public function all()
    {
        return $this->job([RelevanceController::HIGH_QUEUE, RelevanceController::MEDIUM_QUEUE, RelevanceController::NORMAL_QUEUE]);
    }

    public function high()
    {
        return $this->job([RelevanceController::HIGH_QUEUE]);
    }

    public function medium()
    {
        return $this->job([RelevanceController::MEDIUM_QUEUE]);
    }

    public function normal()
    {
        return $this->job([RelevanceController::NORMAL_QUEUE]);
    }

    /**
     * Лёгкая сводка очереди. SQL передаёт только ограниченный префикс сериализованной
     * команды; неполные и неподдерживаемые значения не участвуют в сводке.
     */
    public function summaries(?array $queues = null)
    {
        $queues = $queues ?: [RelevanceController::HIGH_QUEUE, RelevanceController::MEDIUM_QUEUE, RelevanceController::NORMAL_QUEUE];
        $rows = $this->job->newQuery()
            ->selectRaw('id, queue, LEFT(CAST(payload AS BINARY), 65536) AS head')
            ->whereIn('queue', $queues)
            ->orderBy('id')
            ->get();

        return $rows->map(function ($row) {
            preg_match('/"displayName":"((?:[^"\\\\]|\\\\.)*)"/', (string) $row->head, $m);
            $class = isset($m[1]) ? (string) json_decode('"' . $m[1] . '"') : '';
            $command = self::extractCommand((string) $row->head);
            $fields = self::parseSerializedProperties($command);
            if (isset($fields['relevance']) && is_array($fields['relevance'])) {
                $fields = array_merge($fields['relevance'], $fields);
            }
            $request = isset($fields['request']) && is_array($fields['request']) ? $fields['request'] : [];
            $link = self::fieldString($request, 'link');
            if ($link === '') $link = self::fieldString($fields, 'link');
            if ($link === '') {
                $link = self::fieldString($fields, 'main_link');
            }
            $hash = self::fieldString($request, 'hash');
            if ($hash === '') $hash = self::fieldString($fields, 'hash');

            return (object) [
                'job' => class_basename($class),
                'queue' => (string) $row->queue,
                'jobId' => (int) $row->id,
                'integrationAnalysisId' => self::fieldInt($fields, 'integrationAnalysisId'),
                'hash' => $hash,
                '_launch_source' => self::fieldString($request, '_launch_source'),
                '_launch_mode' => self::fieldString($request, '_launch_mode'),
                '_launch_id' => isset($request['_launch_id']) && is_int($request['_launch_id']) ? (string) $request['_launch_id'] : self::fieldString($request, '_launch_id'),
                'userId' => self::fieldInt($fields, 'userId'),
                'historyId' => self::fieldInt($fields, 'historyId'),
                'mainId' => self::fieldInt($fields, 'mainId'),
                'type' => self::fieldString($fields, 'type'),
                'phrase' => array_key_exists('phrase', $request) ? self::fieldString($request, 'phrase') : self::fieldString($fields, 'phrase'),
                'link' => $link,
            ];
        });
    }

    private static function extractCommand(string $payload): string
    {
        $marker = '"command":"';
        $start = strpos($payload, $marker);
        if ($start === false) return '';
        $start += strlen($marker);
        $end = strlen($payload);
        $escaped = false;
        for ($i = $start; $i < $end; $i++) {
            $char = $payload[$i];
            if ($escaped) {
                // Incomplete JSON escape at the end means the final byte(s) are not usable.
                if ($char === 'u') {
                    if ($i + 4 >= $end || !ctype_xdigit(substr($payload, $i + 1, 4))) $end = $i - 1;
                    else $i += 4;
                } elseif (strpos('"\\/bfnrt', $char) === false) {
                    $end = $i - 1;
                }
                $escaped = false;
            } elseif ($char === '\\') {
                $escaped = true;
            } elseif ($char === '"') {
                $end = $i;
                break;
            }
        }
        if ($escaped) $end--;
        $encoded = substr($payload, $start, max(0, $end - $start));
        // A raw UTF-8 character or escaped surrogate pair can straddle the SQL prefix.
        // At most twelve trailing bytes can belong to that incomplete JSON token.
        for ($trim = 0; $trim <= 12 && $trim <= strlen($encoded); $trim++) {
            $prefix = substr($encoded, 0, strlen($encoded) - $trim);
            $decoded = json_decode('"' . $prefix . '"');
            if (is_string($decoded)) return $decoded;
        }
        return '';
    }

    /** Parse only top-level object fields and one-level request arrays, never instantiate objects. */
    private static function parseSerializedProperties(string $serialized): array
    {
        $offset = 0;
        $result = self::readObject($serialized, $offset, 0);
        return is_array($result) ? $result : [];
    }

    private static function readValue(string $s, int &$o, int $depth)
    {
        if ($depth > 8 || $o >= strlen($s)) return false;
        if (substr($s, $o, 2) === 's:') {
            $v = self::readString($s, $o);
            return $v === null ? false : $v;
        }
        if (substr($s, $o, 2) === 'N;') { $o += 2; return null; }
        if (substr($s, $o, 2) === 'O:') {
            $nested = self::readObject($s, $o, $depth + 1);
            return $nested === null ? false : $nested;
        }
        if (substr($s, $o, 2) === 'i:') {
            $o += 2; $end = strpos($s, ';', $o);
            if ($end === false) return false;
            $v = substr($s, $o, $end - $o);
            if (!preg_match('/^-?\d+$/', $v)) return false;
            $o = $end + 1; return (int) $v;
        }
        if (substr($s, $o, 2) === 'b:') {
            $o += 2; if (!isset($s[$o]) || !in_array($s[$o], ['0','1'], true) || substr($s, $o + 1, 1) !== ';') return false;
            $v = $s[$o] === '1'; $o += 2; return ['__serialized_boolean__' => $v];
        }
        if (substr($s, $o, 2) === 'a:') {
            $o += 2;
            $n = self::readNumber($s, $o, ':{');
            if ($n === null || $n > 10000) return false;
            $a = [];
            for ($i = 0; $i < $n; $i++) {
                if (substr($s, $o, 2) === 's:') {
                    $k = self::readString($s, $o);
                } elseif (substr($s, $o, 2) === 'i:') {
                    $k = self::readValue($s, $o, $depth + 1);
                } else {
                    $k = false;
                }
                if ($k === null || $k === false) return self::partialArray($s, $o, $a);
                $v = self::readValue($s, $o, $depth + 1);
                if ($v === false) return self::partialArray($s, $o, $a);
                if (is_array($v) && count($v) === 1 && array_key_exists('__serialized_boolean__', $v)) $v = $v['__serialized_boolean__'];
                $a[$k] = $v;
            }
            if (!isset($s[$o]) || $s[$o] !== '}') return self::partialArray($s, $o, $a);
            $o++;
            return $a;
        }
        return false;
    }

    /** Retain only fully read pairs and prevent the caller from scanning untrusted suffixes. */
    private static function partialArray(string $s, int &$o, array $a)
    {
        $o = strlen($s);
        return $a !== [] ? $a : false;
    }

    private static function readObject(string $s, int &$o, int $depth)
    {
        if ($depth > 8 || substr($s, $o, 2) !== 'O:') return null;
        $o += 2; $classLength = self::readNumber($s, $o, ':"');
        if ($classLength === null || !self::skipBytes($s, $o, $classLength) || !self::consume($s, $o, '":')) return null;
        $count = self::readNumber($s, $o, ':{');
        if ($count === null || $count > 10000) return null;
        $result = [];
        for ($i=0; $i<$count; $i++) {
            $key = self::readString($s, $o);
            if ($key === null) { $o = strlen($s); return $result; }
            $key = preg_replace('/^(?:\x00\*\x00|\x00[^\x00]+\x00)/', '', $key);
            $value = self::readValue($s, $o, $depth + 1);
            if ($value === false) { $o = strlen($s); return $result; }
            if (is_array($value) && count($value) === 1 && array_key_exists('__serialized_boolean__', $value)) $value = $value['__serialized_boolean__'];
            $result[$key] = $value;
        }
        if (!isset($s[$o]) || $s[$o] !== '}') return $result;
        $o++; return $result;
    }

    private static function readString(string $s, int &$o)
    {
        if (substr($s, $o, 2) !== 's:') return null;
        $o += 2; $n = self::readNumber($s, $o, ':"');
        if ($n === null || $n > 65536 || $o + $n + 2 > strlen($s)) return null;
        $v = substr($s, $o, $n); $o += $n;
        if (substr($s, $o, 2) !== '";') return null;
        $o += 2; return $v;
    }

    private static function readNumber(string $s, int &$o, string $delimiter)
    {
        $end = strpos($s, $delimiter, $o);
        if ($end === false) return null;
        $n = substr($s, $o, $end - $o);
        if (!preg_match('/^\d+$/', $n) || strlen($n) > 9) return null;
        $o = $end + strlen($delimiter); return (int) $n;
    }

    private static function skipBytes(string $s, int &$o, int $n): bool
    {
        if ($n < 0 || $o + $n > strlen($s)) return false;
        $o += $n; return true;
    }

    private static function consume(string $s, int &$o, string $needle): bool
    {
        if (substr($s, $o, strlen($needle)) !== $needle) return false;
        $o += strlen($needle); return true;
    }

    private static function fieldString(array $fields, string $name): string
    {
        return isset($fields[$name]) && is_string($fields[$name]) ? $fields[$name] : '';
    }

    private static function fieldInt(array $fields, string $name): int
    {
        return isset($fields[$name]) && (is_int($fields[$name]) || (is_string($fields[$name]) && preg_match('/^\d+$/', $fields[$name]))) ? (int) $fields[$name] : 0;
    }

    private function job(array $queue)
    {
        $objects = collect([]);
        $queues = $this->job->whereIn('queue', $queue)->pluck('payload');
        $commands = $queues->pluck('data');

        foreach($commands as $command)
        {
            $obj = unserialize($command['command']);
            $objects->push($obj);
        }

        return $objects;
    }
}
