# List available recipes
default:
    @just --list

# Install dependencies
install:
    composer install

# Update dependencies
update:
    composer update

# Fix code style
lint:
    vendor/bin/pint

# Check code style without fixing
lint-check:
    vendor/bin/pint --test

# Run static analysis
analyse:
    vendor/bin/phpstan analyse --memory-limit=1G

# Run tests
test:
    vendor/bin/pest

# Run tests with coverage
test-coverage:
    vendor/bin/pest --coverage

# Run all checks
check: lint-check analyse test

# Run the checks GitHub runs, with the installed dependencies
verify:
    composer audit
    REMOTE_SYNC_TEST_PGSQL=1 REMOTE_SYNC_TEST_MYSQL=1 vendor/bin/pest --ci
