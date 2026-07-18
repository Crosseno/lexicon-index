<?php

declare(strict_types=1);

namespace Crosseno\LexiconIndex\Internal;

use Crosseno\Lexicon\Candidate\TriStateFlag;

/** @internal */
final readonly class BucketRecord
{
    /**
     * @param non-empty-list<string> $cells
     * @param list<string> $senseKeys
     * @param non-empty-list<string> $answerClasses
     * @param list<string> $dialects
     * @param list<string> $clueCoverage
     * @param list<string> $themes
     */
    public function __construct(
        public int $globalId,
        public string $key,
        public string $displayText,
        public string $lexemeKey,
        public ?int $difficulty,
        public TriStateFlag $properName,
        public TriStateFlag $abbreviation,
        public int $algorithmMajor,
        public int $rank,
        public array $cells,
        public array $senseKeys,
        public array $answerClasses,
        public array $dialects,
        public array $clueCoverage,
        public array $themes,
    ) {}
}
