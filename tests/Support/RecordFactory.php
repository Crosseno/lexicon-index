<?php

declare(strict_types=1);

namespace Crosseno\LexiconIndex\Tests\Support;

use Crosseno\Core\Answer\Answer;
use Crosseno\Core\Grid\CellSymbol;
use Crosseno\Core\ResourceLimits;
use Crosseno\Lexicon\Candidate\AnswerClass;
use Crosseno\Lexicon\Candidate\Difficulty;
use Crosseno\Lexicon\Candidate\Theme;
use Crosseno\Lexicon\Candidate\TriStateFlag;
use Crosseno\Lexicon\Identity\StableKeyAlgorithmVersion;
use Crosseno\Lexicon\Identity\StableKeyFactory;
use Crosseno\Lexicon\Language\LanguageCode;
use Crosseno\Lexicon\Record\AnswerProfile;
use Crosseno\Lexicon\Record\AnswerRecord;

final readonly class RecordFactory
{
    /**
     * @param non-empty-list<string> $cells
     * @param list<string> $classes
     * @param list<string> $dialects
     * @param list<string> $coverage
     * @param list<string> $themes
     */
    public static function create(
        string $id,
        array $cells,
        ?int $difficulty = 50,
        int $rank = 0,
        array $classes = ['standard'],
        TriStateFlag $properName = TriStateFlag::No,
        TriStateFlag $abbreviation = TriStateFlag::No,
        array $dialects = [],
        array $coverage = [],
        array $themes = [],
        ?string $senseId = null,
    ): AnswerRecord {
        $factory = new StableKeyFactory();
        $version = StableKeyAlgorithmVersion::v1();
        $key = $factory->answer('test', [$id], $version);
        $answer = new Answer(
            $key->coreKey,
            array_map(static fn(string $cell): CellSymbol => new CellSymbol($cell), $cells),
            'display-' . $id,
            ResourceLimits::standard(),
        );

        return new AnswerRecord(
            $key,
            $answer,
            $factory->lexeme('test', [$id], $version),
            $senseId === null ? [] : [$factory->sense('test', [$senseId], $version)],
            new AnswerProfile(
                $difficulty === null ? null : new Difficulty($difficulty),
                array_map(static fn(string $value): AnswerClass => new AnswerClass($value), $classes),
                $properName,
                $abbreviation,
                array_map(static fn(string $value): LanguageCode => new LanguageCode($value), $dialects),
                array_map(static fn(string $value): LanguageCode => new LanguageCode($value), $coverage),
                array_map(static fn(string $value): Theme => new Theme($value), $themes),
                $rank,
            ),
        );
    }
}
