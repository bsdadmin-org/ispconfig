# ISPConfig on FreeBSD

This repository holds a port of [ISPConfig](https://www.ispconfig.org/) to
FreeBSD 15, offered to the ISPConfig project for review and inclusion
upstream. The ISPConfig installer runs on FreeBSD, and the installed
ISPConfig manages the services there: websites, mail, DNS, databases,
shell users, cron jobs, backups and the firewall.

The work is a patch series against the **ISPConfig 3.3.3p2** release,
split into three stages that build on each other. Linux behaviour does not
change: every FreeBSD code path is behind `system::is_freebsd()`, a server
setting, or a FreeBSD-only dist file.

This `main` branch holds only this README and the cover letters. The code
is on the branches below.

## Installing

The branch `3.3/upstream/3-freebsd` is the complete patched ISPConfig
3.3.3p2: clone it and run the installer. The full guide is
[`docs/INSTALL-FreeBSD.md`](https://github.com/bsdadmin-org/ispconfig/blob/3.3/upstream/3-freebsd/docs/INSTALL-FreeBSD.md)
on that branch; this is the short version for a single server.

You need FreeBSD 15.x, amd64, with root on ZFS, on a fresh server.

1. Set a fully qualified host name. The installer takes it from `hostname -f`.

   ```sh
   sysrc hostname=server.example.com && hostname server.example.com
   echo "<server address> server.example.com server" >> /etc/hosts
   ```

2. Install the packages. The installer configures what is installed, but
   installs nothing itself. This is the default set, nginx and MySQL 8.4:

   ```sh
   pkg install bash sudo git curl wget rsync acme.sh nginx fcgiwrap perl5 p5-TimeDate \
       php85 php85-extensions php85-mysqli php85-pdo_mysql php85-curl php85-gd \
       php85-mbstring php85-intl php85-zip php85-soap php85-bcmath php85-gettext \
       php85-fileinfo php85-sockets php85-zlib php85-ftp php85-pcntl \
       mysql84-server postfix-mysql dovecot24-mysql dovecot24-pigeonhole-mysql \
       rspamd redis clamav bind920 awstats zip pigz 7-zip
   ```

   - For Apache, install `apache24` in place of `nginx fcgiwrap`.
   - For Fetchmail, add `py312-getmail6`.
   - MariaDB and FTP need packages built in poudriere; see the guide.

3. Create the ZFS datasets. `/var/www` is required for the website quotas.

   ```sh
   zfs create -o mountpoint=/var/www    -o setuid=off zroot/var/www
   zfs create -o mountpoint=/var/vmail  -o setuid=off -o exec=off zroot/var/vmail
   zfs create -o mountpoint=/var/backup -o setuid=off -o exec=off zroot/var/backup
   ```

4. Start MySQL and give root a password. The installer asks for it.

   ```sh
   service mysql-server onestart
   mysql -u root -e "ALTER USER root@localhost IDENTIFIED BY 'choose-a-password';"
   ```

5. Get the code and run the installer, with the default umask 022:

   ```sh
   git clone -b 3.3/upstream/3-freebsd https://github.com/bsdadmin-org/ispconfig.git /root/ispconfig3_install
   cd /root/ispconfig3_install/install
   umask 022
   php -q install.php
   ```

6. Log in to the panel at `https://server.example.com:8080` as `admin`, with
   the password you gave the installer.

**The firewall.** Without an `/etc/pf.conf`, the installer writes one,
enables pf and starts it. It blocks everything incoming except SSH and the
panel. Websites, mail and DNS are reachable from outside only after you add
a firewall record in System > Firewall; its default port list opens them.
Keep 22 and 8080 in that list. An existing pf.conf is never changed: the
installer prints the two anchor lines it needs.

**Updates.** Keep `/root/ispconfig3_install` and update ISPConfig from it.
The branch is rewritten whenever the series is revised for review, so reset
to it instead of pulling:

```sh
cd /root/ispconfig3_install
git fetch origin && git reset --hard origin/3.3/upstream/3-freebsd
cd install && php -q update.php
```

The stock `ispconfig_update.sh` downloads upstream releases, which have no
FreeBSD support. System > Remote Actions > Do OS-Update updates FreeBSD and
the packages.

## Branches

| Branch | Based on | Commits | Contents |
| --- | --- | --- | --- |
| `vendor/3.3.3p2` | – | 1 | The pristine ISPConfig 3.3.3p2 release tarball, unchanged |
| `3.3/upstream/1-portable` | `vendor/3.3.3p2` | 17 | Portable fixes |
| `3.3/upstream/2-abstraction` | `3.3/upstream/1-portable` | 52 | OS abstraction for the installer and the server plugins |
| `3.3/upstream/3-freebsd` | `3.3/upstream/2-abstraction` | 23 | FreeBSD dist config, installer class, templates, guide |

Each stage builds on the previous one and can be reviewed on its own, as
a diff against the previous branch:

- [Stage 1 against the release](https://github.com/bsdadmin-org/ispconfig/compare/vendor/3.3.3p2...3.3/upstream/1-portable)
- [Stage 2 against stage 1](https://github.com/bsdadmin-org/ispconfig/compare/3.3/upstream/1-portable...3.3/upstream/2-abstraction)
- [Stage 3 against stage 2](https://github.com/bsdadmin-org/ispconfig/compare/3.3/upstream/2-abstraction...3.3/upstream/3-freebsd)

The cover letters in [`cover-letters/`](cover-letters/) describe every
stage in detail. There are no pull requests yet: ISPConfig's code is not on
GitHub yet. Once it is, the stages will be opened there as pull requests,
one per stage (see below).

### 1. Portable fixes

The scripts and templates no longer need GNU coreutils, the group name
`root`, `/proc` or `/run`. Every replacement is POSIX or already present
on every supported Linux distribution. Also two nginx template bug fixes
that are independent of FreeBSD.

These are the smallest changes and the easiest to merge.

### 2. OS abstraction

The installer and the server plugins call new methods of the system class
(`server/lib/classes/system.inc.php`) instead of Linux commands directly:
users and groups, quotas, mounts, file flags, services, monitor data,
network settings, mail paths. Each method keeps the existing Linux
commands in its Linux branch and adds a FreeBSD branch. Every new shell
call goes through `exec_safe()` with `?` placeholders.

This stage also holds the FreeBSD-only server code: the chroot
environments for jailed shell users and cron jobs, the pf firewall backend,
and Do OS-Update with `freebsd-update` or pkgbase. The only change to the
core is an optional `$first` argument to `registerEvent()`, default
unchanged. The cover letter suggests where this stage could be split
further.

### 3. FreeBSD dist files

New files only: `install/dist/conf/freebsd15.conf.php`,
`install/dist/lib/freebsd.lib.php`, `install/dist/tpl/freebsd/`, the
FreeBSD uninstaller and `docs/INSTALL-FreeBSD.md`. The one change to an
existing file is the FreeBSD dispatch in `uninstall.php`.

## What is supported on FreeBSD

See `docs/INSTALL-FreeBSD.md` on the `3.3/upstream/3-freebsd` branch for
the full guide.

| Area | FreeBSD |
| --- | --- |
| Release | FreeBSD 15.x, amd64, root on ZFS; `freebsd-update` or pkgbase |
| Web server | nginx (default) or Apache 2.4 (event MPM), PHP 8.5 through php-fpm |
| Database | MySQL 8.4 (default) or MariaDB 11.4 |
| Mail | Postfix, Dovecot 2.4 with Pigeonhole, Rspamd with Redis, ClamAV; getmail6 for Fetchmail |
| DNS | BIND 9.20, authoritative only, DNSSEC; `local_unbound` resolves for the server |
| Website quota | ZFS user quotas (`userquota@`) |
| Shell users | SFTP-only, or jailed in a chroot environment of the website |
| Cron jobs | full, or chrooted |
| FTP | optional: pure-ftpd built with MySQL, with TLS; SFTP otherwise |
| Firewall | pf, rules in an anchor written by ISPConfig |
| Statistics, SSL | AWStats, acme.sh |

Not supported: Mailman, Courier, Amavisd, MyDNS, Squid, XMPP, OpenVZ,
Apache suexec and mod_fcgid.

## Design decisions to review

These are the choices most worth questioning.

- **Jailed shell users.** They use ISPConfig's existing *Jailkit* chroot
  setting, the Jailkit tab of the server config and the
  `600-jailkit_maintenance` cron job, so the database schema and the
  interface stay unchanged. On FreeBSD these settings are carried out by
  new code (`server/lib/classes/jail.inc.php`), not by the jailkit tools.
  The chroot is the website's document root, as with jailkit. The userland
  is nullfs-mounted read-only from one shared base template, built from
  the running FreeBSD release. sshd chroots jailed users on port 22,
  and chrooted cron jobs run through `chroot(8)`. Isolation is the same as
  jailkit on Linux: shared network and process table. The panel's
  "Jailkit chrooted applications" field is the template's package list.
- **ZFS only.** Website quotas use `zfs userquota@`. UFS quotas are not
  supported.
- **pf firewall.** ISPConfig writes its rules into the anchor
  `ispconfig/firewall`, loaded only after a syntax check. The installer
  never edits an existing `/etc/pf.conf`: it prints the lines the file
  needs. When there is no pf.conf, it writes a default one and enables pf.
- **DNS split.** BIND serves the hosted zones only (`recursion no`).
  `local_unbound` from the base system is the server's resolver, so a
  client zone such as `gmail.com` can't hijack the server's own lookups.
- **MySQL 8.4 by default.** FreeBSD's binary Postfix and Dovecot packages
  link against the MySQL 8.4 client. MariaDB works with mail packages built
  in poudriere. The installer moves the MySQL socket out of `/tmp`, because
  the chroot environments mount its directory.
- **Mail submission.** Ports 587 and 465 are enabled for authenticated
  clients, and SMTP AUTH is turned off on port 25. This is FreeBSD only;
  on Linux it stays the admin's choice.

## Testing

- **FreeBSD 15.1** (a lab VM, rolled back to a ZFS snapshot before every
  run): a scripted acceptance suite runs from a fresh install to the
  uninstaller. It covers the installer, the website lifecycle (SSL, FTP,
  SFTP, jailed shell users, chrooted cron, backup and restore, rename,
  delete, nothing left behind), mail (delivery, relay only with
  authentication, TLS ports, spam, ClamAV, DKIM, quotas, Fetchmail), DNS
  (zone transfers, NOTIFY, a secondary zone, DNSSEC), databases, the pf
  firewall, `update.php` run twice, a reboot, and Do OS-Update.
  - The current series (`bf5a586`, 92 commits) passed with nginx and
    Apache 2.4 on MySQL 8.4 on 2026-12-07, including a real FreeBSD
    patch-level update through Do OS-Update.
  - Earlier states of the series also passed with Apache 2.4 and with
    MariaDB 11.4.
- **A public FreeBSD 15.1 server with a pkgbase base system,** in use
  since 2026-11-23. This found several installer issues that are now
  fixed. A Let's Encrypt certificate was issued there, and Do OS-Update
  upgraded it.
- **Linux regression on Debian 13** (series of 2026-11-23, 79 commits):
  the unpatched and the patched release were installed from the same
  snapshot and compared. Both passed the same tests, and the generated
  configuration is identical apart from the intended template fixes and
  the Apache init script name, which the installer now writes. A switch
  from Apache to nginx also passed.
- **Security review:** every new shell call goes through `exec_safe()`
  with placeholders, and root's file writes into the chroot environments
  refuse symlinks.

The test scripts are specific to the lab and are not part of this
repository.

## Future ISPConfig releases

The series is based on 3.3.3p2. When ISPConfig releases a new version (3.4
is expected soon, 4.0 next year), the series is ported to it:

- New branches `vendor/<version>` and `<major.minor>/upstream/*`. The
  branches for earlier versions stay as they were tested.
- The full test suite runs again on the ported series.
- A `git range-diff` against the previous port is published with it, so
  reviewers only read what changed.

Once ISPConfig's own GitHub repository is available, the series will be
rebased onto its development branch, and the pull requests will be opened
there from a fork.

Merging stages 1 and 2 early would make every later port much smaller,
because those are the stages that change existing upstream files. Stage 3
is almost entirely new files.

For 4.0, we'd like to know early how OS support will be handled, so that
FreeBSD can be planned in rather than ported afterwards.

| ISPConfig | FreeBSD | State |
| --- | --- | --- |
| 3.3.3p2 | 15.1 | Tested, in review |
| 3.4 | 15.x | Planned after release |
| 4.0 | – | To be discussed |

## License

ISPConfig's license (BSD 3-Clause, see `LICENSE` on the code branches).
The changes are offered under the same license.
