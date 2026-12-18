.PHONY: serve stop test check phpstan rector php-cs-fixer-check fix

serve:
	symfony serve

stop:
	symfony server:stop

test:
	symfony php bin/phpunit

check: phpstan rector php-cs-fixer-check

phpstan:
	symfony php vendor/bin/phpstan analyse

rector:
	symfony php vendor/bin/rector process --dry-run

php-cs-fixer-check:
	symfony php vendor/bin/php-cs-fixer check --diff

fix:
	symfony php vendor/bin/rector process
	symfony php vendor/bin/php-cs-fixer fix
