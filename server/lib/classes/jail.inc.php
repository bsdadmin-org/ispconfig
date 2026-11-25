<?php

/*
Copyright (c) 2026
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

/*
 * Chroot environments for the jailed shell users and cron jobs of a website on
 * FreeBSD (the counterpart of jailkit: "jail" as in jailkit, not jail(8)).
 *
 * - The environment is the document root of the website. The userland (/bin /lib
 *   /libexec /sbin /usr, with the packages) is mounted read-only and without setuid
 *   with nullfs from a shared base template; etc/, var/ and root/ in the document
 *   root belong to root. devfs (ruleset 4, as in a jail) and the directory of the
 *   MySQL or MariaDB socket (read-only, never a world-writable one such as /tmp)
 *   are mounted too. The mounts are listed in <state_dir>/ispc_web<id>.fstab and
 *   mounted at boot by rc.d/ispconfig_chroot, before sshd and cron start.
 * - Shell users log in to the host's sshd on port 22: sshd chroots the group
 *   ispcjail to <ssh_chroot_dir>/<user>, a symlink of root to the document root,
 *   and starts the session in /home/<user> (the home of the account on the host).
 * - Chrooted cron jobs run from the host's cron with chroot(8) as the website user.
 * - The environment shares the network and the process table of the host, like
 *   jailkit on Linux.
 *
 * Settings (defaults below) can be changed in conf-custom/jail.ini, section [jail].
 * The packages of the template are "Jailkit chrooted applications" (System > Server
 * Config > Jailkit) when it is set; the maintenance cron job (600-jailkit_maintenance)
 * installs and removes packages in the template when the list changes.
 */

class jail {

	const PREFIX = 'ispc_web';
	const RC_SCRIPT = '/usr/local/etc/rc.d/ispconfig_chroot';
	//* {php}: the PHP package of the host (e.g. php85); {db_client}: its MySQL or MariaDB client package
	const DEFAULT_PACKAGES = 'bash git nano rsync {php} {php}-extensions {php}-mysqli {php}-pdo_mysql {php}-curl {php}-mbstring {php}-zip {php}-gd {php}-intl {php}-composer {db_client}';
	//* the value of the jailkit settings that have no counterpart on FreeBSD
	const NOT_USED = 'not used on FreeBSD';

	private $config = null;

	public function config() {
		global $app, $conf;

		if($this->config !== null) return $this->config;

		$this->config = array(
			'base_dir' => '/var/db/ispconfig/jailbase',
			'base_dataset' => '',
			'download_url' => 'https://download.freebsd.org/releases',
			'packages' => self::DEFAULT_PACKAGES,
			'state_dir' => '/var/db/ispconfig/chroot',
			'ssh_chroot_dir' => '/var/db/ispconfig/sshchroot'
		);
		$custom = $conf['rootpath'].'/conf-custom/jail.ini';
		if(is_file($custom)) {
			$ini = parse_ini_file($custom, true, INI_SCANNER_RAW);
			if(is_array($ini) && isset($ini['jail']) && is_array($ini['jail'])) {
				foreach($ini['jail'] as $key => $value) {
					if(array_key_exists($key, $this->config)) $this->config[$key] = trim($value);
				}
			}
		}
		//* the package list of the panel (System > Server Config > Jailkit) comes before conf-custom/jail.ini
		$app->uses('getconf');
		$jailkit = $app->getconf->get_server_config($conf['server_id'], 'jailkit');
		$programs = (is_array($jailkit) && isset($jailkit['jailkit_chroot_app_programs'])) ? trim($jailkit['jailkit_chroot_app_programs']) : '';
		if($programs != '' && $programs != self::NOT_USED) $this->config['packages'] = $programs;
		return $this->config;
	}

	/*
	 * Names and files
	 */

	public function name($domain_id) {
		return self::PREFIX.intval($domain_id);
	}

	public function fstab_file($domain_id) {
		$config = $this->config();
		return $config['state_dir'].'/'.$this->name($domain_id).'.fstab';
	}

	//* symlink of root to the document root, the chrooted cron jobs change into it (it follows a moved website)
	public function root_link($domain_id) {
		$config = $this->config();
		return $config['state_dir'].'/'.$this->name($domain_id).'.root';
	}

	//* the symlink sshd chroots a shell user to (ChrootDirectory <ssh_chroot_dir>/%u)
	public function ssh_link($username) {
		$config = $this->config();
		return $config['ssh_chroot_dir'].'/'.$username;
	}

	public function exists($domain_id) {
		return is_file($this->fstab_file($domain_id));
	}

	//* the template is mounted in the document root
	public function is_mounted($web) {
		global $app;
		return $app->system->is_mountpoint(rtrim($web['document_root'], '/').'/bin');
	}

	//* resolv.conf of an environment: the one of the host (the environment shares its network, 127.0.0.1 included)
	public function resolv_conf() {
		return @file_get_contents('/etc/resolv.conf');
	}

	//* rewrites resolv.conf of an existing environment (the resolver of the host changed)
	public function update_resolv_conf($web) {
		global $app;
		$root = rtrim($web['document_root'], '/');
		if(!$this->etc_ok($root)) return false;
		$content = $this->resolv_conf();
		if($content === false) return false;
		if(@file_get_contents($root.'/etc/resolv.conf') === $content) return true;
		return $app->system->file_put_contents($root.'/etc/resolv.conf', $content) !== false;
	}

	/*
	 * The base template
	 */

	//* path of the base template the chroot environments use, false when none has been built
	public function base_path() {
		$config = $this->config();
		$current = @file_get_contents($config['base_dir'].'/current');
		if($current === false || !preg_match('/^[A-Za-z0-9._-]+$/', trim($current))) return false;
		$path = $config['base_dir'].'/'.trim($current);
		return is_file($path.'/bin/sh') ? $path : false;
	}

	//* ZFS dataset for the templates: <pool of the website dataset>/ispconfig/jailbase
	private function base_dataset() {
		global $app;
		$config = $this->config();
		if($config['base_dataset'] != '') return $config['base_dataset'];
		$datasets = $app->system->get_web_zfs_datasets();
		if(empty($datasets)) return false;
		$pool = explode('/', $datasets[0])[0];
		return $pool.'/ispconfig/jailbase';
	}

	//* the packages of the template, {php} and {db_client} replaced
	public function packages($list = null) {
		$config = $this->config();
		if($list === null) $list = $config['packages'];
		//* the PHP of the server runs this code: its version names the packages (php85 for PHP 8.5)
		$list = str_replace(array('{php}', '{db_client}'), array('php'.PHP_MAJOR_VERSION.PHP_MINOR_VERSION, $this->db_client_package()), $list);
		$packages = preg_split('/[\s,]+/', trim($list), -1, PREG_SPLIT_NO_EMPTY);
		return array_values(array_unique(array_filter($packages, function($p) { return preg_match('/^[A-Za-z0-9][A-Za-z0-9._+\/-]*$/', $p); })));
	}

	/*
	 * Builds a new base template for the running release: base.txz (checked
	 * against MANIFEST), freebsd-update to the running patch level, the packages,
	 * php.ini and the MySQL socket for PHP. {db_client} in the packages is the
 * MySQL or MariaDB client package installed on the host. The dataset is set read-only and
	 * becomes the current template. Returns the path or false.
	 */
	public function build_base($log_callback = null) {
		global $app;

		$config = $this->config();
		$say = function($msg) use ($app, $log_callback) {
			$app->log('jail base: '.$msg, LOGLEVEL_DEBUG);
			if(is_callable($log_callback)) call_user_func($log_callback, $msg);
		};
		$fail = function($msg) use ($app, $log_callback) {
			$app->log('jail base: '.$msg, LOGLEVEL_WARN);
			if(is_callable($log_callback)) call_user_func($log_callback, 'ERROR: '.$msg);
			return false;
		};

		$app->system->exec_safe('freebsd-version -u');
		$out = $app->system->last_exec_out();
		$running = isset($out[0]) ? trim($out[0]) : '';
		if(!preg_match('/^(\d+\.\d+-RELEASE)(-p\d+)?$/', $running, $m)) return $fail('unsupported release '.$running.' (only -RELEASE versions can be downloaded)');
		$release = $m[1];
		$machine = php_uname('m');
		$app->system->exec_safe('uname -p');
		$out = $app->system->last_exec_out();
		$processor = isset($out[0]) ? trim($out[0]) : $machine;
		$arch_path = ($machine == $processor) ? $machine : $machine.'/'.$processor;

		$dataset_parent = $this->base_dataset();
		if($dataset_parent === false) return $fail('the websites are not on ZFS, no dataset for the template');
		$name = $running.'_'.date('YmdHis');
		$dataset = $dataset_parent.'/'.$name;
		$path = $config['base_dir'].'/'.$name;

		$app->system->exec_safe('zfs list -H -o name ? >/dev/null 2>&1', $dataset_parent);
		if($app->system->last_exec_retcode() != 0) {
			$app->system->exec_safe('zfs create -p -o mountpoint=? ? 2>&1', $config['base_dir'], $dataset_parent);
			if($app->system->last_exec_retcode() != 0) return $fail('zfs create '.$dataset_parent.': '.implode(' ', $app->system->last_exec_out()));
		}
		$app->system->exec_safe('zfs create -o mountpoint=? ? 2>&1', $path, $dataset);
		if($app->system->last_exec_retcode() != 0) return $fail('zfs create '.$dataset.': '.implode(' ', $app->system->last_exec_out()));

		//* download and check base.txz
		$download = $config['base_dir'].'/.download/'.$release;
		if(!is_dir($download)) mkdir($download, 0700, true);
		$url = rtrim($config['download_url'], '/').'/'.$arch_path.'/'.$release;
		$say('downloading base.txz of '.$release.' from '.$url);
		$app->system->exec_safe('fetch -q -o ? ? 2>&1', $download.'/MANIFEST', $url.'/MANIFEST');
		if($app->system->last_exec_retcode() != 0) return $this->build_failed($dataset, $fail('fetch MANIFEST: '.implode(' ', $app->system->last_exec_out())));
		$expected = '';
		foreach(file($download.'/MANIFEST') as $line) {
			$parts = explode("\t", $line);
			if($parts[0] == 'base.txz' && isset($parts[1])) $expected = trim($parts[1]);
		}
		if(!is_file($download.'/base.txz') || hash_file('sha256', $download.'/base.txz') !== $expected) {
			$app->system->exec_safe('fetch -q -o ? ? 2>&1', $download.'/base.txz', $url.'/base.txz');
			if($app->system->last_exec_retcode() != 0) return $this->build_failed($dataset, $fail('fetch base.txz: '.implode(' ', $app->system->last_exec_out())));
		}
		if($expected == '' || hash_file('sha256', $download.'/base.txz') !== $expected) return $this->build_failed($dataset, $fail('base.txz does not match the checksum in MANIFEST'));

		$say('extracting base.txz');
		$app->system->exec_safe('tar -xpf ? -C ? 2>&1', $download.'/base.txz', $path);
		if($app->system->last_exec_retcode() != 0) return $this->build_failed($dataset, $fail('extracting base.txz: '.implode(' ', $app->system->last_exec_out())));

		//* at least the host's patch level: freebsd-update installs the newest one, which can be
		//* newer than the host's (a host not yet updated); within a release that is fine
		if($running != $release) {
			$say('updating the template to '.$running.' or newer with freebsd-update');
			$workdir = $config['base_dir'].'/.freebsd-update';
			if(!is_dir($workdir)) mkdir($workdir, 0700, true);
			$app->system->exec_safe('PAGER=cat freebsd-update -b ? -d ? -f ? --currently-running ? --not-running-from-cron fetch install 2>&1',
				$path, $workdir, $path.'/etc/freebsd-update.conf', $release);
			$app->system->exec_safe('? -u', $path.'/bin/freebsd-version');
			$out = $app->system->last_exec_out();
			$patch = function($v) { return preg_match('/-p(\d+)$/', $v, $pm) ? (int)$pm[1] : 0; };
			$template_version = isset($out[0]) ? trim($out[0]) : '';
			if(strpos($template_version, $release) !== 0 || $patch($template_version) < $patch($running)) return $this->build_failed($dataset, $fail('freebsd-update did not bring the template to '.$running.' ('.$template_version.')'));
			if($template_version != $running) $say('the template is at '.$template_version.', newer than the host ('.$running.'): run Do OS-Update for the host');
		}

		//* packages
		$packages = $this->packages();
		if(!empty($packages)) {
			$say('installing packages: '.implode(' ', $packages));
			$args = array_merge(array('ASSUME_ALWAYS_YES=yes pkg -r ? install -y'.str_repeat(' ?', count($packages)).' 2>&1', $path), $packages);
			call_user_func_array(array($app->system, 'exec_safe'), $args);
			if($app->system->last_exec_retcode() != 0) return $this->build_failed($dataset, $fail('pkg install: '.implode(' ', array_slice((array)$app->system->last_exec_out(), -5))));
		}

		$this->configure_template($path);

		$app->system->exec_safe('zfs set readonly=on ? 2>&1', $dataset);
		$app->system->exec_safe('zfs snapshot ? 2>&1', $dataset.'@built');
		file_put_contents($config['base_dir'].'/current', $name."\n");
		$say('template '.$path.' is ready');
		return $path;
	}

	//* php.ini, the MySQL socket and the shells of the template, after packages were installed
	private function configure_template($path) {
		//* PHP: php.ini and the MySQL socket, like on the host
		if(is_file($path.'/usr/local/etc/php.ini-production') && !is_file($path.'/usr/local/etc/php.ini')) {
			copy($path.'/usr/local/etc/php.ini-production', $path.'/usr/local/etc/php.ini');
		}
		if(is_file('/usr/local/etc/php/ispconfig.ini') && is_dir($path.'/usr/local/etc/php')) {
			copy('/usr/local/etc/php/ispconfig.ini', $path.'/usr/local/etc/php/ispconfig.ini');
		}
		//* the mysql client: the MySQL client package has /tmp/mysql.sock compiled in
		$socket = ini_get('mysqli.default_socket');
		if($socket != '' && is_dir($path.'/usr/local/bin') && !is_file($path.'/usr/local/etc/mysql/my.cnf')) {
			if(!is_dir($path.'/usr/local/etc/mysql')) mkdir($path.'/usr/local/etc/mysql', 0755, true);
			file_put_contents($path.'/usr/local/etc/mysql/my.cnf', "# Written by ISPConfig: the socket of the host's server, mounted into the chroot environments\n[client]\nsocket = ".$socket."\n");
			chmod($path.'/usr/local/etc/mysql/my.cnf', 0644);
		}
		//* the shells of the template, the environments get a copy of its etc/
		foreach(array('/usr/local/bin/bash') as $shell) {
			$shells = @file_get_contents($path.'/etc/shells');
			if(is_file($path.$shell) && $shells !== false && strpos($shells, $shell."\n") === false) file_put_contents($path.'/etc/shells', $shells.$shell."\n");
		}
	}

	private function build_failed($dataset, $result) {
		global $app;
		$app->system->exec_safe('zfs destroy -r ? 2>&1', $dataset);
		return $result;
	}

	/*
	 * Chroot environments of the websites
	 */

	//* directories of the environment in the document root: mount points
	/*
	 * Brings the packages of the current template to the package list: installs the
	 * missing ones, removes the ones that were installed explicitly but are no longer
	 * listed (and the dependencies only they needed). The environments mount the
	 * template, so they all see the change; their library path is rewritten. Does
	 * nothing while the list and the template are the ones of the last run
	 * (<state_dir>/template.packages). Returns false on an error (tried again next time).
	 */
	public function sync_packages($log_callback = null) {
		global $app;

		$config = $this->config();
		$path = $this->base_path();
		if($path === false) return true;
		$say = function($msg) use ($app, $log_callback) {
			$app->log('jail packages: '.$msg, LOGLEVEL_DEBUG);
			if(is_callable($log_callback)) call_user_func($log_callback, $msg);
		};
		$fail = function($msg) use ($app, $log_callback) {
			$app->log('jail packages: '.$msg, LOGLEVEL_WARN);
			if(is_callable($log_callback)) call_user_func($log_callback, 'ERROR: '.$msg);
			return false;
		};

		$packages = $this->packages();
		sort($packages);
		$state_file = $config['state_dir'].'/template.packages';
		$state = $path."\n".implode(' ', $packages)."\n";
		if(@file_get_contents($state_file) === $state) return true;

		//* name, origin and automatic flag of the packages of the template
		$app->system->exec_safe('pkg -r ? query ? 2>&1', $path, '%n %o %a');
		if($app->system->last_exec_retcode() != 0) return $fail('pkg query: '.implode(' ', (array)$app->system->last_exec_out()));
		$installed = array();
		foreach((array)$app->system->last_exec_out() as $line) {
			$f = explode(' ', trim($line));
			if(count($f) == 3) $installed[$f[0]] = array('origin' => $f[1], 'automatic' => ($f[2] == '1'));
		}
		$find = function($package) use ($installed) {
			foreach($installed as $name => $p) {
				if($name === $package || $p['origin'] === $package) return $name;
			}
			return false;
		};
		$add = array();
		$mark = array();
		$wanted = array();
		foreach($packages as $package) {
			$name = $find($package);
			if($name === false) $add[] = $package;
			else {
				$wanted[] = $name;
				if($installed[$name]['automatic']) $mark[] = $name;
			}
		}
		$remove = array();
		foreach($installed as $name => $p) {
			if(!$p['automatic'] && !in_array($name, $wanted) && $name != 'pkg') $remove[] = $name;
		}

		if(!empty($add) || !empty($mark) || !empty($remove)) {
			$dataset = $this->base_dataset();
			if($dataset !== false) $dataset .= '/'.basename($path);
			if($dataset !== false) $app->system->exec_safe('zfs set readonly=off ? 2>&1', $dataset);
			$ok = true;
			if(!empty($add)) {
				$say('installing '.implode(' ', $add));
				$args = array_merge(array('ASSUME_ALWAYS_YES=yes pkg -r ? install -y'.str_repeat(' ?', count($add)).' 2>&1', $path), $add);
				call_user_func_array(array($app->system, 'exec_safe'), $args);
				if($app->system->last_exec_retcode() != 0) $ok = $fail('pkg install: '.implode(' ', array_slice((array)$app->system->last_exec_out(), -5)));
			}
			if($ok && !empty($mark)) {
				$args = array_merge(array('pkg -r ? set -y -A 0'.str_repeat(' ?', count($mark)).' 2>&1', $path), $mark);
				call_user_func_array(array($app->system, 'exec_safe'), $args);
			}
			if($ok && !empty($remove)) {
				$say('removing '.implode(' ', $remove));
				$args = array_merge(array('ASSUME_ALWAYS_YES=yes pkg -r ? delete -y'.str_repeat(' ?', count($remove)).' 2>&1', $path), $remove);
				call_user_func_array(array($app->system, 'exec_safe'), $args);
				if($app->system->last_exec_retcode() != 0) $ok = $fail('pkg delete: '.implode(' ', array_slice((array)$app->system->last_exec_out(), -5)));
				else $app->system->exec_safe('ASSUME_ALWAYS_YES=yes pkg -r ? autoremove -y 2>&1', $path);
			}
			if($ok) $this->configure_template($path);
			if($dataset !== false) $app->system->exec_safe('zfs set readonly=on ? 2>&1', $dataset);
			if(!$ok) return false;

			//* new library directories of the packages
			foreach($this->environments() as $web) {
				if($this->is_mounted($web)) $this->update_ld_hints($web);
			}
			$app->log('Packages of the chroot template '.$path.' changed:'.(empty($add) ? '' : ' installed '.implode(' ', $add)).(empty($remove) ? '' : ' removed '.implode(' ', $remove)), LOGLEVEL_DEBUG);
		}
		if(!is_dir($config['state_dir'])) mkdir($config['state_dir'], 0700, true);
		file_put_contents($state_file, $state);
		return true;
	}

	/*
	 * Updates the current template: its base system with freebsd-update -b (the template
	 * is built from base.txz, also on a host whose base system is pkgbase) and its packages
	 * with pkg -r. The environments mount the template, so they have the updates at once;
	 * their library path is rewritten. $log_callback gets the messages and the output of
	 * freebsd-update and pkg. Returns false on an error, else 'updated' or 'current'.
	 */
	public function update_template($log_callback = null) {
		global $app;

		$config = $this->config();
		$path = $this->base_path();
		if($path === false) return 'current';
		$say = function($msg) use ($app, $log_callback) {
			$app->log('jail update: '.$msg, LOGLEVEL_DEBUG);
			if(is_callable($log_callback)) call_user_func($log_callback, 'chroot template: '.$msg);
		};
		$fail = function($msg) use ($app, $log_callback) {
			$app->log('jail update: '.$msg, LOGLEVEL_WARN);
			if(is_callable($log_callback)) call_user_func($log_callback, 'chroot template: ERROR: '.$msg);
			return false;
		};
		$output = function($lines) use ($log_callback) {
			if(is_callable($log_callback)) call_user_func($log_callback, implode("\n", (array)$lines));
		};
		$changed = false;

		$dataset = $this->base_dataset();
		if($dataset !== false) $dataset .= '/'.basename($path);
		if($dataset !== false) $app->system->exec_safe('zfs set readonly=off ? 2>&1', $dataset);
		$ok = true;

		$app->system->exec_safe('? -u', $path.'/bin/freebsd-version');
		$out = (array)$app->system->last_exec_out();
		$before = isset($out[0]) ? trim($out[0]) : '';
		if(preg_match('/^\d+\.\d+-RELEASE(-p\d+)?$/', $before)) {
			$workdir = $config['base_dir'].'/.freebsd-update';
			if(!is_dir($workdir)) mkdir($workdir, 0700, true);
			$app->system->exec_safe('PAGER=cat freebsd-update -b ? -d ? -f ? --currently-running ? --not-running-from-cron fetch install 2>&1',
				$path, $workdir, $path.'/etc/freebsd-update.conf', $before);
			$fu_out = implode("\n", (array)$app->system->last_exec_out());
			$output($fu_out);
			$app->system->exec_safe('? -u', $path.'/bin/freebsd-version');
			$out = (array)$app->system->last_exec_out();
			$after = isset($out[0]) ? trim($out[0]) : '';
			if($after != $before) {
				$say('base system '.$before.' -> '.$after);
				$changed = true;
			}
			elseif(preg_match('/No updates needed|No updates are available/', $fu_out)) $say('base system '.$before.' is up to date');
			else $ok = $fail('freebsd-update of the template: '.implode(' ', array_slice(explode("\n", $fu_out), -3)));
		} else {
			$say('base system: unknown version "'.$before.'", not updated');
		}

		$app->system->exec_safe('ASSUME_ALWAYS_YES=yes pkg -r ? upgrade -y 2>&1', $path);
		$pkg_out = (array)$app->system->last_exec_out();
		$output($pkg_out);
		if($app->system->last_exec_retcode() != 0) $ok = $fail('pkg upgrade of the template: '.implode(' ', array_slice($pkg_out, -3)));
		elseif(preg_grep('/^Number of packages to be (upgraded|installed|reinstalled|downgraded)/', $pkg_out)) {
			$say('packages upgraded');
			$changed = true;
		} else {
			$say('packages up to date');
		}

		$this->configure_template($path);
		if($dataset !== false) $app->system->exec_safe('zfs set readonly=on ? 2>&1', $dataset);
		foreach($this->environments() as $web) {
			if($this->is_mounted($web)) $this->update_ld_hints($web);
		}
		if(!$ok) return false;
		return $changed ? 'updated' : 'current';
	}

	//* the web_domain records of the websites that have an environment
	public function environments() {
		$config = $this->config();
		$webs = array();
		foreach((array)glob($config['state_dir'].'/'.self::PREFIX.'*.fstab') as $file) {
			if(!preg_match('/'.self::PREFIX.'(\d+)\.fstab$/', $file, $m)) continue;
			$web = $this->web(intval($m[1]));
			if(is_array($web)) $webs[] = $web;
		}
		return $webs;
	}

	private function mount_dirs() {
		return array('bin', 'lib', 'libexec', 'sbin', 'usr', 'dev');
	}

	/*
	 * Directory of the MySQL socket (the mysqli default socket of PHP, see
	 * /usr/local/etc/php/ispconfig.ini). Never a world-writable directory such
	 * as /tmp: the users would see the files of everyone in it.
	 */
	private function db_socket_dir() {
		$socket = ini_get('mysqli.default_socket');
		if($socket == '') return false;
		$dir = dirname($socket);
		if(!is_dir($dir) || is_link($dir) || (fileperms($dir) & 0002)) return false;
		return $dir;
	}

	//* The MySQL or MariaDB client package of the host (e.g. mysql84-client), '' if none
	private function db_client_package() {
		global $app;
		$app->system->exec_safe('pkg query -x ? ? 2>/dev/null', '%n', '^(mysql|mariadb)[0-9]+-client$');
		$out = (array)$app->system->last_exec_out();
		return ($app->system->last_exec_retcode() == 0 && isset($out[0]) && preg_match('/^[a-z0-9]+-client$/', $out[0])) ? $out[0] : '';
	}

	/*
	 * Creates (or updates) the chroot environment of a website and mounts it.
	 * $web: the web_domain record (domain_id, domain, document_root, system_user, system_group).
	 */
	public function create($web) {
		global $app;

		$config = $this->config();
		$id = intval($web['domain_id']);
		$root = rtrim($web['document_root'], '/');
		$base = $this->base_path();

		if($base === false) {
			$app->log('No jail base template found in '.$config['base_dir'].', the chroot environment of '.$web['domain'].' was not created. Build it with: php '.$this->script().' build', LOGLEVEL_WARN);
			return false;
		}
		if($root == '' || !is_dir($root) || !$app->system->checkpath($root)) {
			$app->log('Chroot environment of '.$web['domain'].': the document root '.$root.' is not valid.', LOGLEVEL_WARN);
			return false;
		}
		list($uid, $gid) = $this->web_ids($web);
		if($uid === false || $gid === false) {
			$app->log('Chroot environment of '.$web['domain'].': the website user or group does not exist.', LOGLEVEL_WARN);
			return false;
		}

		//* new mounts replace the old ones (e.g. a new template)
		if(!$this->unmount($id, $root)) return false;

		$app->system->web_folder_protection($root, false);

		//* mount points and the environment's own directories, owned by root
		foreach($this->mount_dirs() as $dir) {
			if(!is_dir($root.'/'.$dir)) $app->system->mkdir($root.'/'.$dir, false, 0755);
		}
		foreach(array('var' => 0755, 'var/run' => 0755, 'var/tmp' => 01777, 'root' => 0700) as $dir => $mode) {
			if(!is_dir($root.'/'.$dir)) $app->system->mkdir($root.'/'.$dir, false, $mode);
			@chmod($root.'/'.$dir, $mode);
		}
		$socket_dir = $this->db_socket_dir();
		if($socket_dir !== false && !is_dir($root.$socket_dir)) $app->system->mkdir($root.$socket_dir, false, 0755, true);

		//* etc/ from the template, once; it belongs to root, the users can't change it
		if(!is_file($root.'/etc/master.passwd')) {
			$app->system->exec_safe('cp -a ? ? 2>&1', $base.'/etc/', $root.'/etc');
			$app->system->exec_safe('chown -R root:0 ?', $root.'/etc');
		}
		if(!$this->etc_ok($root)) {
			$app->system->web_folder_protection($root, true);
			return false;
		}
		$this->write_etc($web);

		//* the group and the website user, for the cron jobs and the names of the file owners
		$this->pw($root, 'groupshow ? >/dev/null 2>&1', $web['system_group']);
		if($app->system->last_exec_retcode() != 0) $this->pw($root, 'groupadd ? -g ?', $web['system_group'], $gid);
		$this->pw($root, 'usershow ? >/dev/null 2>&1', $web['system_user']);
		if($app->system->last_exec_retcode() != 0) $this->pw($root, 'useradd ? -u ? -g ? -d / -s /usr/sbin/nologin', $web['system_user'], $uid, $gid);

		//* mounts: the template read-only and without setuid, devfs as in a jail, the database socket directory read-only
		$fstab = '';
		foreach(array('bin', 'lib', 'libexec', 'sbin', 'usr') as $dir) {
			$fstab .= $base.'/'.$dir.' '.$root.'/'.$dir." nullfs ro,nosuid 0 0\n";
		}
		$fstab .= 'devfs '.$root."/dev devfs rw,nosuid,noexec,ruleset=4 0 0\n";
		if($socket_dir !== false) $fstab .= $socket_dir.' '.$root.$socket_dir." nullfs ro,nosuid,noexec 0 0\n";
		if(!is_dir($config['state_dir'])) mkdir($config['state_dir'], 0755, true);
		file_put_contents($this->fstab_file($id), "# ISPConfig chroot environment of ".$web['domain']."\n".$fstab);
		$link = $this->root_link($id);
		if(!is_link($link) || readlink($link) !== $root) {
			if(is_link($link)) unlink($link);
			symlink($root, $link);
		}

		$app->system->web_folder_protection($root, true);

		$this->setup_host();
		if(!$this->mount($web)) return false;
		return $this->update_ld_hints($web);
	}

	/*
	 * The library path of the runtime linker in the environment (/var/run/ld-elf.so.hints),
	 * which rc's ldconfig writes at boot on the host and in a jail: the base directories,
	 * the default ldconfig_paths and the directories the packages of the template list in
	 * /usr/local/libdata/ldconfig. ldconfig of the template runs in the environment.
	 */
	private function update_ld_hints($web) {
		global $app;
		$root = rtrim($web['document_root'], '/');
		$base = $this->base_path();
		$dirs = array('/lib', '/usr/lib', '/usr/lib/compat', '/usr/local/lib', '/usr/local/lib/compat/pkg');
		foreach((array)glob($base.'/usr/local/libdata/ldconfig/*') as $file) {
			foreach((array)@file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
				$line = trim($line);
				if(preg_match('/^\/[A-Za-z0-9._+\/-]+$/', $line) && !in_array($line, $dirs)) $dirs[] = $line;
			}
		}
		$dirs = array_values(array_filter($dirs, function($dir) use ($base) { return is_dir($base.$dir); }));
		if(!is_dir($root.'/var/run')) $app->system->mkdir($root.'/var/run', false, 0755);
		$args = array_merge(array('chroot ? /sbin/ldconfig'.str_repeat(' ?', count($dirs)).' 2>&1', $root), $dirs);
		call_user_func_array(array($app->system, 'exec_safe'), $args);
		if($app->system->last_exec_retcode() != 0 || !is_file($root.'/var/run/ld-elf.so.hints')) {
			$app->log('Writing the library path of the chroot environment of '.$web['domain'].' failed: '.implode(' ', (array)$app->system->last_exec_out()), LOGLEVEL_WARN);
			return false;
		}
		return true;
	}

	//* mounts the file systems of the environment that are not mounted yet
	public function mount($web) {
		global $app;
		$id = intval($web['domain_id']);
		$root = rtrim($web['document_root'], '/');
		if(!$this->exists($id) || !$app->system->checkpath($root)) return false;
		foreach($this->mount_dirs() as $dir) {
			if(is_link($root.'/'.$dir) || !is_dir($root.'/'.$dir)) {
				$app->log('Chroot environment of '.$web['domain'].': '.$root.'/'.$dir.' is not a directory, nothing was mounted.', LOGLEVEL_WARN);
				return false;
			}
		}
		//* mount -a skips what is mounted already
		$app->system->exec_safe('mount -a -F ? 2>&1', $this->fstab_file($id));
		$ok = $this->is_mounted($web) && $app->system->is_mountpoint($root.'/dev');
		if(!$ok) $app->log('Mounting the chroot environment of '.$web['domain'].' failed: '.implode(' ', (array)$app->system->last_exec_out()), LOGLEVEL_WARN);
		return $ok;
	}

	//* resolv.conf and localtime of the environment
	private function write_etc($web) {
		global $app;
		$root = rtrim($web['document_root'], '/');
		$resolv = $this->resolv_conf();
		if($resolv !== false) $app->system->file_put_contents($root.'/etc/resolv.conf', $resolv);
		if(is_file('/etc/localtime')) $app->system->copy('/etc/localtime', $root.'/etc/localtime');
		$app->system->exec_safe('cap_mkdb ? 2>/dev/null', $root.'/etc/login.conf');
	}

	/*
	 * The host's root writes into the environment's etc/ (and pw -R changes its user database):
	 * only when etc/ is a directory of root and no part of the path is a symlink, so that
	 * a symlink placed inside the environment can't redirect a write to a file of the host.
	 */
	private function etc_ok($root) {
		global $app;
		$etc = $root.'/etc';
		clearstatcache();
		if(!$app->system->checkpath($etc) || !is_dir($etc) || fileowner($etc) !== 0
			|| is_link($etc.'/ssh') || is_link($etc.'/master.passwd') || is_link($etc.'/login.conf')) {
			$app->log('The chroot directory '.$etc.' is not a directory of root or contains symlinks, it was not changed.', LOGLEVEL_WARN);
			return false;
		}
		return true;
	}

	/*
	 * The host side: rc.d/ispconfig_chroot mounts the environments at boot, after the
	 * file systems (ZFS) and before sshd and cron; the directory of the sshd symlinks.
	 */
	private function setup_host() {
		global $app;
		$config = $this->config();

		$script = str_replace('{state_dir}', $config['state_dir'].'/'.self::PREFIX, <<<'RC'
#!/bin/sh
# Written by ISPConfig: mounts the chroot environments of the websites
# ({state_dir}*.fstab, see server/lib/classes/jail.inc.php)

# PROVIDE: ispconfig_chroot
# REQUIRE: FILESYSTEMS
# BEFORE: sshd cron

. /etc/rc.subr

name="ispconfig_chroot"
rcvar="ispconfig_chroot_enable"
start_cmd="ispconfig_chroot_start"
stop_cmd=":"
status_cmd="ispconfig_chroot_status"

ispconfig_chroot_start()
{
	for f in {state_dir}*.fstab; do
		[ -f "$f" ] && mount -a -F "$f"
	done
}

ispconfig_chroot_status()
{
	mounted=$(mount -p | awk '{print $2}')
	missing=0
	for f in {state_dir}*.fstab; do
		[ -f "$f" ] || continue
		for m in $(awk '!/^#/ && NF >= 2 {print $2}' "$f"); do
			echo "$mounted" | grep -qx "$m" || { echo "$m is not mounted"; missing=1; }
		done
	done
	[ $missing = 0 ] && echo "${name}: the chroot environments are mounted"
	return $missing
}

load_rc_config $name
: ${ispconfig_chroot_enable:="NO"}
run_rc_command "$1"

RC
		);
		if(@file_get_contents(self::RC_SCRIPT) !== $script) {
			if(!is_dir(dirname(self::RC_SCRIPT))) mkdir(dirname(self::RC_SCRIPT), 0755, true);
			file_put_contents(self::RC_SCRIPT, $script);
			chmod(self::RC_SCRIPT, 0555);
		}
		$app->system->exec_safe('sysrc -n ispconfig_chroot_enable 2>/dev/null');
		$out = $app->system->last_exec_out();
		if(!isset($out[0]) || strtoupper(trim($out[0])) != 'YES') $app->system->exec_safe('sysrc ispconfig_chroot_enable=YES 2>&1');

		if(!is_dir($config['ssh_chroot_dir'])) mkdir($config['ssh_chroot_dir'], 0755, true);
	}

	//* Unmounts the environment (everything below the document root but the log directory)
	public function unmount($domain_id, $root) {
		global $app;
		$root = rtrim($root, '/');
		if($root == '') return false;
		$mounts = array();
		$app->system->exec_safe('mount -p 2>/dev/null');
		foreach((array)$app->system->last_exec_out() as $line) {
			$parts = preg_split('/\s+/', trim($line));
			if(isset($parts[1]) && strpos($parts[1], $root.'/') === 0 && $parts[1] != $root.'/log' && strpos($parts[1], $root.'/log/') !== 0) $mounts[] = $parts[1];
		}
		rsort($mounts);
		foreach($mounts as $mount) $app->system->exec_safe('umount ? 2>&1 || umount -f ? 2>&1', $mount, $mount);
		foreach($mounts as $mount) {
			if($app->system->is_mountpoint($mount)) {
				$app->log('Chroot environment '.$this->name($domain_id).': '.$mount.' is still mounted.', LOGLEVEL_WARN);
				return false;
			}
		}
		return true;
	}

	/*
	 * Removes the environment of a website: unmounts it, deletes its fstab, the sshd
	 * symlinks to it and its directories in the document root (the website's own files stay).
	 */
	public function destroy($web) {
		global $app;
		$config = $this->config();
		$id = intval($web['domain_id']);
		$root = rtrim($web['document_root'], '/');

		if(!$this->unmount($id, $root)) {
			$app->log('The chroot environment of '.$web['domain'].' could not be unmounted, it was not removed.', LOGLEVEL_WARN);
			return false;
		}
		@unlink($this->fstab_file($id));
		if(is_link($this->root_link($id))) unlink($this->root_link($id));
		foreach((array)glob($config['ssh_chroot_dir'].'/*') as $link) {
			if(is_link($link) && rtrim(readlink($link), '/') == $root) unlink($link);
		}

		if($root != '' && is_dir($root) && $app->system->checkpath($root)) {
			$app->system->web_folder_protection($root, false);
			foreach($this->mount_dirs() as $dir) {
				if(is_dir($root.'/'.$dir) && !is_link($root.'/'.$dir)) @rmdir($root.'/'.$dir);
			}
			foreach(array('etc', 'var', 'root') as $dir) {
				if(is_dir($root.'/'.$dir) && !is_link($root.'/'.$dir)) $app->system->remove_tree_one_fs($root.'/'.$dir);
			}
			$app->system->web_folder_protection($root, true);
		}
		$app->log('Removed the chroot environment of '.$web['domain'], LOGLEVEL_DEBUG);
		return true;
	}

	//* the sshd symlinks to a document root that moved point to the new one
	public function move_ssh_links($old_root, $new_root) {
		$config = $this->config();
		$old_root = rtrim($old_root, '/');
		$new_root = rtrim($new_root, '/');
		if($old_root == $new_root || $new_root == '') return;
		foreach((array)glob($config['ssh_chroot_dir'].'/*') as $link) {
			if(is_link($link) && rtrim(readlink($link), '/') == $old_root) {
				unlink($link);
				symlink($new_root, $link);
			}
		}
	}

	/*
	 * Used by the plugins
	 */

	//* the web_domain record of a website on this server
	public function web($domain_id) {
		global $app, $conf;
		return $app->db->queryOneRecord("SELECT domain_id, domain, document_root, system_user, system_group, type FROM web_domain WHERE domain_id = ? AND server_id = ?", $domain_id, $conf['server_id']);
	}

	//* the environment is needed while the website has an active jailed shell user or chrooted cron job
	public function in_use($domain_id) {
		global $app;
		$shell = $app->db->queryOneRecord("SELECT shell_user_id FROM shell_user WHERE parent_domain_id = ? AND chroot = 'jailkit' AND active = 'y'", $domain_id);
		$cron = $app->db->queryOneRecord("SELECT id FROM cron WHERE parent_domain_id = ? AND type = 'chrooted' AND active = 'y'", $domain_id);
		return is_array($shell) || is_array($cron);
	}

	//* creates and mounts the environment of the website unless it is mounted already
	public function ensure($web) {
		if($this->exists($web['domain_id']) && $this->is_mounted($web)) return true;
		return $this->create($web);
	}

	public function remove_if_unused($web) {
		if(!is_array($web) || !$this->exists($web['domain_id']) || $this->in_use($web['domain_id'])) return true;
		return $this->destroy($web);
	}

	/*
	 * Users
	 */

	private function pw($root, $cmd) {
		global $app;
		$args = func_get_args();
		array_shift($args);
		array_shift($args);
		return call_user_func_array(array($app->system, 'exec_safe'), array_merge(array('pw -R ? '.$cmd.' 2>&1', $root), $args));
	}

	/*
	 * Adds or updates a jailed shell user:
	 * - in the environment's user database (names, home /home/<user>, no password),
	 * - on the host: home /home/<user> (where sshd starts the chrooted session), the
	 *   shell, the encrypted password, unlocked,
	 * - the sshd symlink <ssh_chroot_dir>/<user> to the document root.
	 */
	public function set_user($web, $username, $shell, $password_hash) {
		global $app;
		$root = rtrim($web['document_root'], '/');
		$base = $this->base_path();
		list($uid, $gid) = $this->web_ids($web);
		if($uid === false || $gid === false || $base === false) return false;
		if(!$this->etc_ok($root)) return false;

		//* a shell of the template that the host has too
		if($shell == '' || !is_file($base.$shell) || !is_file($shell)) {
			$shell = (is_file($base.'/usr/local/bin/'.basename($shell)) && is_file('/usr/local/bin/'.basename($shell))) ? '/usr/local/bin/'.basename($shell) : '/bin/sh';
		}
		$home = '/home/'.$username;

		$this->pw($root, 'usershow ? >/dev/null 2>&1', $username);
		if($app->system->last_exec_retcode() == 0) {
			//* pw usermod has no -o, it accepts a uid that another user has
			$this->pw($root, 'usermod ? -u ? -g ? -d ? -s ?', $username, $uid, $gid, $home, $shell);
		} else {
			$this->pw($root, 'useradd ? -u ? -o -g ? -d ? -s ?', $username, $uid, $gid, $home, $shell);
		}
		if($app->system->last_exec_retcode() != 0) {
			$app->log('Adding '.$username.' to the chroot environment of '.$web['domain'].' failed: '.implode(' ', (array)$app->system->last_exec_out()), LOGLEVEL_WARN);
			return false;
		}

		//* the account on the host: sshd authenticates it and chroots it (Match Group ispcjail)
		if(!$app->system->usermod($username, 0, 0, $home, $shell)) return false;
		if($password_hash != '') {
			$app->system->set_password_hash($username, $password_hash);
		} else {
			$app->system->exec_safe('pw usershow ? 2>/dev/null', $username);
			$entry = explode(':', (string)implode('', (array)$app->system->last_exec_out()));
			if(isset($entry[1]) && substr($entry[1], 0, 8) == '*LOCKED*') $app->system->exec_safe('pw unlock ? 2>&1', $username);
		}

		$link = $this->ssh_link($username);
		if(!is_link($link) || readlink($link) !== $root) {
			if(is_link($link)) unlink($link);
			if(file_exists($link)) {
				$app->log('Jailed shell user '.$username.': '.$link.' exists and is not a symlink, it was not changed.', LOGLEVEL_WARN);
				return false;
			}
			symlink($root, $link);
		}
		return true;
	}

	//* uid and gid of the website user and group, false when they don't exist
	private function web_ids($web) {
		$pw = posix_getpwnam($web['system_user']);
		$gr = posix_getgrnam($web['system_group']);
		return array($pw !== false ? $pw['uid'] : false, $gr !== false ? $gr['gid'] : false);
	}

	/*
	 * Removes a jailed shell user from the environment and its sshd symlink, and ends
	 * its SSH sessions (by name: the user shares the uid with the website user).
	 * The account on the host is removed or changed by the plugins.
	 */
	public function delete_user($web, $username) {
		global $app;
		$root = rtrim($web['document_root'], '/');
		$link = $this->ssh_link($username);
		if(is_link($link)) unlink($link);
		if(preg_match('/^[A-Za-z0-9._-]+$/', $username)) $app->system->exec_safe('pkill -f ? 2>/dev/null', '^sshd-session: '.str_replace('.', '\\.', $username).'[@ ]');
		if(!is_file($root.'/etc/master.passwd')) return true;
		if(!$this->etc_ok($root)) return false;
		$this->pw($root, 'usershow ? >/dev/null 2>&1', $username);
		if($app->system->last_exec_retcode() != 0) return true;
		$this->pw($root, 'userdel ?', $username);
		return $app->system->last_exec_retcode() == 0;
	}

	/*
	 * A chrooted cron job: the host's cron runs it as root, chroot(8) changes into the
	 * document root (root_link()) and to the website user and group before the shell runs the command.
	 * The command is one quoted argument. A % that is not escaped yet is escaped: cron would end
	 * the root command there (an escaped \% reaches the command as %, as in any cron job).
	 */
	public function cron_command($web, $command) {
		$user = $web['system_user'];
		$group = $web['system_group'];
		return '/usr/bin/env -i PATH=/usr/local/bin:/usr/bin:/bin HOME=/ SHELL=/bin/sh USER='.escapeshellarg($user).' LOGNAME='.escapeshellarg($user)
			.' /usr/sbin/chroot -u '.escapeshellarg($user).' -g '.escapeshellarg($group).' -G '.escapeshellarg($group).' '.escapeshellarg($this->root_link($web['domain_id']))
			.' /bin/sh -c '.preg_replace('/(?<!\\\\)%/', '\\\\%', escapeshellarg($command));
	}

	public function script() {
		global $conf;
		return $conf['rootpath'].'/scripts/ispconfig_jails.php';
	}
}
