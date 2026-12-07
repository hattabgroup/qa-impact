# Runs the tool's own checks inside a PHP container, so the host PHP version does not matter.
#   make install            # composer install with PHP 8.3 (the supported floor)
#   make check PHP=8.5      # cs + phpstan + phpunit on PHP 8.5
#   make check-all          # the full supported matrix: 8.3, 8.4, 8.5, 8.6
PHP     ?= 8.3
PHP_MATRIX := 8.3 8.4 8.5 8.6
IMAGE   := qa-impact-dev:$(PHP)
RUN     := docker run --rm -u $$(id -u):$$(id -g) -v "$(CURDIR)":/app -w /app $(IMAGE)

.PHONY: image install test stan cs cs-fix check check-all smoke release-image

image:
	docker build -q -f docker/Dockerfile.dev --build-arg PHP_VERSION=$(PHP) -t $(IMAGE) docker

install: image
	$(RUN) composer install --no-interaction --no-progress

test: image
	$(RUN) vendor/bin/phpunit

stan: image
	$(RUN) vendor/bin/phpstan analyse --no-progress --memory-limit=512M

cs: image
	$(RUN) env PHP_CS_FIXER_IGNORE_ENV=1 vendor/bin/php-cs-fixer check --diff

cs-fix: image
	$(RUN) env PHP_CS_FIXER_IGNORE_ENV=1 vendor/bin/php-cs-fixer fix

check: cs stan test

check-all:
	for v in $(PHP_MATRIX); do $(MAKE) --no-print-directory check PHP=$$v || exit 1; done

smoke: image
	$(RUN) bin/qa-impact --version

# The tool as a container image for CI jobs (docker/Dockerfile, see docs/ci.md).
release-image:
	docker build -f docker/Dockerfile -t qa-impact:0.1 .
