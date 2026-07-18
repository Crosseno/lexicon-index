# Repository guidance

- Keep the runtime reader independent of PDO and compiler classes.
- Keep binary operations behind internal typed abstractions.
- Treat every artifact offset, length, count, and checksum as untrusted input.
- Preserve stable-key ordering and byte-for-byte deterministic writer output.
- Never load a bucket until a query for its cell length requires it.
- Run `composer check` before handing off a change.
