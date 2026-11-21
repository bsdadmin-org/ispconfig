# ISPConfig on FreeBSD 15

This describes a single-server ("standard") installation of ISPConfig on
FreeBSD 15 with ZFS. It covers what differs from the Linux installation; the
panel itself works the same.

The easy way is the package `ispconfig-installer` (see
[Installing with ispconfig-installer](#installing-with-ispconfig-installer)):
it asks a few questions, installs the packages and runs the ISPConfig
installer. The sections after it describe what gets installed and set up,
and how to do it by hand.

## Supported

| Area | FreeBSD |
| --- | --- |
| Release | FreeBSD 15.x, amd64, root on ZFS |
| Web server | nginx (default) or Apache 2.4 (`www/apache24`, event MPM, PHP through php-fpm) |
| PHP | one version per server, any stable PHP of the package repository (`php82` to `php85` in December 2026), php-fpm; no additional PHP versions |
| Database | MySQL or MariaDB, any version of the package repository; MySQL 8.4 (`mysql84-server`) needs no locally built mail packages |
| Mail | Postfix, Dovecot 2.4 with Pigeonhole, Rspamd with Redis, ClamAV |
| Fetchmail | optional: getmail6 (`py312-getmail6`, see [Fetchmail](#fetchmail)) |
| FTP | no: website users upload with SFTP (shell users with chroot "None") |
| DNS | BIND 9.20 (`dns/bind920`), DNSSEC |
| Website quota | ZFS user quotas (`userquota@`) |
| Shell users | SFTP-only or jailed (a shell in a chroot environment of the website, like jailkit), both chrooted by sshd on port 22 |
| Cron jobs | full, or chrooted (in the chroot environment of the website) |
| Firewall | pf, rules in an anchor written by ISPConfig |
| Statistics | AWStats (`www/awstats`) |
| SSL | acme.sh (`security/acme.sh`) |

## Not supported

- Mailman, Courier, Amavisd, MyDNS, Squid, XMPP (Metronome), jailkit, OpenVZ,
  Bastille/ufw, AppArmor.
- Apache suexec and mod_fcgid: PHP runs in php-fpm, CGI scripts run as `www`.
- UFS quotas: the websites have to be on ZFS for quotas.
- Multiserver setups, PowerDNS and mlmmj are not tested.
- FTP (pure-ftpd): upload with SFTP instead. Hide the FTP accounts of the
  panel with the client limit "Max. number of FTP users" = 0.
- `ispconfig_update.sh` with upstream releases: they have no FreeBSD support.
  Update with Do ISPConfig-Update or `ispconfig-installer update` (see Updating).

## Installing with ispconfig-installer

You need FreeBSD 15 (amd64) with root on ZFS, and a fully qualified host name
(see [System settings](#system-settings)).

```sh
pkg install ispconfig-installer
ispconfig-installer
```

The package holds the ISPConfig release with the FreeBSD support and the
`ispconfig-installer` script, and depends on nothing; removing it later
leaves ISPConfig and its services as they are. The script:

1. checks the system (FreeBSD 15, amd64, ZFS root, host name);
2. asks for the PHP version, the web server (nginx or Apache), the database
   (MySQL or MariaDB with its version), mail (with Fetchmail and a relay host
   login), DNS and AWStats. The suggestions are the newest stable PHP, nginx,
   and the newest database that needs no local build (MySQL 8.4);
3. shows what it will do, and when packages have to be built locally (see
   below) how long that takes, and asks before it starts;
4. builds the packages that need it, installs the packages, creates the ZFS
   datasets, starts the database and sets its root password;
   for the database root and panel passwords it offers a generated one
   (Enter accepts it, as ISPConfig's installer does for the panel), or you
   type your own twice. Every password is written to
   `/root/ispconfig-installer.passwords` (mode 600) as soon as it is chosen;
5. runs the ISPConfig installer and saves the choices in
   `/usr/local/etc/ispconfig-installer.conf` (no passwords).

The log is `/var/log/ispconfig-installer.log`. The panel is then at
`https://<host name>:8080/` (user `admin`).

**Local builds.** FreeBSD's binary `postfix-mysql`, `dovecot24-mysql` and
`dovecot24-pigeonhole-mysql` link the MySQL 8.4 client, and the binary Postfix
has no SASL client. With mail and another database, or with a relay host
login, the script builds these three packages in poudriere: it installs
poudriere, creates a jail of the running release and a ports tree of the
branch of your packages (`ispconfig`, about 1 GB), and builds with the
database and PHP of the server. Dependencies that need no other options come
from the FreeBSD packages (`PACKAGE_FETCH_BRANCH`), so only a few packages are
compiled. The packages go into a local repository
(`/usr/local/etc/pkg/repos/ispconfig-local.conf`, priority 10). Do OS-Update
rebuilds them from the updated ports tree before it upgrades the packages.

**Unattended.** `ispconfig-installer -y` takes every suggestion and the
generated passwords (written to `/root/ispconfig-installer.passwords`).
An answer file sets choices (shell syntax, any subset):

```sh
PHP=php85                 # a PHP package name
WEB=nginx                 # nginx or apache24
DB=mariadb114-server      # a database server package name
MAIL=y FETCHMAIL=y SASL=n DNS=y AWSTATS=y
DB_ROOT_PW='...'          # existing or new database root password
ADMIN_PW='...'            # panel password of admin
```

```sh
ispconfig-installer -y -f answers
```

`ispconfig-installer versions` lists the PHP and database versions the
package repository offers.

## Packages

`ispconfig-installer` installs these packages. For a manual installation:
the ISPConfig installer configures what is installed; it installs no
packages. Install one web server and one database server.

With MySQL 8.4 (the default), everything comes from the FreeBSD packages:

```sh
pkg install bash sudo git curl wget rsync acme.sh nginx fcgiwrap perl5 p5-TimeDate \
    php85 php85-extensions php85-mysqli php85-pdo_mysql php85-curl php85-gd \
    php85-mbstring php85-intl php85-zip php85-soap php85-bcmath php85-gettext \
    php85-fileinfo php85-sockets php85-zlib php85-ftp php85-pcntl \
    mysql84-server postfix-mysql dovecot24-mysql dovecot24-pigeonhole-mysql \
    rspamd redis clamav bind920 awstats zip pigz 7-zip
```

- For Apache instead of nginx, install `apache24` instead of `nginx` and
  `fcgiwrap`. With both installed, the installer asks and defaults to nginx.
- `awstats`: AWStats is the default statistics program of new websites
  (`/usr/local/www/awstats`; the website vhosts serve its icons as
  `/awstats-icon`). Without it the websites get no statistics.
- `zip`, `pigz` and `7-zip` (the `7z` command) are for the website backup
  formats; gzip, bzip2, xz, tar and unzip are in the base system. Add
  `py312-borgbackup` for borg backups.

- Fetchmail is optional: add `py312-getmail6`, see [Fetchmail](#fetchmail).

### MariaDB instead of MySQL

The binary `postfix-mysql` and `dovecot24-mysql` packages link the MySQL 8.4
client, which conflicts with `mariadb114-client`. With MariaDB, build them
from ports, e.g. with poudriere:

```
# /usr/local/etc/poudriere.d/make.conf
DEFAULT_VERSIONS+=mysql=11.4m php=8.5

# package list
mail/postfix@mysql
mail/dovecot24@mysql
mail/dovecot24-pigeonhole@mysql
```

Then install `mariadb114-server` and `postfix-mysql dovecot24-mysql
dovecot24-pigeonhole-mysql` from that repository instead of
the MySQL packages above.

### Relay hosts with a login (SASL client)

A relay host with a user name and password (System > Server Config > Mail,
or per mail domain) needs SASL in Postfix's smtp client. The binary
`postfix-mysql` package has Dovecot SASL for the server side only (`postconf -A`
lists nothing), so the installer sets `smtp_sasl_auth_enable = no`; otherwise
the smtp client stops at startup ("unsupported SASL client implementation:
cyrus") and no mail leaves the server. For relay hosts with a login, build
Postfix with Cyrus SASL, e.g. with poudriere:

```
# /usr/local/etc/poudriere.d/make.conf
mail_postfix_SET+=SASL

# package list
mail/postfix@mysql
```

Install it from that repository and run `update.php`: with a SASL client
(`postconf -A` lists `cyrus`) the setting stays `yes`.

## ZFS datasets

| Mountpoint | Required | Suggested properties | Why |
| --- | --- | --- | --- |
| `/var/www` | yes, for website quotas | `setuid=off` | ISPConfig sets `userquota@<web user>` on the dataset that holds the website base directory and on every dataset mounted below it. `setuid=off`: no setuid programs in the websites and their chroot environments. |
| `/var/vmail` | no | `setuid=off`, `exec=off` | Mail quotas are Dovecot's. A dataset of its own gives snapshots and compression settings for the mail. |
| `/var/backup` | recommended | `setuid=off`, `exec=off` | Keeps the website backups out of the website datasets and their user quotas. |

```sh
zfs create -o mountpoint=/var/www -o setuid=off zroot/var/www
zfs create -o mountpoint=/var/vmail -o setuid=off -o exec=off zroot/var/vmail
zfs create -o mountpoint=/var/backup -o setuid=off -o exec=off zroot/var/backup
```

The template of the chroot environments is a ZFS dataset too: `<pool>/ispconfig/jailbase/<release>_<date>`,
mounted below `/var/db/ispconfig/jailbase`.

## System settings

- **Host name:** the installer takes the host name from `hostname -f`. Set a
  fully qualified name (`sysrc hostname=server.example.com`) and add it to
  `/etc/hosts` before installing; `update.php` rewrites mail and SSL
  settings with the name it finds.
- **securelevel:** ISPConfig protects the website directories with
  `chflags schg`. Above securelevel 0 the flag can't be cleared and website
  changes fail: keep `kern_securelevel_enable="NO"` (the default).
- **Optional hardening:** `security.bsd.see_other_uids=0` and
  `security.bsd.see_other_gids=0` in `/etc/sysctl.conf` hide the processes of
  other users from the website users. Upstream Linux setups have the same
  exposure without `hidepid`.
- **MySQL / MariaDB:** start it once (`service mysql-server onestart`) and
  give root a password; the installer asks for it.
- **MySQL socket:** the MySQL package puts its socket in `/tmp/mysql.sock`.
  The chroot environments of the websites mount the directory of the socket,
  and must not see the host's `/tmp`, so the installer moves it to `/var/run/mysql/mysql.sock`
  (MariaDB's location) in `/usr/local/etc/mysql/my.cnf` (backup `my.cnf~`)
  and restarts MySQL. A socket in another directory that isn't world-writable
  is kept.

## pf

When `pfctl` exists, the installer sets the ISPConfig firewall to pf and
creates the anchor files.

When there is no `/etc/pf.conf`, the installer writes this one (the ports are
those of your sshd and the panel), enables pf (`pf_enable=YES`) and starts it.
Open SSH sessions keep working:

```
set skip on lo0

# incoming: blocked unless a later rule passes it (the last matching rule wins)
block in all

# IPv6 needs neighbor discovery and router advertisements
pass in inet6 proto icmp6 icmp6-type { neighbrsol, neighbradv, routeradv }
# SSH and the panel, until a firewall record exists (its rules come later and decide)
pass in proto tcp to port { 22, 8080 }

# the ISPConfig firewall
anchor "ispconfig/*"
load anchor "ispconfig/firewall" from "/var/db/ispconfig/pf-firewall.conf"

# outgoing: with state, so the replies come back in (last: no earlier rule blocks them)
pass out all keep state
```

`block in all` is the first filter rule. Without a firewall record
(System > Firewall), only SSH, the panel and IPv6 neighbor discovery come in;
with a record, its rules decide, also for SSH and the panel.

With this pf.conf the installer also adds the firewall record of the server,
as if you had saved it in the panel (only when the server has none), so the
services stay reachable: SSH and the panel, and for the installed services
80, 443 and the apps port (web), 25, 110, 143, 465, 587, 993, 995 and 4190
(mail), 53 TCP and UDP (DNS). Unlike ISPConfig's suggested list it opens
no MySQL (3306) and no FTP ports. `update.php` does the same on a server
that has no pf.conf yet.

An existing `/etc/pf.conf` is never changed, and pf is not enabled for it.
The installer prints the lines it
still needs for the ISPConfig firewall:

```
# at the end of the filter rules
anchor "ispconfig/*"
load anchor "ispconfig/firewall" from "/var/db/ispconfig/pf-firewall.conf"
```

Then `sysrc pf_enable=YES && service pf start`.

- The firewall rules (System > Firewall) apply to the interface with the
  default route and don't use `quick`: `quick` rules of your own pf.conf take
  precedence. Like ufw on Linux they block incoming connections except to the
  listed ports and pass outgoing connections with state, so the replies to the
  server's own connections (DNS answers to its resolver, mail it sends) come
  back in. Keep 22 and the panel port (8080) in the list, or you lock yourself
  out.
- The chroot environments share the network of the host: like the websites,
  their users reach the services on the host's loopback addresses, which the
  ISPConfig firewall does not filter.
- Check the pf.conf with `pfctl -nf /etc/pf.conf` before loading it.

## Source

`ispconfig-installer` brings the source with it. For a manual installation:
the FreeBSD support is a series of patches against the ISPConfig 3.3.3p2
release (`git format-patch` files, numbered from `0001-*.patch`). Use
that exact release: `ISPConfig-3-stable.tar.gz` follows the newest release,
which the patches may not apply to.

1. Download the release and check it:

   ```sh
   mkdir -p /root/ispc && cd /root/ispc
   fetch https://www.ispconfig.org/downloads/ISPConfig-3.3.3p2.tar.gz
   sha256 ISPConfig-3.3.3p2.tar.gz
   # 6895812f07c48c521006ca7322545f545cc9ec51bcd1a09110c1e313ffacc612
   ```

2. Copy the patch files to `/root/ispc/patches/` (only the numbered
   `*.patch` files; the `upstream/` folder of the series has the same
   changes split up for the merge requests).

3. Unpack the release and apply the patches in order with `git am` (git is
   in the package list above):

   ```sh
   cd /root/ispc
   tar xzf ISPConfig-3.3.3p2.tar.gz      # creates ispconfig3_install/
   cd ispconfig3_install
   git init -q && git add -A
   git -c user.name=admin -c user.email=admin@localhost commit -qm "ISPConfig 3.3.3p2"
   git -c user.name=admin -c user.email=admin@localhost am ../patches/*.patch
   git log --oneline | wc -l              # the release + one commit per patch
   ```

   `git am` stops at a patch that doesn't apply; `git am --abort` goes back
   to the unpatched release. Without a git history,
   `for p in ../patches/*.patch; do git apply "$p" || break; done` in
   `ispconfig3_install` does the same.

Keep this tree: `update.php` runs from it (see Updating).

## Installation

```sh
cd /root/ispc/ispconfig3_install/install
php -q install.php
```

For an unattended install, see `docs/autoinstall_samples/` and run
`php -q install.php --autoinstall=<file>`.

Run the installer with the default umask 022. With a stricter umask (e.g.
077) the directories it creates, such as the Let's Encrypt challenge
directory, are not readable by nginx, and the certificate request fails.

What the installer does on FreeBSD in addition to the Linux steps:

- It enables the configured services with `sysrc` (`<service>_enable=YES`)
  and runs them through `service(8)`.
- Postfix replaces dma in `/etc/mail/mailer.conf`, and `sendmail_enable=NONE` is set.
- Submission (587, STARTTLS) and submissions (465, TLS) are enabled, for
  authenticated clients only. Port 25 offers no SMTP AUTH
  (`-o smtpd_sasl_auth_enable=no` on the `smtp` service in `master.cf`), so
  mail clients must use 587 or 465. Remove that option if old clients still
  send on port 25 with a login.
- It writes `/usr/local/etc/awstats/awstats.model.conf` from the package copy,
  with `DirData="/var/db/awstats"` and `DirIcons="/awstats-icon"` (the alias
  of the website vhosts).
- Postfix without a SASL client (the binary packages) gets
  `smtp_sasl_auth_enable = no`, see
  [Relay hosts with a login](#relay-hosts-with-a-login-sasl-client).
- It edits the package `named.conf`: authoritative only (`recursion no`), not
  on the loopback addresses, no version, no transfers by
  default, and it includes `named.conf.local`. See [DNS](#dns).
- With a static IPv6 address on the default-route interface, it enables
  `rc.d/netwait` (`netwait_if`, `netwait_dad`), unless you use netwait
  already. See [DNS](#dns).
- It sets up `local_unbound` as the recursive resolver of the host, and points `/etc/resolv.conf` to it. See [DNS](#dns).
- An sshd `Match` block is added for the website shell users. Both kinds log
  in on port 22.
  - SFTP-only users (group `ispcsftp`) are chrooted to their website.
  - Jailed users (group `ispcjail`) get a shell in the chroot environment of
    their website (see [Jailed shell users](#jailed-shell-users-and-chrooted-cron-jobs)).
- It adds the acme.sh renewal cron job.
- ClamAV (with rspamd): it enables `clamav_freshclam` and `clamav_clamd`,
  fetches the signatures once with `freshclam` (clamd doesn't start without
  them) and points rspamd's antivirus module to clamd's socket
  (`LocalSocket` in `clamd.conf`).
- Without an `/etc/pf.conf`, it writes a default one (see [pf](#pf)) and
  enables and starts pf.
- It builds the template of the chroot environments: `base.txz` of the
  running release (checked against its MANIFEST), `freebsd-update`, and the
  packages of the template. It puts the default package list into System >
  Server Config > Jailkit (when the list is empty) and marks the jailkit-only
  settings "not used on FreeBSD".
- The server config (System > Server Config) gets FreeBSD paths where
  upstream's defaults are Linux ones, also on `update.php` while a value is
  still the upstream default:
  - Cron: `/usr/local/etc/cron.d` for the cron files of the websites (cron(8)
    reads it as the directory of third-party software; `/var/cron/tabs` holds
    the personal crontabs of `crontab -e`, without a user field). Files that
    ISPConfig wrote to `/etc/cron.d` are moved there.
  - Web: the default `open_basedir` of new websites is
    `[website_path]/web:[website_path]/private:[website_path]/tmp:/var/www/[website_domain]/web:/usr/local/share/pear:/tmp:/dev/random:/dev/urandom`.
    Existing websites keep theirs.
  - vlogger: `/usr/local/etc` (`vlogger-dbi.conf`).

  The other paths come from the FreeBSD configuration at install time, e.g.
  getmail `/usr/local/etc/getmail` and wget `/usr/local/bin/wget`.
- The php-fpm pools of the panel get a `PATH` (`env[PATH]`): php-fpm clears the
  environment, and without it the panel finds none of the backup compressors.

### Starter templates

A fresh install adds starter data to the panel, if it has none yet (an
update never adds or changes them):

- **Client templates** (Client > Templates): "Web", "Web + Mail" and
  "Web + Mail + DNS" (the last two only with mail, and mail and DNS).
  PHP-FPM, SSL and Let's Encrypt, shell users SFTP-only or jailed, chrooted
  cron jobs, backups; FTP users only when pure-ftpd is installed.
- **Directive snippets** (System > Directive Snippets), selectable by the
  clients: for nginx "WordPress", "Static files: long browser cache" and
  "Security headers" (for Apache the last two), and the PHP snippets
  "uploads up to 64 MB", "memory limit 256 MB" and "long-running scripts".

Change or delete them like your own.

## DNS

BIND and the resolver of the server are separate:

- **BIND** answers only for the zones of ISPConfig, on the external
  addresses. It doesn't recurse for anyone (`recursion no`) and doesn't
  listen on `127.0.0.1` or `::1`.
- **`local_unbound`** (FreeBSD base system) is the recursive resolver of
  the server: libc (`/etc/resolv.conf`), Postfix, rspamd and the chroot
  environments of the websites use `127.0.0.1`. It resolves from the root servers
  itself, with DNSSEC validation. Don't forward it to public resolvers: RBLs
  such as Spamhaus refuse queries that come through them.

Why: a client can add any zone, for example `gmail.com`. With one BIND for
both, the server would resolve that client's records for everyone on it:
mail to gmail.com, rspamd's SPF/DKIM/DMARC checks and the outgoing requests
of the websites. `local_unbound` follows the public delegation, so a zone
that isn't delegated to this server is never used by the server itself.

BIND binds each address when it starts. It can't bind an address that comes
later (it runs as `bind` then, and only root may bind port 53; the log says
`creating IPv6 interface ... failed; interface ignored`), so it answers on
that address only after `service named restart`. A static IPv6 address is
unusable while duplicate address detection runs, and when the link comes up
late, named would start too early. With a static IPv6 address on the
default-route interface the installer therefore sets:

```
netwait_enable="YES"
netwait_if="vtnet0"
netwait_dad="YES"
netwait_dad_timeout="10"
```

`rc.d/netwait` then waits for the link and the end of DAD before the
network daemons start. Addresses you add later (or SLAAC addresses) still
need a `service named restart`.

What the installer and `update.php` change:

- `/var/unbound/unbound.conf` (written by ISPConfig; an existing file that
  ISPConfig didn't write is kept, with a note). Your additions go to
  `/var/unbound/conf.d/*.conf`.
- `local_unbound_enable=YES`.
- `name_servers="127.0.0.1"` in `/etc/resolvconf.conf`, so DHCP keeps
  `/etc/resolv.conf` pointing to `local_unbound` (the search domains stay
  dynamic).
- `resolv.conf` of the chroot environments: a copy of the host's
  (`php /usr/local/ispconfig/server/scripts/ispconfig_jails.php resolv`).

It leaves things alone, with a note, when another program listens on
`127.0.0.1:53` or `resolvconf.conf` sets other name servers: then that
resolver has to recurse and must not serve the ISPConfig zones.

A zone that you host but that isn't delegated to the server (an internal or
test zone) doesn't resolve on the server itself. If you need it, add a stub
zone for that zone only, e.g. `/var/unbound/conf.d/example.conf`:

```
server:
	domain-insecure: "example.lan"
stub-zone:
	name: "example.lan"
	stub-addr: <external address of the server>
```

`domain-insecure` is needed because the zone isn't signed from the root. For
a zone under a special-use name that unbound answers itself, such as `test.`,
also add `local-zone: "test." nodefault` to the `server:` section. Reload with
`service local_unbound reload`.

Don't add stub zones for every hosted zone: that brings back the problem
described above.

## Fetchmail

Email > Fetchmail fetches mail from external POP3 or IMAP accounts (with or
without TLS) into a mailbox of the server, every 5 minutes. It needs getmail6:

```sh
pkg install py312-getmail6
```

Install it before the installer or `update.php` (with "reconfigure services"),
which then set it up:

- the user `getmail` (home and shell `/usr/local/etc/getmail` and
  `/usr/sbin/nologin`), owner of `/usr/local/etc/getmail`, where ISPConfig
  writes one file per Fetchmail account (`mail_get_<id>.conf`, mode 0400);
- `/usr/local/bin/run-getmail.sh`, which runs `/usr/local/bin/getmail` with
  these files, from the crontab of the user `getmail` (`*/5`).

getmail hands each message to `/usr/sbin/sendmail` (Postfix through
`mailer.conf`), so fetched mail passes Rspamd like any incoming mail. The
password of the external account is stored in the ISPConfig database and in
the account file, as on Linux. Clients need the limit "Max. number of
Fetchmail" (the starter templates with mail allow 5).

To fetch at once: `su -m getmail -c /usr/local/bin/run-getmail.sh`.

## Jailed shell users and chrooted cron jobs

A website with a jailed shell user or a chrooted cron job gets a chroot
environment in its directory, like jailkit on Linux.

- **Logging in:** jailed users log in to the host's sshd on port 22 with their
  password or key. sshd chroots the group `ispcjail` to
  `/var/db/ispconfig/sshchroot/<user>`, a symlink of root to the website
  directory, and the session starts in `/home/<user>`. SFTP, scp, rsync and git
  over SSH work the same way. Port, TCP and agent forwarding are off for them.
  Whether passwords are accepted is the setting of the host's sshd
  (`PasswordAuthentication`).
- **Mounts:** `bin`, `lib`, `libexec`, `sbin` and `usr` in the website
  directory are nullfs mounts of the template, read-only and `nosuid`; `dev` is
  a devfs with ruleset 4 (as in a jail); the directory of the MySQL socket is
  mounted read-only. `etc`, `var` and `root` belong to root. The mounts are in
  `/var/db/ispconfig/chroot/ispc_web<id>.fstab`; `rc.d/ispconfig_chroot`
  mounts them at boot, before sshd and cron.
- **Chrooted cron jobs** run from the host's cron
  (`/usr/local/etc/cron.d/ispc_chrooted_<web user>`): `chroot(8)` changes into the
  website directory and to the website user before the command runs. `\%`
  works as in any cron job; a `%` without the backslash also reaches the
  command as `%` (in other cron jobs it ends the command).
- **Isolation:** as with jailkit, the users share the network and the process
  table of the host. `security.bsd.see_other_uids=0` (see System settings)
  hides the processes of other users.
- **Programs:** all environments share the template, so they have the same
  programs: the packages listed in System > Server Config > Jailkit, "Jailkit
  chrooted applications" (package names or origins). The installer fills in
  the default list:
  `bash git nano rsync php85 php85-extensions php85-mysqli php85-pdo_mysql
  php85-curl php85-mbstring php85-zip php85-gd php85-intl php85-composer`
  (with the PHP version of the server) and the MySQL or MariaDB client of the
  host (e.g. `mysql84-client`).
  When you change the list, the cron job `600-jailkit_maintenance` (every
  5 minutes) installs the added packages into the template and removes the
  ones you took out; every environment has them right away. To apply a change
  at once: `php /usr/local/ispconfig/server/scripts/ispconfig_jails.php sync`.
  A website's own list (its Options tab) isn't used: there are no per-site
  templates.
- **Other Jailkit settings:** "Jailkit chroot app sections" and "Jailkit cron
  chrooted applications" are jailkit's (`jk_init` sections, programs for cron
  jails) and say "not used on FreeBSD"; cron jobs use the same environment.
  The hardlink setting has no effect (the template is mounted read-only). The
  home inside the environment is always `/home/<user>`. The authorized_keys
  template works as on Linux.
- **Settings:** `/usr/local/ispconfig/server/conf-custom/jail.ini`, section
  `[jail]`. The keys are `base_dir`, `base_dataset`, `download_url`,
  `packages`, `state_dir` and `ssh_chroot_dir`. `packages` is used only when
  the panel's list is empty; there `{php}` stands for the PHP package of the
  host (e.g. `php85`) and `{db_client}` for its MySQL or MariaDB client
  package.
- **Template update:** after `freebsd-update` of the host, run
  `php /usr/local/ispconfig/server/scripts/ispconfig_jails.php build`, then
  `... apply`. `status` lists the environments, their mount state and users.

## Updating

**Do ISPConfig-Update** (System > Remote Actions) updates ISPConfig on the
selected FreeBSD servers, at the next run of `server.sh`:

1. a boot environment `ispconfig-update_<date>` and a snapshot of the same
   name of the chroot template (see below);
2. `pkg upgrade ispconfig-installer`, which brings a new ISPConfig release;
3. `update.php` of that release, without questions: services and crontab
   reconfigured, a backup in `/var/backup`.

It runs in the background, as `update.php` replaces the server code and
restarts the services; the page shows "running", then the result. On the
command line, `ispconfig-installer update` does steps 1 and 3 with the
release of the installed package.

The boot environment holds the root file system: `/usr/local` (ISPConfig and
the configuration files), `/etc` and `/var/db` with the databases, so the
panel database goes back together with the code. Websites (`/var/www`), mail
(`/var/vmail`) and logs are separate datasets and stay as they are. If an
update goes wrong:

```sh
bectl activate ispconfig-update_<date>
shutdown -r now
```

Mail and website changes made since the update stay; panel changes made
since are lost. The newest five boot environments named `ispconfig-*` are
kept, older ones are removed.

Without the package (manual installation), `update.php` works as on Linux:

```sh
cd /root/ispc/ispconfig3_install/install   # the patched tree, see Source
php -q update.php
```

`ispconfig_update.sh` downloads upstream releases. On FreeBSD it stops with a
message when the downloaded release has no FreeBSD support.

### OS updates (Do OS-Update)

System > Remote Actions > Do OS-Update updates the FreeBSD base system and all
packages of the selected server, at the next run of `server.sh` (within a
minute). First it creates a boot environment `ispconfig-os-update_<date>`
and a snapshot of the chroot template, as Do ISPConfig-Update does (see
Updating; without them nothing is updated). The base system is updated in
the way it was installed, never both:

- **Distribution sets** (the classic install): `freebsd-update fetch` and
  `freebsd-update install` (without its own boot environment, as one exists
  already).
- **Packaged base** (pkgbase, `FreeBSD-runtime` and the other `FreeBSD-*`
  packages): `pkg update` and `pkg upgrade -r FreeBSD-base` (the repository
  the base packages come from).

Packages that `ispconfig-installer` builds locally are rebuilt from the
updated ports tree (a failed build keeps the old ones and is a warning).
Then `pkg upgrade` of all packages, and the template of the chroot
environments: `freebsd-update -b` of its base system (the template is always
built from `base.txz`) and `pkg -r` of its packages
(`php /usr/local/ispconfig/server/scripts/ispconfig_jails.php update` does the
same by hand).

When the update changed the base system or packages of the server, it
reboots the server a minute later (`shutdown -r +1`), so that the new kernel
and the upgraded daemons run; pkg, unlike apt on Linux, doesn't restart
services. Nothing is rebooted when nothing changed, or when a step failed.
The page shows the last OS update of each server (`ok` with "rebooting in 1
minute" or "nothing changed, no reboot", or `error`). The output of every
step is in `/var/log/ispconfig/os_update.log`. Boot environments are kept;
list them with `bectl list` and remove old ones with `bectl destroy`.

The update monitor (Monitor > System State, "updates") lists pending package
updates (`pkg upgrade -n`, with pkgbase also the base packages) and, for a
base system from distribution sets, pending `freebsd-update` patches: it runs
`freebsd-update fetch` once a day (like `freebsd-update cron`) and
`freebsd-update updatesready` every hour.

A release upgrade (e.g. 15.1 to 15.2) isn't done by Do OS-Update: follow the
FreeBSD Handbook, then rebuild the template (`ispconfig_jails.php build`,
then `apply`).

## Uninstalling

`php -q uninstall.php` removes the ISPConfig database and its user, the panel
vhosts and php-fpm pools, the ISPConfig root crontab lines, the crontab of
the user `getmail` and `run-getmail.sh`, the links in `/usr/local/bin` and
`/usr/local/ispconfig`. These stay:

- the websites, mail, DNS zones and client databases;
- the service configs (they still query the removed database);
- the chroot environments of the websites (still mounted at boot by
  `rc.d/ispconfig_chroot`) and the template;
- `local_unbound`, which stays the resolver of the server;
- the user `getmail` and the Fetchmail account files in
  `/usr/local/etc/getmail` (they contain the external passwords);
- the pf anchor files. Remove the ISPConfig lines from `/etc/pf.conf` first,
  then the files in `/var/db/ispconfig`.
