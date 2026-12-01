.PHONY: test test-unit mutation

test: test-unit

test-unit:
	vendor/bin/phpunit --testsuite unit

mutation:
	docker build -t lrc-infection tests/Mutation/docker
	docker run --rm -v $(CURDIR):/app -w /app lrc-infection \
		infection --configuration=infection-learncheck.json5 --threads=4
