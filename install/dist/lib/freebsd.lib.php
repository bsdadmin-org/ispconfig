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
	FreeBSD installer. Loaded for id and baseid "freebsd" (see get_distname()),
	with the paths from dist/conf/freebsd15.conf.php.

	Only steps that need different behaviour on FreeBSD are overridden here.
	Users and groups (pw), services (service/sysrc) and the root group (gid 0)
	are handled in installer_base.
*/

class installer extends installer_base
{

	//* Runs first: prepare PHP before the installer connects to the database
	public function check_prerequisites() {
		global $conf;

		parent::check_prerequisites();

		//* install.php creates the log directory after this step, ilog() needs it now
		if(!is_dir($conf['ispconfig_log_dir'])) mkdir($conf['ispconfig_log_dir'], 0755, true);

		//* The php packages install php.ini-production and php.ini-development, but no php.ini
		$php_ini = '/usr/local/etc/php.ini';
		if(!is_file($php_ini) && is_file($php_ini.'-production')) {
			copy($php_ini.'-production', $php_ini);
			chmod($php_ini, 0644);
			ilog('Created '.$php_ini.' from '.$php_ini.'-production');
			swriteln('Created '.$php_ini.' from php.ini-production');
		}

		/*
		 * PHP's built-in default MySQL socket is not where the MariaDB and MySQL
		 * ports put it. Set it for this process, and in a drop-in file that
		 * php-fpm and the php CLI (server.sh, cron.sh) read from /usr/local/etc/php/.
		 */
		$socket = $this->mysql_socket();
		$conf['mysql']['socket'] = $socket;
		if($socket != '') {
			ini_set('mysqli.default_socket', $socket);
			ini_set('pdo_mysql.default_socket', $socket);

			$dropin = '/usr/local/etc/php/ispconfig.ini';
			if(is_dir(dirname($dropin))) {
				$content = "; Written by the ISPConfig installer\n"
					. "mysqli.default_socket = " . $socket . "\n"
					. "pdo_mysql.default_socket = " . $socket . "\n";
				if(!is_file($dropin) || file_get_contents($dropin) != $content) {
					wf($dropin, $content);
					chmod($dropin, 0644);
					ilog('Wrote '.$dropin.' (MySQL socket '.$socket.')');
				}
			}
		}
	}

	/*
	 * The socket of the local MySQL or MariaDB server, as mysqld reports it.
	 * The MySQL package puts it in /tmp. The chroot environments of the websites mount the directory
	 * of the socket, so a socket in a world-writable directory is moved to
	 * $conf['mysql']['socket'] (/var/run/mysql/mysql.sock, where MariaDB has
	 * it): the socket lines of the my.cnf files are changed (a backup is kept
	 * as <file>~) and a running server is restarted.
	 */
	private function mysql_socket() {
		global $conf;

		$want = $conf['mysql']['socket'];
		$mysqld = '/usr/local/libexec/mysqld';
		if($want == '' || !is_executable($mysqld)) return $want;	// no local server

		$this->exec_safe('? --verbose --help 2>/dev/null', $mysqld);
		$out = (array)$this->last_exec_out();
		$socket = '';
		$files = array();
		foreach($out as $i => $line) {
			if(preg_match('/^socket\s+(\/\S+)$/', $line, $m)) $socket = $m[1];
			if(strpos($line, 'Default options are read from') === 0 && isset($out[$i + 1])) {
				foreach(preg_split('/\s+/', trim($out[$i + 1])) as $f) if(substr($f, 0, 1) == '/' && is_file($f)) $files[] = $f;
			}
		}
		if($socket == '' || $socket == $want) return $want;
		$dir = dirname($socket);
		if(!is_dir($dir) || !(fileperms($dir) & 0002)) return $socket;	// the admin's location, not world-writable

		swriteln('Moving the MySQL socket from '.$socket.' to '.$want.' (the chroot environments of the websites mount its directory)');
		$changed = false;
		foreach($files as $f) {
			$content = file_get_contents($f);
			$new = preg_replace('/^(\s*socket\s*=\s*)'.preg_quote($socket, '/').'(\s*(#.*)?)$/m', '${1}'.$want.'${2}', $content);
			if($new !== null && $new != $content) {
				copy($f, $f.'~');
				wf($f, $new);
				ilog('Changed the socket in '.$f.' to '.$want);
				$changed = true;
			}
		}
		if(!$changed) {
			//* the compiled default: set it in the server's main my.cnf
			$f = '/usr/local/etc/mysql/my.cnf';
			if(is_file($f)) copy($f, $f.'~');
			if(!is_dir(dirname($f))) mkdir(dirname($f), 0755, true);
			$content = is_file($f) ? rtrim(file_get_contents($f))."\n\n" : '';
			wf($f, $content."# Written by the ISPConfig installer: the socket out of ".$dir."\n[client]\nsocket = ".$want."\n\n[mysqld]\nsocket = ".$want."\n");
			chmod($f, 0644);
			ilog('Added the socket '.$want.' to '.$f);
		}

		$rundir = dirname($want);
		if(!is_dir($rundir)) mkdir($rundir, 0755, true);
		if(is_user('mysql')) {
			chown($rundir, 'mysql');
			chgrp($rundir, 'mysql');
		}

		$this->exec_safe('service mysql-server onestatus >/dev/null 2>&1');
		if($this->last_exec_retcode() == 0) {
			$this->exec_safe('service mysql-server onerestart 2>&1');
			for($i = 0; $i < 30 && !file_exists($want); $i++) sleep(1);
			if(!file_exists($want)) swriteln('WARNING: MySQL did not create its socket '.$want.' after the restart, see its error log in /var/db/mysql');
		}
		return $want;
	}

	/*
	 * Starter client templates and directive snippets (tpl/freebsd/panel_starter.inc.php),
	 * called by install.php on a fresh install, not by update.php. Each table is
	 * only filled when it is empty, so nothing of the admin's is changed. The
	 * rows belong to the admin (sys_userid 1), as if created in the panel.
	 */
	public function add_panel_starter() {
		global $conf;

		if(empty($conf['services']['web']) || !is_object($this->dbmaster)) return;
		$file = 'dist/tpl/freebsd/panel_starter.inc.php';
		if(!is_file($file)) return;

		$server_id = intval($conf['server_id']);
		$services = array();
		foreach(array('web', 'mail', 'dns', 'db') as $s) $services[$s] = !empty($conf['services'][$s]);
		$web_server = !empty($conf['nginx']['installed']) ? 'nginx' : 'apache';
		$ftp = !empty($conf['pureftpd']['installed']);
		$starter = include $file;

		$owner = array('sys_userid' => 1, 'sys_groupid' => 1, 'sys_perm_user' => 'riud', 'sys_perm_group' => 'riud', 'sys_perm_other' => '');
		foreach($starter as $table => $rows) {
			$rec = $this->dbmaster->queryOneRecord('SELECT COUNT(*) AS cnt FROM ??', $table);
			if(!is_array($rec) || $rec['cnt'] > 0) continue;
			foreach($rows as $row) {
				$row = array_merge($owner, $row);
				$sql = 'INSERT INTO ?? ('.implode(', ', array_fill(0, count($row), '??')).') VALUES ('.implode(', ', array_fill(0, count($row), '?')).')';
				$params = array_merge(array($sql, $table), array_keys($row), array_values($row));
				call_user_func_array(array($this->dbmaster, 'query'), $params);
			}
			swriteln('Added '.count($rows).' starter '.($table == 'client_template' ? 'client templates' : 'directive snippets').' to the panel');
			ilog('Added '.count($rows).' rows to '.$table.' from '.$file);
		}
	}

	/*
	 * SFTP for the website shell users that are not jailed: on FreeBSD they
	 * never get a shell on the host. They are members of the group ispcsftp,
	 * their home in the user database is the shell user directory (owned by
	 * root, as ChrootDirectory requires), and sshd chroots them there with
	 * internal-sftp, starting in home/<user> like the Linux setup.
	 */
	public function configure_dist() {
		//* update.php does not enable services (Linux packages are enabled on installation), e.g. after a web server switch
		foreach($this->configured_init_scripts() as $unit) $this->enable_service($unit);

		$this->add_group('ispcsftp');
		$this->add_group('ispcjail');
		$this->configure_sshd_sftp();
		$this->configure_acme_cron();
		$this->configure_awstats();
		$this->configure_server_config_paths();
		$this->configure_jails();
		$this->check_pf_hooks();
		$this->configure_resolver();
		$this->configure_panel_path();
	}

	/*
	 * php-fpm starts the pools without environment (clear_env), so the panel has no PATH.
	 * The which(1) of FreeBSD only searches PATH (the one of Linux is a shell script and
	 * falls back to the shell's default), and the panel's checks for commands such as the
	 * backup compressors (system::is_installed()) would find nothing. The pools of the
	 * panel and the apps vhost get the PATH of the packages and the base system.
	 */
	private function configure_panel_path() {
		global $conf;
		$line = 'env[PATH] = /usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';
		$changed = false;
		foreach(array('ispconfig', 'apps') as $pool) {
			$file = $conf['nginx']['php_fpm_pool_dir'].'/'.$pool.'.conf';
			$content = @file_get_contents($file);
			if($content === false || preg_match('/^\s*env\[PATH\]\s*=/m', $content)) continue;
			wf($file, rtrim($content, "\n")."\n\n; added by ISPConfig: the pool has no environment (clear_env)\n".$line."\n");
			$changed = true;
		}
		if($changed) $this->exec_safe('service ? onestatus >/dev/null 2>&1 && service ? onereload 2>&1', $conf['nginx']['php_fpm_init_script'], $conf['nginx']['php_fpm_init_script']);
	}

	//* the command of the process that listens on 127.0.0.1:53 (UDP), '' when none does
	private function loopback_dns_owner() {
		$this->exec_safe('sockstat -4 -l -q -P udp -p 53 2>/dev/null');
		foreach((array)$this->last_exec_out() as $line) {
			$f = preg_split('/\s+/', trim($line));
			if(isset($f[5]) && $f[5] == '127.0.0.1:53') return $f[1];
		}
		return '';
	}

	/*
	 * local_unbound (FreeBSD base system) is the recursive resolver of the host on 127.0.0.1
	 * and ::1 (libc, postfix, rspamd, the chroot environments of the websites). It resolves from
	 * the root servers itself: RBLs refuse queries that come through public resolvers.
	 * BIND only serves the zones of ISPConfig on the other addresses (configure_bind()).
	 * Kept as it is: an unbound.conf that ISPConfig did not write, another resolver on
	 * 127.0.0.1 and a name_servers setting of the admin in resolvconf.conf.
	 */
	private function configure_resolver() {
		global $conf;

		if(empty($conf['services']['mail']) && empty($conf['services']['dns']) && empty($conf['services']['web'])) return;
		if(!is_executable('/usr/sbin/local-unbound')) {
			swriteln('NOTE: local-unbound is missing (WITHOUT_UNBOUND?), configure a recursive resolver on 127.0.0.1 for rspamd and postfix.');
			return;
		}

		$header = '# Written by ISPConfig';
		$unbound_conf = '/var/unbound/unbound.conf';
		$old = @file_get_contents($unbound_conf);
		if($old !== false && strpos($old, $header) !== 0) {
			swriteln('NOTE: '.$unbound_conf.' was not written by ISPConfig and is kept. ISPConfig expects a recursive resolver on 127.0.0.1.');
			return;
		}

		$owner = $this->loopback_dns_owner();
		if($owner == 'named' && is_file($conf['bind']['named_conf_path']) && strpos(file_get_contents($conf['bind']['named_conf_path']), 'listen-on { !127.0.0.1;') !== false) {
			//* BIND was configured to leave the loopback addresses, it still listens with the old configuration
			$this->exec_safe('service named reload 2>&1');
			for($i = 0; $i < 10 && ($owner = $this->loopback_dns_owner()) == 'named'; $i++) sleep(1);
		}
		if($owner != '' && strpos($owner, 'local-unb') !== 0) {
			swriteln('NOTE: '.$owner.' listens on 127.0.0.1:53, local_unbound is not configured. ISPConfig expects a recursive resolver there that does not serve the zones of ISPConfig.');
			return;
		}

		$this->exec_safe('ifconfig lo0 inet6 2>/dev/null');
		$has_v6 = strpos(implode("\n", (array)$this->last_exec_out()), 'inet6 ::1 ') !== false;

		$content = $header.": recursive resolver of this host.\n"
			."# BIND (if installed) only serves the zones of ISPConfig on the other addresses.\n"
			."# Local additions (e.g. a stub-zone for a zone that is not delegated): /var/unbound/conf.d/*.conf\n"
			."server:\n"
			."\tusername: unbound\n"
			."\tdirectory: /var/unbound\n"
			."\tchroot: /var/unbound\n"
			."\tpidfile: /var/run/local_unbound.pid\n"
			."\tauto-trust-anchor-file: /var/unbound/root.key\n"
			."\tso-sndbuf: 0\n"
			."\thide-identity: yes\n"
			."\thide-version: yes\n"
			."\tinterface: 127.0.0.1\n"
			.($has_v6 ? "\tinterface: ::1\n" : '')
			."\n"
			."remote-control:\n"
			."\tcontrol-enable: yes\n"
			."\tcontrol-interface: /var/run/local_unbound.ctl\n"
			."\tcontrol-use-cert: no\n"
			."\n"
			."include: /var/unbound/conf.d/*.conf\n";
		if(!is_dir('/var/unbound/conf.d')) mkdir('/var/unbound/conf.d', 0755, true);
		if($old !== $content) {
			wf($unbound_conf, $content);
			chmod($unbound_conf, 0644);
			ilog('Wrote '.$unbound_conf);
		}

		$this->enable_service('local_unbound');
		$this->exec_safe('service local_unbound restart 2>&1');
		foreach((array)$this->last_exec_out() as $line) ilog('local_unbound: '.$line);

		//* resolv.conf only points to unbound when it answers
		$ok = false;
		for($i = 0; $i < 10 && !$ok; $i++) {
			$this->exec_safe('drill @127.0.0.1 . SOA 2>/dev/null');
			$ok = strpos(implode("\n", (array)$this->last_exec_out()), 'rcode: NOERROR') !== false;
			if(!$ok) sleep(2);
		}
		if(!$ok) {
			swriteln('WARNING: local_unbound does not answer on 127.0.0.1, /etc/resolv.conf was not changed. rspamd needs a recursive resolver on 127.0.0.1.');
			return;
		}

		//* resolvconf(8) (DHCP, router advertisements) writes resolv.conf: only the local resolver, the search domains stay dynamic
		$resolvconf_conf = '/etc/resolvconf.conf';
		$rc = @file_get_contents($resolvconf_conf);
		if($rc === false || !preg_match('/^\s*name_servers=/m', $rc)) {
			wf($resolvconf_conf, ($rc === false ? '' : rtrim($rc)."\n")."# Added by ISPConfig: local_unbound is the resolver of this host\nname_servers=\"127.0.0.1\"\n");
			ilog('Set name_servers=127.0.0.1 in '.$resolvconf_conf);
		} elseif(!preg_match('/^\s*name_servers="?127\.0\.0\.1"?\s*$/m', $rc)) {
			swriteln('NOTE: name_servers in '.$resolvconf_conf.' was kept; ISPConfig expects 127.0.0.1 (local_unbound).');
		}
		$this->exec_safe('resolvconf -u 2>&1');
		$resolv = (string)@file_get_contents('/etc/resolv.conf');
		if(!preg_match('/^nameserver\s+127\.0\.0\.1\s*$/m', $resolv)) {
			//* no resolvconf data (static configuration): the other name servers are commented out
			if(!is_file('/etc/resolv.conf~') && $resolv != '') copy('/etc/resolv.conf', '/etc/resolv.conf~');
			$new = preg_replace('/^(nameserver\s)/m', '# $1', $resolv);
			wf('/etc/resolv.conf', rtrim($new)."\nnameserver 127.0.0.1\n");
			ilog('Pointed /etc/resolv.conf to 127.0.0.1');
		}

		//* the chroot environments copy the resolver setting of the host (see jail::resolv_conf())
		$script = $conf['ispconfig_install_dir'].'/server/scripts/ispconfig_jails.php';
		if(!empty($conf['services']['web']) && is_file($script)) {
			$this->exec_safe('php -q ? resolv 2>&1', $script);
			foreach((array)$this->last_exec_out() as $line) ilog('jails: '.$line);
		}
	}

	/*
	 * The awstats package keeps its model config next to awstats.pl, with DirData="."
	 * and DirIcons="/awstatsicons". ISPConfig includes awstats.model.conf from
	 * awstats_conf_dir in the website configs, and the web server templates alias the
	 * icons at /awstats-icon (Debian's DirIcons), so a copy with the data directory of
	 * the dist config and that icon path goes there. An existing copy is kept; only the
	 * settings that still have the package defaults are changed (also on update).
	 */
	private function configure_awstats() {
		global $conf;

		$model = dirname($conf['awstats']['pl']).'/awstats.model.conf';
		if(!is_file($conf['awstats']['pl']) || !is_file($model)) return;

		if(!is_dir($conf['awstats']['data_dir'])) mkdir($conf['awstats']['data_dir'], 0755, true);
		if(!is_dir($conf['awstats']['conf_dir'])) mkdir($conf['awstats']['conf_dir'], 0755, true);
		$target = $conf['awstats']['conf_dir'].'/awstats.model.conf';
		$content = is_file($target) ? rf($target) : rf($model);
		$new = preg_replace(
			array('/^DirData=("\.?"|\.)?[ \t]*$/m', '/^DirIcons="\/awstatsicons"[ \t]*$/m'),
			array('DirData="'.$conf['awstats']['data_dir'].'"', 'DirIcons="/awstats-icon"'),
			$content);
		if(is_file($target) && $new == $content) return;
		wf($target, $new);
		chmod($target, 0644);
		ilog('Wrote '.$target);
	}

	public function find_installed_apps() {
		global $conf;
		parent::find_installed_apps();
		//* pf is in the base system, the firewall rules go to a pf anchor
		if(is_installed('pfctl')) $conf['pf']['installed'] = true;
	}

	/*
	 * getmail (Email > Fetchmail, package py312-getmail6): the user getmail owns the
	 * config directory, which the getmail plugin writes the account files to, and runs
	 * run-getmail.sh from its crontab (install_ispconfig(), install_crontab()). The
	 * upstream version runs useradd, which FreeBSD doesn't have.
	 */
	public function configure_getmail() {
		global $conf;

		$config_dir = $conf['getmail']['config_dir'];
		if(!is_dir($config_dir)) mkdir($config_dir, 0700, true);
		if(!is_user('getmail')) {
			$this->exec_safe('pw useradd ? -d ? -s /usr/sbin/nologin -c ? 2>&1', 'getmail', $config_dir, 'ISPConfig getmail');
			if($this->last_exec_retcode() != 0) {
				swriteln('WARNING: the user getmail could not be created: '.implode(' ', (array)$this->last_exec_out()));
				return;
			}
		}
		$this->exec_safe('chown -R getmail:getmail ? 2>&1', $config_dir);
		$this->exec_safe('chmod -R u=rwX,go= ? 2>&1', $config_dir);
	}

	/*
	 * The firewall of System > Firewall writes its rules to the pf anchor ispconfig/firewall
	 * (firewall_plugin). pf itself and an existing pf.conf are the admin's: check_pf_hooks()
	 * prints the lines the pf.conf needs (or writes a default pf.conf and enables pf when there is none).
	 */
	public function configure_pf_firewall() {
		//* without a pf.conf, configure_dist() writes the default one and enables pf
		if(!file_exists('/etc/pf.conf') && !is_link('/etc/pf.conf')) return;
		$this->exec_safe('sysrc -n pf_enable 2>/dev/null');
		$out = (array)$this->last_exec_out();
		if(!isset($out[0]) || strtoupper(trim($out[0])) != 'YES') {
			swriteln('NOTE: pf is not enabled (pf_enable in /etc/rc.conf), the ISPConfig firewall rules have no effect without it.');
		}
	}

	/*
	 * Jailed shell users and cron jobs run in chroot environments of the websites
	 * (server/lib/classes/jail.inc.php). Builds the base template of the environments
	 * when there is none.
	 */
	private function configure_jails() {
		global $conf;

		if(empty($conf['services']['web'])) return;
		$script = $conf['ispconfig_install_dir'].'/server/scripts/ispconfig_jails.php';
		if(!is_file($script)) return;
		$this->configure_jailkit_settings($script);

		$this->exec_safe('php -q ? status 2>&1', $script);
		$out = (array)$this->last_exec_out();
		if(isset($out[0]) && $out[0] == 'Template: none') {
			swriteln('Building the base template of the chroot environments (base.txz, freebsd-update, packages), this takes a few minutes ...');
			$this->exec_safe('php -q ? build 2>&1', $script);
			foreach((array)$this->last_exec_out() as $line) ilog('jail base: '.$line);
			if($this->last_exec_retcode() != 0) {
				swriteln('WARNING: the jail template could not be built, see '.$conf['ispconfig_log_dir'].'/install.log. Jailed shell users and cron jobs need it: php '.$script.' build');
			}
		}
	}

	//* the config of this server (server.config) as an array, false when there is none
	private function server_config_get() {
		global $conf;
		$rec = $this->db->queryOneRecord("SELECT config FROM ?? WHERE server_id = ?", $conf['mysql']['database'].'.server', $conf['server_id']);
		if(!is_array($rec)) return false;
		$ini = ini_to_array(stripslashes($rec['config']));
		return is_array($ini) ? $ini : false;
	}

	//* writes the config of this server, also to the master database of a multiserver setup
	private function server_config_set($ini) {
		global $conf;
		$new_ini = array_to_ini($ini);
		$this->db->query("UPDATE ?? SET config = ? WHERE server_id = ?", $conf['mysql']['database'].'.server', $new_ini, $conf['server_id']);
		if(isset($this->dbmaster) && $this->db->dbHost != $this->dbmaster->dbHost) {
			$this->dbmaster->query("UPDATE ?? SET config = ? WHERE server_id = ?", $conf['mysql']['master_database'].'.server', $new_ini, $conf['server_id']);
		}
	}

	/*
	 * FreeBSD paths in the server config where upstream's server.ini.master has Linux ones.
	 * update.php keeps the old values of the server config, so a value is replaced only
	 * while it is the upstream default (or the earlier FreeBSD one), never one the admin set:
	 * - cron: crontab_dir /usr/local/etc/cron.d (cron(8): the directory for third-party
	 *   software). The cron files ISPConfig wrote to /etc/cron.d are moved there.
	 * - web: php_open_basedir without /srv/www, /usr/share/php* and the Debian phpMyAdmin
	 *   paths (new websites get it; existing ones keep theirs).
	 * - vlogger: config_dir where the installer writes vlogger-dbi.conf.
	 */
	private function configure_server_config_paths() {
		global $conf;

		$crontab_dir = $conf['cron']['crontab_dir'];
		if(!is_dir($crontab_dir)) mkdir($crontab_dir, 0755, true);

		$ini = $this->server_config_get();
		if($ini === false) return;
		$upstream = ini_to_array(rf('tpl/server.ini.master'));
		$changed = array();

		$old_dir = isset($ini['cron']['crontab_dir']) ? rtrim($ini['cron']['crontab_dir'], '/') : '';
		if($old_dir == '/etc/cron.d' && $crontab_dir != $old_dir) {
			foreach((array)glob($old_dir.'/ispc_*') as $file) {
				if(!is_file($file) || is_link($file)) continue;
				$target = $crontab_dir.'/'.basename($file);
				if(file_exists($target)) {
					ilog('Not moved, '.$target.' exists: '.$file);
					continue;
				}
				if(rename($file, $target)) ilog('Moved '.$file.' to '.$crontab_dir);
			}
			$ini['cron']['crontab_dir'] = $crontab_dir;
			$changed[] = 'crontab_dir '.$crontab_dir;
		}
		//* PHP runs only in php-fpm on FreeBSD (nginx and Apache): the upstream default
		//* handler fast-cgi (mod_fcgid) made the website form preselect a mode that isn't
		//* offered, so a new website showed "Disabled"
		if(!isset($ini['web']['php_handler']) || $ini['web']['php_handler'] == '' || $ini['web']['php_handler'] == 'fast-cgi') {
			$ini['web']['php_handler'] = 'php-fpm';
			$changed[] = 'php_handler php-fpm';
		}
		if(!empty($conf['web']['php_open_basedir']) && isset($ini['web']['php_open_basedir'])
			&& $ini['web']['php_open_basedir'] == $upstream['web']['php_open_basedir']) {
			$ini['web']['php_open_basedir'] = $conf['web']['php_open_basedir'];
			$changed[] = 'php_open_basedir';
		}
		if(isset($ini['vlogger']['config_dir']) && $ini['vlogger']['config_dir'] == $upstream['vlogger']['config_dir']
			&& $conf['vlogger']['config_dir'] != $upstream['vlogger']['config_dir']) {
			$ini['vlogger']['config_dir'] = $conf['vlogger']['config_dir'];
			$changed[] = 'vlogger config_dir';
		}
		if(empty($changed)) return;
		$this->server_config_set($ini);
		ilog('Server config set to FreeBSD paths: '.implode(', ', $changed));
	}

	/*
	 * System > Server Config > Jailkit on FreeBSD: "Jailkit chrooted applications" is the
	 * package list of the template of the chroot environments (jail.inc.php). An empty list
	 * gets the default (with the MySQL or MariaDB client of the host). The jk_init sections
	 * and the cron programs have no counterpart: the upstream (Linux) defaults are replaced
	 * by "not used on FreeBSD". Values the admin changed are kept. update.php keeps the old
	 * values of the server config, so this also corrects existing installs.
	 */
	private function configure_jailkit_settings($script) {
		global $conf;

		$ini = $this->server_config_get();
		if($ini === false) return;
		$upstream = ini_to_array(rf('tpl/server.ini.master'));
		$not_used = 'not used on FreeBSD';
		$changed = false;

		$programs = isset($ini['jailkit']['jailkit_chroot_app_programs']) ? trim($ini['jailkit']['jailkit_chroot_app_programs']) : '';
		if($programs == '' || $programs == trim($upstream['jailkit']['jailkit_chroot_app_programs'])) {
			$this->exec_safe('php -q ? packages 2>/dev/null', $script);
			$out = (array)$this->last_exec_out();
			if($this->last_exec_retcode() == 0 && isset($out[0]) && preg_match('/^[A-Za-z0-9._+\/ -]+$/', trim($out[0]))) {
				$ini['jailkit']['jailkit_chroot_app_programs'] = trim($out[0]);
				$changed = true;
			}
		}
		foreach(array('jailkit_chroot_app_sections', 'jailkit_chroot_cron_programs') as $key) {
			$value = isset($ini['jailkit'][$key]) ? trim($ini['jailkit'][$key]) : '';
			if($value == '' || $value == trim($upstream['jailkit'][$key])) {
				if($value != $not_used) {
					$ini['jailkit'][$key] = $not_used;
					$changed = true;
				}
			}
		}
		if(!$changed) return;

		$this->server_config_set($ini);
		ilog('Jailkit settings of the server config set for FreeBSD: '.$ini['jailkit']['jailkit_chroot_app_programs']);
	}

	/*
	 * An existing pf.conf of the admin is not changed, only checked for the lines that hook
	 * in the anchor of the ISPConfig firewall. Without a pf.conf the installer writes a
	 * default one (default_pf_conf()), enables pf in rc.conf and starts it. The anchor files the pf.conf loads are created
	 * empty when missing, a missing file would stop pf from loading the pf.conf.
	 */
	private function check_pf_hooks() {
		global $conf;

		//* the anchor and file of the firewall as in system::pf_firewall_anchor()
		$hooks = array(
			'anchor "ispconfig/*"',
			'load anchor "ispconfig/firewall" from "/var/db/ispconfig/pf-firewall.conf"'
		);
		foreach($hooks as $hook) {
			if(preg_match('/^load anchor "[^"]+" from "([^"]+)"$/', $hook, $m) && !is_file($m[1])) {
				if(!is_dir(dirname($m[1]))) mkdir(dirname($m[1]), 0755, true);
				wf($m[1], "# Written by ISPConfig\n");
				chmod($m[1], 0600);
			}
		}
		if(!file_exists('/etc/pf.conf') && !is_link('/etc/pf.conf')) {
			$content = $this->default_pf_conf($hooks);
			wf('/etc/pf.conf.ispconfig-new', $content);
			//* pfctl needs the pf module, also for the syntax check: a server that never used
			//* pf doesn't have it loaded ("pfctl: Failed to open netlink")
			$this->exec_safe('kldload -n pf 2>&1');
			$this->exec_safe('pfctl -nf ? 2>&1', '/etc/pf.conf.ispconfig-new');
			if($this->last_exec_retcode() == 0) {
				rename('/etc/pf.conf.ispconfig-new', '/etc/pf.conf');
				chmod('/etc/pf.conf', 0600);
				ilog('Wrote the default /etc/pf.conf');
				//* the pf.conf is ours, so pf is enabled and started with it (an admin's pf.conf is never loaded)
				$this->exec_safe('sysrc pf_enable=YES 2>&1');
				$this->exec_safe('service pf start 2>&1');
				$started = ($this->last_exec_retcode() == 0);
				ilog('pf '.($started ? 'started' : 'failed to start').': '.implode(' ', (array)$this->last_exec_out()));
				swriteln('Wrote /etc/pf.conf (there was none) and '.($started ? 'started pf' : 'enabled pf (it did not start, see install.log)').'.');
				$opened = $this->add_default_firewall_record();
				if($opened != '') {
					swriteln('Added the firewall record of this server (System > Firewall), open: '.$opened.';');
					swriteln('everything else incoming is blocked, outgoing connections pass.');
				} else {
					swriteln('Incoming connections are blocked except SSH and the panel until you add a firewall');
					swriteln('record (System > Firewall); outgoing connections pass.');
				}
			} else {
				ilog('The default pf.conf was refused by pfctl: '.implode(' ', (array)$this->last_exec_out()));
				swriteln('WARNING: no /etc/pf.conf was written, pfctl refused the default one: '.implode(' ', (array)$this->last_exec_out()));
				swriteln('pf is not enabled; see the pf section of docs/INSTALL-FreeBSD.md.');
				@unlink('/etc/pf.conf.ispconfig-new');
			}
		}
		$pf_conf = @file_get_contents('/etc/pf.conf');
		$missing = array();
		foreach($hooks as $hook) {
			if($hook != '' && ($pf_conf === false || strpos($pf_conf, $hook) === false)) $missing[] = $hook;
		}
		if(!empty($missing)) {
			swriteln('NOTE: for the ISPConfig firewall, /etc/pf.conf needs these lines');
			swriteln('(anchor at the end of the filter rules, then the load anchor line):');
			foreach($missing as $hook) swriteln('    '.$hook);
			ilog('pf.conf is missing the ISPConfig hooks: '.implode(' | ', $missing));
		}
	}

	//* the ports of sshd and the panel: open in the default pf.conf and the default firewall record
	private function admin_ports() {
		global $conf;
		$ports = array();
		$this->exec_safe('/usr/sbin/sshd -T 2>/dev/null');
		foreach((array)$this->last_exec_out() as $line) {
			if(preg_match('/^port (\d+)$/', trim($line), $m)) $ports[] = intval($m[1]);
		}
		if(empty($ports)) $ports[] = 22;
		$panel = !empty($conf['nginx']['vhost_port']) ? $conf['nginx']['vhost_port'] : (!empty($conf['apache']['vhost_port']) ? $conf['apache']['vhost_port'] : 8080);
		if(intval($panel) > 0) $ports[] = intval($panel);
		return array_values(array_unique($ports));
	}

	/*
	 * With the default pf.conf, the installer also adds the firewall record of this server
	 * (System > Firewall), as if the admin had saved it: without one, pf lets in only SSH
	 * and the panel, and the websites, mail and DNS would be unreachable (on Linux the
	 * firewall stays off until the admin adds a record). Only the ports of the installed
	 * services: not the FTP and MySQL ports of the upstream default list (no FTP server,
	 * MySQL is local). The server applies the record from the datalog on its next run.
	 */
	private function add_default_firewall_record() {
		global $conf;
		if(!is_object($this->dbmaster) || empty($conf['server_id'])) return '';
		$rec = $this->dbmaster->queryOneRecord('SELECT COUNT(*) AS cnt FROM firewall WHERE server_id = ?', $conf['server_id']);
		if(!is_array($rec) || $rec['cnt'] > 0) return '';

		$tcp = $this->admin_ports();
		$udp = array();
		if(!empty($conf['services']['web'])) {
			$tcp = array_merge($tcp, array(80, 443));
			if(!empty($conf['web']['apps_vhost_port']) && intval($conf['web']['apps_vhost_port']) > 0) $tcp[] = intval($conf['web']['apps_vhost_port']);
		}
		if(!empty($conf['services']['mail'])) $tcp = array_merge($tcp, array(25, 110, 143, 465, 587, 993, 995, 4190));
		if(!empty($conf['services']['dns'])) {
			$tcp[] = 53;
			$udp[] = 53;
		}
		$tcp = array_values(array_unique($tcp));
		sort($tcp);
		$record = array(
			'sys_userid' => 1, 'sys_groupid' => 1, 'sys_perm_user' => 'riud', 'sys_perm_group' => 'riud', 'sys_perm_other' => '',
			'server_id' => $conf['server_id'], 'tcp_port' => implode(',', $tcp), 'udp_port' => implode(',', $udp), 'active' => 'y'
		);
		$this->dbmaster->query('INSERT INTO firewall (sys_userid, sys_groupid, sys_perm_user, sys_perm_group, sys_perm_other, server_id, tcp_port, udp_port, active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
			$record['sys_userid'], $record['sys_groupid'], $record['sys_perm_user'], $record['sys_perm_group'], $record['sys_perm_other'],
			$record['server_id'], $record['tcp_port'], $record['udp_port'], $record['active']);
		$id = $this->dbmaster->insertID();
		if(!$id) {
			ilog('Could not add the default firewall record');
			return '';
		}
		$record = array('firewall_id' => $id) + $record;
		//* the datalog entry the panel makes for a new record (db_mysql::datalogInsert)
		$this->dbmaster->query('INSERT INTO sys_datalog (dbtable, dbidx, server_id, action, tstamp, user, data, session_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
			'firewall', 'firewall_id:'.$id, $conf['server_id'], 'i', time(), 'admin', serialize(array('new' => $record, 'old' => array())), '');
		ilog('Added the default firewall record: TCP '.$record['tcp_port'].', UDP '.($record['udp_port'] == '' ? 'none' : $record['udp_port']));
		return 'TCP '.$record['tcp_port'].($record['udp_port'] != '' ? ', UDP '.$record['udp_port'] : '');
	}

	/*
	 * The pf.conf the installer writes when there is none: block in all as the first filter
	 * rule, IPv6 neighbor discovery, and SSH and the panel port so that enabling pf doesn't
	 * lock the admin out before a firewall record exists. Then the anchor of the ISPConfig
	 * firewall: with a firewall record its rules decide (the last matching rule wins), also
	 * for SSH and the panel. Outgoing connections with state come last, so no earlier rule
	 * blocks them (the replies come back in).
	 */
	private function default_pf_conf($hooks) {
		$ports = $this->admin_ports();
		return "# /etc/pf.conf, written by the ISPConfig installer (there was none).\n"
			."# The ISPConfig firewall (System > Firewall) writes its rules to the anchor\n"
			."# ispconfig/firewall: incoming connections only to the listed ports.\n"
			."# Check changes with: pfctl -nf /etc/pf.conf\n"
			."# pf is enabled in /etc/rc.conf (pf_enable=YES); reload: service pf reload\n"
			."\n"
			."set skip on lo0\n"
			."\n"
			."# incoming: blocked unless a later rule passes it (the last matching rule wins)\n"
			."block in all\n"
			."\n"
			."# IPv6 needs neighbor discovery and router advertisements\n"
			."pass in inet6 proto icmp6 icmp6-type { neighbrsol, neighbradv, routeradv }\n"
			."# SSH and the panel, until a firewall record exists (its rules come later and decide)\n"
			."pass in proto tcp to port { ".implode(', ', $ports)." }\n"
			."\n"
			."# the ISPConfig firewall\n"
			.implode("\n", $hooks)."\n"
			."\n"
			."# outgoing: with state, so the replies come back in (last: no earlier rule blocks them)\n"
			."pass out all keep state\n";
	}

	//* directory of the sshd symlinks of the jailed shell users as in server/lib/classes/jail.inc.php (default, or conf-custom/jail.ini [jail])
	private function jail_ssh_chroot_dir() {
		global $conf;
		$dir = '/var/db/ispconfig/sshchroot';
		$ini = $conf['ispconfig_install_dir'].'/server/conf-custom/jail.ini';
		if(is_file($ini)) {
			$custom = parse_ini_file($ini, true, INI_SCANNER_RAW);
			if(isset($custom['jail']['ssh_chroot_dir']) && preg_match('/^\/[A-Za-z0-9._\/-]+$/', trim($custom['jail']['ssh_chroot_dir']))) $dir = rtrim(trim($custom['jail']['ssh_chroot_dir']), '/');
		}
		return $dir;
	}

	/*
	 * acme.sh comes from the package (security/acme.sh), and pkg upgrades it. The
	 * upstream "acme.sh --upgrade --auto-upgrade" would download a second, self-
	 * upgrading copy into /root/.acme.sh (and print errors while it creates that
	 * directory). Here only the default CA is set, in the home that the server side
	 * and the renewal cron job use.
	 */
	public function update_acme() {
		$this->exec_safe('which acme.sh 2>/dev/null');
		$out = $this->last_exec_out();
		$acme = isset($out[0]) ? trim($out[0]) : '';
		if($acme == '' || !is_executable($acme)) return false;
		if(!is_dir('/root/.acme.sh')) mkdir('/root/.acme.sh', 0700, true);
		$this->exec_safe('? --set-default-ca --server letsencrypt --home /root/.acme.sh 2>&1', $acme);
		if($this->last_exec_retcode() != 0) {
			ilog('acme.sh --set-default-ca failed: '.implode(' ', (array)$this->last_exec_out()));
			return false;
		}
		return true;
	}

	/*
	 * FreeBSD has no systemd: nothing to override for php-fpm (upstream prints
	 * "Systemd not found, skipping systemd overrides.").
	 */
	public function configure_php_fpm_systemd_overrides() {
	}

	/*
	 * The acme.sh package does not add the renewal cron job that the get.acme.sh
	 * installer adds on Linux. ISPConfig issues the certificates with the acme.sh
	 * in PATH and its default home /root/.acme.sh; renew them the same way.
	 */
	private function configure_acme_cron() {
		$this->exec_safe('which acme.sh 2>/dev/null');
		$out = $this->last_exec_out();
		$acme = isset($out[0]) ? trim($out[0]) : '';
		if($acme == '' || !is_executable($acme)) return;

		$this->exec_safe('crontab -l 2>/dev/null');
		$lines = (array)$this->last_exec_out();
		foreach($lines as $line) {
			if(strpos($line, 'acme.sh') !== false && strpos($line, '--cron') !== false) return;
		}
		$lines[] = mt_rand(0, 59).' 0,6,12,18 * * * '.$acme.' --cron --home /root/.acme.sh > /dev/null';
		$tmp = tempnam(sys_get_temp_dir(), 'ispconfig-crontab');
		file_put_contents($tmp, implode("\n", $lines)."\n");
		$this->exec_safe('crontab ? 2>&1', $tmp);
		unlink($tmp);
		ilog('Added the acme.sh renewal cron job for '.$acme);
	}

	private function configure_sshd_sftp() {
		$sshd_config = '/etc/ssh/sshd_config';
		if(!is_file($sshd_config)) return;

		$ssh_chroot_dir = $this->jail_ssh_chroot_dir();
		$begin = '# BEGIN ISPConfig: SFTP-only website users, chrooted to their directory';
		$end = '# END ISPConfig';
		$block = $begin."\n"
			."Match Group ispcsftp\n"
			."\tChrootDirectory %h\n"
			."\tForceCommand internal-sftp -d /home/%u\n"
			."\tAuthorizedKeysFile %h/home/%u/.ssh/authorized_keys\n"
			."\tAllowTcpForwarding no\n"
			."\tAllowAgentForwarding no\n"
			."\tX11Forwarding no\n"
			."\tPermitTunnel no\n"
			."\tPermitTTY no\n"
			."# jailed shell users: chrooted to the environment of their website (server/lib/classes/jail.inc.php)\n"
			."Match Group ispcjail\n"
			."\tChrootDirectory ".$ssh_chroot_dir."/%u\n"
			."\tAuthorizedKeysFile ".$ssh_chroot_dir."/%u/home/%u/.ssh/authorized_keys\n"
			."\tAllowTcpForwarding no\n"
			."\tAllowAgentForwarding no\n"
			."\tX11Forwarding no\n"
			."\tPermitTunnel no\n"
			.$end."\n";

		$old = file_get_contents($sshd_config);
		//* remove an earlier block, then append: a Match block has to be at the end of the file
		$content = preg_replace('/\n?'.preg_quote($begin, '/').'.*?'.preg_quote($end, '/').'\n?/s', "\n", $old);
		$content = rtrim($content, "\n")."\n\n".$block;
		if($content == $old) return;

		copy($sshd_config, $sshd_config.'~');
		chmod($sshd_config.'~', 0600);
		wf($sshd_config, $content);
		$this->exec_safe('/usr/sbin/sshd -t 2>&1');
		if($this->last_exec_retcode() != 0) {
			copy($sshd_config.'~', $sshd_config);
			ilog('sshd rejected the SFTP block, '.$sshd_config.' restored: '.implode(' ', (array)$this->last_exec_out()));
			swriteln('Warning: could not add the SFTP settings to '.$sshd_config.', see the install log.');
			return;
		}
		ilog('Added the SFTP settings to '.$sshd_config);
		$this->exec_safe('service sshd status >/dev/null 2>&1 && service sshd reload 2>&1');
	}

	/*
	 * Postfix from the package replaces the base mailer (dma): mailer.conf points the
	 * sendmail commands to Postfix, the sendmail parts of periodic(8) are off.
	 */
	/*
	 * The named.conf of the bind920 package listens on 127.0.0.1 only and has no
	 * named.conf.local (the Debian layout bind_plugin writes to). Lets named listen
	 * on all addresses, hides its version, denies zone transfers unless a zone allows
	 * them (bind_plugin writes allow-transfer for the secondaries of a zone) and
	 * includes named.conf.local. The rest of the admin's named.conf stays as it is.
	 */
	public function configure_bind() {
		global $conf;

		$bind_group = $conf['bind']['bind_group'];
		$slave_dir = rtrim($conf['bind']['bind_zonefiles_dir'], '/').'/slave';
		if(!is_dir($slave_dir)) mkdir($slave_dir, 02770, true);
		chown($slave_dir, $conf['bind']['bind_user']);
		chgrp($slave_dir, $bind_group);
		chmod($slave_dir, 02770);

		//* DNSSEC keys and dsset files, named only reads the signed zone files
		$key_dir = $conf['bind']['bind_keyfiles_dir'];
		if(!is_dir($key_dir)) mkdir($key_dir, 0750, true);
		chown($key_dir, 'root');
		chgrp($key_dir, $bind_group);
		chmod($key_dir, 0750);

		$local = $conf['bind']['named_conf_local_path'];
		if(!is_file($local)) {
			wf($local, '');
			chmod($local, 0640);
			chgrp($local, $bind_group);
		}

		$named_conf = $conf['bind']['named_conf_path'];
		$content = @file_get_contents($named_conf);
		if($content === false || !preg_match('/^options\s*\{.*?^\};/ms', $content, $m)) {
			swriteln('WARNING: no options block in '.$named_conf.', BIND is not configured.');
			return;
		}
		$options = $m[0];

		/*
		 * BIND only answers for the zones of ISPConfig: no recursion, and not on the loopback
		 * addresses, where local_unbound is the resolver of the host (configure_resolver()).
		 * A zone a client adds (e.g. gmail.com) is then never used by the server itself. The
		 * package default (127.0.0.1) and the earlier "any" are replaced, other listen-on lines
		 * of the admin are kept.
		 */
		$listen = 'listen-on { !127.0.0.1; any; };';
		$listen_v6 = 'listen-on-v6 { !::1; any; };';
		$new_options = preg_replace('/^(\s*)listen-on\s*\{\s*(127\.0\.0\.1|any);\s*\};/m', '${1}'.$listen, $options);
		if(!preg_match('/^\s*listen-on\s*\{\s*!127\.0\.0\.1;/m', $new_options)) {
			swriteln('NOTE: the listen-on line of '.$named_conf.' was kept. 127.0.0.1 must stay free for local_unbound: '.$listen);
		}
		if(preg_match('/^\s*listen-on-v6\s*\{/m', $new_options)) {
			$new_options = preg_replace('/^(\s*)listen-on-v6\s*\{\s*(::1|any);\s*\};/m', '${1}'.$listen_v6, $new_options);
		}
		$add = '';
		if(!preg_match('/^\s*listen-on-v6\s*\{/m', $new_options)) $add .= "\t".$listen_v6."\n";
		if(!preg_match('/^\s*recursion\s/m', $new_options)) $add .= "\trecursion no;\n";
		if(!preg_match('/^\s*version\s+"/m', $new_options)) $add .= "\tversion \"unknown\";\n";
		if(!preg_match('/^\s*allow-transfer\s*\{/m', $new_options)) $add .= "\tallow-transfer { none; };\n";
		if($add != '') $new_options = preg_replace('/^(options\s*\{[^\n]*\n)/', '${1}'.$add, $new_options, 1);
		$new = str_replace($options, $new_options, $content);

		$include = 'include "'.$local.'";';
		if(strpos($new, $include) === false) $new = rtrim($new)."\n\n// Zones of ISPConfig\n".$include."\n";

		if($new != $content) {
			if(!is_file($named_conf.'~')) copy($named_conf, $named_conf.'~');
			wf($named_conf, $new);
			ilog('Configured '.$named_conf.' for ISPConfig');
		}
		$this->exec_safe('named-checkconf ? 2>&1', $named_conf);
		if($this->last_exec_retcode() != 0) {
			swriteln('WARNING: named-checkconf '.$named_conf.': '.implode(' ', (array)$this->last_exec_out()));
		}
		$this->configure_netwait();
	}

	/*
	 * named binds every address when it starts and can't bind one that comes later: it runs
	 * as bind then, and on FreeBSD only root binds port 53 ("creating IPv6 interface ...
	 * failed; interface ignored"). A static IPv6 address is tentative while DAD runs, and
	 * when the link comes up late, named starts before it is usable and doesn't answer on
	 * it until a restart. rc.d/netwait (base) waits for the link and the end of DAD before
	 * NETWORKING. Set only for a static inet6 address of the default-route interface, and
	 * not when the admin uses netwait already.
	 */
	private function configure_netwait() {
		$this->exec_safe('sysrc -n netwait_enable 2>/dev/null');
		$out = (array)$this->last_exec_out();
		if(isset($out[0]) && strtoupper(trim($out[0])) == 'YES') return;

		$if = '';
		foreach(array('-4', '-6') as $family) {
			$this->exec_safe('route ? -n get default 2>/dev/null', $family);
			foreach((array)$this->last_exec_out() as $line) {
				if(preg_match('/^\s*interface:\s*(\S+)$/', $line, $m)) $if = $m[1];
			}
			if($if != '') break;
		}
		if(!preg_match('/^[A-Za-z0-9_.]+$/', $if)) return;

		$this->exec_safe('sysrc -n ? 2>/dev/null', 'ifconfig_'.$if.'_ipv6');
		$ipv6 = implode(' ', (array)$this->last_exec_out());
		if(!preg_match('/\binet6\s+[0-9A-Fa-f]*:[0-9A-Fa-f:]*/', $ipv6)) return;

		$this->exec_safe('sysrc netwait_enable=YES ? netwait_dad=YES netwait_dad_timeout=10 2>&1', 'netwait_if='.$if);
		ilog('netwait enabled for '.$if.' (static IPv6 address): named starts after DAD');
		swriteln('Enabled rc.d/netwait for '.$if.': named starts once the static IPv6 address is usable.');
	}

	public function configure_postfix($options = '') {
		parent::configure_postfix($options);

		/*
		 * The templates enable SASL for the smtp client (relay hosts with a login). The
		 * binary postfix packages of FreeBSD (postfix-mysql, ...) have Dovecot SASL for the
		 * server only, no client implementation (postconf -A is empty); with
		 * smtp_sasl_auth_enable = yes the smtp client then exits at startup ("unsupported
		 * SASL client implementation: cyrus") and no mail leaves the server. Without a
		 * client implementation it is turned off; a Postfix built with SASL (Cyrus) keeps it.
		 */
		$this->exec_safe('postconf -A 2>/dev/null');
		$client_sasl = array_filter(array_map('trim', (array)$this->last_exec_out()));
		if(empty($client_sasl)) {
			$this->exec_safe('postconf -e smtp_sasl_auth_enable=no 2>&1');
			ilog('postfix has no SASL client implementation: smtp_sasl_auth_enable = no');
			swriteln('NOTE: Postfix has no SASL client support (binary package), so relay hosts that need a login are not available.');
			swriteln('      Build postfix with the SASL option (Cyrus) for them, see the FreeBSD guide.');
		}

		$mailer_conf = '/etc/mail/mailer.conf';
		$content = "# Written by the ISPConfig installer: Postfix\n";
		foreach(array('sendmail', 'send-mail', 'mailq', 'newaliases', 'hoststat', 'purgestat') as $command) {
			$content .= str_pad($command, 16).'/usr/local/sbin/sendmail'."\n";
		}
		if(is_file($mailer_conf) && file_get_contents($mailer_conf) != $content) {
			if(!is_file($mailer_conf.'~')) copy($mailer_conf, $mailer_conf.'~');
			wf($mailer_conf, $content);
			ilog('Pointed '.$mailer_conf.' to Postfix');
		}

		/*
		 * Mail clients submit on 587 (STARTTLS required) and 465 (implicit TLS), only with SMTP AUTH.
		 * The restrictions of main.cf stay in force; existing service entries are left as they are.
		 */
		$submission = array(
			'submission' => array('smtpd_tls_security_level=encrypt'),
			'submissions' => array('smtpd_tls_wrappermode=yes')
		);
		foreach($submission as $service => $tls) {
			if($this->get_postfix_service($service, 'inet')) continue;
			$this->exec_safe('postconf -M ? 2>&1', $service.'/inet='.$service.' inet n - n - - smtpd');
			$params = array_merge(array('syslog_name=postfix/'.$service), $tls, array(
				'smtpd_sasl_auth_enable=yes',
				'smtpd_client_restrictions=permit_sasl_authenticated,reject',
				'milter_macro_daemon_name=ORIGINATING'
			));
			foreach($params as $param) {
				$this->exec_safe('postconf -P ? 2>&1', $service.'/inet/'.$param);
			}
			ilog('Enabled the postfix service '.$service);
		}

		/*
		 * Mail clients log in on 587/465 only. main.cf enables SMTP AUTH for every smtpd,
		 * so port 25 offered it too, which draws password guessing from bots. A setting of
		 * the admin on the smtp service is kept.
		 */
		if($this->get_postfix_service('submission', 'inet') || $this->get_postfix_service('submissions', 'inet')) {
			$this->exec_safe('postconf -Ph ? 2>/dev/null', 'smtp/inet/smtpd_sasl_auth_enable');
			$current = array_filter(array_map('trim', (array)$this->last_exec_out()));
			if(empty($current)) {
				$this->exec_safe('postconf -P ? 2>&1', 'smtp/inet/smtpd_sasl_auth_enable=no');
				ilog('SMTP AUTH turned off on port 25 (smtp/inet)');
			}
		}

		$this->exec_safe('sysrc sendmail_enable=NONE 2>&1');
		$this->exec_safe('sysrc -f /etc/periodic.conf daily_clean_hoststat_enable=NO daily_status_mail_rejects_enable=NO daily_status_include_submit_mailq=NO daily_submit_queuerun=NO 2>&1');
	}

	//* /etc/default/spamassassin is Debian's; spamd is not used with rspamd and is enabled with sysrc if needed
	public function configure_spamassassin() {
	}

	//* rspamd keeps its statistics and caches in redis, which the package does not enable
	public function configure_rspamd() {
		parent::configure_rspamd();
		if(is_file('/usr/local/etc/rc.d/redis')) {
			$this->enable_service('redis');
			$this->exec_safe('service redis status >/dev/null 2>&1 || service redis start 2>&1');
		}
		$this->configure_clamav();
	}

	/*
	 * ClamAV for the antivirus module of rspamd. Debian's packages start freshclam
	 * and clamd; the FreeBSD package enables neither, and clamd listens on
	 * clamd.sock (LocalSocket in clamd.conf), not on Debian's clamd.ctl that the
	 * rspamd template has. clamd doesn't start before freshclam has fetched the
	 * signatures once.
	 */
	private function configure_clamav() {
		global $conf;

		if(empty($conf['clamav']['installed']) || !is_file('/usr/local/etc/rc.d/clamav_clamd')) return;

		$socket = '/var/run/clamav/clamd.sock';
		$clamd_conf = '/usr/local/etc/clamd.conf';
		if(is_file($clamd_conf) && preg_match('/^LocalSocket[ \t]+(\/\S+)/m', file_get_contents($clamd_conf), $m)) $socket = $m[1];
		$antivirus = $conf['rspamd']['config_dir'].'/local.d/antivirus.conf';
		if(is_file($antivirus)) {
			$content = file_get_contents($antivirus);
			$new = str_replace('"/var/run/clamav/clamd.ctl"', '"'.$socket.'"', $content);
			if($new != $content) {
				wf($antivirus, $new);
				ilog('rspamd antivirus: clamd socket '.$socket);
			}
		}

		$this->enable_service('clamav_freshclam');
		$this->enable_service('clamav_clamd');
		$have_db = function() { return is_file('/var/db/clamav/main.cvd') || is_file('/var/db/clamav/main.cld'); };
		if(!$have_db()) {
			swriteln('Downloading the ClamAV signatures (freshclam), this can take a few minutes ...');
			$this->exec_safe('freshclam --quiet 2>&1');
		}
		$this->exec_safe('service clamav_freshclam onestatus >/dev/null 2>&1 || service clamav_freshclam onestart 2>&1');
		if($have_db()) {
			$this->exec_safe('service clamav_clamd onerestart 2>&1');
		} else {
			swriteln('WARNING: freshclam could not download the ClamAV signatures yet, clamd is not running. freshclam keeps trying; then run: service clamav_clamd start');
		}
	}

	/*
	 * The FreeBSD pure-ftpd port reads one file, /usr/local/etc/pure-ftpd.conf,
	 * instead of Debian's conf/ directory with one file per option.
	 */
	public function configure_pureftpd() {
		global $conf;

		$config_dir = $conf['pureftpd']['config_dir'];
		$main_conf = $config_dir.'/pure-ftpd.conf';
		$mysql_conf = $config_dir.'/pureftpd-mysql.conf';

		//* MySQL authentication against the ispconfig database
		if(is_file($mysql_conf)) {
			copy($mysql_conf, $mysql_conf.'~');
			chmod($mysql_conf.'~', 0400);
		}
		$content = rfsel($conf['ispconfig_install_dir'].'/server/conf-custom/install/pureftpd_mysql.conf.master', 'tpl/pureftpd_mysql.conf.master');
		$content = str_replace('{mysql_server_ispconfig_user}', $conf['mysql']['ispconfig_user'], $content);
		$content = str_replace('{mysql_server_ispconfig_password}', $conf['mysql']['ispconfig_password'], $content);
		$content = str_replace('{mysql_server_database}', $conf['mysql']['database'], $content);
		$content = str_replace('{mysql_server_ip}', $conf['mysql']['ip'], $content);
		$content = str_replace('{server_id}', $conf['server_id'], $content);
		wf($mysql_conf, $content);
		chmod($mysql_conf, 0600);
		chown($mysql_conf, 'root');
		chgrp($mysql_conf, 0);

		if(!is_file($main_conf) && is_file($main_conf.'.sample')) copy($main_conf.'.sample', $main_conf);
		if(!is_file($main_conf)) {
			swriteln('Warning: '.$main_conf.' not found, pure-ftpd is not configured.');
			return;
		}
		if(!is_file($main_conf.'~')) copy($main_conf, $main_conf.'~');

		//* the options the Debian setup gets from /etc/pure-ftpd/conf, plus no anonymous logins
		$options = array(
			'ChrootEveryone' => 'yes',
			'BrokenClientsCompatibility' => 'yes',
			'DisplayDotFiles' => 'yes',
			'DontResolve' => 'yes',
			'NoAnonymous' => 'yes',
			'MySQLConfigFile' => $mysql_conf
		);
		$lines = explode("\n", file_get_contents($main_conf));
		foreach($options as $name => $value) {
			$new_line = str_pad($name, 29).$value;
			$done = false;
			//* replace the active line, or else the first commented-out one
			foreach(array('/^\s*'.$name.'\s/', '/^\s*#\s*'.$name.'\s/') as $pattern) {
				foreach($lines as $i => $line) {
					if(preg_match($pattern, $line)) {
						$lines[$i] = $new_line;
						$done = true;
						break 2;
					}
				}
			}
			if(!$done) $lines[] = $new_line;
		}
		wf($main_conf, implode("\n", $lines));
		ilog('Configured '.$main_conf);

		//* the passive ports of the ISPConfig firewall default (System > Firewall)
		$this->pureftpd_default($main_conf, 'PassivePortRange', '40110 40210');
		$this->configure_pureftpd_tls();
	}

	//* Sets an option of pure-ftpd.conf unless the admin has an active line for it
	private function pureftpd_default($main_conf, $name, $value) {
		$content = file_get_contents($main_conf);
		if(preg_match('/^[ \t]*'.$name.'[ \t]+\S/m', $content)) return;
		$line = str_pad($name, 29).$value;
		$count = 0;
		$new = preg_replace('/^[ \t]*#[ \t]*'.$name.'[ \t].*$/m', $line, $content, 1, $count);
		if($count == 0) $new = rtrim($content)."\n".$line."\n";
		wf($main_conf, $new);
		ilog('Set '.$name.' '.$value.' in '.$main_conf);
	}

	/*
	 * TLS for pure-ftpd (TLS 1: FTP and FTPS, the client chooses) with the
	 * server certificate. The installer links it as /etc/ssl/private/pure-ftpd.pem
	 * in make_ispconfig_ssl_cert(), which runs after configure_pureftpd(); when
	 * pure-ftpd is set up later (update.php), the link is made here. Without a
	 * certificate TLS stays off: pure-ftpd doesn't start with TLS and no certificate.
	 */
	private function configure_pureftpd_tls() {
		global $conf;

		if(empty($conf['pureftpd']['installed'])) return;
		$main_conf = $conf['pureftpd']['config_dir'].'/pure-ftpd.conf';
		if(!is_file($main_conf)) return;

		$pem = '/etc/ssl/private/pure-ftpd.pem';
		$server_pem = $conf['ispconfig_install_dir'].'/interface/ssl/ispserver.pem';
		if(!file_exists($pem) && !is_link($pem) && is_file($server_pem)) {
			if(!is_dir(dirname($pem))) mkdir(dirname($pem), 0755, true);
			symlink($server_pem, $pem);
			ilog('Linked '.$pem.' to '.$server_pem);
		}
		if(!is_file($pem)) return;

		$this->pureftpd_default($main_conf, 'TLS', '1');
		$this->pureftpd_default($main_conf, 'CertFile', $pem);
	}

	//* the server certificate is created here, after configure_pureftpd(): enable TLS for pure-ftpd now
	public function make_ispconfig_ssl_cert() {
		parent::make_ispconfig_ssl_cert();
		$this->configure_pureftpd_tls();
	}

	/*
	 * Apache 2.4 from the apache24 package. There is no a2enmod: the modules ISPConfig
	 * uses are loaded from a modules.d drop-in, the MPM is switched from prefork to
	 * event (PHP runs in php-fpm), and httpd.conf includes sites-enabled/.
	 */
	public function configure_apache() {
		global $conf;

		if($conf['apache']['installed'] == false) return;

		foreach(array($conf['apache']['vhost_conf_dir'], $conf['apache']['vhost_conf_enabled_dir']) as $dir) {
			if(!is_dir($dir)) mkdir($dir, 0755, true);
		}

		//* writes ispconfig.conf, the log directory and the sshusers group
		parent::configure_apache();

		$config_dir = $conf['apache']['config_dir'];
		$httpd_conf = $config_dir.'/httpd.conf';
		if(!is_file($httpd_conf)) {
			swriteln('Warning: '.$httpd_conf.' not found, Apache is not configured.');
			return;
		}
		if(!is_file($httpd_conf.'~')) copy($httpd_conf, $httpd_conf.'~');
		$content = file_get_contents($httpd_conf);
		$old = $content;

		//* event MPM instead of prefork
		$content = preg_replace('/^(LoadModule mpm_prefork_module .*)$/m', '#$1', $content);
		$content = preg_replace('/^#\s*(LoadModule mpm_event_module .*)$/m', '$1', $content);

		//* the websites and the ISPConfig vhosts
		$include = 'IncludeOptional '.$conf['apache']['vhost_conf_enabled_dir'].'/*';
		if(strpos($content, $include) === false) $content = rtrim($content, "\n")."\n\n# ISPConfig\n".$include."\n";
		if($content != $old) {
			wf($httpd_conf, $content);
			ilog('Updated '.$httpd_conf);
		}

		//* the modules ISPConfig uses (the Debian setup enables them with a2enmod)
		$modules = array('rewrite', 'ssl', 'socache_shmcb', 'proxy', 'proxy_fcgi', 'proxy_http', 'actions', 'headers',
			'include', 'dav', 'dav_fs', 'auth_digest', 'cgid', 'http2', 'expires', 'remoteip', 'version', 'logio');
		$dropin = "# Written by the ISPConfig installer: modules for the ISPConfig vhosts\n";
		foreach($modules as $module) {
			if(!is_file('/usr/local/libexec/apache24/mod_'.$module.'.so')) continue;
			$dropin .= "<IfModule !".$module."_module>\n    LoadModule ".$module."_module libexec/apache24/mod_".$module.".so\n</IfModule>\n";
		}
		$dropin .= "<IfModule ssl_module>\n    Listen 443\n</IfModule>\n";
		$dropin .= "ServerName ".$conf['hostname']."\n";
		wf($config_dir.'/modules.d/200_ispconfig.conf', $dropin);

		//* rc starts Apache without /usr/local/bin in PATH; the piped access log (vlogger) runs perl from there
		wf($config_dir.'/envvars.d/ispconfig.env', "# Written by the ISPConfig installer: vlogger needs perl from /usr/local/bin\nexport PATH=/sbin:/bin:/usr/sbin:/usr/bin:/usr/local/sbin:/usr/local/bin\n");

		//* the vhosts reach the php-fpm pools of the panel and the apps vhost through these groups
		$this->add_user_to_group($conf['apache']['user'], 'ispconfig');

		$this->exec_safe('/usr/local/sbin/apachectl configtest 2>&1');
		if($this->last_exec_retcode() != 0) {
			ilog('apachectl configtest: '.implode(' ', (array)$this->last_exec_out()));
			swriteln('Warning: the Apache configuration test failed, see the install log.');
		}
	}

	//* The panel vhost for Apache uses the php-fpm pool ispconfig (dist/tpl/freebsd/apache_ispconfig.vhost.master)
	public function install_ispconfig() {
		global $conf;

		parent::install_ispconfig();

		//* FreeBSD chroot environments instead of jailkit (the jailkit plugins don't install on FreeBSD, older links go)
		foreach(array('shelluser_jailkit_plugin.inc.php', 'cron_jailkit_plugin.inc.php') as $plugin) {
			$link = $conf['ispconfig_install_dir'].'/server/plugins-enabled/'.$plugin;
			if(is_link($link)) unlink($link);
		}

		if($conf['apache']['installed'] != true || $this->install_ispconfig_interface != true) return;

		$install_dir = $conf['ispconfig_install_dir'];
		$fpm_socket = $this->php_fpm_socket('ispconfig');

		$tpl = new tpl($this->get_template_file('apache_ispconfig.vhost'));
		$tpl->setVar('vhost_port', $conf['apache']['vhost_port']);
		$tpl->setVar('vhost_port_listen', ($conf['apache']['vhost_port'] == 80 || $conf['apache']['vhost_port'] == 443) ? '#' : '');
		$has_cert = is_file($install_dir.'/interface/ssl/ispserver.crt') && is_file($install_dir.'/interface/ssl/ispserver.key');
		$tpl->setVar('ssl_comment', $has_cert ? '' : '#');
		$tpl->setVar('ssl_bundle_comment', ($has_cert && is_file($install_dir.'/interface/ssl/ispserver.bundle')) ? '' : '#');
		$tpl->setVar('apache_version', getapacheversion());
		$tpl->setVar('fpm_socket', $fpm_socket);
		wf($conf['apache']['vhost_conf_dir'].'/ispconfig.vhost', $tpl->grab());
		unset($tpl);

		$content = rfsel($conf['ispconfig_install_dir'].'/server/conf-custom/install/php_fpm_pool.conf.master', 'tpl/php_fpm_pool.conf.master');
		$content = str_replace(array('{fpm_pool}', '{fpm_socket}', '{fpm_user}', '{fpm_group}'), array('ispconfig', $fpm_socket, 'ispconfig', 'ispconfig'), $content);
		wf($conf['nginx']['php_fpm_pool_dir'].'/ispconfig.conf', $content);
		ilog('Wrote the Apache panel vhost and the php-fpm pool ispconfig');

		//* install.php only reloads php-fpm for nginx; FreeBSD packages are not started on installation
		$this->enable_service($conf['nginx']['php_fpm_init_script']);
		$this->exec_safe('service ? restart 2>&1', $conf['nginx']['php_fpm_init_script']);
	}

	//* The apps vhost for Apache uses the php-fpm pool apps (dist/tpl/freebsd/apache_apps.vhost.master)
	public function configure_apps_vhost() {
		global $conf;

		parent::configure_apps_vhost();

		if($conf['apache']['installed'] != true) return;

		$fpm_socket = $this->php_fpm_socket('apps');
		$tpl = new tpl($this->get_template_file('apache_apps.vhost'));
		$tpl->setVar('apps_vhost_ip', $conf['web']['apps_vhost_ip']);
		$tpl->setVar('apps_vhost_port', $conf['web']['apps_vhost_port']);
		$tpl->setVar('apps_vhost_dir', $conf['web']['website_basedir'].'/apps');
		$tpl->setVar('apps_vhost_basedir', $conf['web']['website_basedir']);
		$tpl->setVar('apps_vhost_servername', ($conf['web']['apps_vhost_servername'] == '') ? '' : 'ServerName '.$conf['web']['apps_vhost_servername']);
		$has_cert = is_file($conf['ispconfig_install_dir'].'/interface/ssl/ispserver.crt') && is_file($conf['ispconfig_install_dir'].'/interface/ssl/ispserver.key');
		$tpl->setVar('ssl_comment', $has_cert ? '' : '#');
		$tpl->setVar('ssl_bundle_comment', '#');
		$tpl->setVar('apache_version', getapacheversion());
		$tpl->setVar('logging', ($this->is_update == true) ? get_logging_state() : 'yes');
		if($conf['rspamd']['installed'] == true) $tpl->setVar('use_rspamd', 'yes');
		$tpl->setVar('vhost_port_listen', ($conf['web']['apps_vhost_port'] == 80 || $conf['web']['apps_vhost_port'] == 443) ? '#' : '');
		$tpl->setVar('fpm_socket', $fpm_socket);
		wf($conf['apache']['vhost_conf_dir'].'/apps.vhost', $tpl->grab());
		unset($tpl);

		$content = rfsel($conf['ispconfig_install_dir'].'/server/conf-custom/install/apps_php_fpm_pool.conf.master', 'tpl/apps_php_fpm_pool.conf.master');
		$content = str_replace(array('{fpm_pool}', '{fpm_socket}', '{fpm_domain}', '{fpm_user}', '{fpm_group}'),
			array('apps', $fpm_socket, 'apps', $conf['web']['apps_vhost_user'], $conf['web']['apps_vhost_group']), $content);
		wf($conf['nginx']['php_fpm_pool_dir'].'/apps.conf', $content);
		ilog('Wrote the Apache apps vhost and the php-fpm pool apps');
	}

	//* Socket of an ISPConfig php-fpm pool in the php-fpm socket directory (created if missing)
	private function php_fpm_socket($pool) {
		global $conf;
		$socket_dir = rtrim($conf['nginx']['php_fpm_socket_dir'], '/');
		if(!is_dir($socket_dir)) mkdir($socket_dir, 0755, true);
		return $socket_dir.'/'.$pool.'.sock';
	}

	public function configure_nginx() {
		global $conf;

		if($conf['nginx']['installed'] == false) return;

		//* Create the logging directory for the vhost logfiles
		if(!@is_dir($conf['ispconfig_log_dir'].'/httpd')) mkdir($conf['ispconfig_log_dir'].'/httpd', 0755, true);

		//* add a sshusers group
		$this->add_group('sshusers');

		//* The FreeBSD package has no sites-available / sites-enabled layout, create it
		foreach(array($conf['nginx']['vhost_conf_dir'], $conf['nginx']['vhost_conf_enabled_dir']) as $dir) {
			if(!is_dir($dir)) mkdir($dir, 0755, true);
		}

		//* Directory for the php-fpm pool sockets
		if(!is_dir($conf['nginx']['php_fpm_socket_dir'])) mkdir($conf['nginx']['php_fpm_socket_dir'], 0755, true);

		$nginx_conf_file = $conf['nginx']['config_dir'].'/nginx.conf';
		if(is_file($nginx_conf_file)) {
			$tmp = file_get_contents($nginx_conf_file);
			$changed = false;
			if(!is_file($nginx_conf_file.'~')) copy($nginx_conf_file, $nginx_conf_file.'~');

			//* Include the enabled vhosts in the http block
			$include = 'include '.$conf['nginx']['vhost_conf_enabled_dir'].'/*;';
			if(strpos($tmp, $include) === false) {
				replaceLine($nginx_conf_file, 'http {', "http {\n    ".$include."\n", 0, 0);
				$changed = true;
			}

			//* add anonymized log option to nginx.conf file
			$tmp = file_get_contents($nginx_conf_file);
			if(!stristr($tmp, 'log_format anonymized')) {
				replaceLine($nginx_conf_file, 'http {', "http {\n\n".file_get_contents('tpl/nginx_anonlog.master'), 0, 0);
				$changed = true;
			}
			if($changed) ilog('Updated '.$nginx_conf_file);
		}

		$this->configure_fcgiwrap();
	}

	/*
	 * CGI scripts of the websites run through fcgiwrap. The port runs it as nobody
	 * with a socket nginx can't write to; run it as the nginx user (like www-data
	 * on Debian) on the socket of the ISPConfig config.
	 */
	private function configure_fcgiwrap() {
		global $conf;

		if(!is_file('/usr/local/sbin/fcgiwrap') || $conf['nginx']['cgi_socket'] == '') return;

		$this->exec_safe('sysrc ? ? ? ? ? ? 2>&1',
			'fcgiwrap_socket=unix:'.$conf['nginx']['cgi_socket'],
			'fcgiwrap_user='.$conf['nginx']['user'],
			'fcgiwrap_group='.$conf['nginx']['group'],
			'fcgiwrap_socket_owner='.$conf['nginx']['user'],
			'fcgiwrap_socket_group='.$conf['nginx']['group'],
			'fcgiwrap_socket_mode=0770');
		$this->enable_service('fcgiwrap');
		$this->exec_safe('service fcgiwrap restart 2>&1');
		ilog('Configured fcgiwrap for '.$conf['nginx']['user'].' on '.$conf['nginx']['cgi_socket']);
	}

}

?>
