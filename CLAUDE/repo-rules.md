# Checks on this repository alone

Identifiers of the tools registered in `qaConfig/pipeline.php` and the rules registered in
`qaConfig/phpstan.neon`. No consumer runs them.

| Identifier                     | Class                                     | Requirement                                                                            |
| ------------------------------ | ----------------------------------------- | -------------------------------------------------------------------------------------- |
| `phpqaciRepo.pharReproducible` | `tests/Support/PharReproducibilityTool`   | [A committed PHAR is what its manifest under `build/` builds](phar-reproducibility.md) |
| `phpqaciRepo.functionStatic`   | `tests/Support/ForbidFunctionStaticRule`  | [No function or method declares a `static` variable](function-static.md)               |
| `phpqaciRepo.oneShotDownload`  | `tests/Support/ForbidOneShotDownloadRule` | [A download goes through `RetryingFetch`](one-shot-download.md)                        |
