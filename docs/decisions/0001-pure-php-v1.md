# ADR 0001: Pure-PHP V1 positional index

Status: accepted

V1 uses PHP string-backed dense bitsets, uncompressed little-endian sections, deterministic stable-key ordering, and lazy per-length decoding. This keeps runtime deployment portable and avoids PDO or native-extension coupling. Binary representation remains internal so a future implementation can replace it without changing `SolverIndexInterface`.
