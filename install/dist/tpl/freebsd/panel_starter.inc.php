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
	Starter client templates and directive snippets of a fresh FreeBSD install,
	added by installer::add_panel_starter() (dist/lib/freebsd.lib.php) when the
	panel has none. Returns array('client_template' => rows, 'directive_snippets' => rows).

	$server_id: this server; $services: $conf['services']; $web_server: 'nginx' or
	'apache'; $ftp: pure-ftpd is installed (FTP is optional on FreeBSD).
*/

$web = array(
	'template_type' => 'm',
	'web_servers' => $services['web'] ? $server_id : '',
	'db_servers' => $services['db'] ? $server_id : '',
	'limit_web_domain' => 5,
	'limit_web_quota' => 5000,
	'web_php_options' => 'php-fpm',
	'limit_cgi' => 'n',
	'limit_ssi' => 'n',
	'limit_perl' => 'n',
	'limit_ruby' => 'n',
	'limit_python' => 'n',
	'force_suexec' => 'n',
	'limit_hterror' => 'y',
	'limit_wildcard' => 'n',
	'limit_ssl' => 'y',
	'limit_ssl_letsencrypt' => 'y',
	'limit_web_subdomain' => 20,
	'limit_web_aliasdomain' => 20,
	'limit_ftp_user' => $ftp ? 5 : 0,
	'limit_shell_user' => 5,
	'ssh_chroot' => 'no,jailkit',	// SFTP only, or the FreeBSD jail of the website
	'limit_webdav_user' => 0,
	'limit_backup' => 'y',
	'limit_directive_snippets' => 'y',
	'limit_aps' => 0,
	'limit_database' => 5,
	'limit_database_postgresql' => 0,
	'limit_database_user' => 5,
	'limit_database_quota' => 2000,
	'limit_cron' => 5,
	'limit_cron_type' => 'chrooted',	// in the chroot environment of the website
	'limit_cron_frequency' => 5,
	'limit_traffic_quota' => -1,
	'limit_client' => 0,
	'limit_domainmodule' => 0,
	'limit_mailmailinglist' => 0,
	'limit_openvz_vm' => 0,
	'limit_xmpp_domain' => 0,
	'limit_xmpp_user' => 0,
	//* no mail and DNS
	'limit_maildomain' => 0,
	'limit_mailbox' => 0,
	'limit_mailalias' => 0,
	'limit_mailaliasdomain' => 0,
	'limit_mailforward' => 0,
	'limit_mailcatchall' => 0,
	'limit_mailrouting' => 0,
	'limit_mail_wblist' => 0,
	'limit_mailfilter' => 0,
	'limit_fetchmail' => 0,
	'limit_mailquota' => 0,
	'limit_spamfilter_wblist' => 0,
	'limit_spamfilter_user' => 0,
	'limit_spamfilter_policy' => 0,
	'limit_relayhost' => 'n',
	'limit_dns_zone' => 0,
	'limit_dns_slave_zone' => 0,
	'limit_dns_record' => 0
);
$mail = array(
	'mail_servers' => $services['mail'] ? $server_id : '',
	'limit_maildomain' => 5,
	'limit_mailbox' => 50,
	'limit_mailalias' => 50,
	'limit_mailaliasdomain' => 5,
	'limit_mailforward' => 50,
	'limit_mailcatchall' => 5,
	'limit_mailfilter' => 50,
	'limit_fetchmail' => 5,
	'limit_mailquota' => 10000,
	'limit_spamfilter_wblist' => 20,
	'limit_spamfilter_user' => 50,
	'limit_mail_backup' => 'y'
);
$dns = array(
	'dns_servers' => $services['dns'] ? $server_id : '',
	'limit_dns_zone' => 5,
	'limit_dns_record' => -1
);

$templates = array(array_merge($web, array('template_name' => 'Web')));
if($services['mail']) $templates[] = array_merge($web, $mail, array('template_name' => 'Web + Mail'));
if($services['mail'] && $services['dns']) $templates[] = array_merge($web, $mail, $dns, array('template_name' => 'Web + Mail + DNS'));

$snippets = array();
if($web_server == 'nginx') {
	$snippets[] = array('name' => 'WordPress (nginx)', 'type' => 'nginx', 'snippet' =>
'location / {
    try_files $uri $uri/ /index.php?$args;
}
location ~* ^/wp-content/uploads/.*\.php$ {
    deny all;
}
location = /xmlrpc.php {
    deny all;
}');
	$snippets[] = array('name' => 'Static files: long browser cache (nginx)', 'type' => 'nginx', 'snippet' =>
'location ~* \.(?:css|js|mjs|png|jpe?g|gif|svg|webp|avif|ico|woff2?)$ {
    expires 30d;
    add_header Cache-Control "public";
    access_log off;
    try_files $uri =404;
}');
	$snippets[] = array('name' => 'Security headers (nginx)', 'type' => 'nginx', 'snippet' =>
'add_header X-Content-Type-Options "nosniff" always;
add_header X-Frame-Options "SAMEORIGIN" always;
add_header Referrer-Policy "strict-origin-when-cross-origin" always;');
} else {
	$snippets[] = array('name' => 'Static files: long browser cache (Apache)', 'type' => 'apache', 'snippet' =>
'<IfModule mod_expires.c>
    ExpiresActive On
    ExpiresByType text/css "access plus 30 days"
    ExpiresByType text/javascript "access plus 30 days"
    ExpiresByType image/png "access plus 30 days"
    ExpiresByType image/jpeg "access plus 30 days"
    ExpiresByType image/gif "access plus 30 days"
    ExpiresByType image/svg+xml "access plus 30 days"
    ExpiresByType image/webp "access plus 30 days"
    ExpiresByType font/woff2 "access plus 30 days"
</IfModule>');
	$snippets[] = array('name' => 'Security headers (Apache)', 'type' => 'apache', 'snippet' =>
'<IfModule mod_headers.c>
    Header always set X-Content-Type-Options "nosniff"
    Header always set X-Frame-Options "SAMEORIGIN"
    Header always set Referrer-Policy "strict-origin-when-cross-origin"
</IfModule>');
}
$snippets[] = array('name' => 'PHP: uploads up to 64 MB', 'type' => 'php', 'snippet' =>
'upload_max_filesize = 64M
post_max_size = 64M');
$snippets[] = array('name' => 'PHP: memory limit 256 MB', 'type' => 'php', 'snippet' =>
'memory_limit = 256M');
$snippets[] = array('name' => 'PHP: long-running scripts (300 s)', 'type' => 'php', 'snippet' =>
'max_execution_time = 300
max_input_time = 300');
foreach($snippets as $i => $s) $snippets[$i] = array_merge($s, array('customer_viewable' => 'y', 'active' => 'y'));

return array('client_template' => $templates, 'directive_snippets' => $snippets);
