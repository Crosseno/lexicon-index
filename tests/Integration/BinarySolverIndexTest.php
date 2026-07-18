<?php

declare(strict_types=1);

namespace Crosseno\LexiconIndex\Tests\Integration;

use Crosseno\Core\Grid\CellSymbol;
use Crosseno\Lexicon\Candidate\AnswerClass;
use Crosseno\Lexicon\Candidate\BoundType;
use Crosseno\Lexicon\Candidate\CandidateConstraints;
use Crosseno\Lexicon\Candidate\CandidateOrdering;
use Crosseno\Lexicon\Candidate\CandidateQuery;
use Crosseno\Lexicon\Candidate\Difficulty;
use Crosseno\Lexicon\Candidate\DifficultyRange;
use Crosseno\Lexicon\Candidate\EmptyFilterSemantics;
use Crosseno\Lexicon\Candidate\FlagConstraint;
use Crosseno\Lexicon\Candidate\LanguageFilter;
use Crosseno\Lexicon\Candidate\Theme;
use Crosseno\Lexicon\Candidate\TriStateFlag;
use Crosseno\Lexicon\Candidate\UnknownValuePolicy;
use Crosseno\Lexicon\Language\LanguageCode;
use Crosseno\Lexicon\Language\LanguageMatchingPolicy;
use Crosseno\Lexicon\Pattern\CandidatePattern;
use Crosseno\Lexicon\Pattern\CellEligibilityMask;
use Crosseno\Lexicon\Pattern\PatternCell;
use Crosseno\Lexicon\Record\AnswerRecord;
use Crosseno\LexiconIndex\BinarySolverIndex;
use Crosseno\LexiconIndex\Compilation\IndexWriter;
use Crosseno\LexiconIndex\Exception\InvalidIndex;
use Crosseno\LexiconIndex\Exception\UnsupportedIndexVersion;
use Crosseno\LexiconIndex\IndexMetadata;
use Crosseno\LexiconIndex\Tests\Support\RecordFactory;
use PHPUnit\Framework\TestCase;

final class BinarySolverIndexTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }
    }

    public function testMatchingUnicodeMultiCodePointCellsAndNoMatch(): void
    {
        $records = [
            RecordFactory::create('coal', ['C', 'O', 'A', 'L'], rank: 20),
            RecordFactory::create('rebus', ['C', 'H', 'A', 'Ł'], rank: 30),
            RecordFactory::create('other', ['D', 'O', 'G'], rank: 50),
        ];
        $index = $this->index($records);
        $pattern = new CandidatePattern([
            PatternCell::fixed(new CellSymbol('C')),
            PatternCell::unknown(new CellEligibilityMask([new CellSymbol('H'), new CellSymbol('O')])),
            PatternCell::fixed(new CellSymbol('A')),
            PatternCell::unknown(),
        ]);

        self::assertSame(['rebus', 'coal'], $this->ids($index->candidates(new CandidateQuery(
            $pattern,
            CandidateConstraints::permissive(),
            10,
            CandidateOrdering::RankDescending,
        ))->records()));
        self::assertCount(0, $index->candidates(new CandidateQuery(
            new CandidatePattern([PatternCell::fixed(new CellSymbol('Z'))]),
            CandidateConstraints::permissive(),
            10,
            CandidateOrdering::RankDescending,
        )));
    }

    public function testMasksPostingListsFlagsExclusionsAndLanguageMatchingCompose(): void
    {
        $cat = RecordFactory::create(
            'cat',
            ['C', 'A', 'T'],
            rank: 10,
            classes: ['common'],
            dialects: ['en-GB'],
            coverage: ['pl'],
            themes: ['animals'],
        );
        $car = RecordFactory::create(
            'car',
            ['C', 'A', 'R'],
            rank: 20,
            classes: ['common'],
            properName: TriStateFlag::Unknown,
            dialects: ['en-US'],
            coverage: ['en'],
            themes: ['transport'],
        );
        $constraints = new CandidateConstraints(
            null,
            \Crosseno\Lexicon\Candidate\UnknownValuePolicy::Include,
            [new AnswerClass('common')],
            EmptyFilterSemantics::MatchAll,
            FlagConstraint::RequireNo,
            FlagConstraint::RequireNo,
            [new LanguageFilter(new LanguageCode('en-GB'), LanguageMatchingPolicy::Exact)],
            EmptyFilterSemantics::MatchAll,
            [new LanguageFilter(new LanguageCode('pl-PL'), LanguageMatchingPolicy::Lookup)],
            EmptyFilterSemantics::MatchAll,
            [$car->key],
            [new Theme('animals')],
            EmptyFilterSemantics::MatchAll,
        );

        $result = $this->index([$car, $cat])->candidates(new CandidateQuery(
            new CandidatePattern([PatternCell::unknown(), PatternCell::unknown(), PatternCell::unknown()]),
            $constraints,
            10,
            CandidateOrdering::StableKeyAscending,
        ));

        self::assertSame(['cat'], $this->ids($result->records()));
    }

    public function testGlobalIdsOrdinalsLazyLoadingAndTruncationAreObservable(): void
    {
        $one = RecordFactory::create('one', ['A'], rank: 20);
        $another = RecordFactory::create('another', ['B'], rank: 15);
        $two = RecordFactory::create('two', ['B', 'B'], rank: 10);
        $index = $this->index([$two, $another, $one]);

        self::assertSame(0, $index->loadedBucketCount());
        $id = $index->globalId($one->key);
        self::assertNotNull($id);
        self::assertSame(1, $index->locationForGlobalId($id)?->cellCount);
        $set = $index->candidates(new CandidateQuery(
            new CandidatePattern([PatternCell::unknown()]),
            CandidateConstraints::permissive(),
            1,
            CandidateOrdering::RankDescending,
        ));
        self::assertSame(1, $index->loadedBucketCount());
        self::assertSame(2, $set->totalMatches);
        self::assertTrue($set->truncated());
    }

    public function testUnknownDifficultyOnlyRemainsEligibleWithAnExplicitRange(): void
    {
        $known = RecordFactory::create('known', ['K'], difficulty: 20);
        $unknown = RecordFactory::create('unknown', ['U'], difficulty: null);
        $constraints = new CandidateConstraints(
            new DifficultyRange(new Difficulty(10), BoundType::Inclusive, new Difficulty(30), BoundType::Inclusive),
            UnknownValuePolicy::Only,
            [],
            EmptyFilterSemantics::MatchAll,
            FlagConstraint::Any,
            FlagConstraint::Any,
            [],
            EmptyFilterSemantics::MatchAll,
            [],
            EmptyFilterSemantics::MatchAll,
            [],
            [],
            EmptyFilterSemantics::MatchAll,
        );

        $set = $this->index([$known, $unknown])->candidates(new CandidateQuery(
            new CandidatePattern([PatternCell::unknown()]),
            $constraints,
            10,
            CandidateOrdering::StableKeyAscending,
        ));

        self::assertSame(['unknown'], $this->ids($set->records()));
    }

    public function testWriterOutputIsByteForByteDeterministic(): void
    {
        $records = [RecordFactory::create('b', ['B']), RecordFactory::create('a', ['A'])];
        $first = $this->write($records);
        $second = $this->write(array_reverse($records));

        self::assertSame(file_get_contents($first), file_get_contents($second));
    }

    public function testChecksumCorruptionAndTruncationAreRejected(): void
    {
        $path = $this->write([RecordFactory::create('one', ['A'])]);
        $bytes = file_get_contents($path);
        self::assertIsString($bytes);
        $bytes[80] = \chr(\ord($bytes[80]) ^ 1);
        file_put_contents($path, $bytes);

        try {
            new BinarySolverIndex($path);
            self::fail('Corruption must be rejected.');
        } catch (InvalidIndex) {
            self::assertTrue(true);
        }

        file_put_contents($path, substr($bytes, 0, -1));
        $this->expectException(InvalidIndex::class);
        new BinarySolverIndex($path);
    }

    public function testUnsupportedVersionIsRejectedBeforeLoadingBuckets(): void
    {
        $path = $this->write([RecordFactory::create('one', ['A'])]);
        $bytes = file_get_contents($path);
        self::assertIsString($bytes);
        $bytes[8] = "\x02";
        $bytes[9] = "\x00";
        file_put_contents($path, $bytes);

        $this->expectException(UnsupportedIndexVersion::class);
        new BinarySolverIndex($path);
    }

    public function testBucketChecksumIsVerifiedAtLazyLoadBoundary(): void
    {
        $path = $this->write([RecordFactory::create('one', ['A'])]);
        $bytes = file_get_contents($path);
        self::assertIsString($bytes);
        $decoded = unpack('VbucketOffset', substr($bytes, 72, 4));
        if ($decoded === false) {
            self::fail('Fixture directory offset could not be decoded.');
        }
        $bucketOffset = $decoded['bucketOffset'];
        $bytes[$bucketOffset + 100] = \chr(\ord($bytes[$bucketOffset + 100]) ^ 1);
        $payloadLength = \strlen($bytes) - 32;
        $bytes = substr($bytes, 0, $payloadLength) . hash('sha256', substr($bytes, 0, $payloadLength), true);
        file_put_contents($path, $bytes);

        $index = new BinarySolverIndex($path);
        self::assertSame(0, $index->loadedBucketCount());
        $this->expectException(InvalidIndex::class);
        $index->candidates(new CandidateQuery(
            new CandidatePattern([PatternCell::unknown()]),
            CandidateConstraints::permissive(),
            10,
            CandidateOrdering::RankDescending,
        ));
    }

    /** @param list<AnswerRecord> $records */
    private function index(array $records): BinarySolverIndex
    {
        return new BinarySolverIndex($this->write($records));
    }

    /** @param list<AnswerRecord> $records */
    private function write(array $records): string
    {
        $keys = array_map(static fn(AnswerRecord $record): string => $record->key->coreKey->value, $records);
        sort($keys, SORT_STRING);
        $metadata = new IndexMetadata('test-pack', '2026.1', 'cells-v1', 1, \count($records), hash('sha256', implode("\n", $keys)), 'catalog-v1');
        $path = sys_get_temp_dir() . '/crosseno-index-' . bin2hex(random_bytes(8)) . '.idx';
        $this->paths[] = $path;
        (new IndexWriter())->write($records, $metadata, $path);

        return $path;
    }

    /** @param list<AnswerRecord> $records @return list<string> */
    private function ids(array $records): array
    {
        return array_map(static fn(AnswerRecord $record): string => substr($record->answer->displayText, 8), $records);
    }
}
