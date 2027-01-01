# Checks on this repository alone

Identifiers of the tools registered in `qaConfig/pipeline.php`. No consumer runs them.

| Identifier                     | Class                                   | Requirement                                                                            |
| ------------------------------ | --------------------------------------- | -------------------------------------------------------------------------------------- |
| `phpqaciRepo.pharReproducible` | `tests/Support/PharReproducibilityTool` | [A committed PHAR is what its manifest under `build/` builds](phar-reproducibility.md) |
