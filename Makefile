# SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Release package: the app with its production PHP dependencies (vendor/, composer install --no-dev).
# The screens (js/, css/) are built first with npm run build.
# make appstore -> build/artifacts/librefinance_coop_production.tar.gz

app_name := librefinance_coop_production
build_dir := $(CURDIR)/build
artifacts := $(build_dir)/artifacts
stage := $(build_dir)/stage/$(app_name)
excludes := .git .github build vendor vendor-bin tests tools .gitignore .phpunit.result.cache .phpunit.cache \
	phpunit.xml Makefile AGENTS.md node_modules src vite.config.js package.json package-lock.json

.PHONY: appstore clean

appstore: clean
	npm ci --include=dev --no-audit --no-fund
	npm run build
	test -f js/$(app_name)-screens.js
	test -f css/$(app_name)-screens.css
	mkdir -p $(stage) $(artifacts)
	tar -cf - $(addprefix --exclude=./,$(excludes)) . | tar -xf - -C $(stage)
	composer install --no-dev --prefer-dist --classmap-authoritative --no-interaction --no-progress --working-dir=$(stage)
	find $(stage)/vendor -name .git -prune -exec rm -rf {} +
	test -f $(stage)/vendor/autoload.php
	tar -czf $(artifacts)/$(app_name).tar.gz -C $(build_dir)/stage $(app_name)

clean:
	rm -rf $(build_dir)
