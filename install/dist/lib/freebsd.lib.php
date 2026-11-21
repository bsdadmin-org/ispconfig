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
		$socket = $conf['mysql']['socket'];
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
	 * SFTP for the website shell users that are not jailed: on FreeBSD they
	 * never get a shell on the host. They are members of the group ispcsftp,
	 * their home in the user database is the shell user directory (owned by
	 * root, as ChrootDirectory requires), and sshd chroots them there with
	 * internal-sftp, starting in home/<user> like the Linux setup.
	 */
	public function configure_dist() {
		$this->add_group('ispcsftp');
		$this->configure_sshd_sftp();
		$this->configure_acme_cron();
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
