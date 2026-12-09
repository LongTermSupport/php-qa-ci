source ${DIR}/../includes/generic/setConfig.inc.bash

## Directories that should have the twig lint tool run against them - see php bin/console help lint:twig
twigDirectories=()
# shellcheck disable=SC2154 # projectRoot is set by bin/qa before this fragment is sourced
twigDirectories+=("${projectRoot}/templates")

## Directories that should have the yaml lint tool run against them - see php bin/console help lint:yaml
yamlDirectories=()
yamlDirectories+=("${projectRoot}/config")
