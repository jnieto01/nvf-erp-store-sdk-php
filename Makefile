# Tests y paquete con la imagen oficial de PHP (no hace falta PHP instalado).
PHP_IMAGE ?= php:8.3-cli
VERSION := $(shell sed -n "s/.*SDK = '\(.*\)'.*/\1/p" src/Version.php)

.PHONY: test lint dist

test:
	docker run --rm -v "$(CURDIR)":/app:ro -w /app $(PHP_IMAGE) php -d error_reporting=-1 -d display_errors=1 tests/run.php

lint:
	docker run --rm -v "$(CURDIR)":/app:ro -w /app $(PHP_IMAGE) sh -c 'for f in $$(find src tests -name "*.php"); do php -l $$f >/dev/null || exit 1; done; echo ok'

# dist/nvf-erp-store-sdk-php-<versión>.zip desde el último commit (sin tests), con su SHA-256
dist:
	mkdir -p dist
	git archive --format=zip --prefix=nvf-erp-store-sdk-php/ -o dist/nvf-erp-store-sdk-php-$(VERSION).zip HEAD
	cd dist && shasum -a 256 nvf-erp-store-sdk-php-$(VERSION).zip > nvf-erp-store-sdk-php-$(VERSION).zip.sha256
	@cat dist/nvf-erp-store-sdk-php-$(VERSION).zip.sha256
