<?php
/**
 * Test suite bootstrap for DynamoProvisioner.
 *
 * The suite runs inside a Registry 5 image, with this plugin mounted at
 * local/plugins/DynamoProvisioner, against a test database Registry has been
 * set up on and the plugin activated in. tests/run.sh is the supported way to
 * run it.
 *
 * The Registry root is named here rather than searched for: walking up from a
 * plugin under local/plugins finds no vendor/cakephp/cakephp, since local/
 * sits beside app/, not inside it.
 */

declare(strict_types=1);

$registryRoot = '/srv/comanage-registry/app';

if (!is_file($registryRoot . '/vendor/autoload.php')) {
  fwrite(
    STDERR,
    "No Registry 5 installation at $registryRoot. Run the tests with "
    . "tests/run.sh, which runs them inside a Registry image.\n"
  );
  exit(1);
}

$pluginRoot = dirname(__DIR__);

$loader = require $registryRoot . '/vendor/autoload.php';
$loader->addPsr4('DynamoProvisioner\\', $pluginRoot . '/src/');
$loader->addPsr4('DynamoProvisioner\\Test\\', $pluginRoot . '/tests/');

chdir($registryRoot);

// Registry's own test bootstrap loads config/bootstrap.php, which reads the
// database connection from local/config/database.php.
require $registryRoot . '/tests/bootstrap.php';

// Registry ships a "test" datasource with no host or credentials.
\Cake\Datasource\ConnectionManager::drop('test');
\Cake\Datasource\ConnectionManager::setConfig(
  'test',
  \Cake\Datasource\ConnectionManager::getConfig('default')
);
\Cake\TestSuite\ConnectionHelper::addTestAliases();

// Registry loads active plugins only when a request starts.
\Cake\Core\Plugin::getCollection()->add(new \DynamoProvisioner\DynamoProvisionerPlugin());
