#!/usr/bin/env bash
set -euo pipefail

repo=$(git -C "$(dirname "$0")" rev-parse --show-toplevel)
revision=$(git -C "$repo" rev-parse --verify "${1:-HEAD}^{commit}")
output=$(realpath -m "${2:-./dist}")
opim=$(realpath "${3:-$repo/storage/app/excel-templates/ОПиМ.xlsx}")

php -r 'exit(PHP_OS_FAMILY === "Linux" && PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 5 ? 0 : 1);' || {
    echo 'Build on Linux with PHP 8.5 CLI.' >&2
    exit 1
}
printf '%s  %s\n' 101d20961356dda5e66ca2b62c7420891ff046547233333f7498c3cc37e08a49 "$opim" | sha256sum --check --status || {
    echo 'The approved blank ОПиМ.xlsx is required.' >&2
    exit 1
}

work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
paths=(app artisan bootstrap/app.php bootstrap/providers.php config database/migrations
    database/seeders/{ReleaseReferenceSeeder.php,cash-flow-reference.json,opim-reference.json,service-kpi-reference.json,service-kpi-identifiers-2026.json}
    composer.json composer.lock package.json package-lock.json vite.config.js lang public
    resources/{css,js,views,nginx,php-fpm,supervisor,cron,deploy} routes DEPLOYMENT.md
    storage/app/excel-templates/{engine-register-project,equipment-project,service-kpi-project,ssz-project}.xlsx
    tests/Feature/report-ingress.sh)
git -C "$repo" archive "$revision" -- "${paths[@]}" | tar -xf - -C "$work"
cd "$work"
install -m 0644 "$opim" storage/app/excel-templates/ОПиМ.xlsx
mkdir -p bootstrap/cache
export APP_ENV=production
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts
composer check-platform-reqs --no-dev
npm ci --include=dev --ignore-scripts --no-audit --no-fund
npm run build

test -s public/build/manifest.json
test -s public/build/fonts-manifest.json
test -s public/vendor/moonshine/assets/main.css
test -s public/vendor/moonshine/fonts/Gilroy-Regular.woff2
test -s resources/js/Components/Dashboard/mapGeometry.json
compgen -G 'public/build/assets/instrument-sans-*.woff2' > /dev/null
printf '%s\n' "$revision" > RELEASE-COMMIT

# Pack only release inputs and generated runtime dependencies.
mkdir -p "$output"
name="dashboard-${revision:0:12}.tar.gz"
epoch=$(git -C "$repo" show -s --format=%ct "$revision")
tar --sort=name --mtime="@$epoch" --owner=0 --group=0 --numeric-owner \
    -cf - "${paths[@]}" bootstrap/cache storage/app/excel-templates/ОПиМ.xlsx vendor RELEASE-COMMIT \
    | gzip -n > "$work/$name"
install -m 0644 "$work/$name" "$output/$name"
(cd "$output" && sha256sum "$name" > "$name.sha256")
printf '%s\n' "$output/$name"
