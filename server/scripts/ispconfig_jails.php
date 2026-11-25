<?php

/*
 * FreeBSD chroot environments of the websites for jailed shell users and chrooted
 * cron jobs (see server/lib/classes/jail.inc.php).
 *
 *   php ispconfig_jails.php build    build a new base template for the running release
 *   php ispconfig_jails.php apply    rewrite all environments for the current template and remount them
 *   php ispconfig_jails.php status   list the environments and their shell users
 *   php ispconfig_jails.php packages print the default package list of the template (the installer puts it in the panel)
 *   php ispconfig_jails.php sync     install/remove packages of the template now as listed in the panel
 *                                    (System > Server Config > Jailkit; the cron job does it every 5 minutes)
 *   php ispconfig_jails.php update   freebsd-update and pkg upgrade of the template (Do OS-Update runs it)
 *   php ispconfig_jails.php resolv   rewrite resolv.conf of all environments from the host's (the installer runs it)
 *
 * A template update: build, then apply.
 */

if(PHP_SAPI != 'cli') die("CLI only\n");
if(function_exists('posix_geteuid') && posix_geteuid() !== 0) die("Run this as root.\n");

define('SCRIPT_PATH', dirname(dirname(__FILE__)));
require SCRIPT_PATH.'/lib/config.inc.php';
require SCRIPT_PATH.'/lib/app.inc.php';

set_time_limit(0);
$app->setCaller('ispconfig_jails');
$app->uses('system,getconf,jail');

if(!$app->system->is_freebsd()) die("The chroot environments of this script are only available on FreeBSD.\n");

$command = isset($argv[1]) ? $argv[1] : '';

function jail_webs() {
	global $app;
	return $app->jail->environments();
}

switch($command) {
case 'build':
	$path = $app->jail->build_base(function($msg) { echo $msg."\n"; });
	if($path === false) exit(1);
	echo "Run 'php ".$app->jail->script()." apply' to move the existing environments to the new template.\n";
	break;

case 'apply':
	if($app->jail->base_path() === false) die("No base template, run 'build' first.\n");
	foreach(jail_webs() as $web) {
		echo $web['domain'].': '.($app->jail->create($web) ? 'remounted' : 'FAILED, see the ISPConfig log')."\n";
	}
	break;

case 'status':
	$config = $app->jail->config();
	echo 'Template: '.(($base = $app->jail->base_path()) !== false ? $base : 'none')."\n";
	foreach(jail_webs() as $web) {
		$users = array();
		foreach((array)glob($config['ssh_chroot_dir'].'/*') as $link) {
			if(is_link($link) && rtrim(readlink($link), '/') == rtrim($web['document_root'], '/')) $users[] = basename($link);
		}
		printf("%-30s %-11s %s\n", $web['domain'], $app->jail->is_mounted($web) ? 'mounted' : 'NOT MOUNTED', implode(' ', $users));
	}
	break;

case 'packages':
	//* the default package list of the template, for the panel (System > Server Config > Jailkit)
	echo implode(' ', $app->jail->packages(jail::DEFAULT_PACKAGES))."\n";
	break;

case 'sync':
	if(!$app->jail->sync_packages(function($msg) { echo $msg."\n"; })) exit(1);
	echo "The packages of the template match the list.\n";
	break;

case 'update':
	if($app->jail->update_template(function($msg) { echo $msg."\n"; }) === false) exit(1);
	break;

case 'resolv':
	foreach(jail_webs() as $web) {
		echo $web['domain'].': '.($app->jail->update_resolv_conf($web) ? 'resolv.conf ok' : 'FAILED, see the ISPConfig log')."\n";
	}
	break;

default:
	echo "Usage: php ".basename(__FILE__)." build|apply|status|packages|sync|update|resolv\n";
	exit(2);
}
