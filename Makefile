.PHONY: benchmark benchmark-quick fault-test install test test-unit test-integration shell

IMAGE := efficient-queues-test

install:
	docker build -f docker/Dockerfile.test -t $(IMAGE) .
	docker run --rm -v $(CURDIR):/package $(IMAGE) composer update --prefer-dist

test:
	docker run --rm --init -v $(CURDIR):/package $(IMAGE) composer test

test-unit:
	docker run --rm --init -v $(CURDIR):/package $(IMAGE) composer test:unit

test-integration:
	docker run --rm --init -v $(CURDIR):/package $(IMAGE) composer test:integration

benchmark:
	./benchmarks/run.sh

benchmark-quick:
	BENCHMARK_CONCURRENCIES=8 BENCHMARK_RUNS=1 BENCHMARK_SAMPLE_SECONDS=3 BENCHMARK_SCENARIOS=idle,read BENCHMARK_WARMUP_SECONDS=2 ./benchmarks/run.sh

fault-test:
	./tests/faults/run.sh

shell:
	docker run --rm -it -v $(CURDIR):/package $(IMAGE) bash
