#!/usr/bin/env bash

set -euo pipefail

# Protects a branch of the GitHub repository in the working directory.
#
#   ./setup-branch-protection.bash                    # Standard protection, default branch
#   ./setup-branch-protection.bash --harden           # Enforce for admins, require signed commits
#   ./setup-branch-protection.bash --branch php8.4    # A named branch instead
#   ./setup-branch-protection.bash --no-arm64         # A workflow whose arm64 leg was removed
#
# An unprotected branch is given the whole policy. A protected one only gains the
# required checks it lacks (and what --harden asks for); no other setting is written.
# The logic is LTS\PHPQA\BranchProtection\BranchProtectionSetup.

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

exec "${PHP_QA_CI_PHP_EXECUTABLE:-php}" "${here}/../bin/branch-protection" "$@"
