# ISPConfig on FreeBSD

[ISPConfig](https://www.ispconfig.org/) is a web hosting control panel. It
manages websites, email, DNS, databases, shell users and cron jobs on a
server through a web interface. Officially it runs only on Linux.

This repository ports ISPConfig 3.3.3p2 to FreeBSD 15. It provides:

- **A FreeBSD package, `ispconfig-installer`,** that sets up a complete
  ISPConfig server on a fresh FreeBSD system.
- **A patch series** against the ISPConfig release, offered to the ISPConfig
  project for inclusion upstream.

## Requirements

- FreeBSD 15.x on amd64
- Root file system on ZFS (website quotas use ZFS user quotas)
- A fresh server: ISPConfig configures the web, mail and DNS servers itself
- A fully qualified host name, such as `server.example.com`

## Installing

1. **Set the host name.** The installer reads it with `hostname -f`.

   ```sh
   sysrc hostname=server.example.com
   hostname server.example.com
   echo "192.0.2.10 server.example.com server" >> /etc/hosts
   ```

   Use the server's own address in place of `192.0.2.10`.

2. **Install the package.**

   ```sh
   pkg add https://github.com/bsdadmin-org/ispconfig/releases/download/3.3.3p2-freebsd.3/ispconfig-installer-3.3.3.p2_3.pkg
   ```

   This adds only the installer, not ISPConfig itself. When pkg finishes,
   it shows a message telling you to run the installer.

3. **Run the installer, as that message says.**

   ```sh
   ispconfig-installer
   ```

   It asks the questions below, shows a summary and waits for you to
   confirm. Then it installs everything and runs the ISPConfig installer.
   With the suggested answers this took about 7 minutes on a test server.

4. **Log in** at `https://server.example.com:8080` as `admin`, with the
   panel password you gave the installer. If the host name's DNS record
   points to the server, the panel has a Let's Encrypt certificate.
   Otherwise it uses a self-signed one, and the browser warns about it.

### The installer's questions

Press Enter to accept the suggestion shown in brackets.

| Question | Choices | Suggested |
| --- | --- | --- |
| PHP version | every stable PHP the FreeBSD package repository has (`php82` to `php85` in December 2026) | the newest |
| Web server | nginx or Apache 2.4 | nginx |
| Database server | every MySQL and MariaDB version the repository has | MySQL 8.4 |
| Mail server: Postfix, Dovecot, Rspamd, ClamAV | yes or no | yes |
| Fetchmail with getmail6 (fetches mail from external accounts) | yes or no | yes |
| Relay host with a login (Postfix with SASL) | yes or no | no |
| DNS server: BIND, authoritative | yes or no | yes |
| Website statistics: AWStats | yes or no | yes |
| Database root password, panel password of `admin` | a password you type (twice), or the generated one | a generated password |

`ispconfig-installer versions` lists the PHP and database versions on offer
without installing anything.

**Passwords.** For the database root password and the panel password, the
installer suggests a generated password, as ISPConfig's own installer does
for the panel. Press Enter to use it, or type your own (asked twice, not
shown). Every password, whether typed, generated or given in an answer file,
is saved in `/root/ispconfig-installer.passwords`, readable by root only
(mode 600). Keep a copy somewhere safe.

**When the installer compiles.** FreeBSD's ready-made Postfix and Dovecot
packages are built against MySQL 8.4, and their Postfix can't log in to a
relay host. If you choose another database or a relay host with a login,
the installer builds Postfix, Dovecot and Pigeonhole itself with
[poudriere](https://man.freebsd.org/poudriere). It sets poudriere up,
downloads the FreeBSD release and the ports tree (about 1 GB), and
compiles only Postfix, Dovecot and Pigeonhole; their dependencies come as
ready-made packages. On a 4-core test server the build itself took 3
minutes. The installer marks these choices in its menu and says so
again in the summary before it starts.

### What the installer sets up

- **Packages:** the PHP version with the extensions ISPConfig needs, the
  web server, the database server, and the services you chose. Also
  acme.sh for Let's Encrypt, and bash, sudo, git, rsync, zip, pigz and
  7-zip.
- **ZFS datasets** for `/var/www` (websites), `/var/vmail` (mailboxes) and
  `/var/backup`, unless these directories already exist and hold files.
- **The database server,** started, with the root password you gave.
- **ISPConfig** itself, by running its installer: the panel on port 8080
  and the configuration of every service.
- **DNS resolution:** BIND answers only for the zones hosted on the server.
  The server itself resolves through `local_unbound` from the base system.
- **A firewall,** if the server has no `/etc/pf.conf` yet (see below).

Your answers are saved in `/usr/local/etc/ispconfig-installer.conf`, and
updates use them again. The installer's log is
`/var/log/ispconfig-installer.log`.

### The firewall

If the server has no `/etc/pf.conf`, the installer writes one, enables pf
and starts it, and adds the server's firewall record (System > Firewall).
The record opens SSH (22), the panel (8080), and the ports of what you
installed: the web server (80, 443 and 8081 for the apps such as the rspamd
web interface), mail (25, 110, 143, 465, 587, 993, 995, 4190) and DNS (53,
TCP and UDP). Every other incoming connection is blocked; MySQL stays
local. Change the ports in the panel; keep 22 and 8080 in the list, or you
lock yourself out of SSH and the panel. An update does the same on a
server that has no `/etc/pf.conf` yet.

If `/etc/pf.conf` exists, it is left unchanged and pf is not enabled. The
installer prints the two anchor lines to add to it for the panel's
firewall rules.

### Unattended installation

`ispconfig-installer -y` takes every suggested answer without asking.
Answers can also come from a file of shell variable assignments, given with
`-f`:

```sh
cat > /root/answers <<'EOF'
PHP=php85
WEB=apache24
DB=mysql84-server
MAIL=y
FETCHMAIL=y
SASL=n
DNS=y
AWSTATS=y
EOF
ispconfig-installer -y -f /root/answers
```

The file can also set `DB_ROOT_PW` and `ADMIN_PW`, the database root and
panel passwords. Without them the installer generates both.

## Updating

Both updates run from the panel under System > Remote Actions.

- **Do OS-Update** updates FreeBSD (with `freebsd-update`, or with pkg on
  a base system installed as packages), rebuilds the mail packages if the
  installer compiled them, and upgrades all packages. If FreeBSD itself
  changed, the server reboots a minute later.
- **Do ISPConfig-Update** upgrades the package `ispconfig-installer` and
  updates ISPConfig to the release it contains.

Each page shows the result of the last update for every server.

**Rolling back.** Before changing anything, both updates create a ZFS boot
environment, named `ispconfig-os-update_<date>` or
`ispconfig-update_<date>`. The newest five are kept. A boot environment
holds the system, `/usr/local`, `/etc` and the databases. Websites,
mailboxes and logs are on their own datasets and are not rolled back. To
undo an update:

```sh
bectl list
bectl activate ispconfig-update_20261207-183002
shutdown -r now
```

**New releases.** Until `ispconfig-installer` is in the FreeBSD ports
tree, no package repository carries it, so Do ISPConfig-Update finds no
new package. Install a new release with `pkg add` and the package URL from
[Releases](https://github.com/bsdadmin-org/ispconfig/releases), then run
Do ISPConfig-Update. Don't use ISPConfig's own `ispconfig_update.sh`: it
downloads releases from ispconfig.org, which have no FreeBSD support.

## Removing the installer

`pkg delete ispconfig-installer` removes the installer and its copy of
ISPConfig. The installed ISPConfig and its services keep running.

## What works on FreeBSD

| Area | On FreeBSD |
| --- | --- |
| Websites | nginx or Apache 2.4 (event MPM), PHP through php-fpm, one PHP version per server; CGI scripts run as `www` |
| SSL | Let's Encrypt with acme.sh |
| Databases | MySQL or MariaDB |
| Email | Postfix, Dovecot 2.4 with Sieve (Pigeonhole), Rspamd with Redis, ClamAV, DKIM; submission on ports 587 and 465, no login on port 25 |
| Fetchmail | getmail6 |
| DNS | BIND, DNSSEC, primary and secondary zones |
| Website quotas | ZFS user quotas |
| File transfer | SFTP through shell users; there is no FTP server |
| Shell users | SFTP-only, or a shell in a chroot of the website (like jailkit on Linux) |
| Cron jobs | full, or in the chroot of the website |
| Firewall | pf |
| Statistics | AWStats |
| Backups | websites and databases, with restore |

**Not available on FreeBSD:** FTP (pure-ftpd), Mailman, Courier, Amavisd,
MyDNS, Squid, XMPP, jailkit itself (replaced by FreeBSD's own chroot
environments), OpenVZ, Apache suexec and mod_fcgid, UFS quotas, several PHP
versions side by side. Multiserver setups and PowerDNS are untested.

The full guide, including a manual installation without the package, is
[`docs/INSTALL-FreeBSD.md`](https://github.com/bsdadmin-org/ispconfig/blob/3.3/upstream/3-freebsd/docs/INSTALL-FreeBSD.md).

## Building the package from the port

The FreeBSD port is in [`port/sysutils/ispconfig-installer`](port/sysutils/ispconfig-installer).
To build the package yourself from a ports tree:

```sh
git clone https://github.com/bsdadmin-org/ispconfig.git /tmp/ispconfig
cp -R /tmp/ispconfig/port/sysutils/ispconfig-installer /usr/ports/sysutils/
cd /usr/ports/sysutils/ispconfig-installer
make install clean
```

The port downloads the patched ISPConfig from the tag `3.3.3p2-freebsd.3`
of this repository. It will be submitted to the FreeBSD ports tree.

## The patch series

This part is for ISPConfig developers and reviewers.

The port is a patch series against the ISPConfig 3.3.3p2 release, in three
stages that build on each other. **Linux behaviour does not change:** every
FreeBSD code path is behind `system::is_freebsd()`, a server setting, or a
FreeBSD-only file.

| Branch | Based on | Commits | Contents |
| --- | --- | --- | --- |
| `vendor/3.3.3p2` | | 1 | The ISPConfig 3.3.3p2 release, unchanged |
| `3.3/upstream/1-portable` | `vendor/3.3.3p2` | 22 | Portable fixes |
| `3.3/upstream/2-abstraction` | `3.3/upstream/1-portable` | 55 | OS abstraction and FreeBSD server code |
| `3.3/upstream/3-freebsd` | `3.3/upstream/2-abstraction` | 24 | FreeBSD installer files, templates and guide |

Each stage reads best as a diff against the one before:

- [Stage 1 against the release](https://github.com/bsdadmin-org/ispconfig/compare/vendor/3.3.3p2...3.3/upstream/1-portable)
- [Stage 2 against stage 1](https://github.com/bsdadmin-org/ispconfig/compare/3.3/upstream/1-portable...3.3/upstream/2-abstraction)
- [Stage 3 against stage 2](https://github.com/bsdadmin-org/ispconfig/compare/3.3/upstream/2-abstraction...3.3/upstream/3-freebsd)

The cover letters in [`cover-letters/`](cover-letters/) describe each stage
in detail. ISPConfig's code is not on GitHub yet. Once it is, each stage
will be opened there as a pull request.

**Stage 1, portable fixes.** Scripts and templates no longer depend on GNU
tools, the group name `root`, `/proc` or `/run`. Each replacement is POSIX
or already present on every supported Linux distribution. The stage also
has five bug fixes that are independent of FreeBSD: in the nginx templates
(including `http2 on;` for nginx 1.25.1 and newer), the autoinstall ini
reader, and rspamd's `task_timeout`. It is the
smallest stage and the easiest to merge.

**Stage 2, OS abstraction.** The installer and the server plugins call new
methods of the system class (`server/lib/classes/system.inc.php`) instead
of Linux commands: users and groups, quotas, mounts, file flags, services,
monitor data, network settings, mail paths. Each method keeps the Linux
commands unchanged and adds a FreeBSD branch. Every new shell call goes
through `exec_safe()` with `?` placeholders. The stage also holds the
FreeBSD-only server code: the chroot environments for shell users and cron
jobs, the pf firewall, Do OS-Update and Do ISPConfig-Update. The only
change to the core is an optional `$first` argument to `registerEvent()`,
with the old behaviour as the default.

**Stage 3, FreeBSD files.** New files only:
`install/dist/conf/freebsd15.conf.php`, `install/dist/lib/freebsd.lib.php`,
the templates in `install/dist/tpl/freebsd/`, the FreeBSD uninstaller and
the guide. The one change to an existing file is the FreeBSD dispatch in
`uninstall.php`. The package is built from this branch, at the tag
`3.3.3p2-freebsd.3`.

### Design decisions worth questioning

- **Shell users in chroot environments.** They use ISPConfig's existing
  jailkit settings, so the database and the panel are unchanged, but on
  FreeBSD new code (`server/lib/classes/jail.inc.php`) carries them out
  instead of the jailkit tools. As with jailkit, the chroot is the
  website's document root. The userland is mounted read-only (nullfs) from
  one shared template built from the running FreeBSD release. sshd chroots
  these users on port 22, and their cron jobs run through `chroot(8)`. The
  isolation equals jailkit on Linux: network and process table are shared.
- **ZFS only.** Website quotas use `zfs userquota@`. UFS quotas are not
  supported.
- **pf firewall.** ISPConfig writes its rules into the anchor
  `ispconfig/firewall` and loads them only after a syntax check. It never
  edits an existing `/etc/pf.conf`.
- **DNS split.** BIND serves only the hosted zones (`recursion no`), and
  `local_unbound` resolves for the server. A client's zone such as
  `gmail.com` therefore can't redirect the server's own lookups.
- **MySQL 8.4 by default,** because FreeBSD's binary mail packages link its
  client. The installer moves the MySQL socket out of `/tmp`, because the
  chroot environments mount its directory.
- **Mail submission.** Ports 587 and 465 are enabled for authenticated
  clients, and port 25 offers no login. This applies to FreeBSD only; on
  Linux it remains the administrator's choice.

### Testing

- **FreeBSD 15.1, lab server,** rolled back to a ZFS snapshot before every
  run. A scripted acceptance suite goes from installation to removal:
  websites (SSL, SFTP, chrooted shell users and cron jobs, backup and
  restore, rename, delete, nothing left behind), mail (delivery, relay only
  with a login, TLS, spam, ClamAV, DKIM, quotas, Fetchmail), DNS (zone
  transfers, NOTIFY, secondary zones, DNSSEC), databases, the firewall,
  `update.php` twice, a reboot, Do OS-Update and Do ISPConfig-Update. On
  2026-12-08 the current series passed it, installed through the package,
  with nginx and Apache on MySQL 8.4, including a real FreeBSD patch-level
  update through Do OS-Update. Installs from a bare FreeBSD 15.1 (no pf
  configuration, no poudriere) with MariaDB 12.3 and a compiled Postfix
  with SASL print no warnings, write and start the default pf.conf, and
  link the mail packages against the MariaDB client.
- **A public FreeBSD 15.1 server** with a base system installed as
  packages, in use since 2026-11-23. It found several installer bugs,
  since fixed. Let's Encrypt and Do OS-Update work there.
- **Linux, Debian 13:** the unpatched and the patched release were
  installed from the same snapshot and tested the same way. Both passed,
  and the generated configuration is identical apart from the intended
  template fixes and the name of the Apache init script.
- **Security review:** all new shell calls use `exec_safe()` placeholders,
  and root's file writes into the chroot environments refuse symlinks.

The test scripts depend on the lab and are not in this repository.

### Future ISPConfig releases

When ISPConfig publishes a new release (3.4 is expected soon), the series
is ported to it on new branches (`vendor/<version>`,
`<version>/upstream/*`), tested again, and published with a
`git range-diff` against the previous port, so reviewers read only what
changed. The branches for earlier releases stay as they were tested.

Merging stages 1 and 2 upstream would make every later port much smaller,
because they are the stages that change existing ISPConfig files. Stage 3
is almost entirely new files. For ISPConfig 4.0 we would like to plan
FreeBSD support together with the ISPConfig developers from the start.

## License

ISPConfig is licensed under the BSD 3-Clause license (see `LICENSE` on the
code branches). The patches and the port are offered under the same
license.
