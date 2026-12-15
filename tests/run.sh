#!/usr/bin/env bash
#
# Run the DynamoProvisioner test suite inside a Registry 5 container.
#
# Usage: tests/run.sh
#
# The suite needs a local Registry 5 image; no public one exists. By default
# that is comanage-registry-base:wb-67f56edcc52d-1, the base image built from
# Registry commit 67f56edcc52d3ae5d9704db59a59cc758bd1ecaf (5.3.0). Set
# DYNAMO_TEST_REGISTRY_IMAGE to use another image.
#
# The run starts from an empty database in the compose project
# dynamoprovisioner-tests, sets up Registry, activates the plugin with
# Registry's own plugin command, runs PHPUnit and removes the containers and
# volumes afterwards. The network is internal: nothing reaches AWS.
set -euo pipefail

TESTS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PLUGIN_DIR=/srv/comanage-registry/local/plugins/DynamoProvisioner
APP_DIR=/srv/comanage-registry/app
COMPOSE=(docker compose --project-name dynamoprovisioner-tests
  --file "$TESTS_DIR/docker/compose.yaml")

export DYNAMO_TEST_REGISTRY_IMAGE="${DYNAMO_TEST_REGISTRY_IMAGE:-comanage-registry-base:wb-67f56edcc52d-1}"

fail() {
  echo "==> ERROR: $*" >&2
  exit 1
}

docker image inspect "$DYNAMO_TEST_REGISTRY_IMAGE" > /dev/null 2>&1 \
  || fail "no local image $DYNAMO_TEST_REGISTRY_IMAGE; build a Registry 5" \
    "image or set DYNAMO_TEST_REGISTRY_IMAGE."
echo "==> Registry image: $DYNAMO_TEST_REGISTRY_IMAGE"

logs="$(mktemp -d)"
cleanup() {
  rm -rf "$logs"
  "${COMPOSE[@]}" down --volumes --remove-orphans > /dev/null 2>&1 || true
}
trap cleanup EXIT

echo "==> Starting Registry and an empty test database..."
"${COMPOSE[@]}" down --volumes --remove-orphans > /dev/null 2>&1 || true
"${COMPOSE[@]}" up --detach --wait

echo "==> Setting up Registry and activating the plugin..."
# The steps the image's entrypoint runs at startup, minus the web server, then
# Registry's own plugin command. The image's helper functions are not written
# for `set -e`, so errexit starts after them.
setup_status=0
"${COMPOSE[@]}" exec -T registry bash -c '
  source /usr/local/lib/comanage_utils.sh
  OUTPUT=/dev/stdout
  comanage_utils::prepare_database_config
  set -e
  test -s /srv/comanage-registry/local/config/database.php
  cd /srv/comanage-registry/app
  ./bin/cake database
  ./bin/cake setup --admin-given-name Test --admin-family-name Admin \
    --admin-username test.admin
  ./bin/cake plugin --action activate --plugin DynamoProvisioner
' > "$logs/setup.log" 2>&1 || setup_status=$?
if [ "$setup_status" -ne 0 ]; then
  tail -n 60 "$logs/setup.log" >&2
  fail "setting up Registry or activating the plugin failed" \
    "(status $setup_status); the end of its output is above."
fi
grep -F 'Completed task activate for Plugin DynamoProvisioner' "$logs/setup.log" \
  || { tail -n 60 "$logs/setup.log" >&2;
       fail "Registry's plugin command did not report activating DynamoProvisioner."; }

echo "==> Running the test suite..."
status=0
"${COMPOSE[@]}" exec -T --workdir "$APP_DIR" registry \
  vendor/bin/phpunit --configuration "$PLUGIN_DIR/phpunit.xml.dist" \
  2>&1 | tee "$logs/phpunit.log" || status=$?

[ "$status" -eq 0 ] || fail "PHPUnit exited with status $status."
summary="$(tr -d '\r' < "$logs/phpunit.log" | sed '/^[[:space:]]*$/d' | tail -n 1)"
[[ "$summary" =~ ^OK\ \( ]] \
  || fail "PHPUnit did not end with a clean 'OK (...)' summary: $summary"
echo "==> PASSED: $summary"
