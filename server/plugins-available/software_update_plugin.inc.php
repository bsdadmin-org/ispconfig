<?php

/*
Copyright (c) 2007-2012, Till Brehm, projektfarm Gmbh, Oliver Vogel www.muv.com
All rights reserved.

Redistribution and use in source and binary forms, with or without modification,
are permitted provided that the following conditions are met:

    * Redistributions of source code must retain the above copyright notice,
      this list of conditions and the following disclaimer.
    * Redistributions in binary form must reproduce the above copyright notice,
      this list of conditions and the following disclaimer in the documentation
      and/or other materials provided with the distribution.
    * Neither the name of ISPConfig nor the names of its contributors
      may be used to endorse or promote products derived from this software without
      specific prior written permission.

THIS SOFTWARE IS PROVIDED BY THE COPYRIGHT HOLDERS AND CONTRIBUTORS "AS IS" AND
ANY EXPRESS OR IMPLIED WARRANTIES, INCLUDING, BUT NOT LIMITED TO, THE IMPLIED
WARRANTIES OF MERCHANTABILITY AND FITNESS FOR A PARTICULAR PURPOSE ARE DISCLAIMED.
IN NO EVENT SHALL THE COPYRIGHT OWNER OR CONTRIBUTORS BE LIABLE FOR ANY DIRECT,
INDIRECT, INCIDENTAL, SPECIAL, EXEMPLARY, OR CONSEQUENTIAL DAMAGES (INCLUDING,
BUT NOT LIMITED TO, PROCUREMENT OF SUBSTITUTE GOODS OR SERVICES; LOSS OF USE,
DATA, OR PROFITS; OR BUSINESS INTERRUPTION) HOWEVER CAUSED AND ON ANY THEORY
OF LIABILITY, WHETHER IN CONTRACT, STRICT LIABILITY, OR TORT (INCLUDING
NEGLIGENCE OR OTHERWISE) ARISING IN ANY WAY OUT OF THE USE OF THIS SOFTWARE,
EVEN IF ADVISED OF THE POSSIBILITY OF SUCH DAMAGE.
*/

class software_update_plugin {

	var $plugin_name = 'software_update_plugin';
	var $class_name  = 'software_update_plugin';

	//* This function is called during ispconfig installation to determine
	//  if a symlink shall be created for this plugin.
	public function onInstall() {
		global $conf;

		return true;
	}

	/*
	 	This function is called when the plugin is loaded
	*/

	public function onLoad() {
		global $app;
		//* Register for actions
		$app->plugins->registerAction('os_update', $this->plugin_name, 'os_update');
		$app->plugins->registerAction('ispc_update', $this->plugin_name, 'ispc_update');
	}

	/*
	 * ISPConfig update (System > Remote Actions > Do ISPConfig-Update), FreeBSD only: the
	 * package ispconfig-installer (sysutils/ispconfig-installer) makes a boot environment,
	 * upgrades itself and runs update.php with the new release. It runs detached, as
	 * update.php replaces this server code and restarts the services. The server marks the
	 * action ok when this returns (raiseAction knows ok, warning and error); the script sets
	 * it back to pending ("running") and writes its result when it ends. Linux:
	 * ispconfig_update.sh by hand.
	 */
	public function ispc_update($action_name, $data) {
		global $app, $conf;

		$app->uses('system');
		$rec = $app->dbmaster->queryOneRecord("SELECT action_id FROM sys_remoteaction WHERE server_id = ? AND action_type = 'ispc_update' AND action_state = 'pending' ORDER BY action_id LIMIT 1", $conf['server_id']);
		if(!is_array($rec)) return 'error';
		$installer = '/usr/local/sbin/ispconfig-installer';
		if(!$app->system->is_freebsd() || !is_executable($installer)) {
			$app->dbmaster->query("UPDATE sys_remoteaction SET response = ? WHERE action_id = ?", 'error: needs FreeBSD with the package ispconfig-installer (pkg install ispconfig-installer)', $rec['action_id']);
			return 'error';
		}
		$app->system->exec_safe('daemon -f ? panel-update --action ?', $installer, $rec['action_id']);
		if($app->system->last_exec_retcode() != 0) {
			$app->dbmaster->query("UPDATE sys_remoteaction SET response = ? WHERE action_id = ?", 'error: ispconfig-installer did not start', $rec['action_id']);
			return 'error';
		}
		$app->dbmaster->query("UPDATE sys_remoteaction SET response = ? WHERE action_id = ?", 'started (log: /var/log/ispconfig-installer.log)', $rec['action_id']);
		$app->log('ISPConfig update started (ispconfig-installer panel-update, action '.$rec['action_id'].')', LOGLEVEL_DEBUG);
		return 'ok';
	}

	/*
	 * FreeBSD: the recovery point before an update changes anything. A boot environment
	 * holds the root file system: /usr/local (ISPConfig, configurations), /etc and /var/db
	 * with the databases; the chroot template is a dataset of its own and gets a snapshot
	 * of the same name. Websites, mail and logs are separate datasets and stay as they
	 * are. The newest five boot environments named ispconfig-* are kept.
	 */
	private function snapshot_freebsd($label, $run) {
		global $app;

		$app->system->exec_safe('bectl check 2>/dev/null');
		if($app->system->last_exec_retcode() != 0) return false;
		$name = 'ispconfig-'.$label.'_'.date('Ymd-His');
		if($run('bectl create ? 2>&1', $name) != 0) return false;
		$app->system->exec_safe('zfs list -H -o name,mountpoint /var/db/ispconfig/jailbase 2>/dev/null');
		$out = (array)$app->system->last_exec_out();
		$template = (isset($out[0]) && preg_match('/^(\S+)\t\/var\/db\/ispconfig\/jailbase$/', $out[0], $m)) ? $m[1] : '';
		if($template != '') $run('zfs snapshot -r ? 2>&1', $template.'@'.$name);
		//* the newest five stay (the active and the next boot environment are never removed)
		$app->system->exec_safe('bectl list -H -c creation 2>/dev/null');
		$old = array();
		foreach((array)$app->system->last_exec_out() as $line) {
			$f = preg_split('/\s+/', trim($line));
			if(isset($f[1]) && strpos($f[0], 'ispconfig-') === 0 && strpbrk($f[1], 'NR') === false) $old[] = $f[0];
		}
		foreach(array_slice($old, 0, max(0, count($old) - 5)) as $be) {
			$run('bectl destroy -o ? 2>&1', $be);
			if($template != '') $run('zfs destroy -r ? 2>&1', $template.'@'.$be);
		}
		return $name;
	}

	//* Operating system update
	public function os_update($action_name, $data) {
		global $app;

		$app->uses('system');
		$state = 'ok';

		//** Debian and compatible Linux distributions
		if(file_exists('/etc/debian_version')) {
			if(!$this->run_update_command('apt-get update')) $state = 'error';
			//* no questions, changed configuration files are kept
			if(!$this->run_update_command('DEBIAN_FRONTEND=noninteractive apt-get -y -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold upgrade')) $state = 'error';
			$app->log('Execeuted Debian / Ubuntu update', LOGLEVEL_DEBUG);
		}

		//** Redhat, CentOS, Fedora
		if(file_exists('/etc/redhat-release')) {
			if(!$this->run_update_command($app->system->is_installed('dnf') ? 'dnf -y update' : 'yum -y update')) $state = 'error';
		}

		//** Gentoo Linux
		if(file_exists('/etc/gentoo-release')) {
			exec("glsa-check -f --nocolor affected");
			$app->log('Execeuted Gentoo update', LOGLEVEL_DEBUG);
		}

		//** FreeBSD
		if($app->system->is_freebsd()) $state = $this->os_update_freebsd();

		return $state;
	}

	/*
	 * FreeBSD: the base system, then all packages, then the template of the chroot
	 * environments of the websites. The base system is updated with pkg when it is
	 * installed as packages (pkgbase: FreeBSD-runtime and the other FreeBSD-* packages),
	 * else with freebsd-update; the two are never mixed. A boot environment (and a
	 * snapshot of the chroot template) is the recovery point, made before anything
	 * changes; without it nothing is updated. Packages that ispconfig-installer builds
	 * locally (poudriere) are rebuilt before pkg upgrade. When the update changed the base system or packages
	 * of the host, the server reboots a minute later (the running daemons and the kernel
	 * are then the new ones); nothing is rebooted when nothing changed or a step failed.
	 * The output of every step goes to os_update.log in the ISPConfig log directory, a
	 * summary to the response of the action (System > Remote Actions > Do OS-Update).
	 */
	private function os_update_freebsd() {
		global $app, $conf;

		$log_file = $conf['ispconfig_log_dir'].'/os_update.log';
		$errors = array();
		$notes = array();
		$changed = false;
		//* pkg lists what it changes ("Number of packages to be upgraded: 4" and the like)
		$pkg_changed = function() use ($app) {
			return (bool)preg_grep('/^Number of packages to be (upgraded|installed|reinstalled|downgraded)/', (array)$app->system->last_exec_out());
		};
		$log = function($text) use ($log_file) {
			file_put_contents($log_file, date('Y-m-d H:i:s').' '.rtrim($text)."\n", FILE_APPEND);
			@chmod($log_file, 0600);
		};
		//* runs a command (exec_safe arguments), logs its output, returns the exit code
		$run = function(...$args) use ($app, $log) {
			$log('# '.$args[0]);
			call_user_func_array(array($app->system, 'exec_safe'), $args);
			$log(implode("\n", (array)$app->system->last_exec_out()));
			return $app->system->last_exec_retcode();
		};
		$log('OS update started');

		//* the recovery point first (freebsd-update's own boot environment is then turned off)
		$be = $this->snapshot_freebsd('os-update', $run);
		if($be === false) $errors[] = 'boot environment (bectl)';
		else $notes[] = 'boot environment '.$be;

		//* base system
		$app->system->exec_safe('pkg info -e FreeBSD-runtime 2>/dev/null');
		if($app->system->last_exec_retcode() == 0) {
			$app->system->exec_safe('pkg query %R FreeBSD-runtime 2>/dev/null');
			$out = (array)$app->system->last_exec_out();
			$base_repo = (isset($out[0]) && preg_match('/^[A-Za-z0-9._-]+$/', trim($out[0]))) ? trim($out[0]) : 'FreeBSD-base';
			$log('base system: pkgbase (repository '.$base_repo.')');
			if(empty($errors)) {
				if($run('ASSUME_ALWAYS_YES=yes pkg update 2>&1') != 0) $errors[] = 'pkg update';
				elseif($run('ASSUME_ALWAYS_YES=yes pkg upgrade -y -r ? 2>&1', $base_repo) != 0) $errors[] = 'pkg upgrade -r '.$base_repo;
				elseif($pkg_changed()) {
					$changed = true;
					$notes[] = 'base system upgraded';
				}
			}
		} elseif(empty($errors)) {
			$log('base system: freebsd-update');
			//* its configuration without CreateBootEnv: the boot environment exists already
			$fu_conf = tempnam('/tmp', 'freebsd-update.conf.');
			$fu = (string)@file_get_contents('/etc/freebsd-update.conf');
			$fu = preg_replace('/^\s*CreateBootEnv\s.*$/m', '', $fu)."\nCreateBootEnv no\n";
			file_put_contents($fu_conf, $fu);
			if($run('PAGER=cat freebsd-update -f ? --not-running-from-cron fetch 2>&1', $fu_conf) != 0) {
				$errors[] = 'freebsd-update fetch';
			} else {
				//* exits non-zero when there is nothing to install
				$run('PAGER=cat freebsd-update -f ? --not-running-from-cron install 2>&1', $fu_conf);
				$out = implode("\n", (array)$app->system->last_exec_out());
				if(strpos($out, 'No updates are available to install') !== false) {
					//* nothing fetched
				} elseif($app->system->last_exec_retcode() != 0) {
					$errors[] = 'freebsd-update install';
				} else {
					$changed = true;
					$notes[] = 'base system updated';
				}
			}
			@unlink($fu_conf);
		}

		//* packages built locally by ispconfig-installer (database client, options): rebuilt from
		//* the updated ports tree first; a failed build keeps the old ones and is only a warning
		$installer = '/usr/local/sbin/ispconfig-installer';
		$warning = false;
		if(empty($errors) && is_executable($installer) && preg_match('/^BUILD=y$/m', (string)@file_get_contents('/usr/local/etc/ispconfig-installer.conf'))) {
			if($run('? rebuild 2>&1', $installer) == 0) $notes[] = 'local packages rebuilt';
			else {
				$notes[] = 'local package build failed, the old ones stay';
				$warning = true;
			}
		}

		//* all packages (on pkgbase also the base packages, which are current by now)
		if(empty($errors)) {
			if($run('ASSUME_ALWAYS_YES=yes pkg update 2>&1') != 0) $errors[] = 'pkg update';
			elseif($run('ASSUME_ALWAYS_YES=yes pkg upgrade -y 2>&1') != 0) $errors[] = 'pkg upgrade';
			elseif($pkg_changed()) {
				$changed = true;
				$notes[] = 'packages upgraded';
			}
		}

		//* the template of the chroot environments
		if(empty($errors)) {
			$app->uses('jail');
			if($app->jail->base_path() !== false) {
				$template = $app->jail->update_template($log);
				if($template === false) $errors[] = 'chroot template';
				else $notes[] = ($template == 'updated') ? 'chroot template updated' : 'chroot template up to date';
			}
		}

		$app->system->exec_safe('freebsd-version -kr');
		$out = (array)$app->system->last_exec_out();
		$new_kernel = (isset($out[1]) && trim($out[0]) != trim($out[1]));
		$app->system->exec_safe('freebsd-version -u');
		$out = (array)$app->system->last_exec_out();
		if(isset($out[0])) $notes[] = 'userland '.trim($out[0]);

		//* reboot when the host changed; without it the old daemons (and kernel) keep running
		$state = !empty($errors) ? 'error' : ($warning ? 'warning' : 'ok');
		if(empty($errors) && ($changed || $new_kernel)) {
			//* in the background: shutdown waits for the minute, the action has to finish first
			$run('shutdown -r +1 ? >/dev/null 2>&1 &', 'ISPConfig: reboot after the OS update');
			sleep(1);
			$app->system->exec_safe('pgrep -x shutdown');
			if($app->system->last_exec_retcode() == 0) {
				$notes[] = 'rebooting in 1 minute';
			} else {
				$notes[] = 'reboot needed (shutdown failed)';
				$state = 'warning';
			}
		} elseif(!empty($errors) && $new_kernel) {
			$notes[] = 'new kernel installed, not rebooted because of the error';
		} elseif(empty($errors)) {
			$notes[] = 'nothing changed, no reboot';
		}

		$response = $state.(empty($errors) ? '' : ': failed '.implode(', ', $errors)).(empty($notes) ? '' : '; '.implode('; ', $notes)).' (log: '.$log_file.')';
		$log('OS update finished: '.$response);
		if(!empty($errors)) $app->log('OS update '.$response, LOGLEVEL_WARN);

		//* the action being processed is the oldest pending OS update of this server
		$rec = $app->dbmaster->queryOneRecord("SELECT action_id FROM sys_remoteaction WHERE server_id = ? AND action_type = 'os_update' AND action_state = 'pending' ORDER BY action_id LIMIT 1", $conf['server_id']);
		if(is_array($rec)) $app->dbmaster->query("UPDATE sys_remoteaction SET response = ? WHERE action_id = ?", $response, $rec['action_id']);
		return $state;
	}

	//* Runs an update command, logs a warning with the last output lines when it fails
	private function run_update_command($cmd) {
		global $app;

		$app->system->exec_safe($cmd.' 2>&1');
		if($app->system->last_exec_retcode() != 0) {
			$app->log('OS update command failed (exit code '.$app->system->last_exec_retcode().'): '.$cmd."\n".implode("\n", array_slice((array)$app->system->last_exec_out(), -10)), LOGLEVEL_WARN);
			return false;
		}
		return true;
	}

} // end class

?>
