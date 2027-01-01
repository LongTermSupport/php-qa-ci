# phpqaciRepo.pharReproducible

A PHAR this repository builds itself is what `scripts/build-phar.bash` builds from its manifest
under `build/<tool>/`, byte for byte.

## Correct construction

- Change the PHAR through its manifest (`composer.json`, `composer.lock`, `box.json.dist`,
  `prepare.bash`), never by editing an installed tree under `build/<tool>/vendor/`.
- Commit what `scripts/build-phar.bash <tool> --force` writes, together with the manifest change.

## Where it runs

`bin/qa` runs it in CI, inside the required check, and rebuilds every self-built PHAR. A local
full run skips it; `bin/qa -t pharReproducibility` runs it, and leaves the rebuilt PHARs in the
working tree.
