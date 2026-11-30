<?php

/*
Copyright (c) 2023, Till Brehm, ISPConfig UG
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
	FreeBSD 15.x. Packages install into /usr/local, services are rc.d scripts
	run through service(8). The init_script values are rc.d script names.
*/

//*** FreeBSD 15 default settings

//** Main settings
$conf['language'] = 'en';
$conf['distname'] = 'freebsd15';
$conf['hostname'] = 'server1.domain.tld'; // Full hostname
$conf['ispconfig_install_dir'] = '/usr/local/ispconfig';
$conf['ispconfig_config_dir'] = '/usr/local/ispconfig';
$conf['ispconfig_log_priority'] = 2;  // 0 = Debug, 1 = Warning, 2 = Error
$conf['ispconfig_log_dir'] = '/var/log/ispconfig';
$conf['server_id'] = 1;
$conf['init_scripts'] = '/usr/local/etc/rc.d';
$conf['runlevel'] = '/etc';
$conf['shells'] = '/etc/shells';
$conf['pam'] = '/etc/pam.d';
$conf['default_php'] = "8.5";

//** Services
$conf['services']['mail'] = true;
$conf['services']['web'] = true;
$conf['services']['dns'] = true;
$conf['services']['file'] = true;
$conf['services']['db'] = true;
$conf['services']['vserver'] = false;
$conf['services']['proxy'] = false;
$conf['services']['firewall'] = false;

//** MySQL / MariaDB
$conf['mysql']['installed'] = false; // will be detected automatically during installation
$conf['mysql']['init_script'] = 'mysql-server';
$conf['mysql']['host'] = 'localhost';
$conf['mysql']['ip'] = '127.0.0.1';
$conf['mysql']['port'] = '3306';
$conf['mysql']['socket'] = '/var/run/mysql/mysql.sock'; // FreeBSD-only key: MariaDB's default; the installer moves MySQL's socket out of /tmp to here
$conf['mysql']['database'] = 'dbispconfig';
$conf['mysql']['admin_user'] = 'root';
$conf['mysql']['admin_password'] = '';
$conf['mysql']['charset'] = 'utf8mb4';
$conf['mysql']['ispconfig_user'] = 'ispconfig';
$conf['mysql']['ispconfig_password'] = md5(random_bytes(20));
$conf['mysql']['master_slave_setup'] = 'n';
$conf['mysql']['master_host'] = '';
$conf['mysql']['master_port'] = '3306';
$conf['mysql']['master_database'] = 'dbispconfig';
$conf['mysql']['master_admin_user'] = 'root';
$conf['mysql']['master_admin_password'] = '';
$conf['mysql']['master_ispconfig_user'] = '';
$conf['mysql']['master_ispconfig_password'] = md5(random_bytes(20));

//** Apache 2.4 (www/apache24)
$conf['apache']['installed'] = false; // will be detected automatically during installation
$conf['apache']['user'] = 'www';
$conf['apache']['group'] = 'www';
$conf['apache']['init_script'] = 'apache24';
$conf['apache']['version'] = '2.4';
$conf['apache']['config_dir'] = '/usr/local/etc/apache24';
$conf['apache']['vhost_conf_dir'] = '/usr/local/etc/apache24/sites-available';
$conf['apache']['vhost_conf_enabled_dir'] = '/usr/local/etc/apache24/sites-enabled';
$conf['apache']['vhost_port'] = '8080';
$conf['apache']['php_ini_path_apache'] = '/usr/local/etc/php.ini';
$conf['apache']['php_ini_path_cgi'] = '/usr/local/etc/php.ini';

//** Website base settings
$conf['web']['website_basedir'] = '/var/www';
$conf['web']['website_path'] = '/var/www/clients/client[client_id]/web[website_id]';
$conf['web']['website_symlinks'] = '/var/www/[website_domain]/:/var/www/clients/client[client_id]/[website_domain]/';

//** Apps vhost settings
$conf['web']['apps_vhost_ip'] = '_default_';
$conf['web']['apps_vhost_port'] = '8081';
$conf['web']['apps_vhost_servername'] = '';
$conf['web']['apps_vhost_user'] = 'ispapps';
$conf['web']['apps_vhost_group'] = 'ispapps';

//** Fastcgi
$conf['fastcgi']['fastcgi_phpini_path'] = '/usr/local/etc/';
$conf['fastcgi']['fastcgi_starter_path'] = '/var/www/php-fcgi-scripts/[system_user]/';
$conf['fastcgi']['fastcgi_bin'] = '/usr/local/bin/php-cgi';

//** Postfix
$conf['postfix']['installed'] = false; // will be detected automatically during installation
$conf['postfix']['config_dir'] = '/usr/local/etc/postfix';
$conf['postfix']['init_script'] = 'postfix';
$conf['postfix']['user'] = 'postfix';
$conf['postfix']['group'] = 'postfix';
$conf['postfix']['vmail_userid'] = '5000';
$conf['postfix']['vmail_username'] = 'vmail';
$conf['postfix']['vmail_groupid'] = '5000';
$conf['postfix']['vmail_groupname'] = 'vmail';
$conf['postfix']['vmail_mailbox_base'] = '/var/vmail';

//** Mailman (not supported on FreeBSD)
$conf['mailman']['installed'] = false; // will be detected automatically during installation
$conf['mailman']['config_dir'] = '/usr/local/etc/mailman';
$conf['mailman']['init_script'] = 'mailman';

//** mlmmj
$conf['mlmmj']['installed'] = false; // will be detected automatically during installation
$conf['mlmmj']['config_dir'] = '/usr/local/etc/mlmmj';

//** Getmail
$conf['getmail']['installed'] = false; // will be detected automatically during installation
$conf['getmail']['config_dir'] = '/usr/local/etc/getmail';
$conf['getmail']['program'] = '/usr/local/bin/getmail';

//* AWStats (www/awstats); the installer writes awstats.model.conf to conf_dir when the package is installed
$conf['awstats']['conf_dir'] = '/usr/local/etc/awstats';
$conf['awstats']['data_dir'] = '/var/db/awstats';
$conf['awstats']['pl'] = '/usr/local/www/awstats/cgi-bin/awstats.pl';
$conf['awstats']['dir'] = '/usr/local/www/awstats';	// icons (apache_ispconfig.conf)
$conf['awstats']['buildstaticpages_pl'] = '/usr/local/www/awstats/tools/awstats_buildstaticpages.pl';

//** Courier (not supported on FreeBSD)
$conf['courier']['installed'] = false; // will be detected automatically during installation
$conf['courier']['config_dir'] = '/usr/local/etc/courier';
$conf['courier']['courier-authdaemon'] = '';
$conf['courier']['courier-imap'] = '';
$conf['courier']['courier-imap-ssl'] = '';
$conf['courier']['courier-pop'] = '';
$conf['courier']['courier-pop-ssl'] = '';

//** Dovecot
$conf['dovecot']['installed'] = false; // will be detected automatically during installation
$conf['dovecot']['config_dir'] = '/usr/local/etc/dovecot';
$conf['dovecot']['init_script'] = 'dovecot';

//** SASL (saslauthd is configured with saslauthd_flags in rc.conf)
$conf['saslauthd']['installed'] = false; // will be detected automatically during installation
$conf['saslauthd']['config'] = '';
$conf['saslauthd']['init_script'] = 'saslauthd';

//** Amavisd (not supported on FreeBSD, use Rspamd)
$conf['amavis']['installed'] = false; // will be detected automatically during installation
$conf['amavis']['config_dir'] = '/usr/local/etc';
$conf['amavis']['init_script'] = 'amavisd';

//** Rspamd
$conf['rspamd']['installed'] = false; // will be detected automatically during installation
$conf['rspamd']['config_dir'] = '/usr/local/etc/rspamd';
$conf['rspamd']['init_script'] = 'rspamd';

//* DKIM keys, below the data directory of rspamd
$conf['mail']['dkim_path'] = '/var/db/rspamd/dkim';

//** ClamAV
$conf['clamav']['installed'] = false; // will be detected automatically during installation
$conf['clamav']['init_script'] = 'clamav_clamd';

//** Pureftpd (ftp/pure-ftpd built with the MYSQL option)
$conf['pureftpd']['installed'] = false; // will be detected automatically during installation
$conf['pureftpd']['config_dir'] = '/usr/local/etc';
$conf['pureftpd']['init_script'] = 'pure-ftpd';

//** MyDNS (not supported on FreeBSD)
$conf['mydns']['installed'] = false; // will be detected automatically during installation
$conf['mydns']['config_dir'] = '/usr/local/etc';
$conf['mydns']['init_script'] = 'mydns';

//** PowerDNS
$conf['powerdns']['installed'] = false; // will be detected automatically during installation
$conf['powerdns']['database'] = 'powerdns';
$conf["powerdns"]["config_dir"] = '/usr/local/etc/pdns';
$conf['powerdns']['init_script'] = 'pdns';

//** BIND DNS Server (dns/bind920, not chrooted)
$conf['bind']['installed'] = false; // will be detected automatically during installation
$conf['bind']['bind_user'] = 'root';
$conf['bind']['bind_group'] = 'bind';
$conf['bind']['bind_zonefiles_dir'] = '/usr/local/etc/namedb';
$conf['bind']['named_conf_path'] = '/usr/local/etc/namedb/named.conf';
$conf['bind']['named_conf_local_path'] = '/usr/local/etc/namedb/named.conf.local';
$conf['bind']['bind_keyfiles_dir'] = '/usr/local/etc/namedb/keys'; // DNSSEC keys (Debian: /etc/bind)
$conf['bind']['init_script'] = 'named';

//** Jailkit (not used on FreeBSD, shell users and cron jobs run in FreeBSD jails)
$conf['jailkit']['installed'] = false; // will be detected automatically during installation
$conf['jailkit']['config_dir'] = '/usr/local/etc/jailkit';
$conf['jailkit']['jk_init'] = 'jk_init.ini';
$conf['jailkit']['jk_chrootsh'] = 'jk_chrootsh.ini';
$conf['jailkit']['jailkit_chroot_app_programs'] = '';
$conf['jailkit']['jailkit_chroot_cron_programs'] = '';

//** Squid (not supported on FreeBSD)
$conf['squid']['installed'] = false; // will be detected automatically during installation
$conf['squid']['config_dir'] = '/usr/local/etc/squid';
$conf['squid']['init_script'] = 'squid';

//** Nginx
$conf['nginx']['installed'] = false; // will be detected automatically during installation
$conf['nginx']['user'] = 'www';
$conf['nginx']['group'] = 'www';
$conf['nginx']['config_dir'] = '/usr/local/etc/nginx';
$conf['nginx']['vhost_conf_dir'] = '/usr/local/etc/nginx/sites-available';
$conf['nginx']['vhost_conf_enabled_dir'] = '/usr/local/etc/nginx/sites-enabled';
$conf['nginx']['init_script'] = 'nginx';
$conf['nginx']['vhost_port'] = '8080';
$conf['nginx']['cgi_socket'] = '/var/run/fcgiwrap/fcgiwrap.sock';
$conf['nginx']['php_fpm_init_script'] = 'php_fpm';
$conf['nginx']['php_fpm_ini_path'] = '/usr/local/etc/php.ini';
$conf['nginx']['php_fpm_pool_dir'] = '/usr/local/etc/php-fpm.d';
$conf['nginx']['php_fpm_start_port'] = 9010;
$conf['nginx']['php_fpm_socket_dir'] = '/var/run/php-fpm';

//** OpenVZ (not applicable)
$conf['openvz']['installed'] = false;

//** Bastille-Firewall (not applicable, pf is used)
$conf['bastille']['installed'] = false;
$conf['bastille']['config_dir'] = '/usr/local/etc/Bastille';

//** vlogger
$conf['vlogger']['config_dir'] = '/usr/local/etc';

//** default open_basedir of the websites (upstream's lists Linux paths): PEAR of the php85-pear package
$conf['web']['php_open_basedir'] = '[website_path]/web:[website_path]/private:[website_path]/tmp:/var/www/[website_domain]/web:/usr/local/share/pear:/tmp:/dev/random:/dev/urandom';

//** cron: FreeBSD cron reads /etc/cron.d and /usr/local/etc/cron.d, the latter is for third-party software (cron(8))
$conf['cron']['init_script'] = 'cron';
$conf['cron']['crontab_dir'] = '/usr/local/etc/cron.d';
$conf['cron']['wget'] = '/usr/local/bin/wget';

//** xmpp (not supported on FreeBSD)
$conf['xmpp']['installed'] = false;
$conf['xmpp']['init_script'] = 'metronome';

//** AppArmor (not applicable)
$conf['apparmor']['installed'] = false;

?>
