# Crosseno Lexicon Index

Pure-PHP, checksummed solver indexes for Crosseno language packs.

The package implements `SolverIndexInterface` for Crosseno's backtracking hot loop. It reads immutable `solver.idx` artifacts through lazily decoded length buckets and writes deterministic artifacts during language-pack compilation. It has no PDO dependency.

```bash
composer require crosseno/lexicon-index
```

```php
use Crosseno\LexiconIndex\BinarySolverIndex;

$index = new BinarySolverIndex(__DIR__ . '/resources/solver.idx');
$candidates = $index->candidates($query);
$ordinalKeys = $index->answerKeysByOrdinal();
```

Language-pack build tooling registers `Crosseno\LexiconIndex\Compilation\CompilerIndexArtifactWriter` as an additional `crosseno/compiler` artifact writer. Compiler classes are intentionally a development dependency; runtime consumers only construct `BinarySolverIndex`.

`answerKeysByOrdinal()` exposes the validated global stable-key order used by compatible learning masks and builder pack descriptors. Ordinary applications should obtain it through a runtime language pack rather than opening the index directly.

The complete V1 wire format and resource limits are specified in [docs/architecture.md](docs/architecture.md). Checksums detect accidental or malicious corruption but do not authenticate a publisher; verify signed releases or trusted package-manager checksums separately.
