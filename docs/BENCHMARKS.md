# Memory Benchmarks

## Question and metric

How much aggregate physical memory does a COW Laravel pool use versus official workers with many queues/jobs in parallel?

Linux PSS is primary. RSS counts a shared page at full size in every process; PSS apportions it. Summed group PSS approximates attributable physical memory. USS/private dirty show post-fork uniqueness.

The sampler reads `/proc/<pid>/smaps_rollup` for every PHP member of an isolated process group. COW totals include master, observer, and all slots. Official totals include every `queue:work` process. Shell and Redis are excluded from both.

## Environment

- PHP 8.4 CLI and Laravel 12
- Predis with Redis 7.4
- Current package working tree
- Same deterministic 64 MiB fixture loaded during every Laravel boot
- 64 Redis queues
- 1 GiB PHP/worker limit

The COW side gets no smaller bootstrap.

## Workloads

- `idle`: every slot polls 64 empty queues.
- `read`: one long-lived job per slot reads small parts of the immutable fixture.
- `write`: each job deliberately dirties 8 MiB of fixture strings.

Official launches `N` `queue:work` processes. COW launches one `queue:cow-work --workers=N`. Implementations run sequentially against cleared queues.

## Statistics

For each implementation/scenario/concurrency/run: warm up, sample every second, take the median steady-state sample, repeat five times, then take the median of run medians. Savings are `(official PSS - COW PSS) / official PSS`.

The default profile covers concurrency 1, 8, 32, 64 with five runs, 60-second warmup, and 60-second sampling. Acceptance requires at least 25% read PSS savings at 32 and 64.

## Recorded v0.1.0 acceptance result

The checked-in result was generated on 2026-08-07 with PHP 8.4.24, Laravel 12.65.0, a 64 MiB fixture, 64 Redis queues, five runs, 10 seconds of warmup, and 15 one-second samples per implementation/run.

| Scenario | Workers | Official processes | COW processes | Official PSS | COW PSS | PSS saved | Official USS | COW USS |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| read | 32 | 32 | 34 | 3,076.3 MiB | 225.7 MiB | 92.66% | 3,056.4 MiB | 123.5 MiB |
| read | 64 | 64 | 66 | 6,133.6 MiB | 346.3 MiB | 94.35% | 6,112.5 MiB | 243.5 MiB |

All 300 raw samples contained the expected process count: `N` official workers versus `N + 2` COW processes. The analyzer used the median of 15 samples within each run and then the median of five run medians. The 25% acceptance assertion passed for both concurrency levels.

This result demonstrates the topology on the controlled read-heavy fixture. It must not be generalized into a fixed production saving: smaller boot graphs and jobs that dirty more pages save less.

## Reproduce

```bash
make benchmark-quick
make benchmark
```

Focused acceptance profile:

```bash
BENCHMARK_CONCURRENCIES=32,64 \
BENCHMARK_SCENARIOS=read \
BENCHMARK_RUNS=5 \
BENCHMARK_WARMUP_SECONDS=10 \
BENCHMARK_SAMPLE_SECONDS=15 \
./benchmarks/run.sh
```

Parameters are environment variables in `benchmarks/docker-compose.yml`.

## Artifacts

- `benchmarks/results/raw.csv`: each group sample.
- `benchmarks/results/summary.csv`: median comparison.
- `benchmarks/results/summary.json`: metadata/results.
- `benchmarks/results/REPORT.md`: rendered table.

The analyzer exits nonzero if configured acceptance rows miss the threshold.

## Interpretation

A sound result has lower COW PSS at high concurrency, high COW summed RSS (shared pages counted repeatedly), increasing COW USS from idle/read/write, near-linear official PSS, and `N+2` COW processes because overhead is included.

## Limitations

- The synthetic 64 MiB graph intentionally represents valuable immutable boot state; small apps save fewer absolute bytes.
- Real jobs dirty different amounts.
- This measures steady-state memory, not throughput. Forking has real CPU/latency cost.
- Redis does not prove other connectors' throughput.
- Kernel, allocator, host sharing, and Docker environment affect values.
- Dashboard persistence is disabled in primary comparison, but observer memory is included.

Never publish summed RSS as physical savings, omit COW overhead, or compare different boot graphs.
