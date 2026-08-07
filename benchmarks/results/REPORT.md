# Benchmark report

The primary metric is aggregate proportional set size (PSS). Values are medians of per-run steady-state medians.

| Scenario | Concurrency | Official PSS | COW PSS | PSS saved | Official USS | COW USS |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| read | 32 | 3,076.3 MiB | 225.7 MiB | 92.66% | 3,056.4 MiB | 123.5 MiB |
| read | 64 | 6,133.6 MiB | 346.3 MiB | 94.35% | 6,112.5 MiB | 243.5 MiB |

Generated from `raw.csv`; see `summary.json` for the environment and workload parameters.
