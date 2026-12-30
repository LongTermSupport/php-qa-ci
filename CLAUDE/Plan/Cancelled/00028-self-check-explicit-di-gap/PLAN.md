# Plan 00028: self check explicit di gap

**Status**: Cancelled
**Created**: 2026-12-30
**Owner**: dev
**Priority**: Medium

## Overview

This plan declared as a gap that `RequireExplicitDIAttributeRule` does not run on this
package's own source.

The Owner ruled that there is no gap: rules specific to Symfony are not run on this package,
which is not a Symfony application, and a Symfony-set rule worth having in any project belongs
in the general set. Nothing is declared in `composer.json` (issue 646).

## Tasks

- [ ] ⬜ Not carried out: see the ruling above

## Delivery & Milestones

- Issue 646
