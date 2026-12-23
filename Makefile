app_name = learncheck
build_dir = build
release_dir = $(build_dir)/release
version = $(shell grep '^\s*<version>' appinfo/info.xml | sed 's/.*<version>\([0-9.]*\)<\/version>.*/\1/' | head -1)
archive_name = $(app_name)-$(version).tar.gz
archive_path = $(release_dir)/$(archive_name)
ready2publish_sign = ../../ready2publish/scripts/sign-nextcloud-appstore-archive.sh
SIGN_KEY := $(if $(strip $(APP_CERT_KEY_PATH)),$(APP_CERT_KEY_PATH),$(HOME)/.nextcloud/certificates/$(app_name).key)
SIGN_CRT := $(if $(strip $(APP_CERT_CRT_PATH)),$(APP_CERT_CRT_PATH),$(HOME)/.nextcloud/certificates/$(app_name).crt)

.PHONY: test test-unit mutation release verify-release verify-signature-manifest sign-tarball release-signed clean

test: test-unit

test-unit:
	vendor/bin/phpunit --testsuite unit

mutation:
	docker build -t lrc-infection tests/Mutation/docker
	docker run --rm -v $(CURDIR):/app -v $(CURDIR)/../../../mobile:/mobile:ro -w /app lrc-infection \
		php -d memory_limit=1G /usr/local/bin/infection --configuration=infection-learncheck.json5 --threads=4

release: clean
	@python3 -c 'import json,sys; d=json.load(open("composer.json")); deps=[k for k in d.get("require",{}) if k != "php"]; sys.exit("runtime composer deps require a composer-prod packaging review: "+",".join(deps)) if deps else None'
	@echo "Building $(app_name) v$(version)..."
	@mkdir -p $(release_dir)
	@staging=$$(mktemp -d) && \
		mkdir -p "$$staging/$(app_name)" && \
		rsync -a --exclude='.git' --exclude='/$(build_dir)' --exclude='.github' \
			--exclude='node_modules' --exclude='/tests' --exclude='/e2e' \
			--exclude='/test-results' --exclude='/scripts' --exclude='/vendor' \
			--exclude='/composer' --exclude='/composer.json' --exclude='/composer.lock' \
			--exclude='/infection-learncheck.json5' --exclude='/phpunit.xml' \
			--exclude='/package.json' --exclude='/package-lock.json' \
			--exclude='/playwright.config.js' --exclude='/playwright.screenshot.config.js' \
			--exclude='/.phpunit.result.cache' --exclude='/.gitignore' \
			--exclude='appinfo/signature.json' --exclude='/Makefile' \
			./ "$$staging/$(app_name)/" && \
		tar --mode='u+rwX,go+rX,go-w' --owner=0 --group=0 --numeric-owner -czf $(archive_path) -C "$$staging" $(app_name) && \
		rm -rf "$$staging"
	@$(MAKE) --no-print-directory verify-release
	@echo "Created $(archive_path)"
	@bash ../../../scripts/add-app-tree-manifest.sh . $(archive_path)

verify-release: verify-release-assets

verify-release:
	@test -f $(archive_path) || (echo "Error: Run 'make release' first"; exit 1)
	@tar -tzf $(archive_path) | grep -q '^$(app_name)/appinfo/info.xml$$' || (echo "Error: release archive missing appinfo/info.xml"; exit 1)
	@tar -tzf $(archive_path) | grep -q '^$(app_name)/LICENSE$$' || (echo "Error: release archive missing LICENSE"; exit 1)
	@if tar -tzf $(archive_path) | grep -Eq '^$(app_name)/(\.git/|\.github/|node_modules/|build/|tests/|e2e/|test-results/|scripts/|vendor/|composer/|phpunit\.xml|package(-lock)?\.json|infection-learncheck\.json5|playwright\.)'; then \
		echo "Error: release archive contains forbidden development paths"; \
		tar -tzf $(archive_path) | grep -E '^$(app_name)/(\.git/|\.github/|node_modules/|build/|tests/|e2e/|test-results/|scripts/|vendor/|composer/|phpunit\.xml|package(-lock)?\.json|infection-learncheck\.json5|playwright\.)' || true; \
		exit 1; \
	fi
	@echo "Release archive layout looks clean."

verify-signature-manifest:
	@test -f $(archive_path) || (echo "Error: build/sign the release first"; exit 1)
	@python3 ../../ready2publish/scripts/verify-app-signature-archive.py $(app_name) $(archive_path)

sign-tarball:
	@test -f $(archive_path) || (echo "Error: Run 'make release' first"; exit 1)
	@test -f $(ready2publish_sign) || (echo "Error: Missing $(ready2publish_sign)"; exit 1)
	@APPSTORE_SIGNING_KEY="$(SIGN_KEY)" APPSTORE_SIGNING_CERT="$(SIGN_CRT)" bash "$(ready2publish_sign)" $(app_name) $(archive_path)

release-signed: release sign-tarball verify-signature-manifest
	@echo "Release build + Nextcloud signature complete."

clean:
	rm -rf $(build_dir)

verify-release-assets:
	@test -f $(archive_path) || (echo "Error: Run 'make release' first"; exit 1)
	@listing=$$(mktemp) && \
		trap 'rm -f "$$listing"' EXIT && \
		tar -tzf $(archive_path) | sed 's#^$(app_name)/##' | sort > "$$listing" && \
		missing=$$(for d in */; do \
			d=$${d%/}; \
			case "$$d" in \
				$(build_dir)|.git|.github|.gitignore|.phpunit.result.cache|Makefile|composer|composer.json|composer.lock|e2e|infection-learncheck.json5|node_modules|package-lock.json|package.json|phpunit.xml|playwright.config.js|playwright.screenshot.config.js|scripts|test-results|tests|vendor|node_modules*) continue ;; \
			esac; \
			find "$$d" -type f -not -path '*/node_modules/*' -not -path '*/.git/*'; \
		done | sort | while IFS= read -r f; do grep -qxF "$$f" "$$listing" || echo "$$f"; done) && \
		if [ -n "$$missing" ]; then \
			echo "Error: release archive is missing runtime files:"; \
			echo "$$missing"; \
			exit 1; \
		fi && \
		echo "Every runtime file is present in the archive."
