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
	ISPConfig 3 uninstaller for FreeBSD (run by uninstall.php).

	Like the Linux uninstaller it removes the ISPConfig database, the panel and
	the files ISPConfig installed for itself. Websites, mail, DNS zones, the
	chroot environments of the websites and the service configs stay. In addition it removes what would
	fail without /usr/local/ispconfig: the php-fpm pools of the panel, the root
	crontab entries of ISPConfig and the links to its scripts. The pf anchor files
	stay (pf.conf loads them at boot).
*/

error_reporting(E_ALL);

require_once "/usr/local/ispconfig/server/lib/config.inc.php";
require_once "/usr/local/ispconfig/server/lib/app.inc.php";
require "/usr/local/ispconfig/server/lib/mysql_clientdb.conf";

echo "\n\n".str_repeat('-', 80)."\n";
echo "\n\n>> Uninstall (FreeBSD)  \n\n";

echo "Are you sure you want to uninstall ISPConfig? [no]";
$input = fgets(STDIN);
$do_uninstall = rtrim((string)$input);

if($do_uninstall != 'yes') {
	echo "\n\n>> Canceled uninstall. \n\n";
	exit;
}

echo "\n\n>> Uninstalling ISPConfig 3... \n\n";

$link = mysqli_connect($clientdb_host, $clientdb_user, $clientdb_password);
if (!$link) {
	echo "Unable to connect to the database: ".mysqli_connect_error()."\n";
} else {
	$result = mysqli_query($link, "DROP DATABASE `".mysqli_real_escape_string($link, $conf['db_database'])."`;");
	if (!$result) echo "Unable to remove the ispconfig-database ".$conf['db_database']." ".mysqli_error($link)."\n";
	$result = mysqli_query($link, "DROP USER '".mysqli_real_escape_string($link, $conf['db_user'])."'@'".mysqli_real_escape_string($link, $conf['db_host'])."';");
	if (!$result) echo "Unable to remove the ispconfig-database-user ".$conf['db_user']." ".mysqli_error($link)."\n";
	mysqli_close($link);
}

//* Panel, apps and acme vhosts of both web servers
foreach(array('/usr/local/etc/nginx', '/usr/local/etc/apache24') as $dir) {
	foreach(array('000-ispconfig.vhost', '000-ispconfig.conf', '000-apps.vhost', '999-acme.vhost', '999-acme.conf') as $f) @unlink($dir.'/sites-enabled/'.$f);
	foreach(array('ispconfig.vhost', 'ispconfig.conf', 'apps.vhost', 'acme.vhost', 'acme.conf') as $f) @unlink($dir.'/sites-available/'.$f);
}

//* php-fpm pools of the panel and the apps vhost: their users and directories go away
$fpm_pools = 0;
foreach(array('ispconfig.conf', 'apps.conf') as $f) {
	if(@unlink('/usr/local/etc/php-fpm.d/'.$f)) $fpm_pools++;
}

//* Root crontab entries that run ISPConfig scripts
$crontab = array();
$app->system->exec_safe('crontab -l 2>/dev/null');
$crontab = $app->system->last_exec_out();
if(is_array($crontab) && !empty($crontab)) {
	$keep = array();
	foreach($crontab as $line) {
		if(strpos($line, '/usr/local/ispconfig/') === false) $keep[] = $line;
	}
	if(count($keep) != count($crontab)) {
		$tmp = tempnam(sys_get_temp_dir(), 'ispconfig-crontab');
		file_put_contents($tmp, implode("\n", $keep)."\n");
		$app->system->exec_safe('crontab ? 2>&1', $tmp);
		unlink($tmp);
		echo "Removed ".(count($crontab) - count($keep))." ISPConfig entries from the root crontab.\n";
	}
}

//* getmail: the crontab of the user getmail and its script (the user and the account files stay)
$app->system->exec_safe('crontab -u getmail -l 2>/dev/null');
if(strpos(implode("\n", (array)$app->system->last_exec_out()), 'run-getmail.sh') !== false) {
	$app->system->exec_safe('crontab -u getmail -r 2>&1');
	echo "Removed the crontab of the user getmail.\n";
}
@unlink('/usr/local/bin/run-getmail.sh');

//* Links to ISPConfig scripts (ispconfig_update.sh, ispc, the letsencrypt hooks, ...)
foreach((array)glob('/usr/local/bin/*') as $f) {
	if(is_link($f) && strpos((string)readlink($f), '/usr/local/ispconfig/') === 0) @unlink($f);
}
@unlink('/var/www/ispconfig');

//* Delete the ispconfig files
$app->system->exec_safe('rm -rf ?', '/usr/local/ispconfig');

//* Reload the services that had panel configs
if($fpm_pools > 0) $app->system->exec_safe('service php_fpm status >/dev/null 2>&1 && service php_fpm reload 2>&1');
foreach(array('nginx', 'apache24') as $svc) {
	$app->system->exec_safe('service ? status >/dev/null 2>&1 && service ? reload 2>&1', $svc, $svc);
}

echo "\nNot removed:\n";
echo "  - websites, mail, DNS zones and databases of the clients, and the configs of the services\n";
echo "    (postfix, dovecot, pure-ftpd and others still query the removed ISPConfig database)\n";
echo "  - backups in /var/backup/ and log files in /var/log/ispconfig\n";
$chroots = (array)glob('/var/db/ispconfig/chroot/ispc_web*.fstab');
if(!empty($chroots)) echo "  - ".count($chroots)." chroot environments of websites (/var/db/ispconfig/chroot, mounted at boot by rc.d/ispconfig_chroot) and their template in /var/db/ispconfig/jailbase\n";
echo "  - the pf anchor files in /var/db/ispconfig: remove the ISPConfig lines from /etc/pf.conf first, then the files\n";
echo "Finished uninstalling.\n";

?>
