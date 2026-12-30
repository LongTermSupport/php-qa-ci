# Plan 00028: self check explicit di gap

**Status**: In Progress
**Created**: 2026-12-30
**Owner**: dev
**Priority**: Medium

## Overview

Toolchain specification 8.2 has a toolchain run its own bundled defences on its own source.
Every shipped rule set and architecture tier runs here except one rule,
`RequireExplicitDIAttributeRule`. It asks each class it does not exempt for a Symfony DI
attribute (`#[Autoconfigure]` or `#[Exclude]`), and this package is not a Symfony application:
it has no container for the attributes to instruct, and meeting it would add them to nearly
every class and a Symfony dependency to the package (issue 646).

The gap is declared as open in `composer.json`. Consumers' runs are unaffected.

## Goals

- The declared 8.2 gap is closed, or the Owner has accepted it as a decision recorded here.

## Non-Goals

- Changing what the rule reports in a consuming project.

## Tasks

### Phase 1: decide and close

- [ ] ⬜ **Task 1.1**: put the two routes to the Owner: run the rule over this source by some
  means that is true of a non-Symfony package, or accept the gap
- [ ] ⬜ **Task 1.2**: act on the decision and update the declaration

## Success Criteria

- [ ] `extra.defence-before-fix` no longer lists an open 8.2 gap

## Delivery & Milestones

- Issue 646
