# Contributing

All source, documentation, comments, identifiers, tests, commit messages, and release notes must be English.

Read `AGENTS.md`, then:

1. preserve PHP 7.1 production syntax;
2. keep the zygote connection-free;
3. add a real Linux fork test for process changes;
4. run full tests and relevant compatibility endpoints;
5. use aggregate PSS for memory claims;
6. document fork-safety assumptions.

```bash
make install
make test
```

Use focused imperative English commits. Never weaken strict checks or remove COW costs from a benchmark to make it pass.
