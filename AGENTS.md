# Repository Instructions

All repository content must be written in English. This includes documentation, commit messages, source identifiers, comments, docblocks, test names, CLI output, dashboard copy, workflow names, and release notes.

The production source must remain parseable by PHP 7.1. Do not add typed properties, arrow functions, short closures, union types, attributes, `match`, trailing commas in parameter lists, or other syntax introduced after PHP 7.1.

The zygote process must never reserve queue jobs or retain database, cache, queue, HTTP, or broker connections. Any integration that needs an external connection must initialize it after `pcntl_fork()` in a child or observer process.

Never weaken fork-safety checks to make a test pass. Add an explicit sanitizer or document a platform limitation instead.

Run the relevant unit and integration tests for every behavior change. Changes that affect process management must include a real fork test on Linux.

Memory claims must use aggregate proportional set size (PSS), not summed RSS. Keep benchmark inputs, raw results, and analysis reproducible.
