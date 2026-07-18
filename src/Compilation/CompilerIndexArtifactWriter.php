<?php

declare(strict_types=1);

namespace Crosseno\LexiconIndex\Compilation;

use Crosseno\Compiler\Artifact\ArtifactWriterInterface;
use Crosseno\Compiler\Configuration\CompilerConfiguration;
use Crosseno\Compiler\Model\CatalogData;
use Crosseno\Core\Answer\Answer;
use Crosseno\Core\Answer\AnswerKey;
use Crosseno\Core\Answer\SenseKey;
use Crosseno\Core\Grid\CellSymbol;
use Crosseno\Core\ResourceLimits;
use Crosseno\Lexicon\Candidate\AnswerClass;
use Crosseno\Lexicon\Candidate\Difficulty;
use Crosseno\Lexicon\Candidate\Theme;
use Crosseno\Lexicon\Candidate\TriStateFlag;
use Crosseno\Lexicon\Identity\LexemeKey;
use Crosseno\Lexicon\Identity\StableAnswerKey;
use Crosseno\Lexicon\Identity\StableSenseKey;
use Crosseno\Lexicon\Language\LanguageCode;
use Crosseno\Lexicon\Record\AnswerProfile;
use Crosseno\Lexicon\Record\AnswerRecord;
use Crosseno\LexiconIndex\Exception\IndexWriteFailed;
use Crosseno\LexiconIndex\IndexMetadata;

/** Compilation-only adapter; crosseno/compiler remains a require-dev dependency. */
final readonly class CompilerIndexArtifactWriter implements ArtifactWriterInterface
{
    public function __construct(private IndexWriter $writer = new IndexWriter()) {}

    public function write(CatalogData $catalog, CompilerConfiguration $configuration, string $buildDirectory): array
    {
        $version = $configuration->metadata->stableKeyAlgorithmVersion;
        $maximumCellCount = 1;
        foreach ($catalog->answers as $answer) {
            $maximumCellCount = max($maximumCellCount, \count($answer->cells));
        }
        $limits = new ResourceLimits(1, 1, 1, $maximumCellCount, $maximumCellCount, 1);

        /** @var array<string, array<string, true>> $coverageBySense */
        $coverageBySense = [];
        foreach ($catalog->clues as $clue) {
            $coverageBySense[$clue->senseKey][$clue->language] = true;
        }

        $records = [];
        foreach ($catalog->answers as $compiled) {
            $key = new StableAnswerKey(new AnswerKey($compiled->key), $version);
            $answer = new Answer(
                $key->coreKey,
                array_map(static fn(string $cell): CellSymbol => new CellSymbol($cell), $compiled->cells),
                $compiled->displayText,
                $limits,
            );
            $coverage = [];
            foreach ($compiled->senseKeys as $senseKey) {
                foreach (array_keys($coverageBySense[$senseKey] ?? []) as $language) {
                    $coverage[$language] = true;
                }
            }
            ksort($coverage, SORT_STRING);
            $records[] = new AnswerRecord(
                $key,
                $answer,
                new LexemeKey($compiled->lexemeKey, $version),
                array_map(
                    static fn(string $sense): StableSenseKey => new StableSenseKey(new SenseKey($sense), $version),
                    $compiled->senseKeys,
                ),
                new AnswerProfile(
                    $compiled->difficulty === null ? null : new Difficulty($compiled->difficulty),
                    self::answerClasses($compiled->answerClasses),
                    TriStateFlag::from($compiled->properName),
                    TriStateFlag::from($compiled->abbreviation),
                    array_map(static fn(string $value): LanguageCode => new LanguageCode($value), $compiled->dialects),
                    array_map(static fn(string $value): LanguageCode => new LanguageCode($value), array_keys($coverage)),
                    array_map(static fn(string $value): Theme => new Theme($value), $compiled->themes),
                    $compiled->rank,
                ),
            );
        }

        $metadata = new IndexMetadata(
            $configuration->metadata->packId,
            $configuration->metadata->dataVersion,
            $configuration->metadata->tokenizationProfileId,
            $version->major,
            \count($records),
            $catalog->stableKeyDigest(),
            $configuration->ordinalSpaceId,
        );
        $this->writer->write($records, $metadata, $buildDirectory . '/solver.idx');

        return ['solver.idx'];
    }

    /**
     * @param list<string> $values
     * @return non-empty-list<AnswerClass>
     */
    private static function answerClasses(array $values): array
    {
        if ($values === []) {
            throw new IndexWriteFailed('A compiled answer must have at least one answer class.');
        }

        return [new AnswerClass($values[0]), ...array_map(static fn(string $value): AnswerClass => new AnswerClass($value), \array_slice($values, 1))];
    }
}
