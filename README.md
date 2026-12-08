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

This `main` branch holds this README, the cover letters and the FreeBSD
port `sysutils/ispconfig-installer` (in [`port/`](port/)). The code is on
the branches below.

## Installing

You need FreeBSD 15.x, amd64, with root on ZFS, on a fresh server.

1. Set a fully qualified host name. The installer takes it from `hostname -f`.

   ```sh
   sysrc hostname=server.example.com && hostname server.example.com
   echo "<server address> server.example.com server" >> /etc/hosts
   ```

2. Install the package `ispconfig-installer`:

   ```sh
   pkg add https://github.com/bsdadmin-org/ispconfig/releases/download/3.3.3p2-freebsd.1/ispconfig-installer-3.3.3.p2_1.pkg
   ```

   Installing the package does not install ISPConfig yet. It only adds the
   installer, and pkg then shows a message telling you to run it.

3. Follow that message: run the installer as root.

   ```sh
   ispconfig-installer
   ```

   It asks what to install (see below), then installs the packages and
   ISPConfig. With the defaults this took about 7 minutes on a test
   server; when it has to build the mail packages, about half an hour.

4. Log in to the panel at `https://server.example.com:8080` as `admin`, with
   the password you gave the script.

The package holds the patched ISPConfig and the `ispconfig-installer`
script, and nothing else: it has no dependencies. The script asks what to
install and then does everything: the packages, the ZFS datasets, the
database, and the ISPConfig installer itself. It offers:

- **PHP:** every stable version the FreeBSD package repository has;
  default the newest.
- **Database:** MySQL or MariaDB, every stable version the repository has;
  default MySQL 8.4.
- **Web server:** nginx (default) or Apache 2.4.
- **Mail, DNS, Fetchmail, AWStats:** each can be left out.
- **Relay with a login (SASL)** for outgoing mail through a smarthost.

FreeBSD's binary Postfix and Dovecot packages link against the MySQL 8.4
client. Another database, or relay SASL, needs them built locally: the
script then sets up poudriere and builds them. It says so and asks first.
That build took 18 minutes on a 4-core VM. Your answers are saved in
`/usr/local/etc/ispconfig-installer.conf`.

For an unattended install, `ispconfig-installer -y` takes the defaults, and
`-f <file>` reads answers from a file of shell assignments:
`PHP=php85`, `WEB=nginx` or `apache24`, `DB=mysql84-server` (any server
package `ispconfig-installer versions` lists), `MAIL`, `FETCHMAIL`, `SASL`,
`DNS`, `AWSTATS` (`y` or `n`), `DB_ROOT_PW`, `ADMIN_PW`. Passwords that are
not given are generated and saved in `/root/ispconfig-installer.passwords`.

`pkg delete ispconfig-installer` removes the script and its copy of
ISPConfig, never the installed ISPConfig or its services.

**The firewall.** Without an `/etc/pf.conf`, the installer writes one,
enables pf and starts it. It blocks everything incoming except SSH and the
panel. Websites, mail and DNS are reachable from outside only after you add
a firewall record in System > Firewall; its default port list opens them.
Keep 22 and 8080 in that list. An existing pf.conf is never changed: the
installer prints the two anchor lines it needs.

**Updates.** System > Remote Actions in the panel:

- **Do OS-Update** updates FreeBSD (`freebsd-update` or pkgbase), rebuilds
  the locally built packages and upgrades all packages.
- **Do ISPConfig-Update** upgrades the package `ispconfig-installer` and
  runs ISPConfig's `update.php` from it.

Both first create a boot environment (`ispconfig-os-update_<date>` or
`ispconfig-update_<date>`; the newest five are kept). It holds `/usr/local`,
`/etc` and the database. If an update goes wrong, go back with
`bectl activate <name>` and a reboot. Websites, mailboxes and logs are on
their own datasets and are not rolled back.

Until the port is in FreeBSD's ports tree, no package repository carries
`ispconfig-installer`, so Do ISPConfig-Update finds no new package. For a
new release, install its package with `pkg add <URL of the release>`
first, then run Do ISPConfig-Update.

**From the port.** The port's files are in
[`port/sysutils/ispconfig-installer`](port/sysutils/ispconfig-installer).
Copy them into a ports tree and build the package there:

```sh
cp -R port/sysutils/ispconfig-installer /usr/ports/sysutils/
cd /usr/ports/sysutils/ispconfig-installer && make install clean
```

**Without the package.** The branch `3.3/upstream/3-freebsd` is the complete
patched ISPConfig. `docs/INSTALL-FreeBSD.md` on that branch describes the
manual install: the packages, datasets and database, then `php -q
install.php`.

## Branches

| Branch | Based on | Commits | Contents |
| --- | --- | --- | --- |
| `vendor/3.3.3p2` | – | 1 | The pristine ISPConfig 3.3.3p2 release tarball, unchanged |
| `3.3/upstream/1-portable` | `vendor/3.3.3p2` | 19 | Portable fixes |
| `3.3/upstream/2-abstraction` | `3.3/upstream/1-portable` | 54 | OS abstraction for the installer and the server plugins |
| `3.3/upstream/3-freebsd` | `3.3/upstream/2-abstraction` | 23 | FreeBSD dist config, installer class, templates, guide |

The tag `3.3.3p2-freebsd.1` marks the state of `3.3/upstream/3-freebsd` that
the package `ispconfig-installer-3.3.3.p2_1` is built from.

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
Do OS-Update with `freebsd-update` or pkgbase, and Do ISPConfig-Update
through `ispconfig-installer` (upstream queues this action but never runs
it). The only change to the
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
| Web server | nginx (default) or Apache 2.4 (event MPM), PHP through php-fpm (one version per server, any the repository has) |
| Database | MySQL (default 8.4) or MariaDB, any version the repository has |
| Mail | Postfix, Dovecot 2.4 with Pigeonhole, Rspamd with Redis, ClamAV; getmail6 for Fetchmail |
| DNS | BIND 9.20, authoritative only, DNSSEC; `local_unbound` resolves for the server |
| Website quota | ZFS user quotas (`userquota@`) |
| Shell users | SFTP-only, or jailed in a chroot environment of the website |
| Cron jobs | full, or chrooted |
| File transfer | SFTP through the shell users; no FTP |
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
  link against the MySQL 8.4 client. Other databases work with mail
  packages built in poudriere, which `ispconfig-installer` does. The installer moves the MySQL socket out of `/tmp`, because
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
  firewall, `update.php` run twice, a reboot, Do OS-Update and Do
  ISPConfig-Update.
  - The current series (96 commits) passed on 2026-12-07, installed through
    the package `ispconfig-installer`: with nginx and Apache 2.4 on MySQL
    8.4, and from a bare FreeBSD 15.1 with MariaDB 12.3 and relay SASL,
    with the mail packages built in poudriere. Both included a real
    FreeBSD patch-level update through Do OS-Update.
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
