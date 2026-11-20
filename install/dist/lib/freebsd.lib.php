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
	}

}

?>
