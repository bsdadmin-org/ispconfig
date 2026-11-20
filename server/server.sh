#!/usr/bin/env bash


PATH=/sbin:/usr/sbin:/bin:/usr/bin:/usr/local/sbin:/usr/local/bin:/usr/X11R6/bin

. /etc/profile

umask 022

if [ -f /usr/local/ispconfig/server/lib/php.ini ]; then
        # stat -c is GNU, stat -f is BSD
        PHPINIOWNER=$(stat -c %U /usr/local/ispconfig/server/lib/php.ini 2>/dev/null || stat -f %Su /usr/local/ispconfig/server/lib/php.ini)
        if [ $PHPINIOWNER == 'root' ] || [ $PHPINIOWNER == 'ispconfig'  ]; then
                export PHPRC=/usr/local/ispconfig/server/lib
        fi
fi

cd /usr/local/ispconfig/server
$(which php) -q \
    -d disable_classes= \
    -d disable_functions= \
    -d open_basedir= \
    /usr/local/ispconfig/server/server.php "$@"

cd /usr/local/ispconfig/security
$(which php) -q \
    -d disable_classes= \
    -d disable_functions= \
    -d open_basedir= \
    /usr/local/ispconfig/security/check.php
