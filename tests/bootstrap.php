<?php
//Runs the plugin's tests with Pouch: the Pouch folder two levels up (this plugin
//installed as plugins/square), or the one in POUCH_DIR
define('PLUGIN_ROOT', dirname(__DIR__));
$pouch = getenv('POUCH_DIR') ?: dirname(PLUGIN_ROOT, 2);
if(!is_file($pouch.'/tests/bootstrap.php')){
	fwrite(STDERR, "Pouch wasn't found at $pouch. Install this plugin as plugins/square in a Pouch checkout, or set POUCH_DIR.\n");
	exit(1);
}
require $pouch.'/tests/bootstrap.php';

//Pouch knows a plugin by its folder's name, so wherever this one is checked out,
//the tests see it as "square" in a folder of its own
$plugins = sys_get_temp_dir().'/pouch-square-tests-'.getmypid();
@mkdir($plugins);
@symlink(PLUGIN_ROOT, $plugins.'/square');
PouchPlugins::$dir = $plugins;
register_shutdown_function(function() use ($plugins){
	@unlink($plugins.'/square');
	@rmdir($plugins);
});
