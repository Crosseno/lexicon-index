<?php

declare(strict_types=1);

use Crosseno\Lexicon\Candidate\CandidateConstraints;
use Crosseno\Lexicon\Candidate\CandidateOrdering;
use Crosseno\Lexicon\Candidate\CandidateQuery;
use Crosseno\Lexicon\Pattern\CandidatePattern;
use Crosseno\Lexicon\Pattern\PatternCell;
use Crosseno\Lexicon\Record\AnswerRecord;
use Crosseno\LexiconIndex\BinarySolverIndex;
use Crosseno\LexiconIndex\Compilation\IndexWriter;
use Crosseno\LexiconIndex\IndexMetadata;
use Crosseno\LexiconIndex\Tests\Support\RecordFactory;

require \dirname(__DIR__) . '/vendor/autoload.php';

$count = max(1, (int) ($_SERVER['argv'][1] ?? 10_000));
$iterations = max(1, (int) ($_SERVER['argv'][2] ?? 1_000));
$records = [];
for ($index = 0; $index < $count; ++$index) {
    $records[] = RecordFactory::create('bench-' . $index, [\chr(65 + ($index % 26)), 'A', 'B', 'C', 'D'], rank: $index);
}
$keys = array_map(static fn(AnswerRecord $record): string => $record->key->coreKey->value, $records);
sort($keys, SORT_STRING);
$path = sys_get_temp_dir() . '/crosseno-benchmark-' . getmypid() . '.idx';
$metadata = new IndexMetadata('benchmark', '1', 'cells-v1', 1, $count, hash('sha256', implode("\n", $keys)), 'benchmark-v1');

$start = hrtime(true);
(new IndexWriter())->write($records, $metadata, $path);
$writeMs = (hrtime(true) - $start) / 1_000_000;
$start = hrtime(true);
$solver = new BinarySolverIndex($path);
$loadMs = (hrtime(true) - $start) / 1_000_000;
$query = new CandidateQuery(
    new CandidatePattern(array_fill(0, 5, PatternCell::unknown())),
    CandidateConstraints::permissive(),
    100,
    CandidateOrdering::RankDescending,
);
$start = hrtime(true);
for ($iteration = 0; $iteration < $iterations; ++$iteration) {
    $solver->candidates($query);
}
$queryMs = (hrtime(true) - $start) / 1_000_000;

fwrite(STDOUT, json_encode([
    'answers' => $count,
    'iterations' => $iterations,
    'write_ms' => round($writeMs, 3),
    'initial_load_ms' => round($loadMs, 3),
    'query_total_ms' => round($queryMs, 3),
    'query_mean_ms' => round($queryMs / $iterations, 6),
    'peak_memory_bytes' => memory_get_peak_usage(true),
    'artifact_bytes' => filesize($path),
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL);
@unlink($path);
