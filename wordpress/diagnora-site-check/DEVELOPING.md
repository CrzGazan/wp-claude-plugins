# Developing Diagnora Site Check

This file is for developers. It is not part of the plugin zip.

## Set up

```
cd wordpress/diagnora-site-check
composer install
```

## Run the tests

```
vendor/bin/phpunit
```

## Check the code style and PHP 7.4 syntax

```
vendor/bin/phpcs
```

The rules are in `phpcs.xml.dist` (WordPress coding standards and PHPCompatibilityWP, test version 7.4 and up).

## Build the zip

The zip must have the top folder `diagnora-site-check/` and must leave out everything in `.distignore`, plus `DEVELOPING.md`.

## Rules

- No em dashes in any text a person reads.
- Bump the plugin version in the main file and in `readme.txt` (Stable tag) on every change after the first release.
- The plugin only reads. It changes only its own options.
